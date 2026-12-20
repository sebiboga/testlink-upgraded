<?php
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

function dlgOut($payload, $code = null)
{
    if ($code !== null) { http_response_code($code); }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function dlgFail($code, $message = '', $http = null)
{
    dlgOut(array('status' => 'error', 'code' => $code,
                 'message' => $message !== '' ? $message : $code), $http);
}

function dlgInt($raw)
{
    if ($raw === null || is_array($raw)) { return 0; }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) { return 0; }
    $n = intval($raw);
    return $n > 0 ? $n : 0;
}

function dlgDec($s)
{
    return html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function dlgRound($v, $d = 1)
{
    return round((float)$v, $d);
}

function dlgPct($part, $total)
{
    return $total > 0 ? dlgRound(100.0 * $part / $total, 1) : 0.0;
}

function dlgStatus($letter)
{
    switch ((string)$letter) {
        case 'p': return 'passed';
        case 'f': return 'failed';
        case 'b': return 'blocked';
    }
    return 'not_run';
}

function dlgCsv($value)
{
    $s = dlgDec($value);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    return str_replace(array("\r", "\n"), array(' ', ' '), $s);
}

function dlgLabel($labels, $key, $fallback)
{
    return isset($labels[$key]) && is_string($labels[$key]) && $labels[$key] !== ''
        ? dlgDec($labels[$key]) : $fallback;
}

function dlgPath($db, $tbl, $caseId)
{
    $parts = array();
    $current = intval($caseId);
    for ($i = 0; $i < 16 && $current > 0; $i++) {
        $rs = $db->get_recordset(
            "SELECT id, name, parent_id, node_type_id FROM {$tbl['nodes_hierarchy']}" .
            " WHERE id = " . $current);
        if (!is_array($rs) || count($rs) === 0) { break; }
        $node = $rs[0];
        $parent = intval($node['parent_id']);
        if ($i > 0 && intval($node['node_type_id']) !== 1) { $parts[] = dlgDec($node['name']); }
        if (intval($node['node_type_id']) === 1 || $parent === $current) { break; }
        $current = $parent;
    }
    return implode(' / ', array_reverse($parts));
}

function dlgIn($ids)
{
    $clean = array();
    foreach ($ids as $id) {
        $n = intval($id);
        if ($n > 0) { $clean[$n] = $n; }
    }
    return count($clean) > 0 ? implode(',', array_values($clean)) : '0';
}

function dlgChunked(&$target, $sourceIds, $keyField, $nameField)
{
    $ids = array_values(array_unique(array_map('intval', $sourceIds)));
    foreach (array_chunk($ids, 400) as $chunk) {
        if (count($chunk) === 0) { continue; }
        $rs = $GLOBALS['dlgDb']->get_recordset(
            "SELECT {$keyField}, {$nameField} FROM {$GLOBALS['dlgTbl']['nodes_hierarchy']}" .
            " WHERE id IN (" . dlgIn($chunk) . ")");
        if (!is_array($rs)) { continue; }
        foreach ($rs as $r) {
            $target[intval($r[$keyField])] = dlgDec($r[$nameField]);
        }
    }
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    dlgFail('method_not_allowed', 'Method not allowed', 405);
}

$db = new database(DB_TYPE);
doDBConnect($db);
$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) { dlgFail('not_authenticated', 'Not authenticated', 401); }
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) { dlgFail('not_authenticated', 'User not found', 401); }

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    dlgFail('invalid_request', 'Unknown action', 400);
}

