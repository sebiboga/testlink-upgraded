<?php
/**
 * Test Case Reuse Inventory BFF (Refs #2167).
 *
 * Read-only project report answering which test cases of the latest design are
 * actually reused across test plans and which are dead design (never assigned).
 *
 * Actions: GET|HEAD ?action=init|report|detail&tproject_id=N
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

function tcrOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload);
    exit;
}

function tcrFail($httpCode, $code, $message = '')
{
    tcrOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tcrPositiveInt($raw)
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

function tcrDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tcrPct($num, $den)
{
    return $den > 0 ? round(100.0 * $num / $den, 1) : 0.0;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tcrFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tcrFail(401, 'not_authenticated');
}
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tcrFail(401, 'not_authenticated');
}

$rawAction = $_GET['action'] ?? 'init';
if (is_array($rawAction)) {
    tcrFail(400, 'invalid_request');
}
$action = strtolower(trim((string)$rawAction));
if (!in_array($action, array('init', 'report', 'detail'), true)) {
    tcrFail(400, 'invalid_request');
}

$tprojectId = tcrPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tcrPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tcrFail(400, 'invalid_request');
}

// Rights are proved on the ADDRESSED project BEFORE it is resolved so a real
// and a bogus id answer the same 403 (no existence oracle).
if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcreuseaudit: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . intval($tprojectId), 'AUDIT');
    tcrFail(403, 'no_right');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions',
    'testplan_tcversions', 'testplans', 'executions',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    tcrFail(404, 'tproject_not_found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tcrDecode($project['project_name']),
    'prefix' => (string)$project['prefix'],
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
            $suites[$id] = array('name' => tcrDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tcrDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePath = array();
$tcrWalk = function ($id) use (&$suitePath, &$suites) {
    if (isset($suitePath[$id])) {
        return $suitePath[$id];
    }
    $parts = array();
    $cur = $id;
    $guard = 0;
    while ($cur > 0 && isset($suites[$cur]) && $guard < 32) {
        $parts[] = $suites[$cur]['name'];
        $cur = $suites[$cur]['parent'];
        $guard++;
    }
    $suitePath[$id] = implode(' / ', array_reverse($parts));
    return $suitePath[$id];
};

$suiteList = array();
foreach ($suites as $id => $s) {
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $tcrWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$bandCatalogue = array('unused', 'single', 'reused');
$filters = array(
    'suites' => $suiteList,
    'bands' => $bandCatalogue,
);

if ($action === 'init') {
    tcrOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
    ));
}

$suiteId = tcrPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tcrFail(400, 'invalid_request');
}
$bandFilter = isset($_GET['band']) && !is_array($_GET['band'])
    ? strtolower(trim((string)$_GET['band'])) : '';
if ($bandFilter === '' || $bandFilter === 'all' || $bandFilter === '0') {
    $bandFilter = '';
}
if ($bandFilter !== '' && !in_array($bandFilter, $bandCatalogue, true)) {
    tcrFail(400, 'invalid_request');
}

$tcaseId = 0;
if ($action === 'detail') {
    $tcaseId = tcrPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tcrFail(400, 'invalid_request');
    }
    if (!isset($cases[$tcaseId])) {
        tcrFail(404, 'tcase_not_found');
    }
}

// Latest design + total version count of every case in the project.
$versions = array();
$latestVersion = array();
$externalId = array();
$versionCount = array();
$versionsByCase = array();
$allCaseIds = array_keys($cases);
if (count($allCaseIds) > 0) {
    foreach (array_chunk($allCaseIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.tc_external_id, " .
            "       tv.version, tv.summary " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $r) {
                $tvid = intval($r['tcversion_id']);
                $cid = intval($r['tcase_id']);
                $versions[$tvid] = array(
                    'tcase_id' => $cid,
                    'version' => intval($r['version']),
                    'summary' => tcrDecode($r['summary']),
                );
                $latestVersion[$cid] = $tvid;
                $externalId[$cid] = intval($r['tc_external_id']);
                $versionCount[$cid] = ($versionCount[$cid] ?? 0) + 1;
                $versionsByCase[$cid][] = $tvid;
            }
        }
    }
}

// Assignments (testplan_tcversions) scoped to the plans of THIS project.
$linksByCase = array();
$plansByCase = array();
$projectPlans = array();
$versionIds = array_keys($versions);
foreach (array_chunk($versionIds, 400) as $chunk) {
    $in = implode(',', array_map('intval', $chunk));
    $linkRs = $db->get_recordset(
        "SELECT tptv.tcversion_id, tptv.testplan_id " .
        "FROM {$tbl['testplan_tcversions']} tptv " .
        "JOIN {$tbl['testplans']} tp ON tp.id = tptv.testplan_id " .
        "WHERE tp.testproject_id = " . intval($tprojectId) .
        "  AND tptv.tcversion_id IN (" . $in . ")");
    if (is_array($linkRs)) {
        foreach ($linkRs as $r) {
            $tvid = intval($r['tcversion_id']);
            $cid = intval($versions[$tvid]['tcase_id'] ?? 0);
            $planId = intval($r['testplan_id']);
            if ($cid <= 0) {
                continue;
            }
            $linksByCase[$cid] = ($linksByCase[$cid] ?? 0) + 1;
            if (!isset($plansByCase[$cid])) {
                $plansByCase[$cid] = array();
            }
            $plansByCase[$cid][$planId] = true;
            $projectPlans[$planId] = true;
        }
    }
}

// Executions of these versions, again scoped to the project's plans.
$execByCase = array();
$lastExec = array();
foreach (array_chunk($versionIds, 400) as $chunk) {
    $in = implode(',', array_map('intval', $chunk));
    $execRs = $db->get_recordset(
        "SELECT e.tcversion_id, COUNT(*) AS runs, MAX(e.execution_ts) AS last_ts " .
        "FROM {$tbl['executions']} e " .
        "JOIN {$tbl['testplans']} tp ON tp.id = e.testplan_id " .
        "WHERE tp.testproject_id = " . intval($tprojectId) .
        "  AND e.tcversion_id IN (" . $in . ") " .
        "GROUP BY e.tcversion_id");
    if (is_array($execRs)) {
        foreach ($execRs as $r) {
            $cid = intval($versions[intval($r['tcversion_id'])]['tcase_id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            $execByCase[$cid] = ($execByCase[$cid] ?? 0) + intval($r['runs']);
            if (!isset($lastExec[$cid]) || strcmp((string)$r['last_ts'], (string)$lastExec[$cid]) > 0) {
                $lastExec[$cid] = (string)$r['last_ts'];
            }
        }
    }
}

$tcrEval = function ($id) use ($cases, $latestVersion, $versions, $versionCount,
    $externalId, $plansByCase, $linksByCase, $execByCase, $lastExec,
    $projectPrefix, $tcrWalk) {
    $tvid = $latestVersion[$id] ?? 0;
    $v = $tvid > 0 ? $versions[$tvid] : null;
    $ext = intval($externalId[$id] ?? 0);
    $plans = isset($plansByCase[$id]) ? count($plansByCase[$id]) : 0;
    $links = isset($linksByCase[$id]) ? intval($linksByCase[$id]) : 0;
    $execs = isset($execByCase[$id]) ? intval($execByCase[$id]) : 0;

    if ($plans <= 0) {
        $band = 'unused';
    } elseif ($plans === 1) {
        $band = 'single';
    } else {
        $band = 'reused';
    }

    return array(
        'tcase_id' => $id,
        'tcase_name' => $cases[$id]['name'],
        'external_raw' => $ext,
        'external_id' => ($ext > 0) ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $tcrWalk($cases[$id]['suite']),
        'version' => $v ? intval($v['version']) : 0,
        'versions' => intval($versionCount[$id] ?? 0),
        'plans' => $plans,
        'links' => $links,
        'executions' => $execs,
        'last_execution' => isset($lastExec[$id]) ? $lastExec[$id] : '',
        'band' => $band,
    );
};

$evaluated = array();
foreach ($cases as $id => $c) {
    $evaluated[$id] = $tcrEval($id);
}

// Detail: which plans use this case, with their own link/execution counts.
if ($action === 'detail') {
    if (!isset($evaluated[$tcaseId])) {
        tcrFail(404, 'tcase_not_found');
    }
    $e = $evaluated[$tcaseId];
    $caseVersions = $versionsByCase[$tcaseId] ?? array();
    $planRows = array();
    if (count($caseVersions) > 0) {
        $in = implode(',', array_map('intval', $caseVersions));
        $linkRs = $db->get_recordset(
            "SELECT tptv.testplan_id, COUNT(*) AS links " .
            "FROM {$tbl['testplan_tcversions']} tptv " .
            "JOIN {$tbl['testplans']} tp ON tp.id = tptv.testplan_id " .
            "WHERE tp.testproject_id = " . intval($tprojectId) .
            "  AND tptv.tcversion_id IN (" . $in . ") " .
            "GROUP BY tptv.testplan_id");
        $planMeta = array();
        if (is_array($linkRs)) {
            foreach ($linkRs as $r) {
                $pid = intval($r['testplan_id']);
                $planMeta[$pid] = array(
                    'testplan_id' => $pid,
                    'name' => '',
                    'active' => 0,
                    'links' => intval($r['links']),
                    'executions' => 0,
                    'last_execution' => '',
                );
            }
        }
        if (count($planMeta) > 0) {
            $pin = implode(',', array_map('intval', array_keys($planMeta)));
            $nameRs = $db->get_recordset(
                "SELECT tp.id, n.name, tp.active FROM {$tbl['testplans']} tp " .
                "JOIN {$tbl['nodes_hierarchy']} n ON n.id = tp.id WHERE tp.id IN (" . $pin . ")");
            if (is_array($nameRs)) {
                foreach ($nameRs as $r) {
                    $pid = intval($r['id']);
                    if (isset($planMeta[$pid])) {
                        $planMeta[$pid]['name'] = tcrDecode($r['name']);
                        $planMeta[$pid]['active'] = intval($r['active']);
                    }
                }
            }
            $execRs = $db->get_recordset(
                "SELECT e.testplan_id, COUNT(*) AS runs, MAX(e.execution_ts) AS last_ts " .
                "FROM {$tbl['executions']} e " .
                "WHERE e.testplan_id IN (" . $pin . ") AND e.tcversion_id IN (" . $in . ") " .
                "GROUP BY e.testplan_id");
            if (is_array($execRs)) {
                foreach ($execRs as $r) {
                    $pid = intval($r['testplan_id']);
                    if (isset($planMeta[$pid])) {
                        $planMeta[$pid]['executions'] = intval($r['runs']);
                        $planMeta[$pid]['last_execution'] = (string)$r['last_ts'];
                    }
                }
            }
            $planRows = array_values($planMeta);
            usort($planRows, function ($a, $b) {
                if ($a['executions'] !== $b['executions']) {
                    return $b['executions'] - $a['executions'];
                }
                return strcasecmp($a['name'], $b['name']);
            });
        }
    }
    $e['plans_detail'] = $planRows;
    tcrOut(array('status' => 'ok', 'code' => 200, 'context' => $context, 'case' => $e));
}

// Suite scope narrows KPIs, verdict, roll-up and table.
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

$summary = array(
    'total_cases' => count($scope),
    'total_versions' => 0,
    'total_plans' => 0,
    'linked_cases' => 0,
    'unused_cases' => 0,
    'single_use_cases' => 0,
    'reused_cases' => 0,
    'reuse_rate_pct' => 0.0,
    'unused_rate_pct' => 0.0,
    'total_links' => 0,
    'total_executions' => 0,
    'executed_cases' => 0,
    'never_executed' => 0,
    'verdict' => 'no_data',
);
$scopePlans = array();
foreach ($scope as $id => $c) {
    $e = $evaluated[$id];
    $summary['total_versions'] += $e['versions'];
    $summary['total_links'] += $e['links'];
    $summary['total_executions'] += $e['executions'];
    if ($e['plans'] > 0) {
        $summary['linked_cases']++;
    }
    if ($e['band'] === 'unused') {
        $summary['unused_cases']++;
    } elseif ($e['band'] === 'single') {
        $summary['single_use_cases']++;
    } else {
        $summary['reused_cases']++;
    }
    if ($e['executions'] > 0) {
        $summary['executed_cases']++;
    } elseif ($e['plans'] > 0) {
        $summary['never_executed']++;
    }
    if (isset($plansByCase[$id])) {
        foreach ($plansByCase[$id] as $pid => $true) {
            $scopePlans[$pid] = true;
        }
    }
}
$summary['total_plans'] = count($scopePlans);
$summary['reuse_rate_pct'] = tcrPct($summary['reused_cases'], $summary['total_cases']);
$summary['unused_rate_pct'] = tcrPct($summary['unused_cases'], $summary['total_cases']);
if ($summary['total_cases'] === 0) {
    $summary['verdict'] = 'no_data';
} elseif ($summary['linked_cases'] === 0) {
    $summary['verdict'] = 'dead_design';
} elseif ($summary['unused_rate_pct'] > 25.0) {
    $summary['verdict'] = 'at_risk';
} elseif ($summary['unused_cases'] > 0 || $summary['single_use_cases'] > 0) {
    $summary['verdict'] = 'watch';
} else {
    $summary['verdict'] = 'healthy';
}

$rows = array();
foreach ($scope as $id => $c) {
    $e = $evaluated[$id];
    if ($bandFilter !== '' && $e['band'] !== $bandFilter) {
        continue;
    }
    $rows[] = $e;
}
$bandRank = array('unused' => 0, 'single' => 1, 'reused' => 2);
usort($rows, function ($a, $b) use ($bandRank) {
    $ra = $bandRank[$a['band']] ?? 9;
    $rb = $bandRank[$b['band']] ?? 9;
    if ($ra !== $rb) {
        return $ra - $rb;
    }
    return strcasecmp($a['tcase_name'], $b['tcase_name']);
});

// Per-suite roll-up over the addressed scope (band filter not applied so the
// roll-up always reflects the full specification shape of the scope).
$rollup = array();
foreach ($scope as $id => $c) {
    $e = $evaluated[$id];
    $sid = intval($c['suite']);
    if (!isset($rollup[$sid])) {
        $rollup[$sid] = array(
            'suite_id' => $sid,
            'suite_path' => $tcrWalk($sid),
            'cases' => 0,
            'unused' => 0,
            'single' => 0,
            'reused' => 0,
            'links' => 0,
            'executions' => 0,
        );
    }
    $rollup[$sid]['cases']++;
    $rollup[$sid][$e['band']]++;
    $rollup[$sid]['links'] += $e['links'];
    $rollup[$sid]['executions'] += $e['executions'];
}
$rollupRows = array_values($rollup);
usort($rollupRows, function ($a, $b) {
    if ($a['unused'] !== $b['unused']) {
        return $b['unused'] - $a['unused'];
    }
    return strcasecmp($a['suite_path'], $b['suite_path']);
});

tcrOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filters,
    'filter' => array('suite_id' => $suiteId, 'band' => $bandFilter),
    'summary' => $summary,
    'suites' => $rollupRows,
    'rows' => $rows,
));
