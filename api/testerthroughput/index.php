<?php
/**
 * Test Plan Tester Execution Throughput report - BFF (Refs #2158).
 *
 * Net-new read-only modern screen (gui/templates/results/testerThroughput.html).
 * TestLink's testerWorkload report (#1977) answers "how much is ASSIGNED to each
 * tester"; it does not answer "how much did each tester actually EXECUTE over
 * time". This report is execution-centric: it measures the execution OUTPUT per
 * tester of one test plan - first runs vs re-runs, result split, active days,
 * average executions per active day, peak day, timed duration and last activity -
 * and labels each tester idle / low / steady / high.
 *
 * Semantics:
 *   - the scope is the executions of the addressed test plan (optionally one
 *     build and/or one platform), restricted to versions still linked to the
 *     plan through `testplan_tcversions` (a platform_id = 0 link matches every
 *     platform, exactly like the execution engine).
 *   - a FIRST RUN is the first (chronological) execution of a
 *     (tcversion_id, platform_id, build_id) triple inside the scope; every later
 *     execution of the same triple is a RE-RUN.
 *   - a tester row exists when the user executed something in scope OR has an
 *     active assignment (type = 1, status not closed/completed) for the plan,
 *     so idle assignees are visible next to productive ones.
 *   - durations use `executions.execution_duration` (minutes); zero/null are
 *     "untimed" and excluded from the duration averages.
 *
 * Actions
 *   GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]
 *       -> context (plan / project) + build and platform filters
 *   GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&tester_id=U]
 *       -> summary KPIs + one row per tester
 *   GET|HEAD ?action=detail&tplan_id=N&tester_id=U[&tproject_id=P][&build_id=B][&platform_id=PL]
 *       -> one tester's counters + a capped (200) newest-execution history
 *   GET|HEAD ?action=csv&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&locale=LL]
 *       -> localized UTF-8 CSV (BOM + ';' + formula guard) of the report rows
 *
 * Security: session authentication, the shared BFF same-origin guard and the
 * `testplan_metrics` right on the OWNING test project (getAccess = true). The
 * client supplied tproject_id is only an ASSERTION: it is compared with the
 * plan's owning project and never used to widen a query. Denials are logged at
 * AUDIT; invalid/mismatched/unauthenticated requests get stable 400/401/403/404/
 * 405 codes.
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

/** Single JSON exit point. */
function ttpOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload);
    exit;
}

function ttpFail($httpCode, $code, $message = '')
{
    ttpOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

/** Strict positive integer reader - "1abc", "1.9", "-3" and "" are all refused. */
function ttpPositiveInt($raw)
{
    if ($raw === null || is_array($raw)) {
        return 0;
    }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) {
        return 0;
    }
    $n = intval($raw);
    return ($n > 0) ? $n : 0;
}

function ttpDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function ttpRound($value, $decimals = 1)
{
    return round((float)$value, $decimals);
}

function ttpPct($part, $total)
{
    return ($total > 0) ? ttpRound(100.0 * $part / $total, 1) : 0.0;
}

function ttpStatus($letter)
{
    switch ((string)$letter) {
        case 'p': return 'passed';
        case 'f': return 'failed';
        case 'b': return 'blocked';
    }
    return 'not_run';
}

function ttpCsvCell($value)
{
    $s = ttpDecode($value);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    return str_replace(array("\r", "\n"), array(' ', ' '), $s);
}

function ttpCsvLabel($labels, $key, $fallback)
{
    return isset($labels[$key]) && is_string($labels[$key]) && $labels[$key] !== ''
        ? ttpDecode($labels[$key]) : $fallback;
}