$locale = trim((string)($_GET['locale'] ?? 'en'));
if (!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/', $locale)) { $locale = 'en'; }
$labels = array();
$labelPath = __DIR__ . '/../../gui/templates/i18n/' . $locale . '.json';
if (is_file($labelPath)) {
    $decoded = json_decode((string)file_get_contents($labelPath), true);
    if (is_array($decoded)) { $labels = $decoded; }
}

$tplanId = dlgInt($_GET['tplan_id'] ?? null);
$assertedProject = dlgInt($_GET['tproject_id'] ?? null);
$rawBuild = trim((string)($_GET['build_id'] ?? '0'));
$rawPlatform = trim((string)($_GET['platform_id'] ?? '0'));
$rawStatus = strtolower(trim((string)($_GET['status'] ?? 'all')));
$rawVerdict = strtolower(trim((string)($_GET['verdict'] ?? 'all')));
$rawQ = trim((string)($_GET['q'] ?? ''));
$executionId = dlgInt($_GET['execution_id'] ?? null);
if (!preg_match('/^[0-9]+$/', $rawBuild) || !preg_match('/^[0-9]+$/', $rawPlatform)) {
    dlgFail('invalid_parameter', 'Invalid filter', 400);
}
if (!in_array($rawStatus, array('all', 'failed', 'blocked'), true)) {
    dlgFail('invalid_parameter', 'Invalid status filter', 400);
}
if (!in_array($rawVerdict, array('all', 'unlinked', 'linked'), true)) {
    dlgFail('invalid_parameter', 'Invalid verdict filter', 400);
}
$qLen = function_exists('mb_strlen') ? mb_strlen($rawQ, 'UTF-8') : strlen($rawQ);
if ($qLen > 100) { dlgFail('invalid_parameter', 'Search text too long', 400); }
$buildId = intval($rawBuild);
$platformId = intval($rawPlatform);
if ($tplanId <= 0) { dlgFail('invalid_parameter', 'Missing tplan_id', 400); }

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'testprojects', 'builds', 'platforms', 'testplan_platforms',
    'testplan_tcversions', 'tcversions', 'nodes_hierarchy', 'executions',
    'execution_bugs', 'users',
));
$GLOBALS['dlgDb'] = $db;
$GLOBALS['dlgTbl'] = $tbl;

$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . $tplanId);
if (!is_array($planRow) || count($planRow) === 0) {
    dlgFail('tplan_not_found', 'Test plan not found', 404);
}
$projectId = intval($planRow[0]['testproject_id']);
if ($projectId <= 0) { dlgFail('tplan_not_found', 'Plan has no owning project', 404); }
if (!$user->hasRight($db, 'testplan_metrics', $projectId, $tplanId, true)) {
    tLog('BFF defectlinkagegap: user ' . intval($userId) .
         ' denied testplan_metrics on tproject ' . $projectId . ' tplan ' . $tplanId, 'AUDIT');
    dlgFail('no_right', 'testplan_metrics right required', 403);
}
if ($assertedProject > 0 && $assertedProject !== $projectId) {
    dlgFail('project_mismatch', 'Plan belongs to another test project', 404);
}

$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $projectId);
if (is_null($planName) || trim((string)$planName) === '') {
    dlgFail('tplan_not_found', 'Test plan not found', 404);
}
$prefix = '';
$pfx = $db->get_recordset("SELECT prefix FROM {$tbl['testprojects']} WHERE id = " . $projectId);
if (is_array($pfx) && count($pfx) > 0) { $prefix = trim((string)$pfx[0]['prefix']); }

$builds = array();
$rs = $db->get_recordset("SELECT id, name FROM {$tbl['builds']}" .
    " WHERE testproject_id = " . $projectId . " AND active = 1 ORDER BY id");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $builds[] = array('id' => intval($r['id']), 'name' => dlgDec($r['name']));
    }
}
$platformNames = array();
$rs = $db->get_recordset("SELECT id, name FROM {$tbl['platforms']}" .
    " WHERE testproject_id = " . $projectId . " ORDER BY name");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $platformNames[intval($r['id'])] = dlgDec($r['name']);
    }
}
$planPlatformIds = array();
$platformSourceQueries = array(
    "SELECT platform_id AS id FROM {$tbl['testplan_platforms']}" .
        " WHERE testplan_id = " . $tplanId . " AND active = 1",
    "SELECT platform_id AS id FROM {$tbl['testplan_tcversions']}" .
        " WHERE testplan_id = " . $tplanId . " AND platform_id > 0",
    "SELECT platform_id AS id FROM {$tbl['executions']}" .
        " WHERE testplan_id = " . $tplanId . " AND platform_id > 0",
);
foreach ($platformSourceQueries as $sql) {
    $prs = $db->get_recordset($sql);
    if (!is_array($prs)) { continue; }
    foreach ($prs as $r) {
        $pid = intval($r['id']);
        if ($pid > 0 && isset($platformNames[$pid])) { $planPlatformIds[$pid] = true; }
    }
}
if (count($planPlatformIds) === 0) { $planPlatformIds = $platformNames; }
$platforms = array();
foreach ($planPlatformIds as $pid => $unused) {
    $platforms[] = array('id' => intval($pid), 'name' => $platformNames[intval($pid)]);
}
usort($platforms, function ($a, $b) {
    return strcasecmp($a['name'], $b['name']);
});
if ($buildId > 0) {
    $known = false;
    foreach ($builds as $b) { if ($b['id'] === $buildId) { $known = true; break; } }
    if (!$known) { dlgFail('invalid_parameter', 'Unknown build', 400); }
}
if ($platformId > 0) {
    $known = false;
    foreach ($platforms as $p) { if ($p['id'] === $platformId) { $known = true; break; } }
    if (!$known) { dlgFail('invalid_parameter', 'Unknown platform', 400); }
}

