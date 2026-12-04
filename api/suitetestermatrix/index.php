<?php
/**
 * Test Plan Test Suite x Tester Execution Matrix report - BFF (Refs #2149).
 *
 * Net-new modern screen (gui/templates/results/suiteTesterMatrix.html).
 * 1.9.20 reports answer "who is assigned what" (testerWorkload) or cross
 * testers with a single build/platform (testerBuildMatrix / testerPlatformMatrix)
 * but never cross every SUITE against every TESTER at a glance. This closes the
 * last gap of the matrix family (build, platform, tester x build, tester x
 * platform, suite x build, suite x platform already exist).
 *
 * Semantics
 *   - unit: a (test-case version, platform) link of the plan
 *     (testplan_tcversions row);
 *   - rows: the DIRECT PARENT suite of the test case (like resultsByTSuite);
 *   - columns: testers with an ACTIVE testcase-execution assignment
 *     (user_assignments.type = 1, status not in (2,3), user_id > 0) plus an
 *     explicit `unassigned` bucket (links no active tester owns);
 *   - a version assigned with platform_id = 0 applies to every platform;
 *   - the CURRENT status of a link is the status of the most recent execution
 *     (MAX(executions.id)) for that (platform, version) across every build of
 *     the plan (optionally narrowed to one build);
 *   - row totals are computed over the UNION of the suite's applicable links so
 *     a multi-tester link is not double counted; tester column totals and the
 *     matrix cells are per (suite, tester) ownership.
 *
 * Actions
 *   GET|HEAD ?action=projects
 *     -> projects the user can read
 *   GET|HEAD ?action=init&tproject_id=N[&tplan_id=P]
 *     -> project context + plans + build/platform filter vocabulary
 *   GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL]
 *     -> summary KPIs, per-suite totals, per-tester totals, the cells
 *   GET|HEAD ?action=detail&tplan_id=N&suite_id=S&user_id=U[&build_id=B][&platform_id=PL]
 *     -> the links behind one matrix cell
 *
 * Security: session authentication, the shared BFF same-origin guard and the
 * `testplan_metrics` right on the OWNING test project of the plan. The client
 * supplied tproject_id is only an ASSERTION.
 */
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

/** Single JSON exit point. */
function stmOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function stmFail($httpCode, $code, $message = '')
{
    stmOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

/** Strict positive integer reader - "1abc", "1.9", "-3" and "" are refused. */
function stmPositiveInt($raw)
{
    if ($raw === null || is_array($raw)) {
        return 0;
    }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) {
        return 0;
    }
    $n = intval($raw);
    return ($n > 0) ? $n : 0;
}

/** Normalize a raw executions.status char to the report's status key. */
function stmStatusKey($raw)
{
    switch ((string)$raw) {
        case 'p': return 'passed';
        case 'f': return 'failed';
        case 'b': return 'blocked';
        default:  return 'not_run';
    }
}

function stmPct($num, $den)
{
    if ($den <= 0) {
        return 0.0;
    }
    return round(100.0 * $num / $den, 1);
}

function stmDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** Read access to a test project (used for the project picker). */
function stmCanViewProject($user, $db, $tpid)
{
    if (intval($tpid) <= 0) {
        return false;
    }
    foreach (array('mgt_view_tc', 'mgt_modify_tc', 'testplan_metrics') as $right) {
        if ($user->hasRight($db, $right, $tpid) === 'yes') {
            return true;
        }
    }
    return false;
}

function stmEmptyCounts()
{
    return array(
        'assigned' => 0, 'executed' => 0, 'passed' => 0, 'failed' => 0,
        'blocked' => 0, 'not_run' => 0,
    );
}

function stmFinish($totals)
{
    $totals['pass_rate'] = stmPct($totals['passed'], $totals['executed']);
    $totals['coverage'] = stmPct($totals['executed'], $totals['assigned']);
    return $totals;
}

function stmAccumulate(&$totals, $cell)
{
    foreach (array('assigned', 'executed', 'passed', 'failed', 'blocked', 'not_run') as $k) {
        $totals[$k] += intval($cell[$k]);
    }
}

/**
 * Latest status per (platform, test-case version) and per test-case version
 * (across platforms) inside the plan / optional build.
 *
 * @return array ['byCell' => "platformid:tcv" => key, 'byVersion' => tcv => key]
 */
