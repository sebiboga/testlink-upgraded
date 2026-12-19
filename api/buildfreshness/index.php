<?php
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

function bfOut($payload, $code = null)
{
    if ($code !== null) { http_response_code($code); }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function bfFail($code, $message = '', $http = null)
{
    bfOut(array('status' => 'error', 'code' => $code,
                'message' => $message !== '' ? $message : $code), $http);
}

function bfInt($raw)
{
    if ($raw === null || is_array($raw)) { return 0; }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) { return 0; }
    $n = intval($raw);
    return $n > 0 ? $n : 0;
}

function bfDec($s)
{
    return html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function bfRound($v, $d = 1)
{
    return round((float)$v, $d);
}

function bfPct($part, $total)
{
    return $total > 0 ? bfRound(100.0 * $part / $total, 1) : 0.0;
}

function bfCsv($value)
{
    $s = bfDec($value);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    return str_replace(array("\r", "\n"), array(' ', ' '), $s);
}

function bfCsvField($value)
{
    $s = bfDec($value);
    $s = str_replace(array("\r", "\n"), array(' ', ' '), $s);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    return '"' . str_replace('"', '""', $s) . '"';
}

function bfLabel($labels, $key, $fallback)
{
    return isset($labels[$key]) && is_string($labels[$key]) && $labels[$key] !== ''
        ? bfDec($labels[$key]) : $fallback;
}

function bfDays($ts)
{
    $t = is_string($ts) && $ts !== '' ? strtotime($ts) : false;
    if ($t === false) { return null; }
    $d = floor((time() - $t) / 86400);
    return $d < 0 ? 0 : intval($d);
}

function bfVerdict($execCount, $idleDays)
{
    if ($execCount <= 0) { return 'never_run'; }
    if ($idleDays === null) { return 'never_run'; }
    if ($idleDays <= 7) { return 'fresh'; }
    if ($idleDays <= 30) { return 'watch'; }
    if ($idleDays <= 90) { return 'stale'; }
    return 'dormant';
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    bfFail('method_not_allowed', 'Method not allowed', 405);
}

$db = new database(DB_TYPE);
doDBConnect($db);
$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) { bfFail('not_authenticated', 'Not authenticated', 401); }
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) { bfFail('not_authenticated', 'User not found', 401); }

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    bfFail('invalid_request', 'Unknown action', 400);
}

$locale = trim((string)($_GET['locale'] ?? 'en'));
if (!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/', $locale)) { $locale = 'en'; }
$labels = array();
$labelPath = __DIR__ . '/../../gui/templates/i18n/' . $locale . '.json';
if (is_file($labelPath)) {
    $decoded = json_decode((string)file_get_contents($labelPath), true);
    if (is_array($decoded)) { $labels = $decoded; }
}

$tplanId = bfInt($_GET['tplan_id'] ?? null);
$assertedProject = bfInt($_GET['tproject_id'] ?? null);
$rawBuild = trim((string)($_GET['build_id'] ?? '0'));
$rawState = strtolower(trim((string)($_GET['state'] ?? 'all')));
$rawActive = strtolower(trim((string)($_GET['active'] ?? 'all')));
$search = trim(bfDec($_GET['search'] ?? ''));
if (!preg_match('/^[0-9]+$/', $rawBuild)) { bfFail('invalid_parameter', 'Invalid build filter', 400); }
if (!in_array($rawState, array('all', 'never_run', 'fresh', 'watch', 'stale', 'dormant'), true)) {
    bfFail('invalid_parameter', 'Invalid state filter', 400);
}
if (!in_array($rawActive, array('all', 'active', 'closed'), true)) {
    bfFail('invalid_parameter', 'Invalid active filter', 400);
}
if (strlen($search) > 100) { bfFail('invalid_parameter', 'Search term too long', 400); }
$buildId = intval($rawBuild);
if ($tplanId <= 0) { bfFail('invalid_parameter', 'Missing tplan_id', 400); }
if (strlen($search) > 0 && !preg_match('/^[\p{L}\p{N}_ .\-]+$/u', $search)) {
    bfFail('invalid_parameter', 'Invalid search term', 400);
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'testprojects', 'builds', 'executions', 'testplan_tcversions',
    'platforms', 'users', 'nodes_hierarchy',
));
$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . $tplanId);
if (!is_array($planRow) || count($planRow) === 0) {
    bfFail('tplan_not_found', 'Test plan not found', 404);
}
$projectId = intval($planRow[0]['testproject_id']);
if ($projectId <= 0) { bfFail('tplan_not_found', 'Plan has no owning project', 404); }
if (!$user->hasRight($db, 'testplan_metrics', $projectId, $tplanId, true)) {
    tLog('BFF buildfreshness: user ' . intval($userId) .
         ' denied testplan_metrics on tproject ' . $projectId . ' tplan ' . $tplanId, 'AUDIT');
    bfFail('no_right', 'testplan_metrics right required', 403);
}
if ($assertedProject > 0 && $assertedProject !== $projectId) {
    bfFail('project_mismatch', 'Plan belongs to another test project', 404);
}

