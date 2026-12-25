<?php
/**
 * Test Case Cross-Plan Result Divergence report - BFF (Refs #2201).
 *
 * Net-new read-only project report (gui/templates/testcases/tcPlanDivergence.html).
 * Answers which test cases behave differently from one test plan to another:
 * for the LATEST design version of every test case of the addressed project,
 * it compares the LATEST execution result inside every plan that assigns that
 * version (latest execution across platforms within that plan).
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&status=X][&plan_id=PL][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C[&suite_id=S]
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&status=X][&plan_id=PL][&q=TEXT]
 *
 * Security: session auth + same-origin guard + `mgt_view_tc` on the ADDRESSED
 * project checked BEFORE project resolution (no existence oracle), AUDIT denials.
 */
require_once(__DIR__ . '/../../config.inc.php');
require_once('common.php');
require_once('testproject.class.php');

doSessionStart();
require_once(__DIR__ . '/../_guard.php');
bffSameOriginGuard();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function tcpdOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tcpdFail($httpCode, $code, $message = '')
{
    tcpdOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tcpdPositiveInt($raw)
{
    if ($raw === null || is_array($raw)) {
        return 0;
    }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) {
        return 0;
    }
    $n = intval($raw);
    return $n > 0 ? $n : 0;
}

function tcpdDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tcpdTrim($value)
{
    $s = (string)$value;
    if (function_exists('mb_scrub') && function_exists('mb_check_encoding') &&
        !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_scrub($s, 'UTF-8');
    }
    $t = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $s);
    return is_string($t) ? $t : $s;
}

function tcpdCsvCell($v)
{
    $s = (string)$v;
    if ($s !== '' && preg_match('/^[\s\x{00A0}]*[=+\-@\t\r]/u', $s)) {
        $s = "'" . $s;
    }
    return '"' . str_replace('"', '""', $s) . '"';
}

function tcpdStatusKey($raw)
{
    $s = strtolower(trim((string)$raw));
    if ($s === 'p') { return 'passed'; }
    if ($s === 'f') { return 'failed'; }
    if ($s === 'b') { return 'blocked'; }
    if ($s === 'n') { return 'not_run'; }
    return 'unknown';
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tcpdFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tcpdFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tcpdFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tcpdFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = tcpdPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tcpdPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tcpdFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcplandivergence: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tcpdFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions', 'testplans',
    'testplan_tcversions', 'executions', 'builds', 'platforms', 'users',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    tcpdFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tcpdDecode($project['project_name']),
    'prefix' => $projectPrefix,
);

$treeSql =
    "WITH RECURSIVE tree AS (" .
    "  SELECT n.id, n.name, n.parent_id, n.node_type_id, 0 AS depth " .
    "  FROM {$tbl['nodes_hierarchy']} n " .
    "  WHERE n.parent_id = " . intval($tprojectId) . " AND n.node_type_id IN (2,3) " .
    "  UNION ALL " .
    "  SELECT c.id, c.name, c.parent_id, c.node_type_id, t.depth + 1 " .
    "  FROM {$tbl['nodes_hierarchy']} c " .
    "  JOIN tree t ON c.parent_id = t.id AND c.node_type_id IN (2,3) " .
    "  WHERE t.depth < 32" .
    ") SELECT id, name, parent_id, node_type_id, depth FROM tree";

