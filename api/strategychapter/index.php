<?php
/**
 * Authored Test Strategy chapter BFF API
 * URL: /api/strategychapter/
 * Plain PHP, no framework, no compilation.
 *
 * Backs the project-specific text area of a single Test Strategy chapter
 * (chapters 1, 2, 3, 4, 5, 6, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 20, 21, 22, 23, 24, 25, 26,
 * 27 and 28 - intro, objectives, scope, approach, environments, testLevels,
 * testTypes, roles, tools, communication, deliverables, metrics, risks, defects,
 * changeConfig, training, release, bugStructure, bugLifecycle, performance, security, usability, accessibility,
 * compatibility, reliability, maintainability; issues #2104, #2106, #2107,
 * #2108, #2109, #2110, #2111, #2112, #2113, #2114, #2115, #2116, #2117, #2118, #2119, #2120, #2121,
 * #2122, #2123, #2124, #2125, #2126, #2127, #2128, #2129, #2130).
 * 1.9.20 shipped only static, translated chapter pages;
 * teams could not record the text their project actually applies. Text is
 * stored per test project and chapter code and aggregated by api/strategyreport
 * into the generated report / PDF.
 *
 * Routes (session based, JSON I/O):
 *   GET  ?action=init&tproject_id=N&chapter=intro|objectives|scope|approach|environments|testLevels|testTypes|roles|tools|communication|deliverables|metrics|risks|defects|changeConfig|training|release|bugStructure|bugLifecycle|performance|security|usability|accessibility|compatibility|reliability|maintainability
 *        -> { status, context, chapter }
 *   GET  ?action=list&tproject_id=N
 *        -> { status, context, chapters }
 *   POST ?action=save { tproject_id, chapter, text }
 *        -> { status, chapter, updated }
 *
 * Rights model (checked on the ADDRESSED project BEFORE it is resolved, the
 * #1697 lesson: no existence oracle):
 *   - reads require mgt_view_tc OR mgt_modify_tc on the project
 *   - writes require mgt_modify_tc on the project
 *   - unauthenticated -> 401; unknown action -> 400; wrong verb -> 405;
 *     unknown project -> 404; bad chapter code -> 400
 *
 * Writes emit an AUDIT event (STRATEGY_CHAPTER_SAVE) for the Event Viewer.
 * The table is created lazily (CREATE TABLE IF NOT EXISTS) so a freshly
 * imported database works unchanged; the DDL is also in the installer schema.
 */
require_once(__DIR__ . '/../../config.inc.php');
require_once('common.php');

doSessionStart();

require_once(__DIR__ . '/../_guard.php');
bffSameOriginGuard();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$db = null;
doDBConnect($db);

// Failed queries throw under X-Requested-With; keep the JSON contract intact.
set_exception_handler(function ($e) {
    error_log('api/strategychapter: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(array('status' => 'error', 'code' => 'server_error',
        'message' => 'Internal error'));
    exit;
});

bffEnforceSession($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || $userId <= 0) {
    http_response_code(401);
    echo json_encode(array('status' => 'error', 'code' => 'not_authenticated',
        'message' => 'Not authenticated'));
    exit;
}

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    http_response_code(401);
    echo json_encode(array('status' => 'error', 'code' => 'user_not_found',
        'message' => 'User not found'));
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = isset($_REQUEST['action']) ? trim((string)$_REQUEST['action']) : '';

/** Chapter codes this API is allowed to store. */
function schapterCodes() {
    return array('intro', 'objectives', 'scope', 'approach', 'environments', 'testLevels', 'testTypes', 'roles', 'tools', 'communication', 'deliverables', 'metrics', 'risks', 'defects', 'changeConfig', 'training', 'release', 'bugStructure', 'bugLifecycle', 'performance', 'security', 'usability', 'accessibility', 'compatibility', 'reliability', 'maintainability');
}

/** Table name handling (respects the optional DB_TABLE_PREFIX). */
function schapterTable() {
    $t = tlObjectWithDB::getDBTables(array('testproject_strategy_chapters'));
    return $t['testproject_strategy_chapters'];
}

