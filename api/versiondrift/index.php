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

function vdfOut($payload, $code = null)
{
    if ($code !== null) { http_response_code($code); }
    echo json_encode($payload);
    exit;
}

function vdfFail($code, $message = '', $http = null)
{
    vdfOut(array('status' => 'error', 'code' => $code,
                 'message' => $message !== '' ? $message : $code), $http);
}

function vdfInt($raw)
{
    if ($raw === null || is_array($raw)) { return 0; }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) { return 0; }
    $n = intval($raw);
    return $n > 0 ? $n : 0;
}

function vdfDec($s)
{
    return html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function vdfRound($v, $d = 1)
{
    return round((float)$v, $d);
}

function vdfPct($part, $total)
{
    return $total > 0 ? vdfRound(100.0 * $part / $total, 1) : 0.0;
}

function vdfStatus($letter)
{
    switch ((string)$letter) {
        case 'p': return 'passed';
        case 'f': return 'failed';
        case 'b': return 'blocked';
    }
    return 'not_run';
}

function vdfCsv($value)
{
    $s = vdfDec($value);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    return str_replace(array("\r", "\n"), array(' ', ' '), $s);
}

function vdfLabel($labels, $key, $fallback)
{
    return isset($labels[$key]) && is_string($labels[$key]) && $labels[$key] !== ''
        ? vdfDec($labels[$key]) : $fallback;
}

function vdfPath($db, $tbl, $caseId)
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
        if ($i > 0 && intval($node['node_type_id']) !== 1) { $parts[] = vdfDec($node['name']); }
        if (intval($node['node_type_id']) === 1 || $parent === $current) { break; }
        $current = $parent;
    }
    return implode(' / ', array_reverse($parts));
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    vdfFail('method_not_allowed', 'Method not allowed', 405);
}

$db = new database(DB_TYPE);
doDBConnect($db);
$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) { vdfFail('not_authenticated', 'Not authenticated', 401); }
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) { vdfFail('not_authenticated', 'User not found', 401); }

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    vdfFail('invalid_request', 'Unknown action', 400);
}

$locale = trim((string)($_GET['locale'] ?? 'en'));
if (!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/', $locale)) { $locale = 'en'; }
$labels = array();
$labelPath = __DIR__ . '/../../gui/templates/i18n/' . $locale . '.json';
if (is_file($labelPath)) {
    $decoded = json_decode((string)file_get_contents($labelPath), true);
    if (is_array($decoded)) { $labels = $decoded; }
}

$tplanId = vdfInt($_GET['tplan_id'] ?? null);
$assertedProject = vdfInt($_GET['tproject_id'] ?? null);
$rawBuild = trim((string)($_GET['build_id'] ?? '0'));
$rawPlatform = trim((string)($_GET['platform_id'] ?? '0'));
$rawVerdict = strtolower(trim((string)($_GET['verdict'] ?? 'all')));
$linkId = vdfInt($_GET['link_id'] ?? null);
if (!preg_match('/^[0-9]+$/', $rawBuild) || !preg_match('/^[0-9]+$/', $rawPlatform)) {
    vdfFail('invalid_parameter', 'Invalid filter', 400);
}
if (!in_array($rawVerdict, array('all', 'drift_untested', 'drift_tested', 'current', 'never_run'), true)) {
    vdfFail('invalid_parameter', 'Invalid verdict filter', 400);
}
$buildId = intval($rawBuild);
$platformId = intval($rawPlatform);
if ($tplanId <= 0) { vdfFail('invalid_parameter', 'Missing tplan_id', 400); }

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'testprojects', 'builds', 'platforms', 'testplan_tcversions',
    'tcversions', 'nodes_hierarchy', 'executions',
));
$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . $tplanId);
if (!is_array($planRow) || count($planRow) === 0) {
    vdfFail('tplan_not_found', 'Test plan not found', 404);
}
$projectId = intval($planRow[0]['testproject_id']);
if ($projectId <= 0) { vdfFail('tplan_not_found', 'Plan has no owning project', 404); }
if (!$user->hasRight($db, 'testplan_metrics', $projectId, $tplanId, true)) {
    tLog('BFF versiondrift: user ' . intval($userId) .
         ' denied testplan_metrics on tproject ' . $projectId . ' tplan ' . $tplanId, 'AUDIT');
    vdfFail('no_right', 'testplan_metrics right required', 403);
}
if ($assertedProject > 0 && $assertedProject !== $projectId) {
    vdfFail('project_mismatch', 'Plan belongs to another test project', 404);
}

