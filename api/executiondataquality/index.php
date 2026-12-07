<?php
/**
 * Test Plan Execution Data Quality report - BFF (Refs #2161).
 *
 * Net-new modern read-only report (gui/templates/results/executionDataQuality.html).
 * TestLink 1.9.20/2.0.1 can list executions and report on results, but never
 * answers "is the execution history of this plan internally consistent?".
 *
 * Universe: every execution row of the plan (executions.testplan_id). Optional
 * build / platform filters narrow the scan; because the audit itself is about
 * orphan references, the build / platform pickers offer the values known to the
 * OWNING project and cannot be used to hide a foreign id.
 *
 * Per execution the following anomalies are checked:
 *   - unassigned_version: no testplan_tcversions link for (plan, tcversion) that
 *     applies to the execution's platform (a platform_id=0 link applies to all).
 *   - orphan_build:     build_id > 0 and no build row in the owning project.
 *   - orphan_platform:  platform_id > 0 and no platform row in the owning project.
 *   - unknown_tester:   user_id empty/0, or no matching users row.
 *   - invalid_status:   status is not one of p/f/b/n.
 *   - future_timestamp: execution_ts is later than "now" (+5 min grace).
 *
 * Severity: high for the reference/status breaks, medium for the tester and
 * timestamp anomalies. Rows returned are only the FLAGGED executions; the summary
 * is computed over the whole scanned scope. A hard cap (20000 scanned / 2000
 * returned rows) keeps the payload bounded; the client shows a truncation note.
 *
 * Actions
 *   GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]
 *       -> context + build / platform filters
 *   GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL]
 *       -> summary + flagged rows
 *
 * Security: session authentication, the shared BFF same-origin guard and the
 * `testplan_metrics` right on the OWNING test project. The client supplied
 * tproject_id is only an assertion (compared, never used to widen the query).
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

function edqOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload);
    exit;
}

function edqFail($httpCode, $code, $message = '')
{
    edqOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

/** Strict positive integer reader - "1abc", "1.9", "-3" and "" are refused. */
function edqPositiveInt($raw)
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

function edqDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function edqRound($value, $decimals = 1)
{
    return round((float)$value, $decimals);
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    edqFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    edqFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    edqFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if ($action !== 'init' && $action !== 'report') {
    edqFail(400, 'invalid_request', 'Unknown action');
}

$rawTplanId = $_GET['tplan_id'] ?? null;
$rawAssertedProjectId = $_GET['tproject_id'] ?? null;
$rawBuildId = $_GET['build_id'] ?? null;
$rawPlatformId = $_GET['platform_id'] ?? null;
foreach (array('tplan_id' => $rawTplanId, 'tproject_id' => $rawAssertedProjectId,
               'build_id' => $rawBuildId, 'platform_id' => $rawPlatformId) as $param => $raw) {
    if ($raw !== null && !preg_match('/^[0-9]+$/', trim((string)$raw))) {
        edqFail(400, 'invalid_request', 'Invalid ' . $param);
    }
}
$tplanId = edqPositiveInt($rawTplanId);
$assertedProjectId = edqPositiveInt($rawAssertedProjectId);
$buildId = edqPositiveInt($rawBuildId);
$platformId = edqPositiveInt($rawPlatformId);

if ($tplanId <= 0) {
    edqFail(400, 'invalid_request', 'Missing or invalid tplan_id');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'builds', 'platforms', 'testplan_tcversions', 'tcversions',
    'nodes_hierarchy', 'executions', 'testprojects', 'users',
));
$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . intval($tplanId));

if (!is_array($planRow) || count($planRow) === 0) {
    edqFail(404, 'tplan_not_found', 'Test plan not found');
}

$plan = $planRow[0];
$owningProjectId = intval($plan['testproject_id']);
if ($owningProjectId <= 0) {
    edqFail(404, 'tplan_not_found', 'Test plan has no owning test project');
}

if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $tplanId, true)) {
    tLog('BFF executiondataquality: user ' . intval($userId) .
         ' has no testplan_metrics right on tproject ' . $owningProjectId .
         ' (tplan ' . $tplanId . ')', 'ERROR');
    edqFail(403, 'no_right', 'testplan_metrics right required');
}

if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    edqFail(404, 'project_mismatch', 'Test plan belongs to another test project');
}

$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $owningProjectId);
if (is_null($planName) || trim((string)$planName) === '') {
    edqFail(404, 'tplan_not_found', 'Test plan not found');
}