$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $projectId);
if (is_null($planName) || trim((string)$planName) === '') {
    bfFail('tplan_not_found', 'Test plan not found', 404);
}
$prefix = '';
$pfx = $db->get_recordset("SELECT prefix FROM {$tbl['testprojects']} WHERE id = " . $projectId);
if (is_array($pfx) && count($pfx) > 0) { $prefix = trim((string)$pfx[0]['prefix']); }

$buildRowsRaw = $db->get_recordset(
    "SELECT id, name, active, is_open, creation_ts, release_date, closed_on_date, notes" .
    " FROM {$tbl['builds']} WHERE testproject_id = " . $projectId . " ORDER BY id");
$buildRows = array();
$knownBuilds = array();
if (is_array($buildRowsRaw)) {
    foreach ($buildRowsRaw as $r) {
        $id = intval($r['id']);
        $knownBuilds[$id] = true;
        $buildRows[$id] = array(
            'build_id' => $id,
            'name' => bfDec($r['name']),
            'active' => intval($r['active']) === 1,
            'is_open' => intval($r['is_open']) === 1,
            'creation_ts' => (string)$r['creation_ts'],
            'release_date' => $r['release_date'] === null ? '' : (string)$r['release_date'],
            'closed_on_date' => $r['closed_on_date'] === null ? '' : (string)$r['closed_on_date'],
            'notes' => trim(bfDec($r['notes'])) !== '' ? bfDec($r['notes']) : '',
        );
    }
}
if ($buildId > 0 && !isset($knownBuilds[$buildId])) {
    bfFail('build_not_found', 'Build not found in this project', 404);
}

$agg = array();
$rs = $db->get_recordset(
    "SELECT build_id, COUNT(*) AS executions," .
    " MAX(execution_ts) AS last_execution_ts," .
    " SUM(CASE WHEN status = 'p' THEN 1 ELSE 0 END) AS passed," .
    " SUM(CASE WHEN status = 'f' THEN 1 ELSE 0 END) AS failed," .
    " SUM(CASE WHEN status = 'b' THEN 1 ELSE 0 END) AS blocked," .
    " COUNT(DISTINCT tester_id) AS testers," .
    " COUNT(DISTINCT tcversion_id) AS cases" .
    " FROM {$tbl['executions']} WHERE testplan_id = " . $tplanId .
    " GROUP BY build_id");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $agg[intval($r['build_id'])] = $r;
    }
}

$planCases = 0;
$planLinks = 0;
$rs = $db->get_recordset(
    "SELECT COUNT(DISTINCT tcversion_id) AS cases, COUNT(*) AS links" .
    " FROM {$tbl['testplan_tcversions']} WHERE testplan_id = " . $tplanId);
if (is_array($rs) && count($rs) > 0) {
    $planCases = intval($rs[0]['cases']);
    $planLinks = intval($rs[0]['links']);
}