$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $projectId);
if (is_null($planName) || trim((string)$planName) === '') {
    vdfFail('tplan_not_found', 'Test plan not found', 404);
}
$prefix = '';
$pfx = $db->get_recordset("SELECT prefix FROM {$tbl['testprojects']} WHERE id = " . $projectId);
if (is_array($pfx) && count($pfx) > 0) { $prefix = trim((string)$pfx[0]['prefix']); }

$builds = array();
$rs = $db->get_recordset("SELECT id, name FROM {$tbl['builds']}" .
    " WHERE testproject_id = " . $projectId . " AND active = 1 ORDER BY id");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $builds[] = array('id' => intval($r['id']), 'name' => vdfDec($r['name']));
    }
}
$platforms = array();
$rs = $db->get_recordset("SELECT id, name FROM {$tbl['platforms']}" .
    " WHERE testproject_id = " . $projectId . " ORDER BY name");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $platforms[] = array('id' => intval($r['id']), 'name' => vdfDec($r['name']));
    }
}
if ($buildId > 0) {
    $known = false;
    foreach ($builds as $b) { if ($b['id'] === $buildId) { $known = true; break; } }
    if (!$known) { vdfFail('invalid_parameter', 'Unknown build', 400); }
}
if ($platformId > 0) {
    $known = false;
    foreach ($platforms as $p) { if ($p['id'] === $platformId) { $known = true; break; } }
    if (!$known) { vdfFail('invalid_parameter', 'Unknown platform', 400); }
}

$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => vdfDec((string)$planName),
    'tproject_id' => $projectId,
    'tproject_name' => vdfDec((string)$projectName),
);
$filters = array('builds' => $builds, 'platforms' => $platforms);
$filterEcho = array(
    'build_id' => $buildId, 'platform_id' => $platformId, 'verdict' => $rawVerdict,
);

if ($action === 'init') {
    vdfOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'filters' => $filters, 'filter' => $filterEcho));
}

$planCaseIds = array();
$rs = $db->get_recordset(
    "SELECT DISTINCT nh.parent_id AS tcase_id FROM {$tbl['testplan_tcversions']} tpt" .
    " JOIN {$tbl['tcversions']} tv ON tv.id = tpt.tcversion_id" .
    " JOIN {$tbl['nodes_hierarchy']} nh ON nh.id = tv.id" .
    " WHERE tpt.testplan_id = " . $tplanId);
if (is_array($rs)) {
    foreach ($rs as $r) { $planCaseIds[intval($r['tcase_id'])] = true; }
}
$caseIn = count($planCaseIds) > 0
    ? implode(',', array_keys($planCaseIds)) : '0';

$latest = array();
$rs = $db->get_recordset(
    "SELECT nh.parent_id AS tcase_id, MAX(tv.version) AS latest_version" .
    " FROM {$tbl['tcversions']} tv" .
    " JOIN {$tbl['nodes_hierarchy']} nh ON nh.id = tv.id" .
    " WHERE nh.parent_id IN (" . $caseIn . ") GROUP BY nh.parent_id");
