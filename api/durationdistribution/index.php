<?php
/**
 * Test Plan Execution Duration Distribution report - BFF (Refs #2160).
 *
 * Net-new read-only modern screen (gui/templates/results/durationDistribution.html).
 * TestLink stores an execution duration (`executions.execution_duration`, in
 * minutes) but only ever shows the raw number inside a single execution popup.
 * This report answers the plan-wide distribution question: how long do the
 * executions of this plan actually take, and where is the long tail?
 *
 * Semantics:
 *   - the scope is the executions of the addressed test plan, optionally one
 *     build, one platform and/or one result status, restricted to versions still
 *     linked to the plan through `testplan_tcversions` (a platform_id = 0 link
 *     matches every platform, exactly like the execution engine).
 *   - a duration <= 0 or NULL is "untimed" and excluded from the timed
 *     statistics (average / median / p90 / p95 / max).
 *   - timed executions are bucketed: <1 min, 1-5, 5-15, 15-30, 30-60, >60 min.
 *   - the plan verdict is `no_data` (no executions), `untimed` (nothing timed),
 *     `fast` / `normal` / `slow` / `extreme` from the p90 in minutes.
 *
 * Actions
 *   GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]
 *   GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&status=all|p|f|b]
 *   GET|HEAD ?action=detail&tplan_id=N&bucket=<key>[&tproject_id=P][&build_id=B][&platform_id=PL][&status=...]
 *   GET|HEAD ?action=csv&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&status=...][&locale=LL]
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

function dudOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload);
    exit;
}

function dudFail($httpCode, $code, $message = '')
{
    dudOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function dudPositiveInt($raw)
{
    if ($raw === null || is_array($raw)) { return 0; }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) { return 0; }
    $n = intval($raw);
    return ($n > 0) ? $n : 0;
}

function dudDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function dudRound($value, $decimals = 1)
{
    return round((float)$value, $decimals);
}

function dudPct($part, $total)
{
    return ($total > 0) ? dudRound(100.0 * $part / $total, 1) : 0.0;
}

function dudStatus($letter)
{
    switch ((string)$letter) {
        case 'p': return 'passed';
        case 'f': return 'failed';
        case 'b': return 'blocked';
    }
    return 'not_run';
}

function dudCsvCell($value)
{
    $s = dudDecode($value);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    return str_replace(array("\r", "\n"), array(' ', ' '), $s);
}

function dudCsvLabel($labels, $key, $fallback)
{
    return isset($labels[$key]) && is_string($labels[$key]) && $labels[$key] !== ''
        ? dudDecode($labels[$key]) : $fallback;
}

/** Nearest-rank percentile over an ascending sorted array. */
function dudPercentile($sorted, $pct)
{
    $n = count($sorted);
    if ($n === 0) { return 0.0; }
    $rank = (int)ceil(($pct / 100.0) * $n);
    if ($rank < 1) { $rank = 1; }
    if ($rank > $n) { $rank = $n; }
    return (float)$sorted[$rank - 1];
}

function dudBucketKey($duration)
{
    $d = (float)$duration;
    if ($d <= 0) { return 'untimed'; }
    if ($d < 1) { return 'lt1'; }
    if ($d < 5) { return 'm1_5'; }
    if ($d < 15) { return 'm5_15'; }
    if ($d < 30) { return 'm15_30'; }
    if ($d < 60) { return 'm30_60'; }
    return 'gt60';
}

/** Resolve a tcversion to its external id / test-case name / suite path. */
function dudVersionInfo($db, $tbl, $tcversionId, $prefix, &$cache)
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
        if ($depth > 0 && intval($p['node_type_id']) !== 1) { $parts[] = dudDecode($p['name']); }
        if (intval($p['node_type_id']) === 1 || $parent === $current) { break; }
        $current = $parent;
    }
    $info = array(
        'version' => intval($r['version']),
        'external_id' => ($prefix !== '' ? $prefix . '-' : '') . intval($r['tc_external_id']),
        'tcase_name' => dudDecode($r['tcase_name']),
        'path' => implode(' / ', array_reverse($parts)),
    );
    $cache[$vid] = $info;
    return $info;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    dudFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    dudFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    dudFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    dudFail(400, 'invalid_request', 'Unknown action');
}