$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => dlgDec((string)$planName),
    'tproject_id' => $projectId,
    'tproject_name' => dlgDec((string)$projectName),
    'prefix' => $prefix,
);
$filters = array('builds' => $builds, 'platforms' => $platforms);
$filterEcho = array(
    'build_id' => $buildId, 'platform_id' => $platformId,
    'status' => $rawStatus, 'verdict' => $rawVerdict, 'q' => $rawQ,
);

if ($action === 'init') {
    dlgOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'filters' => $filters, 'filter' => $filterEcho));
}

$scopeWhere = "e.testplan_id = " . $tplanId .
    " AND e.status IN ('f','b')" .
    " AND (" . $buildId . " = 0 OR e.build_id = " . $buildId . ")" .
    " AND (" . $platformId . " = 0 OR e.platform_id = " . $platformId . ")" .
    " AND EXISTS (SELECT 1 FROM {$tbl['testplan_tcversions']} tpt" .
    "             WHERE tpt.testplan_id = " . $tplanId .
    "               AND tpt.tcversion_id = e.tcversion_id" .
    "               AND (tpt.platform_id = 0 OR tpt.platform_id = e.platform_id))";

$rs = $db->get_recordset(
    "SELECT e.id, e.tcversion_id, e.tcversion_number, e.build_id, e.platform_id," .
    " e.tester_id, e.status, e.execution_ts, e.notes" .
    " FROM {$tbl['executions']} e WHERE " . $scopeWhere .
    " ORDER BY e.execution_ts DESC, e.id DESC");
$allExecs = is_array($rs) ? $rs : array();

$execIds = array();
$versionIds = array();
$caseIds = array();
$testerIds = array();
foreach ($allExecs as $e) {
    $execIds[] = intval($e['id']);
    $versionIds[] = intval($e['tcversion_id']);
    $testerIds[] = intval($e['tester_id']);
}
$bugs = array();
foreach (array_chunk($execIds, 400) as $chunk) {
    if (count($chunk) === 0) { continue; }
    $brs = $db->get_recordset("SELECT execution_id, bug_id FROM {$tbl['execution_bugs']}" .
        " WHERE execution_id IN (" . dlgIn($chunk) . ") ORDER BY bug_id");
    if (!is_array($brs)) { continue; }
    foreach ($brs as $b) {
        $bug = trim(dlgDec($b['bug_id']));
        if ($bug === '' || $bug === '0') { continue; }
        $eid = intval($b['execution_id']);
        if (!isset($bugs[$eid])) { $bugs[$eid] = array(); }
        if (!in_array($bug, $bugs[$eid], true)) { $bugs[$eid][] = $bug; }
    }
}