function stmLatestStatuses($db, $tbl, $planId, $buildFilterId)
{
    $where = "testplan_id = " . intval($planId);
    if ($buildFilterId > 0) {
        $where .= " AND build_id = " . intval($buildFilterId);
    }
    $sql =
        "SELECT e.platform_id AS platform_id, e.tcversion_id AS tcversion_id, " .
        "e.status AS status, e.id AS id " .
        "FROM {$tbl['executions']} e " .
        "INNER JOIN (SELECT platform_id, tcversion_id, MAX(id) AS mid " .
        "FROM {$tbl['executions']} WHERE {$where} " .
        "GROUP BY platform_id, tcversion_id) x ON x.mid = e.id";
    $byCell = array();
    $byVersion = array();
    $byVersionId = array();
    foreach ((array)$db->get_recordset($sql) as $r) {
        $pid = intval($r['platform_id']);
        $tcv = intval($r['tcversion_id']);
        $eid = intval($r['id']);
        $key = stmStatusKey($r['status']);
        $byCell[$pid . ':' . $tcv] = $key;
        if (!isset($byVersionId[$tcv]) || $eid > $byVersionId[$tcv]) {
            $byVersionId[$tcv] = $eid;
            $byVersion[$tcv] = $key;
        }
    }
    return array('byCell' => $byCell, 'byVersion' => $byVersion);
}

/**
 * Resolve the status of a link honouring platform_id = 0 (all platforms) and
 * the optional platform filter.
 */
function stmStatusFor($statuses, $linkPlatform, $filterPlatform, $tcversionId)
{
    $tcv = intval($tcversionId);
    if ($linkPlatform > 0) {
        $key = $linkPlatform . ':' . $tcv;
        return isset($statuses['byCell'][$key]) ? $statuses['byCell'][$key] : 'not_run';
    }
    if ($filterPlatform > 0) {
        $key = $filterPlatform . ':' . $tcv;
        return isset($statuses['byCell'][$key]) ? $statuses['byCell'][$key] : 'not_run';
    }
    return isset($statuses['byVersion'][$tcv]) ? $statuses['byVersion'][$tcv] : 'not_run';
}

/**
 * Platform ids the plan links (active), plus assignment/execution platforms.
 */
function stmPlanPlatformIds($db, $tbl, $planId, $platformName)
{
    if (intval($planId) <= 0) {
        return array();
    }
    $ids = array();
    foreach ((array)$db->get_recordset(
        "SELECT platform_id FROM {$tbl['testplan_platforms']} WHERE testplan_id = " .
        intval($planId) . " AND active = 1") as $r) {
        $pid = intval($r['platform_id']);
        if ($pid > 0 && isset($platformName[$pid])) {
            $ids[$pid] = true;
        }
    }
    foreach ((array)$db->get_recordset(
        "SELECT DISTINCT platform_id FROM {$tbl['testplan_tcversions']} WHERE testplan_id = " .
        intval($planId) . " AND platform_id > 0") as $r) {
        $pid = intval($r['platform_id']);
        if (isset($platformName[$pid])) {
            $ids[$pid] = true;
        }
    }
    foreach ((array)$db->get_recordset(
        "SELECT DISTINCT platform_id FROM {$tbl['executions']} WHERE testplan_id = " .
        intval($planId) . " AND platform_id > 0") as $r) {
        $pid = intval($r['platform_id']);
        if (isset($platformName[$pid])) {
            $ids[$pid] = true;
        }
    }
    $ids = array_map('intval', array_keys($ids));
    sort($ids, SORT_NUMERIC);
    return $ids;
}

// ---------------------------------------------------------------------------
// Method / session
// ---------------------------------------------------------------------------
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    stmFail(405, 'method_not_allowed');
}

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    stmFail(401, 'not_authenticated', 'Not authenticated');
}

$db = new database(DB_TYPE);
doDBConnect($db);
bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    stmFail(401, 'not_authenticated', 'User not found');
}

