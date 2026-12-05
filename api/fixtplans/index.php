<?php
/**
 * Fix orphan test plans (no/invalid test project) - BFF API
 * URL: /api/fixtplans/index.php
 * Plain PHP, no framework.
 *
 * Modernizes lib/project/fix_tplans.php (legacy admin utility):
 *   - init   : list test plans without a valid project + available projects.
 *   - assign : assign selected test project to selected test plans.
 *
 * Rights (legacy parity): mgt_modify_product (global).
 */

require_once(__DIR__ . '/../../config.inc.php');
require_once(__DIR__ . '/../_guard.php');
require_once('common.php');
require_once('users.inc.php');

doSessionStart();
bffSameOriginGuard();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || $userId <= 0) {
    http_response_code(401);
    echo json_encode(array('status' => 'error', 'code' => 'not_authenticated', 'message' => 'Not authenticated'));
    exit;
}

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    http_response_code(401);
    echo json_encode(array('status' => 'error', 'code' => 'session_expired', 'message' => 'User not found'));
    exit;
}

function out($data, $code = null)
{
    if (!is_null($code)) {
        http_response_code($code);
    }
    echo json_encode($data);
    exit;
}

function bffBody()
{
    static $body = null;
    if ($body === null) {
        $j = json_decode(file_get_contents('php://input'), true);
        $body = is_array($j) ? $j : array();
    }
    return $body;
}

function getParam($key, $default = null)
{
    if (isset($_GET[$key])) return $_GET[$key];
    if (isset($_POST[$key])) return $_POST[$key];
    $body = bffBody();
    if (isset($body[$key])) return $body[$key];
    return $default;
}

if (!has_rights($db, 'mgt_modify_product')) {
    out(array('status' => 'error', 'code' => 'no_right', 'message' => 'Insufficient rights'), 403);
}

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_REQUEST['action']) ? trim((string)$_REQUEST['action']) : '';

$tprojectMgr = new testproject($db);

if ($action === 'init') {
    if ($method !== 'GET') {
        out(array('status' => 'error', 'code' => 'method_not_allowed', 'message' => 'Method not allowed'), 405);
    }
    $testPlans = getTestPlansWithoutProject($db);
    if (!is_array($testPlans)) {
        $testPlans = array();
    }
    $tplans = array();
    foreach ($testPlans as $tp) {
        if (!is_array($tp)) continue;
        $tplans[] = array(
            'id' => intval($tp['id'] ?? 0),
            'name' => (string)($tp['name'] ?? ''),
        );
    }
    $projectsRaw = $tprojectMgr->get_all(null, array('order_by' => " ORDER BY name "));
    $projects = array();
    if (is_array($projectsRaw)) {
        foreach ($projectsRaw as $p) {
            $id = intval($p['id'] ?? 0);
            if ($id <= 0) continue;
            $projects[] = array('id' => $id, 'name' => (string)($p['name'] ?? ''));
        }
    }
    out(array(
        'status' => 'ok',
        'testplans' => $tplans,
        'testprojects' => $projects,
        'count' => count($tplans),
    ));
}

if ($action === 'assign') {
    if ($method !== 'POST') {
        out(array('status' => 'error', 'code' => 'method_not_allowed', 'message' => 'Method not allowed'), 405);
    }
    $assignments = getParam('assignments', null);
    if (!is_array($assignments)) {
        out(array('status' => 'error', 'code' => 'invalid_parameter', 'message' => 'assignments array is required'), 400);
    }

    // Build valid project id set.
    $projectsRaw = $tprojectMgr->get_all();
    $validProjects = array();
    if (is_array($projectsRaw)) {
        foreach ($projectsRaw as $p) {
            $id = intval($p['id'] ?? 0);
            if ($id > 0) $validProjects[$id] = true;
        }
    }

    // Only allow assigning plans that are currently orphaned.
    $orphanRaw = getTestPlansWithoutProject($db);
    $orphanIds = array();
    if (is_array($orphanRaw)) {
        foreach ($orphanRaw as $tp) {
            $id = intval($tp['id'] ?? 0);
            if ($id > 0) $orphanIds[$id] = true;
        }
    }

    $updated = array();
    $skipped = array();
    foreach ($assignments as $planId => $projectId) {
        $planId = intval($planId);
        $projectId = intval($projectId);
        if ($planId <= 0 || $projectId <= 0) {
            continue;
        }
        if (!isset($orphanIds[$planId])) {
            $skipped[] = array('plan_id' => $planId, 'reason' => 'not_orphan');
            continue;
        }
        if (!isset($validProjects[$projectId])) {
            $skipped[] = array('plan_id' => $planId, 'reason' => 'invalid_project');
            continue;
        }
        changeTestProjectForTestPlan($db, $planId, $projectId);
        $updated[] = array('plan_id' => $planId, 'project_id' => $projectId);
    }

    out(array(
        'status' => 'ok',
        'updated' => $updated,
        'updated_count' => count($updated),
        'skipped' => $skipped,
    ));
}

out(array('status' => 'error', 'code' => 'unknown_action', 'message' => 'Unknown route'), 400);