$suites = array();
$cases = array();
$treeRs = $db->get_recordset($treeSql);
if (is_array($treeRs)) {
    foreach ($treeRs as $r) {
        $id = intval($r['id']);
        if (intval($r['node_type_id']) === 2) {
            $suites[$id] = array('name' => tcpdDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tcpdDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePathCache = array();
$tcpdWalk = function ($id) use (&$suitePathCache, &$suites) {
    if (isset($suitePathCache[$id])) {
        return $suitePathCache[$id];
    }
    $parts = array();
    $cur = $id;
    $guard = 0;
    while ($cur > 0 && isset($suites[$cur]) && $guard < 32) {
        $parts[] = $suites[$cur]['name'];
        $cur = intval($suites[$cur]['parent']);
        $guard++;
    }
    $suitePathCache[$id] = implode(' / ', array_reverse($parts));
    return $suitePathCache[$id];
};

$suiteList = array();
foreach ($suites as $id => $s) {
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $tcpdWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$suiteId = tcpdPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tcpdFail(400, 'invalid_request', 'Unknown suite_id');
}

$bands = array('never', 'single_plan', 'consistent_pass', 'consistent_fail',
               'consistent_blocked', 'divergent', 'no_result');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'tcpd.band.' . $b);
}
$bandFilter = strtolower(trim((string)($_GET['band'] ?? 'all')));
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    tcpdFail(400, 'invalid_parameter', 'Unknown band');
}

$statuses = array('never', 'passed', 'failed', 'blocked', 'not_run', 'unknown');
$statusCatalogue = array();
foreach ($statuses as $st) {
    $statusCatalogue[] = array('key' => $st, 'label_key' => 'tcpd.status.' . $st);
}
$statusFilter = strtolower(trim((string)($_GET['status'] ?? 'all')));
if ($statusFilter !== 'all' && !in_array($statusFilter, $statuses, true)) {
    tcpdFail(400, 'invalid_parameter', 'Unknown status');
}

$planRs = $db->get_recordset(
    "SELECT tp.id, n.name FROM {$tbl['testplans']} tp " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = tp.id " .
    "WHERE tp.testproject_id = " . intval($tprojectId));
$planNames = array();
$planList = array();
$planIds = array();
if (is_array($planRs)) {
    foreach ($planRs as $r) {
        $pid = intval($r['id']);
        $planNames[$pid] = tcpdDecode($r['name']);
        $planList[] = array('id' => $pid, 'name' => tcpdDecode($r['name']));
        $planIds[] = $pid;
    }
}
usort($planList, function ($a, $b) {
    return strcasecmp($a['name'], $b['name']);
});

$planId = tcpdPositiveInt($_GET['plan_id'] ?? null);
if ($planId > 0 && !isset($planNames[$planId])) {
    tcpdFail(400, 'invalid_parameter', 'Unknown plan_id');
}

$buildNames = array();
$buildRs = $db->get_recordset(
    "SELECT b.id, b.name FROM {$tbl['builds']} b " .
    "WHERE b.testproject_id = " . intval($tprojectId));
if (is_array($buildRs)) {
    foreach ($buildRs as $r) {
        $buildNames[intval($r['id'])] = tcpdDecode($r['name']);
    }
}

$platformNames = array();
$platRs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['platforms']} WHERE testproject_id = " . intval($tprojectId));
if (is_array($platRs)) {
    foreach ($platRs as $r) {
        $platformNames[intval($r['id'])] = tcpdDecode($r['name']);
    }
}

$userNames = array();
$userRs = $db->get_recordset(
    "SELECT id, login, first, last FROM {$tbl['users']}");
if (is_array($userRs)) {
    foreach ($userRs as $r) {
        $uid = intval($r['id']);
        $full = tcpdTrim(tcpdDecode($r['first']) . ' ' . tcpdDecode($r['last']));
        $userNames[$uid] = $full !== '' ? $full : tcpdDecode($r['login']);
    }
}

$q = tcpdTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    tcpdFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

$filterPayload = array(
    'suite_id' => $suiteId,
    'band' => $bandFilter,
    'status' => $statusFilter,
    'plan_id' => $planId,
    'q' => $q,
);
$filtersPayload = array(
    'suites' => $suiteList,
    'bands' => $bandCatalogue,
    'statuses' => $statusCatalogue,
    'plans' => $planList,
);

if ($action === 'init') {
    tcpdOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filtersPayload,
        'filter' => $filterPayload,
    ));
}

$scope = array();
foreach ($cases as $id => $c) {
    if ($suiteId > 0) {
        $inScope = false;
        $cur = intval($c['suite']);
        $guard = 0;
        while ($cur > 0 && $guard < 32) {
            if ($cur === $suiteId) {
                $inScope = true;
                break;
            }
            $cur = isset($suites[$cur]) ? intval($suites[$cur]['parent']) : 0;
            $guard++;
        }
        if (!$inScope) {
            continue;
        }
    }
    $scope[$id] = $c;
}
$scopeIds = array_keys($scope);

$versionsByCase = array();
$versionToCase = array();
$allVersionIds = array();
if (count($scopeIds) > 0) {
    foreach (array_chunk($scopeIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.version, " .
            "       tv.tc_external_id, tv.summary, tv.active, tv.creation_ts, tv.modification_ts " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $r) {
                $cid = intval($r['tcase_id']);
                $vid = intval($r['tcversion_id']);
                $entry = array(
                    'tcversion_id' => $vid,
                    'version' => intval($r['version']),
                    'external_id' => intval($r['tc_external_id']),
                    'summary' => tcpdDecode($r['summary']),
                    'active' => intval($r['active']),
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                );
                $versionsByCase[$cid][] = $entry;
                $versionToCase[$vid] = $cid;
                $allVersionIds[] = $vid;
            }
        }
    }
}