if (is_array($_GET['action'] ?? null)) {
    stmFail(400, 'invalid_parameter', 'Invalid action');
}
$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('projects', 'init', 'report', 'detail'), true)) {
    stmFail(400, 'unknown_action', 'Unknown action');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'testprojects', 'nodes_hierarchy', 'platforms',
    'testplan_platforms', 'testplan_tcversions', 'tcversions', 'executions',
    'user_assignments', 'users', 'builds',
));

$assertedProjectId = stmPositiveInt($_GET['tproject_id'] ?? null);
$requestedPlanId = stmPositiveInt($_GET['tplan_id'] ?? null);
$platformFilterId = stmPositiveInt($_GET['platform_id'] ?? null);
$buildFilterId = stmPositiveInt($_GET['build_id'] ?? null);

// ---------------------------------------------------------------------------
// projects: the project picker
// ---------------------------------------------------------------------------
if ($action === 'projects') {
    $rows = (array)$db->get_recordset(
        "SELECT p.id AS id, p.prefix AS prefix, nh.name AS name " .
        "FROM {$tbl['testprojects']} p " .
        "INNER JOIN {$tbl['nodes_hierarchy']} nh ON nh.id = p.id AND nh.node_type_id = 1 " .
        "ORDER BY nh.name ASC, p.id ASC");
    $projects = array();
    foreach ($rows as $r) {
        $pid = intval($r['id']);
        if (!stmCanViewProject($user, $db, $pid)) {
            continue;
        }
        $projects[] = array(
            'id' => $pid,
            'name' => stmDecode($r['name']),
            'prefix' => (string)$r['prefix'],
        );
    }
    stmOut(array('status' => 'ok', 'code' => 'ok', 'projects' => $projects));
}

// ---------------------------------------------------------------------------
// init: project context + plans + build/platform filters
// ---------------------------------------------------------------------------
if ($action === 'init') {
    $tpid = ($assertedProjectId > 0) ? $assertedProjectId
                                     : intval($_SESSION['testprojectID'] ?? 0);
    if ($tpid <= 0) {
        stmFail(400, 'invalid_request', 'Missing or invalid tproject_id');
    }
    if (!stmCanViewProject($user, $db, $tpid)) {
        tLog('BFF suitetestermatrix: user ' . intval($userId) .
             ' has no read right on tproject ' . $tpid, 'AUDIT');
        stmFail(403, 'no_right', 'Read right required on the test project');
    }

    $projectRow = (array)$db->get_recordset(
        "SELECT p.id AS id, p.prefix AS prefix, nh.name AS name " .
        "FROM {$tbl['testprojects']} p " .
        "INNER JOIN {$tbl['nodes_hierarchy']} nh ON nh.id = p.id AND nh.node_type_id = 1 " .
        "WHERE p.id = " . $tpid);
    if (count($projectRow) === 0) {
        stmFail(404, 'tproject_not_found', 'Test project not found');
    }

    $planRows = (array)$db->get_recordset(
        "SELECT tp.id AS id, tp.active AS active, tp.is_open AS is_open, nh.name AS name " .
        "FROM {$tbl['testplans']} tp " .
        "LEFT JOIN {$tbl['nodes_hierarchy']} nh ON nh.id = tp.id " .
        "WHERE tp.testproject_id = " . $tpid . " ORDER BY nh.name ASC, tp.id ASC");
    $plans = array();
    foreach ($planRows as $r) {
        $plans[] = array(
            'id' => intval($r['id']),
            'name' => stmDecode($r['name']),
            'active' => intval($r['active']) ? true : false,
            'is_open' => intval($r['is_open']) ? true : false,
        );
    }

    if ($requestedPlanId > 0) {
        $planBelongs = false;
        foreach ($plans as $p) {
            if (intval($p['id']) === $requestedPlanId) { $planBelongs = true; break; }
        }
        if (!$planBelongs) {
            stmFail(404, 'tplan_not_found', 'Test plan not found');
        }
    }

    $platformName = array();
    foreach ((array)$db->get_recordset(
        "SELECT id, name FROM {$tbl['platforms']} WHERE testproject_id = " . $tpid .
        " ORDER BY name, id") as $r) {
        $platformName[intval($r['id'])] = stmDecode($r['name']);
    }
    $platformIds = stmPlanPlatformIds($db, $tbl, $requestedPlanId, $platformName);
    if (count($platformIds) === 0) {
        $platformIds = array_map('intval', array_keys($platformName));
        sort($platformIds, SORT_NUMERIC);
    }
    $platforms = array();
    foreach ($platformIds as $pid) {
        $platforms[] = array('id' => intval($pid), 'name' => $platformName[$pid]);
    }

    $builds = array();
    foreach ((array)$db->get_recordset(
        "SELECT b.id AS id, b.name AS name, b.active AS active, b.is_open AS is_open " .
        "FROM {$tbl['builds']} b WHERE b.testproject_id = " . intval($tpid) .
        " ORDER BY b.name ASC, b.id ASC") as $r) {
        $builds[] = array(
            'id' => intval($r['id']),
            'name' => stmDecode($r['name']),
            'active' => intval($r['active']) ? true : false,
            'is_open' => intval($r['is_open']) ? true : false,
        );
    }

    stmOut(array(
        'status' => 'ok',
        'code' => 'ok',
        'context' => array(
            'tproject_id' => $tpid,
            'tproject_name' => stmDecode($projectRow[0]['name']),
            'tproject_prefix' => (string)$projectRow[0]['prefix'],
            'tplan_id' => $requestedPlanId,
        ),
        'plans' => $plans,
        'filters' => array('platforms' => $platforms, 'builds' => $builds),
    ));
}

