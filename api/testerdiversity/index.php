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

function tdvOut($payload, $code = null)
{
    if ($code !== null) { http_response_code($code); }
    echo json_encode($payload);
    exit;
}

function tdvFail($code, $message = '', $http = null)
{
    tdvOut(array('status' => 'error', 'code' => $code,
                 'message' => $message !== '' ? $message : $code), $http);
}

function tdvInt($raw)
{
    if ($raw === null || is_array($raw)) { return 0; }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) { return 0; }
    $n = intval($raw);
    return $n > 0 ? $n : 0;
}

function tdvDec($s)
{
    return html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tdvRound($v, $d = 1)
{
    return round((float)$v, $d);
}

function tdvPct($part, $total)
{
    return $total > 0 ? tdvRound(100.0 * $part / $total, 1) : 0.0;
}

function tdvStatus($letter)
{
    switch ((string)$letter) {
        case 'p': return 'passed';
        case 'f': return 'failed';
        case 'b': return 'blocked';
    }
    return 'not_run';
}

function tdvCsv($value)
{
    $s = tdvDec($value);
    if ($s !== '' && preg_match('/^[\s]*[=+\-@]/', $s)) { $s = "'" . $s; }
    return str_replace(array("\r", "\n"), array(' ', ' '), $s);
}

function tdvLabel($labels, $key, $fallback)
{
    return isset($labels[$key]) && is_string($labels[$key]) && $labels[$key] !== ''
        ? tdvDec($labels[$key]) : $fallback;
}

function tdvPath($db, $tbl, $caseId)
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
        if ($i > 0 && intval($node['node_type_id']) !== 1) { $parts[] = tdvDec($node['name']); }
        if (intval($node['node_type_id']) === 1 || $parent === $current) { break; }
        $current = $parent;
    }
    return implode(' / ', array_reverse($parts));
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tdvFail('method_not_allowed', 'Method not allowed', 405);
}

$db = new database(DB_TYPE);
doDBConnect($db);
$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) { tdvFail('not_authenticated', 'Not authenticated', 401); }
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) { tdvFail('not_authenticated', 'User not found', 401); }

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tdvFail('invalid_request', 'Unknown action', 400);
}

$locale = trim((string)($_GET['locale'] ?? 'en'));
if (!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/', $locale)) { $locale = 'en'; }
$labels = array();
$labelPath = __DIR__ . '/../../gui/templates/i18n/' . $locale . '.json';
if (is_file($labelPath)) {
    $decoded = json_decode((string)file_get_contents($labelPath), true);
    if (is_array($decoded)) { $labels = $decoded; }
}

$tplanId = tdvInt($_GET['tplan_id'] ?? null);
$assertedProject = tdvInt($_GET['tproject_id'] ?? null);
$rawBuild = trim((string)($_GET['build_id'] ?? '0'));
$rawPlatform = trim((string)($_GET['platform_id'] ?? '0'));
$linkId = tdvInt($_GET['link_id'] ?? null);
if (!preg_match('/^[0-9]+$/', $rawBuild) || !preg_match('/^[0-9]+$/', $rawPlatform)) {
    tdvFail('invalid_parameter', 'Invalid filter', 400);
}
$buildId = intval($rawBuild);
$platformId = intval($rawPlatform);
if ($tplanId <= 0) { tdvFail('invalid_parameter', 'Missing tplan_id', 400); }

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'testprojects', 'builds', 'platforms', 'testplan_tcversions',
    'tcversions', 'nodes_hierarchy', 'executions', 'users',
));
$planRow = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . $tplanId);
if (!is_array($planRow) || count($planRow) === 0) {
    tdvFail('tplan_not_found', 'Test plan not found', 404);
}
$projectId = intval($planRow[0]['testproject_id']);
if ($projectId <= 0) { tdvFail('tplan_not_found', 'Plan has no owning project', 404); }
if (!$user->hasRight($db, 'testplan_metrics', $projectId, $tplanId, true)) {
    tLog('BFF testerdiversity: user ' . intval($userId) .
         ' denied testplan_metrics on tproject ' . $projectId . ' tplan ' . $tplanId, 'AUDIT');
    tdvFail('no_right', 'testplan_metrics right required', 403);
}
if ($assertedProject > 0 && $assertedProject !== $projectId) {
    tdvFail('project_mismatch', 'Plan belongs to another test project', 404);
}