$latest = array();
foreach ($versionsByCase as $cid => $list) {
    foreach ($list as $v) {
        if (!isset($latest[$cid]) ||
            $v['version'] > $latest[$cid]['version'] ||
            ($v['version'] === $latest[$cid]['version'] &&
             $v['tcversion_id'] >= $latest[$cid]['tcversion_id'])) {
            $latest[$cid] = $v;
        }
    }
}

$latestVersionIds = array();
foreach ($latest as $v) {
    $latestVersionIds[] = intval($v['tcversion_id']);
}
$latestVersionSet = array_flip($latestVersionIds);

$assignments = array();
if (count($latestVersionIds) > 0 && count($planIds) > 0) {
    $inVersions = implode(',', array_map('intval', $latestVersionIds));
    $inPlans = implode(',', array_map('intval', $planIds));
    $asgRs = $db->get_recordset(
        "SELECT tptc.tcversion_id, tptc.testplan_id, tptc.platform_id, " .
        "       tptc.creation_ts AS assigned_ts " .
        "FROM {$tbl['testplan_tcversions']} tptc " .
        "WHERE tptc.tcversion_id IN (" . $inVersions . ") " .
        "  AND tptc.testplan_id IN (" . $inPlans . ") " .
        "ORDER BY tptc.creation_ts, tptc.id");
    if (is_array($asgRs)) {
        foreach ($asgRs as $a) {
            $vid = intval($a['tcversion_id']);
            $cid = $versionToCase[$vid] ?? 0;
            $pid = intval($a['testplan_id']);
            if ($cid <= 0 || !isset($scope[$cid])) {
                continue;
            }
            if (!isset($assignments[$cid])) {
                $assignments[$cid] = array();
            }
            if (!isset($assignments[$cid][$pid])) {
                $assignments[$cid][$pid] = array(
                    'plan_id' => $pid,
                    'plan' => $planNames[$pid] ?? ('#' . $pid),
                    'platforms' => array(),
                    'assigned_ts' => (string)$a['assigned_ts'],
                );
            }
            $assignments[$cid][$pid]['platforms'][intval($a['platform_id'])] = true;
        }
    }
}

$resultsByCasePlan = array();
$recent = array();
if (count($allVersionIds) > 0 && count($planIds) > 0) {
    foreach (array_chunk($allVersionIds, 400) as $chunk) {
        $inVersions = implode(',', array_map('intval', $chunk));
        $inPlans = implode(',', array_map('intval', $planIds));
        $execRs = $db->get_recordset(
            "SELECT e.id, e.tcversion_id, e.testplan_id, e.build_id, e.platform_id, " .
            "       e.tester_id, e.status, e.execution_ts " .
            "FROM {$tbl['executions']} e " .
            "WHERE e.tcversion_id IN (" . $inVersions . ") " .
            "  AND e.testplan_id IN (" . $inPlans . ") " .
            "ORDER BY e.execution_ts, e.id");
        if (!is_array($execRs)) {
            continue;
        }
        foreach ($execRs as $e) {
            $vid = intval($e['tcversion_id']);
            $cid = $versionToCase[$vid] ?? 0;
            $pid = intval($e['testplan_id']);
            if ($cid <= 0 || !isset($scope[$cid])) {
                continue;
            }
            $sk = tcpdStatusKey($e['status']);
            $ts = (string)$e['execution_ts'];
            $eid = intval($e['id']);
            if (isset($latestVersionSet[$vid])) {
                $prev = $resultsByCasePlan[$cid][$pid] ?? null;
                if ($prev === null || $ts > $prev['execution_ts'] ||
                    ($ts === $prev['execution_ts'] && $eid >= $prev['id'])) {
                    $resultsByCasePlan[$cid][$pid] = array(
                        'id' => $eid,
                        'status' => $sk,
                        'execution_ts' => $ts,
                        'build' => $buildNames[intval($e['build_id'])] ?? ('#' . intval($e['build_id'])),
                        'platform' => $platformNames[intval($e['platform_id'])] ?? '',
                        'tester' => $userNames[intval($e['tester_id'])] ?? '',
                    );
                }
            }
            $versionNo = 0;
            foreach ($versionsByCase[$cid] as $v) {
                if ($v['tcversion_id'] === $vid) {
                    $versionNo = intval($v['version']);
                    break;
                }
            }
            $entry = array(
                'id' => $eid,
                'version' => $versionNo,
                'plan_id' => $pid,
                'plan' => $planNames[$pid] ?? ('#' . $pid),
                'build' => $buildNames[intval($e['build_id'])] ?? ('#' . intval($e['build_id'])),
                'platform' => $platformNames[intval($e['platform_id'])] ?? '',
                'tester' => $userNames[intval($e['tester_id'])] ?? '',
                'status' => $sk,
                'execution_ts' => $ts,
            );
            if (!isset($recent[$cid])) {
                $recent[$cid] = array();
            }
            $recent[$cid][] = $entry;
        }
    }
    foreach ($recent as $cid => $entries) {
        usort($entries, function ($a, $b) {
            if ($a['execution_ts'] === $b['execution_ts']) {
                return $b['id'] <=> $a['id'];
            }
            return strcmp($b['execution_ts'], $a['execution_ts']);
        });
        $recent[$cid] = array_slice($entries, 0, 20);
    }
}