/** Idempotent lazy schema migration so a freshly imported DB works unchanged. */
function schapterEnsureSchema($db) {
    $t = schapterTable();
    $db->exec_query(
        "CREATE TABLE IF NOT EXISTS {$t} (" .
        " id INT UNSIGNED NOT NULL AUTO_INCREMENT," .
        " testproject_id INT UNSIGNED NOT NULL DEFAULT 0," .
        " chapter_code VARCHAR(64) NOT NULL DEFAULT ''," .
        " text TEXT NULL," .
        " author_id INT UNSIGNED NULL," .
        " creation_ts TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP," .
        " update_ts DATETIME NULL," .
        " PRIMARY KEY (id)," .
        " UNIQUE KEY uq_schapter_project_code (testproject_id, chapter_code)," .
        " KEY idx_schapter_project (testproject_id)" .
        " ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    return $t;
}

/** Read the JSON request body (POST routes). */
function schapterBody() {
    static $cached = null;
    if ($cached === null) {
        $cached = json_decode(file_get_contents('php://input'), true);
        if (!is_array($cached)) { $cached = array(); }
    }
    return $cached;
}

/** Trim + length-cap a scalar payload/get field. */
function schapterField($input, $key, $maxLen, $default = '') {
    $v = $input[$key] ?? $default;
    $v = is_scalar($v) ? trim((string)$v) : '';
    return mb_substr($v, 0, $maxLen);
}

/** Strict positive int from GET/body, 0 when absent/invalid/non-scalar. */
function schapterInt($input, $key) {
    $v = $input[$key] ?? 0;
    return is_scalar($v) ? intval($v) : 0;
}

/** Resolve the addressed test project: GET param wins, body, then session. */
function schapterResolveTproject() {
    $tpid = schapterInt($_GET, 'tproject_id');
    if ($tpid <= 0) { $tpid = schapterInt(schapterBody(), 'tproject_id'); }
    if ($tpid <= 0) { $tpid = intval($_SESSION['testprojectID'] ?? 0); }
    return $tpid;
}

/** Resolve the addressed chapter code: GET param wins, then body. */
function schapterResolveCode() {
    $code = schapterField($_GET, 'chapter', 64);
    if ($code === '') { $code = schapterField(schapterBody(), 'chapter', 64); }
    return $code;
}

/** Whether the user may read chapter text of a project. */
function schapterCanView($user, $db, $tpid) {
    foreach (array('mgt_view_tc', 'mgt_modify_tc') as $r) {
        if ($user->hasRight($db, $r, $tpid) === 'yes') { return true; }
    }
    return false;
}

/** Whether the user may write chapter text of a project. */
function schapterCanModify($user, $db, $tpid) {
    return ($user->hasRight($db, 'mgt_modify_tc', $tpid) === 'yes');
}

/** Project display name + prefix, or null when the project does not exist. */
function schapterProjectInfo($db, $tpid) {
    $tbl = tlObjectWithDB::getDBTables(array('testprojects', 'nodes_hierarchy'));
    $tp = $tbl['testprojects'];
    $nh = $tbl['nodes_hierarchy'];
    $row = $db->fetchFirstRow(
        "SELECT p.prefix AS prefix, nh.name AS name " .
        " FROM {$tp} p JOIN {$nh} nh ON nh.id = p.id " .
        " WHERE p.id = " . intval($tpid) . " AND nh.node_type_id = 1");
    return (is_array($row) && $row) ? $row : null;
}

/** Login of a user id, resolved once per request. */
function schapterLogin($db, $uid) {
    static $cache = array();
    $uid = intval($uid);
    if ($uid <= 0) { return ''; }
    if (!array_key_exists($uid, $cache)) {
        $ut = tlObjectWithDB::getDBTables(array('users'))['users'];
        $row = $db->fetchFirstRow("SELECT login FROM {$ut} WHERE id = " . $uid);
        $cache[$uid] = (is_array($row) && $row) ? (string)$row['login'] : '';
    }
    return $cache[$uid];
}

/** Fetch one chapter row of a project, or null. */
function schapterFetch($db, $t, $tpid, $code) {
    $row = $db->fetchFirstRow(
        "SELECT * FROM {$t} WHERE testproject_id = " . intval($tpid) .
        " AND chapter_code = '" . $db->prepare_string($code) . "'");
    return (is_array($row) && $row) ? $row : null;
}

/** Map a row (or no row) to the chapter payload. */
function schapterPayload($db, $row, $code) {
    return array(
        'code' => (string)$code,
        'text' => $row ? (string)($row['text'] ?? '') : '',
        'author' => $row ? schapterLogin($db, $row['author_id'] ?? 0) : '',
        'creation_ts' => $row ? (string)($row['creation_ts'] ?? '') : '',
        'update_ts' => $row ? (string)($row['update_ts'] ?? '') : '',
    );
}

$tpid = schapterResolveTproject();

// Verb gate BEFORE the project/rights checks, so an unsupported verb always
// answers 405 without touching the schema.
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    echo json_encode(array('status' => 'error', 'code' => 'wrong_method',
        'message' => 'Method not allowed'));
    exit;
}

