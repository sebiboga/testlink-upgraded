<?php
require_once(__DIR__ . '/../../config.inc.php');
require_once('common.php');
require_once('testproject.class.php');

doSessionStart();
require_once(__DIR__ . '/../_guard.php');
bffSameOriginGuard();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function tkcOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    $json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        http_response_code(500);
        echo '{"status":"error","code":"json_encode_failed"}';
        exit;
    }
    echo $json;
    exit;
}

function tkcFail($httpCode, $code, $message = '')
{
    tkcOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tkcInt($raw)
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

function tkcDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tkcPct($part, $total)
{
    return $total > 0 ? round(100.0 * $part / $total, 1) : 0.0;
}

function tkcIdList($ids)
{
    $out = array();
    foreach (array_keys($ids) as $id) {
        $out[] = intval($id);
    }
    return implode(',', $out);
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tkcFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tkcFail(401, 'not_authenticated', 'Not authenticated');
}
bffEnforceSession($db);

$user = tlUser::getByID($db, intval($userId));
if (is_null($user)) {
    tkcFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('projects', 'init', 'report', 'detail'), true)) {
    tkcFail(400, 'invalid_request', 'Unknown action');
}
if ($action === 'detail' && tkcInt($_GET['tcversion_id'] ?? null) <= 0) {
    tkcFail(400, 'invalid_request', 'Missing or invalid tcversion_id');
}
if (isset($_GET['tproject_id']) && tkcInt($_GET['tproject_id']) <= 0) {
    tkcFail(400, 'invalid_request', 'Invalid tproject_id');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'keywords', 'testcase_keywords',
    'tcversions',
));

function tkcReadableProjects($db, $user, $tables)
{
    $rows = $db->get_recordset(
        "SELECT tp.id, nh.name, tp.prefix FROM {$tables['testprojects']} tp" .
        " JOIN {$tables['nodes_hierarchy']} nh ON nh.id = tp.id" .
        " WHERE tp.active = 1 ORDER BY nh.name");
    $items = array();
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $pid = intval($row['id']);
            if ($pid <= 0 || !$user->hasRight($db, 'mgt_view_tc', $pid, null, true)) {
                continue;
            }
            $items[] = array(
                'id' => $pid,
                'name' => tkcDecode($row['name']),
                'prefix' => tkcDecode($row['prefix']),
            );
        }
    }
    return $items;
}

if ($action === 'projects') {
    tkcOut(array('status' => 'ok', 'code' => 200,
        'projects' => tkcReadableProjects($db, $user, $tbl)));
}

$projectId = tkcInt($_GET['tproject_id'] ?? null);
if ($projectId <= 0) {
    $projectId = tkcInt($_SESSION['testprojectID'] ?? null);
}
if ($projectId <= 0) {
    $readable = tkcReadableProjects($db, $user, $tbl);
    if (count($readable) > 0) {
        $projectId = intval($readable[0]['id']);
    }
}
if ($projectId <= 0) {
    tkcFail(404, 'project_not_found', 'No readable test project');
}

