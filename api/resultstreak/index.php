<?php
/**
 * Test Plan Execution Result Streak BFF (Refs #2139)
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

function rstOut($payload, $code = null)
{
    if ($code !== null) { http_response_code($code); }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function rstFail($httpCode, $code, $message = '')
{
    rstOut(array('status' => 'error', 'code' => $code,
                 'message' => $message !== '' ? $message : $code), $httpCode);
}

function rstPositiveInt($raw)
{
    if ($raw === null || is_array($raw)) { return 0; }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) { return 0; }
    return intval($raw) > 0 ? intval($raw) : 0;
}

function rstDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function rstText($value)
{
    return trim(strip_tags(rstDecode($value)));
}

function rstPct($part, $total)
{
    return $total > 0 ? round(100.0 * $part / $total, 1) : 0.0;
}

function rstCsvCell($value)
{
    $s = rstDecode($value);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    return str_replace(array("\r", "\n"), array(' ', ' '), $s);
}

function rstCsvLabel($labels, $key, $fallback)
{
    return isset($labels[$key]) && is_string($labels[$key]) && $labels[$key] !== ''
        ? rstDecode($labels[$key]) : $fallback;
}

function rstStatus($raw)
{
    $state = strtolower(trim((string)$raw));
    if ($state === 'p') { return 'passed'; }
    if ($state === 'f') { return 'failed'; }
    if ($state === 'b') { return 'blocked'; }
    return 'not_run';
}

function rstPath($db, $tbl, $nodeId, &$cache)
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
        if ($depth > 0 && intval($r['node_type_id']) !== 1) { $parts[] = rstDecode($r['name']); }
        if (intval($r['node_type_id']) === 1 || $parent === $current) { break; }
        $current = $parent;
    }
    $path = implode(' / ', array_reverse($parts));
    $cache[$nodeId] = $path;
    return $path;
}

function rstVersionInfo($db, $tbl, $tcversionId, $prefix, &$cache, &$pathCache)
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
        'tcase_name' => rstDecode($r['tcase_name']),
        'path' => rstPath($db, $tbl, intval($r['tcase_id']), $pathCache),
    );
    $cache[$vid] = $info;
    return $info;
}

function rstEmptyCase($vid)
{
    return array(
        'tcversion_id' => $vid, 'platform_id' => 0, 'platform_name' => '',
        'runs' => 0, 'flips' => 0,
        'passed' => 0, 'failed' => 0, 'blocked' => 0, 'not_run' => 0,
        'current_streak' => 0, 'longest_streak' => 0, 'streak_status' => '',
        'first_status' => '', 'last_status' => '',
        'first_ts' => '', 'last_ts' => '',
        'builds' => array(), 'platforms' => array(), 'testers' => array(),
        'evidence' => array(),
    );
}

$method = strtoupper(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    rstFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);
$userId = isset($_SESSION['userID']) ? intval($_SESSION['userID']) : 0;
if ($userId <= 0) { rstFail(401, 'not_authenticated', 'Not authenticated'); }
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) { rstFail(401, 'not_authenticated', 'User not found'); }

$action = strtolower(trim((string)(isset($_GET['action']) ? $_GET['action'] : 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    rstFail(400, 'invalid_request', 'Unknown action');
}
$locale = trim((string)(isset($_GET['locale']) ? $_GET['locale'] : 'en'));
if (!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/', $locale)) { $locale = 'en'; }
$csvLabels = array();
$csvPath = __DIR__ . '/../../gui/templates/i18n/' . $locale . '.json';
if (is_file($csvPath)) {
    $decoded = json_decode((string)file_get_contents($csvPath), true);
    if (is_array($decoded)) { $csvLabels = $decoded; }
}
$tplanId = rstPositiveInt(isset($_GET['tplan_id']) ? $_GET['tplan_id'] : null);
$assertedProjectId = rstPositiveInt(isset($_GET['tproject_id']) ? $_GET['tproject_id'] : null);
$rawBuild = trim((string)(isset($_GET['build_id']) ? $_GET['build_id'] : '0'));
$rawPlatform = trim((string)(isset($_GET['platform_id']) ? $_GET['platform_id'] : '0'));
$verdictFilter = strtolower(trim((string)(isset($_GET['verdict']) ? $_GET['verdict'] : 'all')));
$detailVersionId = rstPositiveInt(isset($_GET['tcversion_id']) ? $_GET['tcversion_id'] : null);
$detailPlatformId = rstPositiveInt(isset($_GET['streak_platform_id']) ? $_GET['streak_platform_id'] : null);
if (!preg_match('/^[0-9]+$/', $rawBuild) || !preg_match('/^[0-9]+$/', $rawPlatform)) {
    rstFail(400, 'invalid_request', 'Invalid filter');
}
if (!in_array($verdictFilter, array('all', 'hot_streak', 'failure_streak',
    'blocked_streak', 'mixed', 'never_run'), true)) {
    rstFail(400, 'invalid_request', 'Invalid verdict filter');
}
if ($action === 'detail' && $detailVersionId <= 0) {
    rstFail(400, 'invalid_request', 'Missing tcversion_id');
}
if ($tplanId <= 0) { rstFail(400, 'invalid_request', 'Missing or invalid tplan_id'); }

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'testprojects', 'nodes_hierarchy', 'tcversions',
    'builds', 'platforms', 'testplan_platforms', 'testplan_tcversions', 'executions',
));
$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . $tplanId);
if (!is_array($planRow) || count($planRow) === 0) {
    rstFail(404, 'tplan_not_found', 'Test plan not found');
}
$owningProjectId = intval($planRow[0]['testproject_id']);
if ($owningProjectId <= 0) { rstFail(404, 'tplan_not_found', 'Test plan has no owning project'); }
if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $tplanId, true)) {
    tLog('BFF resultstreak: user ' . $userId . ' lacks testplan_metrics' .
         ' on tproject ' . $owningProjectId, 'AUDIT');
    rstFail(403, 'no_right', 'testplan_metrics right required');
}
if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    rstFail(404, 'project_mismatch', 'Test plan belongs to another test project');
}
$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $owningProjectId);
if (is_null($planName) || trim((string)$planName) === '' ||
    is_null($projectName) || trim((string)$projectName) === '') {
    rstFail(404, 'tplan_not_found', 'Test plan not found');
}
$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => rstDecode((string)$planName),
    'tproject_id' => $owningProjectId,
    'tproject_name' => rstDecode((string)$projectName),
);

$builds = array();
$buildRs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['builds']} WHERE testproject_id = " . $owningProjectId .
    " AND active = 1 ORDER BY id");
if (is_array($buildRs)) {
    foreach ($buildRs as $b) {
        $builds[] = array('id' => intval($b['id']), 'name' => rstDecode($b['name']));
    }
}
$platforms = array();
$platformRs = $db->get_recordset(
    "SELECT p.id, p.name FROM {$tbl['platforms']} p" .
    " JOIN {$tbl['testplan_platforms']} tpp ON tpp.platform_id = p.id" .
    " WHERE tpp.testplan_id = " . $tplanId . " ORDER BY p.name");
if (is_array($platformRs)) {
    foreach ($platformRs as $p) {
        $platforms[] = array('id' => intval($p['id']), 'name' => rstDecode($p['name']));
    }
}
$buildId = intval($rawBuild);
$platformId = intval($rawPlatform);
$knownBuild = ($buildId === 0);
foreach ($builds as $b) { if ($b['id'] === $buildId) { $knownBuild = true; } }
if (!$knownBuild) { rstFail(400, 'invalid_request', 'build_id does not belong to this project'); }
$knownPlatform = ($platformId === 0);
foreach ($platforms as $p) { if ($p['id'] === $platformId) { $knownPlatform = true; } }
if (!$knownPlatform) { rstFail(400, 'invalid_request', 'platform_id does not belong to this plan'); }
$filter = array('build_id' => $buildId, 'platform_id' => $platformId, 'verdict' => $verdictFilter);
$filtersPayload = array('builds' => $builds, 'platforms' => $platforms);

if ($action === 'init') {
    rstOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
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
    $cases[$key] = rstEmptyCase(intval($parts[0]));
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
        $cases[$key] = rstEmptyCase($vid);
        $cases[$key]['platform_id'] = $platformIdRow;
        $cases[$key]['platform_name'] = isset($platformNames[$platformIdRow])
            ? $platformNames[$platformIdRow] : '';
    }
    $item = &$cases[$key];
    $state = rstStatus($e['status']);
    $ts = (string)($e['execution_ts'] ?? '');
    if ($item['runs'] > 0 && $item['last_status'] !== $state) { $item['flips']++; }
    if ($item['runs'] > 0 && $item['last_status'] === $state) {
        $item['current_streak']++;
    } else {
        $item['current_streak'] = 1;
        $item['streak_status'] = $state;
    }
    if ($item['current_streak'] > $item['longest_streak']) {
        $item['longest_streak'] = $item['current_streak'];
    }
    $item['first_status'] = $item['runs'] === 0 ? $state : $item['first_status'];
    $item['last_status'] = $state;
    if ($item['first_ts'] === '' || $ts < $item['first_ts']) { $item['first_ts'] = $ts; }
    if ($ts > $item['last_ts']) { $item['last_ts'] = $ts; }
    $item['runs']++;
    $item[$state]++;
    $buildIdRow = intval($e['build_id']);
    if (isset($buildNames[$buildIdRow])) { $item['builds'][$buildNames[$buildIdRow]] = true; }
    if (isset($platformNames[$platformIdRow])) { $item['platforms'][$platformNames[$platformIdRow]] = true; }
    $testerId = intval($e['tester_id']);
    if ($testerId > 0) { $item['testers'][$testerId] = true; }
    $item['evidence'][] = array(
        'execution_id' => intval($e['id']),
        'execution_ts' => $ts,
        'status' => $state,
        'build' => isset($buildNames[$buildIdRow]) ? $buildNames[$buildIdRow] : '',
        'platform' => isset($platformNames[$platformIdRow]) ? $platformNames[$platformIdRow] : '',
        'tester_id' => $testerId,
        'tcversion_number' => intval($e['tcversion_number']),
        'notes' => rstText($e['notes']),
    );
    unset($item);
}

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

$rows = array();
foreach ($cases as $item) {
    $vid = intval($item['tcversion_id']);
    $info = rstVersionInfo($db, $tbl, $vid, $prefix, $versionCache, $pathCache);
    $runs = $item['runs'];
    if ($runs === 0) {
        $verdict = 'never_run';
    } elseif ($item['last_status'] === 'failed' && $item['current_streak'] >= 3) {
        $verdict = 'failure_streak';
    } elseif ($item['last_status'] === 'blocked' && $item['current_streak'] >= 2) {
        $verdict = 'blocked_streak';
    } elseif ($item['last_status'] === 'passed' && $item['current_streak'] >= 3) {
        $verdict = 'hot_streak';
    } else {
        $verdict = 'mixed';
    }
    $buildNamesRow = array_keys($item['builds']);
    sort($buildNamesRow);
    $platformNamesRow = array_keys($item['platforms']);
    sort($platformNamesRow);
    $testers = array_keys($item['testers']);
    sort($testers);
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
        'flips' => $item['flips'],
        'current_streak' => $item['current_streak'],
        'longest_streak' => $item['longest_streak'],
        'streak_status' => $item['streak_status'],
        'passed' => $item['passed'],
        'failed' => $item['failed'],
        'blocked' => $item['blocked'],
        'not_run' => $item['not_run'],
        'pass_rate' => rstPct($item['passed'], $runs),
        'first_status' => $item['first_status'],
        'last_status' => $item['last_status'],
        'first_ts' => $item['first_ts'],
        'last_ts' => $item['last_ts'],
        'build_names' => $buildNamesRow,
        'platform_names' => $platformNamesRow,
        'testers' => $testers,
        'verdict' => $verdict,
        'evidence' => $item['evidence'],
    );
}
$priority = array('failure_streak' => 0, 'blocked_streak' => 1, 'hot_streak' => 2,
                  'mixed' => 3, 'never_run' => 4);
usort($rows, function ($a, $b) use ($priority) {
    $pa = isset($priority[$a['verdict']]) ? $priority[$a['verdict']] : 9;
    $pb = isset($priority[$b['verdict']]) ? $priority[$b['verdict']] : 9;
    if ($pa !== $pb) { return $pa - $pb; }
    $cmp = $b['current_streak'] - $a['current_streak'];
    if ($cmp !== 0) { return $cmp; }
    return strcmp($a['test_case'], $b['test_case']);
});

$summary = array(
    'assigned' => count($rows),
    'executed' => 0,
    'executions' => 0,
    'total_flips' => 0,
    'passed' => 0,
    'failed' => 0,
    'blocked' => 0,
    'hot_streak_cases' => 0,
    'failure_streak_cases' => 0,
    'blocked_streak_cases' => 0,
    'mixed_cases' => 0,
    'never_run' => 0,
    'max_current' => 0,
    'max_longest' => 0,
    'avg_streak' => 0.0,
    'pass_rate' => 0.0,
);
$streakSum = 0;
foreach ($rows as $r) {
    $summary['executions'] += $r['runs'];
    $summary['total_flips'] += $r['flips'];
    $summary['passed'] += $r['passed'];
    $summary['failed'] += $r['failed'];
    $summary['blocked'] += $r['blocked'];
    $verdictKey = $r['verdict'] . '_cases';
    if (isset($summary[$verdictKey])) { $summary[$verdictKey]++; }
    if ($r['verdict'] === 'never_run') { $summary['never_run']++; }
    if ($r['runs'] > 0) { $summary['executed']++; }
    if ($r['current_streak'] > $summary['max_current']) { $summary['max_current'] = $r['current_streak']; }
    if ($r['longest_streak'] > $summary['max_longest']) { $summary['max_longest'] = $r['longest_streak']; }
    $streakSum += $r['current_streak'];
}
$summary['avg_streak'] = $summary['executed'] > 0
    ? round($streakSum / $summary['executed'], 1) : 0.0;
$summary['pass_rate'] = rstPct($summary['passed'], $summary['executions']);
if ($summary['executions'] === 0) { $verdict = 'no_data'; }
elseif ($summary['failure_streak_cases'] > 0) { $verdict = 'at_risk'; }
elseif ($summary['blocked_streak_cases'] > 0) { $verdict = 'watch'; }
elseif ($summary['mixed_cases'] > 0) { $verdict = 'mixed'; }
else { $verdict = 'stable'; }

if ($verdictFilter !== 'all') {
    $filtered = array();
    foreach ($rows as $r) { if ($r['verdict'] === $verdictFilter) { $filtered[] = $r; } }
    $rows = $filtered;
}

if ($action === 'detail') {
    foreach ($rows as $r) {
        if ($r['tcversion_id'] === $detailVersionId &&
            $r['platform_id'] === $detailPlatformId) {
            rstOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                         'item' => $r, 'executions' => $r['evidence']));
        }
    }
    rstFail(404, 'test_case_not_found', 'Test case is not part of this report');
}

if ($action === 'csv') {
    if (ob_get_level() > 0) { ob_clean(); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="execution-result-streak.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, array(
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.test_case', 'test_case')),
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.platform', 'platform')),
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.version', 'version')),
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.suite', 'suite')),
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.runs', 'runs')),
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.current_streak', 'current_streak')),
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.longest_streak', 'longest_streak')),
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.streak_status', 'streak_status')),
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.last_status', 'last_status')),
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.flips', 'flips')),
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.pass_rate', 'pass_rate')),
        rstCsvCell(rstCsvLabel($csvLabels, 'rst.csv.verdict', 'verdict')),
    ), ';');
    foreach ($rows as $r) {
        fputcsv($out, array(
            rstCsvCell($r['test_case']), rstCsvCell($r['platform_name']),
            $r['version'], rstCsvCell($r['suite']),
            $r['runs'], $r['current_streak'], $r['longest_streak'],
            $r['streak_status'], $r['last_status'], $r['flips'], $r['pass_rate'],
            $r['verdict'],
        ), ';');
    }
    fclose($out);
    exit;
}

rstOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
             'filter' => $filter, 'filters' => $filtersPayload,
             'summary' => $summary, 'rows' => $rows, 'verdict' => $verdict));