if ($tpid <= 0) {
    http_response_code(400);
    echo json_encode(array('status' => 'error', 'code' => 'no_testproject',
        'message' => 'No test project selected'));
    exit;
}

$isWrite = ($method === 'POST');
if ($isWrite) {
    if (!schapterCanModify($user, $db, $tpid)) {
        http_response_code(403);
        echo json_encode(array('status' => 'error', 'code' => 'no_right',
            'message' => 'No permission to modify test strategy chapters'));
        exit;
    }
} else {
    if (!schapterCanView($user, $db, $tpid)) {
        http_response_code(403);
        echo json_encode(array('status' => 'error', 'code' => 'no_right',
            'message' => 'No permission to view test strategy chapters'));
        exit;
    }
}

if ($action === '') { $action = $isWrite ? 'save' : 'init'; }

$info = schapterProjectInfo($db, $tpid);
if ($info === null) {
    http_response_code(404);
    echo json_encode(array('status' => 'error', 'code' => 'tproject_not_found',
        'message' => 'Test project not found'));
    exit;
}

// Only now that verb, project and rights are settled, ensure the lazy schema.
$t = schapterEnsureSchema($db);
$context = array(
    'tproject_id' => intval($tpid),
    'tproject_name' => (string)$info['name'],
    'tproject_prefix' => (string)$info['prefix'],
    'can_view' => true,
    'can_modify' => schapterCanModify($user, $db, $tpid),
);

if (!$isWrite && ($action === 'init' || $action === 'list')) {
    $code = schapterResolveCode();
    if ($action === 'list') {
        $rows = (array)$db->get_recordset(
            "SELECT * FROM {$t} WHERE testproject_id = " . intval($tpid) .
            " ORDER BY chapter_code ASC");
        $chapters = array();
        foreach ($rows as $row) {
            $chapters[] = schapterPayload($db, $row, $row['chapter_code']);
        }
        echo json_encode(array('status' => 'ok', 'context' => $context,
            'chapters' => $chapters));
        exit;
    }
    if (!in_array($code, schapterCodes(), true)) {
        http_response_code(400);
        echo json_encode(array('status' => 'error', 'code' => 'bad_chapter',
            'message' => 'Unknown strategy chapter'));
        exit;
    }
    echo json_encode(array('status' => 'ok', 'context' => $context,
        'chapter' => schapterPayload($db, schapterFetch($db, $t, $tpid, $code), $code)));
    exit;
}

if (!$isWrite) {
    http_response_code(400);
    echo json_encode(array('status' => 'error', 'code' => 'unknown_action',
        'message' => 'Unknown action'));
    exit;
}

if ($action === 'save') {
    $body = schapterBody();
    $code = schapterField($body, 'chapter', 64);
    if (!in_array($code, schapterCodes(), true)) {
        http_response_code(400);
        echo json_encode(array('status' => 'error', 'code' => 'bad_chapter',
            'message' => 'Unknown strategy chapter'));
        exit;
    }
    // Keep authored text verbatim (newlines matter) but cap it like other BFFs.
    $text = isset($body['text']) && is_scalar($body['text'])
        ? mb_substr((string)$body['text'], 0, 20000) : '';
    try {
        // Atomic upsert: two tabs saving the same chapter cannot race into a
        // duplicate-key error (the unique key is (testproject_id, chapter_code)).
        $db->exec_query(
            "INSERT INTO {$t} (testproject_id, chapter_code, text, author_id, update_ts)" .
            " VALUES (" . intval($tpid) . ", '" . $db->prepare_string($code) . "', '" .
            $db->prepare_string($text) . "', " . intval($userId) . ", NOW())" .
            " ON DUPLICATE KEY UPDATE text = VALUES(text), author_id = VALUES(author_id)," .
            " update_ts = VALUES(update_ts)");
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(array('status' => 'error', 'code' => 'save_failed',
            'message' => 'Could not save test strategy chapter'));
        exit;
    }

    $event = new stdClass();
    $event->message = 'Test strategy chapter saved: ' . $code .
        ' (project ' . intval($tpid) . ')';
    $event->logLevel = 'AUDIT';
    $event->source = 'GUI';
    $event->objectID = $tpid;
    $event->objectType = 'testprojects';
    $event->code = 'STRATEGY_CHAPTER_SAVE';
    logEvent($event);

    $fresh = schapterFetch($db, $t, $tpid, $code);
    echo json_encode(array('status' => 'ok', 'chapter' => $code,
        'updated' => (string)($fresh['update_ts'] ?? ''), 'message' => 'Saved'));
    exit;
}

http_response_code(400);
echo json_encode(array('status' => 'error', 'code' => 'unknown_action',
    'message' => 'Unknown action'));