// ---------------------------------------------------------------------------
// Shared plan resolution for report and detail
// ---------------------------------------------------------------------------
if ($requestedPlanId <= 0) {
    stmFail(400, 'invalid_request', 'Missing or invalid tplan_id');
}

$planRow = (array)$db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . $requestedPlanId);
if (count($planRow) === 0) {
    stmFail(404, 'tplan_not_found', 'Test plan not found');
}
$owningProjectId = intval($planRow[0]['testproject_id']);
if ($owningProjectId <= 0) {
    stmFail(404, 'tplan_not_found', 'Test plan not found');
}

if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    stmFail(404, 'tplan_not_found', 'Test plan not found');
}

if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $requestedPlanId, true)) {
    tLog('BFF suitetestermatrix: user ' . intval($userId) .
         ' has no testplan_metrics right on tproject ' . $owningProjectId .
         ' (tplan ' . $requestedPlanId . ')', 'AUDIT');
    stmFail(403, 'no_right', 'testplan_metrics right required');
}

$planName = testplan::getName($db, $requestedPlanId);
$projectName = testproject::getName($db, $owningProjectId);
if (is_null($planName) || trim((string)$planName) === '') {
    stmFail(404, 'tplan_not_found', 'Test plan not found');
}
$projectPrefix = '';
foreach ((array)$db->get_recordset(
    "SELECT prefix FROM {$tbl['testprojects']} WHERE id = " . $owningProjectId) as $r) {
    $projectPrefix = (string)$r['prefix'];
    break;
}

$platformName = array();
$platformMeta = array();
foreach ((array)$db->get_recordset(
    "SELECT id, name FROM {$tbl['platforms']} WHERE testproject_id = " . $owningProjectId .
    " ORDER BY name, id") as $r) {
    $pid = intval($r['id']);
    $platformName[$pid] = stmDecode($r['name']);
    $platformMeta[$pid] = array('id' => $pid, 'name' => stmDecode($r['name']));
}
if ($platformFilterId > 0 && !isset($platformName[$platformFilterId])) {
    stmFail(400, 'invalid_request', 'platform_id does not belong to this test project');
}

$allPlatformIds = stmPlanPlatformIds($db, $tbl, $requestedPlanId, $platformName);
$allPlatforms = array();
foreach ($allPlatformIds as $pid) {
    $allPlatforms[] = $platformMeta[$pid];
}

$buildMeta = array();
foreach ((array)$db->get_recordset(
    "SELECT b.id, b.name, b.active, b.is_open FROM {$tbl['builds']} b " .
    "WHERE b.testproject_id = " . $owningProjectId . " ORDER BY b.name, b.id") as $r) {
    $buildMeta[intval($r['id'])] = array(
        'id' => intval($r['id']),
        'name' => stmDecode($r['name']),
        'active' => intval($r['active']) ? true : false,
        'is_open' => intval($r['is_open']) ? true : false,
    );
}
if ($buildFilterId > 0 && !isset($buildMeta[$buildFilterId])) {
    stmFail(400, 'invalid_request', 'build_id does not belong to this test project');
}