/** Resolve a tcversion to its external id / name / latest version / suite path. */
function ttpVersionInfo($db, $tbl, $tcversionId, $prefix, &$cache, &$pathCache)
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
    $parts = array();
    $current = intval($r['tcase_id']);
    for ($depth = 0; $depth < 12 && $current > 0; $depth++) {
        $pathRow = $db->get_recordset(
            "SELECT id, name, parent_id, node_type_id FROM {$tbl['nodes_hierarchy']}" .
            " WHERE id = " . $current);
        if (!is_array($pathRow) || count($pathRow) === 0) { break; }
        $p = $pathRow[0];
        $parent = intval($p['parent_id']);
        if ($depth > 0 && intval($p['node_type_id']) !== 1) { $parts[] = ttpDecode($p['name']); }
        if (intval($p['node_type_id']) === 1 || $parent === $current) { break; }
        $current = $parent;
    }
    $info = array(
        'version' => intval($r['version']),
        'external_id' => ($prefix !== '' ? $prefix . '-' : '') . intval($r['tc_external_id']),
        'tcase_name' => ttpDecode($r['tcase_name']),
        'path' => implode(' / ', array_reverse($parts)),
    );
    $cache[$vid] = $info;
    $pathCache[$vid] = $info['path'];
    return $info;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    ttpFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    ttpFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    ttpFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    ttpFail(400, 'invalid_request', 'Unknown action');
}

$locale = trim((string)($_GET['locale'] ?? 'en'));
if (!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/', $locale)) { $locale = 'en'; }
$csvLabels = array();
$csvPath = __DIR__ . '/../../gui/templates/i18n/' . $locale . '.json';
if (is_file($csvPath)) {
    $decoded = json_decode((string)file_get_contents($csvPath), true);
    if (is_array($decoded)) { $csvLabels = $decoded; }
}

$tplanId = ttpPositiveInt($_GET['tplan_id'] ?? null);
$assertedProjectId = ttpPositiveInt($_GET['tproject_id'] ?? null);
$rawBuild = trim((string)($_GET['build_id'] ?? '0'));
$rawPlatform = trim((string)($_GET['platform_id'] ?? '0'));
$testerFilter = ($action === 'detail') ? ttpPositiveInt($_GET['tester_id'] ?? null) : 0;
if (!preg_match('/^[0-9]+$/', $rawBuild) || !preg_match('/^[0-9]+$/', $rawPlatform)) {
    ttpFail(400, 'invalid_request', 'Invalid filter');
}
$buildId = intval($rawBuild);
$platformId = intval($rawPlatform);

if ($tplanId <= 0) {
    ttpFail(400, 'invalid_request', 'Missing or invalid tplan_id');
}

// Order of operations:
//   1. resolve the plan -> opaque 404 when it does not exist or has no owner
//   2. check the right on the OWNING project (getAccess = true)
//   3. only then honour the client's tproject_id assertion
$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'builds', 'platforms', 'testplan_tcversions', 'tcversions',
    'nodes_hierarchy', 'executions', 'testprojects', 'user_assignments', 'users',
));
$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . intval($tplanId));

if (!is_array($planRow) || count($planRow) === 0) {
    ttpFail(404, 'tplan_not_found', 'Test plan not found');
}

$plan = $planRow[0];
$owningProjectId = intval($plan['testproject_id']);
if ($owningProjectId <= 0) {
    ttpFail(404, 'tplan_not_found', 'Test plan has no owning test project');
}

if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $tplanId, true)) {
    tLog('BFF testerthroughput: user ' . intval($userId) .
         ' has no testplan_metrics right on tproject ' . $owningProjectId .
         ' (tplan ' . $tplanId . ')', 'AUDIT');
    ttpFail(403, 'no_right', 'testplan_metrics right required');
}

if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    ttpFail(404, 'project_mismatch', 'Test plan belongs to another test project');
}

$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $owningProjectId);
if (is_null($planName) || trim((string)$planName) === '') {
    ttpFail(404, 'tplan_not_found', 'Test plan not found');
}

$prefix = '';
$pRs = $db->get_recordset(
    "SELECT prefix FROM {$tbl['testprojects']} WHERE id = " . intval($owningProjectId));
if (is_array($pRs) && count($pRs) > 0) {
    $prefix = trim((string)$pRs[0]['prefix']);
}

// ---------------------------------------------------------------------------
// Filters: builds / platforms belonging to the OWNING project.
// ---------------------------------------------------------------------------
$builds = array();
$rs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['builds']} WHERE testproject_id = " . intval($owningProjectId) .
    " AND active = 1 ORDER BY id");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $builds[] = array('id' => intval($r['id']), 'name' => ttpDecode($r['name']));
    }
}
if ($buildId > 0) {
    $known = false;
    foreach ($builds as $b) {
        if ($b['id'] === $buildId) { $known = true; break; }
    }
    if (!$known) {
        ttpFail(400, 'invalid_request', 'build_id does not belong to this test project');
    }
}