$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $projectId);
if (is_null($planName) || trim((string)$planName) === '') {
    tdvFail('tplan_not_found', 'Test plan not found', 404);
}
$prefix = '';
$pfx = $db->get_recordset("SELECT prefix FROM {$tbl['testprojects']} WHERE id = " . $projectId);
if (is_array($pfx) && count($pfx) > 0) { $prefix = trim((string)$pfx[0]['prefix']); }

$builds = array();
$rs = $db->get_recordset("SELECT id, name FROM {$tbl['builds']}" .
    " WHERE testproject_id = " . $projectId . " AND active = 1 ORDER BY id");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $builds[] = array('id' => intval($r['id']), 'name' => tdvDec($r['name']));
    }
}
$platforms = array();
$rs = $db->get_recordset("SELECT id, name FROM {$tbl['platforms']}" .
    " WHERE testproject_id = " . $projectId . " ORDER BY name");
if (is_array($rs)) {
    foreach ($rs as $r) {
        $platforms[] = array('id' => intval($r['id']), 'name' => tdvDec($r['name']));
    }
}
if ($buildId > 0) {
    $known = false;
    foreach ($builds as $b) { if ($b['id'] === $buildId) { $known = true; break; } }
    if (!$known) { tdvFail('invalid_parameter', 'Unknown build', 400); }
}
if ($platformId > 0) {
    $known = false;
    foreach ($platforms as $p) { if ($p['id'] === $platformId) { $known = true; break; } }
    if (!$known) { tdvFail('invalid_parameter', 'Unknown platform', 400); }
}

$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => tdvDec((string)$planName),
    'tproject_id' => $projectId,
    'tproject_name' => tdvDec((string)$projectName),
);
$filters = array('builds' => $builds, 'platforms' => $platforms);
$filterEcho = array('build_id' => $buildId, 'platform_id' => $platformId);

if ($action === 'init') {
    tdvOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'filters' => $filters, 'filter' => $filterEcho));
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

$execSql = "SELECT e.id, e.tcversion_id, e.platform_id, e.build_id, e.tester_id," .
    " e.status, e.execution_ts, e.notes FROM {$tbl['executions']} e" .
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

$byVersion = array();
foreach ($execRows as $e) {
    $byVersion[intval($e['tcversion_id'])][] = $e;
}

$userIds = array();
foreach ($execRows as $e) {
    $uid = intval($e['tester_id']);
    if ($uid > 0) { $userIds[$uid] = $uid; }
}
$names = array();
if (count($userIds) > 0) {
    $rs = $db->get_recordset("SELECT id, login, first, last FROM {$tbl['users']}" .
        " WHERE id IN (" . implode(',', array_values($userIds)) . ")");
    if (is_array($rs)) {
        foreach ($rs as $u) {
            $display = trim(tdvDec(trim((string)$u['first']) . ' ' . trim((string)$u['last'])));
            if ($display === '') { $display = tdvDec($u['login']); }
            $names[intval($u['id'])] = array('display' => $display, 'login' => tdvDec($u['login']));
        }
    }
}

function tdvVerdict($execs, $testers)
{
    if ($execs <= 0) { return 'never_run'; }
    if ($testers <= 1) { return 'single'; }
    if ($testers === 2) { return 'limited'; }
    return 'diverse';
}