// ---------------------------------------------------------------------------
// The links (plan assignments) + suite resolution
// ---------------------------------------------------------------------------
$assignSql =
    "SELECT tpt.id AS link_id, tpt.tcversion_id AS tcversion_id, " .
    "tpt.platform_id AS assign_platform, tc.tc_external_id AS external_id, " .
    "tcvnh.parent_id AS tcase_id, tcase.parent_id AS suite_id, " .
    "tcase.name AS tcase_name " .
    "FROM {$tbl['testplan_tcversions']} tpt " .
    "JOIN {$tbl['tcversions']} tc ON tc.id = tpt.tcversion_id " .
    "JOIN {$tbl['nodes_hierarchy']} tcvnh ON tcvnh.id = tc.id AND tcvnh.node_type_id = 4 " .
    "JOIN {$tbl['nodes_hierarchy']} tcase ON tcase.id = tcvnh.parent_id " .
    "WHERE tpt.testplan_id = " . $requestedPlanId;
$links = array();   // link_id => link
$suiteIds = array();
foreach ((array)$db->get_recordset($assignSql) as $r) {
    $lid = intval($r['link_id']);
    $sid = intval($r['suite_id']);
    if ($lid <= 0 || $sid <= 0) {
        continue;
    }
    $links[$lid] = array(
        'id' => $lid,
        'tcversion_id' => intval($r['tcversion_id']),
        'platform_id' => intval($r['assign_platform']),
        'external_id' => intval($r['external_id']),
        'tcase_id' => intval($r['tcase_id']),
        'tcase_name' => stmDecode($r['tcase_name']),
        'suite_id' => $sid,
    );
    $suiteIds[$sid] = true;
}

// Only links applicable to the platform filter (platform 0 applies to all).
$applicable = array();
foreach ($links as $lid => $link) {
    if ($platformFilterId > 0 && $link['platform_id'] > 0
        && $link['platform_id'] !== $platformFilterId) {
        continue;
    }
    $applicable[$lid] = $link;
}

// --- active tester assignments: link_id => user_id => true ----------------
$assignmentSql =
    "SELECT ua.feature_id AS feature_id, ua.user_id AS user_id " .
    "FROM {$tbl['user_assignments']} ua " .
    "JOIN {$tbl['testplan_tcversions']} tpt ON tpt.id = ua.feature_id " .
    "WHERE ua.type = 1 AND COALESCE(ua.status, 1) NOT IN (2, 3) AND ua.user_id > 0 " .
    "AND tpt.testplan_id = " . $requestedPlanId;
$ownership = array();
$testerIds = array();
foreach ((array)$db->get_recordset($assignmentSql) as $r) {
    $fid = intval($r['feature_id']);
    $uid = intval($r['user_id']);
    if (!isset($links[$fid])) {
        continue;
    }
    $ownership[$fid][$uid] = true;
    $testerIds[$uid] = true;
}

$testerNames = array();
if (count($testerIds) > 0) {
    $ids = implode(',', array_map('intval', array_keys($testerIds)));
    foreach ((array)$db->get_recordset(
        "SELECT id, login, first, last FROM {$tbl['users']} WHERE id IN ({$ids})") as $r) {
        $full = trim(stmDecode($r['first']) . ' ' . stmDecode($r['last']));
        $testerNames[intval($r['id'])] =
            $full !== '' ? $full : stmDecode($r['login']);
    }
}
foreach (array_keys($testerIds) as $uid) {
    if (!isset($testerNames[$uid])) {
        $testerNames[$uid] = '#' . $uid;
    }
}