$locale = trim((string)($_GET['locale'] ?? 'en'));
if (!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/', $locale)) { $locale = 'en'; }
$csvLabels = array();
$csvPath = __DIR__ . '/../../gui/templates/i18n/' . $locale . '.json';
if (is_file($csvPath)) {
    $decoded = json_decode((string)file_get_contents($csvPath), true);
    if (is_array($decoded)) { $csvLabels = $decoded; }
}

$tplanId = dudPositiveInt($_GET['tplan_id'] ?? null);
$assertedProjectId = dudPositiveInt($_GET['tproject_id'] ?? null);
$rawBuild = trim((string)($_GET['build_id'] ?? '0'));
$rawPlatform = trim((string)($_GET['platform_id'] ?? '0'));
if (!preg_match('/^[0-9]+$/', $rawBuild) || !preg_match('/^[0-9]+$/', $rawPlatform)) {
    dudFail(400, 'invalid_request', 'Invalid filter');
}
$buildId = intval($rawBuild);
$platformId = intval($rawPlatform);

$statusFilter = strtolower(trim((string)($_GET['status'] ?? 'all')));
if (!in_array($statusFilter, array('all', 'p', 'f', 'b'), true)) {
    dudFail(400, 'invalid_request', 'Invalid status filter');
}

if ($tplanId <= 0) {
    dudFail(400, 'invalid_request', 'Missing or invalid tplan_id');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'builds', 'platforms', 'testplan_tcversions', 'tcversions',
    'nodes_hierarchy', 'executions', 'testprojects', 'users',
));
$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . intval($tplanId));
if (!is_array($planRow) || count($planRow) === 0) {
    dudFail(404, 'tplan_not_found', 'Test plan not found');
}

$plan = $planRow[0];
$owningProjectId = intval($plan['testproject_id']);
if ($owningProjectId <= 0) {
    dudFail(404, 'tplan_not_found', 'Test plan has no owning test project');
}

if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $tplanId, true)) {
    tLog('BFF durationdistribution: user ' . intval($userId) .
         ' has no testplan_metrics right on tproject ' . $owningProjectId .
         ' (tplan ' . $tplanId . ')', 'AUDIT');
    dudFail(403, 'no_right', 'testplan_metrics right required');
}

if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    dudFail(404, 'project_mismatch', 'Test plan belongs to another test project');
}

$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $owningProjectId);
if (is_null($planName) || trim((string)$planName) === '') {
    dudFail(404, 'tplan_not_found', 'Test plan not found');
}

$prefix = '';
$pRs = $db->get_recordset(
    "SELECT prefix FROM {$tbl['testprojects']} WHERE id = " . intval($owningProjectId));
if (is_array($pRs) && count($pRs) > 0) {
    $prefix = trim((string)$pRs[0]['prefix']);
}

// Builds / platforms belonging to the OWNING project.
$builds = array();
$rs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['builds']} WHERE testproject_id = " . intval($owningProjectId) .
    " AND active = 1 ORDER BY id");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $builds[] = array('id' => intval($r['id']), 'name' => dudDecode($r['name']));
    }
}
if ($buildId > 0) {
    $known = false;
    foreach ($builds as $b) {
        if ($b['id'] === $buildId) { $known = true; break; }
    }
    if (!$known) { dudFail(400, 'invalid_request', 'build_id does not belong to this test project'); }
}

$platforms = array();
$rp = $db->get_recordset(
    "SELECT id, name FROM {$tbl['platforms']} WHERE testproject_id = " . intval($owningProjectId) .
    " ORDER BY name");
if (is_array($rp)) {
    foreach ($rp as $r) {
        $platforms[] = array('id' => intval($r['id']), 'name' => dudDecode($r['name']));
    }
}
if ($platformId > 0) {
    $known = false;
    foreach ($platforms as $p) {
        if ($p['id'] === $platformId) { $known = true; break; }
    }
    if (!$known) { dudFail(400, 'invalid_request', 'platform_id does not belong to this test project'); }
}

