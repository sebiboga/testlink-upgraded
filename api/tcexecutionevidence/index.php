<?php
/**
 * Test Case Execution Evidence Coverage report - BFF (Refs #2199).
 *
 * Net-new read-only project report (gui/templates/testcases/tcExecutionEvidence.html).
 * Answers how much real execution evidence exists, across ALL test plans of the
 * addressed project, for the LATEST design version of every test case.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&status=X][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C[&suite_id=S]
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&status=X][&q=TEXT]
 *
 * Suite filter narrows the whole universe (KPIs, verdict, suites/result catalogue
 * and rows); band, status and search filters narrow ONLY the returned rows.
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

function tceeOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tceeFail($httpCode, $code, $message = '')
{
    tceeOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tceePositiveInt($raw)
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

function tceeDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tceeTrim($value)
{
    return preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string)$value);
}

function tceeCsvCell($v)
{
    $s = (string)$v;
    if ($s !== '' && preg_match('/^[\s\x{00A0}]*[=+\-@\t\r]/u', $s)) {
        $s = "'" . $s;
    }
    return '"' . str_replace('"', '""', $s) . '"';
}

function tceeStatusKey($raw)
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
    tceeFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tceeFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tceeFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tceeFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = tceePositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tceePositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tceeFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcexecutionevidence: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tceeFail(403, 'no_right', 'mgt_view_tc right required');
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
    tceeFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tceeDecode($project['project_name']),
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
            $suites[$id] = array('name' => tceeDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tceeDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePathCache = array();
$tceeWalk = function ($id) use (&$suitePathCache, &$suites) {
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
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $tceeWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$suiteId = tceePositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tceeFail(400, 'invalid_request', 'Unknown suite_id');
}

$bands = array('never', 'single', 'limited', 'established', 'broad');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'tcee.band.' . $b);
}
$bandFilter = strtolower(trim((string)($_GET['band'] ?? 'all')));
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    tceeFail(400, 'invalid_parameter', 'Unknown band');
}

$statuses = array('passed', 'failed', 'blocked', 'not_run', 'unknown');
$statusCatalogue = array();
foreach ($statuses as $st) {
    $statusCatalogue[] = array('key' => $st, 'label_key' => 'tcee.status.' . $st);
}
$statusFilter = strtolower(trim((string)($_GET['status'] ?? 'all')));
if ($statusFilter !== 'all' && !in_array($statusFilter, $statuses, true)) {
    tceeFail(400, 'invalid_parameter', 'Unknown status');
}

$q = tceeTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    tceeFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

if ($action === 'init') {
    tceeOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => array(
            'suites' => $suiteList,
            'bands' => $bandCatalogue,
            'statuses' => $statusCatalogue,
        ),
        'filter' => array(
            'suite_id' => $suiteId,
            'band' => $bandFilter,
            'status' => $statusFilter,
            'q' => $q,
        ),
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
                    'summary' => tceeDecode($r['summary']),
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

$planRs = $db->get_recordset(
    "SELECT tp.id, n.name FROM {$tbl['testplans']} tp " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = tp.id " .
    "WHERE tp.testproject_id = " . intval($tprojectId));
$planNames = array();
$planIds = array();
if (is_array($planRs)) {
    foreach ($planRs as $r) {
        $pid = intval($r['id']);
        $planNames[$pid] = tceeDecode($r['name']);
        $planIds[] = $pid;
    }
}

$buildNames = array();
$buildRs = $db->get_recordset(
    "SELECT b.id, b.name FROM {$tbl['builds']} b " .
    "JOIN {$tbl['testplans']} tp ON tp.id = b.testplan_id " .
    "WHERE tp.testproject_id = " . intval($tprojectId));
if (is_array($buildRs)) {
    foreach ($buildRs as $r) {
        $buildNames[intval($r['id'])] = tceeDecode($r['name']);
    }
}

$platformNames = array();
$platRs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['platforms']} WHERE testproject_id = " . intval($tprojectId));
if (is_array($platRs)) {
    foreach ($platRs as $r) {
        $platformNames[intval($r['id'])] = tceeDecode($r['name']);
    }
}

$userNames = array();
$userRs = $db->get_recordset(
    "SELECT id, login, first, last FROM {$tbl['users']}");
if (is_array($userRs)) {
    foreach ($userRs as $r) {
        $uid = intval($r['id']);
        $full = tceeTrim(tceeDecode($r['first']) . ' ' . tceeDecode($r['last']));
        $userNames[$uid] = $full !== '' ? $full : tceeDecode($r['login']);
    }
}

$agg = array();
$recent = array();
$versionRunCounts = array();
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
            if ($cid <= 0 || !isset($scope[$cid])) {
                continue;
            }
            if (!isset($agg[$cid])) {
                $agg[$cid] = array(
                    'total_runs' => 0, 'latest_version_runs' => 0,
                    'plans' => array(), 'builds' => array(), 'testers' => array(),
                    'passed' => 0, 'failed' => 0, 'blocked' => 0, 'not_run' => 0, 'unknown' => 0,
                    'first_ts' => (string)$e['execution_ts'],
                    'latest_ts' => (string)$e['execution_ts'],
                    'latest_status' => tceeStatusKey($e['status']),
                    'latest_id' => intval($e['id']),
                );
            }
            $a = &$agg[$cid];
            $a['total_runs']++;
            if (isset($latest[$cid]) && $vid === intval($latest[$cid]['tcversion_id'])) {
                $a['latest_version_runs']++;
            }
            $a['plans'][intval($e['testplan_id'])] = true;
            $a['builds'][intval($e['build_id'])] = true;
            $a['testers'][intval($e['tester_id'])] = true;
            $sk = tceeStatusKey($e['status']);
            if (isset($a[$sk])) {
                $a[$sk]++;
            } else {
                $a['unknown']++;
            }
            $ts = (string)$e['execution_ts'];
            $eid = intval($e['id']);
            if ($ts < $a['first_ts']) {
                $a['first_ts'] = $ts;
            }
            if ($ts > $a['latest_ts'] || ($ts === $a['latest_ts'] && $eid >= $a['latest_id'])) {
                $a['latest_ts'] = $ts;
                $a['latest_status'] = $sk;
                $a['latest_id'] = $eid;
            }
            unset($a);
            $versionRunCounts[$vid] = ($versionRunCounts[$vid] ?? 0) + 1;
            $entry = array(
                'id' => intval($e['id']),
                'version' => 0,
                'plan' => $planNames[intval($e['testplan_id'])] ?? ('#' . intval($e['testplan_id'])),
                'build' => $buildNames[intval($e['build_id'])] ?? ('#' . intval($e['build_id'])),
                'platform' => $platformNames[intval($e['platform_id'])] ?? '',
                'tester' => $userNames[intval($e['tester_id'])] ?? '',
                'status' => tceeStatusKey($e['status']),
                'execution_ts' => (string)$e['execution_ts'],
            );
            foreach ($versionsByCase[$cid] as $v) {
                if ($v['tcversion_id'] === $vid) {
                    $entry['version'] = intval($v['version']);
                    break;
                }
            }
            if (!isset($recent[$cid])) {
                $recent[$cid] = array();
            }
            array_unshift($recent[$cid], $entry);
            if (count($recent[$cid]) > 20) {
                array_pop($recent[$cid]);
            }
        }
    }
}

$dbNow = (string)$db->fetchOneValue('SELECT NOW()');
$nowTs = strtotime($dbNow);
if ($nowTs === false) {
    $nowTs = time();
}

$evaluate = function ($id) use ($cases, $latest, $agg, $recent, $projectPrefix,
                                  $tceeWalk, $versionsByCase, $versionRunCounts, $nowTs) {
    $m = $latest[$id] ?? null;
    $a = $agg[$id] ?? array(
        'total_runs' => 0, 'latest_version_runs' => 0,
        'plans' => array(), 'builds' => array(), 'testers' => array(),
        'passed' => 0, 'failed' => 0, 'blocked' => 0, 'not_run' => 0, 'unknown' => 0,
        'first_ts' => '', 'latest_ts' => '', 'latest_status' => 'never', 'latest_id' => 0,
    );
    $runs = intval($a['total_runs']);
    $plans = count($a['plans']);
    $builds = count($a['builds']);
    $testers = count($a['testers']);
    if ($runs === 0) {
        $band = 'never';
    } elseif ($runs === 1) {
        $band = 'single';
    } elseif ($runs >= 10 && $plans >= 2 && $testers >= 2) {
        $band = 'broad';
    } elseif ($runs >= 5 && ($plans >= 2 || $testers >= 2)) {
        $band = 'established';
    } else {
        $band = 'limited';
    }
    $passRate = $runs > 0 ? round(100.0 * intval($a['passed']) / $runs, 1) : 0.0;
    $ageDays = null;
    if ($a['latest_ts'] !== '') {
        $lts = strtotime($a['latest_ts']);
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
        'suite_path' => $tceeWalk($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'tcversion_id' => $m ? intval($m['tcversion_id']) : 0,
        'summary' => $m ? $m['summary'] : '',
        'active' => $m ? intval($m['active']) : 0,
        'modification_ts' => $m ? $m['modification_ts'] : '',
        'total_runs' => $runs,
        'latest_version_runs' => intval($a['latest_version_runs']),
        'distinct_plans' => $plans,
        'distinct_builds' => $builds,
        'distinct_testers' => $testers,
        'passed' => intval($a['passed']),
        'failed' => intval($a['failed']),
        'blocked' => intval($a['blocked']),
        'not_run' => intval($a['not_run']),
        'pass_rate' => $passRate,
        'latest_status' => $runs > 0 ? $a['latest_status'] : 'never',
        'first_ts' => $a['first_ts'],
        'latest_ts' => $a['latest_ts'],
        'age_days' => $ageDays,
        'band' => $band,
        'versions_count' => count($versionsByCase[$id] ?? array()),
        'recent' => $recent[$id] ?? array(),
        'version_runs' => isset($versionsByCase[$id])
            ? array_map(function ($v) use ($versionRunCounts) {
                return array(
                    'version' => $v['version'],
                    'tcversion_id' => $v['tcversion_id'],
                    'active' => $v['active'],
                    'creation_ts' => $v['creation_ts'],
                    'modification_ts' => $v['modification_ts'],
                    'runs' => intval($versionRunCounts[$v['tcversion_id']] ?? 0),
                    'is_latest' => false,
                );
            }, $versionsByCase[$id])
            : array(),
    );
};

$allCases = array();
foreach ($scope as $id => $c) {
    $allCases[] = $evaluate($id);
}

$totalCases = count($allCases);
$executedCases = 0;
$neverCases = 0;
$totalRuns = 0;
$latestVersionRuns = 0;
$totalPassed = 0;
$totalFailed = 0;
$totalBlocked = 0;
$totalNotRun = 0;
$planSet = array();
$bandCounts = array('never' => 0, 'single' => 0, 'limited' => 0, 'established' => 0, 'broad' => 0);
$staleCases = 0;
foreach ($allCases as $e) {
    if ($e['total_runs'] > 0) { $executedCases++; } else { $neverCases++; }
    if ($e['age_days'] === null || $e['age_days'] > 90) { $staleCases++; }
    $totalRuns += $e['total_runs'];
    $latestVersionRuns += $e['latest_version_runs'];
    $totalPassed += $e['passed'];
    $totalFailed += $e['failed'];
    $totalBlocked += $e['blocked'];
    $totalNotRun += $e['not_run'];
    $bandCounts[$e['band']]++;
}
foreach ($agg as $a) {
    foreach ($a['plans'] as $pid => $_) {
        $planSet[$pid] = true;
    }
}
$planEvidence = count($planSet);
$buildRsAll = $db->get_recordset(
    "SELECT DISTINCT b.id FROM {$tbl['builds']} b " .
    "JOIN {$tbl['executions']} e ON e.build_id = b.id " .
    "JOIN {$tbl['testplans']} tp ON tp.id = b.testplan_id " .
    "WHERE tp.testproject_id = " . intval($tprojectId));
$totalBuilds = is_array($buildRsAll) ? count($buildRsAll) : 0;
$testerRsAll = $db->get_recordset(
    "SELECT DISTINCT e.tester_id FROM {$tbl['executions']} e " .
    "JOIN {$tbl['testplans']} tp ON tp.id = e.testplan_id " .
    "WHERE tp.testproject_id = " . intval($tprojectId) . " AND e.tester_id > 0");
$totalTesters = is_array($testerRsAll) ? count($testerRsAll) : 0;

$passRate = $totalRuns > 0 ? round(100.0 * $totalPassed / $totalRuns, 1) : 0.0;
$avgRuns = $totalCases > 0 ? round(1.0 * $totalRuns / $totalCases, 1) : 0.0;
$neverRate = $totalCases > 0 ? round(100.0 * $neverCases / $totalCases, 1) : 0.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($executedCases === 0) {
    $verdict = 'unexecuted';
} elseif ($neverRate >= 40.0 || ($totalRuns > 0 && $passRate < 50.0)) {
    $verdict = 'at_risk';
} elseif ($neverCases > 0 || $staleCases > 0 || $bandCounts['single'] > 0 || $bandCounts['limited'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'healthy';
}

$summary = array(
    'cases' => $totalCases,
    'executed_cases' => $executedCases,
    'never_cases' => $neverCases,
    'never_rate' => $neverRate,
    'total_runs' => $totalRuns,
    'latest_version_runs' => $latestVersionRuns,
    'avg_runs' => $avgRuns,
    'passed' => $totalPassed,
    'failed' => $totalFailed,
    'blocked' => $totalBlocked,
    'not_run' => $totalNotRun,
    'pass_rate' => $passRate,
    'distinct_plans' => count($planNames),
    'plans_with_evidence' => $planEvidence,
    'distinct_builds' => $totalBuilds,
    'distinct_testers' => $totalTesters,
    'stale_cases' => $staleCases,
    'never' => $bandCounts['never'],
    'single' => $bandCounts['single'],
    'limited' => $bandCounts['limited'],
    'established' => $bandCounts['established'],
    'broad' => $bandCounts['broad'],
    'verdict' => $verdict,
);

$rows = array();
foreach ($allCases as $e) {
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
$rank = array('never' => 0, 'single' => 1, 'limited' => 2, 'established' => 3, 'broad' => 4);
usort($rows, function ($a, $b) use ($rank) {
    $ra = $rank[$a['band']] ?? 9;
    $rb = $rank[$b['band']] ?? 9;
    if ($ra !== $rb) { return $ra - $rb; }
    if ($a['total_runs'] !== $b['total_runs']) { return $a['total_runs'] - $b['total_runs']; }
    return strcasecmp($a['suite_path'] . '/' . $a['tcase_name'],
                      $b['suite_path'] . '/' . $b['tcase_name']);
});

if ($action === 'detail') {
    $tcaseId = tceePositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tceeFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($scope[$tcaseId])) {
        tceeFail(404, 'tcase_not_found', 'Test case not found in this scope');
    }
    $entry = $evaluate($tcaseId);
    $versions = $entry['version_runs'];
    $latestVid = intval($entry['tcversion_id']);
    foreach ($versions as &$v) {
        $v['is_latest'] = intval($v['tcversion_id']) === $latestVid;
    }
    unset($v);
    usort($versions, function ($x, $y) { return $y['version'] - $x['version']; });
    $recentRuns = $entry['recent'] ?? array();
    unset($entry['version_runs'], $entry['recent']);
    tceeOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $entry,
        'versions' => $versions,
        'recent' => $recentRuns,
    ));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'tc-execution-evidence-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_id', 'tcase_name', 'suite_path', 'version',
        'band', 'total_runs', 'latest_version_runs', 'distinct_plans',
        'distinct_builds', 'distinct_testers', 'passed', 'failed',
        'blocked', 'not_run', 'pass_rate', 'latest_status', 'first_ts',
        'latest_ts', 'age_days', 'modification_ts',
    );
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fwrite($out, implode(';', array_map('tceeCsvCell', $cols)) . "\r\n");
    foreach ($rows as $r) {
        $line = array(
            $r['tcase_id'], $r['external_full'], $r['tcase_name'], $r['suite_path'],
            $r['version'], $r['band'], $r['total_runs'], $r['latest_version_runs'],
            $r['distinct_plans'], $r['distinct_builds'], $r['distinct_testers'],
            $r['passed'], $r['failed'], $r['blocked'], $r['not_run'],
            $r['pass_rate'], $r['latest_status'], $r['first_ts'], $r['latest_ts'],
            $r['age_days'] === null ? '' : $r['age_days'], $r['modification_ts'],
        );
        fwrite($out, implode(';', array_map('tceeCsvCell', $line)) . "\r\n");
    }
    fclose($out);
    exit;
}

tceeOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => array(
        'suites' => $suiteList,
        'bands' => $bandCatalogue,
        'statuses' => $statusCatalogue,
    ),
    'filter' => array(
        'suite_id' => $suiteId,
        'band' => $bandFilter,
        'status' => $statusFilter,
        'q' => $q,
    ),
    'summary' => $summary,
    'rows' => $rows,
));
