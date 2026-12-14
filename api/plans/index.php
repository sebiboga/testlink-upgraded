<?php
/**
 * Test Plans BFF API
 * URL: /api/plans/
 * Plain PHP, no framework, no compilation
 *
 * Mirrors lib/plan/planView.php + the planView-related do_actions of
 * lib/plan/planEdit.php (TestLink 1.9.20 behavior).
 *
 * Rights split (same as the legacy screens):
 *   view   -> mgt_testplan_create (legacy planView.php checkRights())
 *   manage -> mgt_testplan_create (activate/inactivate/delete)
 *   per-row assign roles link -> testplan_user_role_assignment evaluated
 *   exactly like planView.php: tplan role > tproject role > global role.
 *
 * Create/Edit/Export/Import/AssignRoles/Execute stay links to their own
 * legacy controllers (separate screens in 1.9.20 too), the URLs are served
 * by this API so the front end never hardcodes them.
 */

require_once(__DIR__ . '/../../config.inc.php');
require_once('common.php');
require_once('date_api.php');

doSessionStart();

require_once(__DIR__ . '/../_guard.php');
bffSameOriginGuard();


header('Content-Type: application/json');

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || $userId <= 0) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Not authenticated']);
    exit;
}

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'User not found']);
    exit;
}

$path = $_SERVER['PATH_INFO'] ?? parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = preg_replace('#^/api/plans(/index\.php)?#', '', $path);
$path = '/' . trim($path, '/');
$method = $_SERVER['REQUEST_METHOD'];
$segments = array_values(array_filter(explode('/', $path)));

function out($data) { echo json_encode($data); exit; }
function getParam($key, $default = null) { return $_GET[$key] ?? $default; }
function getBody() { return json_decode(file_get_contents('php://input'), true) ?? []; }

function needTprojectId() {
    $id = intval($_GET['tproject_id'] ?? ($_POST['tproject_id'] ?? 0));
    if ($id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test project id']);
    }
    return $id;
}

// Legacy planView.php checkRights(): only mgt_testplan_create holders reach
// the screen at all; every mutation lives behind it as well.
function canManage($user, $db, $tproject_id) {
    return $user->hasRight($db, 'mgt_testplan_create', $tproject_id);
}

/**
 * Same per-plan role resolution as planView.php lines ~106-130:
 * explicit test plan role wins, then test project role, then global role.
 */
function rowAssignRolesRight($user, $db, $tproject_id, $hasRole) {
    $roleObj = null;
    if ($hasRole > 0 && !is_null($user->tplanRoles) &&
        isset($user->tplanRoles[$hasRole])) {
        $roleObj = $user->tplanRoles[$hasRole];
    } else if (!is_null($user->tprojectRoles) &&
               isset($user->tprojectRoles[$tproject_id])) {
        $roleObj = $user->tprojectRoles[$tproject_id];
    }
    if (is_null($roleObj)) {
        $roleObj = $user->globalRole;
    }
    return (bool)$roleObj->hasRight('testplan_user_role_assignment');
}

/**
 * Action URL builder - mirrors testplan::getViewActions() for the sub screens
 * (planEdit/planExport/planImport/usersAssign/frmWorkArea).
 * URLs are root-absolute: the HTML screen lives under /gui/templates/plans/
 * so relative paths would resolve against the wrong directory.
 *
 * Refs #1882: managerURL/createAction/editAction now target the modernized
 * full-screen Test Plan Create/Edit page (api/planedit BFF, enforces
 * mgt_testplan_create). actionUrl() only appends the id when the base ends
 * with '=', hence the trailing '=' on editAction.
 */
function viewActions($tproject_id, $tplan_id = 0) {
    $ent = "tproject_id=" . intval($tproject_id) . "&tplan_id=" . intval($tplan_id);
    $entProj = "tproject_id=" . intval($tproject_id);
    $pe = '/gui/templates/plans/planEdit.html?tproject_id=' . intval($tproject_id);
    return [
        'managerURL'    => $pe,
        'createAction'  => $pe,
        'editAction'    => $pe . '&itemID=',
        'exportAction'  => '/gui/templates/plans/planExport.html?tproject_id=' .
                           intval($tproject_id) . '&tplan_id=',
        'importAction'  => '/gui/templates/plans/planImport.html?tproject_id=' .
                           intval($tproject_id) . '&tplan_id=',
        'assignRolesAction' =>
            '/gui/templates/usermanagement/usersAssignPlan.html?tproject_id=' .
            intval($tproject_id) . '&tplan_id=',
        'gotoExecuteAction' =>
            '/gui/templates/execute/execTest.html?feature=executeTest&' . $entProj . '&tplan_id=',
    ];
}

$tplanMgr = null;

