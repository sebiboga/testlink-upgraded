<?php
/**
 * Test Plan Execution Result Transition Matrix BFF (Refs #2159)
 *
 * Read-only plan report: which previous result leads to which next result
 * across the consecutive executions of each assigned test-case version.
 *
 * GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]
 * GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&verdict=V]
 * GET|HEAD ?action=detail&tplan_id=N&tcversion_id=V[...]
 * GET|HEAD ?action=csv&tplan_id=N[...]
 */
require_once(__DIR__ . '/../../config.inc.php');
require_once('common.php');
require_once('testplan.class.php');
require_once('testproject.class.php');

doSessionStart();
require_once(__DIR__ . '/../_guard.php');
bffSameOriginGuard();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function rtxOut($payload, $code = null)
{
    if ($code !== null) { http_response_code($code); }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function rtxFail($httpCode, $code, $message = '')
{
    rtxOut(array('status' => 'error', 'code' => $code,
                 'message' => $message !== '' ? $message : $code), $httpCode);
}

function rtxPositiveInt($raw)
{
    if ($raw === null || is_array($raw)) { return 0; }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) { return 0; }
    return intval($raw) > 0 ? intval($raw) : 0;
}

function rtxDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function rtxText($value)
{
    return trim(strip_tags(rtxDecode($value)));
}

function rtxPct($part, $total)
{
    return $total > 0 ? round(100.0 * $part / $total, 1) : 0.0;
}

function rtxCsvCell($value)
{
    $s = rtxDecode($value);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    return str_replace(array("\r", "\n"), array(' ', ' '), $s);
}

function rtxStatus($raw)
{
    $state = strtolower(trim((string)$raw));
    if ($state === 'p') { return 'passed'; }
    if ($state === 'f') { return 'failed'; }
    if ($state === 'b') { return 'blocked'; }
    return 'not_run';
}

function rtxPath($db, $tbl, $nodeId, &$cache)
{
    $nodeId = intval($nodeId);
    if (isset($cache[$nodeId])) { return $cache[$nodeId]; }
    $parts = array();
    $current = $nodeId;
    for ($depth = 0; $depth < 12 && $current > 0; $depth++) {
        $row = $db->get_recordset(
            "SELECT id, name, parent_id, node_type_id FROM {$tbl['nodes_hierarchy']}" .
            " WHERE id = " . $current);
        if (!is_array($row) || count($row) === 0) { break; }
        $r = $row[0];
        $parent = intval($r['parent_id']);
        if ($depth > 0 && intval($r['node_type_id']) !== 1) { $parts[] = rtxDecode($r['name']); }
        if (intval($r['node_type_id']) === 1 || $parent === $current) { break; }
        $current = $parent;
    }
    $path = implode(' / ', array_reverse($parts));
    $cache[$nodeId] = $path;
    return $path;
}

function rtxVersionInfo($db, $tbl, $tcversionId, $prefix, &$cache, &$pathCache)
{
    $vid = intval($tcversionId);
    if (isset($cache[$vid])) { return $cache[$vid]; }
    $rs = $db->get_recordset(
        "SELECT tv.version, tv.tc_external_id, nh_tc.id AS tcase_id," .
        " nh_tc.name AS tcase_name FROM {$tbl['tcversions']} tv" .
        " JOIN {$tbl['nodes_hierarchy']} nh_tv ON nh_tv.id = tv.id" .
        " JOIN {$tbl['nodes_hierarchy']} nh_tc ON nh_tc.id = nh_tv.parent_id" .
        " WHERE tv.id = " . $vid);
    if (!is_array($rs) || count($rs) === 0) {
        return array('version' => 0, 'external_id' => '', 'tcase_name' => '', 'path' => '');
    }
    $r = $rs[0];
    $info = array(
        'version' => intval($r['version']),
        'external_id' => $prefix . '-' . intval($r['tc_external_id']),
        'tcase_name' => rtxDecode($r['tcase_name']),
        'path' => rtxPath($db, $tbl, intval($r['tcase_id']), $pathCache),
    );
    $cache[$vid] = $info;
    return $info;
}