// Builds / platforms of the OWNING project (filter vocabulary + orphan lookups).
$builds = array();
$buildNameById = array();
$rs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['builds']} WHERE testproject_id = " . intval($owningProjectId) .
    " ORDER BY id");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $bid = intval($r['id']);
        $bname = edqDecode($r['name']);
        $buildNameById[$bid] = $bname;
        $builds[] = array('id' => $bid, 'name' => $bname);
    }
}
if ($buildId > 0 && !isset($buildNameById[$buildId])) {
    edqFail(400, 'invalid_request', 'build_id does not belong to this test project');
}

$platforms = array();
$platformNameById = array();
$rp = $db->get_recordset(
    "SELECT id, name FROM {$tbl['platforms']} WHERE testproject_id = " . intval($owningProjectId) .
    " ORDER BY name");
if (is_array($rp)) {
    foreach ($rp as $r) {
        $pid = intval($r['id']);
        $pname = edqDecode($r['name']);
        $platformNameById[$pid] = $pname;
        $platforms[] = array('id' => $pid, 'name' => $pname);
    }
}
if ($platformId > 0 && !isset($platformNameById[$platformId])) {
    edqFail(400, 'invalid_request', 'platform_id does not belong to this test project');
}

$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => (string)$planName,
    'tproject_id' => $owningProjectId,
    'tproject_name' => (string)$projectName,
);
$filters = array('builds' => $builds, 'platforms' => $platforms);
$filterState = array('build_id' => $buildId, 'platform_id' => $platformId);

if ($action === 'init') {
    edqOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
        'filter' => $filterState,
    ));
}

// ---------------------------------------------------------------------------
// Assignment map: tcversion_id => list of platform ids the plan links it for.
// ---------------------------------------------------------------------------
$assigned = array();
$assignedRs = $db->get_recordset(
    "SELECT tcversion_id, platform_id FROM {$tbl['testplan_tcversions']} " .
    "WHERE testplan_id = " . intval($tplanId));
if (is_array($assignedRs)) {
    foreach ($assignedRs as $r) {
        $tcv = intval($r['tcversion_id']);
        if (!isset($assigned[$tcv])) {
            $assigned[$tcv] = array();
        }
        $assigned[$tcv][intval($r['platform_id'])] = true;
    }
}

// Tester directory (login by id).
$userLoginById = array();
$ru = $db->get_recordset("SELECT id, login FROM {$tbl['users']}");
if (is_array($ru)) {
    foreach ($ru as $r) {
        $userLoginById[intval($r['id'])] = (string)$r['login'];
    }
}

$scopeWhere = "e.testplan_id = " . intval($tplanId);
if ($buildId > 0) {
    $scopeWhere .= " AND e.build_id = " . intval($buildId);
}
if ($platformId > 0) {
    $scopeWhere .= " AND (e.platform_id = 0 OR e.platform_id = " . intval($platformId) . ")";
}

$scanCap = 20000;
$returnCap = 2000;
$nowRow = $db->get_recordset("SELECT UNIX_TIMESTAMP(NOW()) AS now_ts");
$now = (is_array($nowRow) && isset($nowRow[0]['now_ts'])) ? intval($nowRow[0]['now_ts']) : time();
$futureGrace = 300;

$summary = array(
    'total_executions' => 0,
    'clean_executions' => 0,
    'flagged_executions' => 0,
    'high_severity' => 0,
    'medium_severity' => 0,
    'unassigned_versions' => 0,
    'orphan_builds' => 0,
    'orphan_platforms' => 0,
    'unknown_testers' => 0,
    'invalid_statuses' => 0,
    'future_timestamps' => 0,
);
$checkTotals = array(
    'unassigned_version' => 0,
    'orphan_build' => 0,
    'orphan_platform' => 0,
    'unknown_tester' => 0,
    'invalid_status' => 0,
    'future_timestamp' => 0,
);
$highChecks = array('unassigned_version', 'orphan_build', 'orphan_platform', 'invalid_status');

$rows = array();
$truncated = false;

$execRs = $db->get_recordset(
    "SELECT e.id, e.tcversion_id, e.build_id, e.platform_id, e.tester_id AS user_id, e.status, " .
    "       e.execution_ts, e.execution_duration, " .
    "       tv.version, tv.tc_external_id, tn.name AS tcase_name " .
    "FROM {$tbl['executions']} e " .
    "LEFT JOIN {$tbl['tcversions']} tv ON tv.id = e.tcversion_id " .
    "LEFT JOIN {$tbl['nodes_hierarchy']} vn ON vn.id = e.tcversion_id AND vn.node_type_id = 4 " .
    "LEFT JOIN {$tbl['nodes_hierarchy']} tn ON tn.id = vn.parent_id AND tn.node_type_id = 3 " .
    "WHERE " . $scopeWhere . " " .
    "ORDER BY e.id DESC LIMIT " . ($scanCap + 1));

