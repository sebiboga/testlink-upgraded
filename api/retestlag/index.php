<?php
/**
 * Test Plan Failure Retest Lag report - BFF (Refs #2162).
 *
 * Net-new read-only modern screen (gui/templates/results/retestLag.html).
 * TestLink 1.9.20 shows the LATEST execution result of a test case but never
 * answers "how long does a failed result sit before a passing retest?". This
 * report focuses on every assigned (tcversion, platform) unit of a test plan
 * that has at least one FAILED execution in scope and measures, per unit:
 *   - the number of failed / passed / blocked runs,
 *   - the latest failure timestamp,
 *   - whether a passing execution happened AFTER that latest failure,
 *   - the retest lag: failure -> first later pass (state `retested`) or the
 *     age of the still-open failure up to NOW() (state `awaiting`).
 * Open failures are bucketed recent (<=7d) / watch (8-30d) / overdue (>30d).
 *
 * Actions
 *   GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]
 *       -> context (plan / project) + build and platform filters
 *   GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL]
 *       -> summary KPIs, one row per failed unit, per-suite roll-up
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

function rlOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function rlFail($httpCode, $code, $message = '')
{
    rlOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function rlPositiveInt($raw)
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

function rlDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function rlRound($value, $decimals = 1)
{
    return round((float)$value, $decimals);
}

function rlPct($part, $total)
{
    return ($total > 0) ? rlRound(100.0 * $part / $total, 1) : 0.0;
}

function rlBucket($state, $age)
{
    if ($state === 'retested') {
        return 'retested';
    }
    if ($age > 30) {
        return 'overdue';
    }
    if ($age > 7) {
        return 'watch';
    }
    return 'recent';
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    rlFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    rlFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    rlFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if ($action !== 'init' && $action !== 'report') {
    rlFail(400, 'invalid_request', 'Unknown action');
}

$tplanId = rlPositiveInt($_GET['tplan_id'] ?? null);
$assertedProjectId = rlPositiveInt($_GET['tproject_id'] ?? null);
$buildId = rlPositiveInt($_GET['build_id'] ?? null);
$platformId = rlPositiveInt($_GET['platform_id'] ?? null);

if ($tplanId <= 0) {
    rlFail(400, 'invalid_request', 'Missing or invalid tplan_id');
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
    rlFail(404, 'tplan_not_found', 'Test plan not found');
}

$plan = $planRow[0];
$owningProjectId = intval($plan['testproject_id']);
if ($owningProjectId <= 0) {
    rlFail(404, 'tplan_not_found', 'Test plan has no owning test project');
}

if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $tplanId, true)) {
    tLog('BFF retestlag: user ' . intval($userId) .
         ' has no testplan_metrics right on tproject ' . $owningProjectId .
         ' (tplan ' . $tplanId . ')', 'AUDIT');
    rlFail(403, 'no_right', 'testplan_metrics right required');
}

if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    rlFail(404, 'project_mismatch', 'Test plan belongs to another test project');
}

$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $owningProjectId);
if (is_null($planName) || trim((string)$planName) === '') {
    rlFail(404, 'tplan_not_found', 'Test plan not found');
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
        $builds[] = array('id' => intval($r['id']), 'name' => rlDecode($r['name']));
    }
}
if ($buildId > 0) {
    $known = false;
    foreach ($builds as $b) {
        if ($b['id'] === $buildId) { $known = true; break; }
    }
    if (!$known) {
        rlFail(400, 'invalid_request', 'build_id does not belong to this test project');
    }
}

$platforms = array();
$rp = $db->get_recordset(
    "SELECT id, name FROM {$tbl['platforms']} WHERE testproject_id = " . intval($owningProjectId) .
    " ORDER BY name");
if (is_array($rp)) {
    foreach ($rp as $r) {
        $platforms[] = array('id' => intval($r['id']), 'name' => rlDecode($r['name']));
    }
}
if ($platformId > 0) {
    $known = false;
    foreach ($platforms as $p) {
        if ($p['id'] === $platformId) { $known = true; break; }
    }
    if (!$known) {
        rlFail(400, 'invalid_request', 'platform_id does not belong to this test project');
    }
}

$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => rlDecode((string)$planName),
    'tproject_id' => $owningProjectId,
    'tproject_name' => rlDecode((string)$projectName),
);
$filters = array('builds' => $builds, 'platforms' => $platforms);
$filterEcho = array('build_id' => $buildId, 'platform_id' => $platformId);

if ($action === 'init') {
    rlOut(array(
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

$versionSql =
    "SELECT tpt.tcversion_id, tpt.platform_id, " .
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
$linkPlatforms = array();
$zeroLink = array();
if (is_array($versionRs)) {
    foreach ($versionRs as $v) {
        $tcv = intval($v['tcversion_id']);
        $versions[$tcv] = array(
            'tcase_node_id' => intval($v['tcase_node_id']),
            'tcase_name' => rlDecode($v['tcase_name']),
            'version' => intval($v['version']),
            'external_id' => intval($v['tc_external_id']),
        );
        $caseNodes[intval($v['tcase_node_id'])] = true;
        $lp = intval($v['platform_id']);
        if ($lp > 0) {
            $linkPlatforms[$tcv][$lp] = true;
        } else {
            $zeroLink[$tcv] = true;
        }
    }
}

// All executions of the assigned versions in scope, chronological. EXISTS
// proves the pair is still linked to the plan.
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

$agg = array();
$execPlatByVer = array();
if (is_array($execRs)) {
    foreach ($execRs as $e) {
        $tcv = intval($e['tcversion_id']);
        if (!isset($versions[$tcv])) {
            continue;
        }
        $p = intval($e['platform_id']);
        $key = $tcv . '|' . $p;
        if (!isset($agg[$key])) {
            $agg[$key] = array(
                'fail_runs' => 0, 'pass_runs' => 0, 'blocked_runs' => 0,
                'latest' => null, 'latest_ts' => null,
                'first_fail_ts' => null, 'last_fail_ts' => null,
                'last_fail_tester' => 0, 'pass_after_fail_ts' => null,
            );
        }
        $status = strtolower(trim((string)$e['status']));
        $ts = strtotime((string)$e['execution_ts']);
        if ($ts === false) {
            $ts = 0;
        }
        $agg[$key]['latest'] = $e;
        $agg[$key]['latest_ts'] = $ts;
        if ($status === 'f') {
            $agg[$key]['fail_runs']++;
            if ($agg[$key]['first_fail_ts'] === null) {
                $agg[$key]['first_fail_ts'] = $ts;
            }
            $agg[$key]['last_fail_ts'] = $ts;
            $agg[$key]['last_fail_tester'] = intval($e['tester_id']);
            // A newer failure invalidates any earlier pass-after-failure.
            $agg[$key]['pass_after_fail_ts'] = null;
        } elseif ($status === 'p') {
            $agg[$key]['pass_runs']++;
            if ($agg[$key]['last_fail_ts'] !== null &&
                $agg[$key]['pass_after_fail_ts'] === null) {
                $agg[$key]['pass_after_fail_ts'] = $ts;
            }
        } elseif ($status === 'b') {
            $agg[$key]['blocked_runs']++;
        }
        $execPlatByVer[$tcv][$p] = true;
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
            $suitePaths[intval($r['tcase_node'])] = rlDecode($r['suite_path']);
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
        $buildNames[intval($r['id'])] = rlDecode($r['name']);
    }
}
$platformNames = array();
foreach ($platforms as $p) {
    $platformNames[$p['id']] = $p['name'];
}

$testerIds = array();
foreach ($agg as $a) {
    if (intval($a['last_fail_tester']) > 0) {
        $testerIds[intval($a['last_fail_tester'])] = true;
    }
}
$testerNames = array();
if (count($testerIds) > 0) {
    $inList = implode(',', array_map('intval', array_keys($testerIds)));
    $uRs = $db->get_recordset(
        "SELECT id, login, first, last FROM {$tbl['users']} WHERE id IN (" . $inList . ")");
    if (is_array($uRs)) {
        foreach ($uRs as $r) {
            $display = trim(rlDecode(trim((string)$r['first']) . ' ' . trim((string)$r['last'])));
            if ($display === '') {
                $display = rlDecode($r['login']);
            }
            $testerNames[intval($r['id'])] = $display;
        }
    }
}

$summary = array(
    'failed_units' => 0,
    'retested' => 0,
    'awaiting' => 0,
    'overdue_30' => 0,
    'failed_runs' => 0,
    'retest_rate_pct' => 0.0,
    'avg_retest_lag' => 0.0,
    'avg_awaiting_age' => 0.0,
    'max_awaiting_age' => 0,
    'testers' => 0,
);
$suites = array();
$rows = array();
$retestedLagSum = 0;
$awaitingAgeSum = 0;
$distinctTesters = array();

foreach ($agg as $key => $a) {
    if ($a['fail_runs'] <= 0 || $a['latest'] === null) {
        continue;
    }
    list($tcv, $p) = array_map('intval', explode('|', $key));
    $v = $versions[$tcv];
    $suite = isset($suitePaths[$v['tcase_node_id']]) ? $suitePaths[$v['tcase_node_id']] : '';
    $suiteKey = isset($suiteIds[$v['tcase_node_id']]) ? $suiteIds[$v['tcase_node_id']] : 0;
    if (!isset($suites[$suiteKey])) {
        $suites[$suiteKey] = array(
            'suite_path' => $suite, 'failed_units' => 0, 'retested' => 0,
            'awaiting' => 0, 'overdue_30' => 0, 'retest_lag_sum' => 0,
            'awaiting_age_sum' => 0, 'retested_n' => 0, 'awaiting_n' => 0,
        );
    }
    $suites[$suiteKey]['failed_units']++;

    $lastFailTs = intval($a['last_fail_ts']);
    $passAfterTs = ($a['pass_after_fail_ts'] === null) ? null : intval($a['pass_after_fail_ts']);
    $state = ($passAfterTs !== null) ? 'retested' : 'awaiting';
    $retestLag = null;
    $awaitingAge = null;
    if ($state === 'retested') {
        $retestLag = max(0, intval(floor(($passAfterTs - $lastFailTs) / 86400)));
        $retestedLagSum += $retestLag;
        $suites[$suiteKey]['retested']++;
        $suites[$suiteKey]['retest_lag_sum'] += $retestLag;
        $suites[$suiteKey]['retested_n']++;
    } else {
        $awaitingAge = max(0, intval(floor(($now - $lastFailTs) / 86400)));
        $awaitingAgeSum += $awaitingAge;
        if ($awaitingAge > $summary['max_awaiting_age']) {
            $summary['max_awaiting_age'] = $awaitingAge;
        }
        $suites[$suiteKey]['awaiting']++;
        $suites[$suiteKey]['awaiting_age_sum'] += $awaitingAge;
        $suites[$suiteKey]['awaiting_n']++;
    }
    $bucket = rlBucket($state, ($awaitingAge === null) ? 0 : $awaitingAge);
    if ($bucket === 'overdue') {
        $suites[$suiteKey]['overdue_30']++;
    }

    $summary['failed_units']++;
    $summary['failed_runs'] += $a['fail_runs'];
    $summary[$state]++;
    if ($state === 'awaiting' && $awaitingAge > 30) {
        $summary['overdue_30']++;
    }
    if (intval($a['last_fail_tester']) > 0) {
        $distinctTesters[intval($a['last_fail_tester'])] = true;
    }

    $rows[] = array(
        'tcversion_id' => $tcv,
        'tcase_node_id' => $v['tcase_node_id'],
        'tcase_name' => $v['tcase_name'],
        'external_full' => ($v['external_id'] > 0
            ? (($prefix !== '' ? $prefix . '-' : '') . $v['external_id'])
            : ''),
        'suite_path' => $suite,
        'version' => $v['version'],
        'platform_id' => $p,
        'platform_name' => isset($platformNames[$p]) ? $platformNames[$p] : '',
        'failed_runs' => intval($a['fail_runs']),
        'pass_runs' => intval($a['pass_runs']),
        'blocked_runs' => intval($a['blocked_runs']),
        'latest_status' => (string)$a['latest']['status'],
        'latest_build_id' => intval($a['latest']['build_id']),
        'latest_build_name' => isset($buildNames[intval($a['latest']['build_id'])])
            ? $buildNames[intval($a['latest']['build_id'])] : '',
        'first_failure_ts' => ($a['first_fail_ts'] === null) ? '' : date('Y-m-d H:i:s', intval($a['first_fail_ts'])),
        'last_failure_ts' => date('Y-m-d H:i:s', $lastFailTs),
        'last_failure_tester' => ($testerNames[intval($a['last_fail_tester'])] ?? ''),
        'retested_ts' => ($passAfterTs === null) ? '' : date('Y-m-d H:i:s', $passAfterTs),
        'retest_lag_days' => $retestLag,
        'awaiting_age_days' => $awaitingAge,
        'state' => $state,
        'bucket' => $bucket,
    );
}

$severity = array('awaiting' => 0, 'retested' => 1);
$ageOf = function ($r) {
    return ($r['state'] === 'awaiting') ? intval($r['awaiting_age_days']) : -1;
};
usort($rows, function ($a, $b) use ($severity, $ageOf) {
    $sa = $severity[$a['state']];
    $sb = $severity[$b['state']];
    if ($sa !== $sb) {
        return ($sa < $sb) ? -1 : 1;
    }
    $aa = $ageOf($a);
    $ab = $ageOf($b);
    if ($aa === $ab) {
        return strcmp($a['tcase_name'], $b['tcase_name']);
    }
    return ($aa < $ab) ? 1 : -1;
});

$suiteRows = array();
foreach ($suites as $s) {
    $s['avg_retest_lag'] = ($s['retested_n'] > 0)
        ? rlRound($s['retest_lag_sum'] / $s['retested_n'], 1) : 0.0;
    $s['avg_awaiting_age'] = ($s['awaiting_n'] > 0)
        ? rlRound($s['awaiting_age_sum'] / $s['awaiting_n'], 1) : 0.0;
    $s['retest_rate_pct'] = rlPct($s['retested'], $s['failed_units']);
    unset($s['retest_lag_sum'], $s['awaiting_age_sum'], $s['retested_n'], $s['awaiting_n']);
    $suiteRows[] = $s;
}
usort($suiteRows, function ($a, $b) {
    $ra = $a['overdue_30'] + $a['awaiting'];
    $rb = $b['overdue_30'] + $b['awaiting'];
    if ($ra === $rb) {
        return strcmp($a['suite_path'], $b['suite_path']);
    }
    return ($ra < $rb) ? 1 : -1;
});

$summary['testers'] = count(array_filter(array_keys($distinctTesters), function ($id) {
    return $id > 0;
}));
$summary['retest_rate_pct'] = rlPct($summary['retested'], $summary['failed_units']);
$summary['avg_retest_lag'] = ($summary['retested'] > 0)
    ? rlRound($retestedLagSum / $summary['retested'], 1) : 0.0;
$summary['avg_awaiting_age'] = ($summary['awaiting'] > 0)
    ? rlRound($awaitingAgeSum / $summary['awaiting'], 1) : 0.0;

if ($summary['failed_units'] === 0) {
    $verdict = 'no_failures';
} elseif ($summary['overdue_30'] > 0 || rlPct($summary['awaiting'], $summary['failed_units']) >= 50.0) {
    $verdict = 'at_risk';
} elseif ($summary['awaiting'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'clear';
}

rlOut(array(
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