// ---------------------------------------------------------------------------
// GET /?tproject_id=N - accessible plans + counts + per-row rights
// Same data set as legacy planView.php initializeGui().
// ---------------------------------------------------------------------------
if ($method === 'GET' && count($segments) === 0) {
    $tproject_id = needTprojectId();
    if (!canManage($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    // project name fallback like legacy initializeGui() (session may be empty)
    $tproject_name = trim((string)($_SESSION['testprojectName'] ?? ''));
    if ($tproject_name === '') {
        $tproject_name = testproject::getName($db, $tproject_id);
    }

    $rows = $user->getAccessibleTestPlans($db, $tproject_id, null,
        ['output' => 'mapfull', 'active' => null]);

    $drawPlatformQtyColumn = false;
    $tcaseQty = [];
    $buildQty = [];
    if (!is_null($rows) && count($rows) > 0) {
        $tplanMgr = new testplan($db);
        $tplanMgr->platform_mgr->setTestProjectID($tproject_id);
        $dummy = $tplanMgr->platform_mgr->testProjectCount();
        $drawPlatformQtyColumn =
            $dummy[$tproject_id]['platform_qty'] > 0;

        $tplanSet = array_keys($rows);
        $dummy = $tplanMgr->count_testcases($tplanSet, null,
            ['output' => 'groupByTestPlan']);
        $buildQty = $tplanMgr->get_builds($tplanSet, null, null,
            ['getCount' => true]);

        foreach ($tplanSet as $idk) {
            $tcaseQty[$idk] = isset($dummy[$idk]['qty']) ? intval($dummy[$idk]['qty']) : 0;
            $buildQty[$idk] = isset($buildQty[$idk]['build_qty']) ?
                intval($buildQty[$idk]['build_qty']) : 0;
            if ($drawPlatformQtyColumn) {
                $plat = $tplanMgr->getPlatforms($idk);
                $rows[$idk]['platform_qty'] = is_null($plat) ? 0 : count($plat);
            }
        }
    }

    // --- Custom field columns for test plans (refs #584) ---
    // Fetch CF definitions linked to testplans at design time.
    // Follows legacy planView.php:38-90 pattern + TL_TPLANVIEW_HIDECOL config.
    $cfColumns = [];
    $cfValues = [];  // plan_id => [cf_name => value]
    $cfHideNames = [];

    if (!is_null($rows) && count($rows) > 0 && isset($tplanMgr)) {
        $cfieldMgr = new cfield_mgr($db);
        // 1. Get CF definitions: all enabled CFs linked to this project
        //    for testplan node type (show_on_testplan_design or enable_on_testplan_design).
        //    Use get_linked_cfields_at_testplan_design without link_id to get defs only.
        $cfDefs = $cfieldMgr->get_linked_cfields_at_testplan_design(
            $tproject_id, cfield_mgr::ENABLED);
        if (!is_null($cfDefs) && count($cfDefs) > 0) {
            // 2. Check TL_TPLANVIEW_HIDECOL config: a special CF whose
            //    possible_values is a pipe-delimited list of CF names to hide.
            //    (Same approach as legacy planView.php lines 45-65.)
            $tpMgr = new testproject($db);
            $ppfx = $tpMgr->getTestCasePrefix($tproject_id);
            foreach (['_' . $ppfx, ''] as $suf) {
                $gopt = ['name' => 'TL_TPLANVIEW_HIDECOL' . $suf];
                $col2hideCF = $cfieldMgr->get_linked_to_testproject(
                    $tproject_id, 1, $gopt);
                if (!empty($col2hideCF)) {
                    $first = reset($col2hideCF);
                    $cfHideNames = array_flip(
                        explode('|', $first['possible_values']));
                    // Also hide the config CF itself from columns
                    $cfHideNames[$first['name']] = '';
                    break;
                }
            }

            // 3. Build visible CF column definitions (filter hidden ones)
            foreach ($cfDefs as $cfId => $cf) {
                if (!isset($cfHideNames[$cf['name']])) {
                    $cfColumns[] = [
                        'id' => intval($cfId),
                        'label' => $cf['label'],
                        'name' => $cf['name'],
                    ];
                }
            }

            // 4. Batch-fetch all CF values for all plans in one query
            if (count($cfColumns) > 0) {
                $tplanSet = array_keys($rows);
                $planList = implode(',', array_map('intval', $tplanSet));
                $cfIdList = implode(',', array_map(function ($c) {
                    return $c['id'];
                }, $cfColumns));
                $cfTbl = tlObject::getDBTables(
                    ['cfield_testplan_design_values']);
                $sql = "SELECT CFTDV.link_id AS plan_id, CF.name, CFTDV.value" .
                       " FROM {$cfTbl['cfield_testplan_design_values']} CFTDV" .
                       " JOIN custom_fields CF ON CF.id = CFTDV.field_id" .
                       " WHERE CFTDV.field_id IN ({$cfIdList})" .
                       " AND CFTDV.link_id IN ({$planList})";
                $cfRows = $db->fetchRowsIntoMap(
                    $sql, 'plan_id', 1);
                if (!is_null($cfRows)) {
                    foreach ($cfRows as $planId => $rowsByPlan) {
                        foreach ($rowsByPlan as $row) {
                            $cfValues[intval($planId)][$row['name']] =
                                $row['value'] ?? '';
                        }
                    }
                }
            }
        }
    }

    $items = [];
    if (!is_null($rows)) {
        foreach ($rows as $r) {
            $idk = intval($r['id']);
            $it = [
                'id' => $idk,
                'name' => (string)$r['name'],
                'notes' => (string)$r['notes'],
                'active' => intval($r['active']),
                'is_public' => intval($r['is_public']),
                'api_key_present' => true,
                'tcase_qty' => $tcaseQty[$idk] ?? 0,
                'build_qty' => $buildQty[$idk] ?? 0,
            ];
            if ($drawPlatformQtyColumn) {
                $it['platform_qty'] = intval($r['platform_qty'] ?? 0);
            }
            $it['rights']['assign_roles'] =
                rowAssignRolesRight($user, $db, $tproject_id,
                    intval($r['has_role'] ?? 0));

            // Attach CF values for this plan
            if (isset($cfValues[$idk])) {
                $it['cf'] = $cfValues[$idk];
            }

            $items[] = $it;
        }
    }

    out([
        'status' => 'ok',
        'items' => $items,
        'tproject' => ['id' => $tproject_id, 'name' => $tproject_name],
        'draw_platform_qty_column' => $drawPlatformQtyColumn,
        'cfields_columns' => $cfColumns,
        'actions' => viewActions($tproject_id),
        'rights' => ['canManage' => (bool)canManage($user, $db, $tproject_id)],
    ]);
}

// ---------------------------------------------------------------------------
// PUT /{id}/active - single toggle (legacy do_action=setActive|setInactive)
// body: tproject_id, active=0|1
// ---------------------------------------------------------------------------
if ($method === 'PUT' && isset($segments[0]) && ctype_digit($segments[0]) &&
    isset($segments[1]) && $segments[1] === 'active') {
    $body = getBody();
    $tproject_id = intval($body['tproject_id'] ?? 0);
    if ($tproject_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test project id']);
    }
    if (!canManage($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $id = intval($segments[0]);
    $tplanMgr = new testplan($db);

    // plan must exist and belong to the context project (legacy relies on
    // the caller passing valid ids; we verify ownership server side)
    $info = $tplanMgr->get_by_id($id);
    if (!$info || intval($info['testproject_id']) != $tproject_id) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test plan not found']);
    }

    $active = !empty($body['active']) ? 1 : 0;
    $tplanMgr->setActiveField($id, $active);
    out(['status' => 'ok', 'id' => $id, 'active' => $active]);
}

// ---------------------------------------------------------------------------
// POST /bulk-active - bulk activate/inactivate via checkboxes
// (legacy do_action=setActiveBulk|setInactiveBulk)
// body: tproject_id, ids:[...], active=0|1
// ---------------------------------------------------------------------------
if ($method === 'POST' && count($segments) === 1 && $segments[0] === 'bulk-active') {
    $body = getBody();
    $tproject_id = intval($body['tproject_id'] ?? 0);
    if ($tproject_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test project id']);
    }
    if (!canManage($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $ids = array_values(array_filter(array_map('intval',
        (array)($body['ids'] ?? [])), function ($v) { return $v > 0; }));
    if (count($ids) == 0) {
        http_response_code(422);
        out(['status' => 'error', 'message' => 'No test plan selected',
             'error_code' => 'NO_SELECTION']);
    }

    $active = !empty($body['active']) ? 1 : 0;
    $tplanMgr = new testplan($db);

    // keep only plans that really live inside the context project
    // (testplan::get_by_id() 2nd arg is an options array - passing
    // tproject_id there is silently ignored, so compare explicitly)
    $owned = [];
    foreach ($ids as $id) {
        $info = $tplanMgr->get_by_id($id);
        if ($info && intval($info['testproject_id']) == $tproject_id) {
            $owned[] = $id;
        }
    }
    if (count($owned) == 0) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test plan not found']);
    }

    $tplanMgr->setActiveField($owned, $active);
    out(['status' => 'ok', 'updated' => count($owned), 'active' => $active]);
}

// ---------------------------------------------------------------------------
// DELETE /{id}?tproject_id=N - delete test plan (legacy do_action=do_delete)
// testplan::delete() cascades builds/executions/links/cfields attachments...
// Audit event identical to planEdit.php.
// ---------------------------------------------------------------------------
if ($method === 'DELETE' && isset($segments[0]) && ctype_digit($segments[0]) &&
    !isset($segments[1])) {
    $tproject_id = needTprojectId();
    if (!canManage($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $id = intval($segments[0]);
    $tplanMgr = new testplan($db);
    $tplanInfo = $tplanMgr->get_by_id($id);
    if (!$tplanInfo || intval($tplanInfo['testproject_id']) != $tproject_id) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test plan not found']);
    }

    $tplanMgr->delete($id);
    logAuditEvent(TLS("audit_testplan_deleted",
        testproject::getName($db, $tproject_id), $tplanInfo['name']),
        "DELETE", $id, "testplan");

    out(['status' => 'ok']);
}

// ===========================================================================
// POST / — Create test plan (legacy do_action=do_create in planEdit.php)
// body: { tproject_id, name, notes?, active?, is_public? }
// Right gate: mgt_testplan_create (same as planEdit.php init_args()).
// ===========================================================================
if ($method === 'POST' && count($segments) === 0) {
    $body = getBody();
    $tproject_id = intval($body['tproject_id'] ?? 0);
    if ($tproject_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test project id']);
    }
    if (!canManage($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $name = trim((string)($body['name'] ?? ''));
    if ($name === '') {
        http_response_code(422);
        out(['status' => 'error', 'message' => 'Test plan name is required',
             'error_code' => 'NAME_REQUIRED']);
    }

    $tprojectMgr = new testproject($db);
    if ($tprojectMgr->check_tplan_name_existence($tproject_id, $name)) {
        http_response_code(422);
        out(['status' => 'error',
             'message' => 'A test plan with this name already exists',
             'error_code' => 'DUPLICATE_NAME']);
    }

    $notes   = (string)($body['notes'] ?? '');
    $active  = !empty($body['active']) ? 1 : 0;
    $isPublic = !empty($body['is_public']) ? 1 : 0;

    $tplanMgr = new testplan($db);

    // Refs #1117: validate the copy source BEFORE creating anything, so an
    // invalid/foreign source id cannot leave an orphan (empty) plan + audit
    // row behind when the request is rejected.
    $copyFrom = intval($body['copy_from_tplan_id'] ?? 0);
    if ($copyFrom > 0) {
        $source = $tplanMgr->get_by_id($copyFrom);
        if (empty($source)) {
            http_response_code(404);
            out(['status' => 'error', 'message' => 'Source test plan not found',
                 'error_code' => 'COPY_SOURCE_NOT_FOUND']);
        }
        if (intval($source['testproject_id']) !== $tproject_id) {
            http_response_code(400);
            out(['status' => 'error',
                 'message' => 'Source test plan belongs to another test project',
                 'error_code' => 'COPY_SOURCE_MISMATCH']);
        }
    }

    $newId = $tplanMgr->create($name, $notes, $tproject_id, $active, $isPublic);
    if ($newId == 0) {
        http_response_code(500);
        out(['status' => 'error', 'message' => 'Failed to create test plan: ' .
             $db->error_msg()]);
    }

    logAuditEvent(TLS("audit_testplan_created",
        testproject::getName($db, $tproject_id), $name),
        "CREATED", $newId, "testplans");

    // Copy from an existing test plan (legacy planEdit.php 'Create from
    // existing Test Plan?' + inc_controls_planEdit.tpl). Mirrors the
    // standalone create/edit screen (api/planedit/index.php:281-314) which
    // already ports the same legacy feature; the modal create flow now has
    // parity too (Refs #1117).
    if ($copyFrom > 0) {
        $copt = is_array($body['copy_options'] ?? null)
            ? $body['copy_options'] : [];
        $allowed = ['copy_tcases', 'copy_priorities', 'copy_milestones',
                    'copy_user_roles', 'copy_builds', 'copy_platforms_links',
                    'copy_attachments'];
        $copyOptions = [];
        foreach ($allowed as $key) {
            $copyOptions[$key] = !empty($copt[$key]) ? 1 : 0;
        }
        $tcversionType = strval($body['tcversion_type'] ?? 'current');
        if (!in_array($tcversionType, ['current', 'latest'], true)) {
            $tcversionType = 'current';
        }
        $options = [
            'items2copy' => $copyOptions,
            'copy_assigned_to' => !empty($body['copy_assigned_to']) ? 1 : 0,
            'tcversion_type' => $tcversionType,
        ];
        $tplanMgr->copy_as($copyFrom, $newId, $name, $tproject_id, $userId,
                           $options);
    }

    // Assign creator's effective role if plan is private (same as planEdit.php)
    if (!$isPublic) {
        $effectiveRole = $user->getEffectiveRole($db, $tproject_id, null);
        if (!tlUser::hasRoleOnTestPlan($db, $userId, $newId)) {
            $tplanMgr->addUserRole($userId, $newId, $effectiveRole->dbID);
        }
    }

    // Return the new plan info for the front end
    $info = $tplanMgr->get_by_id($newId);
    out([
        'status' => 'ok',
        'id' => intval($newId),
        'name' => $name,
        'active' => $active,
        'is_public' => $isPublic,
    ]);
}

// ===========================================================================
// PUT /{id} — Update test plan (legacy do_action=do_update in planEdit.php)
// body: { tproject_id, name, notes?, active?, is_public? }
// Right gate: mgt_testplan_create (same as planEdit.php init_args()).
// ===========================================================================
if ($method === 'PUT' && isset($segments[0]) && ctype_digit($segments[0]) &&
    !isset($segments[1])) {
    $body = getBody();
    $tproject_id = intval($body['tproject_id'] ?? 0);
    if ($tproject_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test project id']);
    }
    if (!canManage($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $id = intval($segments[0]);
    $tplanMgr = new testplan($db);
    $info = $tplanMgr->get_by_id($id);
    if (!$info || intval($info['testproject_id']) != $tproject_id) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test plan not found']);
    }

    $name = trim((string)($body['name'] ?? ''));
    if ($name === '') {
        http_response_code(422);
        out(['status' => 'error', 'message' => 'Test plan name is required',
             'error_code' => 'NAME_REQUIRED']);
    }

    // Name uniqueness: allow keeping the same name on update
    $tprojectMgr = new testproject($db);
    if ($tprojectMgr->check_tplan_name_existence($tproject_id, $name)) {
        $nameIsOwn = (string)$info['name'] === $name;
        if (!$nameIsOwn) {
            http_response_code(422);
            out(['status' => 'error',
                 'message' => 'A test plan with this name already exists',
                 'error_code' => 'DUPLICATE_NAME']);
        }
    }

    $notes   = (string)($body['notes'] ?? '');
    $active  = !empty($body['active']) ? 1 : 0;
    $isPublic = !empty($body['is_public']) ? 1 : 0;

    if (!$tplanMgr->update($id, $name, $notes, $active, $isPublic)) {
        http_response_code(500);
        out(['status' => 'error', 'message' => 'Failed to update test plan: ' .
             $db->error_msg()]);
    }

    logAuditEvent(TLS("audit_testplan_saved",
        testproject::getName($db, $tproject_id), $name),
        "SAVE", $id, "testplans");

    // Handle private→public / public→private role assignment (planEdit.php lines 93-101)
    if (!$isPublic) {
        if (!tlUser::hasRoleOnTestPlan($db, $userId, $id)) {
            $effectiveRole = $user->getEffectiveRole($db, $tproject_id, null);
            $tplanMgr->addUserRole($userId, $id, $effectiveRole->dbID);
        }
    }

    out([
        'status' => 'ok',
        'id' => $id,
        'name' => $name,
        'active' => $active,
        'is_public' => $isPublic,
    ]);
}

// ===========================================================================
// GET /{id} — Fetch single test plan (for edit modal pre-fill)
// ===========================================================================
if ($method === 'GET' && isset($segments[0]) && ctype_digit($segments[0]) &&
    !isset($segments[1])) {
    $tproject_id = needTprojectId();
    if (!canManage($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $id = intval($segments[0]);
    $tplanMgr = new testplan($db);
    $info = $tplanMgr->get_by_id($id);
    if (!$info || intval($info['testproject_id']) != $tproject_id) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test plan not found']);
    }

    out([
        'status' => 'ok',
        'id' => intval($id),
        'name' => (string)$info['name'],
        'notes' => (string)($info['notes'] ?? ''),
        'active' => intval($info['active']),
        'is_public' => intval($info['is_public']),
        // Refs #1118: legacy planEdit.tpl:123-130 surfaces the plan api_key
        // read-only in the edit form; the inline planView modal needs it too.
        'api_key' => (string)($info['api_key'] ?? ''),
    ]);
}

// ===========================================================================
// planAddTC (Add / Remove Test Cases into Test Plan)
// Mirrors lib/plan/planAddTC.php (TestLink 1.9.20):
//   view/manage -> testplan_planning (checked on tproject+tplan context)
//   removing a linked version WITH executions additionally requires
//   testplan_unlink_executed_testcases (legacy $gui->can_remove_executed_testcases)
// Link structures match testplan::link_tcversions() / unlink_tcversions():
//   items[tcase_id][platform_id] = tcversion_id (+ 'tcversion'/'platform' maps)
// ===========================================================================

function planAddTcRights($user, $db, $tproject_id, $tplan_id) {
    return [
        'canPlan' => (bool)$user->hasRight($db, 'testplan_planning',
            $tproject_id, $tplan_id),
        'canRemoveExecuted' => (bool)$user->hasRight($db,
            'testplan_unlink_executed_testcases', $tproject_id, $tplan_id),
        'canAssignExecTask' => (bool)$user->hasRight($db,
            'exec_assign_testcases', $tproject_id, $tplan_id),
    ];
}

function planAddTcNeedCtx(&$body, &$tplanMgr) {
    $tproject_id = intval($body['tproject_id'] ?? ($_GET['tproject_id'] ?? 0));
    $tplan_id = intval($body['tplan_id'] ?? ($_GET['tplan_id'] ?? 0));
    if ($tproject_id <= 0 || $tplan_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' =>
            'tproject_id and tplan_id are required']);
    }
    $info = $tplanMgr->get_by_id($tplan_id);
    if (!$info || intval($info['testproject_id']) != $tproject_id) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test plan not found']);
    }
    return [$tproject_id, $tplan_id, $info];
}

// true when nodeId sits inside the tproject subtree (walks parents up)
function planAddTcInProject(&$db, $nh, $nodeId, $tproject_id) {
    $walker = intval($nodeId);
    $steps = 0;
    while ($walker > 0 && $steps++ < 50) {
        if ($walker == intval($tproject_id)) {
            return true;
        }
        $rowP = $db->fetchRowsIntoMap(
            "SELECT parent_id FROM {$nh} WHERE id = {$walker}", 'parent_id');
        $keys = array_keys((array)$rowP);
        $walker = count($keys) ? intval($keys[0]) : 0;
    }
    return false;
}

// keyword filter: comma separated keyword ids -> IN(...) list or ''
function planAddTcKeywordList() {
    $raw = trim((string)(getParam('keyword_id', $_POST['keyword_id'] ?? '')));
    if ($raw === '') {
        return '';
    }
    $ids = array_values(array_unique(array_filter(array_map('intval',
        explode(',', $raw)), function ($v) { return $v > 0; })));
    return count($ids) ? implode(',', $ids) : '';
}

// Issue #1132: full navigator filter set dropped during modernization.
// Ported from tlTestCaseFilterControl (plan_add_mode) + treeMenu.inc.php
// getTestSpec()/getFiltersForTree: test case id (external), title (LIKE),
// top-level suite, keywords (multi + Or/And), importance, workflow status,
// platforms and design custom fields. Values arrive as GET arrays
// (filter_keywords[], filter_importance[], ...) or as the legacy
// comma-separated keyword_id (kept for backward compatibility).
function planAddTcFilterInts($key) {
    $raw = $_GET[$key] ?? null;
    if (is_null($raw)) {
        return [];
    }
    $vals = is_array($raw) ? $raw : explode(',', (string)$raw);
    $out = [];
    foreach ($vals as $v) {
        $v = intval($v);
        if ($v > 0) {
            $out[] = $v;
        }
    }
    return array_values(array_unique($out));
}

function planAddTcFilterStr($key) {
    $raw = $_GET[$key] ?? null;
    if (is_array($raw)) {
        $raw = reset($raw);
    }
    return trim((string)$raw);
}

function planAddTcParseFilters() {
    $f = [
        'tc_id' => planAddTcFilterStr('filter_tc_id'),
        'name' => planAddTcFilterStr('filter_testcase_name'),
        'toplevel' => intval(planAddTcFilterStr('filter_toplevel_testsuite')),
        'keywords' => planAddTcFilterInts('filter_keywords'),
        'kw_type' => (planAddTcFilterStr('filter_keywords_filter_type') === 'And')
            ? 'And' : 'Or',
        'importance' => planAddTcFilterInts('filter_importance'),
        'status' => planAddTcFilterInts('filter_workflow_status'),
        'platforms' => planAddTcFilterInts('filter_platforms'),
        'cfields' => [],
    ];
    if (isset($_GET['filter_custom_fields']) && is_array($_GET['filter_custom_fields'])) {
        foreach ($_GET['filter_custom_fields'] as $fid => $val) {
            $fid = intval($fid);
            $vals = is_array($val) ? $val : [$val];
            $vals = array_values(array_filter(array_map(function ($x) {
                return trim((string)$x);
            }, $vals), 'strlen'));
            if ($fid > 0 && count($vals)) {
                $f['cfields'][$fid] = $vals;
            }
        }
    }
    // legacy single keyword dropdown -> OR set
    if (!count($f['keywords'])) {
        $comma = planAddTcKeywordList();
        if ($comma !== '') {
            $f['keywords'] = array_values(array_unique(array_filter(
                array_map('intval', explode(',', $comma)),
                function ($v) { return $v > 0; })));
        }
    }
    $f['active'] = ($f['tc_id'] !== '' || $f['name'] !== '' || $f['toplevel'] > 0 ||
        count($f['keywords']) > 0 || count($f['importance']) > 0 ||
        count($f['status']) > 0 || count($f['platforms']) > 0 ||
        count($f['cfields']) > 0);
    return $f;
}

// Returns the internal testcase ids of the addressed project matching the
// filter dict, or null when no filter is active (callers skip restriction).
function planAddTcMatchingTcIds(&$db, $tproject_id, $tplan_id, $f) {
    if (empty($f['active'])) {
        return null;
    }
    $TLT = tlObject::getDBTables();
    $nh = $TLT['nodes_hierarchy'];
    $nt = planAddTcNodeTypes($db);
    $sql = "WITH RECURSIVE sub AS ( " .
        " SELECT id AS node_id FROM {$nh} WHERE id = {$tproject_id} " .
        " UNION ALL " .
        " SELECT NH.id FROM {$nh} NH JOIN sub S ON NH.parent_id = S.node_id ) " .
        " SELECT NH.id, NH.name FROM {$nh} NH JOIN sub S ON NH.id = S.node_id " .
        " WHERE NH.node_type_id = {$nt['testcase']}";
    $rows = $db->fetchRowsIntoMap($sql, 'id');
    if (is_null($rows)) {
        return [];
    }
    $cand = [];
    foreach ($rows as $id => $r) {
        $cand[intval($id)] = (string)$r['name'];
    }

    // title LIKE (case-insensitive mirror of legacy getTestSpec LIKE '%x%')
    if ($f['name'] !== '') {
        $needle = mb_strtolower($f['name']);
        foreach ($cand as $id => $nm) {
            if (mb_strpos(mb_strtolower($nm), $needle) === false) {
                unset($cand[$id]);
            }
        }
    }

    // latest ACTIVE version per candidate (importance/status/CF behave like
    // legacy: filters run against the newest active tcversion)
    $latest = [];
    if (count($cand)) {
        $idList = implode(',', array_map('intval', array_keys($cand)));
        $vtc = $TLT['tcversions'];
        $sql = "SELECT NHTCV.parent_id AS tc_id, TCV.id AS tcversion_id, " .
            " TCV.importance, TCV.status, TCV.tc_external_id " .
            " FROM {$vtc} TCV JOIN {$nh} NHTCV ON NHTCV.id = TCV.id " .
            " JOIN ( SELECT NH2.parent_id AS tc_id, MAX(T2.version) AS version " .
            "   FROM {$vtc} T2 JOIN {$nh} NH2 ON NH2.id = T2.id " .
            "   WHERE T2.active = 1 AND NH2.parent_id IN ({$idList}) " .
            "   GROUP BY NH2.parent_id ) SQ " .
            " ON SQ.tc_id = NHTCV.parent_id AND TCV.version = SQ.version " .
            " AND TCV.active = 1";
        $rows2 = $db->fetchRowsIntoMap($sql, 'tc_id');
        if (!is_null($rows2)) {
            foreach ($rows2 as $tcId => $vr) {
                $latest[intval($tcId)] = $vr;
            }
        }
    }

    // external test case id -> internal
    if ($f['tc_id'] !== '') {
        $tpMgr = new testproject($db);
        $prefix = $tpMgr->getTestCasePrefix($tproject_id) .
            config_get('testcase_cfg')->glue_character;
        $ext = intval(str_replace($prefix, '', $f['tc_id']));
        foreach ($cand as $id => $nm) {
            if (!isset($latest[$id]) ||
                intval($latest[$id]['tc_external_id']) !== $ext) {
                unset($cand[$id]);
            }
        }
    }

    $applyIn = function ($set, $col) use (&$cand, $latest) {
        foreach ($cand as $id => $nm) {
            if (!isset($latest[$id]) ||
                !in_array(intval($latest[$id][$col]), $set, true)) {
                unset($cand[$id]);
            }
        }
    };
    if (count($f['importance'])) {
        $applyIn($f['importance'], 'importance');
    }
    if (count($f['status'])) {
        $applyIn($f['status'], 'status');
    }

    // design custom fields on the latest active version (value LIKE)
    if (count($f['cfields']) && count($cand)) {
        $vids = [];
        foreach ($cand as $id => $nm) {
            if (isset($latest[$id])) {
                $vids[] = intval($latest[$id]['tcversion_id']);
            }
        }
        if (!count($vids)) {
            return [];
        }
        $cf = $TLT['cfield_design_values'] ?? 'cfield_design_values';
        $vidList = implode(',', $vids);
        $sql = "SELECT field_id, node_id, value FROM {$cf} " .
            " WHERE node_id IN ({$vidList})";
        $cfRows = $db->fetchRowsIntoMap($sql, 'node_id');
        $byVid = [];
        if (!is_null($cfRows)) {
            foreach ($cfRows as $nodeId => $cr) {
                $byVid[intval($cr['node_id'])][] = $cr;
            }
        }
        foreach ($cand as $id => $nm) {
            $vid = isset($latest[$id]) ? intval($latest[$id]['tcversion_id']) : 0;
            $vals = $byVid[$vid] ?? [];
            foreach ($f['cfields'] as $fid => $want) {
                $hit = false;
                foreach ($vals as $cr) {
                    if (intval($cr['field_id']) !== $fid) {
                        continue;
                    }
                    foreach ($want as $needle) {
                        if (mb_stripos((string)$cr['value'], $needle) !== false) {
                            $hit = true;
                            break 2;
                        }
                    }
                }
                if (!$hit) {
                    unset($cand[$id]);
                    break;
                }
            }
        }
    }

    // keywords (testcase level, Or/And) - mirror of the subjects tree join
    if (count($f['keywords']) && count($cand)) {
        $tck = $TLT['testcase_keywords'];
        $idList = implode(',', array_map('intval', array_keys($cand)));
        $kwList = implode(',', $f['keywords']);
        $sql = "SELECT testcase_id, COUNT(DISTINCT keyword_id) AS hits " .
            " FROM {$tck} WHERE keyword_id IN ({$kwList}) " .
            " AND testcase_id IN ({$idList}) GROUP BY testcase_id";
        $kr = $db->fetchRowsIntoMap($sql, 'testcase_id');
        $hits = [];
        if (!is_null($kr)) {
            foreach ($kr as $tcId => $row) {
                $hits[intval($tcId)] = intval($row['hits']);
            }
        }
        $need = ($f['kw_type'] === 'And') ? count($f['keywords']) : 1;
        foreach ($cand as $id => $nm) {
            if (($hits[$id] ?? 0) < $need) {
                unset($cand[$id]);
            }
        }
    }

    // platforms: only testcases with a link on one of the selected platforms
    if (count($f['platforms']) && count($cand)) {
        $tpv = $TLT['testplan_tcversions'];
        $idList = implode(',', array_map('intval', array_keys($cand)));
        $platList = implode(',', $f['platforms']);
        $sql = "SELECT DISTINCT NHTCV.parent_id AS tc_id " .
            " FROM {$tpv} T JOIN {$nh} NHTCV ON NHTCV.id = T.tcversion_id " .
            " WHERE T.testplan_id = {$tplan_id} " .
            " AND T.platform_id IN ({$platList}) " .
            " AND NHTCV.parent_id IN ({$idList})";
        $pr = $db->fetchRowsIntoMap($sql, 'tc_id');
        $keep = [];
        if (!is_null($pr)) {
            foreach ($pr as $tcId => $dummy) {
                $keep[intval($tcId)] = true;
            }
        }
        foreach ($cand as $id => $nm) {
            if (!isset($keep[$id])) {
                unset($cand[$id]);
            }
        }
    }

    return array_map('intval', array_keys($cand));
}

// SQL fragment " AND NHTC.id IN (…)" (or '') for a resolved id set.
function planAddTcIdRestriction($matchTcIds) {
    if (is_null($matchTcIds)) {
        return '';
    }
    if (!count($matchTcIds)) {
        return ' AND NHTC.id IN (0)';
    }
    return ' AND NHTC.id IN (' . implode(',', $matchTcIds) . ')';
}

function planAddTcNodeTypes($db) {
    static $cache = null;
    if (!is_null($cache)) {
        return $cache;
    }
    $ntTable = tlObject::getDBTables()['node_types'];
    $sql = "SELECT id, description FROM {$ntTable} " .
           "WHERE description IN ('testsuite','testcase')";
    $rows = $db->fetchRowsIntoMap($sql, 'description');
    $cache = [
        'testsuite' => intval($rows['testsuite']['id'] ?? 0),
        'testcase' => intval($rows['testcase']['id'] ?? 0),
    ];
    return $cache;
}

// Issue #1131: requirement coverage tree for the add/remove navigator.
// req specs are the parent nodes, requirements the leaves; each carries
// total_qty = DISTINCT covering test cases (req_coverage.is_active = 1) and
// linked_qty = how many of those are linked into $tplan_id.
function planAddTcReqTree(&$db, $tproject_id, $tplan_id) {
    $TLT = tlObject::getDBTables();
    $nh = $TLT['nodes_hierarchy'];
    $rs = $TLT['req_specs'];
    $rc = $TLT['req_coverage'];
    $tpv = $TLT['testplan_tcversions'];
    $reqTable = $TLT['requirements'];

    $sql = "SELECT RS.id, RS.doc_id, NH.name, NH.parent_id, NH.node_order " .
        " FROM {$rs} RS JOIN {$nh} NH ON NH.id = RS.id " .
        " WHERE RS.testproject_id = {$tproject_id} " .
        " ORDER BY NH.parent_id, NH.node_order, NH.name";
    $specRows = $db->fetchRowsIntoMap($sql, 'id');
    if (is_null($specRows) || count($specRows) === 0) {
        return [];
    }
    $specIds = implode(',', array_map('intval', array_keys($specRows)));

    // requirements hanging off these specs
    $sql = "SELECT REQ.id, REQ.srs_id, REQ.req_doc_id, NH.name, NH.node_order " .
        " FROM {$reqTable} REQ JOIN {$nh} NH ON NH.id = REQ.id " .
        " WHERE REQ.srs_id IN ({$specIds}) " .
        " ORDER BY NH.parent_id, NH.node_order, NH.name";
    $reqRows = $db->fetchRowsIntoMap($sql, 'id');
    $reqBySpec = [];
    $allReqIds = [];
    if (!is_null($reqRows)) {
        foreach ($reqRows as $rid => $r) {
            $rid = intval($rid);
            $reqBySpec[intval($r['srs_id'])][] = $rid;
            $allReqIds[] = $rid;
        }
    }

    // per-requirement + per-spec covering / linked test case counts
    $reqCov = [];
    $specCov = [];
    if (count($allReqIds) > 0) {
        $ridList = implode(',', $allReqIds);
        $planV = "(SELECT DISTINCT tcversion_id FROM {$tpv} " .
            " WHERE testplan_id = {$tplan_id})";
        $sql = "SELECT RC.req_id, " .
            " COUNT(DISTINCT RC.testcase_id) AS total_qty, " .
            " COUNT(DISTINCT CASE WHEN PV.tcversion_id IS NOT NULL " .
            "   THEN RC.testcase_id END) AS linked_qty " .
            " FROM {$rc} RC " .
            " LEFT JOIN {$planV} PV ON PV.tcversion_id = RC.tcversion_id " .
            " WHERE RC.req_id IN ({$ridList}) AND RC.is_active = 1 " .
            " GROUP BY RC.req_id";
        $rows = $db->fetchRowsIntoMap($sql, 'req_id');
        if (!is_null($rows)) {
            foreach ($rows as $rid => $r) {
                $reqCov[intval($rid)] = [
                    'total_qty' => intval($r['total_qty']),
                    'linked_qty' => intval($r['linked_qty']),
                ];
            }
        }
        // spec aggregates across every requirement of the spec (distinct TCs)
        $sql = "SELECT REQ.srs_id, " .
            " COUNT(DISTINCT RC.testcase_id) AS total_qty, " .
            " COUNT(DISTINCT CASE WHEN PV.tcversion_id IS NOT NULL " .
            "   THEN RC.testcase_id END) AS linked_qty " .
            " FROM {$rc} RC " .
            " JOIN {$reqTable} REQ ON REQ.id = RC.req_id " .
            " LEFT JOIN {$planV} PV ON PV.tcversion_id = RC.tcversion_id " .
            " WHERE RC.req_id IN ({$ridList}) AND RC.is_active = 1 " .
            " GROUP BY REQ.srs_id";
        $rows = $db->fetchRowsIntoMap($sql, 'srs_id');
        if (!is_null($rows)) {
            foreach ($rows as $sid => $r) {
                $specCov[intval($sid)] = [
                    'total_qty' => intval($r['total_qty']),
                    'linked_qty' => intval($r['linked_qty']),
                ];
            }
        }
    }

    $items = [];
    foreach ($specRows as $sid => $s) {
        $sid = intval($sid);
        $leafReqs = [];
        foreach ($reqBySpec[$sid] ?? [] as $rid) {
            $r = $reqRows[$rid];
            $c = $reqCov[$rid] ?? ['total_qty' => 0, 'linked_qty' => 0];
            $leafReqs[] = [
                'id' => $rid,
                'name' => (string)$r['name'],
                'doc_id' => (string)$r['req_doc_id'],
                'total_qty' => $c['total_qty'],
                'linked_qty' => $c['linked_qty'],
                'covered' => $c['linked_qty'] > 0,
            ];
        }
        $sc = $specCov[$sid] ?? ['total_qty' => 0, 'linked_qty' => 0];
        $items[] = [
            'id' => $sid,
            'name' => (string)$s['name'],
            'doc_id' => (string)$s['doc_id'],
            'parent_id' => intval($s['parent_id']),
            'node_type' => 'req_spec',
            'total_qty' => $sc['total_qty'],
            'linked_qty' => $sc['linked_qty'],
            'deep_total_qty' => $sc['total_qty'],
            'deep_linked_qty' => $sc['linked_qty'],
            'req_count' => count($leafReqs),
            'requirements' => $leafReqs,
        ];
    }
    return $items;
}

// Issue #1131: ownership + name of a requirement / requirement-spec container
// addressed by /planaddtc/container when mode=req_coverage. Returns null when
// the node does not exist or does not belong to $tproject_id.
function planAddTcReqContainer(&$db, $container_id, $node_type, $tproject_id) {
    $TLT = tlObject::getDBTables();
    $nh = $TLT['nodes_hierarchy'];
    $rs = $TLT['req_specs'];
    $reqTable = $TLT['requirements'];
    if ($node_type === 'req_spec') {
        $row = $db->fetchRowsIntoMap("SELECT NH.name, RS.testproject_id " .
            " FROM {$rs} RS JOIN {$nh} NH ON NH.id = RS.id " .
            " WHERE RS.id = {$container_id}", 'name');
        if (is_null($row) || count($row) === 0) {
            return null;
        }
        $r = reset($row);
        if (intval($r['testproject_id']) != $tproject_id) {
            return null;
        }
        return ['name' => (string)$r['name'], 'kind' => 'req_spec'];
    }
    // requirement
    $row = $db->fetchRowsIntoMap("SELECT NH.name, RS.testproject_id, REQ.req_doc_id " .
        " FROM {$reqTable} REQ " .
        " JOIN {$nh} NH ON NH.id = REQ.id " .
        " JOIN {$rs} RS ON RS.id = REQ.srs_id " .
        " WHERE REQ.id = {$container_id}", 'name');
    if (is_null($row) || count($row) === 0) {
        return null;
    }
    $r = reset($row);
    if (intval($r['testproject_id']) != $tproject_id) {
        return null;
    }
    return ['name' => (string)$r['name'], 'kind' => 'req'];
}

// Test cases covering a requirement (node_type=req) or every requirement of a
// spec (node_type=req_spec), via req_coverage.is_active = 1. Returns
// [ [tc_id, name, node_order], ... ] scoped to the addressed project.
function planAddTcReqTcIds(&$db, $container_id, $node_type, $tproject_id) {
    $TLT = tlObject::getDBTables();
    $nh = $TLT['nodes_hierarchy'];
    $rc = $TLT['req_coverage'];
    $reqTable = $TLT['requirements'];
    $nt = planAddTcNodeTypes($db);
    $where = $node_type === 'req_spec'
        ? "RC.req_id IN (SELECT id FROM {$reqTable} WHERE srs_id = {$container_id})"
        : "RC.req_id = {$container_id}";
    $sql = "SELECT DISTINCT NHTC.id AS tc_id, NHTC.name, NHTC.node_order " .
        " FROM {$rc} RC " .
        " JOIN {$nh} NHTC ON NHTC.id = RC.testcase_id " .
        " WHERE {$where} AND RC.is_active = 1 " .
        " AND NHTC.node_type_id = {$nt['testcase']} " .
        " ORDER BY NHTC.node_order, NHTC.name";
    return $db->fetchRowsIntoMap($sql, 'tc_id');
}

// ---------------------------------------------------------------------------
// GET /planaddtc/init?tproject_id=N[&tplan_id=M]
// picker data: accessible plans + rights + keyword/platform sets
// ---------------------------------------------------------------------------
if ($method === 'GET' && count($segments) === 2 &&
    $segments[0] === 'planaddtc' && $segments[1] === 'init') {
    $tproject_id = needTprojectId();
    $rights0 = planAddTcRights($user, $db, $tproject_id, 0);
    // screen entry needs the planning right on the PROJECT level context
    if (!$rights0['canPlan']) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $tprojectMgr = new testproject($db);
    $tplanMgr = new testplan($db);
    $prefix = $tprojectMgr->getTestCasePrefix($tproject_id);
    $glueChar = config_get('testcase_cfg')->glue_character;

    $plans = [];
    $rows = $user->getAccessibleTestPlans($db, $tproject_id, null,
        ['output' => 'mapfull', 'active' => null]);
    if (!is_null($rows)) {
        foreach ($rows as $r) {
            $pid = intval($r['id']);
            $plans[] = [
                'id' => $pid,
                'name' => (string)$r['name'],
                'active' => intval($r['active']),
            ];
        }
    }

    $TLT = tlObject::getDBTables();
    $kwTable = $TLT['keywords'];
    $kwRows = $db->fetchRowsIntoMap("SELECT id, keyword FROM {$kwTable} " .
        "WHERE testproject_id = {$tproject_id} ORDER BY keyword", 'id');
    $keywords = [];
    if (!is_null($kwRows)) {
        foreach ($kwRows as $k) {
            $keywords[] = ['id' => intval($k['id']),
                'keyword' => (string)$k['keyword']];
        }
    }

    $tplan_id = intval(getParam('tplan_id', 0));
    // plan picker must never leak other projects' plan data
    if ($tplan_id > 0) {
        $own = $tplanMgr->get_by_id($tplan_id);
        if (!$own || intval($own['testproject_id']) != $tproject_id) {
            http_response_code(404);
            out(['status' => 'error', 'message' => 'Test plan not found']);
        }
    }
    $platforms = [];
    $builds = [];
    $testers = [];
    $canAssignExecTask = false;
    if ($tplan_id > 0) {
        $platSet = $tplanMgr->getPlatforms($tplan_id);
        if (!is_null($platSet)) {
            foreach ($platSet as $p) {
                $platforms[] = ['id' => intval($p['id']),
                    'name' => (string)$p['name']];
            }
        }
        $builds = $tplanMgr->get_builds_for_html_options($tplan_id,
            testplan::GET_ACTIVE_BUILD, testplan::GET_OPEN_BUILD);
        if (is_null($builds)) {
            $builds = new stdClass();
        }
    }

    $ctxRights = $tplan_id > 0 ?
        planAddTcRights($user, $db, $tproject_id, $tplan_id) : $rights0;
    // legacy header block: assign freshly added test cases to a tester
    if ($ctxRights['canAssignExecTask'] && $tplan_id > 0) {
        $testers = getTestersForHtmlOptions($db, $tplan_id,
            $tprojectMgr->get_by_id($tproject_id));
        if (is_null($testers)) {
            $testers = new stdClass();
        }
        // newest open build preselected like legacy init_build_selector()
        $bkeys = array_keys((array)$builds);
        $defaultBuild = count($bkeys) ? intval(end($bkeys)) : 0;
    } else {
        $defaultBuild = 0;
    }

    // Issue #1127: legacy planAddTC.php:621 gates the Importance column on
    // $tprojectInfo['opt']->testPriorityEnabled (template planAddTC.tpl:172).
    $projOpts = $tprojectMgr->getOptions($tproject_id);
    $priorityEnabled = is_object($projOpts)
        ? !empty($projOpts->testPriorityEnabled)
        : (is_array($projOpts) ? !empty($projOpts['testPriorityEnabled']) : false);

    // Issue #1132: filter domains for the collapsible navigator panel.
    // First-level suites drive filter_toplevel_testsuite; workflow status and
    // design custom fields drive filter_workflow_status / filter_custom_fields.
    $firstSuites = [];
    $fls = $tprojectMgr->get_first_level_test_suites($tproject_id,
        'smarty_html_options');
    if (is_array($fls)) {
        foreach ($fls as $sid => $sname) {
            if (intval($sid) > 0) {
                $firstSuites[] = ['id' => intval($sid),
                    'name' => (string)$sname];
            }
        }
    }
    $wfStatus = [];
    $tcMgr = new testcase($db);
    $wfDomain = $tcMgr->getWorkFlowStatusDomain();
    if (is_array($wfDomain)) {
        foreach ($wfDomain as $code => $label) {
            $wfStatus[] = ['id' => intval($code), 'name' => (string)$label];
        }
    }
    $cfFields = [];
    $cf = $tcMgr->cfield_mgr->get_linked_cfields_at_design(
        $tproject_id, 1, null, 'testcase');
    if (is_array($cf)) {
        foreach ($cf as $cfid => $info) {
            $cfFields[] = [
                'id' => intval($cfid),
                'name' => (string)($info['name'] ?? ''),
                'label' => (string)($info['label'] ?? ''),
                'type' => intval($info['type'] ?? 0),
                'possible_values' => (string)($info['possible_values'] ?? ''),
            ];
        }
    }

    out([
        'status' => 'ok',
        'tproject' => [
            'id' => $tproject_id,
            'name' => testproject::getName($db, $tproject_id),
            'prefix' => (string)$prefix,
        ],
        'tplan_id' => $tplan_id,
        'plans' => $plans,
        'keywords' => $keywords,
        'platforms' => $platforms,
        'builds' => $builds,
        'testers' => $testers,
        'default_build_id' => $defaultBuild,
        'rights' => $ctxRights,
        'ext_id_glue' => (string)$glueChar,
        'priority_enabled' => $priorityEnabled,
        'filters' => [
            'top_level_suites' => $firstSuites,
            'workflow_status' => $wfStatus,
            'custom_fields' => $cfFields,
        ],
    ]);
}

// ---------------------------------------------------------------------------
// GET /planaddtc/suites?tproject_id=&tplan_id=[&keyword_id=]
// suite subtree of the project (or ?container_id=) with DEEP total/linked qty
// ---------------------------------------------------------------------------
if ($method === 'GET' && count($segments) === 2 &&
    $segments[0] === 'planaddtc' && $segments[1] === 'suites') {
    $tplanMgr = new testplan($db);
    list($tproject_id, $tplan_id, $tplanInfo) =
        planAddTcNeedCtx($_GET, $tplanMgr);
    if (!planAddTcRights($user, $db, $tproject_id, $tplan_id)['canPlan']) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }
    // Issue #1131: requirement-coverage navigator mode (legacy
    // setting_testsgroupby = mode_req_coverage). Returns the req-spec subtree
    // of the project with, per requirement/spec, how many test cases cover it
    // (total_qty) and how many of those are linked into this test plan
    // (linked_qty). Same shape the read-only hub (/plannav/reqs) exposes.
    $mode = trim((string)getParam('mode', 'normal'));
    if ($mode === 'req_coverage' || $mode === 'req_spec_coverage') {
        out(['status' => 'ok', 'mode' => 'req_coverage',
             'items' => planAddTcReqTree($db, $tproject_id, $tplan_id)]);
    }
    $nt = planAddTcNodeTypes($db);
    $TLT = tlObject::getDBTables();
    $nh = $TLT['nodes_hierarchy'];
    $rootId = intval(getParam('container_id', $tproject_id));
    // Issue #1132: legacy filter_toplevel_testsuite restricts the tree to the
    // subtree of the selected first-level suite.
    $flt = planAddTcParseFilters();
    if ($flt['toplevel'] > 0) {
        $rootId = $flt['toplevel'];
    }
    if ($rootId <= 0) {
        $rootId = $tproject_id;
    }
    $matchTcIds = planAddTcMatchingTcIds($db, $tproject_id, $tplan_id, $flt);
    $idRestriction = planAddTcIdRestriction($matchTcIds);
    // recursion root must live inside this project (no cross-project walk)
    if ($rootId != $tproject_id) {
        $prow = planAddTcInProject($db, $nh, $rootId, $tproject_id);
        if (!$prow) {
            http_response_code(404);
            out(['status' => 'error', 'message' => 'Container not found']);
        }
    }

    $sql = "WITH RECURSIVE subtree AS ( " .
        " SELECT NH.id AS node_id FROM {$nh} NH WHERE NH.id = {$rootId} " .
        " UNION ALL " .
        " SELECT NH.id FROM {$nh} NH " .
        " JOIN subtree S ON NH.parent_id = S.node_id " .
        " WHERE NH.node_type_id = {$nt['testsuite']} ) " .
        " SELECT NH.id, NH.name, NH.parent_id, NH.node_order " .
        " FROM {$nh} NH JOIN subtree S ON NH.id = S.node_id " .
        " WHERE NH.node_type_id = {$nt['testsuite']} " .
        " ORDER BY NH.parent_id, NH.node_order, NH.name";
    $suiteRows = $db->fetchRowsIntoMap($sql, 'id');

    $suites = [];
    $suiteIds = [];
    $childrenMap = [];
    if (!is_null($suiteRows) && count($suiteRows) > 0) {
        $suiteIds = array_map('intval', array_keys($suiteRows));
        foreach ($suiteRows as $sid => $s) {
            $sid = intval($sid);
            $suites[$sid] = [
                'id' => $sid,
                'name' => (string)$s['name'],
                'parent_id' => intval($s['parent_id']),
                'total_qty' => 0,
                'linked_qty' => 0,
            ];
            $childrenMap[intval($s['parent_id'])][] = $sid;
        }
    }

    if (count($suiteIds) > 0) {
        $idList = implode(',', $suiteIds);
        $kwList = planAddTcKeywordList();
        $kwJoin = $kwList !== '' ?
            " JOIN {$TLT['testcase_keywords']} TK " .
            " ON TK.testcase_id = NHTC.id " .
            " AND TK.keyword_id IN ({$kwList}) " : "";

        // direct totals
        $sql = "SELECT NHTC.parent_id AS tsuite_id, COUNT(*) AS qty " .
            " FROM {$nh} NHTC {$kwJoin} " .
            " WHERE NHTC.node_type_id = {$nt['testcase']} " .
            " AND NHTC.parent_id IN ({$idList}){$idRestriction} " .
            " GROUP BY NHTC.parent_id";
        $rows = $db->fetchRowsIntoMap($sql, 'tsuite_id');
        if (!is_null($rows)) {
            foreach ($rows as $sid => $r) {
                $suites[intval($sid)]['total_qty'] = intval($r['qty']);
            }
        }

        // deep linked distinct testcases
        $tpv = $TLT['testplan_tcversions'];
        $sql = "SELECT COUNT(DISTINCT NHTC.id) AS qty, NHTC.parent_id AS tsuite_id " .
            " FROM {$tpv} TPTCV " .
            " JOIN {$nh} NHTCV ON NHTCV.id = TPTCV.tcversion_id " .
            " JOIN {$nh} NHTC ON NHTC.id = NHTCV.parent_id " .
            " WHERE TPTCV.testplan_id = {$tplan_id} " .
            " AND NHTC.node_type_id = {$nt['testcase']} " .
            " AND NHTC.parent_id IN ({$idList}){$idRestriction} " .
            " GROUP BY NHTC.parent_id";
        $rows = $db->fetchRowsIntoMap($sql, 'tsuite_id');
        if (!is_null($rows)) {
            foreach ($rows as $sid => $r) {
                $suites[intval($sid)]['linked_qty'] = intval($r['qty']);
            }
        }

        // aggregate deep sums bottom-up
        $out = [];
        foreach ($suites as $sid => $s) {
            $stack = [$sid];
            $seen = [];
            $tot = 0;
            $lnk = 0;
            while ($stack) {
                $cur = array_pop($stack);
                if (isset($seen[$cur])) {
                    continue;
                }
                $seen[$cur] = true;
                $tot += $suites[$cur]['total_qty'];
                $lnk += $suites[$cur]['linked_qty'];
                foreach ($childrenMap[$cur] ?? [] as $ch) {
                    $stack[] = $ch;
                }
            }
            $suites[$sid]['deep_total_qty'] = $tot;
            $suites[$sid]['deep_linked_qty'] = $lnk;
            // Issue #1132: when a filter is active the legacy tree prunes
            // empty branches (getTestSpec remove_empty_nodes_of_type).
            if (!empty($flt['active']) && $tot == 0) {
                continue;
            }
            $out[] = $suites[$sid];
        }
    } else {
        $out = [];
    }

    out(['status' => 'ok', 'items' => $out]);
}

// ---------------------------------------------------------------------------
// GET /planaddtc/container?tproject_id=&tplan_id=&container_id=[&keyword_id=]
// direct-child test cases of one suite with versions + link state
// ---------------------------------------------------------------------------
if ($method === 'GET' && count($segments) === 2 &&
    $segments[0] === 'planaddtc' && $segments[1] === 'container') {
    $tplanMgr = new testplan($db);
    list($tproject_id, $tplan_id, $tplanInfo) =
        planAddTcNeedCtx($_GET, $tplanMgr);
    $rights = planAddTcRights($user, $db, $tproject_id, $tplan_id);
    if (!$rights['canPlan']) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }
    $nt = planAddTcNodeTypes($db);
    $TLT = tlObject::getDBTables();
    $nh = $TLT['nodes_hierarchy'];
    $container_id = intval(getParam('container_id', 0));
    if ($container_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid container id']);
    }

    $kwList = planAddTcKeywordList();
    $kwJoin = $kwList !== '' ?
        " JOIN {$TLT['testcase_keywords']} TK " .
        " ON TK.testcase_id = NHTC.id " .
        " AND TK.keyword_id IN ({$kwList}) " : "";

    // Issue #1132: full navigator filter set. Resolve the matching internal
    // testcase ids once and restrict the container rows to them.
    $flt = planAddTcParseFilters();
    $matchTcIds = planAddTcMatchingTcIds($db, $tproject_id, $tplan_id, $flt);
    $idRestriction = planAddTcIdRestriction($matchTcIds);

    // Issue #1131: requirement-coverage mode. The container is a requirement
    // (node_type=req / legacy item_level=reqcoverage) or a requirement spec
    // (node_type=req_spec / legacy item_level=reqspeccoverage). The test cases
    // shown are the ones covering that node through req_coverage, with their
    // plan link state resolved by the shared block below.
    $nodeType = trim((string)getParam('node_type', 'suite'));
    if ($nodeType !== 'req' && $nodeType !== 'req_spec') {
        $nodeType = 'suite';
    }
    $containerName = '';
    if ($nodeType === 'req' || $nodeType === 'req_spec') {
        $own = planAddTcReqContainer($db, $container_id, $nodeType, $tproject_id);
        if (is_null($own)) {
            http_response_code(404);
            out(['status' => 'error', 'message' => 'Requirement container not found']);
        }
        $containerName = $own['name'];
        $tcRows = planAddTcReqTcIds($db, $container_id, $nodeType, $tproject_id);
        if (!is_null($tcRows) && count($tcRows) > 0 && $kwList !== '') {
            // Issue #1131: the navigator keyword filter applies to the covering
            // test cases exactly as it does in the suites tree.
            $idList = implode(',', array_map('intval', array_keys($tcRows)));
            $keep = $db->fetchRowsIntoMap("SELECT DISTINCT NHTC.id AS tc_id " .
                " FROM {$nh} NHTC {$kwJoin} " .
                " WHERE NHTC.id IN ({$idList})", 'tc_id');
            $keepIds = is_null($keep) ? [] : array_map('intval', array_keys($keep));
            foreach (array_keys($tcRows) as $tid) {
                if (!in_array(intval($tid), $keepIds, true)) {
                    unset($tcRows[$tid]);
                }
            }
        }
        // Issue #1132: apply the remaining navigator filters to the covering
        // test cases (name/id/importance/status/cf/keywords/platforms).
        if (!is_null($matchTcIds) && !is_null($tcRows)) {
            foreach (array_keys($tcRows) as $tid) {
                if (!in_array(intval($tid), $matchTcIds, true)) {
                    unset($tcRows[$tid]);
                }
            }
        }
    } else {
        $node = $db->fetchRowsIntoMap("SELECT id, name, parent_id, node_type_id " .
            "FROM {$nh} WHERE id = {$container_id}", 'id');
        if (is_null($node) ||
            intval($node[$container_id]['node_type_id']) != $nt['testsuite']) {
            http_response_code(404);
            out(['status' => 'error', 'message' => 'Test suite not found']);
        }
        // ownership: walk parents up to the project root
        $walker = intval($node[$container_id]['parent_id']);
        $owned = false;
        while ($walker > 0) {
            if ($walker == $tproject_id) {
                $owned = true;
                break;
            }
            $rowP = $db->fetchRowsIntoMap(
                "SELECT parent_id FROM {$nh} WHERE id = {$walker}", 'parent_id');
            $keys = array_keys((array)$rowP);
            $walker = count($keys) ? intval($keys[0]) : 0;
        }
        if (!$owned) {
            http_response_code(403);
            out(['status' => 'error', 'message' => 'Suite not in this project']);
        }
        $containerName = (string)$node[$container_id]['name'];

        // direct child test cases
        $sql = "SELECT NHTC.id AS tc_id, NHTC.name, NHTC.node_order " .
            " FROM {$nh} NHTC {$kwJoin} " .
            " WHERE NHTC.node_type_id = {$nt['testcase']} " .
            " AND NHTC.parent_id = {$container_id}{$idRestriction} " .
            " ORDER BY NHTC.node_order, NHTC.name";
        $tcRows = $db->fetchRowsIntoMap($sql, 'tc_id');
    }
    $items = [];
    $tcIds = [];
    $hasCustomFields = false;
    if (!is_null($tcRows) && count($tcRows) > 0) {
        $tcIds = array_map('intval', array_keys($tcRows));
        $tcList = implode(',', $tcIds);

        // all versions
        $tcv = $TLT['tcversions'];
        $sql = "SELECT NHTCV.parent_id AS tc_id, TCVA.id AS tcversion_id, " .
            " TCVA.version, TCVA.active, TCVA.importance, " .
            " TCVA.execution_type, TCVA.status " .
            " FROM {$tcv} TCVA JOIN {$nh} NHTCV ON NHTCV.id = TCVA.id " .
            " WHERE NHTCV.parent_id IN ({$tcList}) " .
            " ORDER BY NHTCV.parent_id, TCVA.version";
        $verRows = $db->fetchRowsIntoMap($sql, 'tcversion_id');
        $versionsByTc = [];
        if (!is_null($verRows)) {
            foreach ($verRows as $vr) {
                $versionsByTc[intval($vr['tc_id'])][] = [
                    'tcversion_id' => intval($vr['tcversion_id']),
                    'version' => intval($vr['version']),
                    'active' => intval($vr['active']),
                    'importance' => intval($vr['importance']),
                    'execution_type' => intval($vr['execution_type']),
                    // Issue #1127: legacy specview.php:1324 exposes
                    // tcversions.status so the screen can render the
                    // workflow-status column (updTCAttr on version change).
                    'status' => intval($vr['status']),
                ];
            }
        }

        // linked features for this plan
        $tpv = $TLT['testplan_tcversions'];
        $exq = $TLT['executions'];
        $allVids = array_keys((array)$verRows);
        $linkedByVersion = [];
        $newestAvail = [];
        if (count($allVids) > 0) {
            $vidList = implode(',', array_map('intval', $allVids));
            // Issue #1128: legacy planAddTC exposed the link timestamp as
            // 'linked_ts' (testplan.class.php:6076 TPTCV.creation_ts AS
            // linked_ts) and planAddTC.tpl:370/438 rendered it through
            // localize_date (=> config date_format). Select it too and ship
            // both the raw value and its localized rendering.
            $sql = "SELECT TPTCV.id AS feature_id, TPTCV.tcversion_id, " .
                " TPTCV.platform_id, TPTCV.node_order, " .
                " TPTCV.creation_ts AS linked_ts, " .
                " (SELECT COUNT(E.id) FROM {$exq} E WHERE " .
                "   E.testplan_id = TPTCV.testplan_id " .
                "   AND E.tcversion_id = TPTCV.tcversion_id " .
                "   AND E.platform_id = TPTCV.platform_id) AS executed_qty " .
                " FROM {$tpv} TPTCV WHERE TPTCV.testplan_id = {$tplan_id} " .
                " AND TPTCV.tcversion_id IN ({$vidList})";
            $featRows = $db->fetchRowsIntoMap($sql, 'feature_id');
            if (!is_null($featRows)) {
                foreach ($featRows as $fr) {
                    $tvId = intval($fr['tcversion_id']);
                    $linkedTs = (string)($fr['linked_ts'] ?? '');
                    $linkedTsDisp = '';
                    if ($linkedTs !== '' && $linkedTs !== '0000-00-00 00:00:00') {
                        $linkedTsDisp = (string)localize_dateOrTimeStamp(
                            null, null, 'date_format', $linkedTs);
                    }
                    $linkedByVersion[$tvId][] = [
                        'feature_id' => intval($fr['feature_id']),
                        'tcversion_id' => $tvId,
                        'platform_id' => intval($fr['platform_id']),
                        'node_order' => intval($fr['node_order']),
                        'executed_qty' => intval($fr['executed_qty']),
                        'linked_ts' => $linkedTs,
                        'linked_ts_display' => $linkedTsDisp,
                    ];
                }
            }
            // newer-version hint (same query shape as manager method but scoped)
            $sql = "SELECT MAX(NHB.id) AS newest_tcversion_id, NHA.parent_id AS tc_id " .
                " FROM {$nh} NHA " .
                " JOIN {$tpv} T ON NHA.id = T.tcversion_id " .
                " JOIN {$tcv} TCVA ON TCVA.id = T.tcversion_id " .
                " JOIN {$nh} NHB ON NHB.parent_id = NHA.parent_id " .
                " JOIN {$tcv} TCVB ON TCVB.id = NHB.id AND TCVB.active = 1 " .
                " WHERE T.testplan_id = {$tplan_id} " .
                " AND NHA.parent_id IN ({$tcList}) AND NHB.id > NHA.id " .
                " GROUP BY NHA.parent_id";
            $nr = $db->fetchRowsIntoMap($sql, 'tc_id');
            if (!is_null($nr)) {
                foreach ($nr as $tcIdK => $rowN) {
                    // only a real hint when newest ACTIVE version > linked one
                    $newestVid = intval($rowN['newest_tcversion_id']);
                    $linkedMax = 0;
                    foreach ($versionsByTc[intval($tcIdK)] ?? [] as $vdef) {
                        if ($vdef['tcversion_id'] < $newestVid &&
                            isset($linkedByVersion[$vdef['tcversion_id']])) {
                            $linkedMax = max($linkedMax, $vdef['tcversion_id']);
                        }
                    }
                    if ($linkedMax > 0) {
                        $newestAvail[intval($tcIdK)] = $newestVid;
                    }
                }
            }
        }

        $tprojectMgr = new testproject($db);
        $tcaseMgr = new testcase($db);
        $hasCustomFields = false;
        $tcPrefix = (string)$tprojectMgr->getTestCasePrefix($tproject_id) .
            (string)config_get('testcase_cfg')->glue_character;

        foreach ($tcIds as $tid) {
            $vers = $versionsByTc[$tid] ?? [];
            $links = [];
            $maxLinkedVersion = 0;
            foreach ($vers as $vdef) {
                if (isset($linkedByVersion[$vdef['tcversion_id']])) {
                    $links = array_merge($links,
                        $linkedByVersion[$vdef['tcversion_id']]);
                    $maxLinkedVersion =
                        max($maxLinkedVersion, $vdef['tcversion_id']);
                }
            }
            // Issue #1126: testplan-design custom fields for every linked TC.
            // Legacy specview::addCustomFieldsToView() (lib/functions/specview.php
            // :1074-1095) built the ready-to-render input HTML through
            // testcase::html_table_of_custom_field_inputs(...,'testplan_design',
            // '_'.feature_id, feature_id, null, tproject_id). The input names
            // follow 'custom_field_<type>_<cfid>_<link_id>' so doSaveCustomFields
            // can group them by link_id (position 4 after explode('_')).
            foreach ($links as $li => $lk) {
                $cfHtml = (string)$tcaseMgr->html_table_of_custom_field_inputs(
                    intval($lk['tcversion_id']), null, 'testplan_design',
                    '_' . intval($lk['feature_id']), intval($lk['feature_id']),
                    null, $tproject_id);
                $links[$li]['custom_fields_html'] = $cfHtml;
                if (trim($cfHtml) !== '') {
                    $hasCustomFields = true;
                }
            }
            usort($vers, function ($a, $b) { return $b['version'] <=> $a['version']; });
            $items[] = [
                'tc_id' => $tid,
                'name' => (string)$tcRows[$tid]['name'],
                'node_order' => intval($tcRows[$tid]['node_order']),
                'versions' => $vers,
                'links' => $links,
                'newest_available' => $newestAvail[$tid] ?? 0,
            ];
        }
        // external ids come from tcversions.tc_external_id - refetch cheaply
        $sql = "SELECT NHTCV.parent_id AS tc_id, MIN(TCVA.tc_external_id) AS ext_id " .
            " FROM {$tcv} TCVA JOIN {$nh} NHTCV ON NHTCV.id = TCVA.id " .
            " WHERE NHTCV.parent_id IN ({$tcList}) GROUP BY NHTCV.parent_id";
        $extRows = $db->fetchRowsIntoMap($sql, 'tc_id');
        foreach ($items as $ix => $it) {
            $extId = intval($extRows[$it['tc_id']]['ext_id'] ?? 0);
            $items[$ix]['full_external_id'] = $tcPrefix . $extId;
        }
    }

    $platSet = $tplanMgr->getPlatforms($tplan_id);
    $platforms = [];
    if (!is_null($platSet)) {
        foreach ($platSet as $p) {
            $platforms[] = ['id' => intval($p['id']), 'name' => (string)$p['name']];
        }
    }

    out([
        'status' => 'ok',
        'container' => [
            'id' => $container_id,
            'name' => $containerName,
            'node_type' => $nodeType,
        ],
        'mode' => ($nodeType === 'suite' ? 'normal' : 'req_coverage'),
        'items' => $items,
        'platforms' => $platforms,
        'rights' => $rights,
        'has_custom_fields' => $hasCustomFields,
    ]);
}

// ---------------------------------------------------------------------------
// POST /planaddtc/savecustomfields
// body: {tproject_id,tplan_id, custom_fields:{inputName:value,...}}
// Mirrors legacy planAddTC.php doSaveCustomFields() (:715-778): group the
// submitted 'custom_field_<type>_<cfid>_<link_id>' inputs by link_id
// (testplan_tcversions.id = explode('_') position 4) and persist each subset
// through cfield_mgr::testplan_design_values_to_db() (:2289).
// ---------------------------------------------------------------------------
if ($method === 'POST' && count($segments) === 2 &&
    $segments[0] === 'planaddtc' && $segments[1] === 'savecustomfields') {
    $body = getBody();
    $tplanMgr = new testplan($db);
    list($tproject_id, $tplan_id, $tplanInfo) = planAddTcNeedCtx($body, $tplanMgr);
    $rights = planAddTcRights($user, $db, $tproject_id, $tplan_id);
    if (!$rights['canPlan']) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $userInput = (array)($body['custom_fields'] ?? []);
    $tcaseMgr = new testcase($db);
    $cf_prefix = $tcaseMgr->cfield_mgr->get_name_prefix();
    $len_cfp = tlStringLen($cf_prefix);
    $cf_nodeid_pos = 4; // legacy planAddTC.php doSaveCustomFields()

    $nodeid_array_cfnames = [];
    foreach ($userInput as $input_name => $value) {
        if (strncmp($input_name, $cf_prefix, $len_cfp) == 0) {
            $dummy = explode('_', $input_name);
            $linkId = intval($dummy[$cf_nodeid_pos] ?? 0);
            if ($linkId > 0) {
                $nodeid_array_cfnames[$linkId][] = $input_name;
            }
        }
    }
    if (count($nodeid_array_cfnames) == 0) {
        http_response_code(422);
        out(['status' => 'error', 'message' => 'No custom fields submitted',
             'error_code' => 'NO_CF']);
    }

    // security: only persist links that actually belong to THIS plan
    $TLT = tlObject::getDBTables();
    $tpv = $TLT['testplan_tcversions'];
    $idList = implode(',', array_map('intval', array_keys($nodeid_array_cfnames)));
    $owned = $db->fetchColumnsIntoMap(
        "SELECT id FROM {$tpv} WHERE testplan_id = {$tplan_id} " .
        "AND id IN ({$idList})", 'id', 'id');
    $ownedSet = [];
    foreach ((array)$owned as $k => $v) {
        $ownedSet[intval($k)] = true;
    }

    $saved = 0;
    $skipped = 0;
    try {
        foreach ($nodeid_array_cfnames as $link_id => $customFieldsNames) {
            if (!isset($ownedSet[intval($link_id)])) {
                $skipped++;
                continue;
            }
            // subset of userInput for THIS link_id, exactly like legacy
            $cfvalues = [];
            foreach ($customFieldsNames as $cf) {
                $cfvalues[$cf] = $userInput[$cf];
            }
            $tcaseMgr->cfield_mgr->testplan_design_values_to_db(
                $cfvalues, null, intval($link_id));
            $saved++;
        }
    } catch (Throwable $e) {
        http_response_code(500);
        out(['status' => 'error', 'message' => $e->getMessage()]);
    }

    out(['status' => 'ok', 'saved' => $saved, 'skipped' => $skipped]);
}

// ---------------------------------------------------------------------------
// POST /planaddtc/save
// body: {tproject_id,tplan_id, add:{tcid:{platid:tcvid}},
//        remove:{tcid:{platid:tcvid}}, testerID?, build_id?, send_mail?}
// mirrors planAddTC.php doAddRemove -> addToTestPlan()/removeFromTestPlan()
// ---------------------------------------------------------------------------
if ($method === 'POST' && count($segments) === 2 &&
    $segments[0] === 'planaddtc' && $segments[1] === 'save') {
    $body = getBody();
    $tplanMgr = new testplan($db);
    list($tproject_id, $tplan_id, $tplanInfo) = planAddTcNeedCtx($body, $tplanMgr);
    $rights = planAddTcRights($user, $db, $tproject_id, $tplan_id);
    if (!$rights['canPlan']) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $add = (array)($body['add'] ?? []);
    $remove = (array)($body['remove'] ?? []);
    if (count($add) == 0 && count($remove) == 0) {
        http_response_code(422);
        out(['status' => 'error', 'message' => 'Nothing selected',
             'error_code' => 'NO_SELECTION']);
    }

    // normalize + validate every pair against the DB
    $TLT = tlObject::getDBTables();
    $nh = $TLT['nodes_hierarchy'];
    $tcv = $TLT['tcversions'];
    $tpv = $TLT['testplan_tcversions'];
    $exq = $TLT['executions'];

    function planAddTcNormalize($map) {
        $pairs = []; // [tcid, platid, tvid]
        foreach ((array)$map as $tcId => $plats) {
            $tcId = intval($tcId);
            foreach ((array)$plats as $platId => $tvId) {
                $pairs[] = [$tcId, intval($platId), intval($tvId)];
            }
        }
        return $pairs;
    }

    function planAddTcValidatePairs($db, $nh, $tcv, $pairs) {
        foreach ($pairs as $p) {
            list($tcId,, $tvId) = $p;
            $sql = "SELECT NHTCV.parent_id AS tc_id, TCVA.active " .
                " FROM {$tcv} TCVA JOIN {$nh} NHTCV ON NHTCV.id = TCVA.id " .
                " WHERE TCVA.id = {$tvId}";
            $row = $db->fetchRowsIntoMap($sql, 'tc_id');
            if (is_null($row) || intval($row[$tcId]['tc_id'] ?? 0) !== $tcId) {
                return false;
            }
        }
        return true;
    }

    // every test case must live inside the target project
    function planAddTcPairsInProject($db, $nh, $pairs, $tproject_id) {
        foreach ($pairs as $p) {
            list($tcId,,) = $p;
            if (!planAddTcInProject($db, $nh, intval($tcId), $tproject_id)) {
                return false;
            }
        }
        return true;
    }

    $addPairs = planAddTcNormalize($add);
    $remPairs = planAddTcNormalize($remove);
    if (!planAddTcValidatePairs($db, $nh, $tcv, $addPairs) ||
        !planAddTcValidatePairs($db, $nh, $tcv, $remPairs)) {
        http_response_code(400);
        out(['status' => 'error',
             'message' => 'Invalid test case/version combination']);
    }
    // no cross-project linking: both sets must belong to this project
    if (!planAddTcPairsInProject($db, $nh, $addPairs, $tproject_id) ||
        !planAddTcPairsInProject($db, $nh, $remPairs, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error',
             'message' => 'Test case does not belong to this project']);
    }

    // adds must target ACTIVE versions (legacy shows only active for adding)
    foreach ($addPairs as $p) {
        $tvId = $p[2];
        $act = $db->fetchFirstRowSingleColumn(
            "SELECT active FROM {$tcv} WHERE id = {$tvId}", 'active');
        if (intval($act) != 1) {
            http_response_code(400);
            out(['status' => 'error',
                 'message' => 'Cannot add an inactive test case version',
                 'error_code' => 'INACTIVE_VERSION']);
        }
    }

    // removing links that carry executions needs the dedicated right
    if (!$rights['canRemoveExecuted'] && count($remPairs) > 0) {
        $cond = [];
        foreach ($remPairs as $p) {
            $cond[] = "(E.tcversion_id = {$p[2]} AND E.platform_id = {$p[1]})";
        }
        $sql = "SELECT COUNT(*) AS qty FROM {$exq} E WHERE " .
            " E.testplan_id = {$tplan_id} AND (" . implode(' OR ', $cond) . ")";
        $execQty = intval($db->fetchFirstRowSingleColumn($sql, 'qty'));
        if ($execQty > 0) {
            http_response_code(403);
            out(['status' => 'error',
                 'message' => 'Some selected test cases are already executed; ' .
                     'removing them requires the ' .
                     '"testplan_unlink_executed_testcases" right',
                 'error_code' => 'EXECUTED_PRESENT']);
        }
    }

    $added = 0;
    $removed = 0;
    $addedFeatures = null;
    try {
        if (count($addPairs) > 0) {
            // drop pairs already linked (legacy filtered duplicates via
            // getFilteredLinkedVersions; blind re-link would dup features)
            $have = [];
            $dup = $db->fetchColumnsIntoMap("SELECT CONCAT(tcversion_id, '_', " .
                "COALESCE(platform_id,0)) AS k FROM {$tpv} " .
                "WHERE testplan_id = {$tplan_id}", 'k', 'k');
            foreach ((array)$dup as $k => $v) {
                $have[$k] = true;
            }
            $fresh = [];
            $itemsToLink = ['tcversion' => [], 'platform' => [], 'items' => []];
            foreach ($addPairs as $p) {
                list($tcId, $platId, $tvId) = $p;
                if (isset($have[$tvId . '_' . $platId])) {
                    continue;
                }
                $fresh[] = $p;
                $itemsToLink['tcversion'][$tcId] = $tvId;
                $itemsToLink['platform'][$platId] = $platId;
                $itemsToLink['items'][$tcId][$platId] = $tvId;
            }
            if (count($fresh) > 0) {
                $addedFeatures = $tplanMgr->link_tcversions($tplan_id,
                    $itemsToLink, intval($user->dbID));
            }
            $added = count($fresh);
        }
        if (count($remPairs) > 0) {
            $itemsToUnlink = ['tcversion' => [], 'platform' => [], 'items' => []];
            foreach ($remPairs as $p) {
                list($tcId, $platId, $tvId) = $p;
                $itemsToUnlink['tcversion'][$tcId] = $tvId;
                $itemsToUnlink['platform'][$platId] = $platId;
                $itemsToUnlink['items'][$tcId][$platId] = $tvId;
            }
            $tplanMgr->unlink_tcversions($tplan_id, $itemsToUnlink);
            $removed = count($remPairs);
        }
    } catch (Throwable $e) {
        http_response_code(500);
        out(['status' => 'error', 'message' => $e->getMessage()]);
    }

    // optional tester assignment on newly created features
    // (legacy addToTestPlan(): testerID + build_id [+ send_mail])
    $assigned = 0;
    $testerID = intval($body['testerID'] ?? 0);
    $buildID = intval($body['build_id'] ?? 0);
    $sendMail = !empty($body['send_mail']);
    if ($testerID > 0 && $buildID > 0 && !is_null($addedFeatures) &&
        count($addedFeatures) > 0) {
        try {
            $statusMap = $tplanMgr->assignment_mgr->get_available_status();
            $typesMap = $tplanMgr->assignment_mgr->get_available_types();
            $getOpt = ['outputFormat' => 'map', 'addIfNull' => true];
            $platformSet = $tplanMgr->getPlatforms($tplan_id, $getOpt);
            $features2 = ['add' => []];
            // legacy planAddTC.php:1046-1048 also feeds tcase_id/tcversion_id
            // to send_mail_to_testers() (Issue #1920)
            $tvToTc = array_flip($itemsToLink['tcversion']);
            foreach ($addedFeatures as $platId => $tcversionInfo) {
                foreach ($tcversionInfo as $tvId => $featureId) {
                    $features2['add'][$featureId]['user_id'] = $testerID;
                    $features2['add'][$featureId]['type'] =
                        $typesMap['testcase_execution']['id'];
                    $features2['add'][$featureId]['status'] =
                        $statusMap['open']['id'];
                    $features2['add'][$featureId]['assigner_id'] =
                        intval($user->dbID);
                    $features2['add'][$featureId]['build_id'] = $buildID;
                    $features2['add'][$featureId]['creation_ts'] =
                        $db->db_now();
                    $features2['add'][$featureId]['platform_name'] =
                        $platformSet[$platId] ?? '';
                    $features2['add'][$featureId]['tcase_id'] =
                        intval($tvToTc[$tvId] ?? 0);
                    $features2['add'][$featureId]['tcversion_id'] =
                        intval($tvId);
                }
            }
            if (count($features2['add']) > 0) {
                // assign() takes the INNER feature map (legacy planAddTC.php:1064
                // unwraps 'add' first) and RETURNS the INSERTs executed, so
                // tester_assigned_features reports rows written, not intent
                // (Issue #1922)
                $written = $tplanMgr->assignment_mgr->assign($features2['add']);
                $assigned = is_array($written) ? count($written) : 0;
            }
        } catch (Throwable $e) {
            // linking succeeded; report the assignment failure softly
            $assigned = -1;
        }
    }
        // send mail if requested (legacy behavior).
        // Legacy addToTestPlan() only mails when the assignment above actually
        // produced features to notify (testerID > 0, $called keys);
        // $features2 is undefined otherwise (Issue #1920).
        if ($sendMail && !empty($features2['add'])) {
            try {
                // from api/plans/ two levels up is the repo root (Issue #1920)
                require_once dirname(__FILE__) . '/../../lib/plan/planAddTC.php';
                $tcaseMgr = new testcase($db);
                $tprojMgr = new testproject($db);
                $tprojInfo = $tprojMgr->get_by_id($tproject_id);
                $guiObj = new stdClass();
                $guiObj->testPlanName = $tplanInfo['name'] ?? '';
                $guiObj->testCasePrefix = $tprojInfo['prefix'] ?? '';
                $argsObj = new stdClass();
                $argsObj->userID = intval($user->dbID);
                $argsObj->testerID = $testerID;
                $argsObj->tproject_id = $tproject_id;
                $argsObj->tproject_name = $tprojInfo['name'] ?? '';
                $argsObj->tplan_id = $tplan_id;
                $argsObj->build_id = $buildID;
                $argsObj->send_mail = true;
                send_mail_to_testers($db, $tcaseMgr, $guiObj, $argsObj, $features2['add'], 'add');
            } catch (Throwable $e) {
                // ignore mail errors
            }
        }


    out([
        'status' => 'ok',
        'added' => $added,
        'removed' => $removed,
        'tester_assigned_features' => $assigned,
    ]);
}

// ---------------------------------------------------------------------------
// POST /planaddtc/reorder
// body: {tplan_id, order:{tcversion_id:node_order}}
// legacy doReorder -> testplan::setExecutionOrder()
// ---------------------------------------------------------------------------
if ($method === 'POST' && count($segments) === 2 &&
    $segments[0] === 'planaddtc' && $segments[1] === 'reorder') {
    $body = getBody();
    $tplanMgr = new testplan($db);
    list($tproject_id, $tplan_id, $tplanInfo) = planAddTcNeedCtx($body, $tplanMgr);
    if (!planAddTcRights($user, $db, $tproject_id, $tplan_id)['canPlan']) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }
    $order = [];
    foreach ((array)($body['order'] ?? []) as $tvId => $ord) {
        $tvId = intval($tvId);
        if ($tvId > 0) {
            $order[$tvId] = intval($ord);
        }
    }
    if (count($order) == 0) {
        http_response_code(422);
        out(['status' => 'error', 'message' => 'No execution order provided',
             'error_code' => 'NO_SELECTION']);
    }
    $tplanMgr->setExecutionOrder($tplan_id, $order);
    out(['status' => 'ok', 'updated' => count($order)]);
}

// ---------------------------------------------------------------------------
// POST /planaddtc/save-platform  (Issue #1129)
// body: {tproject_id,tplan_id, platforms:{<feature_id>:<platform_id>, ...}}
// Mirrors legacy planAddTC.php doSavePlatforms() (:791-800) which ran
// testplan::changeLinkedTCVersionsPlatform(tplan_id, 0, platform, tcversion)
// (:3603-3626): it updates testplan_tcversions.platform_id AND moves the
// link's executions.platform_id to the new platform. The legacy manager
// method filtered on platform_id=0 (assign to unplatformed links); keying on
// the exact testplan_tcversions rows lets us also REASSIGN an already-set
// platform (any old -> any new) while keeping the same two-statement effect.
// Already-linked rows are identified by testplan_tcversions.id = feature_id
// (the same id the legacy template used as feature2fix[] key).
// ---------------------------------------------------------------------------
if ($method === 'POST' && count($segments) === 2 &&
    $segments[0] === 'planaddtc' && $segments[1] === 'save-platform') {
    $body = getBody();
    $tplanMgr = new testplan($db);
    list($tproject_id, $tplan_id, $tplanInfo) = planAddTcNeedCtx($body, $tplanMgr);
    $rights = planAddTcRights($user, $db, $tproject_id, $tplan_id);
    if (!$rights['canPlan']) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $input = (array)($body['platforms'] ?? []);
    // feature_id => new platform_id
    $targets = [];
    foreach ($input as $featureId => $platId) {
        $featureId = intval($featureId);
        $platId = intval($platId);
        if ($featureId > 0 && $platId >= 0) {
            $targets[$featureId] = $platId;
        }
    }
    if (count($targets) == 0) {
        http_response_code(422);
        out(['status' => 'error', 'message' => 'No platform changes provided',
             'error_code' => 'NO_SELECTION']);
    }

    $TLT = tlObject::getDBTables();
    $tpv = $TLT['testplan_tcversions'];
    $exq = $TLT['executions'];

    // only rows that really belong to THIS plan
    $idList = implode(',', array_map('intval', array_keys($targets)));
    $owned = [];
    $rows = $db->fetchRowsIntoMap("SELECT id, tcversion_id, platform_id " .
        "FROM {$tpv} WHERE testplan_id = {$tplan_id} AND id IN ({$idList})", 'id');
    if (!is_null($rows)) {
        foreach ($rows as $fid => $r) {
            $owned[intval($fid)] = [
                'tcversion_id' => intval($r['tcversion_id']),
                'platform_id' => intval($r['platform_id']),
            ];
        }
    }

    // target platforms must be linked to this plan (0 = "none" always allowed)
    // legacy options came from tlPlatform::getLinkedToTestplan() (:678-686)
    $platSet = $tplanMgr->getPlatforms($tplan_id);
    $allowed = [0 => true];
    foreach ((array)$platSet as $p) {
        $allowed[intval($p['id'] ?? 0)] = true;
    }

    $changed = [];
    foreach ($targets as $featureId => $platId) {
        if (!isset($owned[$featureId])) {
            continue; // ignore links not in this plan
        }
        if ($platId != 0 && !isset($allowed[$platId])) {
            http_response_code(400);
            out(['status' => 'error', 'message' =>
                'Platform not linked to this test plan',
                'error_code' => 'INVALID_PLATFORM']);
        }
        if ($platId === $owned[$featureId]['platform_id']) {
            continue; // unchanged
        }
        $changed[$featureId] = $platId;
    }
    if (count($changed) == 0) {
        out(['status' => 'ok', 'updated' => 0, 'skipped' => count($targets)]);
    }

    // moving a link that already carries executions follows the sibling
    // removal guard: it needs the "testplan_unlink_executed_testcases" right.
    if (!$rights['canRemoveExecuted']) {
        $cond = [];
        foreach ($changed as $featureId => $platId) {
            $tvId = $owned[$featureId]['tcversion_id'];
            $oldP = $owned[$featureId]['platform_id'];
            $cond[] = "(E.tcversion_id = {$tvId} AND E.platform_id = {$oldP})";
        }
        $sql = "SELECT COUNT(*) AS qty FROM {$exq} E WHERE " .
            " E.testplan_id = {$tplan_id} AND (" . implode(' OR ', $cond) . ")";
        $execQty = intval($db->fetchFirstRowSingleColumn($sql, 'qty'));
        if ($execQty > 0) {
            http_response_code(403);
            out(['status' => 'error',
                 'message' => 'Some selected test cases are already executed; ' .
                     'changing their platform requires the ' .
                     '"testplan_unlink_executed_testcases" right',
                 'error_code' => 'EXECUTED_PRESENT']);
        }
    }

    $updated = 0;
    try {
        foreach ($changed as $featureId => $newPlat) {
            $tvId = $owned[$featureId]['tcversion_id'];
            $oldPlat = $owned[$featureId]['platform_id'];
            // 1) the link itself (legacy testplan_tcversions statement)
            $db->exec_query("UPDATE {$tpv} SET platform_id = {$newPlat} " .
                "WHERE id = {$featureId} AND testplan_id = {$tplan_id}");
            // 2) its executions follow the link to the new platform
            //    (legacy executions statement, scoped to the moved link)
            $db->exec_query("UPDATE {$exq} SET platform_id = {$newPlat} " .
                "WHERE testplan_id = {$tplan_id} AND tcversion_id = {$tvId} " .
                "AND platform_id = {$oldPlat}");
            $updated++;
        }
    } catch (Throwable $e) {
        http_response_code(500);
        out(['status' => 'error', 'message' => $e->getMessage()]);
    }

    out(['status' => 'ok', 'updated' => $updated]);
}

// ---------------------------------------------------------------------------
// Set Test Urgency (modernized planUrgency.php screen) - Refs #605
// legacy rights: checkRights() rightsAnd testplan_planning on every request
// ---------------------------------------------------------------------------

/**
 * Legacy planUrgency.php checkRights(): page AND all mutations live behind
 * "testplan_planning" (rightsAnd semantics -> no OR fallback).
 */
function urgencyRights($user, $db, $tproject_id) {
    return (bool)$user->hasRight($db, 'testplan_planning', $tproject_id);
}

function urgencyNeedCtx($body, $tplanMgr, $user, $db) {
    bffEnforceSession($db);
    $tplan_id = intval($body['tplan_id'] ?? ($_GET['tplan_id'] ?? 0));
    if ($tplan_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test plan id',
             'error_code' => 'NO_TPLAN']);
    }
    $info = $tplanMgr->get_by_id($tplan_id);
    $tproject_id = intval($info['testproject_id'] ?? $info['parent_id'] ?? 0);
    $supplied = intval($body['tproject_id'] ?? ($_GET['tproject_id'] ?? 0));
    if ($supplied > 0 && $supplied !== $tproject_id) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }
    if ($tproject_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test project id',
             'error_code' => 'NO_TPROJECT']);
    }
    $accessible = $user->getAccessibleTestPlans($db, $tproject_id, null,
        ['output' => 'mapfull', 'active' => null]);
    $allowed = [];
    foreach ((array)$accessible as $row) {
        $allowed[intval($row['id'] ?? 0)] = true;
    }
    if (!isset($allowed[$tplan_id])) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }
    return [$tproject_id, $tplan_id];
}