if (!$user->hasRight($db, 'mgt_view_tc', $projectId, null, true)) {
    tLog('BFF tckeywordcoverage: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $projectId, 'AUDIT');
    tkcFail(403, 'no_right', 'mgt_view_tc right required');
}

$projectRows = $db->get_recordset(
    "SELECT tp.id, nh.name, tp.prefix FROM {$tbl['testprojects']} tp" .
    " JOIN {$tbl['nodes_hierarchy']} nh ON nh.id = tp.id" .
    " WHERE tp.id = " . intval($projectId));
if (!is_array($projectRows) || count($projectRows) === 0) {
    tkcFail(404, 'project_not_found', 'Test project not found');
}
$project = $projectRows[0];
$prefix = tkcDecode($project['prefix']);
$context = array(
    'tproject_id' => $projectId,
    'tproject_name' => tkcDecode($project['name']),
    'prefix' => $prefix,
);

$projectMgr = new testproject($db);
$testcaseIds = array();
$projectMgr->get_all_testcases_id($projectId, $testcaseIds);
$testcaseSet = array();
foreach ((array)$testcaseIds as $tcId) {
    $testcaseSet[intval($tcId)] = true;
}

$nodeRows = $db->get_recordset(
    "SELECT id, name, parent_id, node_type_id FROM {$tbl['nodes_hierarchy']} ORDER BY id");
$nodes = array();
if (is_array($nodeRows)) {
    foreach ($nodeRows as $row) {
        $nodes[intval($row['id'])] = array(
            'id' => intval($row['id']),
            'name' => tkcDecode($row['name']),
            'parent_id' => intval($row['parent_id']),
            'node_type_id' => intval($row['node_type_id']),
        );
    }
}

function tkcSuitePath($tcId, $nodes)
{
    $path = array();
    $current = isset($nodes[$tcId]) ? intval($nodes[$tcId]['parent_id']) : 0;
    $guard = 0;
    while ($current > 0 && isset($nodes[$current]) && $guard < 40) {
        $node = $nodes[$current];
        if ($node['node_type_id'] === 1) {
            break;
        }
        array_unshift($path, $node['name']);
        $current = intval($node['parent_id']);
        $guard++;
    }
    return implode(' / ', $path);
}

$versionIds = array();
if (count($testcaseSet) > 0) {
    $raw = $db->get_recordset(
        "SELECT id FROM {$tbl['nodes_hierarchy']} WHERE parent_id IN (" .
        tkcIdList($testcaseSet) . ")");
    if (is_array($raw)) {
        foreach ($raw as $row) {
            $versionIds[intval($row['id'])] = true;
        }
    }
}

$versions = array();
if (count($versionIds) > 0) {
    $raw = $db->get_recordset(
        "SELECT id, version, tc_external_id, summary, active FROM {$tbl['tcversions']}" .
        " WHERE id IN (" . tkcIdList($versionIds) . ") ORDER BY version DESC");
    if (is_array($raw)) {
        foreach ($raw as $row) {
            $vid = intval($row['id']);
            $vnode = isset($nodes[$vid]) ? $nodes[$vid] : null;
            if (is_null($vnode)) {
                continue;
            }
            $tcId = intval($vnode['parent_id']);
            if (!isset($testcaseSet[$tcId])) {
                continue;
            }
            if (!isset($versions[$tcId]) || intval($row['version']) > $versions[$tcId]['version']) {
                $versions[$tcId] = array(
                    'tcversion_id' => $vid,
                    'testcase_id' => $tcId,
                    'version' => intval($row['version']),
                    'external_id' => $prefix . '-' . intval($row['tc_external_id']),
                    'name' => isset($nodes[$tcId]) ? $nodes[$tcId]['name'] : '',
                    'suite' => tkcSuitePath($tcId, $nodes),
                    'summary' => tkcDecode($row['summary']),
                    'active' => intval($row['active']) === 1,
                );
            }
        }
    }
}

$links = array();
if (count($versionIds) > 0) {
    $raw = $db->get_recordset(
        "SELECT tk.tcversion_id, tk.keyword_id, k.keyword FROM {$tbl['testcase_keywords']} tk" .
        " JOIN {$tbl['keywords']} k ON k.id = tk.keyword_id" .
        " WHERE k.testproject_id = " . intval($projectId) .
        " AND tk.tcversion_id IN (" . tkcIdList($versionIds) . ") ORDER BY k.keyword");
    if (is_array($raw)) {
        foreach ($raw as $row) {
            $vid = intval($row['tcversion_id']);
            $links[$vid][] = array(
                'keyword_id' => intval($row['keyword_id']),
                'name' => tkcDecode($row['keyword']),
            );
        }
    }
}

$rows = array();
foreach ($versions as $v) {
    $vid = intval($v['tcversion_id']);
    $tags = isset($links[$vid]) ? $links[$vid] : array();
    $count = count($tags);
    $rows[] = array(
        'tcversion_id' => $vid,
        'testcase_id' => intval($v['testcase_id']),
        'external_id' => $v['external_id'],
        'name' => $v['name'],
        'suite' => $v['suite'],
        'version' => $v['version'],
        'active' => $v['active'],
        'summary' => $v['summary'],
        'keywords' => $count,
        'keyword_names' => $count > 0
            ? implode(', ', array_map(function ($k) { return $k['name']; }, $tags)) : '',
        'verdict' => $count === 0 ? 'untagged' : ($count === 1 ? 'single' : 'covered'),
    );
}
usort($rows, function ($a, $b) {
    $c = strcmp($a['suite'], $b['suite']);
    if ($c !== 0) {
        return $c;
    }
    return strcmp($a['name'], $b['name']);
});

$total = count($rows);
$tagged = 0;
$keywordLinks = 0;
$suites = array();
$verdicts = array('untagged' => 0, 'single' => 0, 'covered' => 0);
foreach ($rows as $row) {
    if ($row['keywords'] > 0) {
        $tagged++;
    }
    $keywordLinks += $row['keywords'];
    $verdicts[$row['verdict']]++;
    if ($row['suite'] !== '') {
        $suites[$row['suite']] = true;
    }
}
$coverage = tkcPct($tagged, $total);
$verdict = $total === 0 ? 'no_data' : ($coverage === 0.0 ? 'untagged'
    : ($coverage < 50.0 ? 'at_risk' : ($coverage < 100.0 ? 'watch' : 'complete')));

$summary = array(
    'testcases_total' => $total,
    'testcases_tagged' => $tagged,
    'testcases_untagged' => $total - $tagged,
    'keyword_links' => $keywordLinks,
    'coverage_pct' => $coverage,
    'suites_involved' => count($suites),
    'verdicts' => $verdicts,
    'verdict' => $verdict,
);

$payload = array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'summary' => $summary,
    'rows' => $rows,
);

if ($action === 'detail') {
    $tcversionId = tkcInt($_GET['tcversion_id'] ?? null);
    if ($tcversionId <= 0) {
        tkcFail(400, 'invalid_request', 'Missing or invalid tcversion_id');
    }
    $found = null;
    foreach ($rows as $row) {
        if (intval($row['tcversion_id']) === $tcversionId) {
            $found = $row;
            break;
        }
    }
    if (is_null($found)) {
        tkcFail(404, 'testcase_not_found', 'Test case version not found in this project');
    }
    $tags = isset($links[$tcversionId]) ? $links[$tcversionId] : array();
    tkcOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'testcase' => $found,
        'keywords' => $tags,
    ));
}

if ($action === 'init') {
    tkcOut(array('status' => 'ok', 'code' => 200,
        'context' => $context, 'summary' => $summary,
        'projects' => tkcReadableProjects($db, $user, $tbl)));
}

tkcOut($payload);
