<?php
/**
 * Test Case Design Profile report - BFF (Refs #2169).
 *
 * Net-new read-only project report (gui/templates/testcases/tcDesignProfile.html).
 * 1.9.20 never surfaced more than one test case at a time, so a manager could
 * not answer a simple test-specification governance question: what does the
 * DESIGN of this project actually look like - how many HIGH priority cases,
 * how much of it is automated, how many cases carry an execution time
 * estimate, and where are those concentrated across suites?
 *
 * The unit is the TEST CASE of the addressed test project, profiled through its
 * LATEST design version (`tcversions`, highest `version`). Fields:
 *   - importance     1 = low, 2 = medium, 3 = high (TestLink default 2)
 *   - execution_type 1 = manual, 2 = automated
 *   - estimated_exec_duration  minutes (decimal), NULL/<=0 = no estimate
 *   - steps          active step nodes (node_type_id = 9, joined to tcsteps)
 *   - active / is_open / status   design state of the latest version
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *       -> context (project) + suite list + filter catalogues
 *   GET|HEAD ?action=report&tproject_id=P
 *             [&suite_id=S][&priority=all|high|medium|low|unknown]
 *             [&exec_type=all|manual|automated|unknown]
 *             [&estimate=all|with|without]
 *       -> summary KPIs + per-test-case rows + per-suite roll-up
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C
 *       -> latest design profile + full version list of one test case
 *
 * Scope semantics: the suite filter narrows the whole universe and therefore
 * the KPIs/verdict; the priority / execution-type / estimate filters narrow
 * ONLY the returned table (the distribution tiles keep describing the scope).
 *
 * Security: session authentication, the shared BFF same-origin guard and the
 * `mgt_view_tc` right on the ADDRESSED test project, checked BEFORE the project
 * is resolved (a real and a bogus id answer the same 403, no existence oracle),
 * denials logged at AUDIT.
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

function tdpOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tdpFail($httpCode, $code, $message = '')
{
    tdpOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tdpPositiveInt($raw)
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

function tdpDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tdpPriorityBand($importance)
{
    $i = intval($importance);
    if ($i >= 3) {
        return 'high';
    }
    if ($i === 2) {
        return 'medium';
    }
    if ($i === 1) {
        return 'low';
    }
    return 'unknown';
}

function tdpExecLabel($type)
{
    $t = intval($type);
    if ($t === 2) {
        return 'automated';
    }
    if ($t === 1) {
        return 'manual';
    }
    return 'unknown';
}

function tdpPriorityRank($band)
{
    $ranks = array('high' => 4, 'medium' => 3, 'low' => 2, 'unknown' => 1);
    return $ranks[$band] ?? 0;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tdpFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tdpFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tdpFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail'), true)) {
    tdpFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = tdpPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tdpPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tdpFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

// Right checked on the ADDRESSED project before any lookup (no #1697 oracle).
if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcdesignprofile: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tdpFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions', 'tcsteps',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    tdpFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tdpDecode($project['project_name']),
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
            $suites[$id] = array('name' => tdpDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tdpDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePath = array();
$tdpWalk = function ($id) use (&$suitePath, &$suites) {
    if (isset($suitePath[$id])) {
        return $suitePath[$id];
    }
    $parts = array();
    $cur = $id;
    $guard = 0;
    while ($cur > 0 && isset($suites[$cur]) && $guard < 32) {
        $parts[] = $suites[$cur]['name'];
        $cur = intval($suites[$cur]['parent']);
        $guard++;
    }
    $suitePath[$id] = implode(' / ', array_reverse($parts));
    return $suitePath[$id];
};

$suiteList = array();
foreach ($suites as $id => $s) {
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $tdpWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$filters = array(
    'suites' => $suiteList,
    'priorities' => array('high', 'medium', 'low', 'unknown'),
    'exec_types' => array('manual', 'automated', 'unknown'),
    'estimates' => array('with', 'without'),
);

if ($action === 'init') {
    tdpOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
    ));
}

$suiteId = tdpPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tdpFail(400, 'invalid_request', 'Unknown suite_id');
}

$priorityFilter = isset($_GET['priority']) && !is_array($_GET['priority'])
    ? strtolower(trim((string)$_GET['priority'])) : '';
if ($priorityFilter === '' || $priorityFilter === 'all' || $priorityFilter === '0') {
    $priorityFilter = '';
}
if ($priorityFilter !== '' && !in_array($priorityFilter, $filters['priorities'], true)) {
    tdpFail(400, 'invalid_request', 'Unknown priority');
}

$execFilter = isset($_GET['exec_type']) && !is_array($_GET['exec_type'])
    ? strtolower(trim((string)$_GET['exec_type'])) : '';
if ($execFilter === '' || $execFilter === 'all' || $execFilter === '0') {
    $execFilter = '';
}
if ($execFilter !== '' && !in_array($execFilter, $filters['exec_types'], true)) {
    tdpFail(400, 'invalid_request', 'Unknown exec_type');
}

$estimateFilter = isset($_GET['estimate']) && !is_array($_GET['estimate'])
    ? strtolower(trim((string)$_GET['estimate'])) : '';
if ($estimateFilter === '' || $estimateFilter === 'all' || $estimateFilter === '0') {
    $estimateFilter = '';
}
if ($estimateFilter !== '' && !in_array($estimateFilter, $filters['estimates'], true)) {
    tdpFail(400, 'invalid_request', 'Unknown estimate');
}

$tcaseId = 0;
if ($action === 'detail') {
    $tcaseId = tdpPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0 || !isset($cases[$tcaseId])) {
        tdpFail(404, 'tcase_not_found', 'Test case not found in this project');
    }
}

// Scope: the whole project, or one suite subtree, or a single case (detail).
$onlyCase = ($action === 'detail');
$scope = array();
foreach ($cases as $id => $c) {
    if ($onlyCase) {
        if ($id === $tcaseId) {
            $scope[$id] = $c;
        }
        continue;
    }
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

$latest = array();
$versionsByCase = array();
if (count($scopeIds) > 0) {
    foreach (array_chunk($scopeIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.version, " .
            "       tv.tc_external_id, tv.summary, tv.importance, tv.execution_type, " .
            "       tv.estimated_exec_duration, tv.active, tv.is_open, tv.status, " .
            "       tv.creation_ts, tv.modification_ts " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $r) {
                $cid = intval($r['tcase_id']);
                $entry = array(
                    'tcversion_id' => intval($r['tcversion_id']),
                    'version' => intval($r['version']),
                    'external_id' => intval($r['tc_external_id']),
                    'summary' => tdpDecode($r['summary']),
                    'importance' => intval($r['importance']),
                    'execution_type' => intval($r['execution_type']),
                    'estimate' => ($r['estimated_exec_duration'] === null) ? null : (float)$r['estimated_exec_duration'],
                    'active' => intval($r['active']),
                    'is_open' => intval($r['is_open']),
                    'status' => intval($r['status']),
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                );
                $versionsByCase[$cid][] = $entry;
                if (!isset($latest[$cid]) || $entry['version'] >= $latest[$cid]['version']) {
                    $latest[$cid] = $entry;
                }
            }
        }
    }
}

// Active step count of each latest version (testcase_step nodes: type 9).
$stepCount = array();
$latestVersionIds = array();
foreach ($latest as $cid => $m) {
    $latestVersionIds[] = intval($m['tcversion_id']);
}
if (count($latestVersionIds) > 0) {
    foreach (array_chunk($latestVersionIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $stepRs = $db->get_recordset(
            "SELECT n.parent_id AS tcversion_id, COUNT(*) AS steps " .
            "FROM {$tbl['nodes_hierarchy']} n " .
            "JOIN {$tbl['tcsteps']} ts ON ts.id = n.id " .
            "WHERE n.node_type_id = 9 AND n.parent_id IN (" . $in . ") AND ts.active = 1 " .
            "GROUP BY n.parent_id");
        if (is_array($stepRs)) {
            foreach ($stepRs as $r) {
                $stepCount[intval($r['tcversion_id'])] = intval($r['steps']);
            }
        }
    }
}

$evaluate = function ($id) use ($cases, $latest, $stepCount, $projectPrefix, $tdpWalk) {
    $m = $latest[$id] ?? null;
    $band = $m ? tdpPriorityBand($m['importance']) : 'unknown';
    $exec = $m ? tdpExecLabel($m['execution_type']) : 'unknown';
    $estimate = $m ? $m['estimate'] : null;
    $hasEstimate = ($estimate !== null && $estimate > 0);
    $ext = $m ? intval($m['external_id']) : 0;
    $steps = $m ? intval($stepCount[intval($m['tcversion_id'])] ?? 0) : 0;
    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $tdpWalk($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'importance' => $m ? intval($m['importance']) : 0,
        'priority_band' => $band,
        'execution_type' => $m ? intval($m['execution_type']) : 0,
        'exec_label' => $exec,
        'has_estimate' => $hasEstimate,
        'estimate' => $hasEstimate ? round($estimate, 2) : null,
        'steps' => $steps,
        'active' => $m ? intval($m['active']) : 0,
        'is_open' => $m ? intval($m['is_open']) : 0,
        'status' => $m ? intval($m['status']) : 0,
        'summary' => $m ? $m['summary'] : '',
    );
};

if ($action === 'detail') {
    $e = $evaluate($tcaseId);
    $versions = array();
    foreach ($versionsByCase[$tcaseId] ?? array() as $m) {
        $hasEstimate = ($m['estimate'] !== null && $m['estimate'] > 0);
        $versions[] = array(
            'tcversion_id' => intval($m['tcversion_id']),
            'version' => intval($m['version']),
            'importance' => intval($m['importance']),
            'priority_band' => tdpPriorityBand($m['importance']),
            'execution_type' => intval($m['execution_type']),
            'exec_label' => tdpExecLabel($m['execution_type']),
            'has_estimate' => $hasEstimate,
            'estimate' => $hasEstimate ? round($m['estimate'], 2) : null,
            'active' => intval($m['active']),
            'is_open' => intval($m['is_open']),
            'creation_ts' => $m['creation_ts'],
            'modification_ts' => $m['modification_ts'],
            'summary' => $m['summary'],
        );
    }
    usort($versions, function ($a, $b) {
        return $b['version'] - $a['version'];
    });
    $e['versions_list'] = $versions;
    tdpOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $e,
    ));
}

$summary = array(
    'total_cases' => count($scope),
    'high' => 0,
    'medium' => 0,
    'low' => 0,
    'unknown_priority' => 0,
    'manual' => 0,
    'automated' => 0,
    'unknown_exec' => 0,
    'automated_rate' => 0.0,
    'with_estimate' => 0,
    'without_estimate' => 0,
    'avg_estimate' => 0.0,
    'total_estimate' => 0.0,
    'inactive_cases' => 0,
    'with_steps' => 0,
    'total_steps' => 0,
    'avg_steps' => 0.0,
);

$allRows = array();
$suiteRoll = array();
$estimateSum = 0.0;
$estimateCount = 0;
foreach ($scope as $id => $c) {
    $e = $evaluate($id);
    if ($e['priority_band'] === 'high') { $summary['high']++; }
    elseif ($e['priority_band'] === 'medium') { $summary['medium']++; }
    elseif ($e['priority_band'] === 'low') { $summary['low']++; }
    else { $summary['unknown_priority']++; }

    if ($e['exec_label'] === 'automated') { $summary['automated']++; }
    elseif ($e['exec_label'] === 'manual') { $summary['manual']++; }
    else { $summary['unknown_exec']++; }

    if ($e['has_estimate']) {
        $summary['with_estimate']++;
        $estimateSum += $e['estimate'];
        $estimateCount++;
    } else {
        $summary['without_estimate']++;
    }
    if ($e['active'] === 0 || $e['is_open'] === 0) {
        $summary['inactive_cases']++;
    }
    if ($e['steps'] > 0) {
        $summary['with_steps']++;
    }
    $summary['total_steps'] += $e['steps'];

    $sid = $e['suite_id'];
    if (!isset($suiteRoll[$sid])) {
        $suiteRoll[$sid] = array(
            'suite_id' => $sid,
            'suite_path' => $e['suite_path'],
            'cases' => 0,
            'high' => 0,
            'manual' => 0,
            'automated' => 0,
            'with_estimate' => 0,
            'estimate_sum' => 0.0,
            'estimate_n' => 0,
        );
    }
    $suiteRoll[$sid]['cases']++;
    if ($e['priority_band'] === 'high') { $suiteRoll[$sid]['high']++; }
    if ($e['exec_label'] === 'manual') { $suiteRoll[$sid]['manual']++; }
    if ($e['exec_label'] === 'automated') { $suiteRoll[$sid]['automated']++; }
    if ($e['has_estimate']) {
        $suiteRoll[$sid]['with_estimate']++;
        $suiteRoll[$sid]['estimate_sum'] += $e['estimate'];
        $suiteRoll[$sid]['estimate_n']++;
    }

    $allRows[] = $e;
}

$summary['automated_rate'] = $summary['total_cases'] > 0
    ? round(100.0 * $summary['automated'] / $summary['total_cases'], 1) : 0.0;
$summary['avg_estimate'] = $estimateCount > 0
    ? round($estimateSum / $estimateCount, 1) : 0.0;
$summary['total_estimate'] = round($estimateSum, 1);
$summary['avg_steps'] = $summary['total_cases'] > 0
    ? round($summary['total_steps'] / $summary['total_cases'], 1) : 0.0;

if ($summary['total_cases'] === 0) {
    $summary['verdict'] = 'no_data';
} elseif ($summary['automated'] === 0) {
    $summary['verdict'] = 'manual_only';
} elseif ($summary['automated_rate'] < 25) {
    $summary['verdict'] = 'manual_heavy';
} elseif ($summary['automated_rate'] >= 75) {
    $summary['verdict'] = 'automated_heavy';
} else {
    $summary['verdict'] = 'mixed';
}

$rows = array();
foreach ($allRows as $e) {
    if ($priorityFilter !== '' && $e['priority_band'] !== $priorityFilter) {
        continue;
    }
    if ($execFilter !== '' && $e['exec_label'] !== $execFilter) {
        continue;
    }
    if ($estimateFilter === 'with' && !$e['has_estimate']) {
        continue;
    }
    if ($estimateFilter === 'without' && $e['has_estimate']) {
        continue;
    }
    $rows[] = $e;
}
usort($rows, function ($a, $b) {
    $ra = tdpPriorityRank($a['priority_band']);
    $rb = tdpPriorityRank($b['priority_band']);
    if ($ra !== $rb) {
        return $rb - $ra;
    }
    $ea = ($a['estimate'] === null) ? -1 : $a['estimate'];
    $eb = ($b['estimate'] === null) ? -1 : $b['estimate'];
    if ($ea !== $eb) {
        return ($eb > $ea) ? 1 : -1;
    }
    return strcasecmp($a['tcase_name'], $b['tcase_name']);
});

$suiteRows = array();
foreach ($suiteRoll as $sid => $s) {
    $s['avg_estimate'] = $s['estimate_n'] > 0
        ? round($s['estimate_sum'] / $s['estimate_n'], 1) : 0.0;
    $suiteRows[] = $s;
}
usort($suiteRows, function ($a, $b) {
    if ($a['high'] !== $b['high']) {
        return $b['high'] - $a['high'];
    }
    return strcasecmp($a['suite_path'], $b['suite_path']);
});

tdpOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filters,
    'filter' => array(
        'suite_id' => $suiteId,
        'priority' => $priorityFilter,
        'exec_type' => $execFilter,
        'estimate' => $estimateFilter,
    ),
    'summary' => $summary,
    'rows' => $rows,
    'suites' => $suiteRows,
));