function urgencyPlanOwnsSuite($db, $tplan_id, $tsuite_id) {
    $tbl = tlObjectWithDB::getDBTables(['testplan_tcversions', 'nodes_hierarchy']);
    $sql = "SELECT COUNT(DISTINCT NSU.id) AS qty FROM {$tbl['testplan_tcversions']} TPTCV " .
           "JOIN {$tbl['nodes_hierarchy']} NHV ON NHV.id = TPTCV.tcversion_id " .
           "JOIN {$tbl['nodes_hierarchy']} NTC ON NTC.id = NHV.parent_id " .
           "JOIN {$tbl['nodes_hierarchy']} NSU ON NSU.id = NTC.parent_id " .
           "WHERE TPTCV.testplan_id = " . intval($tplan_id) .
           " AND NSU.id = " . intval($tsuite_id);
    foreach ((array)$db->get_recordset($sql) as $row) {
        return intval($row['qty'] ?? 0) > 0;
    }
    return false;
}

function urgencyPlanOwnsTcases($db, $tplan_id, $tcversionIds) {
    $ids = array_values(array_filter(array_map('intval', $tcversionIds)));
    if (count($ids) === 0) { return false; }
    $tbl = tlObjectWithDB::getDBTables(['testplan_tcversions']);
    $sql = "SELECT tcversion_id FROM {$tbl['testplan_tcversions']} " .
           "WHERE testplan_id = " . intval($tplan_id) .
           " AND tcversion_id IN (" . implode(',', $ids) . ")";
    $owned = [];
    foreach ((array)$db->get_recordset($sql) as $row) {
        $owned[intval($row['tcversion_id'] ?? 0)] = true;
    }
    foreach ($ids as $id) {
        if (!isset($owned[$id])) { return false; }
    }
    return true;
}