// --- resolve suite names + paths (walk type-2 ancestors) -----------------
$suiteIds = array_map('intval', array_keys($suiteIds));
$suiteNames = array();
$suitePaths = array();
if (count($suiteIds) > 0) {
    $nodes = array();
    foreach ((array)$db->get_recordset(
        "SELECT id, name, parent_id, node_type_id FROM {$tbl['nodes_hierarchy']} " .
        "WHERE id IN (" . implode(',', $suiteIds) . ")") as $r) {
        $nodes[intval($r['id'])] = $r;
    }
    $pending = array();
    foreach ($suiteIds as $sid) {
        if (isset($nodes[$sid])) {
            $pending[intval($nodes[$sid]['parent_id'])] = true;
        }
    }
    $fetched = array();
    while (count($pending) > 0) {
        $batch = array();
        foreach (array_keys($pending) as $nid) {
            if ($nid > 0 && !isset($nodes[$nid]) && !isset($fetched[$nid])) {
                $batch[] = intval($nid);
            }
        }
        $pending = array();
        if (count($batch) === 0) {
            break;
        }
        foreach ((array)$db->get_recordset(
            "SELECT id, name, parent_id, node_type_id FROM {$tbl['nodes_hierarchy']} " .
            "WHERE id IN (" . implode(',', $batch) . ")") as $r) {
            $nid = intval($r['id']);
            $nodes[$nid] = $r;
            $fetched[$nid] = true;
            if (intval($r['node_type_id']) === 2) {
                $pending[intval($r['parent_id'])] = true;
            }
        }
    }
    foreach ($suiteIds as $sid) {
        $name = isset($nodes[$sid]) ? stmDecode($nodes[$sid]['name']) : ('#' . $sid);
        $suiteNames[$sid] = $name;
        $pathParts = array($name);
        $cursor = isset($nodes[$sid]) ? intval($nodes[$sid]['parent_id']) : 0;
        $guard = 0;
        while ($cursor > 0 && isset($nodes[$cursor]) && $guard < 64
               && intval($nodes[$cursor]['node_type_id']) === 2) {
            $pathParts[] = stmDecode($nodes[$cursor]['name']);
            $cursor = intval($nodes[$cursor]['parent_id']);
            $guard++;
        }
        $suitePaths[$sid] = implode(' / ', array_reverse($pathParts));
    }
}

// ---------------------------------------------------------------------------
// detail: the links behind one matrix cell
// ---------------------------------------------------------------------------
if ($action === 'detail') {
    $suiteId = stmPositiveInt($_GET['suite_id'] ?? null);
    $testerId = (isset($_GET['user_id']) && preg_match('/^[0-9]+$/', trim((string)$_GET['user_id'])))
        ? intval($_GET['user_id']) : -1;
    if ($suiteId <= 0 || $testerId < 0) {
        stmFail(400, 'invalid_request', 'suite_id and user_id are required');
    }
    if (!isset($suiteNames[$suiteId])) {
        stmFail(404, 'suite_not_found', 'Test suite is not part of this plan');
    }
    if ($testerId > 0 && !isset($testerNames[$testerId])) {
        // A tester with no active assignment in this plan is simply empty.
        $testerNames[$testerId] = '#' . $testerId;
    }
    $statuses = stmLatestStatuses($db, $tbl, $requestedPlanId, $buildFilterId);
    $rows = array();
    foreach ($applicable as $lid => $link) {
        if ($link['suite_id'] !== $suiteId) {
            continue;
        }
        $owners = isset($ownership[$lid]) ? $ownership[$lid] : array();
        if ($testerId === 0) {
            if (count($owners) > 0) {
                continue; // not unassigned
            }
        } else if (!isset($owners[$testerId])) {
            continue;
        }
        $status = stmStatusFor($statuses, $link['platform_id'], $platformFilterId,
                               $link['tcversion_id']);
        $ownerNames = array();
        foreach (array_keys($owners) as $ouid) {
            $ownerNames[] = isset($testerNames[$ouid]) ? $testerNames[$ouid] : ('#' . $ouid);
        }
        $rows[] = array(
            'link_id' => $lid,
            'tcversion_id' => $link['tcversion_id'],
            'tcase_id' => $link['tcase_id'],
            'tcase_name' => $link['tcase_name'],
            'external_id' => $link['external_id'],
            'external' => ($projectPrefix !== '' && $link['external_id'] > 0)
                ? $projectPrefix . '-' . $link['external_id']
                : (string)$link['external_id'],
            'platform_id' => $link['platform_id'],
            'platform' => ($link['platform_id'] > 0 && isset($platformMeta[$link['platform_id']]))
                ? $platformMeta[$link['platform_id']]['name'] : '',
            'status' => $status,
            'testers' => $ownerNames,
        );
    }
    usort($rows, function ($a, $b) {
        $c = strcasecmp($a['tcase_name'], $b['tcase_name']);
        return $c !== 0 ? $c : intval($a['link_id']) - intval($b['link_id']);
    });
    stmOut(array(
        'status' => 'ok', 'code' => 'ok',
        'context' => array(
            'tproject_id' => $owningProjectId,
            'tproject_name' => stmDecode($projectName),
            'tplan_id' => $requestedPlanId,
            'tplan_name' => stmDecode($planName),
        ),
        'suite' => array('id' => $suiteId, 'name' => $suiteNames[$suiteId],
                         'path' => $suitePaths[$suiteId]),
        'tester' => array('id' => $testerId,
                          'name' => ($testerId === 0)
                              ? '__UNASSIGNED__'
                              : (isset($testerNames[$testerId]) ? $testerNames[$testerId] : '#'.$testerId),
                          'unassigned' => ($testerId === 0)),
        'rows' => $rows,
        'count' => count($rows),
    ));
}