$platforms = array();
$rp = $db->get_recordset(
    "SELECT id, name FROM {$tbl['platforms']} WHERE testproject_id = " . intval($owningProjectId) .
    " ORDER BY name");
if (is_array($rp)) {
    foreach ($rp as $r) {
        $platforms[] = array('id' => intval($r['id']), 'name' => ttpDecode($r['name']));
    }
}
if ($platformId > 0) {
    $known = false;
    foreach ($platforms as $p) {
        if ($p['id'] === $platformId) { $known = true; break; }
    }
    if (!$known) {
        ttpFail(400, 'invalid_request', 'platform_id does not belong to this test project');
    }
}

$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => ttpDecode((string)$planName),
    'tproject_id' => $owningProjectId,
    'tproject_name' => ttpDecode((string)$projectName),
);
$filters = array('builds' => $builds, 'platforms' => $platforms);
$filterEcho = array('build_id' => $buildId, 'platform_id' => $platformId);

if ($action === 'init') {
    ttpOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
        'filter' => $filterEcho,
    ));
}

// ---------------------------------------------------------------------------
// Load executions in scope ONCE (also used for detail / csv).
// ---------------------------------------------------------------------------
$nowRs = $db->get_recordset("SELECT UNIX_TIMESTAMP(NOW()) AS now_ts");
$now = (is_array($nowRs) && count($nowRs) > 0) ? intval($nowRs[0]['now_ts']) : time();

$execSql =
    "SELECT e.id, e.tester_id, e.status, e.execution_ts, e.tcversion_id," .
    " e.build_id, e.platform_id, e.execution_duration, e.notes" .
    " FROM {$tbl['executions']} e WHERE e.testplan_id = " . intval($tplanId) .
    " AND EXISTS (SELECT 1 FROM {$tbl['testplan_tcversions']} tpt" .
    "             WHERE tpt.testplan_id = " . intval($tplanId) .
    "               AND tpt.tcversion_id = e.tcversion_id" .
    "               AND (tpt.platform_id = 0 OR tpt.platform_id = e.platform_id))";
if ($buildId > 0) {
    $execSql .= " AND e.build_id = " . intval($buildId);
}
if ($platformId > 0) {
    $execSql .= " AND e.platform_id = " . intval($platformId);
}
$execSql .= " ORDER BY e.execution_ts, e.id";
$execRs = $db->get_recordset($execSql);

$perUser = array();
$seenTriple = array();
$detailEvents = array();
$allDays = array();
$summary = array(
    'testers' => 0,
    'active_testers' => 0,
    'idle_testers' => 0,
    'executions' => 0,
    'first_runs' => 0,
    're_runs' => 0,
    'rerun_pct' => 0.0,
    'passed' => 0,
    'failed' => 0,
    'blocked' => 0,
    'pass_rate' => 0.0,
    'active_days' => 0,
    'avg_per_day' => 0.0,
    'peak_count' => 0,
    'peak_day' => '',
    'timed_pct' => 0.0,
);

/** Lazily create one per-tester accumulator. */
function ttpTester(&$perUser, $uid)
{
    if (!isset($perUser[$uid])) {
        $perUser[$uid] = array(
            'executions' => 0, 'first_runs' => 0, 're_runs' => 0,
            'passed' => 0, 'failed' => 0, 'blocked' => 0, 'not_run' => 0,
            'days' => array(), 'day_counts' => array(), 'assigned' => 0,
            'first_ts' => '', 'last_ts' => '',
            'timed' => 0, 'duration_total' => 0.0, 'duration_max' => 0.0,
        );
    }
}

