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

set_exception_handler(function ($e) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
    }
    echo json_encode(array('status' => 'error', 'code' => 'internal_error',
                           'message' => 'internal_error'));
    exit;
});

function rmOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function rmFail($code, $machine, $message = '')
{
    rmOut(array('status' => 'error', 'code' => $machine,
                'message' => $message !== '' ? $message : $machine), $code);
}

function rmInt($raw)
{
    if ($raw === null || is_array($raw)) {
        return 0;
    }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) {
        return 0;
    }
    return intval($raw);
}

function rmText($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function rmPct($part, $total)
{
    return $total > 0 ? round(100.0 * $part / $total, 1) : 0.0;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    rmFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    rmFail(401, 'not_authenticated');
}
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    rmFail(401, 'not_authenticated');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('projects', 'plans', 'init', 'report'), true)) {
    rmFail(400, 'invalid_request');
}

$tbl = tlObjectWithDB::getDBTables(array('testprojects', 'testplans',
    'nodes_hierarchy', 'milestones', 'testplan_tcversions', 'tcversions',
    'req_coverage', 'requirements', 'req_versions', 'req_specs', 'executions',
    'builds', 'platforms'));

function rmAccessibleProjects($db, $user)
{
    global $tbl;
    $sql = "SELECT p.id, n.name FROM {$tbl['testprojects']} p " .
           "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id ORDER BY n.name";
    $rs = $db->get_recordset($sql);
    $out = array();
    if (!is_array($rs)) {
        return $out;
    }
    foreach ($rs as $row) {
        $id = intval($row['id']);
        if ($id > 0 && $user->hasRight($db, 'testplan_metrics', $id)) {
            $out[] = array('id' => $id, 'name' => rmText($row['name']));
        }
    }
    return $out;
}

if ($action === 'projects') {
    rmOut(array('status' => 'ok', 'projects' => rmAccessibleProjects($db, $user)));
}

if ($action === 'plans') {
    $projectId = rmInt($_GET['tproject_id'] ?? null);
    if ($projectId <= 0) {
        rmFail(400, 'invalid_request');
    }
    if (!$user->hasRight($db, 'testplan_metrics', $projectId)) {
        rmOut(array('status' => 'ok', 'projects' => array()));
    }
    $plans = array();
    $accessible = $user->getAccessibleTestPlans($db, $projectId, null,
        array('output' => 'combo', 'active' => 1));
    if (is_array($accessible)) {
        foreach ($accessible as $pid => $pname) {
            $pid = intval($pid);
            if ($pid > 0 && $user->hasRight($db, 'testplan_metrics', $projectId, $pid, true)) {
                $plans[] = array('id' => $pid, 'name' => rmText($pname));
            }
        }
    }
    rmOut(array('status' => 'ok', 'projects' => $plans));
}

$tplanId = rmInt($_GET['tplan_id'] ?? null);
$assertedProjectId = rmInt($_GET['tproject_id'] ?? null);
if ($tplanId <= 0) {
    rmFail(400, 'invalid_request');
}

$planRows = $db->get_recordset("SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . intval($tplanId));
if (!is_array($planRows) || count($planRows) === 0) {
    rmFail(404, 'tplan_not_found');
}
$owningProjectId = intval($planRows[0]['testproject_id']);
if ($owningProjectId <= 0) {
    rmFail(404, 'tplan_not_found');
}
if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $tplanId, true)) {
    tLog('BFF reqmilestones: user ' . intval($userId) .
         ' has no testplan_metrics on tproject ' . $owningProjectId .
         ' (tplan ' . $tplanId . ')', 'AUDIT');
    rmFail(403, 'no_right');
}
if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    rmFail(404, 'project_mismatch');
}

$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $owningProjectId);
if (is_null($planName) || trim((string)$planName) === '') {
    rmFail(404, 'tplan_not_found');
}

$milestoneRows = $db->get_recordset("SELECT id, name, start_date, target_date, a, b, c " .
    "FROM {$tbl['milestones']} WHERE testplan_id = " . intval($tplanId) .
    " ORDER BY target_date, id");
$milestones = array();
if (is_array($milestoneRows)) {
    foreach ($milestoneRows as $row) {
        $milestones[] = array(
            'id' => intval($row['id']),
            'name' => rmText($row['name']),
            'start_date' => (string)$row['start_date'],
            'target_date' => (string)$row['target_date'],
            'a' => intval($row['a']),
            'b' => intval($row['b']),
            'c' => intval($row['c']),
        );
    }
}

$plans = array();
$accessible = $user->getAccessibleTestPlans($db, $owningProjectId, null,
    array('output' => 'combo', 'active' => 1));
