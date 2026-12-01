<?php
/**
 * Test Plan Execution Heatmap BFF (Refs #2144)
 *
 * Day-of-week x hour distribution of the executions of one test plan over a
 * trailing window. 1.9.20 only offered a flat execution list, so "when is this
 * plan actually being worked on?" never had an answer.
 *
 * GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]
 * GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&window=D]
 * GET|HEAD ?action=detail&tplan_id=N&bucket=<dow>:<hour>[...]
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

function ehmOut($payload, $code = null)
{
    if ($code !== null) { http_response_code($code); }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function ehmFail($httpCode, $code, $message = '')
{
    ehmOut(array('status' => 'error', 'code' => $code,
                 'message' => $message !== '' ? $message : $code), $httpCode);
}

function ehmPositiveInt($raw)
{
    if ($raw === null || is_array($raw)) { return 0; }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) { return 0; }
    return intval($raw) > 0 ? intval($raw) : 0;
}

function ehmDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function ehmText($value)
{
    return trim(strip_tags(ehmDecode($value)));
}

function ehmPct($part, $total)
{
    return $total > 0 ? round(100.0 * $part / $total, 1) : 0.0;
}

function ehmCsvCell($value)
{
    $s = ehmDecode($value);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    return str_replace(array("\r", "\n"), array(' ', ' '), $s);
}

function ehmCsvLabel($labels, $key, $fallback)
{
    return isset($labels[$key]) && is_string($labels[$key]) && $labels[$key] !== ''
        ? ehmDecode($labels[$key]) : $fallback;
}

function ehmStatus($raw)
{
    $state = strtolower(trim((string)$raw));
    if ($state === 'p') { return 'passed'; }
    if ($state === 'f') { return 'failed'; }
    if ($state === 'b') { return 'blocked'; }
    return 'not_run';
}

$method = strtoupper(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    ehmFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);
$userId = isset($_SESSION['userID']) ? intval($_SESSION['userID']) : 0;
if ($userId <= 0) { ehmFail(401, 'not_authenticated', 'Not authenticated'); }
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) { ehmFail(401, 'not_authenticated', 'User not found'); }

$action = strtolower(trim((string)(isset($_GET['action']) ? $_GET['action'] : 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    ehmFail(400, 'invalid_request', 'Unknown action');
}
$locale = trim((string)(isset($_GET['locale']) ? $_GET['locale'] : 'en'));
if (!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/', $locale)) { $locale = 'en'; }
$csvLabels = array();
$csvPath = __DIR__ . '/../../gui/templates/i18n/' . $locale . '.json';
if (is_file($csvPath)) {
    $decoded = json_decode((string)file_get_contents($csvPath), true);
    if (is_array($decoded)) { $csvLabels = $decoded; }
}
$tplanId = ehmPositiveInt(isset($_GET['tplan_id']) ? $_GET['tplan_id'] : null);
$assertedProjectId = ehmPositiveInt(isset($_GET['tproject_id']) ? $_GET['tproject_id'] : null);
$rawBuild = trim((string)(isset($_GET['build_id']) ? $_GET['build_id'] : '0'));
$rawPlatform = trim((string)(isset($_GET['platform_id']) ? $_GET['platform_id'] : '0'));
$rawWindow = trim((string)(isset($_GET['window']) ? $_GET['window'] : '30'));
$rawBucket = trim((string)(isset($_GET['bucket']) ? $_GET['bucket'] : ''));
if (!preg_match('/^[0-9]+$/', $rawBuild) || !preg_match('/^[0-9]+$/', $rawPlatform) ||
    !preg_match('/^[0-9]+$/', $rawWindow)) {
    ehmFail(400, 'invalid_request', 'Invalid filter');
}
if (!in_array(intval($rawWindow), array(7, 14, 30, 90, 180, 365), true)) {
    ehmFail(400, 'invalid_request', 'Invalid window');
}
$detailDow = 0;
$detailHour = 0;
if ($action === 'detail') {
    if (!preg_match('/^([1-7]):([0-9]|1[0-9]|2[0-3])$/', $rawBucket, $m)) {
        ehmFail(400, 'invalid_request', 'Invalid bucket');
    }
    $detailDow = intval($m[1]);
    $detailHour = intval($m[2]);
}
if ($tplanId <= 0) { ehmFail(400, 'invalid_request', 'Missing or invalid tplan_id'); }

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'testprojects', 'builds', 'platforms', 'testplan_platforms', 'executions',
));
$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . $tplanId);
if (!is_array($planRow) || count($planRow) === 0) {
    ehmFail(404, 'tplan_not_found', 'Test plan not found');
}
$owningProjectId = intval($planRow[0]['testproject_id']);
if ($owningProjectId <= 0) { ehmFail(404, 'tplan_not_found', 'Test plan has no owning project'); }
if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $tplanId, true)) {
    tLog('BFF executionheatmap: user ' . $userId . ' lacks testplan_metrics' .
         ' on tproject ' . $owningProjectId, 'AUDIT');
    ehmFail(403, 'no_right', 'testplan_metrics right required');
}
if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    ehmFail(404, 'project_mismatch', 'Test plan belongs to another test project');
}
$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $owningProjectId);
if (is_null($planName) || trim((string)$planName) === '' ||
    is_null($projectName) || trim((string)$projectName) === '') {
    ehmFail(404, 'tplan_not_found', 'Test plan not found');
}
$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => ehmDecode((string)$planName),
    'tproject_id' => $owningProjectId,
    'tproject_name' => ehmDecode((string)$projectName),
);

$builds = array();
$buildRs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['builds']} WHERE testproject_id = " . $owningProjectId .
    " AND active = 1 ORDER BY id");
if (is_array($buildRs)) {
    foreach ($buildRs as $b) {
        $builds[] = array('id' => intval($b['id']), 'name' => ehmDecode($b['name']));
    }
}
$platforms = array();
$platformRs = $db->get_recordset(
    "SELECT p.id, p.name FROM {$tbl['platforms']} p" .
    " JOIN {$tbl['testplan_platforms']} tpp ON tpp.platform_id = p.id" .
    " WHERE tpp.testplan_id = " . $tplanId . " ORDER BY p.name");
if (is_array($platformRs)) {
    foreach ($platformRs as $p) {
        $platforms[] = array('id' => intval($p['id']), 'name' => ehmDecode($p['name']));
    }
}
$buildId = intval($rawBuild);
$platformId = intval($rawPlatform);
$windowDays = intval($rawWindow);
$knownBuild = ($buildId === 0);
foreach ($builds as $b) { if ($b['id'] === $buildId) { $knownBuild = true; } }
if (!$knownBuild) { ehmFail(400, 'invalid_request', 'build_id does not belong to this project'); }
$knownPlatform = ($platformId === 0);
foreach ($platforms as $p) { if ($p['id'] === $platformId) { $knownPlatform = true; } }
if (!$knownPlatform) { ehmFail(400, 'invalid_request', 'platform_id does not belong to this plan'); }
$filter = array('build_id' => $buildId, 'platform_id' => $platformId, 'window' => $windowDays);
$filtersPayload = array('builds' => $builds, 'platforms' => $platforms,
                        'windows' => array(7, 14, 30, 90, 180, 365));

if ($action === 'init') {
    ehmOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'filters' => $filtersPayload, 'filter' => $filter));
}

$buildNames = array();
foreach ($builds as $b) { $buildNames[$b['id']] = $b['name']; }
$platformNames = array();
foreach ($platforms as $p) { $platformNames[$p['id']] = $p['name']; }

$now = time();
$windowStart = $now - ($windowDays * 86400);
$where = " WHERE e.testplan_id = " . $tplanId .
         " AND e.execution_ts >= FROM_UNIXTIME(" . $windowStart . ")";
if ($buildId > 0) { $where .= " AND e.build_id = " . $buildId; }
if ($platformId > 0) { $where .= " AND (e.platform_id = " . $platformId . " OR e.platform_id = 0)"; }
$execRs = $db->get_recordset(
    "SELECT e.id, e.status, e.build_id, e.platform_id, e.execution_ts, e.tester_id" .
    " FROM {$tbl['executions']} e" . $where .
    " ORDER BY e.execution_ts ASC, e.id ASC");
if (!is_array($execRs)) { $execRs = array(); }

$dows = array(1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat', 7 => 'sun');
$cells = array();
$dowTotals = array();
$hourTotals = array();
for ($d = 1; $d <= 7; $d++) {
    $dowTotals[$d] = array('total' => 0, 'passed' => 0, 'failed' => 0, 'blocked' => 0);
    for ($h = 0; $h <= 23; $h++) {
        $cells[$d][$h] = array('dow' => $d, 'hour' => $h,
            'total' => 0, 'passed' => 0, 'failed' => 0, 'blocked' => 0);
    }
}
for ($h = 0; $h <= 23; $h++) {
    $hourTotals[$h] = array('total' => 0, 'passed' => 0, 'failed' => 0, 'blocked' => 0);
}

$testers = array();
$activeDays = array();
$bucketRows = array();
$total = 0;
$passed = 0;
$failed = 0;
$blocked = 0;
$peakCell = 0;
$peakDow = 0;
$peakHour = 0;
foreach ($execRs as $e) {
    $ts = trim((string)(isset($e['execution_ts']) ? $e['execution_ts'] : ''));
    $time = $ts !== '' ? strtotime($ts) : false;
    if ($time === false) { continue; }
    $dow = intval(date('N', $time));
    $hour = intval(date('G', $time));
    if ($dow < 1 || $dow > 7 || $hour < 0 || $hour > 23) { continue; }
    $state = ehmStatus($e['status']);
    $cell = &$cells[$dow][$hour];
    $cell['total']++;
    if ($state === 'passed' || $state === 'failed' || $state === 'blocked') {
        $cell[$state]++;
        $dowTotals[$dow][$state]++;
        $hourTotals[$hour][$state]++;
        if ($state === 'passed') { $passed++; }
        elseif ($state === 'failed') { $failed++; }
        else { $blocked++; }
    }
    $dowTotals[$dow]['total']++;
    $hourTotals[$hour]['total']++;
    $total++;
    $activeDays[date('Y-m-d', $time)] = true;
    $testerId = intval($e['tester_id']);
    if ($testerId > 0) { $testers[$testerId] = true; }
    if ($cell['total'] > $peakCell) {
        $peakCell = $cell['total'];
        $peakDow = $dow;
        $peakHour = $hour;
    }
    $buildIdRow = intval($e['build_id']);
    $platformIdRow = intval($e['platform_id']);
    $bucketRows[] = array(
        'execution_id' => intval($e['id']),
        'execution_ts' => $ts,
        'status' => $state,
        'dow' => $dow,
        'hour' => $hour,
        'build' => isset($buildNames[$buildIdRow]) ? $buildNames[$buildIdRow] : '',
        'platform' => isset($platformNames[$platformIdRow]) ? $platformNames[$platformIdRow] : '',
        'tester_id' => $testerId,
    );
    unset($cell);
}

$busiestDow = 0;
$busiestDowName = '';
foreach ($dowTotals as $d => $t) {
    if ($t['total'] > $busiestDow || ($busiestDow === 0 && $t['total'] > 0)) {
        $busiestDow = $t['total'];
        $busiestDowName = $dows[$d];
    }
}
$busiestHour = 0;
$busiestHourTotal = 0;
foreach ($hourTotals as $h => $t) {
    if ($t['total'] > $busiestHourTotal) {
        $busiestHourTotal = $t['total'];
        $busiestHour = $h;
    }
}

$matrix = array();
for ($d = 1; $d <= 7; $d++) {
    $rowCells = array();
    for ($h = 0; $h <= 23; $h++) {
        $rowCells[] = $cells[$d][$h];
    }
    $matrix[] = array('dow' => $d, 'label' => $dows[$d],
                      'total' => $dowTotals[$d]['total'],
                      'passed' => $dowTotals[$d]['passed'],
                      'failed' => $dowTotals[$d]['failed'],
                      'blocked' => $dowTotals[$d]['blocked'],
                      'cells' => $rowCells);
}
$hoursPayload = array();
for ($h = 0; $h <= 23; $h++) {
    $hoursPayload[] = array('hour' => $h,
        'total' => $hourTotals[$h]['total'],
        'passed' => $hourTotals[$h]['passed'],
        'failed' => $hourTotals[$h]['failed'],
        'blocked' => $hourTotals[$h]['blocked']);
}

$activeDayCount = count($activeDays);
$avgPerActiveDay = $activeDayCount > 0 ? round($total / $activeDayCount, 1) : 0.0;
$avgPerDay = $windowDays > 0 ? round($total / $windowDays, 1) : 0.0;
$peakShare = ehmPct($peakCell, $total);
$summary = array(
    'executions' => $total,
    'passed' => $passed,
    'failed' => $failed,
    'blocked' => $blocked,
    'pass_rate' => ehmPct($passed, $total),
    'active_days' => $activeDayCount,
    'window' => $windowDays,
    'avg_per_day' => $avgPerDay,
    'avg_per_active_day' => $avgPerActiveDay,
    'testers' => count($testers),
    'peak_cell' => $peakCell,
    'peak_dow' => $peakDow,
    'peak_hour' => $peakHour,
    'peak_share' => $peakShare,
    'busiest_dow' => $busiestDowName,
    'busiest_dow_total' => $busiestDow,
    'busiest_hour' => $busiestHour,
    'busiest_hour_total' => $busiestHourTotal,
    'cells_with_activity' => 0,
);
foreach ($cells as $d => $row) {
    foreach ($row as $c) {
        if ($c['total'] > 0) { $summary['cells_with_activity']++; }
    }
}
if ($total === 0) { $verdict = 'no_data'; }
elseif ($total >= 10 && $peakShare >= 35.0) { $verdict = 'spiky'; }
elseif ($avgPerDay > 5.0) { $verdict = 'heavy'; }
elseif ($avgPerDay >= 1.0) { $verdict = 'balanced'; }
else { $verdict = 'quiet'; }

if ($action === 'detail') {
    $matches = array();
    $detailTotal = 0;
    foreach ($bucketRows as $b) {
        if ($b['dow'] === $detailDow && $b['hour'] === $detailHour) {
            $detailTotal++;
            if (count($matches) < 200) { $matches[] = $b; }
        }
    }
    ehmOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'bucket' => array('dow' => $detailDow, 'hour' => $detailHour),
                 'total' => $detailTotal, 'truncated' => ($detailTotal > 200),
                 'executions' => $matches));
}

if ($action === 'csv') {
    if (ob_get_level() > 0) { ob_clean(); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="execution-heatmap.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, array(
        ehmCsvCell(ehmCsvLabel($csvLabels, 'ehm.csv.dow', 'day_of_week')),
        ehmCsvCell(ehmCsvLabel($csvLabels, 'ehm.csv.hour', 'hour')),
        ehmCsvCell(ehmCsvLabel($csvLabels, 'ehm.csv.executions', 'executions')),
        ehmCsvCell(ehmCsvLabel($csvLabels, 'ehm.csv.passed', 'passed')),
        ehmCsvCell(ehmCsvLabel($csvLabels, 'ehm.csv.failed', 'failed')),
        ehmCsvCell(ehmCsvLabel($csvLabels, 'ehm.csv.blocked', 'blocked')),
    ), ';');
    foreach ($matrix as $row) {
        foreach ($row['cells'] as $c) {
            if ($c['total'] === 0) { continue; }
            fputcsv($out, array(
                ehmCsvCell(ehmCsvLabel($csvLabels, 'ehm.dow.' . $row['label'], $row['label'])),
                sprintf('%02d:00', $c['hour']),
                $c['total'], $c['passed'], $c['failed'], $c['blocked'],
            ), ';');
        }
    }
    fclose($out);
    exit;
}

ehmOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
             'filter' => $filter, 'filters' => $filtersPayload,
             'summary' => $summary, 'verdict' => $verdict,
             'matrix' => $matrix, 'hours' => $hoursPayload));
