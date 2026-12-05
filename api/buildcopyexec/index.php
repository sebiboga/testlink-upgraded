<?php
/**
 * Build Copy Execution Task Assignment - BFF API
 * URL: /api/buildcopyexec/index.php
 * Plain PHP, no framework.
 *
 * Modernizes lib/plan/buildCopyExecTaskAssignment.php (TestLink 1.9.20):
 *   - info : target build + candidate source builds (active/open in same
 *            test plan, excluding target) with tester-assignment counts.
 *   - copy : removes all assignments from target build, then copies tester
 *            execution assignments from source build (legacy
 *            assignment_mgr::delete_by_build_id + copy_assignments).
 *
 * Rights (legacy parity): testplan_planning on the owning test project
 * (pageAccessCheck rightsAnd gate in buildCopyExecTaskAssignment.php).
 * The build is resolved project-scoped (builds.testproject_id); a build that
 * does not belong to the addressed project returns 404 (no existence oracle).
 *
 * Endpoints (JSON out):
 *   GET  ?action=info&build_id=<id>&tplan_id=<id>[&tproject_id=<pid>]
 *   POST ?action=copy&build_id=<id>&tplan_id=<id>&source_build_id=<id>[&tproject_id=<pid>]
 */

require_once(__DIR__ . '/../../config.inc.php');
require_once('common.php');

doSessionStart();

require_once(__DIR__ . '/../_guard.php');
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
    if (isset($_GET[$key])) {
        return $_GET[$key];
    }
    if (isset($_POST[$key])) {
        return $_POST[$key];
    }
    $body = bffBody();
    if (isset($body[$key])) {
        return $body[$key];
    }
    return $default;
}

function projectNameOf($tprojectMgr, $tprojectId)
{
    $proj = $tprojectMgr->get_by_id($tprojectId);
    return (!is_null($proj) && isset($proj['name'])) ? (string)$proj['name'] : '';
}

function resolveContext($db, $buildMgr, $tplanMgr)
{
    $tprojectId = intval(getParam('tproject_id', 0));
    $tplanId = intval(getParam('tplan_id', 0));
    $buildId = intval(getParam('build_id', 0));

    if ($buildId <= 0) {
        out(array('status' => 'error', 'code' => 'invalid_parameter', 'message' => 'Invalid build id'), 400);
    }

    if ($tprojectId <= 0 && isset($_SESSION['testprojectID'])) {
        $tprojectId = intval($_SESSION['testprojectID']);
    }

    $buildInfo = null;
    if ($tprojectId > 0) {
        $buildInfo = $buildMgr->get_by_id($buildId, array('tproject_id' => $tprojectId));
    }
    if (!is_array($buildInfo) || !isset($buildInfo['name'])) {
        // retry unscoped to distinguish "not found" vs "wrong project"
        $unscoped = $buildMgr->get_by_id($buildId);
        if (!is_array($unscoped) || !isset($unscoped['name'])) {
            out(array('status' => 'error', 'code' => 'build_not_found', 'message' => 'Build not found'), 404);
        }
        $buildInfo = $unscoped;
    }

    $buildProjectId = isset($buildInfo['testproject_id']) ? intval($buildInfo['testproject_id']) : 0;
    if ($tprojectId <= 0) {
        $tprojectId = $buildProjectId;
    }
    if ($buildProjectId > 0 && $tprojectId !== $buildProjectId) {
        out(array('status' => 'error', 'code' => 'build_not_found', 'message' => 'Build not found'), 404);
    }

    // Resolve tplan: prefer explicit param, fallback to build's plan id.
    $buildPlanId = isset($buildInfo['testplan_id']) ? intval($buildInfo['testplan_id']) : 0;
    if ($tplanId <= 0) {
        $tplanId = $buildPlanId;
    }
    if ($tplanId <= 0) {
        out(array('status' => 'error', 'code' => 'invalid_parameter', 'message' => 'Cannot resolve test plan for build'), 400);
    }

    // Verify the plan belongs to the same project and is accessible.
    $tplanInfo = $tplanMgr->get_by_id($tplanId);
    if (!is_array($tplanInfo) || !isset($tplanInfo['name'])) {
        out(array('status' => 'error', 'code' => 'tplan_not_found', 'message' => 'Test plan not found'), 404);
    }
    $tplanProjectId = isset($tplanInfo['testproject_id']) ? intval($tplanInfo['testproject_id']) : 0;
    if ($tplanProjectId > 0 && $tplanProjectId !== $tprojectId) {
        out(array('status' => 'error', 'code' => 'tplan_not_found', 'message' => 'Test plan not found'), 404);
    }

    return array($tprojectId, $tplanId, $tplanInfo, $buildInfo);
}

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_REQUEST['action']) ? trim((string)$_REQUEST['action']) : '';