// ---------------------------------------------------------------------------
// report: the suite x tester execution matrix
// ---------------------------------------------------------------------------
if (count($applicable) === 0) {
    // No assignments at all in scope - still return a valid empty report.
    $rowsOut = array();
    $testersOut = array();
    $summary = stmFinish(stmEmptyCounts());
    $summary['suites'] = 0;
    $summary['testers'] = 0;
    $summary['distinct_cases'] = 0;
    $summary['unassigned_links'] = 0;
    $summary['verdict'] = 'no_data';
    stmOut(array(
        'status' => 'ok', 'code' => 'ok',
        'context' => array(
            'tproject_id' => $owningProjectId,
            'tproject_name' => stmDecode($projectName),
            'tplan_id' => $requestedPlanId,
            'tplan_name' => stmDecode($planName),
            'platform_id' => $platformFilterId,
            'platform_name' => ($platformFilterId > 0 && isset($platformMeta[$platformFilterId]))
                ? $platformMeta[$platformFilterId]['name'] : null,
            'build_id' => $buildFilterId,
            'build' => ($buildFilterId > 0) ? $buildMeta[$buildFilterId] : null,
        ),
        'filters' => array('platforms' => $allPlatforms,
                           'builds' => array_values($buildMeta)),
        'summary' => $summary,
        'suites' => $rowsOut,
        'testers' => $testersOut,
        'platforms' => $allPlatforms,
        'cells' => array(),
    ));
}

$statuses = stmLatestStatuses($db, $tbl, $requestedPlanId, $buildFilterId);

// tester columns: named testers + explicit unassigned bucket.
$testerRows = array();
foreach ($testerNames as $uid => $name) {
    $testerRows[] = array('id' => intval($uid), 'name' => $name, 'unassigned' => false);
}
$testerRows[] = array('id' => 0, 'name' => '__UNASSIGNED__', 'unassigned' => true);
usort($testerRows, function ($a, $b) {
    if ($a['unassigned'] !== $b['unassigned']) {
        return $a['unassigned'] ? 1 : -1;
    }
    $c = strcasecmp($a['name'], $b['name']);
    return $c !== 0 ? $c : intval($a['id']) - intval($b['id']);
});

// Group applicable links per suite.
$suiteLinks = array();
$distinctCases = array();
$unassignedLinks = 0;
foreach ($applicable as $lid => $link) {
    $suiteLinks[$link['suite_id']][$lid] = $link;
    $distinctCases[$link['tcase_id']] = true;
    if (!isset($ownership[$lid]) || count($ownership[$lid]) === 0) {
        $unassignedLinks++;
    }
}

// Only suites with applicable links.
$suiteIds = array_values(array_filter($suiteIds, function ($sid) use ($suiteLinks) {
    return isset($suiteLinks[$sid]) && count($suiteLinks[$sid]) > 0;
}));
usort($suiteIds, function ($a, $b) use ($suitePaths) {
    $c = strcasecmp($suitePaths[$a] ?? '', $suitePaths[$b] ?? '');
    if ($c !== 0) {
        return $c;
    }
    return intval($a) - intval($b);
});