$method = strtoupper(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    rtxFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);
$userId = isset($_SESSION['userID']) ? intval($_SESSION['userID']) : 0;
if ($userId <= 0) { rtxFail(401, 'not_authenticated', 'Not authenticated'); }
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) { rtxFail(401, 'not_authenticated', 'User not found'); }

$action = strtolower(trim((string)(isset($_GET['action']) ? $_GET['action'] : 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    rtxFail(400, 'invalid_request', 'Unknown action');
}
$tplanId = rtxPositiveInt(isset($_GET['tplan_id']) ? $_GET['tplan_id'] : null);
$assertedProjectId = rtxPositiveInt(isset($_GET['tproject_id']) ? $_GET['tproject_id'] : null);
$rawBuild = trim((string)(isset($_GET['build_id']) ? $_GET['build_id'] : '0'));
$rawPlatform = trim((string)(isset($_GET['platform_id']) ? $_GET['platform_id'] : '0'));
$verdictFilter = strtolower(trim((string)(isset($_GET['verdict']) ? $_GET['verdict'] : 'all')));
$detailVersionId = rtxPositiveInt(isset($_GET['tcversion_id']) ? $_GET['tcversion_id'] : null);
if (!preg_match('/^[0-9]+$/', $rawBuild) || !preg_match('/^[0-9]+$/', $rawPlatform)) {
    rtxFail(400, 'invalid_request', 'Invalid filter');
}
$allowedVerdicts = array('all', 'stable', 'watch', 'recovering', 'regressed', 'churning', 'no_data');
if (!in_array($verdictFilter, $allowedVerdicts, true)) {
    rtxFail(400, 'invalid_request', 'Invalid verdict filter');
}
if ($action === 'detail' && $detailVersionId <= 0) {
    rtxFail(400, 'invalid_request', 'Missing tcversion_id');
}
if ($tplanId <= 0) { rtxFail(400, 'invalid_request', 'Missing or invalid tplan_id'); }

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'testprojects', 'nodes_hierarchy', 'tcversions',
    'builds', 'platforms', 'testplan_platforms', 'testplan_tcversions', 'executions',
));
$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . $tplanId);
if (!is_array($planRow) || count($planRow) === 0) {
    rtxFail(404, 'tplan_not_found', 'Test plan not found');
}
$owningProjectId = intval($planRow[0]['testproject_id']);
if ($owningProjectId <= 0) { rtxFail(404, 'tplan_not_found', 'Test plan has no owning project'); }
if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $tplanId, true)) {
    tLog('BFF resulttransitions: user ' . $userId . ' lacks testplan_metrics' .
         ' on tproject ' . $owningProjectId, 'AUDIT');
    rtxFail(403, 'no_right', 'testplan_metrics right required');
}
if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    rtxFail(404, 'project_mismatch', 'Test plan belongs to another test project');
}
$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $owningProjectId);
if (is_null($planName) || trim((string)$planName) === '' ||
    is_null($projectName) || trim((string)$projectName) === '') {
    rtxFail(404, 'tplan_not_found', 'Test plan not found');
}
$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => rtxDecode((string)$planName),
    'tproject_id' => $owningProjectId,
    'tproject_name' => rtxDecode((string)$projectName),
);

$builds = array();
$buildRs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['builds']} WHERE testproject_id = " . $owningProjectId .
    " AND active = 1 ORDER BY id");
if (is_array($buildRs)) {
    foreach ($buildRs as $b) {
        $builds[] = array('id' => intval($b['id']), 'name' => rtxDecode($b['name']));
    }
}
$platforms = array();
$platformRs = $db->get_recordset(
    "SELECT p.id, p.name FROM {$tbl['platforms']} p" .
    " JOIN {$tbl['testplan_platforms']} tpp ON tpp.platform_id = p.id" .
    " WHERE tpp.testplan_id = " . $tplanId . " ORDER BY p.name");