$rows = array();
foreach ($buildRows as $b) {
    $id = $b['build_id'];
    $a = isset($agg[$id]) ? $agg[$id] : null;
    $execCount = $a === null ? 0 : intval($a['executions']);
    $lastTs = $a === null || $a['last_execution_ts'] === null
        ? '' : (string)$a['last_execution_ts'];
    $reference = $lastTs !== '' ? $lastTs : $b['creation_ts'];
    $idleDays = bfDays($reference);
    $ageDays = bfDays($b['release_date'] !== '' ? $b['release_date'] : $b['creation_ts']);
    $verdict = bfVerdict($execCount, $idleDays);
    $rows[] = array(
        'build_id' => $id,
        'name' => $b['name'],
        'active' => $b['active'],
        'is_open' => $b['is_open'],
        'release_date' => $b['release_date'],
        'closed_on_date' => $b['closed_on_date'],
        'notes' => $b['notes'],
        'creation_ts' => $b['creation_ts'],
        'executions' => $execCount,
        'last_execution_ts' => $lastTs,
        'idle_days' => $idleDays === null ? 0 : $idleDays,
        'age_days' => $ageDays === null ? 0 : $ageDays,
        'passed' => $a === null ? 0 : intval($a['passed']),
        'failed' => $a === null ? 0 : intval($a['failed']),
        'blocked' => $a === null ? 0 : intval($a['blocked']),
        'testers' => $a === null ? 0 : intval($a['testers']),
        'cases' => $a === null ? 0 : intval($a['cases']),
        'pass_rate' => bfPct($a === null ? 0 : intval($a['passed']), $execCount),
        'verdict' => $verdict,
    );
}

$counts = array('never_run' => 0, 'fresh' => 0, 'watch' => 0, 'stale' => 0, 'dormant' => 0);
$totalExec = 0;
$totalPass = 0;
$activeCount = 0;
$idleSum = 0;
$idleMax = 0;
foreach ($rows as $r) {
    $counts[$r['verdict']]++;
    $totalExec += $r['executions'];
    $totalPass += $r['passed'];
    if ($r['active']) { $activeCount++; }
    if ($r['executions'] > 0) {
        $idleSum += $r['idle_days'];
        if ($r['idle_days'] > $idleMax) { $idleMax = $r['idle_days']; }
    }
}
$executedBuilds = count($rows) - $counts['never_run'];
$allVerdict = count($rows) === 0 ? 'no_data'
    : ($totalExec === 0 ? 'no_data'
    : ($counts['dormant'] > 0 ? 'dormant'
    : ($counts['stale'] > 0 ? 'stale'
    : ($counts['watch'] > 0 ? 'watch' : 'fresh'))));

$kpis = array(
    'builds' => count($rows),
    'active_builds' => $activeCount,
    'closed_builds' => count($rows) - $activeCount,
    'never_run' => $counts['never_run'],
    'fresh' => $counts['fresh'],
    'watch' => $counts['watch'],
    'stale' => $counts['stale'],
    'dormant' => $counts['dormant'],
    'executions' => $totalExec,
    'pass_rate' => bfPct($totalPass, $totalExec),
    'avg_idle_days' => $executedBuilds > 0 ? bfRound($idleSum / $executedBuilds, 1) : 0.0,
    'max_idle_days' => $idleMax,
    'assigned_cases' => $planCases,
    'assignment_links' => $planLinks,
);

$filtered = array();
foreach ($rows as $r) {
    if ($rawActive === 'active' && !$r['active']) { continue; }
    if ($rawActive === 'closed' && $r['active']) { continue; }
    if ($buildId > 0 && $r['build_id'] !== $buildId) { continue; }
    if ($rawState !== 'all' && $r['verdict'] !== $rawState) { continue; }
    if ($search !== '' && stripos($r['name'], $search) === false) { continue; }
    $filtered[] = $r;
}

$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => bfDec((string)$planName),
    'tproject_id' => $projectId,
    'tproject_name' => bfDec((string)$projectName),
    'prefix' => $prefix,
);
$buildOptions = array();
foreach ($buildRows as $b) {
    $buildOptions[] = array(
        'id' => $b['build_id'], 'name' => $b['name'], 'active' => $b['active'],
    );
}
$filters = array(
    'states' => array('all', 'never_run', 'fresh', 'watch', 'stale', 'dormant'),
    'active' => array('all', 'active', 'closed'),
    'builds' => $buildOptions,
);
$filterEcho = array(
    'state' => $rawState, 'active' => $rawActive,
    'search' => $search, 'build_id' => $buildId,
);