$dbNow = (string)$db->fetchOneValue('SELECT NOW()');
$nowTs = strtotime($dbNow);
if ($nowTs === false) {
    $nowTs = time();
}

$evaluate = function ($id) use ($cases, $latest, $assignments, $resultsByCasePlan,
                                  $recent, $projectPrefix, $tcpdWalk, $versionsByCase, $nowTs) {
    $m = $latest[$id] ?? null;
    $assignedPlans = $assignments[$id] ?? array();
    $results = $resultsByCasePlan[$id] ?? array();
    $planRows = array();
    $statusCounts = array('passed' => 0, 'failed' => 0, 'blocked' => 0, 'not_run' => 0, 'unknown' => 0);
    $latestTs = '';
    $latestStatus = 'never';
    $latestId = 0;
    $unexecutedAssignedPlans = 0;
    foreach ($assignedPlans as $pid => $a) {
        $res = $results[$pid] ?? null;
        $st = $res ? $res['status'] : 'never';
        if ($res) {
            $statusCounts[$st] = ($statusCounts[$st] ?? 0) + 1;
            $ts = $res['execution_ts'];
            if ($ts > $latestTs || ($ts === $latestTs && $res['id'] >= $latestId)) {
                $latestTs = $ts;
                $latestStatus = $st;
                $latestId = $res['id'];
            }
        } else {
            $unexecutedAssignedPlans++;
        }
        $planRows[] = array(
            'plan_id' => $pid,
            'plan' => $a['plan'],
            'status' => $st,
            'execution_ts' => $res ? $res['execution_ts'] : '',
            'build' => $res ? $res['build'] : '',
            'platform' => $res ? $res['platform'] : '',
            'tester' => $res ? $res['tester'] : '',
            'platforms_count' => count($a['platforms']),
            'assigned_ts' => $a['assigned_ts'],
        );
    }
    foreach ($results as $pid => $res) {
        if (!isset($assignedPlans[$pid])) {
            $statusCounts[$res['status']] = ($statusCounts[$res['status']] ?? 0) + 1;
            $ts = $res['execution_ts'];
            if ($ts > $latestTs || ($ts === $latestTs && $res['id'] >= $latestId)) {
                $latestTs = $ts;
                $latestStatus = $res['status'];
                $latestId = $res['id'];
            }
            $planRows[] = array(
                'plan_id' => $pid,
                'plan' => ($planNames[$pid] ?? ('#' . $pid)),
                'status' => $res['status'],
                'execution_ts' => $res['execution_ts'],
                'build' => $res['build'],
                'platform' => $res['platform'],
                'tester' => $res['tester'],
                'platforms_count' => 0,
                'assigned_ts' => '',
            );
        }
    }
    usort($planRows, function ($a, $b) {
        return strcasecmp($a['plan'], $b['plan']);
    });

    $executedPlans = $statusCounts['passed'] + $statusCounts['failed'] +
                     $statusCounts['blocked'] + $statusCounts['not_run'] + $statusCounts['unknown'];
    $distinctStatuses = array();
    foreach ($statusCounts as $st => $cnt) {
        if ($cnt > 0 && $st !== 'unknown') {
            $distinctStatuses[] = $st;
        }
    }
    $nStatuses = count($distinctStatuses);
    if ($executedPlans === 0) {
        $band = 'never';
    } elseif ($nStatuses > 1) {
        $band = 'divergent';
    } elseif ($executedPlans === 1 && count($assignedPlans) <= 1) {
        $band = 'single_plan';
    } elseif ($distinctStatuses === array('passed')) {
        $band = 'consistent_pass';
    } elseif ($distinctStatuses === array('failed')) {
        $band = 'consistent_fail';
    } elseif ($distinctStatuses === array('blocked')) {
        $band = 'consistent_blocked';
    } else {
        $band = 'no_result';
    }

    $ageDays = null;
    if ($latestTs !== '') {
        $lts = strtotime($latestTs);
        if ($lts !== false) {
            $ageDays = max(0, intval(floor(($nowTs - $lts) / 86400)));
        }
    }
    $ext = $m ? intval($m['external_id']) : 0;
    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $tcpdWalk($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'tcversion_id' => $m ? intval($m['tcversion_id']) : 0,
        'summary' => $m ? $m['summary'] : '',
        'active' => $m ? intval($m['active']) : 0,
        'modification_ts' => $m ? $m['modification_ts'] : '',
        'assigned_plans' => count($assignedPlans),
        'executed_plans' => $executedPlans,
        'unexecuted_assigned_plans' => $unexecutedAssignedPlans,
        'passed_plans' => intval($statusCounts['passed']),
        'failed_plans' => intval($statusCounts['failed']),
        'blocked_plans' => intval($statusCounts['blocked']),
        'not_run_plans' => intval($statusCounts['not_run']),
        'distinct_statuses' => $nStatuses,
        'latest_status' => $executedPlans > 0 ? $latestStatus : 'never',
        'latest_ts' => $latestTs,
        'age_days' => $ageDays,
        'band' => $band,
        'versions_count' => count($versionsByCase[$id] ?? array()),
        'plan_results' => $planRows,
        'recent' => $recent[$id] ?? array(),
    );
};