if (is_array($platformRs)) {
    foreach ($platformRs as $p) {
        $platforms[] = array('id' => intval($p['id']), 'name' => rtxDecode($p['name']));
    }
}
$buildId = intval($rawBuild);
$platformId = intval($rawPlatform);
$knownBuild = ($buildId === 0);
foreach ($builds as $b) { if ($b['id'] === $buildId) { $knownBuild = true; } }
if (!$knownBuild) { rtxFail(400, 'invalid_request', 'build_id does not belong to this project'); }
$knownPlatform = ($platformId === 0);
foreach ($platforms as $p) { if ($p['id'] === $platformId) { $knownPlatform = true; } }
if (!$knownPlatform) { rtxFail(400, 'invalid_request', 'platform_id does not belong to this plan'); }
$filter = array('build_id' => $buildId, 'platform_id' => $platformId, 'verdict' => $verdictFilter);
$filtersPayload = array('builds' => $builds, 'platforms' => $platforms);

if ($action === 'init') {
    rtxOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'filters' => $filtersPayload, 'filter' => $filter));
}

$states = array('passed', 'failed', 'blocked', 'not_run');
$emptyMatrix = array();
foreach ($states as $fromState) {
    foreach ($states as $toState) { $emptyMatrix[$fromState . '>' . $toState] = 0; }
}
$newCase = function ($vid) use ($emptyMatrix) {
    return array(
        'tcversion_id' => $vid, 'runs' => 0, 'transitions' => 0, 'flips' => 0,
        'stable' => 0, 'regressed' => 0, 'recovered' => 0,
        'matrix' => $emptyMatrix,
        'builds' => array(), 'platforms' => array(), 'testers' => array(),
        'evidence' => array(), 'transition_list' => array(),
        'last_status' => '', 'last_ts' => '',
    );
};

$assigned = array();
$assignRs = $db->get_recordset(
    "SELECT DISTINCT tcversion_id FROM {$tbl['testplan_tcversions']}" .
    " WHERE testplan_id = " . $tplanId);
if (is_array($assignRs)) {
    foreach ($assignRs as $a) { $assigned[intval($a['tcversion_id'])] = true; }
}

$where = " WHERE e.testplan_id = " . $tplanId;
if ($buildId > 0) { $where .= " AND e.build_id = " . $buildId; }
if ($platformId > 0) { $where .= " AND (e.platform_id = " . $platformId . " OR e.platform_id = 0)"; }
$execRs = $db->get_recordset(
    "SELECT e.id, e.tcversion_id, e.status, e.build_id, e.platform_id," .
    " e.execution_ts, e.tester_id, e.tcversion_number, e.notes" .
    " FROM {$tbl['executions']} e" . $where .
    " ORDER BY e.tcversion_id ASC, e.platform_id ASC, e.execution_ts ASC, e.id ASC");
if (!is_array($execRs)) { $execRs = array(); }

$buildNames = array();
foreach ($builds as $b) { $buildNames[$b['id']] = $b['name']; }
$platformNames = array();
foreach ($platforms as $p) { $platformNames[$p['id']] = $p['name']; }
$prefixRow = $db->get_recordset(
    "SELECT prefix FROM {$tbl['testprojects']} WHERE id = " . $owningProjectId);
$prefix = (is_array($prefixRow) && count($prefixRow) > 0)
    ? trim((string)$prefixRow[0]['prefix']) : '';
$versionCache = array();
$pathCache = array();

$cases = array();
foreach (array_keys($assigned) as $vid) { $cases[$vid] = $newCase($vid); }