$testerEvents = array();
if (is_array($execRs)) {
    foreach ($execRs as $e) {
        $uid = intval($e['tester_id']);
        if ($uid <= 0) { continue; }

        $tcv = intval($e['tcversion_id']);
        $plat = intval($e['platform_id']);
        $ebuild = intval($e['build_id']);
        $triple = $tcv . '|' . $plat . '|' . $ebuild;
        $isFirst = !isset($seenTriple[$triple]);
        $seenTriple[$triple] = true;

        $ts = (string)$e['execution_ts'];
        $day = ($ts !== '' && strtotime($ts) !== false) ? date('Y-m-d', strtotime($ts)) : substr($ts, 0, 10);
        $st = ttpStatus($e['status']);
        $dur = ($e['execution_duration'] !== null) ? (float)$e['execution_duration'] : 0.0;

        ttpTester($perUser, $uid);
        $u =& $perUser[$uid];
        $u['executions']++;
        if ($isFirst) { $u['first_runs']++; } else { $u['re_runs']++; }
        $u[$st]++;
        if ($day !== '') {
            $u['days'][$day] = true;
            $u['day_counts'][$day] = ($u['day_counts'][$day] ?? 0) + 1;
            $allDays[$day] = true;
        }
        if ($u['first_ts'] === '' || $ts < $u['first_ts']) { $u['first_ts'] = $ts; }
        if ($u['last_ts'] === '' || $ts > $u['last_ts']) { $u['last_ts'] = $ts; }
        if ($dur > 0) {
            $u['timed']++;
            $u['duration_total'] += $dur;
            if ($dur > $u['duration_max']) { $u['duration_max'] = $dur; }
        }
        unset($u);

        $summary['executions']++;
        if ($isFirst) { $summary['first_runs']++; } else { $summary['re_runs']++; }
        $summary[$st]++;

        if ($action === 'detail' && $testerFilter > 0 && $uid === $testerFilter) {
            $testerEvents[] = array(
                'execution_id' => intval($e['id']),
                'tcversion_id' => $tcv,
                'platform_id' => $plat,
                'build_id' => $ebuild,
                'status' => $st,
                'execution_ts' => $ts,
                'duration' => $dur > 0 ? ttpRound($dur, 2) : 0,
                'first_run' => $isFirst,
                'notes' => ttpDecode($e['notes']),
            );
        }
    }
}

// Active assignments: used to surface idle assignees and to annotate rows.
$assignSql =
    "SELECT ua.user_id, ua.build_id, tpt.platform_id " .
    "FROM {$tbl['user_assignments']} ua " .
    "JOIN {$tbl['testplan_tcversions']} tpt ON tpt.id = ua.feature_id " .
    "WHERE ua.type = 1 AND COALESCE(ua.status, 1) NOT IN (2, 3)" .
    " AND tpt.testplan_id = " . intval($tplanId);
if ($platformId > 0) {
    $assignSql .= " AND tpt.platform_id = " . intval($platformId);
}
if ($buildId > 0) {
    $assignSql .= " AND (ua.build_id = 0 OR ua.build_id = " . intval($buildId) . ")";
}
$assignRs = $db->get_recordset($assignSql);
if (is_array($assignRs)) {
    foreach ($assignRs as $a) {
        $uid = intval($a['user_id']);
        if ($uid <= 0) { continue; }
        ttpTester($perUser, $uid);
        $perUser[$uid]['assigned']++;
    }
}

if ($action === 'detail' && $testerFilter <= 0) {
    ttpFail(400, 'invalid_request', 'Missing tester_id');
}

// User display names.
$userIds = array_map('intval', array_keys($perUser));
if ($testerFilter > 0 && !in_array($testerFilter, $userIds, true)) {
    $userIds[] = $testerFilter;
}
$names = array();
if (count($userIds) > 0) {
    $inList = implode(',', array_unique($userIds));
    $uRs = $db->get_recordset(
        "SELECT id, login, first, last FROM {$tbl['users']} WHERE id IN (" . $inList . ")");
    if (is_array($uRs)) {
        foreach ($uRs as $r) {
            $display = trim(ttpDecode(trim((string)$r['first']) . ' ' . trim((string)$r['last'])));
            if ($display === '') { $display = ttpDecode($r['login']); }
            $names[intval($r['id'])] = array(
                'display' => $display,
                'login' => ttpDecode($r['login']),
            );
        }
    }
}

function ttpVerdict($exec, $avgPerDay)
{
    if ($exec <= 0) { return 'idle'; }
    if ($avgPerDay >= 5.0) { return 'high'; }
    if ($exec < 5 || $avgPerDay < 2.0) { return 'low'; }
    return 'steady';
}