$rows = array();
$details = array();
$summary = array(
    'assignments' => 0, 'cases' => 0, 'executions' => 0, 'testers' => 0,
    'never_run' => 0, 'single' => 0, 'limited' => 0, 'diverse' => 0,
    'diversity_pct' => 0.0, 'avg_testers' => 0.0, 'pass_rate' => 0.0,
    'passed' => 0, 'failed' => 0, 'blocked' => 0, 'not_run' => 0,
);
$caseIds = array();
$allTesters = array();
$summaryExecIds = array();
$summaryStatuses = array('passed' => 0, 'failed' => 0, 'blocked' => 0, 'not_run' => 0);
foreach ($assignRows as $a) {
    $vid = intval($a['tcversion_id']);
    $ap = intval($a['platform_id']);
    $caseIds[intval($a['tcase_id'])] = true;
    $matched = array();
    if (isset($byVersion[$vid])) {
        foreach ($byVersion[$vid] as $e) {
            $ep = intval($e['platform_id']);
            if ($ap === 0 || $ep === 0 || $ep === $ap) { $matched[] = $e; }
        }
    }
    $testerCounts = array();
    $statuses = array('passed' => 0, 'failed' => 0, 'blocked' => 0, 'not_run' => 0);
    $lastTs = '';
    $lastStatus = 'not_run';
    $history = array();
    foreach ($matched as $e) {
        $uid = intval($e['tester_id']);
        if ($uid > 0) { $testerCounts[$uid] = ($testerCounts[$uid] ?? 0) + 1; }
        $st = tdvStatus($e['status']);
        $statuses[$st]++;
        $eid = intval($e['id']);
        if (!isset($summaryExecIds[$eid])) {
            $summaryExecIds[$eid] = true;
            $summaryStatuses[$st]++;
        }
        $ts = (string)$e['execution_ts'];
        if ($ts >= $lastTs) { $lastTs = $ts; $lastStatus = $st; }
        $history[] = array(
            'execution_id' => intval($e['id']),
            'tester_id' => $uid,
            'tester_name' => $uid > 0 ? ($names[$uid]['display'] ?? ('#' . $uid)) : '',
            'status' => $st,
            'execution_ts' => $ts,
            'build_id' => intval($e['build_id']),
            'platform_id' => intval($e['platform_id']),
            'notes' => tdvDec($e['notes']),
        );
    }
    if (count($history) > 200) { $history = array_slice($history, -200); }
    $testers = array();
    foreach ($testerCounts as $uid => $count) {
        $testers[] = array(
            'tester_id' => intval($uid),
            'display_name' => $names[intval($uid)]['display'] ?? ('#' . intval($uid)),
            'login' => $names[intval($uid)]['login'] ?? '',
            'executions' => intval($count),
        );
    }
    $execCount = count($matched);
    $distinct = count($testerCounts);
    $row = array(
        'link_id' => intval($a['link_id']),
        'tcversion_id' => $vid,
        'platform_id' => $ap,
        'tcase_id' => intval($a['tcase_id']),
        'tcase_name' => tdvDec($a['tcase_name']),
        'suite_path' => tdvPath($db, $tbl, intval($a['tcase_id'])),
        'version' => intval($a['version']),
        'external_id' => ($prefix !== '' ? $prefix . '-' : '') . intval($a['tc_external_id']),
        'executions' => $execCount,
        'testers' => $distinct,
        'verdict' => tdvVerdict($execCount, $distinct),
        'passed' => $statuses['passed'],
        'failed' => $statuses['failed'],
        'blocked' => $statuses['blocked'],
        'not_run' => $statuses['not_run'],
        'pass_rate' => tdvPct($statuses['passed'], $execCount),
        'last_ts' => $lastTs,
        'last_status' => $lastStatus,
    );
    $rows[] = $row;
    $details[intval($a['link_id'])] = array('row' => $row, 'testers' => $testers, 'history' => $history);
    $summary['assignments']++;
    $summary[$row['verdict']]++;
    foreach ($testerCounts as $uid => $c) { $allTesters[intval($uid)] = true; }
}
$summary['cases'] = count($caseIds);
$summary['testers'] = count($allTesters);
$summary['executions'] = count($summaryExecIds);
$summary['passed'] = $summaryStatuses['passed'];
$summary['failed'] = $summaryStatuses['failed'];
$summary['blocked'] = $summaryStatuses['blocked'];
$summary['not_run'] = $summaryStatuses['not_run'];
$summary['pass_rate'] = tdvPct($summary['passed'], $summary['executions']);
$summary['avg_testers'] = tdvRound($summary['testers'] > 0
    ? $summary['executions'] / $summary['testers'] : 0.0, 1);