$versionRows = array();
foreach (array_chunk(array_unique($versionIds), 400) as $chunk) {
    if (count($chunk) === 0) { continue; }
    $vrs = $db->get_recordset("SELECT id, tc_external_id, version FROM {$tbl['tcversions']}" .
        " WHERE id IN (" . dlgIn($chunk) . ")");
    if (!is_array($vrs)) { continue; }
    foreach ($vrs as $v) { $versionRows[intval($v['id'])] = $v; }
}
$versionNodes = array();
dlgChunked($versionNodes, array_keys($versionRows), 'id', 'parent_id');
foreach ($versionNodes as $vid => $cid) { $caseIds[] = intval($cid); }
$caseNames = array();
dlgChunked($caseNames, array_unique($caseIds), 'id', 'name');
$userNames = array();
foreach (array_chunk(array_unique($testerIds), 400) as $chunk) {
    if (count($chunk) === 0) { continue; }
    $urs = $db->get_recordset("SELECT id, login, first, last FROM {$tbl['users']}" .
        " WHERE id IN (" . dlgIn($chunk) . ")");
    if (!is_array($urs)) { continue; }
    foreach ($urs as $u) {
        $name = trim(dlgDec($u['first']) . ' ' . dlgDec($u['last']));
        if ($name === '') { $name = dlgDec($u['login']); }
        if ($name === '') { $name = '#' . intval($u['id']); }
        $userNames[intval($u['id'])] = $name;
    }
}
$buildNames = array();
foreach ($builds as $b) { $buildNames[$b['id']] = $b['name']; }
$paths = array();
foreach (array_unique($caseIds) as $cid) {
    $paths[intval($cid)] = dlgPath($db, $tbl, intval($cid));
}

$rows = array();
foreach ($allExecs as $e) {
    $eid = intval($e['id']);
    $vid = intval($e['tcversion_id']);
    $cid = isset($versionNodes[$vid]) ? intval($versionNodes[$vid]) : 0;
    $bugList = isset($bugs[$eid]) ? $bugs[$eid] : array();
    $verdict = count($bugList) > 0 ? 'linked' : 'unlinked';
    $status = dlgStatus($e['status']);
    $external = isset($versionRows[$vid]) ? intval($versionRows[$vid]['tc_external_id']) : 0;
    $externalId = $external > 0 ? $prefix . '-' . $external : '-';
    $testerId = intval($e['tester_id']);
    $tester = isset($userNames[$testerId]) ? $userNames[$testerId] : '#' . $testerId;
    $buildIdRow = intval($e['build_id']);
    $platformIdRow = intval($e['platform_id']);
    $row = array(
        'execution_id' => $eid,
        'tcversion_id' => $vid,
        'tcase_id' => $cid,
        'tcase_name' => isset($caseNames[$cid]) ? $caseNames[$cid] : '#' . $cid,
        'suite_path' => isset($paths[$cid]) ? $paths[$cid] : '',
        'external_id' => $externalId,
        'version' => isset($versionRows[$vid]) ? intval($versionRows[$vid]['version']) : 0,
        'build_name' => isset($buildNames[$buildIdRow]) ? $buildNames[$buildIdRow] : '#' . $buildIdRow,
        'platform_name' => $platformIdRow > 0 && isset($platformNames[$platformIdRow])
            ? $platformNames[$platformIdRow] : ($platformIdRow > 0 ? '#' . $platformIdRow : '-'),
        'tester_name' => $tester,
        'status' => $status,
        'verdict' => $verdict,
        'bug_ids' => implode(', ', $bugList),
        'execution_ts' => dlgDec($e['execution_ts']),
        'notes' => dlgDec($e['notes']),
    );
    $rows[] = $row;
}