if (is_array($rs)) {
    foreach ($rs as $r) { $latest[intval($r['tcase_id'])] = intval($r['latest_version']); }
}
$latestIds = array();
$rs = $db->get_recordset(
    "SELECT tv.id, tv.version, nh.parent_id AS tcase_id FROM {$tbl['tcversions']} tv" .
    " JOIN {$tbl['nodes_hierarchy']} nh ON nh.id = tv.id" .
    " WHERE nh.parent_id IN (" . $caseIn . ")");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $caseId = intval($r['tcase_id']);
        $version = intval($r['version']);
        if (!isset($latest[$caseId]) || $version === $latest[$caseId]) {
            $latestIds[$caseId][$version] = intval($r['id']);
        }
    }
}

$versionRows = array();
$rs = $db->get_recordset(
    "SELECT tv.id, tv.version, tv.creation_ts, tv.modification_ts," .
    " tv.tc_external_id, nh.parent_id AS tcase_id" .
    " FROM {$tbl['tcversions']} tv" .
    " JOIN {$tbl['nodes_hierarchy']} nh ON nh.id = tv.id" .
    " WHERE nh.parent_id IN (" . $caseIn . ") ORDER BY nh.parent_id, tv.version");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $versionRows[intval($r['tcase_id'])][] = array(
            'version_id' => intval($r['id']),
            'version' => intval($r['version']),
            'creation_ts' => (string)$r['creation_ts'],
            'modification_ts' => (string)$r['modification_ts'],
            'external_id' => intval($r['tc_external_id']),
        );
    }
}

$assignSql = "SELECT tpt.id AS link_id, tpt.tcversion_id, tpt.platform_id, tv.version," .
    " tv.tc_external_id, nh.name AS tcase_name, nh.id AS tcase_id" .
    " FROM {$tbl['testplan_tcversions']} tpt" .
    " JOIN {$tbl['tcversions']} tv ON tv.id = tpt.tcversion_id" .
    " JOIN {$tbl['nodes_hierarchy']} nh_tv ON nh_tv.id = tv.id" .
    " JOIN {$tbl['nodes_hierarchy']} nh ON nh.id = nh_tv.parent_id" .
    " WHERE tpt.testplan_id = " . $tplanId;
if ($platformId > 0) {
    $assignSql .= " AND (tpt.platform_id = 0 OR tpt.platform_id = " . $platformId . ")";
}
$assignSql .= " ORDER BY nh.name, tv.version, tpt.platform_id, tpt.id";
$assignRows = $db->get_recordset($assignSql);
if (!is_array($assignRows)) { $assignRows = array(); }

$execSql = "SELECT e.id, e.tcversion_id, e.platform_id, e.build_id, e.status," .
    " e.execution_ts, e.notes FROM {$tbl['executions']} e" .
    " WHERE e.testplan_id = " . $tplanId;
if ($buildId > 0) {
    $execSql .= " AND e.build_id = " . $buildId;
} else {
    $activeBuildIds = array();
    foreach ($builds as $b) { $activeBuildIds[] = $b['id']; }
    $execSql .= count($activeBuildIds) > 0
        ? " AND e.build_id IN (" . implode(',', $activeBuildIds) . ")"
        : " AND 1 = 0";
}
if ($platformId > 0) { $execSql .= " AND (e.platform_id = 0 OR e.platform_id = " . $platformId . ")"; }
$execSql .= " ORDER BY e.execution_ts, e.id";
$execRows = $db->get_recordset($execSql);
if (!is_array($execRows)) { $execRows = array(); }
$execByVersion = array();
foreach ($execRows as $e) { $execByVersion[intval($e['tcversion_id'])][] = $e; }

function vdfRowVerdict($drift, $pinnedRuns, $latestRuns)
{
    if ($pinnedRuns + $latestRuns === 0) { return 'never_run'; }
    if (!$drift) { return 'current'; }
    return $latestRuns > 0 ? 'drift_tested' : 'drift_untested';
}