$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => dudDecode((string)$planName),
    'tproject_id' => $owningProjectId,
    'tproject_name' => dudDecode((string)$projectName),
);
$filters = array('builds' => $builds, 'platforms' => $platforms);
$filterEcho = array(
    'build_id' => $buildId,
    'platform_id' => $platformId,
    'status' => $statusFilter,
);

if ($action === 'init') {
    dudOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
        'filter' => $filterEcho,
    ));
}

$nowRs = $db->get_recordset("SELECT UNIX_TIMESTAMP(NOW()) AS now_ts");
$now = (is_array($nowRs) && count($nowRs) > 0) ? intval($nowRs[0]['now_ts']) : time();

// Load executions in scope ONCE (also used for detail / csv).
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
if ($statusFilter !== 'all') {
    $execSql .= " AND e.status = '" . $db->prepare_string($statusFilter) . "'";
}
$execSql .= " ORDER BY e.execution_ts, e.id";
$execRs = $db->get_recordset($execSql);

$bucketOrder = array('untimed', 'lt1', 'm1_5', 'm5_15', 'm15_30', 'm30_60', 'gt60');
$buckets = array();
foreach ($bucketOrder as $key) {
    $buckets[$key] = array(
        'key' => $key, 'count' => 0, 'timed' => 0,
        'min_minutes' => null, 'max_minutes' => null, 'total_minutes' => 0.0,
    );
}

$durations = array();
$perTester = array();
$detailEvents = array();
$caseSeen = array();
$buildSeen = array();
$summary = array(
    'executions' => 0, 'timed' => 0, 'untimed' => 0,
    'total_minutes' => 0.0, 'avg_minutes' => 0.0, 'median_minutes' => 0.0,
    'p90_minutes' => 0.0, 'p95_minutes' => 0.0, 'max_minutes' => 0.0,
    'testers' => 0, 'cases' => 0, 'builds' => 0, 'timed_pct' => 0.0,
);

$bucketFilter = ($action === 'detail') ? strtolower(trim((string)($_GET['bucket'] ?? ''))) : '';
if ($action === 'detail' && !in_array($bucketFilter, $bucketOrder, true)) {
    dudFail(400, 'invalid_request', 'Missing or invalid bucket');
}

if (is_array($execRs)) {
    foreach ($execRs as $e) {
        $uid = intval($e['tester_id']);
        $tcv = intval($e['tcversion_id']);
        $dur = ($e['execution_duration'] !== null) ? (float)$e['execution_duration'] : 0.0;
        if ($dur < 0) { $dur = 0.0; }
        $key = dudBucketKey($dur);
        $st = dudStatus($e['status']);
        $ts = (string)$e['execution_ts'];
        $isTimed = ($dur > 0);

        $summary['executions']++;
        $caseSeen[$tcv] = true;
        $buildSeen[intval($e['build_id'])] = true;
        $buckets[$key]['count']++;
        if ($isTimed) {
            $summary['timed']++;
            $summary['total_minutes'] += $dur;
            $durations[] = $dur;
            if ($dur > $summary['max_minutes']) { $summary['max_minutes'] = $dur; }
            $buckets[$key]['timed']++;
            $buckets[$key]['total_minutes'] += $dur;
            if ($buckets[$key]['min_minutes'] === null || $dur < $buckets[$key]['min_minutes']) {
                $buckets[$key]['min_minutes'] = $dur;
            }
            if ($buckets[$key]['max_minutes'] === null || $dur > $buckets[$key]['max_minutes']) {
                $buckets[$key]['max_minutes'] = $dur;
            }
        }

        if ($uid > 0) {
            if (!isset($perTester[$uid])) {
                $perTester[$uid] = array(
                    'executions' => 0, 'timed' => 0, 'total_minutes' => 0.0, 'max_minutes' => 0.0,
                );
            }
            $perTester[$uid]['executions']++;
            if ($isTimed) {
                $perTester[$uid]['timed']++;
                $perTester[$uid]['total_minutes'] += $dur;
                if ($dur > $perTester[$uid]['max_minutes']) {
                    $perTester[$uid]['max_minutes'] = $dur;
                }
            }
        }

        if ($action === 'detail' && $key === $bucketFilter) {
            $detailEvents[] = array(
                'execution_id' => intval($e['id']),
                'tcversion_id' => $tcv,
                'tester_id' => $uid,
                'build_id' => intval($e['build_id']),
                'platform_id' => intval($e['platform_id']),
                'status' => $st,
                'execution_ts' => $ts,
                'duration' => $isTimed ? dudRound($dur, 2) : 0,
                'notes' => dudDecode($e['notes']),
            );
        }
    }
}