$cells = array();
$suiteTotals = array();
$testerTotals = array();
foreach ($testerRows as $tr) {
    $testerTotals[$tr['id']] = stmEmptyCounts();
}
$overall = stmEmptyCounts();

foreach ($suiteIds as $sid) {
    $suiteTotals[$sid] = stmEmptyCounts();
    // Row total over the UNION of the suite's links (multi-tester safe).
    foreach ($suiteLinks[$sid] as $lid => $link) {
        $suiteTotals[$sid]['assigned']++;
        $status = stmStatusFor($statuses, $link['platform_id'], $platformFilterId,
                               $link['tcversion_id']);
        if ($status !== 'not_run') {
            $suiteTotals[$sid]['executed']++;
            if (isset($suiteTotals[$sid][$status])) {
                $suiteTotals[$sid][$status]++;
            }
        } else {
            $suiteTotals[$sid]['not_run']++;
        }
    }
    stmAccumulate($overall, $suiteTotals[$sid]);

    foreach ($testerRows as $tr) {
        $counts = stmEmptyCounts();
        foreach ($suiteLinks[$sid] as $lid => $link) {
            $owners = isset($ownership[$lid]) ? $ownership[$lid] : array();
            if ($tr['unassigned']) {
                $mine = (count($owners) === 0);
            } else {
                $mine = isset($owners[$tr['id']]);
            }
            if (!$mine) {
                continue;
            }
            $counts['assigned']++;
            $status = stmStatusFor($statuses, $link['platform_id'], $platformFilterId,
                                   $link['tcversion_id']);
            if ($status !== 'not_run') {
                $counts['executed']++;
                if (isset($counts[$status])) {
                    $counts[$status]++;
                }
            } else {
                $counts['not_run']++;
            }
        }
        $counts = stmFinish($counts);
        $counts['suite_id'] = $sid;
        $counts['user_id'] = $tr['id'];
        $cells[] = $counts;
        stmAccumulate($testerTotals[$tr['id']], $counts);
    }
}

$suitesOut = array();
foreach ($suiteIds as $sid) {
    $row = stmFinish($suiteTotals[$sid]);
    $row['id'] = $sid;
    $row['name'] = $suiteNames[$sid];
    $row['path'] = $suitePaths[$sid];
    $row['verdict'] = stmVerdictOf($row);
    $suitesOut[] = $row;
}
$testersOut = array();
foreach ($testerRows as $tr) {
    $row = stmFinish($testerTotals[$tr['id']]);
    $row['id'] = $tr['id'];
    $row['name'] = $tr['name'];
    $row['unassigned'] = $tr['unassigned'];
    $row['verdict'] = stmVerdictOf($row);
    $testersOut[] = $row;
}

$summary = stmFinish($overall);
$summary['suites'] = count($suiteIds);
$summary['testers'] = count($testerRows) - 1;
$summary['distinct_cases'] = count($distinctCases);
$summary['unassigned_links'] = $unassignedLinks;
$summary['verdict'] = stmVerdictOf($summary);

function stmVerdictOf($row)
{
    if (!is_array($row) || intval($row['assigned'] ?? 0) === 0) {
        return 'no_data';
    }
    if (intval($row['executed'] ?? 0) === 0) {
        return 'not_started';
    }
    if (intval($row['not_run'] ?? 0) === 0) {
        return 'complete';
    }
    return 'in_progress';
}

stmOut(array(
    'status' => 'ok',
    'code' => 'ok',
    'context' => array(
        'tproject_id' => $owningProjectId,
        'tproject_name' => stmDecode($projectName),
        'tplan_id' => $requestedPlanId,
        'tplan_name' => stmDecode($planName),
        'platform_id' => $platformFilterId,
        'platform_name' => ($platformFilterId > 0 && isset($platformMeta[$platformFilterId]))
            ? $platformMeta[$platformFilterId]['name'] : null,
        'build_id' => $buildFilterId,
        'build' => ($buildFilterId > 0) ? $buildMeta[$buildFilterId] : null,
    ),
    'filters' => array(
        'platforms' => $allPlatforms,
        'builds' => array_values($buildMeta),
    ),
    'summary' => $summary,
    'suites' => $suitesOut,
    'testers' => $testersOut,
    'platforms' => $allPlatforms,
    'cells' => $cells,
));