/**
 * Issue #1140: builds offered by the testUrgency "Assigned To" selector and
 * the build driving the user_assignments join.
 *
 * Legacy (lib/plan/planUrgency.php:114 + tlTestCaseFilterControl::init_setting_build)
 * offered ALL builds of the plan (plan_mode config keeps inactive/closed in,
 * config.inc.php:1933-1934), honoured a navigator-chosen build from
 * $_SESSION["<tplan_id>_stored_setting_build"] and fell back to the newest
 * build id when nothing was stored.
 *
 * Returns ['items' => [id, name, closed, active], 'default' => id,
 *          'current' => id] — current = requested id when it is a build of
 * this plan, else default. Default order: navigator-stored selection (legacy)
 * -> previous modern behaviour (alphabetically-first ACTIVE+OPEN build,
 * api/plans/index.php pre-#1140) -> first build. Build ids are scoped to the
 * plan's project (issue #503: builds.testproject_id).
 */
function urgencyBuilds(&$db, $tplan_id, $requested = 0) {
    $tplanMgr = new testplan($db);
    $raw = $tplanMgr->get_builds($tplan_id);
    $items = [];
    $ids = [];
    foreach ((array)$raw as $bid => $binfo) {
        $bid = intval($bid);
        if ($bid <= 0) { continue; }
        $ids[$bid] = $bid;
        $items[] = [
            'id' => $bid,
            'name' => (string)($binfo['name'] ?? ''),
            'active' => intval($binfo['active'] ?? 0),
            // get_builds() exposes 'is_open'; closed == !is_open
            'closed' => intval(empty($binfo['is_open'])),
        ];
    }

    // legacy navigator-stored selection (same key tlTestCaseFilterControl writes)
    $default = 0;
    $stored = intval($_SESSION[$tplan_id . '_stored_setting_build'] ?? 0);
    if ($stored > 0 && isset($ids[$stored])) {
        $default = $stored;
    }
    if ($default <= 0) {
        // pre-#1140 modern behaviour: alphabetically-first active+open build
        $actOpen = $tplanMgr->get_builds($tplan_id, 1, 1);
        foreach ((array)$actOpen as $bid => $binfo) {
            $bid = intval($bid);
            if ($bid > 0 && isset($ids[$bid])) { $default = $bid; break; }
        }
    }
    if ($default <= 0 && count($ids) > 0) {
        $default = intval(reset($ids));
    }

    $current = intval($requested);
    if ($current <= 0 || !isset($ids[$current])) {
        $current = $default;
    }

    return ['items' => $items, 'default' => $default, 'current' => $current];
}