$rows = array();
foreach ($perUser as $uid => $u) {
    if ($testerFilter > 0 && intval($uid) !== $testerFilter) { continue; }
    $activeDays = count($u['days']);
    $avgPerDay = $activeDays > 0 ? ttpRound($u['executions'] / $activeDays, 1) : 0.0;
    $peakDay = '';
    $peakCount = 0;
    foreach ($u['day_counts'] as $d => $c) {
        if ($c > $peakCount || ($c === $peakCount && ($peakDay === '' || strcmp($d, $peakDay) < 0))) {
            $peakDay = $d; $peakCount = $c;
        }
    }
    $rows[] = array(
        'tester_id' => intval($uid),
        'display_name' => $names[intval($uid)]['display'] ?? ('#' . intval($uid)),
        'login' => $names[intval($uid)]['login'] ?? '',
        'assigned' => $u['assigned'],
        'executions' => $u['executions'],
        'first_runs' => $u['first_runs'],
        're_runs' => $u['re_runs'],
        'rerun_pct' => ttpPct($u['re_runs'], $u['executions']),
        'passed' => $u['passed'],
        'failed' => $u['failed'],
        'blocked' => $u['blocked'],
        'not_run' => $u['not_run'],
        'pass_rate' => ttpPct($u['passed'], $u['executions']),
        'active_days' => $activeDays,
        'avg_per_day' => $avgPerDay,
        'peak_day' => $peakDay,
        'peak_count' => $peakCount,
        'timed' => $u['timed'],
        'duration_total' => ttpRound($u['duration_total'], 1),
        'duration_avg' => $u['timed'] > 0 ? ttpRound($u['duration_total'] / $u['timed'], 1) : 0.0,
        'duration_max' => ttpRound($u['duration_max'], 1),
        'first_ts' => $u['first_ts'],
        'last_ts' => $u['last_ts'],
        'verdict' => ttpVerdict($u['executions'], $avgPerDay),
    );
}

usort($rows, function ($a, $b) {
    if ($a['executions'] === $b['executions']) {
        return strcmp($a['display_name'], $b['display_name']);
    }
    return ($a['executions'] < $b['executions']) ? 1 : -1;
});

if ($action === 'detail') {
    if (!isset($perUser[$testerFilter])) {
        ttpFail(404, 'tester_not_found', 'Tester is not part of this report');
    }
    $row = null;
    foreach ($rows as $r) {
        if ($r['tester_id'] === $testerFilter) { $row = $r; break; }
    }
    if ($row === null) {
        ttpFail(404, 'tester_not_found', 'Tester is not part of this report');
    }
    // Newest first, capped at 200, with resolved case/build/platform context.
    usort($testerEvents, function ($a, $b) {
        if ($a['execution_ts'] === $b['execution_ts']) {
            return $b['execution_id'] - $a['execution_id'];
        }
        return strcmp($b['execution_ts'], $a['execution_ts']);
    });
    $testerEvents = array_slice($testerEvents, 0, 200);

    $buildNames = array();
    foreach ($builds as $b) { $buildNames[$b['id']] = $b['name']; }
    $platformNames = array();
    foreach ($platforms as $p) { $platformNames[$p['id']] = $p['name']; }

    $versionCache = array();
    $pathCache = array();
    foreach ($testerEvents as $i => $ev) {
        $info = ttpVersionInfo($db, $tbl, $ev['tcversion_id'], $prefix, $versionCache, $pathCache);
        $testerEvents[$i]['test_case'] = trim($info['external_id'] . ' ' . $info['tcase_name']);
        $testerEvents[$i]['external_id'] = $info['external_id'];
        $testerEvents[$i]['tcase_name'] = $info['tcase_name'];
        $testerEvents[$i]['suite'] = $info['path'];
        $testerEvents[$i]['version'] = $info['version'];
        $testerEvents[$i]['build'] = $buildNames[$ev['build_id']] ?? '';
        $testerEvents[$i]['platform'] = $platformNames[$ev['platform_id']] ?? '';
    }

    ttpOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
        'filter' => $filterEcho,
        'item' => $row,
        'executions' => $testerEvents,
    ));
}