$allCases = array();
foreach ($scope as $id => $c) {
    $allCases[] = $evaluate($id);
}

$totalCases = count($allCases);
$bandCounts = array();
foreach ($bands as $b) {
    $bandCounts[$b] = 0;
}
$planSet = array();
$divergentCases = 0;
$consistentFailCases = 0;
$executedCases = 0;
$assignedCases = 0;
$neverCases = 0;
$totalPassedPlans = 0;
$totalFailedPlans = 0;
$totalBlockedPlans = 0;
$totalNotRunPlans = 0;
$totalAssignedPlans = 0;
$totalExecutedPlans = 0;
foreach ($allCases as $e) {
    $bandCounts[$e['band']]++;
    if ($e['band'] === 'divergent') { $divergentCases++; }
    if ($e['band'] === 'consistent_fail') { $consistentFailCases++; }
    if ($e['assigned_plans'] > 0) {
        $assignedCases++;
    }
    if ($e['executed_plans'] > 0) {
        $executedCases++;
    } else {
        $neverCases++;
    }
    $totalPassedPlans += $e['passed_plans'];
    $totalFailedPlans += $e['failed_plans'];
    $totalBlockedPlans += $e['blocked_plans'];
    $totalNotRunPlans += $e['not_run_plans'];
    $totalAssignedPlans += $e['assigned_plans'];
    $totalExecutedPlans += $e['executed_plans'];
    foreach ($e['plan_results'] as $pr) {
        if ($pr['status'] !== 'never') {
            $planSet[intval($pr['plan_id'])] = true;
        }
    }
}

$planVerdictCount = $totalExecutedPlans > 0
    ? round(100.0 * $totalPassedPlans / $totalExecutedPlans, 1)
    : 0.0;