$rows = array();
$details = array();
$summary = array(
    'assignments' => 0, 'cases' => 0, 'drifting' => 0, 'drift_pct' => 0.0,
    'drift_untested' => 0, 'drift_tested' => 0, 'current' => 0, 'never_run' => 0,
    'pinned_runs' => 0, 'latest_runs' => 0, 'pass_rate' => 0.0, 'passed' => 0,
    'executions' => 0, 'version_count' => 0,
);
$caseIds = array();
$summaryExecIds = array();
$summaryPinnedIds = array();
$summaryLatestIds = array();
foreach ($assignRows as $a) {
    $vid = intval($a['tcversion_id']);
    $caseId = intval($a['tcase_id']);
    $ap = intval($a['platform_id']);
    $pinVersion = intval($a['version']);
    $latestVersion = $latest[$caseId] ?? $pinVersion;
    $latestId = $latestIds[$caseId][$latestVersion] ?? 0;
    $drift = $latestVersion > $pinVersion;
    $caseIds[$caseId] = true;

    $pinned = array();
    $current = array();
    if (isset($execByVersion[$vid])) {
        foreach ($execByVersion[$vid] as $e) {
            $ep = intval($e['platform_id']);
            if ($ap === 0 || $ep === 0 || $ep === $ap) { $pinned[] = $e; }
        }
    }
    if ($drift && $latestId > 0 && isset($execByVersion[$latestId])) {
        foreach ($execByVersion[$latestId] as $e) {
            $ep = intval($e['platform_id']);
            if ($ap === 0 || $ep === 0 || $ep === $ap) { $current[] = $e; }
        }
    }
    $history = array();
    $passed = 0;
    $lastTs = '';
    $lastStatus = 'not_run';
    $uniqueExec = array();
    foreach (array_merge($pinned, $current) as $e) {
        $uniqueExec[intval($e['id'])] = $e;
    }
    foreach ($uniqueExec as $e) {
        $st = vdfStatus($e['status']);
        if ($st === 'passed') { $passed++; }
        $eid = intval($e['id']);
        if (!isset($summaryExecIds[$eid])) {
            $summaryExecIds[$eid] = true;
            $summary['executions']++;
            if ($st === 'passed') { $summary['passed']++; }
        }
        $ts = (string)$e['execution_ts'];
        if ($ts >= $lastTs) { $lastTs = $ts; $lastStatus = $st; }
        $history[] = array(
            'execution_id' => $eid,
            'version' => intval($e['tcversion_id']) === $vid ? $pinVersion : $latestVersion,
            'status' => $st,
            'execution_ts' => $ts,
            'build_id' => intval($e['build_id']),
            'platform_id' => intval($e['platform_id']),
            'notes' => vdfDec($e['notes']),
        );
    }
    if (count($history) > 200) { $history = array_slice($history, -200); }
    $pinnedRuns = count($pinned);
    $latestRuns = count($current);
    foreach ($pinned as $e) { $summaryPinnedIds[intval($e['id'])] = true; }
    foreach ($current as $e) { $summaryLatestIds[intval($e['id'])] = true; }
    $verdict = vdfRowVerdict($drift, $pinnedRuns, $latestRuns);
    $row = array(
        'link_id' => intval($a['link_id']),
        'tcversion_id' => $vid,
        'platform_id' => $ap,
        'tcase_id' => $caseId,
        'tcase_name' => vdfDec($a['tcase_name']),
        'suite_path' => vdfPath($db, $tbl, $caseId),
        'external_id' => ($prefix !== '' ? $prefix . '-' : '') . intval($a['tc_external_id']),
        'pinned_version' => $pinVersion,
        'latest_version' => $latestVersion,
        'version_gap' => max(0, $latestVersion - $pinVersion),
        'drift' => $drift,
        'pinned_runs' => $pinnedRuns,
        'latest_runs' => $latestRuns,
        'executions' => $pinnedRuns + $latestRuns,
        'passed' => $passed,
        'pass_rate' => vdfPct($passed, $pinnedRuns + $latestRuns),
        'last_ts' => $lastTs,
        'last_status' => $lastStatus,
        'verdict' => $verdict,
    );
    $details[intval($a['link_id'])] = array(
        'row' => $row,
        'versions' => $versionRows[$caseId] ?? array(),
        'history' => $history,
    );
    if ($rawVerdict === 'all' || $rawVerdict === $verdict) { $rows[] = $row; }
    $summary['assignments']++;
    $summary[$verdict]++;
    if ($drift) { $summary['drifting']++; }
}
$summary['pinned_runs'] = count($summaryPinnedIds);
$summary['latest_runs'] = count($summaryLatestIds);
$summary['cases'] = count($caseIds);
$summary['drift_pct'] = vdfPct($summary['drifting'], $summary['assignments']);
$summary['pass_rate'] = vdfPct($summary['passed'], $summary['executions']);
$drifted = $summary['drift_untested'] + $summary['drift_tested'];
if ($summary['assignments'] === 0) {
    $verdict = 'no_data';
} elseif ($drifted === 0) {
    $verdict = 'clean';
} elseif ($summary['drift_pct'] >= 25.0 || $summary['latest_runs'] === 0) {
    $verdict = 'at_risk';
} else {
    $verdict = 'watch';
}