$buildMgr = new build($db);
$tprojectMgr = new testproject($db);
$tplanMgr = new testplan($db);
$assignMgr = &$tplanMgr->assignment_mgr;

if ($action === 'info') {
    if ($method !== 'GET') {
        out(array('status' => 'error', 'code' => 'method_not_allowed', 'message' => 'Method not allowed'), 405);
    }
    list($tprojectId, $tplanId, $tplanInfo, $buildInfo) = resolveContext($db, $buildMgr, $tplanMgr);

    if (!$user->hasRight($db, 'testplan_planning', $tprojectId)) {
        out(array('status' => 'error', 'code' => 'no_right', 'message' => 'Insufficient rights'), 403);
    }

    $buildId = intval($buildInfo['id']);
    $opt = array('orderByDir' => 'id:DESC', 'excludeBuild' => $buildId);
    $items = $tplanMgr->get_builds_for_html_options($tplanId, testplan::ACTIVE_BUILDS, testplan::OPEN_BUILDS, $opt);
    $sourceBuilds = array();
    if (is_array($items)) {
        foreach ($items as $id => $name) {
            $count = intval($assignMgr->get_count_of_assignments_for_build_id($id));
            $sourceBuilds[] = array(
                'id' => intval($id),
                'name' => (string)$name,
                'assignment_count' => $count,
            );
        }
    }

    out(array(
        'status' => 'ok',
        'tproject_id' => $tprojectId,
        'tproject_name' => projectNameOf($tprojectMgr, $tprojectId),
        'tplan_id' => $tplanId,
        'tplan_name' => (string)$tplanInfo['name'],
        'build_id' => $buildId,
        'build_name' => (string)$buildInfo['name'],
        'source_builds' => $sourceBuilds,
    ));
}

if ($action === 'copy') {
    if ($method !== 'POST') {
        out(array('status' => 'error', 'code' => 'method_not_allowed', 'message' => 'Method not allowed'), 405);
    }
    list($tprojectId, $tplanId, $tplanInfo, $buildInfo) = resolveContext($db, $buildMgr, $tplanMgr);

    if (!$user->hasRight($db, 'testplan_planning', $tprojectId)) {
        out(array('status' => 'error', 'code' => 'no_right', 'message' => 'Insufficient rights'), 403);
    }

    $buildId = intval($buildInfo['id']);
    $sourceBuildId = intval(getParam('source_build_id', 0));
    if ($sourceBuildId <= 0) {
        out(array('status' => 'error', 'code' => 'invalid_parameter', 'message' => 'Source build is required'), 400);
    }
    if ($sourceBuildId === $buildId) {
        out(array('status' => 'error', 'code' => 'invalid_parameter', 'message' => 'Source and target build must differ'), 400);
    }

    // Validate source build exists, belongs to same project, and is in same plan context.
    $sourceBuild = $buildMgr->get_by_id($sourceBuildId, array('tproject_id' => $tprojectId));
    if (!is_array($sourceBuild) || !isset($sourceBuild['name'])) {
        out(array('status' => 'error', 'code' => 'source_build_not_found', 'message' => 'Source build not found'), 404);
    }
    // Ensure source build is actually linked to this test plan (same domain as legacy selector).
    $allowed = $tplanMgr->get_builds_for_html_options($tplanId, testplan::ACTIVE_BUILDS, testplan::OPEN_BUILDS,
        array('orderByDir' => 'id:DESC', 'excludeBuild' => $buildId));
    if (!is_array($allowed) || !isset($allowed[$sourceBuildId])) {
        out(array('status' => 'error', 'code' => 'source_build_not_allowed', 'message' => 'Source build is not available for this test plan'), 400);
    }

    $sourceCount = intval($assignMgr->get_count_of_assignments_for_build_id($sourceBuildId));
    // Legacy behavior: remove old assignments, then copy.
    $assignMgr->delete_by_build_id($buildId);
    $assignMgr->copy_assignments($sourceBuildId, $buildId, intval($userId));

    out(array(
        'status' => 'ok',
        'build_id' => $buildId,
        'build_name' => (string)$buildInfo['name'],
        'source_build_id' => $sourceBuildId,
        'source_build_name' => (string)$sourceBuild['name'],
        'source_assignment_count' => $sourceCount,
        'tproject_id' => $tprojectId,
        'tproject_name' => projectNameOf($tprojectMgr, $tprojectId),
        'tplan_id' => $tplanId,
        'tplan_name' => (string)$tplanInfo['name'],
    ));
}

out(array('status' => 'error', 'code' => 'unknown_action', 'message' => 'Unknown route'), 400);