$scanned = 0;
if (is_array($execRs)) {
    foreach ($execRs as $r) {
        $scanned++;
        if ($scanned > $scanCap) {
            $truncated = true;
            break;
        }
        $summary['total_executions']++;

        $tcv = intval($r['tcversion_id']);
        $execBuild = intval($r['build_id']);
        $execPlatform = intval($r['platform_id']);
        $execUser = intval($r['user_id']);
        $status = (string)($r['status'] ?? '');
        $tsRaw = (string)($r['execution_ts'] ?? '');

        $issues = array();

        // unassigned_version (platform-aware: a platform_id=0 link applies to all)
        $isAssigned = false;
        if (isset($assigned[$tcv])) {
            $isAssigned = isset($assigned[$tcv][0]) || isset($assigned[$tcv][$execPlatform]);
        }
        if (!$isAssigned) {
            $issues[] = 'unassigned_version';
        }

        if ($execBuild > 0 && !isset($buildNameById[$execBuild])) {
            $issues[] = 'orphan_build';
        }
        if ($execPlatform > 0 && !isset($platformNameById[$execPlatform])) {
            $issues[] = 'orphan_platform';
        }
        if ($execUser <= 0 || !isset($userLoginById[$execUser])) {
            $issues[] = 'unknown_tester';
        }
        if ($status !== 'p' && $status !== 'f' && $status !== 'b' && $status !== 'n') {
            $issues[] = 'invalid_status';
        }
        $tsValue = ($tsRaw !== '' ? strtotime($tsRaw) : false);
        if ($tsValue !== false && $tsValue > $now + $futureGrace) {
            $issues[] = 'future_timestamp';
        }

        if (count($issues) === 0) {
            $summary['clean_executions']++;
            continue;
        }

        $summary['flagged_executions']++;
        $severity = 'medium';
        foreach ($issues as $code) {
            $checkTotals[$code]++;
            if (in_array($code, $highChecks, true)) {
                $severity = 'high';
            }
        }
        if ($severity === 'high') {
            $summary['high_severity']++;
        } else {
            $summary['medium_severity']++;
        }

        if (count($rows) < $returnCap) {
            $rows[] = array(
                'execution_id' => intval($r['id']),
                'tcversion_id' => $tcv,
                'tcase_name' => edqDecode($r['tcase_name'] ?? ''),
                'external_id' => intval($r['tc_external_id'] ?? 0),
                'version' => intval($r['version'] ?? 0),
                'build_id' => $execBuild,
                'build_name' => isset($buildNameById[$execBuild]) ? $buildNameById[$execBuild] : '',
                'platform_id' => $execPlatform,
                'platform_name' => isset($platformNameById[$execPlatform]) ? $platformNameById[$execPlatform] : '',
                'user_id' => $execUser,
                'tester' => isset($userLoginById[$execUser]) ? $userLoginById[$execUser] : '',
                'status' => $status,
                'execution_ts' => $tsRaw,
                'issues' => $issues,
                'severity' => $severity,
            );
        }
    }
}

$summary['unassigned_versions'] = $checkTotals['unassigned_version'];
$summary['orphan_builds'] = $checkTotals['orphan_build'];
$summary['orphan_platforms'] = $checkTotals['orphan_platform'];
$summary['unknown_testers'] = $checkTotals['unknown_tester'];
$summary['invalid_statuses'] = $checkTotals['invalid_status'];
$summary['future_timestamps'] = $checkTotals['future_timestamp'];
$summary['anomaly_rate_pct'] = ($summary['total_executions'] > 0)
    ? edqRound(100.0 * $summary['flagged_executions'] / $summary['total_executions'], 1) : 0.0;

$verdict = 'clean';
if ($summary['flagged_executions'] > 0) {
    $verdict = ($summary['anomaly_rate_pct'] <= 5.0) ? 'watch' : 'at_risk';
}
$summary['verdict'] = $verdict;
$summary['scanned'] = min($scanned, $scanCap);
$summary['truncated'] = $truncated || (count($rows) >= $returnCap);

edqOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filters,
    'filter' => $filterState,
    'summary' => $summary,
    'checks' => $checkTotals,
    'rows' => $rows,
));