/**
 * Issue #1141: platforms offered by the testUrgency platform selector and the
 * platform scoping the urgency grid.
 *
 * Legacy (lib/plan/planUrgency.php:46,112-115 + tlTestCaseFilterControl::
 * init_setting_platform, lib/functions/tlTestCaseFilterControl.class.php:1294-1302)
 * offered the plan's linked platforms plus an "Any" (0) option, honoured the
 * navigator-chosen platform stored in $_SESSION["<tplan_id>_stored_setting_platform"]
 * and fell back to it; platform_id 0 means "all platforms" (getSuiteUrgency
 * applies the filter only when > 0, testPlanUrgency.class.php:163-166).
 *
 * $requested === null means "not sent" -> fall back to the stored selection;
 * an explicit 0 selects "all platforms"; an unlinked positive id falls back to
 * the default. Returns ['items' => [id, name], 'default' => id, 'current' => id].
 */
function urgencyPlatforms(&$db, $tplan_id, $requested = null) {
    $tplanMgr = new testplan($db);
    $items = [];
    $ids = [];
    // getPlatforms() returns an indexed recordset; each record has id/name.
    foreach ((array)$tplanMgr->getPlatforms($tplan_id) as $pinfo) {
        $pid = intval($pinfo['id'] ?? 0);
        if ($pid <= 0) { continue; }
        $ids[$pid] = $pid;
        $items[] = ['id' => $pid, 'name' => (string)($pinfo['name'] ?? '')];
    }

    // legacy navigator-stored selection (same key tlTestCaseFilterControl writes)
    $default = 0;
    $stored = intval($_SESSION[$tplan_id . '_stored_setting_platform'] ?? 0);
    if ($stored > 0 && isset($ids[$stored])) {
        $default = $stored;
    }

    $current = $default;
    if (!is_null($requested)) {
        $requested = intval($requested);
        if ($requested === 0) {
            $current = 0;                       // explicit "all platforms"
        } elseif (isset($ids[$requested])) {
            $current = $requested;
        }
    }

    return ['items' => $items, 'default' => $default, 'current' => $current];
}