$divergenceRate = $executedCases > 0
    ? round(100.0 * $divergentCases / $executedCases, 1)
    : 0.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($divergentCases > 0) {
    $verdict = 'divergent';
} elseif ($consistentFailCases > 0) {
    $verdict = 'fail_spread';
} elseif ($neverCases === $totalCases) {
    $verdict = 'unexecuted';
} elseif ($neverCases > 0 || $bandCounts['single_plan'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'healthy';
}

$summary = array(
    'cases' => $totalCases,
    'plans' => count($planNames),
    'plans_with_evidence' => count($planSet),
    'assigned_cases' => $assignedCases,
    'executed_cases' => $executedCases,
    'never_cases' => $neverCases,
    'divergent_cases' => $divergentCases,
    'divergence_rate' => $divergenceRate,
    'consistent_pass' => $bandCounts['consistent_pass'],
    'consistent_fail' => $bandCounts['consistent_fail'],
    'consistent_blocked' => $bandCounts['consistent_blocked'],
    'single_plan' => $bandCounts['single_plan'],
    'no_result' => $bandCounts['no_result'],
    'total_assigned_plans' => $totalAssignedPlans,
    'total_executed_plans' => $totalExecutedPlans,
    'passed_plans' => $totalPassedPlans,
    'failed_plans' => $totalFailedPlans,
    'blocked_plans' => $totalBlockedPlans,
    'not_run_plans' => $totalNotRunPlans,
    'plan_pass_rate' => $planVerdictCount,
    'verdict' => $verdict,
);

$rows = array();
foreach ($allCases as $e) {
    if ($planId > 0) {
        $hasPlan = false;
        foreach ($e['plan_results'] as $pr) {
            if (intval($pr['plan_id']) === $planId) {
                $hasPlan = true;
                break;
            }
        }
        if (!$hasPlan) { continue; }
    }
    if ($bandFilter !== 'all' && $e['band'] !== $bandFilter) { continue; }
    if ($statusFilter !== 'all' && $e['latest_status'] !== $statusFilter) { continue; }
    if ($q !== '') {
        $hay = function_exists('mb_strtolower')
            ? mb_strtolower($e['tcase_name'] . ' ' . $e['external_full'] . ' ' .
                            $e['suite_path'] . ' ' . $e['summary'], 'UTF-8')
            : strtolower($e['tcase_name'] . ' ' . $e['external_full'] . ' ' .
                         $e['suite_path'] . ' ' . $e['summary']);
        if (strpos($hay, $qLower) === false) { continue; }
    }
    $rows[] = $e;
}
$rank = array('divergent' => 0, 'consistent_fail' => 1, 'single_plan' => 2,
              'consistent_blocked' => 3, 'no_result' => 4, 'consistent_pass' => 5, 'never' => 6);
usort($rows, function ($a, $b) use ($rank) {
    $ra = $rank[$a['band']] ?? 9;
    $rb = $rank[$b['band']] ?? 9;
    if ($ra !== $rb) { return $ra - $rb; }
    if ($a['distinct_statuses'] !== $b['distinct_statuses']) {
        return $b['distinct_statuses'] - $a['distinct_statuses'];
    }
    return strcasecmp($a['suite_path'] . '/' . $a['tcase_name'],
                      $b['suite_path'] . '/' . $b['tcase_name']);
});

if ($action === 'detail') {
    $tcaseId = tcpdPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tcpdFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($scope[$tcaseId])) {
        tcpdFail(404, 'tcase_not_found', 'Test case not found in this scope');
    }
    $entry = $evaluate($tcaseId);
    $recentRuns = $entry['recent'];
    unset($entry['recent']);
    tcpdOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $entry,
        'recent' => $recentRuns,
    ));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'tc-plan-divergence-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_id', 'tcase_name', 'suite_path', 'version',
        'band', 'assigned_plans', 'executed_plans', 'passed_plans', 'failed_plans',
        'blocked_plans', 'not_run_plans', 'distinct_statuses', 'latest_status',
        'latest_ts', 'age_days', 'modification_ts',
    );
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fwrite($out, implode(';', array_map('tcpdCsvCell', $cols)) . "\r\n");
    foreach ($rows as $r) {
        $line = array(
            $r['tcase_id'], $r['external_full'], $r['tcase_name'], $r['suite_path'],
            $r['version'], $r['band'], $r['assigned_plans'], $r['executed_plans'],
            $r['passed_plans'], $r['failed_plans'], $r['blocked_plans'],
            $r['not_run_plans'], $r['distinct_statuses'], $r['latest_status'],
            $r['latest_ts'], $r['age_days'] === null ? '' : $r['age_days'],
            $r['modification_ts'],
        );
        fwrite($out, implode(';', array_map('tcpdCsvCell', $line)) . "\r\n");
    }
    fclose($out);
    exit;
}

tcpdOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filtersPayload,
    'filter' => $filterPayload,
    'summary' => $summary,
    'rows' => $rows,
));