if ($action === 'init') {
    bfOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                'filters' => $filters, 'filter' => $filterEcho));
}

if ($action === 'csv') {
    $head = array(
        bfLabel($labels, 'bfresh.csvBuild', 'Build'),
        bfLabel($labels, 'bfresh.csvState', 'Build state'),
        bfLabel($labels, 'bfresh.csvVerdict', 'Freshness'),
        bfLabel($labels, 'bfresh.csvExecutions', 'Executions'),
        bfLabel($labels, 'bfresh.csvLastExecution', 'Last execution'),
        bfLabel($labels, 'bfresh.csvIdleDays', 'Idle days'),
        bfLabel($labels, 'bfresh.csvPassRate', 'Pass rate %'),
        bfLabel($labels, 'bfresh.csvTesters', 'Testers'),
        bfLabel($labels, 'bfresh.csvCases', 'Executed cases'),
    );
    $lines = array(implode(';', array_map('bfCsvField', $head)));
    foreach ($filtered as $r) {
        $lines[] = implode(';', array_map('bfCsvField', array(
            $r['name'],
            $r['active'] ? bfLabel($labels, 'bfresh.active', 'Active')
                : bfLabel($labels, 'bfresh.closed', 'Closed'),
            bfLabel($labels, 'bfresh.verdict_' . $r['verdict'], $r['verdict']),
            $r['executions'], $r['last_execution_ts'], $r['idle_days'],
            $r['pass_rate'], $r['testers'], $r['cases'],
        )));
    }
    $csv = "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="build-freshness.csv"');
    echo $csv;
    exit;
}

if ($action === 'detail') {
    if ($buildId <= 0) { bfFail('invalid_parameter', 'Missing build_id', 400); }
    $b = $buildRows[$buildId];
    $a = isset($agg[$buildId]) ? $agg[$buildId] : null;
    $rs = $db->get_recordset(
        "SELECT e.id, e.execution_ts, e.status, e.tester_id, e.platform_id," .
        " e.tcversion_id, u.login, u.first, u.last, p.name AS platform_name," .
        " n.name AS case_name" .
        " FROM {$tbl['executions']} e" .
        " LEFT JOIN {$tbl['users']} u ON u.id = e.tester_id" .
        " LEFT JOIN {$tbl['platforms']} p ON p.id = e.platform_id" .
        " LEFT JOIN {$tbl['nodes_hierarchy']} vn ON vn.id = e.tcversion_id" .
        " LEFT JOIN {$tbl['nodes_hierarchy']} n ON n.id = vn.parent_id" .
        " WHERE e.testplan_id = " . $tplanId . " AND e.build_id = " . $buildId .
        " ORDER BY e.execution_ts DESC, e.id DESC LIMIT 200");
    $history = array();
    if (is_array($rs)) {
        foreach ($rs as $r) {
            $tester = trim((string)$r['first'] . ' ' . (string)$r['last']);
            if ($tester === '') { $tester = (string)$r['login']; }
            $status = (string)$r['status'];
            $history[] = array(
                'execution_id' => intval($r['id']),
                'execution_ts' => (string)$r['execution_ts'],
                'status' => $status === 'p' ? 'passed'
                    : ($status === 'f' ? 'failed'
                    : ($status === 'b' ? 'blocked' : 'not_run')),
                'tester' => bfDec($tester),
                'platform' => bfDec($r['platform_name']),
                'case_name' => bfDec($r['case_name']),
                'tcversion_id' => intval($r['tcversion_id']),
            );
        }
    }
    $summary = null;
    foreach ($rows as $r) { if ($r['build_id'] === $buildId) { $summary = $r; break; } }
    bfOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                'build' => $b, 'summary' => $summary,
                'history' => $history, 'truncated' => count($history) >= 200));
}

bfOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
            'filters' => $filters, 'filter' => $filterEcho,
            'kpis' => $kpis, 'verdict' => $allVerdict,
            'rows' => array_values($filtered), 'total' => count($filtered),
            'unfiltered_total' => count($rows)));