if ($action === 'detail') {
    if ($linkId <= 0) { vdfFail('invalid_parameter', 'Missing link_id', 400); }
    if (!isset($details[$linkId])) { vdfFail('assignment_not_found', 'Assignment not found', 404); }
    $d = $details[$linkId];
    $buildNames = array();
    foreach ($builds as $b) { $buildNames[$b['id']] = $b['name']; }
    $platNames = array();
    foreach ($platforms as $p) { $platNames[$p['id']] = $p['name']; }
    foreach ($d['history'] as $i => $h) {
        $d['history'][$i]['build_name'] = $h['build_id'] > 0
            ? ($buildNames[$h['build_id']] ?? ('#' . $h['build_id'])) : '';
        $d['history'][$i]['platform_name'] = $h['platform_id'] > 0
            ? ($platNames[$h['platform_id']] ?? ('#' . $h['platform_id'])) : '';
    }
    vdfOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'filter' => $filterEcho, 'detail' => $d));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="version-drift-' . $tplanId . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array(
        vdfLabel($labels, 'vdf.colCase', 'Test case'),
        vdfLabel($labels, 'vdf.colSuite', 'Suite'),
        vdfLabel($labels, 'vdf.colExternal', 'External ID'),
        vdfLabel($labels, 'vdf.colPinned', 'Pinned version'),
        vdfLabel($labels, 'vdf.colLatest', 'Latest version'),
        vdfLabel($labels, 'vdf.colGap', 'Versions behind'),
        vdfLabel($labels, 'vdf.colPinnedRuns', 'Pinned runs'),
        vdfLabel($labels, 'vdf.colLatestRuns', 'Latest-version runs'),
        vdfLabel($labels, 'vdf.colPassRate', 'Pass rate (%)'),
        vdfLabel($labels, 'vdf.colVerdict', 'Verdict'),
        vdfLabel($labels, 'vdf.colLast', 'Last execution'),
    ), ';');
    foreach ($rows as $r) {
        fputcsv($out, array(
            vdfCsv($r['tcase_name']), vdfCsv($r['suite_path']), vdfCsv($r['external_id']),
            $r['pinned_version'], $r['latest_version'], $r['version_gap'],
            $r['pinned_runs'], $r['latest_runs'], $r['pass_rate'],
            vdfLabel($labels['vdf'] ?? array(), 'verdict_' . $r['verdict'], $r['verdict']),
            vdfCsv($r['last_ts']),
        ), ';');
    }
    fclose($out);
    exit;
}

vdfOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
             'filter' => $filterEcho, 'filters' => $filters,
             'summary' => $summary, 'verdict' => $verdict, 'rows' => $rows));