$groups = array();
foreach ($execRs as $e) {
    $vid = intval($e['tcversion_id']);
    if (!isset($cases[$vid])) {
        $assigned[$vid] = true;
        $cases[$vid] = $newCase($vid);
    }
    $gkey = $vid . ':' . intval($e['platform_id']);
    $state = rtxStatus($e['status']);
    $ts = (string)($e['execution_ts'] ?? '');
    $buildRowId = intval($e['build_id']);
    $platformRowId = intval($e['platform_id']);
    $testerId = intval($e['tester_id']);
    $execEntry = array(
        'execution_id' => intval($e['id']),
        'tcversion_id' => $vid,
        'execution_ts' => $ts,
        'status' => $state,
        'build' => isset($buildNames[$buildRowId]) ? $buildNames[$buildRowId] : '',
        'platform' => isset($platformNames[$platformRowId]) ? $platformNames[$platformRowId] : '',
        'tester_id' => $testerId,
        'tcversion_number' => intval($e['tcversion_number']),
        'notes' => rtxText($e['notes']),
    );
    $item = &$cases[$vid];
    $item['runs']++;
    if ($item['last_ts'] === '' || $ts >= $item['last_ts']) {
        $item['last_ts'] = $ts;
        $item['last_status'] = $state;
    }
    if (isset($buildNames[$buildRowId])) { $item['builds'][$buildNames[$buildRowId]] = true; }
    if (isset($platformNames[$platformRowId])) { $item['platforms'][$platformNames[$platformRowId]] = true; }
    if ($testerId > 0) { $item['testers'][$testerId] = true; }
    $item['evidence'][] = $execEntry;

    if (isset($groups[$gkey])) {
        $prev = $groups[$gkey];
        $fromState = $prev['status'];
        $toState = $state;
        $item['transitions']++;
        $item['matrix'][$fromState . '>' . $toState] = ($item['matrix'][$fromState . '>' . $toState] ?? 0) + 1;
        if ($fromState === $toState) {
            $item['stable']++;
        } else {
            $item['flips']++;
            if ($fromState === 'passed' && $toState === 'failed') { $item['regressed']++; }
            if ($fromState === 'failed' && $toState === 'passed') { $item['recovered']++; }
        }
        $item['transition_list'][] = array(
            'from' => $fromState,
            'to' => $toState,
            'execution_ts' => $ts,
            'build' => $execEntry['build'],
            'platform' => $execEntry['platform'],
            'tester_id' => $testerId,
            'from_execution_id' => $prev['execution_id'],
            'to_execution_id' => $execEntry['execution_id'],
            'from_ts' => $prev['execution_ts'],
            'notes' => $execEntry['notes'],
        );
    }
    $groups[$gkey] = array('status' => $state, 'execution_ts' => $ts,
                           'execution_id' => $execEntry['execution_id']);
    unset($item);
}

$rows = array();
foreach ($cases as $item) {
    $vid = intval($item['tcversion_id']);
    $info = rtxVersionInfo($db, $tbl, $vid, $prefix, $versionCache, $pathCache);
    $transitions = $item['transitions'];
    if ($transitions === 0) {
        $verdict = 'no_data';
    } elseif ($item['flips'] === 0) {
        $verdict = 'stable';
    } elseif ($item['regressed'] >= 2 ||
              ($item['regressed'] > 0 && $item['recovered'] > 0 && $item['flips'] >= 3)) {
        $verdict = 'churning';
    } elseif ($item['regressed'] > 0 && $item['recovered'] === 0) {
        $verdict = 'regressed';
    } elseif ($item['recovered'] > 0) {
        $verdict = 'recovering';
    } else {
        $verdict = 'watch';
    }
    $buildNamesRow = array_keys($item['builds']);
    sort($buildNamesRow);
    $platformNamesRow = array_keys($item['platforms']);
    sort($platformNamesRow);
    $testers = array_keys($item['testers']);
    sort($testers);
    $evidence = $item['evidence'];
    usort($evidence, function ($a, $b) {
        $cmp = strcmp($a['execution_ts'], $b['execution_ts']);
        if ($cmp !== 0) { return $cmp; }
        return $a['execution_id'] - $b['execution_id'];
    });
    $transitionList = $item['transition_list'];
    usort($transitionList, function ($a, $b) {
        $cmp = strcmp($a['execution_ts'], $b['execution_ts']);
        if ($cmp !== 0) { return $cmp; }
        return $a['to_execution_id'] - $b['to_execution_id'];
    });
    $rows[] = array(
        'tcversion_id' => $vid,
        'test_case' => $info['external_id'] . ' ' . $info['tcase_name'],
        'tcase_name' => $info['tcase_name'],
        'external_id' => $info['external_id'],
        'version' => $info['version'],
        'suite' => $info['path'],
        'runs' => $item['runs'],
        'transitions' => $transitions,
        'flips' => $item['flips'],
        'stable' => $item['stable'],
        'regressed' => $item['regressed'],
        'recovered' => $item['recovered'],
        'flip_rate' => rtxPct($item['flips'], $transitions),
        'matrix' => $item['matrix'],
        'build_names' => $buildNamesRow,
        'platform_names' => $platformNamesRow,
        'testers' => $testers,
        'verdict' => $verdict,
        'last_status' => $item['last_status'],
        'evidence' => $evidence,
        'transitions_detail' => $transitionList,
    );
}
usort($rows, function ($a, $b) {
    $cmp = $b['flips'] - $a['flips'];
    if ($cmp !== 0) { return $cmp; }
    $cmp = $b['regressed'] - $a['regressed'];
    if ($cmp !== 0) { return $cmp; }
    return strcmp($a['test_case'], $b['test_case']);
});