// GET /urgency?tproject_id=&tplan_id=
// context for the screen: accessible plans selector + suites of the active
// plan that have directly-linked test cases (setSuiteUrgency scope), with
// their current linked-tcversion urgency summary.
if ($method === 'GET' && count($segments) === 1 && $segments[0] === 'urgency') {
    bffEnforceSession($db);
    $tproject_id = intval($_GET['tproject_id'] ?? 0);
    if ($tproject_id <= 0) {
        $tproject_id = needTprojectId();
    }
    if (!urgencyRights($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $tplanMgr = new testPlanUrgency($db);

    $tplans = [];
    $rows = $user->getAccessibleTestPlans($db, $tproject_id, null,
        ['output' => 'mapfull', 'active' => null]);
    foreach ((array)$rows as $r) {
        $tplans[] = [
            'id' => intval($r['id']),
            'name' => (string)$r['name'],
            'active' => intval($r['active']),
            'is_public' => intval($r['is_public']),
        ];
    }

    $tplan_id = intval($_GET['tplan_id'] ?? 0);
    $tplanInfo = null;
    if ($tplan_id > 0) {
        $info = $tplanMgr->get_by_id($tplan_id);
        if (!is_null($info) && intval($info['parent_id']) == $tproject_id) {
            $tplanInfo = [
                'id' => intval($info['id']),
                'name' => (string)$info['name'],
                'active' => intval($info['active']),
                'is_open' => isset($info['is_open']) ? intval($info['is_open']) : 1,
            ];
        } else {
            $tplan_id = 0;
        }
    }
    if ($tplan_id <= 0 && count($tplans) > 0) {
        $tplan_id = intval($tplans[0]['id']);
        $info = $tplanMgr->get_by_id($tplan_id);
        $tplanInfo = [
            'id' => $tplan_id,
            'name' => (string)$info['name'],
            'active' => intval($info['active']),
            'is_open' => isset($info['is_open']) ? intval($info['is_open']) : 1,
        ];
    }

    // Suites holding DIRECTLY linked test cases - exactly the set
    // setSuiteUrgency() touches (tcversion.parent(testcase).parent(suite)).
    $suites = [];
    if ($tplan_id > 0) {
        // Accept filtered test case set
        $testCaseSet = null;
        if (isset($_GET['testcases']) && is_array($_GET['testcases'])) {
            $testCaseSet = array_values(array_filter(array_map('intval', $_GET['testcases'])));
        } elseif (isset($_GET['testcases'])) {
            $tc = trim((string)$_GET['testcases']);
            if ($tc !== '') {
                $parts = preg_split('/[\s,;\t]+/', $tc);
                $testCaseSet = array_values(array_filter(array_map('intval', $parts)));
            }
        }
        if (is_null($testCaseSet) && isset($_GET['testcases_to_show']) && is_array($_GET['testcases_to_show'])) {
            $testCaseSet = array_values(array_filter(array_map('intval', $_GET['testcases_to_show'])));
        }
        if (is_null($testCaseSet) && isset($_GET['form_token'])) {
            $ft = intval($_GET['form_token']);
            if ($ft > 0 && isset($_SESSION['plan_mode']) && is_array($_SESSION['plan_mode']) && isset($_SESSION['plan_mode'][$ft]) && isset($_SESSION['plan_mode'][$ft]['testcases_to_show'])) {
                $testCaseSet = array_values(array_filter(array_map('intval', (array)$_SESSION['plan_mode'][$ft]['testcases_to_show'])));
            } elseif ($ft > 0 && isset($_SESSION['edit_mode']) && is_array($_SESSION['edit_mode']) && isset($_SESSION['edit_mode'][$ft]) && isset($_SESSION['edit_mode'][$ft]['testcases_to_show'])) {
                $testCaseSet = array_values(array_filter(array_map('intval', (array)$_SESSION['edit_mode'][$ft]['testcases_to_show'])));
            }
        }
        $filterJoin = '';
        $filterWhere = '';
        if (!is_null($testCaseSet) && count($testCaseSet) > 0) {
            $filterWhere = ' AND NTC.id IN (' . implode(',', $testCaseSet) . ') ';
        }
        $tbl = tlObjectWithDB::getDBTables(
            ['testplan_tcversions', 'nodes_hierarchy']);
        $sql = " SELECT NSU.id AS tsuite_id, NSU.name AS tsuite_name," .
               " NSU.node_order, COUNT(DISTINCT NTC.id) AS tc_qty," .
               " COUNT(DISTINCT TPTCV.tcversion_id) AS tcv_qty," .
               " MIN(TPTCV.urgency) AS urg_min, MAX(TPTCV.urgency) AS urg_max" .
               " FROM {$tbl['testplan_tcversions']} TPTCV" .
               " JOIN {$tbl['nodes_hierarchy']} NHA" .
               " ON NHA.id = TPTCV.tcversion_id" .
               " JOIN {$tbl['nodes_hierarchy']} NTC" .
               " ON NTC.id = NHA.parent_id" .
               $filterJoin .
               " JOIN {$tbl['nodes_hierarchy']} NSU" .
               " ON NSU.id = NTC.parent_id" .
               " WHERE TPTCV.testplan_id = " . intval($tplan_id) .
               $filterWhere .
               " GROUP BY NSU.id, NSU.name, NSU.node_order" .
               " ORDER BY NSU.node_order";
        $rs = $db->fetchRowsIntoMap($sql, 'tsuite_id');
        foreach ((array)$rs as $sid => $s) {
            $suites[] = [
                'id' => intval($sid),
                'name' => (string)$s['tsuite_name'],
                'node_order' => intval($s['node_order']),
                'tc_qty' => intval($s['tc_qty']),
                'tcv_qty' => intval($s['tcv_qty']),
                // 0 == mixed urgencies among linked tcversions
                'urgency' =>
                    intval($s['urg_min']) === intval($s['urg_max'])
                        ? intval($s['urg_min']) : 0,
            ];
        }
    }

    $tproject_name = trim((string)($_SESSION['testprojectName'] ?? ''));
    if ($tproject_name === '') {
        $tproject_name = testproject::getName($db, $tproject_id);
    }

    // Issue #1140: build selector for the Assigned-To column.
    $buildSel = $tplan_id > 0 ?
        urgencyBuilds($db, $tplan_id, intval($_GET['build_id'] ?? 0))
        : ['items' => [], 'default' => 0, 'current' => 0];

    // Issue #1141: platform selector (legacy navigator platform setting).
    $platformSel = $tplan_id > 0 ?
        urgencyPlatforms($db, $tplan_id,
            array_key_exists('platform_id', $_GET) ? intval($_GET['platform_id']) : null)
        : ['items' => [], 'default' => 0, 'current' => 0];

    out([
        'status' => 'ok',
        'tproject' => ['id' => $tproject_id, 'name' => $tproject_name],
        'tplans' => $tplans,
        'tplan' => $tplanInfo,
        'suites' => $suites,
        'builds' => $buildSel['items'],
        'default_build_id' => $buildSel['default'],
        'build_id' => $buildSel['current'],
        'platforms' => $platformSel['items'],
        'default_platform_id' => $platformSel['default'],
        'platform_id' => $platformSel['current'],
        'rights' => ['canManage' => true],
    ]);
}

// GET /urgency/suite?tplan_id=&tsuite_id=[&platform_id=][&build_id=]
// test cases directly under one suite with their per-plan urgency,
// importance, computed priority level and tester assignments.
// Assignments are resolved against the build chosen by the screen's build
// selector (Issue #1140; legacy resolved them from the execution-tree
// session build setting - see urgencyBuilds()).
if ($method === 'GET' && count($segments) === 2 &&
    $segments[0] === 'urgency' && $segments[1] === 'suite') {
    list($tproject_id, $tplan_id) =
        urgencyNeedCtx($_GET, new testplan($db), $user, $db);
    if (!urgencyRights($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }
    $tsuite_id = intval($_GET['tsuite_id'] ?? 0);
    if ($tsuite_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid suite id',
             'error_code' => 'NO_SUITE']);
    }
    if (!urgencyPlanOwnsSuite($db, $tplan_id, $tsuite_id)) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Suite is not linked to this test plan',
             'error_code' => 'NO_SUITE']);
    }

    $tplanMgr = new testPlanUrgency($db);
    $platform_id = intval($_GET['platform_id'] ?? 0);

    // Issue #1140: build4testers comes from the screen's build selector
    // (an invalid/absent build_id falls back to the plan default - legacy
    // tlTestCaseFilterControl::init_setting_build behaves the same way).
    $buildSel = urgencyBuilds($db, $tplan_id, intval($_GET['build_id'] ?? 0));
    $build4testers = $buildSel['current'];

    $context = new stdClass();
    $context->tplan_id = $tplan_id;
    $context->tsuite_id = $tsuite_id;
    $context->tproject_id = $tproject_id;
    $context->platform_id = $platform_id;

    // Accept filtered test case set (navigator filter panel / session)
    $testCaseSet = null;
    if (isset($_GET['testcases']) && is_array($_GET['testcases'])) {
        $testCaseSet = array_values(array_filter(array_map('intval', $_GET['testcases'])));
    } elseif (isset($_GET['testcases'])) {
        $tc = trim((string)$_GET['testcases']);
        if ($tc !== '') {
            $parts = preg_split('/[\s,;\t]+/', $tc);
            $testCaseSet = array_values(array_filter(array_map('intval', $parts)));
        }
    }
    if (is_null($testCaseSet) && isset($_GET['testcases_to_show']) && is_array($_GET['testcases_to_show'])) {
        $testCaseSet = array_values(array_filter(array_map('intval', $_GET['testcases_to_show'])));
    }
    if (is_null($testCaseSet) && isset($_GET['form_token'])) {
        $ft = intval($_GET['form_token']);
        if ($ft > 0 && isset($_SESSION['plan_mode']) && is_array($_SESSION['plan_mode']) && isset($_SESSION['plan_mode'][$ft]) && is_array($_SESSION['plan_mode'][$ft]) && isset($_SESSION['plan_mode'][$ft]['testcases_to_show'])) {
            $testCaseSet = array_values(array_filter(array_map('intval', (array)$_SESSION['plan_mode'][$ft]['testcases_to_show'])));
        } elseif ($ft > 0 && isset($_SESSION['edit_mode']) && is_array($_SESSION['edit_mode']) && isset($_SESSION['edit_mode'][$ft]) && is_array($_SESSION['edit_mode'][$ft]) && isset($_SESSION['edit_mode'][$ft]['testcases_to_show'])) {
            $testCaseSet = array_values(array_filter(array_map('intval', (array)$_SESSION['edit_mode'][$ft]['testcases_to_show'])));
        }
    }
    $filters = null;
    if (!is_null($testCaseSet) && count($testCaseSet) > 0) {
        $filters = ['testcases' => $testCaseSet];
    }

    $raw = $tplanMgr->getSuiteUrgency(
        $context,
        ['build4testers' => $build4testers],
        $filters
    );

    // CUMULATIVE map: tcversion_id => [row per platform]; merge to one UI row
    $items = [];
    foreach ((array)$raw as $tcversion_id => $rowsSet) {
        if (!is_array($rowsSet) || count($rowsSet) == 0) {
            continue;
        }
        $first = reset($rowsSet);
        $assigned = [];
        foreach ($rowsSet as $res) {
            $who = trim((string)($res['assigned_to'] ?? ''));
            if ($who !== '' && !in_array($who, $assigned)) {
                $assigned[] = $who;
            }
        }
        $urgencies = [];
        foreach ($rowsSet as $res) {
            $urgencies[intval($res['urgency'])] = true;
        }
        $urgency = count($urgencies) === 1 ? intval($first['urgency'])
                                           : max(array_keys($urgencies));
        $importance = intval($first['importance']);
        $items[] = [
            'tcversion_id' => intval($tcversion_id),
            // Issue #1144: tree position of the test case inside the suite
            // (nodes_hierarchy.node_order - legacy getSuiteUrgency()
            // ORDER BY NHB.node_order). Carried through so the grid can
            // render in suite tree order, not tcversion_id order.
            'node_order' => intval($first['node_order']),
            'testcase_id' => intval($first['testcase_id']),
            'name' => (string)$first['name'],
            'tcprefix' => (string)$first['tcprefix'],
            'tc_external_id' => intval($first['tc_external_id']),
            'fullExternalId' =>
                (string)$first['tcprefix'] . (string)$first['tc_external_id'],
            'urgency' => $urgency,
            'importance' => $importance,
            'priority_level' => priority_to_level($importance * $urgency),
            'priority_value' => $importance * $urgency,
            'assigned_to' => implode(', ', $assigned),
            'platform_qty' => count($rowsSet),
        ];
    }

    // Issue #1144: mirror legacy getSuiteUrgency() ORDER BY NHB.node_order —
    // rows must follow the suite tree order (drag-drop reorders included),
    // not tcversion_id (insertion) order. tcversion_id is only the
    // deterministic tie-breaker for equal node_order values.
    usort($items, function ($a, $b) {
        return [$a['node_order'], $a['tcversion_id']]
           <=> [$b['node_order'], $b['tcversion_id']];
    });

    out([
        'status' => 'ok',
        'items' => $items,
        'build4testers' => $build4testers,
    ]);
}