$rawQlower = function_exists('mb_strtolower') ? mb_strtolower($rawQ, 'UTF-8') : strtolower($rawQ);
$viewRows = array();
foreach ($rows as $row) {
    if ($rawStatus !== 'all' && $row['status'] !== $rawStatus) { continue; }
    if ($rawVerdict !== 'all' && $row['verdict'] !== $rawVerdict) { continue; }
    if ($rawQ !== '') {
        $hay = function_exists('mb_strtolower')
            ? mb_strtolower($row['tcase_name'] . ' ' . $row['suite_path'] . ' ' .
                            $row['external_id'] . ' ' . $row['bug_ids'] . ' ' .
                            $row['build_name'] . ' ' . $row['platform_name'] . ' ' .
                            $row['tester_name'] . ' ' . $row['execution_ts'] . ' ' .
                            $row['notes'], 'UTF-8')
            : strtolower($row['tcase_name'] . ' ' . $row['suite_path'] . ' ' .
                         $row['external_id'] . ' ' . $row['bug_ids'] . ' ' .
                         $row['build_name'] . ' ' . $row['platform_name'] . ' ' .
                         $row['tester_name'] . ' ' . $row['execution_ts'] . ' ' .
                         $row['notes']);
        if (strpos($hay, $rawQlower) === false) { continue; }
    }
    $viewRows[] = $row;
}

$summary = array(
    'executions' => count($viewRows), 'failed' => 0, 'blocked' => 0,
    'unlinked' => 0, 'linked' => 0, 'gap_rate' => 0.0,
    'cases_affected' => 0, 'builds_affected' => 0, 'testers' => 0,
    'latest_gap' => '',
);
$affectedCases = array();
$affectedBuilds = array();
$activeTesters = array();
$latestGapTs = '';
foreach ($viewRows as $row) {
    if ($row['status'] === 'failed') { $summary['failed']++; }
    if ($row['status'] === 'blocked') { $summary['blocked']++; }
    if ($row['verdict'] === 'unlinked') {
        $summary['unlinked']++;
        $affectedCases[$row['tcase_id']] = true;
        $affectedBuilds[$row['build_name']] = true;
        if ((string)$row['execution_ts'] > $latestGapTs) { $latestGapTs = (string)$row['execution_ts']; }
    } else {
        $summary['linked']++;
    }
    $activeTesters[$row['tester_name']] = true;
}
$summary['gap_rate'] = dlgPct($summary['unlinked'], $summary['executions']);
$summary['cases_affected'] = count($affectedCases);
$summary['builds_affected'] = count($affectedBuilds);
$summary['testers'] = count($activeTesters);
$summary['latest_gap'] = $latestGapTs;

if ($summary['executions'] === 0) { $verdict = 'no_data'; }
else if ($summary['gap_rate'] >= 25.0) { $verdict = 'at_risk'; }
else if ($summary['unlinked'] > 0) { $verdict = 'watch'; }
else { $verdict = 'healthy'; }

if ($action === 'report') {
    dlgOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'filter' => $filterEcho, 'filters' => $filters,
                 'summary' => $summary, 'verdict' => $verdict, 'rows' => $viewRows));
}

