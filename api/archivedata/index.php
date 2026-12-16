<?php
/**
 * Test Case Archive Data BFF (Refs #2172).
 *
 * Read-only project archive of the design history TestLink keeps in
 * `tcversions`: every authored version of every test case of one project,
 * active or retired, with its summary, importance, execution type, author,
 * timestamps, step count and requirement links. The retired
 * `lib/testcases/archiveData.php` renderer used to expose a single test case at
 * a time; this screen answers the archive question for the whole specification.
 *
 * Actions
 *   GET|HEAD ?action=projects
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&status=all|active|retired][&q=Q]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C
 *   GET|HEAD ?action=csv&tproject_id=P[...]
 *
 * Security: session auth, shared same-origin guard and `mgt_view_tc` on the
 * ADDRESSED project checked BEFORE the project is resolved (no #1697 oracle).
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

function adtOut($payload, $code = null)
{
    if ($code !== null) { http_response_code($code); }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function adtFail($httpCode, $code, $message = '')
{
    adtOut(array('status' => 'error', 'code' => $code,
                 'message' => $message !== '' ? $message : $code), $httpCode);
}

function adtPositiveInt($raw)
{
    if ($raw === null || is_array($raw)) { return 0; }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) { return 0; }
    $n = intval($raw);
    return $n > 0 ? $n : 0;
}

function adtDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function adtText($value)
{
    return trim(strip_tags(adtDecode($value)));
}

function adtCsvCell($value)
{
    $s = adtDecode($value);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    $s = str_replace(array("\r", "\n"), array(' ', ' '), $s);
    return (strpos($s, ';') !== false || strpos($s, '"') !== false)
        ? '"' . str_replace('"', '""', $s) . '"' : $s;
}

function adtLabel($labels, $key, $fallback)
{
    return isset($labels[$key]) && is_string($labels[$key]) && $labels[$key] !== ''
        ? adtDecode($labels[$key]) : $fallback;
}

$method = strtoupper(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    adtFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);
$userId = isset($_SESSION['userID']) ? intval($_SESSION['userID']) : 0;
if ($userId <= 0) { adtFail(401, 'not_authenticated', 'Not authenticated'); }
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) { adtFail(401, 'not_authenticated', 'User not found'); }

$action = strtolower(trim((string)(isset($_GET['action']) ? $_GET['action'] : 'report')));
if (!in_array($action, array('projects', 'report', 'detail', 'csv'), true)) {
    adtFail(400, 'invalid_request', 'Unknown action');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions', 'tcsteps', 'req_coverage', 'users',
));

$locale = trim((string)(isset($_GET['locale']) ? $_GET['locale'] : 'en'));
if (!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/', $locale)) { $locale = 'en'; }
$labels = array();
$labelPath = __DIR__ . '/../../gui/templates/i18n/' . $locale . '.json';
if (is_file($labelPath)) {
    $decoded = json_decode((string)file_get_contents($labelPath), true);
    if (is_array($decoded)) { $labels = $decoded; }
}

function adtCanView($db, $user, $projectId)
{
    return (bool)$user->hasRight($db, 'mgt_view_tc', $projectId, 0, true);
}

function adtDeny($userId, $projectId)
{
    tLog('BFF archivedata: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . intval($projectId), 'AUDIT');
    adtFail(403, 'no_right', 'mgt_view_tc right required');
}

if ($action === 'projects') {
    $rs = $db->get_recordset(
        "SELECT p.id, p.prefix, n.name AS project_name FROM {$tbl['testprojects']} p " .
        "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id ORDER BY n.name");
    $projects = array();
    if (is_array($rs)) {
        foreach ($rs as $p) {
            $pid = intval($p['id']);
            if ($pid > 0 && adtCanView($db, $user, $pid)) {
                $projects[] = array('id' => $pid, 'name' => adtDecode($p['project_name']),
                                    'prefix' => adtDecode($p['prefix']));
            }
        }
    }
    adtOut(array('status' => 'ok', 'projects' => $projects));
}

$tprojectId = adtPositiveInt(isset($_GET['tproject_id']) ? $_GET['tproject_id'] : null);
if ($tprojectId <= 0) {
    $tprojectId = adtPositiveInt(isset($_SESSION['testprojectID']) ? $_SESSION['testprojectID'] : null);
}
if ($tprojectId <= 0) { adtFail(400, 'invalid_request', 'Missing or invalid tproject_id'); }
if (!adtCanView($db, $user, $tprojectId)) { adtDeny($userId, $tprojectId); }

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name, p.notes " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    adtFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$prefix = adtDecode((string)$project['prefix']);
$context = array(
    'tproject_id' => $tprojectId,
    'tproject_name' => adtDecode((string)$project['project_name']),
    'prefix' => $prefix,
);

$treeSql =
    "WITH RECURSIVE tree AS (" .
    "  SELECT n.id, n.name, n.parent_id, n.node_type_id, 0 AS depth " .
    "  FROM {$tbl['nodes_hierarchy']} n " .
    "  WHERE n.parent_id = " . intval($tprojectId) . " AND n.node_type_id IN (2,3) " .
    "  UNION ALL " .
    "  SELECT c.id, c.name, c.parent_id, c.node_type_id, t.depth + 1 " .
    "  FROM {$tbl['nodes_hierarchy']} c JOIN tree t ON c.parent_id = t.id " .
    "  WHERE c.node_type_id IN (2,3) AND t.depth < 32" .
    ") SELECT id, name, parent_id, node_type_id, depth FROM tree";
$treeRs = $db->get_recordset($treeSql);
$suites = array();
$cases = array();
if (is_array($treeRs)) {
    foreach ($treeRs as $n) {
        $id = intval($n['id']);
        if (intval($n['node_type_id']) === 2) {
            $suites[$id] = array('name' => adtDecode($n['name']), 'parent' => intval($n['parent_id']));
        } elseif (intval($n['node_type_id']) === 3) {
            $cases[$id] = array('name' => adtDecode($n['name']), 'suite' => intval($n['parent_id']));
        }
    }
}
$suitePaths = array();
$suitePath = function ($id) use (&$suitePaths, &$suites) {
    if (isset($suitePaths[$id])) { return $suitePaths[$id]; }
    $parts = array();
    $cur = $id;
    $guard = 0;
    while ($cur > 0 && isset($suites[$cur]) && $guard < 32) {
        $parts[] = $suites[$cur]['name'];
        $cur = $suites[$cur]['parent'];
        $guard++;
    }
    $suitePaths[$id] = implode(' / ', array_reverse($parts));
    return $suitePaths[$id];
};
$suiteList = array();
foreach ($suites as $id => $s) {
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $suitePath($id));
}
usort($suiteList, function ($a, $b) { return strcasecmp($a['path'], $b['path']); });

$suiteId = adtPositiveInt(isset($_GET['suite_id']) ? $_GET['suite_id'] : null);
$status = strtolower(trim((string)(isset($_GET['status']) ? $_GET['status'] : 'all')));
if (!in_array($status, array('all', 'active', 'retired'), true)) { $status = 'all'; }
$q = trim((string)(isset($_GET['q']) ? $_GET['q'] : ''));
if (strlen($q) > 120) { $q = substr($q, 0, 120); }
$q = preg_replace('/[\x00-\x1F\x7F]/', '', $q);
$qSql = addslashes($q);
$filter = array('suite_id' => $suiteId, 'status' => $status, 'q' => $q);

$caseIds = array_keys($cases);
if ($suiteId > 0) {
    $inScope = array();
    foreach ($caseIds as $cid) {
        $cur = isset($cases[$cid]) ? intval($cases[$cid]['suite']) : 0;
        $guard = 0;
        while ($cur > 0 && $guard < 32) {
            if ($cur === $suiteId) { $inScope[] = $cid; break; }
            $cur = isset($suites[$cur]) ? intval($suites[$cur]['parent']) : 0;
            $guard++;
        }
    }
    $caseIds = $inScope;
}

$versions = array();
if (count($caseIds) > 0) {
    $chunks = array_chunk($caseIds, 500);
    foreach ($chunks as $chunk) {
        $ids = implode(',', array_map('intval', $chunk));
        $sql = "SELECT v.id AS version_id, v.tcase_id, v.version, v.tc_external_id, " .
               "v.summary, v.preconditions, v.importance, v.execution_type, " .
               "v.estimated_exec_duration, v.author_id, v.creation_ts, v.updater_id, " .
               "v.modification_ts, v.active, v.status, " .
               "u.login AS author_login, up.login AS updater_login " .
               "FROM {$tbl['tcversions']} v " .
               "LEFT JOIN {$tbl['users']} u ON u.id = v.author_id " .
               "LEFT JOIN {$tbl['users']} up ON up.id = v.updater_id " .
               "WHERE v.tcase_id IN ({$ids}) ORDER BY v.tcase_id, v.version";
        $rs = $db->get_recordset($sql);
        if (is_array($rs)) {
            foreach ($rs as $r) {
                $versions[] = $r;
            }
        }
    }
}

$stepCounts = array();
$reqCounts = array();
$versionIds = array();
foreach ($versions as $v) { $versionIds[] = intval($v['version_id']); }
foreach (array_chunk($versionIds, 500) as $chunk) {
    $ids = implode(',', array_map('intval', $chunk));
    $rs = $db->get_recordset(
        "SELECT parent_id, COUNT(*) AS n FROM {$tbl['tcsteps']} " .
        "WHERE parent_id IN ({$ids}) AND active = 1 GROUP BY parent_id");
    if (is_array($rs)) {
        foreach ($rs as $r) { $stepCounts[intval($r['parent_id'])] = intval($r['n']); }
    }
    $rs = $db->get_recordset(
        "SELECT tcversion_id, COUNT(DISTINCT req_id) AS n FROM {$tbl['req_coverage']} " .
        "WHERE tcversion_id IN ({$ids}) AND is_active = 1 GROUP BY tcversion_id");
    if (is_array($rs)) {
        foreach ($rs as $r) { $reqCounts[intval($r['tcversion_id'])] = intval($r['n']); }
    }
}

$rows = array();
$summary = array('cases' => 0, 'versions' => 0, 'active' => 0, 'retired' => 0,
                 'retired_rate' => 0.0, 'cases_with_archive' => 0, 'steps' => 0,
                 'with_steps' => 0, 'linked_versions' => 0, 'requirements' => 0,
                 'high' => 0, 'automated' => 0, 'estimates' => 0, 'total_estimate' => 0.0);
$perCase = array();
foreach ($versions as $v) {
    $cid = intval($v['tcase_id']);
    if (!isset($cases[$cid])) { continue; }
    $vid = intval($v['version_id']);
    $active = intval($v['active']) === 1;
    $summaryText = adtText($v['summary']);
    $searchBlob = $cases[$cid]['name'] . ' ' . $summaryText . ' ' . $prefix . '-' . intval($v['tc_external_id']);
    if ($q !== '' && stripos($searchBlob, $q) === false) { continue; }
    if ($status === 'active' && !$active) { continue; }
    if ($status === 'retired' && $active) { continue; }
    $steps = isset($stepCounts[$vid]) ? $stepCounts[$vid] : 0;
    $reqs = isset($reqCounts[$vid]) ? $reqCounts[$vid] : 0;
    $execType = intval($v['execution_type']) === 2 ? 'automated' : 'manual';
    $importance = intval($v['importance']);
    $importanceBand = $importance === 3 ? 'high' : ($importance === 2 ? 'medium' : 'low');
    $estimate = $v['estimated_exec_duration'] === null ? null : (float)$v['estimated_exec_duration'];
    $row = array(
        'tcase_id' => $cid,
        'version_id' => $vid,
        'tcase_name' => $cases[$cid]['name'],
        'suite_path' => $suitePath(intval($cases[$cid]['suite'])),
        'external_id' => intval($v['tc_external_id']),
        'external_full' => (($prefix !== '' ? $prefix . '-' : '') . intval($v['tc_external_id'])),
        'version' => intval($v['version']),
        'status' => $active ? 'active' : 'retired',
        'importance' => $importance,
        'importance_band' => $importanceBand,
        'execution_type' => $execType,
        'summary' => $summaryText,
        'preconditions' => adtText($v['preconditions']),
        'author' => adtText(isset($v['author_login']) ? $v['author_login'] : ''),
        'updater' => adtText(isset($v['updater_login']) ? $v['updater_login'] : ''),
        'creation_ts' => (string)$v['creation_ts'],
        'modification_ts' => (string)$v['modification_ts'],
        'steps' => $steps,
        'requirements' => $reqs,
        'estimate' => $estimate,
        'state' => intval($v['status']),
    );
    $rows[] = $row;
    if (!isset($perCase[$cid])) { $perCase[$cid] = array(); }
    $perCase[$cid][] = $row;
}

usort($rows, function ($a, $b) {
    $c = strcasecmp($a['tcase_name'], $b['tcase_name']);
    return $c !== 0 ? $c : ($b['version'] - $a['version']);
});

foreach ($rows as $r) {
    $summary['versions']++;
    if ($r['status'] === 'active') { $summary['active']++; } else { $summary['retired']++; }
    $summary['steps'] += $r['steps'];
    if ($r['steps'] > 0) { $summary['with_steps']++; }
    if ($r['requirements'] > 0) { $summary['linked_versions']++; }
    $summary['requirements'] += $r['requirements'];
    if ($r['importance_band'] === 'high') { $summary['high']++; }
    if ($r['execution_type'] === 'automated') { $summary['automated']++; }
    if ($r['estimate'] !== null) {
        $summary['estimates']++;
        $summary['total_estimate'] += $r['estimate'];
    }
}
$summary['cases'] = count($perCase);
foreach ($perCase as $vers) {
    if (count($vers) > 1) { $summary['cases_with_archive']++; }
}
$summary['retired_rate'] = $summary['versions'] > 0
    ? round(100.0 * $summary['retired'] / $summary['versions'], 1) : 0.0;
$summary['avg_steps'] = $summary['versions'] > 0
    ? round($summary['steps'] / $summary['versions'], 1) : 0.0;
$summary['total_estimate'] = round($summary['total_estimate'], 2);
$summary['verdict'] = $summary['versions'] === 0 ? 'no_data'
    : ($summary['retired_rate'] >= 50 ? 'at_risk'
    : ($summary['retired_rate'] > 0 ? 'watch' : 'clean'));

if ($action === 'detail') {
    $tcaseId = adtPositiveInt(isset($_GET['tcase_id']) ? $_GET['tcase_id'] : null);
    if ($tcaseId <= 0) { adtFail(400, 'invalid_request', 'Missing or invalid tcase_id'); }
    if (!isset($cases[$tcaseId])) { adtFail(404, 'tcase_not_found', 'Test case not found'); }
    $detail = array();
    foreach ($perCase[$tcaseId] ?? array() as $r) {
        $detail[] = $r;
    }
    if (count($detail) === 0) { adtFail(404, 'tcase_not_found', 'Test case not found'); }
    usort($detail, function ($a, $b) { return $b['version'] - $a['version']; });
    adtOut(array('status' => 'ok', 'case' => array(
        'tcase_id' => $tcaseId,
        'tcase_name' => $cases[$tcaseId]['name'],
        'suite_path' => $suitePath(intval($cases[$tcaseId]['suite'])),
        'versions' => $detail,
    )));
}

if ($action === 'csv') {
    $head = array('colCase', 'colExternalId', 'colSuite', 'colVersion', 'colStatus',
                  'colImportance', 'colExecType', 'colAuthor', 'colCreated', 'colModified',
                  'colSteps', 'colRequirements', 'colEstimate', 'colSummary');
    $lines = array(implode(';', array_map(function ($k) use ($labels) {
        return adtCsvCell(adtLabel($labels, 'adt.' . $k, $k));
    }, $head)));
    foreach ($rows as $r) {
        $lines[] = implode(';', array_map('adtCsvCell', array(
            $r['tcase_name'], $r['external_full'], $r['suite_path'], $r['version'],
            adtLabel($labels, 'adt.status' . ucfirst($r['status']), $r['status']),
            adtLabel($labels, 'adt.imp' . ucfirst($r['importance_band']), $r['importance_band']),
            adtLabel($labels, 'adt.exec' . ucfirst($r['execution_type']), $r['execution_type']),
            $r['author'], $r['creation_ts'], $r['modification_ts'], $r['steps'],
            $r['requirements'], $r['estimate'] === null ? '' : $r['estimate'], $r['summary'],
        )));
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="testlink-archive-' . intval($tprojectId) . '.csv"');
    echo "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    exit;
}

adtOut(array(
    'status' => 'ok',
    'context' => $context,
    'filters' => array(
        'suites' => $suiteList,
        'statuses' => array('all', 'active', 'retired'),
    ),
    'filter' => $filter,
    'summary' => $summary,
    'rows' => array_slice($rows, 0, 2000),
    'truncated' => count($rows) > 2000,
));