$summary['untimed'] = $summary['executions'] - $summary['timed'];
$summary['testers'] = count($perTester);
$summary['cases'] = count($caseSeen);
$summary['builds'] = count($buildSeen);
$summary['timed_pct'] = dudPct($summary['timed'], $summary['executions']);

sort($durations, SORT_NUMERIC);
if (count($durations) > 0) {
    $n = count($durations);
    $summary['avg_minutes'] = dudRound($summary['total_minutes'] / $n, 1);
    if ($n % 2 === 1) {
        $median = (float)$durations[intdiv($n, 2)];
    } else {
        $median = ((float)$durations[$n / 2 - 1] + (float)$durations[$n / 2]) / 2.0;
    }
    $summary['median_minutes'] = dudRound($median, 1);
    $summary['p90_minutes'] = dudRound(dudPercentile($durations, 90), 1);
    $summary['p95_minutes'] = dudRound(dudPercentile($durations, 95), 1);
    $summary['max_minutes'] = dudRound($summary['max_minutes'], 1);
}

// Names for testers.
$names = array();
if (count($perTester) > 0) {
    $inList = implode(',', array_map('intval', array_keys($perTester)));
    $uRs = $db->get_recordset(
        "SELECT id, login, first, last FROM {$tbl['users']} WHERE id IN (" . $inList . ")");
    if (is_array($uRs)) {
        foreach ($uRs as $r) {
            $display = trim(dudDecode(trim((string)$r['first']) . ' ' . trim((string)$r['last'])));
            if ($display === '') { $display = dudDecode($r['login']); }
            $names[intval($r['id'])] = array('display' => $display, 'login' => dudDecode($r['login']));
        }
    }
}

$testerRows = array();
foreach ($perTester as $uid => $u) {
    $testerRows[] = array(
        'tester_id' => intval($uid),
        'display_name' => $names[intval($uid)]['display'] ?? ('#' . intval($uid)),
        'login' => $names[intval($uid)]['login'] ?? '',
        'executions' => $u['executions'],
        'timed' => $u['timed'],
        'total_minutes' => dudRound($u['total_minutes'], 1),
        'avg_minutes' => ($u['timed'] > 0) ? dudRound($u['total_minutes'] / $u['timed'], 1) : 0.0,
        'max_minutes' => dudRound($u['max_minutes'], 1),
    );
}
usort($testerRows, function ($a, $b) {
    if ($a['total_minutes'] === $b['total_minutes']) {
        return strcmp($a['display_name'], $b['display_name']);
    }
    return ($a['total_minutes'] < $b['total_minutes']) ? 1 : -1;
});

$bucketRows = array();
foreach ($bucketOrder as $key) {
    $b = $buckets[$key];
    $bucketRows[] = array(
        'key' => $key,
        'count' => $b['count'],
        'timed' => $b['timed'],
        'pct' => dudPct($b['count'], $summary['executions']),
        'min_minutes' => ($b['min_minutes'] !== null) ? dudRound($b['min_minutes'], 1) : null,
        'max_minutes' => ($b['max_minutes'] !== null) ? dudRound($b['max_minutes'], 1) : null,
    );
}

if ($summary['executions'] === 0) {
    $verdict = 'no_data';
} elseif ($summary['timed'] === 0) {
    $verdict = 'untimed';
} elseif ($summary['p90_minutes'] < 5) {
    $verdict = 'fast';
} elseif ($summary['p90_minutes'] < 15) {
    $verdict = 'normal';
} elseif ($summary['p90_minutes'] < 60) {
    $verdict = 'slow';
} else {
    $verdict = 'extreme';
}