if ($action === 'detail') {
    if ($executionId <= 0) { dlgFail('invalid_parameter', 'Missing execution_id', 400); }
    $target = null;
    foreach ($viewRows as $row) { if ($row['execution_id'] === $executionId) { $target = $row; break; } }
    if (is_null($target)) { dlgFail('execution_not_found', 'Execution not found', 404); }
    $history = array();
    $hrs = $db->get_recordset(
        "SELECT id, build_id, platform_id, tester_id, status, execution_ts, notes" .
        " FROM {$tbl['executions']} WHERE testplan_id = " . $tplanId .
        " AND tcversion_id = " . $target['tcversion_id'] .
        " AND (" . $buildId . " = 0 OR build_id = " . $buildId . ")" .
        " AND (" . $platformId . " = 0 OR platform_id = " . $platformId . ")" .
        " ORDER BY execution_ts, id");
    $hrs = is_array($hrs) ? array_slice($hrs, -200) : array();
    $histIds = array();
    $histTesters = array();
    foreach ($hrs as $h) {
        $histIds[] = intval($h['id']);
        $histTesters[] = intval($h['tester_id']);
    }
    $histBugs = array();
    foreach (array_chunk($histIds, 400) as $chunk) {
        if (count($chunk) === 0) { continue; }
        $brs = $db->get_recordset("SELECT execution_id, bug_id FROM {$tbl['execution_bugs']}" .
            " WHERE execution_id IN (" . dlgIn($chunk) . ") ORDER BY bug_id");
        if (!is_array($brs)) { continue; }
        foreach ($brs as $b) {
            $bug = trim(dlgDec($b['bug_id']));
            if ($bug === '' || $bug === '0') { continue; }
            $eid = intval($b['execution_id']);
            if (!isset($histBugs[$eid])) { $histBugs[$eid] = array(); }
            if (!in_array($bug, $histBugs[$eid], true)) { $histBugs[$eid][] = $bug; }
        }
    }
    $histUserNames = array();
    foreach (array_chunk(array_unique($histTesters), 400) as $chunk) {
        if (count($chunk) === 0) { continue; }
        $urs = $db->get_recordset("SELECT id, login, first, last FROM {$tbl['users']}" .
            " WHERE id IN (" . dlgIn($chunk) . ")");
        if (!is_array($urs)) { continue; }
        foreach ($urs as $u) {
            $name = trim(dlgDec($u['first']) . ' ' . dlgDec($u['last']));
            if ($name === '') { $name = dlgDec($u['login']); }
            if ($name === '') { $name = '#' . intval($u['id']); }
            $histUserNames[intval($u['id'])] = $name;
        }
    }
    if (is_array($hrs)) {
        foreach ($hrs as $h) {
            $hid = intval($h['id']);
            $hbugs = isset($histBugs[$hid]) ? $histBugs[$hid] : array();
            $htester = intval($h['tester_id']);
            $history[] = array(
                'execution_id' => $hid,
                'build_name' => isset($buildNames[intval($h['build_id'])])
                    ? $buildNames[intval($h['build_id'])] : '#' . intval($h['build_id']),
                'platform_name' => intval($h['platform_id']) > 0 && isset($platformNames[intval($h['platform_id'])])
                    ? $platformNames[intval($h['platform_id'])] : '-',
                'tester_name' => isset($histUserNames[$htester]) ? $histUserNames[$htester] : '#' . $htester,
                'status' => dlgStatus($h['status']),
                'verdict' => count($hbugs) > 0 ? 'linked' : 'unlinked',
                'bug_ids' => implode(', ', $hbugs),
                'execution_ts' => dlgDec($h['execution_ts']),
                'notes' => dlgDec($h['notes']),
            );
        }
    }
    dlgOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'execution' => $target, 'history' => $history));
}

if ($action === 'csv') {
    $ob = ob_get_level();
    while ($ob > 0) { ob_end_clean(); $ob--; }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="defect-linkage-gap-' . $tplanId . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array(
        dlgLabel($labels, 'dlg.colCase', 'Test case'),
        dlgLabel($labels, 'dlg.colSuite', 'Suite'),
        dlgLabel($labels, 'dlg.colExternal', 'External ID'),
        dlgLabel($labels, 'dlg.colVersion', 'Version'),
        dlgLabel($labels, 'dlg.colBuild', 'Build'),
        dlgLabel($labels, 'dlg.colPlatform', 'Platform'),
        dlgLabel($labels, 'dlg.colTester', 'Tester'),
        dlgLabel($labels, 'dlg.colStatus', 'Result'),
        dlgLabel($labels, 'dlg.colVerdict', 'Linkage'),
        dlgLabel($labels, 'dlg.colBugs', 'Linked defects'),
        dlgLabel($labels, 'dlg.colTime', 'Executed at'),
        dlgLabel($labels, 'dlg.colNotes', 'Notes'),
    ), ';');
    foreach ($viewRows as $row) {
        fputcsv($out, array(
            dlgCsv($row['tcase_name']), dlgCsv($row['suite_path']), dlgCsv($row['external_id']),
            dlgCsv($row['version']), dlgCsv($row['build_name']), dlgCsv($row['platform_name']),
            dlgCsv($row['tester_name']),
            dlgCsv(dlgLabel($labels, 'dlg.status.' . $row['status'], $row['status'])),
            dlgCsv(dlgLabel($labels, 'dlg.verdict.' . $row['verdict'], $row['verdict'])),
            dlgCsv($row['bug_ids']), dlgCsv($row['execution_ts']), dlgCsv($row['notes']),
        ), ';');
    }
    fclose($out);
    exit;
}

dlgFail('invalid_request', 'Unknown action', 400);
