<?php
/**
 * Test Suite Structure Profile BFF (Refs #2164).
 *
 * Actions: GET|HEAD ?action=init|report
 *
 * Net-new read-only project report. Answers "how is this specification
 * organised?" from nodes_hierarchy alone: for every test suite of the addressed
 * project it reports depth, direct child suites, direct test cases, the test
 * cases of its whole subtree and a size band (empty/tiny/small/medium/large),
 * plus project KPIs, a depth histogram and a structure verdict.
 *
 * Security: session auth + same-origin guard + bffEnforceSession; mgt_view_tc
 * checked on the ADDRESSED project BEFORE the project is resolved (#1697
 * no-oracle). 400/401/403/404/405 machine codes.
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

function sstOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload);
    exit;
}

function sstFail($httpCode, $code, $message = '')
{
    sstOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function sstPositiveInt($raw)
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

function sstDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function sstPct($num, $den)
{
    return $den > 0 ? round(100.0 * $num / $den, 1) : 0.0;
}

function sstBand($count)
{
    if ($count <= 0) {
        return 'empty';
    }
    if ($count <= 5) {
        return 'tiny';
    }
    if ($count <= 20) {
        return 'small';
    }
    if ($count <= 50) {
        return 'medium';
    }
    return 'large';
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    sstFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    sstFail(401, 'not_authenticated');
}
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    sstFail(401, 'not_authenticated');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report'), true)) {
    sstFail(400, 'invalid_request');
}

$rawTproject = $_GET['tproject_id'] ?? null;
if ($rawTproject !== null && $rawTproject !== '') {
    $tprojectId = sstPositiveInt($rawTproject);
    if ($tprojectId <= 0) {
        sstFail(400, 'invalid_request');
    }
} else {
    $tprojectId = sstPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    sstFail(400, 'invalid_request');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF suitestructure: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    sstFail(403, 'no_right');
}

$tbl = tlObjectWithDB::getDBTables(array('testprojects', 'nodes_hierarchy'));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    sstFail(404, 'tproject_not_found');
}
$project = $projRs[0];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => sstDecode($project['project_name']),
    'prefix' => (string)$project['prefix'],
);

$filters = array(
    'bands' => array('empty', 'tiny', 'small', 'medium', 'large'),
);

if ($action === 'init') {
    sstOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
        'limits' => array('min_cases' => 0),
    ));
}

$treeSql =
    "WITH RECURSIVE tree AS (" .
    "  SELECT n.id, n.name, n.parent_id, n.node_type_id, 1 AS depth " .
    "  FROM {$tbl['nodes_hierarchy']} n " .
    "  WHERE n.parent_id = " . intval($tprojectId) . " AND n.node_type_id IN (2,3) " .
    "  UNION ALL " .
    "  SELECT c.id, c.name, c.parent_id, c.node_type_id, t.depth + 1 " .
    "  FROM {$tbl['nodes_hierarchy']} c " .
    "  JOIN tree t ON c.parent_id = t.id " .
    "  WHERE t.node_type_id = 2 AND c.node_type_id IN (2,3) AND t.depth < 32" .
    ") SELECT id, name, parent_id, node_type_id, depth FROM tree";

$suites = array();
$directCases = array();
$totalCases = 0;
$treeRs = $db->get_recordset($treeSql);
if (is_array($treeRs)) {
    foreach ($treeRs as $r) {
        $id = intval($r['id']);
        $type = intval($r['node_type_id']);
        if ($type === 2) {
            $suites[$id] = array(
                'name' => sstDecode($r['name']),
                'parent' => intval($r['parent_id']),
                'depth' => intval($r['depth']),
            );
        } elseif ($type === 3) {
            $parent = intval($r['parent_id']);
            if (!isset($directCases[$parent])) {
                $directCases[$parent] = 0;
            }
            $directCases[$parent]++;
            $totalCases++;
        }
    }
}

$childrenSuites = array();
foreach ($suites as $sid => $s) {
    $p = $s['parent'];
    if (!isset($childrenSuites[$p])) {
        $childrenSuites[$p] = 0;
    }
    $childrenSuites[$p]++;
}

$subtreeMemo = array();
$sstSubtree = function ($id) use (&$sstSubtree, &$subtreeMemo, &$suites, &$childrenSuites, &$directCases) {
    if (isset($subtreeMemo[$id])) {
        return $subtreeMemo[$id];
    }
    $total = isset($directCases[$id]) ? intval($directCases[$id]) : 0;
    foreach ($suites as $sid => $s) {
        if ($s['parent'] === $id) {
            $total += $sstSubtree($sid);
        }
    }
    $subtreeMemo[$id] = $total;
    return $total;
};

$pathMemo = array();
$sstPath = function ($id) use (&$sstPath, &$pathMemo, &$suites) {
    if (isset($pathMemo[$id])) {
        return $pathMemo[$id];
    }
    $parts = array();
    $cur = $id;
    $guard = 0;
    while ($cur > 0 && isset($suites[$cur]) && $guard < 32) {
        array_unshift($parts, $suites[$cur]['name']);
        $cur = $suites[$cur]['parent'];
        $guard++;
    }
    $pathMemo[$id] = implode(' / ', $parts);
    return $pathMemo[$id];
};

$rows = array();
$emptySuites = 0;
$maxDepth = 0;
$deepestPath = '';
$largestPath = '';
$largestCases = 0;
$depthHistogram = array();

foreach ($suites as $id => $s) {
    $subtree = $sstSubtree($id);
    $direct = isset($directCases[$id]) ? intval($directCases[$id]) : 0;
    $child = isset($childrenSuites[$id]) ? intval($childrenSuites[$id]) : 0;
    $path = $sstPath($id);
    $band = sstBand($subtree);
    if ($subtree === 0) {
        $emptySuites++;
    }
    if ($s['depth'] > $maxDepth) {
        $maxDepth = $s['depth'];
        $deepestPath = $path;
    }
    if ($subtree > $largestCases) {
        $largestCases = $subtree;
        $largestPath = $path;
    }
    if (!isset($depthHistogram[$s['depth']])) {
        $depthHistogram[$s['depth']] = 0;
    }
    $depthHistogram[$s['depth']]++;
    $rows[] = array(
        'id' => $id,
        'name' => $s['name'],
        'path' => $path,
        'depth' => intval($s['depth']),
        'child_suites' => $child,
        'direct_cases' => $direct,
        'subtree_cases' => $subtree,
        'band' => $band,
    );
}
usort($rows, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$totalSuites = count($suites);
$nonEmpty = $totalSuites - $emptySuites;
$rootSuites = 0;
foreach ($suites as $sid => $s) {
    if ($s['parent'] === intval($tprojectId)) {
        $rootSuites++;
    }
}
$avgCases = $totalSuites > 0 ? round($totalCases / $totalSuites, 1) : 0.0;
$emptyPct = sstPct($emptySuites, $totalSuites);

$verdict = 'healthy';
if ($totalSuites === 0 && $totalCases === 0) {
    $verdict = 'no_data';
} elseif ($totalCases === 0) {
    $verdict = 'empty';
} elseif ($emptySuites > ($totalSuites / 2) || $maxDepth >= 6) {
    $verdict = 'attention';
} elseif ($emptySuites > 0 || $maxDepth >= 4) {
    $verdict = 'watch';
}

$hist = array();
for ($d = 1; $d <= max(1, $maxDepth); $d++) {
    $hist[] = array('depth' => $d, 'suites' => isset($depthHistogram[$d]) ? $depthHistogram[$d] : 0);
}

$summary = array(
    'total_suites' => $totalSuites,
    'total_cases' => $totalCases,
    'root_suites' => $rootSuites,
    'max_depth' => $maxDepth,
    'empty_suites' => $emptySuites,
    'non_empty_suites' => $nonEmpty,
    'avg_cases' => $avgCases,
    'empty_pct' => $emptyPct,
    'largest_cases' => $largestCases,
    'largest_path' => $largestPath,
    'deepest_path' => $deepestPath,
    'verdict' => $verdict,
);

$filters = array(
    'bands' => array('empty', 'tiny', 'small', 'medium', 'large'),
);

if ($action === 'init') {
    sstOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
        'limits' => array('min_cases' => 0),
    ));
}

$bandFilter = isset($_GET['band']) && !is_array($_GET['band'])
    ? strtolower(trim((string)$_GET['band'])) : '';
if ($bandFilter === '' || $bandFilter === 'all' || $bandFilter === '0') {
    $bandFilter = '';
}
if ($bandFilter !== '' && !in_array($bandFilter, $filters['bands'], true)) {
    sstFail(400, 'invalid_request');
}

$minCases = 0;
if (isset($_GET['min_cases']) && !is_array($_GET['min_cases'])) {
    $raw = trim((string)$_GET['min_cases']);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) {
        sstFail(400, 'invalid_request');
    }
    $minCases = intval($raw);
    if ($minCases < 0 || $minCases > 100000) {
        sstFail(400, 'invalid_request');
    }
}

$filtered = array();
foreach ($rows as $row) {
    if ($bandFilter !== '' && $row['band'] !== $bandFilter) {
        continue;
    }
    if ($row['subtree_cases'] < $minCases) {
        continue;
    }
    $filtered[] = $row;
}

sstOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filter' => array(
        'band' => $bandFilter,
        'min_cases' => $minCases,
    ),
    'filters' => $filters,
    'summary' => $summary,
    'depth_histogram' => $hist,
    'rows' => $filtered,
));