if ($action === 'detail') {
    if ($summary['executions'] === 0) {
        dudFail(404, 'no_data', 'No executions in scope');
    }
    usort($detailEvents, function ($a, $b) {
        if ($a['execution_ts'] === $b['execution_ts']) {
            return $b['execution_id'] - $a['execution_id'];
        }
        return strcmp($b['execution_ts'], $a['execution_ts']);
    });
    $detailEvents = array_slice($detailEvents, 0, 200);

    $buildNames = array();
    foreach ($builds as $b) { $buildNames[$b['id']] = $b['name']; }
    $platformNames = array();
    foreach ($platforms as $p) { $platformNames[$p['id']] = $p['name']; }

    $versionCache = array();
    foreach ($detailEvents as $i => $ev) {
        $info = dudVersionInfo($db, $tbl, $ev['tcversion_id'], $prefix, $versionCache);
        $detailEvents[$i]['test_case'] = trim($info['external_id'] . ' ' . $info['tcase_name']);
        $detailEvents[$i]['external_id'] = $info['external_id'];
        $detailEvents[$i]['tcase_name'] = $info['tcase_name'];
        $detailEvents[$i]['suite'] = $info['path'];
        $detailEvents[$i]['version'] = $info['version'];
        $detailEvents[$i]['build'] = $buildNames[$ev['build_id']] ?? '';
        $detailEvents[$i]['platform'] = $platformNames[$ev['platform_id']] ?? '';
        $detailEvents[$i]['tester'] = $names[$ev['tester_id']]['display'] ?? ('#' . $ev['tester_id']);
    }

    dudOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
        'filter' => $filterEcho,
        'bucket' => $bucketFilter,
        'executions' => $detailEvents,
    ));
}

if ($action === 'csv') {
    if (ob_get_level() > 0) { ob_clean(); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="duration-distribution.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');

    $head = array(
        dudCsvLabel($csvLabels, 'dud.csv.bucket', 'bucket'),
        dudCsvLabel($csvLabels, 'dud.csv.count', 'count'),
        dudCsvLabel($csvLabels, 'dud.csv.pct', 'pct'),
        dudCsvLabel($csvLabels, 'dud.csv.min', 'min_minutes'),
        dudCsvLabel($csvLabels, 'dud.csv.max', 'max_minutes'),
    );
    fputcsv($out, array_map('dudCsvCell', $head), ';');
    foreach ($bucketRows as $b) {
        fputcsv($out, array(
            dudCsvCell(dudCsvLabel($csvLabels, 'dud.bucket.' . $b['key'], $b['key'])),
            $b['count'], $b['pct'],
            $b['min_minutes'] === null ? '' : $b['min_minutes'],
            $b['max_minutes'] === null ? '' : $b['max_minutes'],
        ), ';');
    }

    fputcsv($out, array(''), ';');
    $head2 = array(
        dudCsvLabel($csvLabels, 'dud.colTester', 'tester'),
        dudCsvLabel($csvLabels, 'dud.colLogin', 'login'),
        dudCsvLabel($csvLabels, 'dud.colExecutions', 'executions'),
        dudCsvLabel($csvLabels, 'dud.colTimed', 'timed'),
        dudCsvLabel($csvLabels, 'dud.colTotal', 'total_minutes'),
        dudCsvLabel($csvLabels, 'dud.colAvg', 'avg_minutes'),
        dudCsvLabel($csvLabels, 'dud.colMax', 'max_minutes'),
    );
    fputcsv($out, array_map('dudCsvCell', $head2), ';');
    foreach ($testerRows as $t) {
        fputcsv($out, array(
            dudCsvCell($t['display_name']), dudCsvCell($t['login']),
            $t['executions'], $t['timed'], $t['total_minutes'],
            $t['avg_minutes'], $t['max_minutes'],
        ), ';');
    }
    fclose($out);
    exit;
}

dudOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filters,
    'filter' => $filterEcho,
    'summary' => $summary,
    'buckets' => $bucketRows,
    'testers' => $testerRows,
    'verdict' => $verdict,
    'generated_ts' => $now,
));
