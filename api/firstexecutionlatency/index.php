<?php
/**
 * Test Plan First Execution Latency report - BFF (Refs #2163).
 *
 * Net-new read-only modern screen (gui/templates/results/firstExecutionLatency.html).
 * TestLink 1.9.20 can show the latest result of an assigned test case but never
 * answers "how long after it was assigned did a test case get executed for the
 * first time?". This report covers every assigned (tcversion, platform) link of
 * a test plan and measures, per unit:
 *   - the assignment timestamp (testplan_tcversions.creation_ts),
 *   - the FIRST execution timestamp in scope (optional build/platform filter),
 *   - the latency in whole days (clamped at >= 0),
 *   - the tester / build / result of that first execution,
 *   - never-executed units and how long they have been waiting (DB NOW()).
 * Executed units fall into latency buckets: same_day (<=1d), within_week (2-7d),
 * within_month (8-30d), over_month (>30d).
 *
 * Actions
 *   GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]
 *       -> context (plan / project) + build and platform filters
 *   GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL]
 *       -> summary KPIs, one row per assigned unit, per-suite roll-up
 *
 * Security: session authentication, the shared BFF same-origin guard and the
 * `testplan_metrics` right on the OWNING test project (getAccess = true). The
 * client supplied tproject_id is only an ASSERTION: it is compared with the
 * plan's owning project and never used to widen a query.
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

function felOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function felFail($httpCode, $code, $message = '')
{
    felOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function felPositiveInt($raw)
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

function felDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function felRound($value, $decimals = 1)
{
    return round((float)$value, $decimals);
}

function felPct($part, $total)
{
    return ($total > 0) ? felRound(100.0 * $part / $total, 1) : 0.0;
}

function felBucket($latency)
{
    if ($latency === null) {
        return 'unknown';
    }
    if ($latency <= 1) {
        return 'same_day';
    }
    if ($latency <= 7) {
        return 'within_week';
    }
    if ($latency <= 30) {
        return 'within_month';
    }
    return 'over_month';
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    felFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    felFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    felFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if ($action !== 'init' && $action !== 'report') {
    felFail(400, 'invalid_request', 'Unknown action');
}

$tplanId = felPositiveInt($_GET['tplan_id'] ?? null);
$assertedProjectId = felPositiveInt($_GET['tproject_id'] ?? null);
$buildId = felPositiveInt($_GET['build_id'] ?? null);
$platformId = felPositiveInt($_GET['platform_id'] ?? null);

if ($tplanId <= 0) {
    felFail(400, 'invalid_request', 'Missing or invalid tplan_id');
}

//   1. resolve the plan -> opaque 404 when it does not exist or has no owner
//   2. check the right on the OWNING project (getAccess = true)
//   3. only then honour the client's tproject_id assertion
$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'builds', 'platforms', 'testplan_tcversions', 'tcversions',
    'nodes_hierarchy', 'executions', 'testprojects', 'users',
));
$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . intval($tplanId));

if (!is_array($planRow) || count($planRow) === 0) {
    felFail(404, 'tplan_not_found', 'Test plan not found');
}

$plan = $planRow[0];
$owningProjectId = intval($plan['testproject_id']);
if ($owningProjectId <= 0) {
    felFail(404, 'tplan_not_found', 'Test plan has no owning test project');
}

if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $tplanId, true)) {
    tLog('BFF firstexecutionlatency: user ' . intval($userId) .
         ' has no testplan_metrics right on tproject ' . $owningProjectId .
         ' (tplan ' . $tplanId . ')', 'AUDIT');
    felFail(403, 'no_right', 'testplan_metrics right required');
}

if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    felFail(404, 'project_mismatch', 'Test plan belongs to another test project');
}

$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $owningProjectId);
if (is_null($planName) || trim((string)$planName) === '') {
    felFail(404, 'tplan_not_found', 'Test plan not found');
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
        $builds[] = array('id' => intval($r['id']), 'name' => felDecode($r['name']));
    }
}
if ($buildId > 0) {
    $known = false;
    foreach ($builds as $b) {
        if ($b['id'] === $buildId) { $known = true; break; }
    }
    if (!$known) {
        felFail(400, 'invalid_request', 'build_id does not belong to this test project');
    }
}

$platforms = array();
$rp = $db->get_recordset(
    "SELECT id, name FROM {$tbl['platforms']} WHERE testproject_id = " . intval($owningProjectId) .
    " ORDER BY name");
if (is_array($rp)) {
    foreach ($rp as $r) {
        $platforms[] = array('id' => intval($r['id']), 'name' => felDecode($r['name']));
    }
}
if ($platformId > 0) {
    $known = false;
    foreach ($platforms as $p) {
        if ($p['id'] === $platformId) { $known = true; break; }
    }
    if (!$known) {
        felFail(400, 'invalid_request', 'platform_id does not belong to this test project');
    }
}

$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => felDecode((string)$planName),
    'tproject_id' => $owningProjectId,
    'tproject_name' => felDecode((string)$projectName),
);
$filters = array('builds' => $builds, 'platforms' => $platforms);
$filterEcho = array('build_id' => $buildId, 'platform_id' => $platformId);

if ($action === 'init') {
    felOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
        'filter' => $filterEcho,
    ));
}

// ---------------------------------------------------------------------------
// report
// ---------------------------------------------------------------------------
$nowRs = $db->get_recordset("SELECT UNIX_TIMESTAMP(NOW()) AS now_ts");
$now = (is_array($nowRs) && count($nowRs) > 0) ? intval($nowRs[0]['now_ts']) : time();

// Assigned units: every testplan_tcversions link (platform-scoped). A
// platform_id = 0 link applies to every platform, so its first execution may be
// on any platform (restricted to the selected platform when filtering).
$versionSql =
    "SELECT tpt.tcversion_id, tpt.platform_id, tpt.creation_ts, " .
    "       ntc.id AS tcase_node_id, ntc.name AS tcase_name, " .
    "       tcv.version, tcv.tc_external_id " .
    "FROM {$tbl['testplan_tcversions']} tpt " .
    "JOIN {$tbl['nodes_hierarchy']} ntcv ON ntcv.id = tpt.tcversion_id " .
    "JOIN {$tbl['nodes_hierarchy']} ntc ON ntc.id = ntcv.parent_id " .
    "JOIN {$tbl['tcversions']} tcv ON tcv.id = tpt.tcversion_id " .
    "WHERE tpt.testplan_id = " . intval($tplanId);
if ($platformId > 0) {
    $versionSql .= " AND (tpt.platform_id = " . intval($platformId) .
                   " OR tpt.platform_id = 0)";
}
$versionRs = $db->get_recordset($versionSql);

$versions = array();
$caseNodes = array();
$units = array();
$linksByTcv = array();
if (is_array($versionRs)) {
    foreach ($versionRs as $v) {
        $tcv = intval($v['tcversion_id']);
        $lp = intval($v['platform_id']);
        $versions[$tcv] = array(
            'tcase_node_id' => intval($v['tcase_node_id']),
            'tcase_name' => felDecode($v['tcase_name']),
            'version' => intval($v['version']),
            'external_id' => intval($v['tc_external_id']),
        );
        $caseNodes[intval($v['tcase_node_id'])] = true;
        $key = $tcv . '|' . $lp;
        if (isset($units[$key])) {
            continue;
        }
        $ct = (int)strtotime((string)$v['creation_ts']);
        if ($ct <= 0) {
            $ct = null;
        }
        $units[$key] = array(
            'tcversion_id' => $tcv,
            'link_platform' => $lp,
            'assigned_ts' => $ct,
            'first' => null,
        );
        $linksByTcv[$tcv][] = $key;
    }
}

// First execution per unit: chronological scan, record the earliest matching
// execution. EXISTS proves the version is still linked to the plan.
$execSql =
    "SELECT e.id, e.tcversion_id, e.platform_id, e.build_id, e.tester_id, " .
    "       e.status, e.execution_ts " .
    "FROM {$tbl['executions']} e WHERE e.testplan_id = " . intval($tplanId) .
    " AND e.execution_ts IS NOT NULL AND EXISTS (SELECT 1 FROM {$tbl['testplan_tcversions']} tpt" .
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

if (is_array($execRs)) {
    foreach ($execRs as $e) {
        $tcv = intval($e['tcversion_id']);
        if (!isset($linksByTcv[$tcv])) {
            continue;
        }
        $ep = intval($e['platform_id']);
        foreach ($linksByTcv[$tcv] as $key) {
            if ($units[$key]['first'] !== null) {
                continue;
            }
            $lp = $units[$key]['link_platform'];
            // A named-platform link only matches its own platform; a 0 link
            // matches any executed platform.
            if ($lp > 0 && $lp !== $ep) {
                continue;
            }
            $units[$key]['first'] = $e;
        }
    }
}

// Suite paths of the owning test cases (recursive walk, depth-guarded).
$suitePaths = array();
$suiteIds = array();
if (count($caseNodes) > 0) {
    $nodeList = implode(',', array_map('intval', array_keys($caseNodes)));
    $pathSql =
        "WITH RECURSIVE anc AS (" .
        "  SELECT tn.id AS tcase_node, sn.id AS node_id, sn.name AS node_name, " .
        "         sn.parent_id, 0 AS depth " .
        "  FROM {$tbl['nodes_hierarchy']} tn " .
        "  JOIN {$tbl['nodes_hierarchy']} sn ON sn.id = tn.parent_id AND sn.node_type_id = 2 " .
        "  WHERE tn.id IN (" . $nodeList . ")" .
        "  UNION ALL " .
        "  SELECT a.tcase_node, pn.id, pn.name, pn.parent_id, a.depth + 1 " .
        "  FROM anc a " .
        "  JOIN {$tbl['nodes_hierarchy']} pn ON pn.id = a.parent_id AND pn.node_type_id = 2" .
        "  WHERE a.depth < 32" .
        ") " .
        "SELECT tcase_node, MAX(CASE WHEN depth = 0 THEN node_id END) AS suite_id, " .
        "       GROUP_CONCAT(node_name ORDER BY depth DESC SEPARATOR ' / ') AS suite_path " .
        "FROM (SELECT DISTINCT tcase_node, node_id, node_name, depth FROM anc) d " .
        "GROUP BY tcase_node";
    $pathRs = $db->get_recordset($pathSql);
    if (is_array($pathRs)) {
        foreach ($pathRs as $r) {
            $suitePaths[intval($r['tcase_node'])] = felDecode($r['suite_path']);
            $suiteIds[intval($r['tcase_node'])] = intval($r['suite_id']);
        }
    }
}

$prefixRs = $db->get_recordset(
    "SELECT prefix FROM {$tbl['testprojects']} WHERE id = " . intval($owningProjectId));
$prefix = (is_array($prefixRs) && count($prefixRs) > 0) ? (string)$prefixRs[0]['prefix'] : '';

$buildNames = array();
$bRs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['builds']} WHERE testproject_id = " . intval($owningProjectId));
if (is_array($bRs)) {
    foreach ($bRs as $r) {
        $buildNames[intval($r['id'])] = felDecode($r['name']);
    }
}
$platformNames = array();
foreach ($platforms as $p) {
    $platformNames[$p['id']] = $p['name'];
}

$testerIds = array();
foreach ($units as $u) {
    if ($u['first'] !== null && intval($u['first']['tester_id']) > 0) {
        $testerIds[intval($u['first']['tester_id'])] = true;
    }
}
$testerNames = array();
if (count($testerIds) > 0) {
    $inList = implode(',', array_map('intval', array_keys($testerIds)));
    $uRs = $db->get_recordset(
        "SELECT id, login, first, last FROM {$tbl['users']} WHERE id IN (" . $inList . ")");
    if (is_array($uRs)) {
        foreach ($uRs as $r) {
            $display = trim(felDecode(trim((string)$r['first']) . ' ' . trim((string)$r['last'])));
            if ($display === '') {
                $display = felDecode($r['login']);
            }
            $testerNames[intval($r['id'])] = $display;
        }
    }
}

$summary = array(
    'assigned_units' => 0,
    'executed' => 0,
    'never_run' => 0,
    'same_day' => 0,
    'within_week' => 0,
    'within_month' => 0,
    'over_month' => 0,
    'unknown' => 0,
    'coverage_pct' => 0.0,
    'avg_latency' => 0.0,
    'max_latency' => 0,
    'oldest_never_age' => 0,
);
$suites = array();
$rows = array();
$latencySum = 0;
$latencyCount = 0;

foreach ($units as $key => $u) {
    $tcv = $u['tcversion_id'];
    if (!isset($versions[$tcv])) {
        continue;
    }
    $v = $versions[$tcv];
    $suite = isset($suitePaths[$v['tcase_node_id']]) ? $suitePaths[$v['tcase_node_id']] : '';
    $suiteKey = isset($suiteIds[$v['tcase_node_id']]) ? $suiteIds[$v['tcase_node_id']] : 0;
    if (!isset($suites[$suiteKey])) {
        $suites[$suiteKey] = array(
            'suite_path' => $suite, 'assigned_units' => 0, 'executed' => 0,
            'never_run' => 0, 'latency_sum' => 0, 'latency_n' => 0,
        );
    }
    $suites[$suiteKey]['assigned_units']++;
    $summary['assigned_units']++;

    $first = $u['first'];
    $firstTs = null;
    $latency = null;
    if ($first !== null) {
        $firstTs = strtotime((string)$first['execution_ts']);
        if ($firstTs === false) {
            $firstTs = null;
        }
    }
    if ($firstTs !== null && $u['assigned_ts'] !== null) {
        $latency = max(0, intval(floor(($firstTs - intval($u['assigned_ts'])) / 86400)));
    }
    $bucket = ($firstTs === null) ? 'never' : felBucket($latency);

    $state = ($firstTs === null) ? 'never' : 'executed';
    $neverAge = null;
    if ($state === 'executed') {
        $summary['executed']++;
        $suites[$suiteKey]['executed']++;
        if ($latency !== null) {
            $latencySum += $latency;
            $latencyCount++;
            $suites[$suiteKey]['latency_sum'] += $latency;
            $suites[$suiteKey]['latency_n']++;
            if ($latency > $summary['max_latency']) {
                $summary['max_latency'] = $latency;
            }
        }
        if (isset($summary[$bucket])) {
            $summary[$bucket]++;
        } else {
            $summary['unknown']++;
        }
    } else {
        $summary['never_run']++;
        $suites[$suiteKey]['never_run']++;
        if ($u['assigned_ts'] !== null) {
            $neverAge = max(0, intval(floor(($now - intval($u['assigned_ts'])) / 86400)));
            if ($neverAge > $summary['oldest_never_age']) {
                $summary['oldest_never_age'] = $neverAge;
            }
        }
    }

    $fp = ($first !== null) ? intval($first['platform_id']) : $u['link_platform'];
    $rows[] = array(
        'tcversion_id' => $tcv,
        'tcase_node_id' => $v['tcase_node_id'],
        'tcase_name' => $v['tcase_name'],
        'external_full' => ($v['external_id'] > 0
            ? (($prefix !== '' ? $prefix . '-' : '') . $v['external_id'])
            : ''),
        'suite_path' => $suite,
        'version' => $v['version'],
        'platform_id' => $fp,
        'platform_name' => isset($platformNames[$fp]) ? $platformNames[$fp] : '',
        'assigned_ts' => ($u['assigned_ts'] === null) ? '' : date('Y-m-d H:i:s', intval($u['assigned_ts'])),
        'first_exec_ts' => ($firstTs === null) ? '' : date('Y-m-d H:i:s', intval($firstTs)),
        'first_tester' => ($first !== null && intval($first['tester_id']) > 0)
            ? ($testerNames[intval($first['tester_id'])] ?? '') : '',
        'first_build_name' => ($first !== null && isset($buildNames[intval($first['build_id'])]))
            ? $buildNames[intval($first['build_id'])] : '',
        'first_status' => ($first !== null) ? (string)$first['status'] : '',
        'latency_days' => $latency,
        'bucket' => $bucket,
        'never_age_days' => $neverAge,
        'state' => $state,
    );
}

// Sort: never-run first (oldest waiting first), then executed by latency desc.
usort($rows, function ($a, $b) {
    $sa = ($a['state'] === 'never') ? 0 : 1;
    $sb = ($b['state'] === 'never') ? 0 : 1;
    if ($sa !== $sb) {
        return ($sa < $sb) ? -1 : 1;
    }
    if ($sa === 0) {
        $aa = ($a['never_age_days'] === null) ? -1 : intval($a['never_age_days']);
        $ab = ($b['never_age_days'] === null) ? -1 : intval($b['never_age_days']);
    } else {
        $aa = ($a['latency_days'] === null) ? -1 : intval($a['latency_days']);
        $ab = ($b['latency_days'] === null) ? -1 : intval($b['latency_days']);
    }
    if ($aa === $ab) {
        return strcmp($a['tcase_name'] . '|' . $a['platform_name'], $b['tcase_name'] . '|' . $b['platform_name']);
    }
    return ($aa < $ab) ? 1 : -1;
});

$suiteRows = array();
foreach ($suites as $s) {
    $s['coverage_pct'] = felPct($s['executed'], $s['assigned_units']);
    $s['avg_latency'] = ($s['latency_n'] > 0)
        ? felRound($s['latency_sum'] / $s['latency_n'], 1) : 0.0;
    unset($s['latency_sum'], $s['latency_n']);
    $suiteRows[] = $s;
}
usort($suiteRows, function ($a, $b) {
    if ($a['never_run'] === $b['never_run']) {
        return strcmp($a['suite_path'], $b['suite_path']);
    }
    return ($a['never_run'] < $b['never_run']) ? 1 : -1;
});

$summary['coverage_pct'] = felPct($summary['executed'], $summary['assigned_units']);
$summary['avg_latency'] = ($latencyCount > 0)
    ? felRound($latencySum / $latencyCount, 1) : 0.0;

if ($summary['assigned_units'] === 0) {
    $verdict = 'no_assignments';
} elseif ($summary['executed'] === 0) {
    $verdict = 'no_executions';
} elseif ($summary['over_month'] > 0 ||
          felPct($summary['never_run'], $summary['assigned_units']) >= 30.0) {
    $verdict = 'at_risk';
} elseif ($summary['never_run'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'healthy';
}

felOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filters,
    'filter' => $filterEcho,
    'summary' => $summary,
    'verdict' => $verdict,
    'suites' => $suiteRows,
    'rows' => $rows,
));