$summary['testers'] = count($rows);
foreach ($rows as $r) {
    if ($r['executions'] > 0) { $summary['active_testers']++; }
    else { $summary['idle_testers']++; }
}
$summary['active_days'] = count($allDays);
$summary['rerun_pct'] = ttpPct($summary['re_runs'], $summary['executions']);
$summary['pass_rate'] = ttpPct($summary['passed'], $summary['executions']);
$summary['avg_per_day'] = $summary['active_days'] > 0
    ? ttpRound($summary['executions'] / $summary['active_days'], 1) : 0.0;
$summary['timed_pct'] = ttpPct(
    array_sum(array_map(function ($r) { return $r['timed']; }, $rows)),
    $summary['executions']
);
foreach ($rows as $r) {
    if ($r['peak_count'] > $summary['peak_count'] ||
        ($r['peak_count'] === $summary['peak_count'] && $r['peak_count'] > 0 &&
         ($summary['peak_day'] === '' || strcmp($r['peak_day'], $summary['peak_day']) < 0))) {
        $summary['peak_count'] = $r['peak_count'];
        $summary['peak_day'] = $r['peak_day'];
    }
}

if ($summary['executions'] === 0) { $verdict = 'no_data'; }
elseif ($summary['active_testers'] === 0) { $verdict = 'idle'; }
elseif ($summary['avg_per_day'] < 2.0) { $verdict = 'low'; }
elseif ($summary['avg_per_day'] >= 5.0) { $verdict = 'high'; }
else { $verdict = 'steady'; }

if ($action === 'csv') {
    if (ob_get_level() > 0) { ob_clean(); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tester-throughput.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    $head = array(
        ttpCsvLabel($csvLabels, 'ttp.csv.tester', 'tester'),
        ttpCsvLabel($csvLabels, 'ttp.csv.login', 'login'),
        ttpCsvLabel($csvLabels, 'ttp.csv.assigned', 'assigned'),
        ttpCsvLabel($csvLabels, 'ttp.csv.executions', 'executions'),
        ttpCsvLabel($csvLabels, 'ttp.csv.firstRuns', 'first_runs'),
        ttpCsvLabel($csvLabels, 'ttp.csv.reRuns', 're_runs'),
        ttpCsvLabel($csvLabels, 'ttp.csv.rerunPct', 'rerun_pct'),
        ttpCsvLabel($csvLabels, 'ttp.csv.passed', 'passed'),
        ttpCsvLabel($csvLabels, 'ttp.csv.failed', 'failed'),
        ttpCsvLabel($csvLabels, 'ttp.csv.blocked', 'blocked'),
        ttpCsvLabel($csvLabels, 'ttp.csv.passRate', 'pass_rate'),
        ttpCsvLabel($csvLabels, 'ttp.csv.activeDays', 'active_days'),
        ttpCsvLabel($csvLabels, 'ttp.csv.avgPerDay', 'avg_per_day'),
        ttpCsvLabel($csvLabels, 'ttp.csv.peakDay', 'peak_day'),
        ttpCsvLabel($csvLabels, 'ttp.csv.durationAvg', 'duration_avg'),
        ttpCsvLabel($csvLabels, 'ttp.csv.lastActivity', 'last_activity'),
        ttpCsvLabel($csvLabels, 'ttp.csv.verdict', 'verdict'),
    );
    fputcsv($out, array_map('ttpCsvCell', $head), ';');
    foreach ($rows as $r) {
        fputcsv($out, array(
            ttpCsvCell($r['display_name']), ttpCsvCell($r['login']),
            $r['assigned'], $r['executions'], $r['first_runs'], $r['re_runs'],
            $r['rerun_pct'], $r['passed'], $r['failed'], $r['blocked'],
            $r['pass_rate'], $r['active_days'], $r['avg_per_day'],
            ttpCsvCell($r['peak_day']), $r['duration_avg'],
            ttpCsvCell($r['last_ts']),
            ttpCsvCell(ttpCsvLabel($csvLabels, 'ttp.verdict.' . $r['verdict'], $r['verdict'])),
        ), ';');
    }
    fclose($out);
    exit;
}

ttpOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filters,
    'filter' => $filterEcho,
    'summary' => $summary,
    'rows' => $rows,
    'verdict' => $verdict,
    'generated_ts' => $now,
));