if (is_array($accessible)) {
    foreach ($accessible as $pid => $pname) {
        $pid = intval($pid);
        if ($pid > 0) {
            $plans[] = array('id' => $pid, 'name' => rmText($pname));
        }
    }
}

$context = array(
    'tproject_id' => $owningProjectId,
    'tproject_name' => rmText($projectName),
    'tplan_id' => $tplanId,
    'tplan_name' => rmText($planName),
    'projects' => rmAccessibleProjects($db, $user),
    'plans' => $plans,
    'milestones' => $milestones,
);

if ($action === 'init') {
    rmOut(array('status' => 'ok', 'context' => $context,
                'rights' => array('canView' => true)));
}

$statusFilter = strtolower(trim((string)($_GET['status'] ?? '')));
$milestoneFilter = rmInt($_GET['milestone_id'] ?? null);
$search = trim((string)($_GET['search'] ?? ''));
if (strlen($search) > 100) {
    $search = substr($search, 0, 100);
}
if (!in_array($statusFilter, array('', 'passed', 'failed', 'blocked',
    'executed', 'overdue', 'at_risk', 'uncovered'), true)) {
    $statusFilter = '';
}

$todayRows = $db->get_recordset('SELECT DATE(NOW()) AS today');
$today = is_array($todayRows) && count($todayRows) > 0 ? (string)$todayRows[0]['today'] : date('Y-m-d');

$sql = "SELECT m.id AS milestone_id, m.name AS milestone_name, " .
       "m.start_date, m.target_date, r.id AS req_id, r.req_doc_id, " .
       "rn.name AS req_name, rs.doc_id AS spec_doc_id, " .
       "tcn.id AS tcase_id, tcn.name AS tcase_name, tv.id AS tcversion_id, " .
       "e.id AS exec_id, e.status AS exec_status, e.execution_ts AS exec_ts, " .
       "b.name AS build_name, p.name AS platform_name " .
       "FROM {$tbl['milestones']} m " .
       "JOIN {$tbl['testplan_tcversions']} tpt ON tpt.testplan_id = m.testplan_id " .
       "JOIN {$tbl['tcversions']} tv ON tv.id = tpt.tcversion_id " .
       "JOIN {$tbl['nodes_hierarchy']} tvh ON tvh.id = tv.id " .
       "JOIN {$tbl['nodes_hierarchy']} tcn ON tcn.id = tvh.parent_id " .
       "JOIN {$tbl['req_coverage']} rc ON rc.tcversion_id = tv.id AND rc.is_active = 1 " .
       "JOIN {$tbl['requirements']} r ON r.id = rc.req_id " .
       "JOIN {$tbl['nodes_hierarchy']} rn ON rn.id = r.id " .
       "JOIN {$tbl['req_specs']} rs ON rs.id = r.srs_id " .
       "AND rs.testproject_id = " . intval($owningProjectId) . " " .
       "LEFT JOIN {$tbl['executions']} e ON e.tcversion_id = tv.id " .
       "AND e.testplan_id = m.testplan_id AND e.status <> 'n' " .
       "AND (e.platform_id = tpt.platform_id OR e.platform_id = 0) " .
       "AND (e.id = (SELECT MAX(e2.id) FROM {$tbl['executions']} e2 " .
       "WHERE e2.testplan_id = m.testplan_id AND e2.tcversion_id = tv.id " .
       "AND (e2.platform_id = tpt.platform_id OR e2.platform_id = 0))) " .
       "LEFT JOIN {$tbl['builds']} b ON b.id = e.build_id " .
       "LEFT JOIN {$tbl['platforms']} p ON p.id = e.platform_id " .
       "WHERE m.testplan_id = " . intval($tplanId) . " ORDER BY m.target_date, r.req_doc_id, tv.id";

