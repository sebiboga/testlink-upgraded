<?php
/**
 * api/assignmentchurn — Test Plan Assignment Churn BFF (Refs #2191).
 *
 * Net-new read-only 2.0.1 plan report: for every assigned (tcversion, platform)
 * unit of one test plan, measure how execution ownership changes across testers
 * (distinct executors, tester switches, first/last executor, churn band and
 * chronological evidence). 1.9.20/2.0.1 only expose the CURRENT tester on an
 * execution and never aggregate ownership movement over a plan's history.
 *
 * Routes (GET|HEAD, session auth, bffSameOriginGuard, bffEnforceSession):
 *   ?action=init                        context, builds, platforms
 *   ?action=report                      KPIs, verdict, rows, filters
 *   ?action=detail&unit_key=<tcv>:<pl>  chronological tester timeline
 *   ?action=csv                         guarded UTF-8 CSV of the filtered rows
 *
 * Rights: testplan_metrics on the OWNING project of the plan, checked before
 * the client tproject_id assertion (#1697 no-existence-oracle). Rights denials are AUDITed.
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

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || $userId <= 0) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'code' => 'not_authenticated',
                      'message' => 'Not authenticated']);
    exit;
}
$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'code' => 'not_authenticated',
                      'message' => 'User not found']);
    exit;
}
bffEnforceSession($db);

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    echo json_encode(['status' => 'error', 'code' => 'method_not_allowed',
                      'message' => 'Method not allowed']);
    exit;
}

function ach_rows($recordset)
{
    return is_array($recordset) ? $recordset : [];
}

function ach_csv_cell($value)
{
    $s = (string)$value;
    if (preg_match('/^[=+\-@\t\r]/', $s)) {
        $s = "'" . $s;
    }
    return '"' . str_replace('"', '""', $s) . '"';
}

function ach_dec($s)
{
    return html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function ach_status($letter)
{
    switch ((string)$letter) {
        case 'p': return 'passed';
        case 'f': return 'failed';
        case 'b': return 'blocked';
    }
    return 'not_run';
}

function ach_age($ts)
{
    if ($ts === '' || $ts === null) { return 0; }
    $t = strtotime((string)$ts);
    return $t === false ? 0 : max(0, (int)floor((time() - $t) / 86400));
}

$tables = tlObjectWithDB::getDBTables();
$q = $_GET;
$action = isset($q['action']) ? (string)$q['action'] : '';
if (!in_array($action, ['init', 'report', 'detail', 'csv'], true)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'code' => 'invalid_request',
                      'message' => 'Unknown or missing action']);
    exit;
}

$tplan_id = isset($q['tplan_id']) ? intval($q['tplan_id']) : 0;
if ($tplan_id <= 0) {
    $tplan_id = isset($_SESSION['testplanID']) ? intval($_SESSION['testplanID']) : 0;
}
if ($tplan_id <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'code' => 'invalid_request',
                      'message' => 'No test plan in context']);
    exit;
}

$owning = $db->fetchOneValue(
    'SELECT TP.testproject_id FROM ' . $tables['testplans'] . ' TP WHERE TP.id = ' . intval($tplan_id));
if (!$owning) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'code' => 'tplan_not_found',
                      'message' => 'Unknown test plan']);
    exit;
}
$tproject_id = intval($owning);

if (!$user->hasRight($db, 'testplan_metrics', $tproject_id, $tplan_id, true)) {
    logAuditEvent('ACH_DENIED: assignment churn on plan ' . $tplan_id,
                  'ACH_DENIED', $userId, 'users');
    http_response_code(403);
    echo json_encode(['status' => 'error', 'code' => 'no_right',
                      'message' => 'Missing rights: testplan_metrics']);
    exit;
}
if (isset($q['tproject_id']) && intval($q['tproject_id']) > 0
    && intval($q['tproject_id']) !== $tproject_id) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'code' => 'project_mismatch',
                      'message' => 'Project mismatch']);
    exit;
}

$tplan_name = ach_dec((string)$db->fetchOneValue(
    'SELECT NH.name FROM ' . $tables['nodes_hierarchy'] . ' NH WHERE NH.id = ' . intval($tplan_id)));
$tproject_name = ach_dec((string)$db->fetchOneValue(
    'SELECT NH.name FROM ' . $tables['nodes_hierarchy'] . ' NH WHERE NH.id = ' . intval($tproject_id)));

$builds = [];
foreach (ach_rows($db->get_recordset(
    'SELECT B.id, B.name FROM ' . $tables['builds'] . ' B WHERE B.testproject_id = '
    . intval($tproject_id) . ' AND B.active = 1 ORDER BY B.creation_ts, B.id')) as $row) {
    $builds[] = ['id' => intval($row['id']), 'name' => ach_dec($row['name'])];
}
$platforms = [];
$tplanMgr = new testplan($db);
$platMap = $tplanMgr->getPlatforms($tplan_id, ['outputFormat' => 'map']);
foreach ((array)$platMap as $pid => $pname) {
    $platforms[] = ['id' => intval($pid), 'name' => ach_dec($pname)];
}
if (count($platforms) === 0) {
    $platforms[] = ['id' => 0, 'name' => ''];
}

$build_id = isset($q['build_id']) ? intval($q['build_id']) : 0;
$platform_id = isset($q['platform_id']) ? intval($q['platform_id']) : 0;
$band_filter = isset($q['band']) ? (string)$q['band'] : 'all';
$search = isset($q['q']) ? trim((string)$q['q']) : '';
if (!in_array($band_filter, ['all', 'untouched', 'single', 'low', 'moderate', 'high'], true)
    || strlen($search) > 100) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'code' => 'invalid_parameter',
                      'message' => 'Invalid band or search filter']);
    exit;
}

$buildIds = array_map(function ($b) { return $b['id']; }, $builds);
$platformIds = array_merge([0], array_map(function ($p) { return $p['id']; }, $platforms));
if (($build_id > 0 && !in_array($build_id, $buildIds, true))
    || ($platform_id > 0 && !in_array($platform_id, $platformIds, true))) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'code' => 'invalid_parameter',
                      'message' => 'Invalid build or platform filter']);
    exit;
}

$ctx = [
    'status' => 'ok', 'tplan_id' => $tplan_id, 'tproject_id' => $tproject_id,
    'tplan_name' => $tplan_name, 'tproject_name' => $tproject_name,
    'builds' => $builds, 'platforms' => $platforms,
];
if ($action === 'init') {
    echo json_encode($ctx);
    exit;
}

$buildWhereSql = $build_id > 0 ? ' AND E.build_id = ' . intval($build_id) : '';
$platformWhereSql = $platform_id > 0 ? ' AND E.platform_id = ' . intval($platform_id) : '';
$execLimit = 30000;
$execRows = ach_rows($db->get_recordset(
    'SELECT E.id, E.tcversion_id, E.platform_id, E.build_id, E.status, E.execution_ts,'
    . ' E.tester_id, E.notes, B.name AS build_name,'
    . " COALESCE(NULLIF(CONCAT_WS(' ', U.first, U.last), ''), U.login) AS tester_name"
    . ' FROM ' . $tables['executions'] . ' E'
    . ' JOIN ' . $tables['builds'] . ' B ON B.id = E.build_id'
    . ' LEFT JOIN ' . $tables['users'] . ' U ON U.id = E.tester_id'
    . ' WHERE E.testplan_id = ' . intval($tplan_id) . $buildWhereSql . $platformWhereSql
    . ' ORDER BY E.execution_ts DESC, E.id DESC LIMIT ' . $execLimit));
$execRows = array_reverse($execRows);
$execTruncated = count($execRows) > $execLimit;

$execByKey = [];
foreach ($execRows as $row) {
    $key = intval($row['tcversion_id']) . ':' . intval($row['platform_id']);
    if (!isset($execByKey[$key])) { $execByKey[$key] = []; }
    $execByKey[$key][] = [
        'id' => (int)$row['id'],
        'build_id' => (int)$row['build_id'],
        'build_name' => ach_dec($row['build_name']),
        'status' => (string)$row['status'],
        'execution_ts' => (string)$row['execution_ts'],
        'tester_id' => (int)$row['tester_id'],
        'tester_name' => ach_dec($row['tester_name']),
        'notes' => trim(strip_tags((string)$row['notes'])),
    ];
}

$assignLimit = 5000;
$assignments = ach_rows($db->get_recordset(
    'SELECT TPTV.tcversion_id, TPTV.platform_id, TPTV.urgency'
    . ' FROM ' . $tables['testplan_tcversions'] . ' TPTV'
    . ' WHERE TPTV.testplan_id = ' . intval($tplan_id)
    . ' ORDER BY TPTV.tcversion_id, TPTV.platform_id LIMIT ' . $assignLimit));
$assignTruncated = count($assignments) > $assignLimit;
$assignmentTcversionIds = [];
foreach ($assignments as $a) {
    $assignmentTcversionIds[(int)$a['tcversion_id']] = true;
}

$tcInfo = [];
if (count($assignmentTcversionIds) > 0) {
    $tcversionIds = implode(',', array_keys($assignmentTcversionIds));
    foreach (ach_rows($db->get_recordset(
        'SELECT TV.id AS tcversion_id, TV.version, TV.tc_external_id, TV.importance,'
        . ' NTC.id AS testcase_id, NTC.name AS tc_name, NTC.parent_id AS suite_id,'
        . ' NP.name AS suite_name'
        . ' FROM ' . $tables['tcversions'] . ' TV'
        . ' JOIN ' . $tables['nodes_hierarchy'] . ' NVT ON NVT.id = TV.id'
        . ' JOIN ' . $tables['nodes_hierarchy'] . ' NTC ON NTC.id = NVT.parent_id'
        . ' LEFT JOIN ' . $tables['nodes_hierarchy'] . ' NP ON NP.id = NTC.parent_id'
        . ' WHERE TV.id IN (' . $tcversionIds . ')')) as $row) {
        $tcInfo[(int)$row['tcversion_id']] = [
            'version' => (int)$row['version'],
            'external_id' => (string)$row['tc_external_id'],
            'importance' => (int)$row['importance'],
            'testcase_id' => (int)$row['testcase_id'],
            'tc_name' => ach_dec($row['tc_name']),
            'suite_id' => (int)$row['suite_id'],
            'suite_name' => ach_dec($row['suite_name']),
        ];
    }
}

function ach_build_row($tcv, $plat, $history, $info, $urgency)
{
    $execCount = count($history);
    $testerSet = [];
    $firstTester = '';
    $lastTester = '';
    $switches = 0;
    $prevTester = null;
    $lastSwitchTs = '';
    foreach ($history as $e) {
        $tid = (int)$e['tester_id'];
        $tname = (string)$e['tester_name'];
        if ($tid > 0 && $tname !== '') {
            $testerSet[(string)$tid] = $tname;
            if ($firstTester === '') { $firstTester = $tname; }
            $lastTester = $tname;
            if ($prevTester !== null && $prevTester !== $tid) {
                $switches++;
                $lastSwitchTs = (string)$e['execution_ts'];
            }
            $prevTester = $tid;
        }
    }
    $distinct = count($testerSet);
    if ($execCount === 0) {
        $band = 'untouched';
    } elseif ($switches === 0 && $distinct <= 1) {
        $band = 'single';
    } elseif ($switches === 1) {
        $band = 'low';
    } elseif ($switches <= 3) {
        $band = 'moderate';
    } else {
        $band = 'high';
    }
    $last = $execCount > 0 ? $history[$execCount - 1] : null;
    $priority = 'medium';
    if ($urgency >= 3 || $info['importance'] >= 3) {
        $priority = 'high';
    } elseif ($urgency <= 1 || $info['importance'] <= 1) {
        $priority = 'low';
    }
    return [
        'unit_key' => $tcv . ':' . $plat,
        'tcversion_id' => $tcv,
        'platform_id' => $plat,
        'testcase_id' => $info['testcase_id'],
        'tc_name' => $info['tc_name'],
        'external_id' => $info['external_id'],
        'tc_version' => $info['version'],
        'suite_id' => $info['suite_id'],
        'suite_name' => $info['suite_name'],
        'priority' => $priority,
        'urgency' => (int)$urgency,
        'exec_count' => $execCount,
        'distinct_testers' => $distinct,
        'testers' => array_values($testerSet),
        'switches' => $switches,
        'first_tester' => $firstTester,
        'last_tester' => $lastTester,
        'last_switch_ts' => $lastSwitchTs,
        'last_switch_days' => ach_age($lastSwitchTs),
        'band' => $band,
        'status' => $last ? (string)$last['status'] : '',
        'last_execution_ts' => $last ? (string)$last['execution_ts'] : '',
        'build_name' => $last ? (string)$last['build_name'] : '',
        'age_days' => $last ? ach_age($last['execution_ts']) : 0,
    ];
}

$allRows = [];
foreach ($assignments as $a) {
    $tcv = (int)$a['tcversion_id'];
    $ap = (int)$a['platform_id'];
    if (!isset($tcInfo[$tcv])) { continue; }
    $info = $tcInfo[$tcv];
    $urgency = (int)$a['urgency'];
    if ($ap > 0) {
        $key = $tcv . ':' . $ap;
        $allRows[] = ach_build_row($tcv, $ap, isset($execByKey[$key]) ? $execByKey[$key] : [], $info, $urgency);
    } else {
        $effective = [];
        foreach (array_keys($execByKey) as $key) {
            $parts = explode(':', $key);
            if ((int)$parts[0] === $tcv) { $effective[(int)$parts[1]] = true; }
        }
        if (count($effective) === 0) {
            $allRows[] = ach_build_row($tcv, 0, [], $info, $urgency);
        } else {
            foreach (array_keys($effective) as $pid) {
                $key = $tcv . ':' . $pid;
                $allRows[] = ach_build_row($tcv, (int)$pid, $execByKey[$key], $info, $urgency);
            }
        }
    }
}
$allRows = array_values(array_filter($allRows, function ($r) use ($platform_id) {
    return $platform_id === 0 || (int)$r['platform_id'] === $platform_id;
}));
usort($allRows, function ($a, $b) {
    $order = ['high' => 0, 'moderate' => 1, 'low' => 2, 'single' => 3, 'untouched' => 4];
    if ($order[$a['band']] !== $order[$b['band']]) {
        return $order[$a['band']] < $order[$b['band']] ? -1 : 1;
    }
    if ($a['switches'] !== $b['switches']) { return $a['switches'] > $b['switches'] ? -1 : 1; }
    return strcmp($a['unit_key'], $b['unit_key']);
});

$rows = [];
foreach ($allRows as $row) {
    if ($band_filter !== 'all' && $row['band'] !== $band_filter) { continue; }
    if ($search !== '') {
        $hay = $row['tc_name'] . ' ' . $row['external_id'] . ' ' . $row['suite_name']
            . ' ' . $row['first_tester'] . ' ' . $row['last_tester']
            . ' ' . implode(' ', $row['testers']);
        if (stripos($hay, $search) === false) { continue; }
    }
    $rows[] = $row;
}

$summary = [
    'units' => count($rows), 'executed' => 0, 'untouched' => 0,
    'single' => 0, 'low' => 0, 'moderate' => 0, 'high' => 0,
    'switched' => 0, 'total_switches' => 0, 'testers' => 0,
    'executions' => 0, 'avg_testers' => 0.0, 'last_switch_days' => 0,
    'cases' => 0, 'suites' => 0,
];
$testerSet = [];
$caseSet = [];
$suiteSet = [];
foreach ($rows as $row) {
    $summary[$row['band']]++;
    $summary['total_switches'] += $row['switches'];
    $summary['executions'] += $row['exec_count'];
    if ($row['exec_count'] > 0) { $summary['executed']++; }
    if ($row['band'] !== 'untouched' && $row['band'] !== 'single') { $summary['switched']++; }
    foreach ($row['testers'] as $tn) { $testerSet[$tn] = true; }
    $caseSet[(string)$row['testcase_id']] = true;
    $suiteSet[(string)$row['suite_id']] = true;
    $summary['last_switch_days'] = max($summary['last_switch_days'], $row['last_switch_days']);
}
$summary['testers'] = count($testerSet);
$summary['cases'] = count($caseSet);
$summary['suites'] = count($suiteSet);
$summary['avg_testers'] = $summary['executed'] > 0
    ? round(array_sum(array_map(function ($r) { return $r['distinct_testers']; },
        array_filter($rows, function ($r) { return $r['exec_count'] > 0; }))) / $summary['executed'], 1)
    : 0.0;
$switchedPct = $summary['executed'] > 0
    ? round(100.0 * $summary['switched'] / $summary['executed'], 1) : 0.0;

if ($summary['units'] === 0) {
    $verdict = count($allRows) === 0 ? 'no_data' : 'no_match';
} elseif ($summary['high'] > 0 || $switchedPct > 40) {
    $verdict = 'at_risk';
} elseif ($summary['moderate'] > 0 || $switchedPct > 20) {
    $verdict = 'watch';
} else {
    $verdict = 'healthy';
}

$payload = array_merge($ctx, [
    'build_id' => $build_id, 'platform_id' => $platform_id,
    'filters' => ['builds' => $builds, 'platforms' => $platforms],
    'filter' => ['build_id' => $build_id, 'platform_id' => $platform_id,
                 'band' => $band_filter, 'q' => $search],
    'summary' => $summary, 'switched_pct' => $switchedPct,
    'verdict' => $verdict, 'truncated' => $execTruncated,
    'assignments_truncated' => $assignTruncated,
    'rows' => $rows,
]);

if ($action === 'detail') {
    $key = isset($q['unit_key']) ? (string)$q['unit_key'] : '';
    $found = null;
    foreach ($allRows as $row) {
        if ($row['unit_key'] === $key) { $found = $row; break; }
    }
    if (!$found) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'code' => 'unit_not_found',
                          'message' => 'Unknown assignment unit']);
        exit;
    }
    $timeline = [];
    $prev = null;
    $idx = 0;
    foreach ($execByKey[$key] ?? [] as $e) {
        $idx++;
        $switched = ($prev !== null && $prev !== $e['tester_id'] && (int)$e['tester_id'] > 0);
        $timeline[] = [
            'seq' => $idx,
            'status' => $e['status'],
            'status_verb' => ach_status($e['status']),
            'execution_ts' => $e['execution_ts'],
            'build_name' => $e['build_name'],
            'tester_id' => $e['tester_id'],
            'tester_name' => $e['tester_name'],
            'notes' => $e['notes'],
            'switched' => $switched,
        ];
        if ((int)$e['tester_id'] > 0) { $prev = (int)$e['tester_id']; }
    }
    echo json_encode(['status' => 'ok', 'unit' => $found, 'timeline' => $timeline]);
    exit;
}

if ($action === 'csv') {
    $ob = ob_get_level();
    while ($ob > 0) { ob_end_clean(); $ob--; }
    $headers = ['tc_name', 'external_id', 'tc_version', 'suite_name', 'priority',
                'platform_id', 'exec_count', 'distinct_testers', 'switches',
                'first_tester', 'last_tester', 'band', 'status', 'last_execution_ts',
                'build_name', 'age_days', 'last_switch_days'];
    $out = "\xEF\xBB\xBF" . implode(';', array_map('ach_csv_cell', $headers)) . "\r\n";
    foreach ($rows as $row) {
        $out .= implode(';', array_map('ach_csv_cell', array_map(function ($h) use ($row) {
            return $row[$h];
        }, $headers))) . "\r\n";
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="test-plan-assignment-churn.csv"');
    echo $out;
    exit;
}

echo json_encode($payload);
