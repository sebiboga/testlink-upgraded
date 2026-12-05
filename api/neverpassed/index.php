<?php
/**
 * Test Plan Never-Passed Tests BFF (Refs #2156)
 *
 * GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]
 * GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&verdict=V]
 * GET|HEAD ?action=detail&tplan_id=N&tcversion_id=V[&consistency_platform_id=PL][...]
 * GET|HEAD ?action=csv&tplan_id=N[...]
 *
 * Net-new read-only report: for every assigned (tcversion, platform) row it
 * classifies rows that never produced a passing execution in the plan:
 * never_run / failed_only / blocked_only / mixed_no_pass. Rows that passed at
 * least once are counted but not listed.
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

function nvpOut($payload, $code = null)
{
    if ($code !== null) { http_response_code($code); }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function nvpFail($httpCode, $code, $message = '')
{
    nvpOut(array('status' => 'error', 'code' => $code,
                 'message' => $message !== '' ? $message : $code), $httpCode);
}

function nvpPositiveInt($raw)
{
    if ($raw === null || is_array($raw)) { return 0; }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) { return 0; }
    return intval($raw) > 0 ? intval($raw) : 0;
}

function nvpDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function nvpText($value)
{
    return trim(strip_tags(nvpDecode($value)));
}

function nvpPct($part, $total)
{
    return $total > 0 ? round(100.0 * $part / $total, 1) : 0.0;
}

function nvpCsvCell($value)
{
    $s = nvpDecode($value);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    return str_replace(array("\r", "\n"), array(' ', ' '), $s);
}

function nvpCsvLabel($labels, $key, $fallback)
{
    return isset($labels[$key]) && is_string($labels[$key]) && $labels[$key] !== ''
        ? nvpDecode($labels[$key]) : $fallback;
}

function nvpStatus($raw)
{
    $state = strtolower(trim((string)$raw));
    if ($state === 'p') { return 'passed'; }
    if ($state === 'f') { return 'failed'; }
    if ($state === 'b') { return 'blocked'; }
    return 'not_run';
}

function nvpPath($db, $tbl, $nodeId, &$cache)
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
        if ($depth > 0 && intval($r['node_type_id']) !== 1) { $parts[] = nvpDecode($r['name']); }
        if (intval($r['node_type_id']) === 1 || $parent === $current) { break; }
        $current = $parent;
    }
    $path = implode(' / ', array_reverse($parts));
    $cache[$nodeId] = $path;
    return $path;
}

function nvpVersionInfo($db, $tbl, $tcversionId, $prefix, &$cache, &$pathCache)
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
        'tcase_name' => nvpDecode($r['tcase_name']),
        'path' => nvpPath($db, $tbl, intval($r['tcase_id']), $pathCache),
    );
    $cache[$vid] = $info;
    return $info;
}

function nvpEmptyCase($vid)
{
    return array(
        'tcversion_id' => $vid, 'platform_id' => 0, 'platform_name' => '',
        'runs' => 0, 'passed' => 0, 'failed' => 0, 'blocked' => 0, 'not_run' => 0,
        'first_ts' => '', 'last_ts' => '', 'last_status' => '',
        'builds' => array(), 'platforms' => array(),
        'tester_latest' => array(), 'evidence' => array(),
    );
}

$method = strtoupper(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    nvpFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);
$userId = isset($_SESSION['userID']) ? intval($_SESSION['userID']) : 0;
if ($userId <= 0) { nvpFail(401, 'not_authenticated', 'Not authenticated'); }
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) { nvpFail(401, 'not_authenticated', 'User not found'); }

$action = strtolower(trim((string)(isset($_GET['action']) ? $_GET['action'] : 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    nvpFail(400, 'invalid_request', 'Unknown action');
}
$locale = trim((string)(isset($_GET['locale']) ? $_GET['locale'] : 'en'));
if (!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/', $locale)) { $locale = 'en'; }
$csvLabels = array();
$csvPath = __DIR__ . '/../../gui/templates/i18n/' . $locale . '.json';
if (is_file($csvPath)) {
    $decoded = json_decode((string)file_get_contents($csvPath), true);
    if (is_array($decoded)) { $csvLabels = $decoded; }
}
$tplanId = nvpPositiveInt(isset($_GET['tplan_id']) ? $_GET['tplan_id'] : null);
$assertedProjectId = nvpPositiveInt(isset($_GET['tproject_id']) ? $_GET['tproject_id'] : null);
$rawBuild = trim((string)(isset($_GET['build_id']) ? $_GET['build_id'] : '0'));
$rawPlatform = trim((string)(isset($_GET['platform_id']) ? $_GET['platform_id'] : '0'));
$verdictFilter = strtolower(trim((string)(isset($_GET['verdict']) ? $_GET['verdict'] : 'all')));
$detailVersionId = nvpPositiveInt(isset($_GET['tcversion_id']) ? $_GET['tcversion_id'] : null);
$detailPlatformId = nvpPositiveInt(isset($_GET['consistency_platform_id']) ? $_GET['consistency_platform_id'] : null);
if (!preg_match('/^[0-9]+$/', $rawBuild) || !preg_match('/^[0-9]+$/', $rawPlatform)) {
    nvpFail(400, 'invalid_request', 'Invalid filter');
}
if (!in_array($verdictFilter, array('all', 'never_run', 'failed_only',
    'blocked_only', 'mixed_no_pass'), true)) {
    nvpFail(400, 'invalid_request', 'Invalid verdict filter');
}
if ($action === 'detail' && $detailVersionId <= 0) {
    nvpFail(400, 'invalid_request', 'Missing tcversion_id');
}
if ($tplanId <= 0) { nvpFail(400, 'invalid_request', 'Missing or invalid tplan_id'); }

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'testprojects', 'nodes_hierarchy', 'tcversions',
    'builds', 'platforms', 'testplan_platforms', 'testplan_tcversions', 'executions', 'users',
));
$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . $tplanId);
if (!is_array($planRow) || count($planRow) === 0) {
    nvpFail(404, 'tplan_not_found', 'Test plan not found');
}
$owningProjectId = intval($planRow[0]['testproject_id']);
if ($owningProjectId <= 0) { nvpFail(404, 'tplan_not_found', 'Test plan has no owning project'); }
if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $tplanId, true)) {
    tLog('BFF neverpassed: user ' . $userId . ' lacks testplan_metrics' .
         ' on tproject ' . $owningProjectId, 'AUDIT');
    nvpFail(403, 'no_right', 'testplan_metrics right required');
}
if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    nvpFail(404, 'project_mismatch', 'Test plan belongs to another test project');
}
$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $owningProjectId);
if (is_null($planName) || trim((string)$planName) === '' ||
    is_null($projectName) || trim((string)$projectName) === '') {
    nvpFail(404, 'tplan_not_found', 'Test plan not found');
}
$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => nvpDecode((string)$planName),
    'tproject_id' => $owningProjectId,
    'tproject_name' => nvpDecode((string)$projectName),
);

$builds = array();
$buildRs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['builds']} WHERE testproject_id = " . $owningProjectId .
    " AND active = 1 ORDER BY id");
if (is_array($buildRs)) {
    foreach ($buildRs as $b) {
        $builds[] = array('id' => intval($b['id']), 'name' => nvpDecode($b['name']));
    }
}
$platforms = array();
$platformRs = $db->get_recordset(
    "SELECT p.id, p.name FROM {$tbl['platforms']} p" .
    " JOIN {$tbl['testplan_platforms']} tpp ON tpp.platform_id = p.id" .
    " WHERE tpp.testplan_id = " . $tplanId . " ORDER BY p.name");
if (is_array($platformRs)) {
    foreach ($platformRs as $p) {
        $platforms[] = array('id' => intval($p['id']), 'name' => nvpDecode($p['name']));
    }
}
$buildId = intval($rawBuild);
$platformId = intval($rawPlatform);
$knownBuild = ($buildId === 0);
foreach ($builds as $b) { if ($b['id'] === $buildId) { $knownBuild = true; } }
if (!$knownBuild) { nvpFail(400, 'invalid_request', 'build_id does not belong to this project'); }
$knownPlatform = ($platformId === 0);
foreach ($platforms as $p) { if ($p['id'] === $platformId) { $knownPlatform = true; } }
if (!$knownPlatform) { nvpFail(400, 'invalid_request', 'platform_id does not belong to this plan'); }
$filter = array('build_id' => $buildId, 'platform_id' => $platformId, 'verdict' => $verdictFilter);
$filtersPayload = array('builds' => $builds, 'platforms' => $platforms);

if ($action === 'init') {
    nvpOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'filters' => $filtersPayload, 'filter' => $filter));
}

$assignRs = $db->get_recordset(
    "SELECT DISTINCT tcversion_id, platform_id FROM {$tbl['testplan_tcversions']}" .
    " WHERE testplan_id = " . $tplanId);
if (!is_array($assignRs)) { $assignRs = array(); }
$assignPlatforms = array();
foreach ($assignRs as $a) {
    $vid = intval($a['tcversion_id']);
    $assignedPlatformId = intval($a['platform_id']);
    if ($platformId > 0 && $assignedPlatformId !== 0 && $assignedPlatformId !== $platformId) {
        continue;
    }
    if (!isset($assignPlatforms[$vid])) { $assignPlatforms[$vid] = array(); }
    $assignPlatforms[$vid][$assignedPlatformId] = true;
}
$assigned = array();
foreach ($assignPlatforms as $vid => $platformIds) {
    foreach (array_keys($platformIds) as $assignedPlatformId) {
        $assigned[$vid . ':' . intval($assignedPlatformId)] = true;
    }
}

$where = " WHERE e.testplan_id = " . $tplanId;
if ($buildId > 0) { $where .= " AND e.build_id = " . $buildId; }
if ($platformId > 0) { $where .= " AND (e.platform_id = " . $platformId . " OR e.platform_id = 0)"; }
$execRs = $db->get_recordset(
    "SELECT e.id, e.tcversion_id, e.status, e.build_id, e.platform_id," .
    " e.execution_ts, e.tester_id, e.tcversion_number, e.notes" .
    " FROM {$tbl['executions']} e" . $where .
    " ORDER BY e.tcversion_id, e.execution_ts ASC, e.id ASC");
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
foreach (array_keys($assigned) as $key) {
    $parts = explode(':', $key);
    $cases[$key] = nvpEmptyCase(intval($parts[0]));
    $cases[$key]['platform_id'] = intval($parts[1]);
}
foreach ($execRs as $e) {
    $vid = intval($e['tcversion_id']);
    $platformIdRow = intval($e['platform_id']);
    if ($platformIdRow === 0 && isset($assignPlatforms[$vid])) {
        $nonZero = array_filter(array_keys($assignPlatforms[$vid]));
        if (count($nonZero) === 1) { $platformIdRow = intval(reset($nonZero)); }
    }
    $key = $vid . ':' . $platformIdRow;
    if (!isset($cases[$key])) {
        $assigned[$key] = true;
        $cases[$key] = nvpEmptyCase($vid);
        $cases[$key]['platform_id'] = $platformIdRow;
        $cases[$key]['platform_name'] = isset($platformNames[$platformIdRow])
            ? $platformNames[$platformIdRow] : '';
    }
    $item = &$cases[$key];
    $state = nvpStatus($e['status']);
    $ts = (string)($e['execution_ts'] ?? '');
    $testerId = intval($e['tester_id']);
    $buildIdRow = intval($e['build_id']);
    if ($item['first_ts'] === '' || $ts < $item['first_ts']) { $item['first_ts'] = $ts; }
    // Executions arrive ordered by execution_ts, id ascending, so the last one
    // processed is the latest even when two runs share a timestamp.
    $item['last_ts'] = $ts;
    $item['last_status'] = $state;
    $item['runs']++;
    $item[$state]++;
    if (isset($buildNames[$buildIdRow])) { $item['builds'][$buildNames[$buildIdRow]] = true; }
    if (isset($platformNames[$platformIdRow])) { $item['platforms'][$platformNames[$platformIdRow]] = true; }
    $item['tester_latest'][$testerId] = array(
        'tester_id' => $testerId,
        'status' => $state,
        'execution_ts' => $ts,
        'build' => isset($buildNames[$buildIdRow]) ? $buildNames[$buildIdRow] : '',
        'platform' => isset($platformNames[$platformIdRow]) ? $platformNames[$platformIdRow] : '',
        'execution_id' => intval($e['id']),
        'notes' => nvpText($e['notes']),
    );
    if (count($item['evidence']) < 200) {
        $item['evidence'][] = array(
            'execution_id' => intval($e['id']),
            'execution_ts' => $ts,
            'status' => $state,
            'build' => isset($buildNames[$buildIdRow]) ? $buildNames[$buildIdRow] : '',
            'platform' => isset($platformNames[$platformIdRow]) ? $platformNames[$platformIdRow] : '',
            'tester_id' => $testerId,
            'tcversion_number' => intval($e['tcversion_number']),
            'notes' => nvpText($e['notes']),
        );
    }
    unset($item);
}

// Drop synthetic platform_id=0 rows when a real named-platform row exists.
foreach ($cases as $key => $item) {
    if ($item['runs'] > 0 || $item['platform_id'] !== 0) { continue; }
    $vid = intval($item['tcversion_id']);
    foreach ($cases as $other) {
        if (intval($other['tcversion_id']) === $vid && $other['runs'] > 0) {
            unset($cases[$key]);
            break;
        }
    }
}

// Resolve tester display names in one query.
$testerIds = array();
foreach ($cases as $item) {
    foreach (array_keys($item['tester_latest']) as $tid) {
        if (intval($tid) > 0) { $testerIds[intval($tid)] = true; }
    }
}
$testerNames = array();
if (count($testerIds) > 0) {
    $inList = implode(',', array_keys($testerIds));
    $uRs = $db->get_recordset(
        "SELECT id, login, first, last FROM {$tbl['users']} WHERE id IN (" . $inList . ")");
    if (is_array($uRs)) {
        foreach ($uRs as $u) {
            $full = trim((string)$u['first'] . ' ' . (string)$u['last']);
            if ($full === '') { $full = trim((string)$u['login']); }
            $testerNames[intval($u['id'])] = nvpDecode($full);
        }
    }
}
function nvpTesterName($testerNames, $tid)
{
    $tid = intval($tid);
    if ($tid <= 0) { return '-'; }
    return isset($testerNames[$tid]) ? $testerNames[$tid] : ('#' . $tid);
}

$rows = array();
$summary = array(
    'assigned' => 0, 'passed_at_least_once' => 0, 'never_passed' => 0,
    'never_run' => 0, 'failed_only' => 0, 'blocked_only' => 0, 'mixed_no_pass' => 0,
    'executions' => 0, 'failed_runs' => 0, 'blocked_runs' => 0,
    'testers' => 0, 'never_run_pct' => 0.0,
);
$allTesters = array();
foreach ($cases as $item) {
    $vid = intval($item['tcversion_id']);
    $info = nvpVersionInfo($db, $tbl, $vid, $prefix, $versionCache, $pathCache);
    $runs = $item['runs'];
    $summary['assigned']++;
    $summary['executions'] += $runs;
    $summary['failed_runs'] += $item['failed'];
    $summary['blocked_runs'] += $item['blocked'];
    foreach (array_keys($item['tester_latest']) as $tid) {
        if (intval($tid) > 0) { $allTesters[intval($tid)] = true; }
    }
    if ($runs === 0) {
        $verdict = 'never_run';
        $summary['never_run']++;
    } elseif ($item['passed'] > 0) {
        $verdict = 'passed';
        $summary['passed_at_least_once']++;
        continue;
    } elseif ($item['failed'] > 0 && $item['blocked'] > 0) {
        $verdict = 'mixed_no_pass';
        $summary['mixed_no_pass']++;
    } elseif ($item['failed'] > 0) {
        $verdict = 'failed_only';
        $summary['failed_only']++;
    } elseif ($item['blocked'] > 0) {
        $verdict = 'blocked_only';
        $summary['blocked_only']++;
    } else {
        $verdict = 'never_run';
        $summary['never_run']++;
    }
    $summary['never_passed']++;
    foreach ($item['evidence'] as $evIdx => $evRow) {
        $item['evidence'][$evIdx]['tester_name'] =
            nvpTesterName($testerNames, $evRow['tester_id']);
    }
    $testerList = array();
    foreach ($item['tester_latest'] as $tid => $latest) {
        $latest['tester_name'] = nvpTesterName($testerNames, $tid);
        $testerList[] = $latest;
    }
    usort($testerList, function ($a, $b) {
        return strcmp($a['tester_name'], $b['tester_name']);
    });
    $testerDisplay = array();
    foreach ($testerList as $t) {
        $testerDisplay[] = $t['tester_name'] . '=' . $t['status'];
    }
    $buildNamesRow = array_keys($item['builds']);
    sort($buildNamesRow);
    $platformNamesRow = array_keys($item['platforms']);
    sort($platformNamesRow);
    $platformName = (string)$item['platform_name'];
    if ($platformName === '' && intval($item['platform_id']) > 0 &&
        isset($platformNames[intval($item['platform_id'])])) {
        $platformName = $platformNames[intval($item['platform_id'])];
    }
    $rows[] = array(
        'tcversion_id' => $vid,
        'platform_id' => intval($item['platform_id']),
        'platform_name' => $platformName,
        'test_case' => $info['external_id'] . ' ' . $info['tcase_name'] .
            ($platformName !== '' ? ' (' . $platformName . ')' : ''),
        'tcase_name' => $info['tcase_name'],
        'external_id' => $info['external_id'],
        'version' => $info['version'],
        'suite' => $info['path'],
        'runs' => $runs,
        'passed' => $item['passed'],
        'failed' => $item['failed'],
        'blocked' => $item['blocked'],
        'last_status' => $item['last_status'],
        'last_ts' => $item['last_ts'],
        'testers' => $testerList,
        'tester_count' => count($testerList),
        'tester_display' => implode(' | ', $testerDisplay),
        'build_names' => $buildNamesRow,
        'platform_names' => $platformNamesRow,
        'verdict' => $verdict,
        'evidence' => $item['evidence'],
    );
}
$summary['testers'] = count($allTesters);
$summary['never_run_pct'] = nvpPct($summary['never_run'], $summary['assigned']);

$priority = array('mixed_no_pass' => 0, 'failed_only' => 1, 'blocked_only' => 2,
                  'never_run' => 3);
usort($rows, function ($a, $b) use ($priority) {
    $pa = isset($priority[$a['verdict']]) ? $priority[$a['verdict']] : 9;
    $pb = isset($priority[$b['verdict']]) ? $priority[$b['verdict']] : 9;
    if ($pa !== $pb) { return $pa - $pb; }
    $cmp = $b['runs'] - $a['runs'];
    if ($cmp !== 0) { return $cmp; }
    return strcmp($a['test_case'], $b['test_case']);
});

if ($summary['assigned'] === 0) { $verdict = 'no_data'; }
elseif ($summary['never_passed'] === 0) { $verdict = 'healthy'; }
elseif ($summary['failed_only'] + $summary['mixed_no_pass'] > 0) { $verdict = 'at_risk'; }
else { $verdict = 'watch'; }

if ($verdictFilter !== 'all') {
    $filtered = array();
    foreach ($rows as $r) { if ($r['verdict'] === $verdictFilter) { $filtered[] = $r; } }
    $rows = $filtered;
}

if ($action === 'detail') {
    foreach ($cases as $item) {
        if (intval($item['tcversion_id']) !== $detailVersionId) { continue; }
        if (intval($item['platform_id']) !== $detailPlatformId) { continue; }
        if (intval($item['runs']) > 0 && intval($item['passed']) > 0) {
            nvpFail(404, 'test_case_not_found', 'This test case has passed and is not in the report');
        }
        $info = nvpVersionInfo($db, $tbl, $detailVersionId, $prefix, $versionCache, $pathCache);
        $evidence = $item['evidence'];
        foreach ($evidence as $evIdx => $evRow) {
            $evidence[$evIdx]['tester_name'] =
                nvpTesterName($testerNames, $evRow['tester_id']);
        }
        $testerList = array();
        foreach ($item['tester_latest'] as $tid => $latest) {
            $latest['tester_name'] = nvpTesterName($testerNames, $tid);
            $testerList[] = $latest;
        }
        if ($item['runs'] === 0) { $v = 'never_run'; }
        elseif ($item['passed'] > 0) { $v = 'passed'; }
        elseif ($item['failed'] > 0 && $item['blocked'] > 0) { $v = 'mixed_no_pass'; }
        elseif ($item['failed'] > 0) { $v = 'failed_only'; }
        else { $v = 'blocked_only'; }
        $platformName = (string)$item['platform_name'];
        if ($platformName === '' && intval($item['platform_id']) > 0 &&
            isset($platformNames[intval($item['platform_id'])])) {
            $platformName = $platformNames[intval($item['platform_id'])];
        }
        $detailItem = array(
            'tcversion_id' => $detailVersionId,
            'platform_id' => intval($item['platform_id']),
            'platform_name' => $platformName,
            'test_case' => $info['external_id'] . ' ' . $info['tcase_name'] .
                ($platformName !== '' ? ' (' . $platformName . ')' : ''),
            'external_id' => $info['external_id'],
            'version' => $info['version'],
            'suite' => $info['path'],
            'runs' => intval($item['runs']),
            'passed' => intval($item['passed']),
            'failed' => intval($item['failed']),
            'blocked' => intval($item['blocked']),
            'last_status' => $item['last_status'],
            'last_ts' => $item['last_ts'],
            'tester_count' => count($testerList),
            'testers' => $testerList,
            'build_names' => array_keys($item['builds']),
            'platform_names' => array_keys($item['platforms']),
            'verdict' => $v,
        );
        nvpOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                     'item' => $detailItem, 'executions' => $evidence));
    }
    nvpFail(404, 'test_case_not_found', 'Test case is not part of this report');
}

if ($action === 'csv') {
    if (ob_get_level() > 0) { ob_clean(); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="never-passed.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, array(
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.test_case', 'test_case')),
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.suite', 'suite')),
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.platform', 'platform')),
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.version', 'version')),
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.verdict', 'verdict')),
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.runs', 'runs')),
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.failed', 'failed')),
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.blocked', 'blocked')),
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.last_status', 'last_status')),
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.last_ts', 'last_ts')),
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.testers', 'testers')),
        nvpCsvCell(nvpCsvLabel($csvLabels, 'nvp.csv.builds', 'builds')),
    ), ';');
    foreach ($rows as $r) {
        fputcsv($out, array(
            nvpCsvCell($r['test_case']), nvpCsvCell($r['suite']),
            nvpCsvCell($r['platform_name']), $r['version'], $r['verdict'],
            $r['runs'], $r['failed'], $r['blocked'], $r['last_status'],
            nvpCsvCell($r['last_ts']), nvpCsvCell($r['tester_display']),
            nvpCsvCell(implode(' | ', $r['build_names'])),
        ), ';');
    }
    fclose($out);
    exit;
}

nvpOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
             'filter' => $filter, 'filters' => $filtersPayload,
             'summary' => $summary, 'rows' => $rows, 'verdict' => $verdict));