$rawRows = $db->get_recordset($sql);
$grouped = array();
if (is_array($rawRows)) {
    foreach ($rawRows as $raw) {
        $mid = intval($raw['milestone_id']);
        $rid = intval($raw['req_id']);
        $key = $mid . ':' . $rid;
        if (!isset($grouped[$key])) {
            $target = (string)$raw['target_date'];
            $start = (string)$raw['start_date'];
            $ts = strtotime($target);
            $daysLeft = $ts === false ? 0 : (int)round(($ts - strtotime($today)) / 86400);
            $grouped[$key] = array(
                'milestone_id' => $mid,
                'milestone_name' => rmText($raw['milestone_name']),
                'start_date' => $start,
                'target_date' => $target,
                'days_left' => $daysLeft,
                'req_id' => $rid,
                'req_doc_id' => rmText($raw['req_doc_id']),
                'req_name' => rmText($raw['req_name']),
                'spec_doc_id' => rmText($raw['spec_doc_id']),
                'cases' => array(),
                'executed' => 0,
                'passed' => 0,
                'failed' => 0,
                'blocked' => 0,
                'latest_result' => 'not_run',
                'latest_run' => '',
            );
        }
        $entry = &$grouped[$key];
        $caseKey = intval($raw['tcversion_id']) . ':' . intval($raw['exec_id']);
        if (!isset($entry['cases'][$caseKey])) {
            $entry['cases'][$caseKey] = array(
                'tcase_id' => intval($raw['tcase_id']),
                'name' => rmText($raw['tcase_name']),
                'version_id' => intval($raw['tcversion_id']),
                'result' => 'not_run',
                'run_date' => '',
                'build' => '',
                'platform' => '',
            );
        }
        $execTs = (string)$raw['exec_ts'];
        $inside = false;
        if ($execTs !== '') {
            $day = substr($execTs, 0, 10);
            $inside = ($start === '' || $day >= $start) && ($target === '' || $day <= $target);
        }
        if ($inside) {
            $status = strtolower((string)$raw['exec_status']);
            $label = $status === 'p' ? 'passed' : ($status === 'f' ? 'failed' :
                ($status === 'b' ? 'blocked' : 'executed'));
            $entry['executed']++;
            if ($label === 'passed') {
                $entry['passed']++;
            } elseif ($label === 'failed') {
                $entry['failed']++;
            } elseif ($label === 'blocked') {
                $entry['blocked']++;
            }
            if ($execTs > $entry['latest_run']) {
                $entry['latest_run'] = $execTs;
                $entry['latest_result'] = $label;
            }
            if ($execTs > $entry['cases'][$caseKey]['run_date']) {
                $entry['cases'][$caseKey]['run_date'] = $execTs;
                $entry['cases'][$caseKey]['result'] = $label;
                $entry['cases'][$caseKey]['build'] = rmText($raw['build_name']);
                $entry['cases'][$caseKey]['platform'] = rmText($raw['platform_name']);
            }
        }
        unset($entry);
    }
}

$rows = array();
$kpis = array('milestones' => count($milestones), 'requirements' => 0,
    'covered' => 0, 'uncovered' => 0, 'passed' => 0, 'failed' => 0,
    'blocked' => 0, 'overdue' => 0, 'at_risk' => 0);
foreach ($grouped as $entry) {
    if ($entry['passed'] > 0) {
        $verdict = 'passed';
    } elseif ($entry['failed'] > 0) {
        $verdict = 'failed';
    } elseif ($entry['blocked'] > 0) {
        $verdict = 'blocked';
    } elseif ($entry['executed'] > 0) {
        $verdict = 'executed';
    } elseif ($entry['days_left'] < 0) {
        $verdict = 'overdue';
    } elseif ($entry['days_left'] <= 7) {
        $verdict = 'at_risk';
    } else {
        $verdict = 'uncovered';
    }
    $entry['verdict'] = $verdict;
    $entry['case_count'] = count($entry['cases']);
    $entry['cases'] = array_values($entry['cases']);
    $kpis['requirements']++;
    if ($entry['executed'] > 0) {
        $kpis['covered']++;
    } else {
        $kpis['uncovered']++;
    }
    foreach (array('passed' => 'passed', 'failed' => 'failed',
                   'blocked' => 'blocked') as $key => $counter) {
        if ($verdict === $key) {
            $kpis[$key]++;
        }
    }
    if ($verdict === 'overdue') {
        $kpis['overdue']++;
    } elseif ($verdict === 'at_risk') {
        $kpis['at_risk']++;
    }
    if ($milestoneFilter > 0 && $entry['milestone_id'] !== $milestoneFilter) {
        continue;
    }
    if ($statusFilter !== '' && $entry['verdict'] !== $statusFilter) {
        continue;
    }
    if ($search !== '') {
        $haystack = mb_strtolower($entry['req_doc_id'] . ' ' . $entry['req_name'] . ' ' .
            $entry['milestone_name'] . ' ' . $entry['spec_doc_id'], 'UTF-8');
        if (mb_strpos($haystack, mb_strtolower($search, 'UTF-8')) === false) {
            continue;
        }
    }
    $rows[] = $entry;
}
$kpis['coverage_rate'] = rmPct($kpis['covered'], $kpis['requirements']);
$kpis['pass_rate'] = rmPct($kpis['passed'], $kpis['requirements']);
if (count($rows) > 2000) {
    $rows = array_slice($rows, 0, 2000);
}

rmOut(array('status' => 'ok', 'context' => $context, 'kpis' => $kpis,
            'rows' => $rows, 'filters' => array(
                'status' => $statusFilter,
                'milestone_id' => $milestoneFilter,
                'search' => $search,
            )));