// POST /urgency/suite  body: {tplan_id[, tproject_id], tsuite_id, urgency}
// legacy doProcess() suite branch -> setSuiteUrgency()
if ($method === 'POST' && count($segments) === 2 &&
    $segments[0] === 'urgency' && $segments[1] === 'suite') {
    $body = getBody();
    list($tproject_id, $tplan_id) = urgencyNeedCtx($body, new testplan($db), $user, $db);
    if (!urgencyRights($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }
    $tsuite_id = intval($body['tsuite_id'] ?? 0);
    $urgency = intval($body['urgency'] ?? 0);
    if ($tsuite_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid suite id',
             'error_code' => 'NO_SUITE']);
    }
    if (!in_array($urgency, [LOW, MEDIUM, HIGH], true)) {
        http_response_code(422);
        out(['status' => 'error', 'message' => 'Invalid urgency value',
             'error_code' => 'BAD_URGENCY']);
    }
    if (!urgencyPlanOwnsSuite($db, $tplan_id, $tsuite_id)) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Suite is not linked to this test plan',
             'error_code' => 'NO_SUITE']);
    }
    $tplanMgr = new testPlanUrgency($db);
    $ret = $tplanMgr->setSuiteUrgency($tplan_id, $tsuite_id, $urgency);
    out([
        'status' => ($ret === OK || $ret === tl::OK) ? 'ok' : 'error',
        'feedback_type' => ($ret === OK || $ret === tl::OK) ? 'ok' : 'fail',
    ]);
}

// POST /urgency/tcases  body: {tplan_id[, tproject_id], items:{tcversion_id:urgency}}
// legacy doProcess() per-testcase branch -> setTestUrgency() loop
if ($method === 'POST' && count($segments) === 2 &&
    $segments[0] === 'urgency' && $segments[1] === 'tcases') {
    $body = getBody();
    list($tproject_id, $tplan_id) = urgencyNeedCtx($body, new testplan($db), $user, $db);
    if (!urgencyRights($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }
    $items = [];
    foreach ((array)($body['items'] ?? []) as $tvId => $urg) {
        $tvId = intval($tvId);
        $urg = intval($urg);
        if ($tvId > 0 && in_array($urg, [LOW, MEDIUM, HIGH], true)) {
            $items[$tvId] = $urg;
        }
    }
    if (count($items) == 0) {
        http_response_code(422);
        out(['status' => 'error', 'message' => 'No urgency changes provided',
             'error_code' => 'NO_SELECTION']);
    }
    if (!urgencyPlanOwnsTcases($db, $tplan_id, array_keys($items))) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Test cases are not linked to this test plan',
             'error_code' => 'NO_TESTCASE']);
    }
    $tplanMgr = new testPlanUrgency($db);
    $failed = 0;
    foreach ($items as $tvId => $urg) {
        $ret = $tplanMgr->setTestUrgency($tplan_id, $tvId, $urg);
        if (!($ret === OK || $ret === tl::OK)) {
            $failed++;
        }
    }
    out([
        'status' => $failed === 0 ? 'ok' : 'error',
        'updated' => count($items) - $failed,
        'failed' => $failed,
    ]);
}

// ---------------------------------------------------------------------------
// Update Linked Test Case Versions screen (modernized planUpdateTC.php)
// Refs #619
//
// Rights: legacy lib/plan/planUpdateTC.php checkRights() runs pageAccessCheck
// with rightsAnd = ['testplan_planning'], menu visibility is gated separately
// by testplan_update_linked_testcase_versions (aside.tpl). Same contract here:
// every route requires testplan_planning server-side.
// ---------------------------------------------------------------------------
function updTcRights($user, $db, $tproject_id) {
    return (bool)$user->hasRight($db, 'testplan_planning', $tproject_id);
}

function updTcNeedCtx($src, $user, $db) {
    $tplan_id = intval($src['tplan_id'] ?? 0);
    if ($tplan_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test plan id',
             'error_code' => 'NO_TPLAN']);
    }
    $tplanMgr = new testplan($db);
    $info = $tplanMgr->get_by_id($tplan_id);
    if (is_null($info)) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test plan id',
             'error_code' => 'NO_TPLAN']);
    }
    $tproject_id = intval($src['tproject_id'] ?? 0);
    if ($tproject_id <= 0) {
        $tproject_id = intval($info['parent_id']);
    } else if ($tproject_id !== intval($info['parent_id'])) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Test plan not in project',
             'error_code' => 'NO_TPROJECT']);
    }
    if ($tproject_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test project id',
             'error_code' => 'NO_TPROJECT']);
    }
    return [$tproject_id, $tplan_id];
}

// Issue #1168: navigator keyword filter dropped during modernization.
// Legacy lib/plan/planUpdateTC.php read filter_keywords +
// filter_keywords_filter_type from the plan-mode session and narrowed the
// linked set through getFilteredSpecView(). These helpers parse the same
// filter contract from the modern request (GET arrays / legacy comma form),
// resolve the allowed test-case id set and feed it to updTcItems().
function updTcFilterInts($key) {
    if (!array_key_exists($key, $_GET)) {
        return [];
    }
    $raw = $_GET[$key];
    $vals = is_array($raw) ? $raw : preg_split('/[\s,;\t]+/', (string)$raw);
    $out = [];
    foreach ((array)$vals as $v) {
        $v = intval($v);
        if ($v > 0) {
            $out[] = $v;
        }
    }
    return array_values(array_unique($out));
}

function updTcFilterStr($key, $default = '') {
    if (!array_key_exists($key, $_GET)) {
        return $default;
    }
    $raw = $_GET[$key];
    if (is_array($raw)) {
        $raw = reset($raw);
    }
    return trim((string)$raw);
}

// Project-scoped keyword catalogue for the screen's filter panel.
function updTcProjectKeywords($db, $tproject_id) {
    $kwTable = tlObject::getDBTables()['keywords'];
    $rows = $db->fetchRowsIntoMap(
        "SELECT id, keyword FROM {$kwTable}" .
        " WHERE testproject_id = " . intval($tproject_id) .
        " ORDER BY keyword", 'id');
    $out = [];
    foreach ((array)$rows as $id => $r) {
        $out[] = ['id' => intval($id), 'keyword' => (string)$r['keyword']];
    }
    return $out;
}

// Test-case ids of the project carrying the selected keywords (Or/And). Mirrors
// the treeMenu.inc.php testcase_keywords join used by the legacy filter.
function updTcKeywordTcIds($db, $tproject_id, $keywords, $kwType) {
    $keywords = array_values(array_unique(array_filter(array_map('intval',
        (array)$keywords), function ($v) { return $v > 0; })));
    if (!count($keywords)) {
        return null;
    }
    $TLT = tlObject::getDBTables();
    $nh = $TLT['nodes_hierarchy'];
    $tck = $TLT['testcase_keywords'];
    $nt = planAddTcNodeTypes($db);
    $kwList = implode(',', $keywords);
    $sql = "WITH RECURSIVE sub AS ( " .
        " SELECT id AS node_id FROM {$nh} WHERE id = " . intval($tproject_id) .
        " UNION ALL " .
        " SELECT NH.id FROM {$nh} NH JOIN sub S ON NH.parent_id = S.node_id ) " .
        " SELECT TK.testcase_id AS tc_id, COUNT(DISTINCT TK.keyword_id) AS hits " .
        " FROM {$tck} TK JOIN sub S ON S.node_id = TK.testcase_id " .
        " JOIN {$nh} NHTC ON NHTC.id = TK.testcase_id " .
        " WHERE NHTC.node_type_id = " . intval($nt['testcase']) .
        " AND TK.keyword_id IN ({$kwList}) GROUP BY TK.testcase_id";
    $rows = $db->fetchRowsIntoMap($sql, 'tc_id');
    $need = ($kwType === 'And') ? count($keywords) : 1;
    $out = [];
    foreach ((array)$rows as $tcId => $r) {
        if (intval($r['hits']) >= $need) {
            $out[] = intval($tcId);
        }
    }
    return $out;
}

// Explicit filtered test-case set (navigator "testcases"/"testcases_to_show"
// query or the legacy plan_mode/edit_mode session slot), same contract as the
// testUrgency port in #1142. Returns null when the caller sent no set.
function updTcRequestedTcSet() {
    $parse = function ($raw) {
        $vals = is_array($raw) ? $raw : preg_split('/[\s,;\t]+/', (string)$raw);
        return array_values(array_filter(array_map('intval', (array)$vals),
            function ($v) { return $v > 0; }));
    };
    foreach (['testcases', 'testcases_to_show'] as $k) {
        if (isset($_GET[$k])) {
            $set = $parse($_GET[$k]);
            // same contract as #1142: an empty set means "no filter", not
            // "filter everything out"
            return count($set) ? $set : null;
        }
    }
    if (isset($_GET['form_token'])) {
        $ft = intval($_GET['form_token']);
        if ($ft > 0) {
            foreach (['plan_mode', 'edit_mode'] as $mode) {
                if (isset($_SESSION[$mode][$ft]['testcases_to_show'])) {
                    $set = $parse($_SESSION[$mode][$ft]['testcases_to_show']);
                    return count($set) ? $set : null;
                }
            }
        }
    }
    return null;
}

/**
 * All linked tcversions of the plan (optionally of ONE test case), each with
 * its available ACTIVE target versions (siblings != linked), execution count
 * on the linked version and suite placement. Mirrors what legacy
 * processTestPlan()/processTestSuite()/tideUpForGUI() fed into the Smarty view.
 * $allowedTcIds (Issue #1168) restricts the set to the navigator filter; null
 * means no filter, an empty array means the filter matched nothing.
 */
function updTcItems($db, $tplan_id, $tcprefix, $allowedTcIds = null)
{
    $tbl = tlObjectWithDB::getDBTables(
        ['testplan_tcversions', 'nodes_hierarchy', 'tcversions', 'executions']);

    if (!is_null($allowedTcIds) && !count($allowedTcIds)) {
        return [];
    }
    $restrict = is_null($allowedTcIds) ? '' :
        " AND NHA.parent_id IN (" .
        implode(',', array_map('intval', $allowedTcIds)) . ")";

    $sql = " SELECT T.tcversion_id AS linked_tcv," .
           " LVER.version AS linked_version, LVER.active AS linked_active," .
           " LVER.tc_external_id," .
           " NHA.parent_id AS tc_id, NHC.name AS tc_name," .
           " NTC.id AS tsuite_id, NTC.name AS tsuite_name," .
           " NSIB.id AS sib_tcv, V.version AS sib_version," .
           " V.active AS sib_active" .
           " FROM {$tbl['testplan_tcversions']} T" .
           " JOIN {$tbl['nodes_hierarchy']} NHA ON NHA.id = T.tcversion_id" .
           " JOIN {$tbl['nodes_hierarchy']} NHC ON NHC.id = NHA.parent_id" .
           " JOIN {$tbl['nodes_hierarchy']} NTC ON NTC.id = NHC.parent_id" .
           " JOIN {$tbl['tcversions']} LVER ON LVER.id = T.tcversion_id" .
           " LEFT JOIN {$tbl['nodes_hierarchy']} NSIB" .
           " ON NSIB.parent_id = NHA.parent_id AND NSIB.id <> T.tcversion_id" .
           " LEFT JOIN {$tbl['tcversions']} V ON V.id = NSIB.id" .
           " WHERE T.testplan_id = " . intval($tplan_id) . $restrict .
           " ORDER BY NTC.name, NHC.name";

    $rows = $db->get_recordset($sql);

    // executions on the LINKED versions inside this plan (informational)
    $execQty = [];
    $esql = " SELECT tcversion_id, COUNT(*) AS qty" .
            " FROM {$tbl['executions']}" .
            " WHERE testplan_id = " . intval($tplan_id) .
            " GROUP BY tcversion_id";
    foreach ((array)$db->get_recordset($esql) as $e) {
        $execQty[intval($e['tcversion_id'])] = intval($e['qty']);
    }

    $items = [];
    foreach ((array)$rows as $r) {
        $tcid = intval($r['tc_id']);
        if (!isset($items[$tcid])) {
            $extId = intval($r['tc_external_id']);
            $it = [
                'testcase_id' => $tcid,
                'name' => (string)$r['tc_name'],
                'fullExternalId' => $tcprefix . $extId,
                'tsuite_id' => intval($r['tsuite_id']),
                'tsuite_name' => (string)$r['tsuite_name'],
                'linked_tcversion_id' => intval($r['linked_tcv']),
                'linked_version' => intval($r['linked_version']),
                'linked_active' => intval($r['linked_active']),
                'executed_qty' => isset($execQty[intval($r['linked_tcv'])])
                    ? $execQty[intval($r['linked_tcv'])] : 0,
                'targets' => [],
                'newest_tcversion_id' => 0,
                'newest_version' => 0,
            ];
            $items[$tcid] = $it;
        }
        // collect ACTIVE sibling versions as update candidates
        // (legacy tideUpForGUI(): canUpdateVersion counts active versions)
        if (!is_null($r['sib_tcv']) && intval($r['sib_tcv']) > 0 &&
            intval($r['sib_active']) === 1) {
            $items[$tcid]['targets'][] = [
                'id' => intval($r['sib_tcv']),
                'version' => intval($r['sib_version']),
            ];
            if (intval($r['sib_tcv']) >
                $items[$tcid]['newest_tcversion_id']) {
                $items[$tcid]['newest_tcversion_id'] = intval($r['sib_tcv']);
                $items[$tcid]['newest_version'] =
                    intval($r['sib_version']);
            }
        }
    }

    // finalize: sort targets oldest -> newest, flag already-latest rows
    // EXACT legacy get_linked_and_newest_tcversions() semantics
    // (testplan.class.php): newest = MAX node id among ACTIVE siblings with
    // node id > linked id; updatable only if that candidate's VERSION number
    // is greater than the linked version number (id order != version order,
    // e.g. after imports). Keeps bulk preview == bulk action. Non-updatable
    // active siblings stay available as manual targets (tideUpForGUI parity).
    foreach ($items as $tcid => $it) {
        usort($items[$tcid]['targets'], function ($a, $b) {
            return $a['id'] <=> $b['id'];
        });
        $newestId = 0;
        $newestVer = 0;
        foreach ($items[$tcid]['targets'] as $t) {
            if ($t['id'] > $it['linked_tcversion_id'] &&
                $t['id'] > $newestId) {
                $newestId = intval($t['id']);
                $newestVer = intval($t['version']);
            }
        }
        $updatable = ($newestId > 0) &&
            ($it['linked_version'] < $newestVer);
        $items[$tcid]['newest_tcversion_id'] =
            $updatable ? $newestId : 0;
        $items[$tcid]['newest_version'] = $updatable ? $newestVer : 0;
        $items[$tcid]['is_latest'] = !$updatable;
    }

    return array_values($items);
}