if ($verdictFilter !== 'all') {
    $filtered = array();
    foreach ($rows as $r) { if ($r['verdict'] === $verdictFilter) { $filtered[] = $r; } }
    $rows = $filtered;
}

$matrix = $emptyMatrix;
$summary = array(
    'assigned' => count($rows),
    'analyzed' => 0,
    'executions' => 0,
    'transitions' => 0,
    'flips' => 0,
    'stable_transitions' => 0,
    'regressed' => 0,
    'recovered' => 0,
    'churning_cases' => 0,
    'regressed_cases' => 0,
    'recovering_cases' => 0,
    'watch_cases' => 0,
    'stable_cases' => 0,
    'no_data_cases' => 0,
    'flip_rate' => 0.0,
);
foreach ($rows as $r) {
    $summary['executions'] += $r['runs'];
    $summary['transitions'] += $r['transitions'];
    $summary['flips'] += $r['flips'];
    $summary['stable_transitions'] += $r['stable'];
    $summary['regressed'] += $r['regressed'];
    $summary['recovered'] += $r['recovered'];
    foreach ($states as $fromState) {
        foreach ($states as $toState) {
            $key = $fromState . '>' . $toState;
            $matrix[$key] += intval($r['matrix'][$key] ?? 0);
        }
    }
    $summary[$r['verdict'] . '_cases'] = ($summary[$r['verdict'] . '_cases'] ?? 0) + 1;
    if ($r['transitions'] > 0) { $summary['analyzed']++; }
}
$summary['flip_rate'] = rtxPct($summary['flips'], $summary['transitions']);
if ($summary['transitions'] === 0) { $verdict = 'no_data'; }
elseif ($summary['churning_cases'] > 0) { $verdict = 'at_risk'; }
elseif ($summary['regressed_cases'] > 0 || $summary['recovering_cases'] > 0 || $summary['flips'] > 0) {
    $verdict = 'watch';
} else { $verdict = 'stable'; }

if ($action === 'detail') {
    foreach ($rows as $r) {
        if ($r['tcversion_id'] === $detailVersionId) {
            rtxOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                         'item' => $r, 'executions' => $r['evidence'],
                         'transitions' => $r['transitions_detail']));
        }
    }
    rtxFail(404, 'test_case_not_found', 'Test case is not part of this report');
}

if ($action === 'csv') {
    if (ob_get_level() > 0) { ob_clean(); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="result-transitions.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, array('test_case', 'version', 'suite', 'executions', 'transitions',
        'flips', 'stable', 'pass_to_fail', 'fail_to_pass', 'flip_rate', 'verdict',
        'passed_to_passed', 'passed_to_failed', 'passed_to_blocked',
        'failed_to_passed', 'failed_to_failed', 'failed_to_blocked',
        'blocked_to_passed', 'blocked_to_failed', 'blocked_to_blocked'), ';');
    foreach ($rows as $r) {
        $m = $r['matrix'];
        fputcsv($out, array(
            rtxCsvCell($r['test_case']), $r['version'], rtxCsvCell($r['suite']),
            $r['runs'], $r['transitions'], $r['flips'], $r['stable'],
            $r['regressed'], $r['recovered'], $r['flip_rate'], $r['verdict'],
            intval($m['passed>passed']), intval($m['passed>failed']),
            intval($m['passed>blocked']), intval($m['failed>passed']),
            intval($m['failed>failed']), intval($m['failed>blocked']),
            intval($m['blocked>passed']), intval($m['blocked>failed']),
            intval($m['blocked>blocked']),
        ), ';');
    }
    fclose($out);
    exit;
}

rtxOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
             'filter' => $filter, 'filters' => $filtersPayload,
             'summary' => $summary, 'matrix' => $matrix, 'states' => $states,
             'rows' => $rows, 'verdict' => $verdict));