$executed = $summary['assignments'] - $summary['never_run'];
$summary['diversity_pct'] = tdvPct($summary['diverse'] + $summary['limited'], $executed);
if ($summary['assignments'] === 0 || $executed === 0) {
    $verdict = 'no_data';
} elseif ($summary['single'] === $executed) {
    $verdict = 'isolated';
} elseif ($summary['single'] > tdvRound($executed * 0.7, 1)) {
    $verdict = 'at_risk';
} elseif ($summary['diverse'] === 0) {
    $verdict = 'watch';
} else {
    $verdict = 'healthy';
}

if ($action === 'detail') {
    if ($linkId <= 0) { tdvFail('invalid_parameter', 'Missing link_id', 400); }
    if (!isset($details[$linkId])) { tdvFail('assignment_not_found', 'Assignment not found', 404); }
    $d = $details[$linkId];
    $buildNames = array();
    foreach ($builds as $b) { $buildNames[$b['id']] = $b['name']; }
    $platNames = array();
    foreach ($platforms as $p) { $platNames[$p['id']] = $p['name']; }
    foreach ($d['history'] as $i => $h) {
        $d['history'][$i]['build_name'] = $h['build_id'] > 0
            ? ($buildNames[$h['build_id']] ?? ('#' . $h['build_id'])) : '';
        $pname = $h['platform_id'] > 0 ? ($platNames[$h['platform_id']] ?? ('#' . $h['platform_id'])) : '';
        $d['history'][$i]['platform_name'] = $pname;
    }
    tdvOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'filter' => $filterEcho, 'detail' => $d));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tester-diversity-' . $tplanId . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $head = array(
        tdvLabel($labels, 'tdv.colCase', 'Test case'),
        tdvLabel($labels, 'tdv.colExternalId', 'External ID'),
        tdvLabel($labels, 'tdv.colSuite', 'Suite'),
        tdvLabel($labels, 'tdv.colVersion', 'Version'),
        tdvLabel($labels, 'tdv.colPlatform', 'Platform'),
        tdvLabel($labels, 'tdv.colExecutions', 'Executions'),
        tdvLabel($labels, 'tdv.colTesters', 'Testers'),
        tdvLabel($labels, 'tdv.colVerdict', 'Verdict'),
        tdvLabel($labels, 'tdv.colPassed', 'Passed'),
        tdvLabel($labels, 'tdv.colFailed', 'Failed'),
        tdvLabel($labels, 'tdv.colBlocked', 'Blocked'),
        tdvLabel($labels, 'tdv.colPassRate', 'Pass rate'),
        tdvLabel($labels, 'tdv.colLastRun', 'Last run'),
        tdvLabel($labels, 'tdv.colLastStatus', 'Last result'),
    );
    fputcsv($out, $head, ';');
    foreach ($rows as $r) {
        $pname = $r['platform_id'] > 0 ? '' : tdvLabel($labels, 'tdv.allPlatforms', 'All platforms');
        foreach ($platforms as $p) { if ($p['id'] === $r['platform_id']) { $pname = $p['name']; } }
        fputcsv($out, array(
            tdvCsv($r['tcase_name']), tdvCsv($r['external_id']), tdvCsv($r['suite_path']),
            tdvCsv($r['version']), tdvCsv($pname), tdvCsv($r['executions']),
            tdvCsv($r['testers']), tdvLabel($labels, 'tdv.verdict.' . $r['verdict'], $r['verdict']),
            tdvCsv($r['passed']), tdvCsv($r['failed']), tdvCsv($r['blocked']),
            tdvCsv($r['pass_rate'] . '%'), tdvCsv($r['last_ts']),
            tdvLabel($labels, 'tdv.status.' . $r['last_status'], $r['last_status']),
        ), ';');
    }
    fclose($out);
    exit;
}

tdvOut(array(
    'status' => 'ok', 'code' => 200, 'context' => $context,
    'filters' => $filters, 'filter' => $filterEcho,
    'summary' => $summary, 'verdict' => $verdict, 'rows' => $rows,
));