// GET /update-linked?tproject_id=&tplan_id=
// screen context: accessible plans selector, suites holding linked test
// cases (with updatable counts) and the full linked-item detail set.
if ($method === 'GET' && count($segments) === 1 &&
    $segments[0] === 'update-linked') {
    // context-only mode (#624): tplan_id=0 with a valid tproject_id must
    // still deliver the plan picker payload instead of a dead-end 400
    $tplan_id = intval($_GET['tplan_id'] ?? 0);
    $tproject_id = intval($_GET['tproject_id'] ?? 0);
    if ($tplan_id <= 0) {
        if ($tproject_id <= 0) {
            http_response_code(400);
            out(['status' => 'error', 'message' => 'Invalid test project id',
                 'error_code' => 'NO_TPROJECT']);
        }
        $tprojMgr = new testproject($db);
        if (is_null($tprojMgr->get_by_id($tproject_id))) {
            http_response_code(400);
            out(['status' => 'error', 'message' => 'Invalid test project id',
                 'error_code' => 'NO_TPROJECT']);
        }
        if (!updTcRights($user, $db, $tproject_id)) {
            http_response_code(403);
            out(['status' => 'error', 'message' => 'No permission']);
        }
        $rows = $user->getAccessibleTestPlans($db, $tproject_id, null,
            ['output' => 'mapfull', 'active' => null]);
        $tplans = [];
        foreach ((array)$rows as $r) {
            $tplans[] = [
                'id' => intval($r['id']),
                'name' => (string)$r['name'],
                'active' => intval($r['active']),
                'is_public' => intval($r['is_public']),
            ];
        }
        $tproject_name = trim((string)($_SESSION['testprojectName'] ?? ''));
        if ($tproject_name === '') {
            $tproject_name = testproject::getName($db, $tproject_id);
        }
        out([
            'status' => 'ok',
            'tproject' => ['id' => $tproject_id, 'name' => $tproject_name],
            'tplans' => $tplans,
            'tplan' => null,
            'suites' => [],
            'items' => [],
            'linked_count' => 0,
            'filtered_count' => 0,
            'filter_active' => false,
            'filters' => [
                'keywords' => updTcProjectKeywords($db, $tproject_id),
                'selected_keywords' => [],
                'keywords_filter_type' => 'Or',
            ],
            'state' => 'pick',
        ]);
    }

    list($tproject_id, $tplan_id) = updTcNeedCtx($_GET, $user, $db);
    if (!updTcRights($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $tplanMgr = new testplan($db);

    $tplans = [];
    $rows = $user->getAccessibleTestPlans($db, $tproject_id, null,
        ['output' => 'mapfull', 'active' => null]);
    foreach ((array)$rows as $r) {
        $tplans[] = [
            'id' => intval($r['id']),
            'name' => (string)$r['name'],
            'active' => intval($r['active']),
            'is_public' => intval($r['is_public']),
        ];
    }

    $tplanInfo = null;
    $info = $tplanMgr->get_by_id($tplan_id);
    if (!is_null($info) && intval($info['parent_id']) == $tproject_id) {
        $tplanInfo = [
            'id' => intval($info['id']),
            'name' => (string)$info['name'],
            'active' => intval($info['active']),
        ];
    } else {
        $tplan_id = 0;
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Test plan not in project',
             'error_code' => 'BAD_TPLAN']);
    }

    // test case prefix (legacy initializeGui())
    $tcaseMgr = new testcase($db);
    $tcprefix = $tcaseMgr->tproject_mgr->getTestCasePrefix($tproject_id);
    $tcCfg = config_get('testcase_cfg');
    $tcprefix .= $tcCfg->glue_character;

    // Issue #1168: navigator keyword filter + optional filtered test-case set.
    $filterKeywords = updTcFilterInts('filter_keywords');
    if (!count($filterKeywords)) {
        // legacy single keyword dropdown -> OR set
        $filterKeywords = updTcFilterInts('keyword_id');
    }
    $kwType = (updTcFilterStr('filter_keywords_filter_type') === 'And')
        ? 'And' : 'Or';
    $kwTcIds = updTcKeywordTcIds($db, $tproject_id, $filterKeywords, $kwType);
    $reqSet = updTcRequestedTcSet();
    $allowedTcIds = $kwTcIds;
    if (!is_null($reqSet)) {
        $allowedTcIds = is_null($allowedTcIds)
            ? $reqSet
            : array_values(array_intersect($allowedTcIds, $reqSet));
    }
    $filterActive = !is_null($allowedTcIds);

    $items = updTcItems($db, $tplan_id, $tcprefix, $allowedTcIds);
    $linkedCount = intval($tplanMgr->getLinkedCount($tplan_id));

    // suite summary derived from the item set
    $suites = [];
    foreach ($items as $it) {
        $sid = $it['tsuite_id'];
        if (!isset($suites[$sid])) {
            $suites[$sid] = [
                'id' => $sid,
                'name' => $it['tsuite_name'],
                'tc_qty' => 0,
                'updatable_qty' => 0,
            ];
        }
        $suites[$sid]['tc_qty']++;
        if (!$it['is_latest']) {
            $suites[$sid]['updatable_qty']++;
        }
    }
    usort($suites, function ($a, $b) { return strnatcasecmp($a['name'], $b['name']); });

    // overall screen state (legacy messages)
    $state = 'ready';
    if ($linkedCount === 0) {
        $state = 'empty';          // lang_get('testplan_seems_empty')
    } else if (count($items) === 0 && $filterActive) {
        $state = 'nomatch';        // Issue #1168: filter matched no linked TC
    } else if (count($items) === 0) {
        $state = 'latest';         // lang_get('no_newest_version_of_linked_tcversions')
    }

    $tproject_name = trim((string)($_SESSION['testprojectName'] ?? ''));
    if ($tproject_name === '') {
        $tproject_name = testproject::getName($db, $tproject_id);
    }

    out([
        'status' => 'ok',
        'tproject' => ['id' => $tproject_id, 'name' => $tproject_name],
        'tplans' => $tplans,
        'tplan' => $tplanInfo,
        'suites' => array_values($suites),
        'items' => $items,
        'linked_count' => $linkedCount,
        'filtered_count' => count($items),
        'filter_active' => $filterActive,
        'filters' => [
            'keywords' => updTcProjectKeywords($db, $tproject_id),
            'selected_keywords' => $filterKeywords,
            'keywords_filter_type' => $kwType,
        ],
        'state' => $state,
        'rights' => [
            'canManage' => updTcRights($user, $db, $tproject_id),
            'menu_grant' =>
                (bool)$user->hasRight($db,
                    'testplan_update_linked_testcase_versions', $tproject_id),
        ],
    ]);
}

// POST /update-linked/selected  body: {tproject_id,tplan_id,items:{tc_id:new_tcv_id}}
// legacy doUpdate(): remap testplan_tcversions + executions +
// cfield_execution_values to the user-chosen new version.
// Server-side validation per pair (client form values are never trusted):
//   - the test case must still be linked to the plan
//   - the target must be an ACTIVE version of the SAME test case
if ($method === 'POST' && count($segments) === 2 &&
    $segments[0] === 'update-linked' && $segments[1] === 'selected') {
    $body = getBody();
    list($tproject_id, $tplan_id) = updTcNeedCtx($body, $user, $db);
    if (!updTcRights($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $req = [];
    foreach ((array)($body['items'] ?? []) as $tcid => $newTcv) {
        $tcid = intval($tcid);
        $newTcv = intval($newTcv);
        if ($tcid > 0 && $newTcv > 0) {
            $req[$tcid] = $newTcv;
        }
    }
    if (count($req) === 0) {
        http_response_code(422);
        out(['status' => 'error', 'message' => 'No selection provided',
             'error_code' => 'NO_SELECTION']);
    }

    $tbl = tlObjectWithDB::getDBTables(
        ['testplan_tcversions', 'nodes_hierarchy', 'tcversions',
         'executions', 'cfield_execution_values']);

    $updated = 0;
    $skipped = 0;
    foreach ($req as $tcid => $newTcv) {
        // current linked version of THIS test case in THIS plan
        $cur = $db->fetchFirstRow(
            " SELECT T.tcversion_id AS ltcv" .
            " FROM {$tbl['testplan_tcversions']} T" .
            " JOIN {$tbl['nodes_hierarchy']} NHA ON NHA.id = T.tcversion_id" .
            " WHERE T.testplan_id = " . intval($tplan_id) .
            " AND NHA.parent_id = " . intval($tcid));
        if (is_null($cur) || !isset($cur['ltcv'])) {
            $skipped++;
            continue;
        }
        $ltcv = intval($cur['ltcv']);
        if ($ltcv === $newTcv) {
            $skipped++;      // nothing to change
            continue;
        }
        // target must be an ACTIVE sibling version of the same test case
        $chk = $db->fetchFirstRow(
            " SELECT COUNT(*) AS q" .
            " FROM {$tbl['nodes_hierarchy']} NH" .
            " JOIN {$tbl['tcversions']} TV ON TV.id = NH.id" .
            " WHERE NH.parent_id = " . intval($tcid) .
            " AND NH.id = " . intval($newTcv) .
            " AND TV.active = 1");
        if (intval($chk['q']) === 0) {
            $skipped++;
            continue;
        }

        // legacy doUpdate(): three-table remap, old version read live above
        foreach ([$tbl['testplan_tcversions'], $tbl['executions'],
                  $tbl['cfield_execution_values']] as $table2update) {
            $sql = " UPDATE {$table2update}" .
                   " SET tcversion_id = " . intval($newTcv) .
                   " WHERE tcversion_id = " . intval($ltcv) .
                   " AND testplan_id = " . intval($tplan_id);
            $db->exec_query($sql);
        }
        $updated++;
    }

    out([
        'status' => 'ok',
        'updated' => $updated,
        'skipped' => $skipped,
        // legacy feedback lang_get('tplan_updated')
        'feedback_key' => 'tplan_updated',
    ]);
}

// POST /update-linked/latest  body: {tproject_id,tplan_id}
// legacy doBulkUpdateToLatest(): every linked tcversion whose newest ACTIVE
// version differs gets remapped across the same three tables.
if ($method === 'POST' && count($segments) === 2 &&
    $segments[0] === 'update-linked' && $segments[1] === 'latest') {
    $body = getBody();
    list($tproject_id, $tplan_id) = updTcNeedCtx($body, $user, $db);
    if (!updTcRights($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission']);
    }

    $tplanMgr = new testplan($db);
    $linkedItems = $tplanMgr->get_linked_items_id($tplan_id);
    if (is_null($linkedItems)) {
        // legacy: lang_get('no_testcase_available')
        out(['status' => 'ok', 'updated' => 0,
             'feedback_key' => 'no_testcase_available']);
    }

    $items = $tplanMgr->get_linked_and_newest_tcversions($tplan_id);
    // hoisted out of the per-item loop (#624 finding 5)
    $tbl = tlObjectWithDB::getDBTables(
        ['testplan_tcversions', 'executions', 'cfield_execution_values']);
    $qty = 0;
    foreach ((array)$items as $value) {
        if (intval($value['newest_tcversion_id']) !=
            intval($value['tcversion_id'])) {
            $newtcversion = intval($value['newest_tcversion_id']);
            $tcversionID = intval($value['tcversion_id']);
            foreach ($tbl as $table2update) {
                $sql = " UPDATE {$table2update}" .
                       " SET tcversion_id = " . intval($newtcversion) .
                       " WHERE tcversion_id = " . intval($tcversionID) .
                       " AND testplan_id = " . intval($tplan_id);
                $db->exec_query($sql);
            }
            $qty++;
        }
    }

    out([
        'status' => 'ok',
        'updated' => $qty,
        // legacy: all_versions_where_latest | num_of_updated
        'feedback_key' => $qty == 0 ? 'all_versions_where_latest'
                                    : 'num_of_updated',
    ]);
}

// ---------------------------------------------------------------------------
// Show Newest Test Case Versions screen (modernized newest_tcversions.php)
// Refs #643
//
// READ-ONLY screen, exactly like legacy lib/plan/newest_tcversions.php:
// for every test case linked to the plan whose LINKED version is older than
// the newest ACTIVE version, show linked vs newest + compare/design/history
// links. There is NO write operation on this screen in 1.9.20 (the actual
// "update" lives in planUpdateTC), so the BFF exposes a single GET.
//
// Rights: legacy checkRights() runs pageAccessCheck with rightsAnd =
// ['testplan_planning'] -> same contract here, server-side on every request.
// ---------------------------------------------------------------------------
function ntcvRights($user, $db, $tproject_id) {
    return (bool)$user->hasRight($db, 'testplan_planning', $tproject_id);
}

if ($method === 'GET' && count($segments) === 1 &&
    $segments[0] === 'newest-versions') {
    // context-only mode: tplan_id=0 with valid tproject_id still delivers the
    // plan picker payload (same contract as update-linked, see #624)
    $tplan_id = intval($_GET['tplan_id'] ?? 0);
    $tproject_id = intval($_GET['tproject_id'] ?? 0);

    if ($tproject_id <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test project id',
             'error_code' => 'NO_TPROJECT']);
    }
    $tprojMgr = new testproject($db);
    if (is_null($tprojMgr->get_by_id($tproject_id))) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test project id',
             'error_code' => 'NO_TPROJECT']);
    }
    if (!ntcvRights($user, $db, $tproject_id)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'No permission',
             'error_code' => 'NO_RIGHTS']);
    }

    $tplanMgr = new testplan($db);

    $tplans = [];
    $rows = $user->getAccessibleTestPlans($db, $tproject_id, null,
        ['output' => 'mapfull', 'active' => ACTIVE]);  // review #643 f2: legacy default filters inactive
    foreach ((array)$rows as $r) {
        if (!intval($r['active'])) { continue; }  // belt & braces
        $tplans[] = [
            'id' => intval($r['id']),
            'name' => (string)$r['name'],
            'active' => intval($r['active']),
            'is_public' => intval($r['is_public']),
        ];
    }

    $tcaseMgr = new testcase($db);
    $testcaseCfg = config_get('testcase_cfg');
    $prefix = $tcaseMgr->tproject_mgr->getTestCasePrefix($tproject_id) .
              $testcaseCfg->glue_character;

    $tproject_name = trim((string)($_SESSION['testprojectName'] ?? ''));
    if ($tproject_name === '') {
        $tproject_name = testproject::getName($db, $tproject_id);
    }

    if ($tplan_id <= 0) {
        out([
            'status' => 'ok',
            'state' => 'pick',
            'tproject' => ['id' => $tproject_id, 'name' => $tproject_name],
            'tplans' => $tplans,
            'tplan' => null,
            'tcprefix' => $prefix,
            'linked_count' => 0,
            'items' => [],
        ]);
    }

    $info = $tplanMgr->get_by_id($tplan_id);
    if (is_null($info) || intval($info['parent_id']) !== $tproject_id) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Test plan not in project',
             'error_code' => 'BAD_TPLAN']);
    }

    // legacy parity: get_linked_items_id()/get_linked_and_newest_tcversions()
    // return null (not []) when nothing matches - count(null) is fatal on
    // PHP 8 (see #528); cast to array like the legacy controller does now.
    $linkedItems = (array)$tplanMgr->get_linked_items_id($tplan_id);
    $linkedCount = count($linkedItems);

    $items = [];
    if ($linkedCount > 0) {
        $newestMap =
          (array)$tplanMgr->get_linked_and_newest_tcversions($tplan_id);
        if (count($newestMap) > 0) {
            // suite placement, same path building as legacy controller:
            // drop root node, append trailing separator
            $treeMgr = new tree($db);
            // get_full_path_verbose() takes its 1st arg by reference:
            // array_keys() result is not a variable (PHP 8 E_NOTICE)
            $newestKeys = array_keys($newestMap);
            $pathInfo = $treeMgr->get_full_path_verbose($newestKeys);
            foreach ($newestMap as $tcId => $tc) {
                $path = isset($pathInfo[$tcId]) ? $pathInfo[$tcId] : [];
                unset($path[0]);
                $path[] = '';
                $items[] = [
                    'tc_id' => intval($tc['tc_id']),
                    'tcversion_id' => intval($tc['tcversion_id']),
                    'newest_tcversion_id' =>
                        intval($tc['newest_tcversion_id']),
                    'tc_external_id' => intval($tc['tc_external_id']),
                    'name' => (string)$tc['name'],
                    'version' => intval($tc['version']),
                    'newest_version' => intval($tc['newest_version']),
                    'path' => implode(' / ', $path),
                ];
            }
        }
    }

    usort($items, function ($a, $b) {
        return $a['tc_id'] <=> $b['tc_id'];
    });

    out([
        'status' => 'ok',
        // pick | no-linked | all-current | ok  (legacy gui states)
        'state' => count($items) > 0 ? 'ok'
                 : ($linkedCount === 0 ? 'no-linked' : 'all-current'),
        'tproject' => ['id' => $tproject_id, 'name' => $tproject_name],
        'tplans' => $tplans,
        'tplan' => [
            'id' => intval($info['id']),
            'name' => (string)$info['name'],
            'active' => intval($info['active']),
        ],
        'tcprefix' => $prefix,
        'linked_count' => $linkedCount,
        'items' => $items,
    ]);
}

http_response_code(404);
out(['status' => 'error', 'message' => 'Not found']);
