<?php
/**
 * Execution History BFF API (read-only view)
 * URL: /api/execute/
 * Plain PHP, no framework, no compilation
 *
 * Mirrors lib/execute/execHistory.php (TestLink 1.9.20 - controller deleted in
 * Refs #1139 after the Refs #1138 parity verification; this API is the only
 * implementation now):
 * lists ALL executions of one test case (every version), filtered by the
 * test plans the current user can access, with notes, execution-level
 * custom fields, attachments and linked bugs per execution.
 *
 * Since #662 this API ALSO backs the modernized Execute Tests screen
 * (gui/templates/execute/execTest.html), mirroring the legacy
 * lib/execute/execNavigator.php + execSetResults.php flow:
 *   ?action=init      - context for one test plan: builds/platforms/grants
 *   ?action=tcList    - linked test case versions + latest exec status
 *   ?action=tcDetails - version details incl. steps + prior execution
 *   POST ?action=save - write an execution (status/notes/step results),
 *                       reusing legacy write_execution() from exec.inc.php
 *   POST ?action=linkBug   - link an issue to an execution (optionally bound
 *                            to a step), mirroring legacy bugAdd.php?user_action=link
 *   POST ?action=unlinkBug - remove a bug link (legacy bugDelete.php)
 */

require_once(__DIR__ . '/../../config.inc.php');
require_once('common.php');
require_once('exec.inc.php');
require_once('attachments.inc.php');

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

function out($data) { echo json_encode($data); exit; }

function getIntParam($key, $default = 0) {
    $v = $_GET[$key] ?? $default;
    return is_numeric($v) ? intval($v) : $default;
}

/**
 * Read the request payload of the Execute Tests save actions. Supports both
 * application/json bodies (legacy save calls) and multipart/form-data POSTs
 * (needed to carry attachment uploads). In multipart mode the step results
 * are transported as a JSON-encoded string field 'steps_json'.
 */
function execTestPayload() {
    $ct = strtolower(strval($_SERVER['CONTENT_TYPE'] ?? ''));
    if (strpos($ct, 'application/json') !== false) {
        $j = json_decode(file_get_contents('php://input'), true);
        return is_array($j) ? $j : [];
    }
    $p = $_POST;
    if (isset($p['steps_json'])) {
        $s = json_decode(strval($p['steps_json']), true);
        $p['steps'] = is_array($s) ? $s : [];
    }
    return $p;
}

$action = $_GET['action'] ?? '';

// ---------------------------------------------------------------------------
// GET ?action=history&tcase_id=N[&only_active_test_plans=0|1]
// Full execution set of the test case (all versions), same access rules as
// legacy execHistory.php: only executions belonging to test plans the user
// can access; optional filter to ACTIVE test plans only.
// ---------------------------------------------------------------------------
if ($action === 'history') {
    $tcaseId = getIntParam('tcase_id');
    if ($tcaseId <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid test case id']);
    }

    $tcaseMgr = new testcase($db);
    $tprojectMgr = new testproject($db);

    // owning test project (resolved through the hierarchy chain)
    $tables = tlObjectWithDB::getDBTables(array('nodes_hierarchy'));
    $owningProjectId = 0;
    $cur = $tcaseId;
    for ($i = 0; $i < 50 && $cur > 0; $i++) {
        $rs = $db->get_recordset(
            "SELECT id, parent_id FROM {$tables['nodes_hierarchy']} WHERE id = {$cur}");
        if (is_null($rs) || count($rs) == 0) { break; }
        if (intval($rs[0]['parent_id']) <= 0) {
            $owningProjectId = intval($rs[0]['id']);
            break;
        }
        $cur = intval($rs[0]['parent_id']);
    }
    if ($owningProjectId <= 0) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test case not found']);
    }
    $tprojectId = $owningProjectId;

    $basic = $tcaseMgr->tree_manager->get_node_hierarchy_info($tcaseId);
    if (is_null($basic)) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test case not found']);
    }
    $externalId = $tcaseMgr->getExternalID($tcaseId);
    // getExternalID() => [identity, prefix, glue, external_number]
    $extNum = is_array($externalId) ? intval(end($externalId)) : 0;
    $prefix = $tprojectMgr->getTestCasePrefix($tprojectId);
    $glue = config_get('testcase_cfg')->glue_character;

    // accessible test plans drive both the data set and the edit-notes grants
    // (same semantics as legacy init_args()/onlyActiveTestPlans checkbox;
    // 'active' => NULL means "no active filter", like legacy unchecked box)
    $onlyActive = getIntParam('only_active_test_plans', 0) > 0 ? 1 : null;
    $testPlanSet = (array)$user->getAccessibleTestPlans(
        $db, $tprojectId, null, array('active' => $onlyActive));

    $filters['testplan_id'] = null;
    $editNotesGrant = [];
    foreach ($testPlanSet as $rx) {
        $filters['testplan_id'][] = intval($rx['id']);
        $editNotesGrant[intval($rx['id'])] =
            $user->hasRight($db, 'exec_edit_notes', $tprojectId, intval($rx['id'])) ? 1 : 0;
    }

    $execSet = $tcaseMgr->getExecutionSet($tcaseId, null, $filters);

    $executions = [];
    $platformSet = [];
    $neverExecuted = true;

    if (!is_null($execSet) && count($execSet) > 0) {
        $neverExecuted = false;

        // executed platforms -> whether the platform column must be displayed
        // NOTE: getExecutedPlatforms() rows carry 'platform_id' and 'name'
        $rawPlatforms = $tcaseMgr->getExecutedPlatforms($tcaseId);
        if (!is_null($rawPlatforms)) {
            foreach ($rawPlatforms as $pl) {
                $pid = intval($pl['platform_id']);
                if ($pid > 0) {
                    $platformSet[$pid] = strval($pl['name']);
                }
            }
        }

        $resultsCfg = config_get('results');

        // issue tracker integration (bugs per execution), same gate as legacy
        $its = null;
        $info = $tprojectMgr->get_by_id($tprojectId);
        $bugMap = [];
        $useITS = !empty($info['issue_tracker_enabled'])
            && config_get('exec_cfg')->features->issue_tracker->enabled;
        if ($useITS) {
            try {
                $itMgr = new tlIssueTracker($db);
                $its = $itMgr->getInterfaceObject($tprojectId);
                unset($itMgr);
            } catch (Exception $e) {
                $its = null;
            }
        }

        $attachmentMgr = tlAttachmentRepository::create($db);

        foreach ($execSet as $tcversionId => $rows) {
            foreach ($rows as $ex) {
                $execId = intval($ex['execution_id']);
                $tplanIdEx = intval($ex['testplan_id']);

                // localized execution status (same source as legacy
                // localize_tc_status: lang_get('test_status_' . code_status))
                $statusCode = strval($ex['status']);
                $suffix = isset($resultsCfg['code_status'][$statusCode])
                    ? $resultsCfg['code_status'][$statusCode] : '';
                $statusLabel = ($suffix != '') ? lang_get('test_status_' . $suffix)
                                               : $statusCode;

                // execution-level custom fields
                $customFields = [];
                try {
                    $cfMap = $tcaseMgr->get_linked_cfields_at_execution(
                        intval($ex['tcversion_id']), $tcaseId, null,
                        $execId, $tplanIdEx, $tprojectId);
                    if (!is_null($cfMap)) {
                        foreach ($cfMap as $cf) {
                            $val = isset($cf['value']) ? $cf['value'] : null;
                            if (is_array($val)) { $val = implode(', ', $val); }
                            if ($val !== null && $val !== '') {
                                $customFields[] = [
                                    'label' => strval($cf['label']),
                                    'value' => (string)$val,
                                ];
                            }
                        }
                    }
                } catch (Exception $e) {
                    // no execution CF available - keep empty
                }

                // attachments of this execution
                $attachments = [];
                try {
                    $items = getAttachmentInfos($attachmentMgr, $execId, 'executions', true, 1);
                    if ($items) {
                        foreach ($items as $ai) {
                            $attachments[] = [
                                'id' => intval($ai['id']),
                                'title' => strval($ai['title']),
                                'file_name' => strval($ai['file_name']),
                                'file_size' => intval($ai['file_size']),
                                'download_url' =>
                                    '/api/attachments/index.php?action=download&id=' . intval($ai['id']),
                            ];
                        }
                    }
                } catch (Exception $e) {
                    // attachments not available - keep empty
                }

                // bugs linked to this execution
                $bugs = [];
                if ($useITS && !is_null($its)) {
                    try {
                        $dummy = get_bugs_for_exec($db, $its, $execId);
                        foreach ($dummy as $bugId => $bi) {
                            $bugs[] = [
                                'id' => strval($bugId),
                                'link_to_bts' => $bi['link_to_bts'],
                                'bug_url' => (string)$its->buildViewBugURL($bugId),
                                'tcstep_id' => intval($bi['tcstep_id'] ?? 0),
                                'step_number' => intval($bi['step_number'] ?? 0),
                            ];
                        }
                    } catch (Exception $e) {
                        // BTS not reachable - keep empty
                    }
                } else {
                    // graceful fallback: show raw bug strings when no BTS is configured
                    try {
                        $tables = tlObjectWithDB::getDBTables(
                            array('execution_bugs', 'tcsteps'));
                        $brs = $db->get_recordset(
                            "SELECT eb.bug_id, eb.tcstep_id, s.step_number " .
                            "FROM {$tables['execution_bugs']} eb " .
                            "LEFT JOIN {$tables['tcsteps']} s ON s.id = eb.tcstep_id " .
                            "WHERE eb.execution_id = {$execId}");
                        if (!is_null($brs)) {
                            foreach ($brs as $br) {
                                $bugs[] = [
                                    'id' => strval($br['bug_id']),
                                    'link_to_bts' => '',
                                    'tcstep_id' => intval($br['tcstep_id'] ?? 0),
                                    'step_number' => intval($br['step_number'] ?? 0),
                                ];
                            }
                        }
                    } catch (Exception $e) {
                        // ignore
                    }
                }

                $testerLogin = '';
                $testerName = '';
                if (!empty($ex['tester_login'])) {
                    $testerLogin = strval($ex['tester_login']);
                    $full = trim(strval($ex['tester_first_name']) . ' ' .
                                 strval($ex['tester_last_name']));
                    $testerName = ($full != '') ? $full : $testerLogin;
                }

                $executions[] = [
                    'execution_id' => $execId,
                    'tcversion_id' => intval($ex['tcversion_id']),
                    'tcversion_number' => intval($ex['tcversion_number']),
                    'testplan_id' => $tplanIdEx,
                    'testplan_name' => strval($ex['testplan_name']),
                    'build_id' => intval($ex['build_id']),
                    'build_name' => strval($ex['build_name']),
                    'platform_id' => intval($ex['platform_id']),
                    'platform_name' => strval($ex['platform_name']),
                    'tester_id' => intval($ex['tester_id']),
                    'tester_login' => $testerLogin,
                    'tester_name' => $testerName,
                    'status_code' => $statusCode,
                    'status_suffix' => $suffix,
                    'status_label' => $statusLabel,
                    'execution_ts' => strval($ex['execution_ts']),
                    'execution_duration' => strval($ex['execution_duration'] ?? ''),
                    'notes' => strval($ex['execution_notes']),
                    'run_type' => intval($ex['execution_run_type'])
                        === TESTCASE_EXECUTION_TYPE_AUTO ? 'automated' : 'manual',
                    'can_edit_notes' => isset($editNotesGrant[$tplanIdEx])
                        ? $editNotesGrant[$tplanIdEx] : 0,
                    'customFields' => $customFields,
                    'attachments' => $attachments,
                    'bugs' => $bugs,
                ];

                if (isset($platformSet[intval($ex['platform_id'])]) === false
                    && intval($ex['platform_id']) > 0) {
                    $platformSet[intval($ex['platform_id'])] = strval($ex['platform_name']);
                }
            }
        }
    }

    out([
        'status' => 'ok',
        'tcase' => ['id' => $tcaseId, 'name' => strval($basic['name'])],
        'tproject' => ['id' => $tprojectId],
        'fullExternalId' => $prefix . $glue . $extNum,
        'executions' => $executions,
        'neverExecuted' => $neverExecuted,
        'displayPlatformCol' => count($platformSet) > 0,
        'dateFormat' => config_get('date_format'),
    ]);
}

// ===========================================================================
// Execute Tests screen (Refs #662)
// ===========================================================================

require_once('testplan.class.php');
require_once('testcase.class.php');
require_once('testproject.class.php');

/**
 * Resolve + validate the (tproject, tplan) context for the Execute Tests
 * screen. The plan MUST be one of the user's accessible test plans, exactly
 * like legacy execSetResults/init_args() does.
 */
function execTestResolveContext($db, $user, $tplanId) {
    if ($tplanId <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Missing tplan_id']);
    }
    $tplanMgr = new testplan($db);

    $planInfo = $tplanMgr->get_by_id($tplanId);
    if (is_null($planInfo) || !isset($planInfo['name'])) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test plan not found']);
    }

    // owning test project = parent of the test plan node
    $tables = tlObjectWithDB::getDBTables(array('nodes_hierarchy'));
    $rs = $db->get_recordset(
        "SELECT parent_id FROM {$tables['nodes_hierarchy']} WHERE id = {$tplanId}");
    $tprojectId = (!is_null($rs) && count($rs) > 0)
        ? intval($rs[0]['parent_id']) : 0;
    if ($tprojectId <= 0) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test project not found']);
    }

    // access check: plan must be in the user's accessible set for the project
    $accessible = (array)$user->getAccessibleTestPlans($db, $tprojectId, null, null);
    $found = false;
    foreach ($accessible as $ap) {
        if (intval($ap['id']) === $tplanId) { $found = true; break; }
    }
    if (!$found) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Access to this test plan denied']);
    }
    return [$tplanMgr, $tplanId, $tprojectId, strval($planInfo['name'])];
}

function execTestRequirements($db, $user, $tprojectId, $tcversionId) {
    $requirements = [];
    $tprojectMgr = new testproject($db);
    $opt = $tprojectMgr->getOptions($tprojectId);
    $opt = is_null($opt) ? new stdClass() : $opt;
    $enabled = !empty($opt->requirementsEnabled)
        && $user->hasRight($db, 'mgt_view_req', $tprojectId);
    if (!$enabled) {
        return [$requirements, 0];
    }
    try {
        $tables = tlObjectWithDB::getDBTables(array(
            'requirements', 'req_versions', 'req_coverage', 'req_specs',
            'nodes_hierarchy'));
        $rows = $db->get_recordset(
            " SELECT REQ.id, REQ.req_doc_id, NHREQ.name AS title," .
            " NHRS.name AS req_spec_title, REQV.version, REQV.status" .
            " FROM {$tables['req_coverage']} RCOV" .
            " JOIN {$tables['requirements']} REQ ON REQ.id = RCOV.req_id" .
            " JOIN {$tables['nodes_hierarchy']} NHREQ ON NHREQ.id = REQ.id" .
            " JOIN {$tables['nodes_hierarchy']} NHRS ON NHRS.id = REQ.srs_id" .
            " JOIN {$tables['req_versions']} REQV ON REQV.id = RCOV.req_version_id" .
            " WHERE RCOV.tcversion_id = " . intval($tcversionId) .
            " AND RCOV.is_active = 1" .
            " ORDER BY REQ.req_doc_id ASC");
        if (!is_null($rows)) {
            foreach ($rows as $row) {
                $requirements[] = [
                    'id' => intval($row['id']),
                    'req_doc_id' => strval($row['req_doc_id']),
                    'title' => strval($row['title']),
                    'version' => intval($row['version'] ?? 1),
                    'status' => strval($row['status'] ?? ''),
                    'req_spec_title' => strval($row['req_spec_title'] ?? ''),
                ];
            }
        }
    } catch (Exception $e) {
        $requirements = [];
    }
    return [$requirements, 1];
}

/**
 * Test case version relations for the Execute Tests form (legacy
 * testcase::getTCVersionRelations() + exec_tc_relations.inc.tpl, Refs #1152).
 * Only configured relation types are returned, with the label chosen from
 * the source/destination perspective of the executed version. link_status is
 * passed through because the legacy execution screen displays closed links
 * too (they only disable relation deletion in tcView).
 */
function execTestRelations($db, $tprojectId, $tcversionId) {
    $relations = [];
    try {
        $prefixMgr = new testproject($db);
        $prefix = $prefixMgr->getTestCasePrefix($tprojectId);
        $glue = config_get('testcase_cfg')->glue_character;
        $tables = tlObjectWithDB::getDBTables(array(
            'testcase_relations', 'nodes_hierarchy', 'tcversions'));
        $rows = $db->get_recordset(
            " SELECT TR.id, TR.source_id, TR.destination_id," .
            "        TR.relation_type, TR.link_status" .
            " FROM {$tables['testcase_relations']} TR" .
            " WHERE TR.source_id = " . intval($tcversionId) .
            "    OR TR.destination_id = " . intval($tcversionId) .
            " ORDER BY TR.id ASC");
        if (is_null($rows)) {
            return $relations;
        }
        $cfg = config_get('testcase_cfg');
        $labels = [];
        if (isset($cfg->relations) && isset($cfg->relations->type_labels)) {
            $labels = is_object($cfg->relations->type_labels)
                ? (array)$cfg->relations->type_labels
                : $cfg->relations->type_labels;
        }
        foreach ($rows as $row) {
            $typeId = intval($row['relation_type']);
            if (!isset($labels[$typeId])) {
                continue;
            }
            $isSource = intval($row['source_id']) === intval($tcversionId);
            $otherVersionId = $isSource
                ? intval($row['destination_id']) : intval($row['source_id']);
            $other = $db->fetchFirstRow(
                "SELECT parent_id FROM {$tables['nodes_hierarchy']}" .
                " WHERE id = {$otherVersionId}");
            if (is_null($other) || !isset($other['parent_id'])) {
                continue;
            }
            $otherTcaseId = intval($other['parent_id']);
            $versionRow = $db->fetchFirstRow(
                "SELECT tc_external_id FROM {$tables['tcversions']}" .
                " WHERE id = {$otherVersionId}");
            $nameRow = $db->fetchFirstRow(
                "SELECT name FROM {$tables['nodes_hierarchy']}" .
                " WHERE id = {$otherTcaseId}");
            $labelKey = $isSource
                ? $labels[$typeId]['source'] : $labels[$typeId]['destination'];
            $ext = (is_null($versionRow) || !isset($versionRow['tc_external_id']))
                ? 0 : intval($versionRow['tc_external_id']);
            $relations[] = [
                'id' => intval($row['id']),
                'relation_type' => $typeId,
                'type_localized' => lang_get($labelKey),
                'link_status' => intval($row['link_status'] ?? 1),
                'is_source' => $isSource ? 1 : 0,
                'related_tcase_id' => $otherTcaseId,
                'related_tcversion_id' => $otherVersionId,
                'related_tcase_external_id' => strval($ext),
                'related_tcase_full_external_id' =>
                    $prefix . $glue . $ext,
                'related_tcase_name' =>
                    is_null($nameRow) ? '' : strval($nameRow['name']),
            ];
        }
    } catch (Exception $e) {
        $relations = [];
    }
    return $relations;
}

// Live GitHub (or ITS) enrichment of the consolidated Linked Bugs list.
// getIssue() performs a real network round-trip per bug, so this is the
// SLOW part of tcDetails. The modern Execute Tests screen calls it in a
// separate async request (?action=tcLinkedBugs) after the form has already
// rendered; when $enrichWith is null the bug placeholders are returned as-is
// (id/url/steps only) which is enough to paint the table instantly.
function execTestEnrichLinkedBugs($linkedBugs, $enrichWith) {
    if (!is_array($linkedBugs) || count($linkedBugs) == 0) {
        return [];
    }
    if ($enrichWith !== null) {
        $statusColor = array('closed' => '#5cb85c', 'open' => '#e6605e');
        foreach ($linkedBugs as &$lb) {
            try {
                $issue = null;
                if (method_exists($enrichWith, 'getIssue')) {
                    $issue = $enrichWith->getIssue($lb['id']);
                } else {
                    // Legacy-style interfaces (e.g. the type-24
                    // mantisrestInterface double) expose the generic getters
                    // but not getIssue(). Build an issue-shaped object so the
                    // card still shows title/status instead of fatally killing
                    // the whole enrichment request (#2150).
                    $summary = $enrichWith->getIssueSummary($lb['id']);
                    if ($summary !== null && $summary !== false && $summary !== '') {
                        $status = $enrichWith->getIssueStatusVerbose($lb['id']);
                        $issue = (object) array(
                            'title' => (string)$summary,
                            'summary' => (string)$summary,
                            'state' => ($status === false || $status === null)
                                ? '' : (string)$status,
                        );
                        if (empty($lb['url'])
                            && method_exists($enrichWith, 'buildViewBugLink')) {
                            $lnk = $enrichWith->buildViewBugLink($lb['id']);
                            if (is_string($lnk) && preg_match('#^https?://#i', $lnk)) {
                                $lb['url'] = $lnk;
                            } elseif (is_object($lnk) && !empty($lnk->link)
                                && preg_match('/href=[\'"]([^\'"]+)[\'"]/i',
                                    (string)$lnk->link, $m)) {
                                // Legacy object contract: buildViewBugURL() is
                                // the bare URL, the HTML fragment is in ->link.
                                $u = html_entity_decode($m[1], ENT_QUOTES);
                                if (preg_match('#^https?://#i', $u)) {
                                    $lb['url'] = $u;
                                }
                            }
                        }
                    }
                }
                if (is_object($issue)) {
                    $lb['unavailable'] = false;
                    if (!empty($issue->url)) { $lb['url'] = (string)$issue->url; }
                    $lb['title'] = (!empty($issue->title))
                        ? (string)$issue->title
                        : rtrim(strtok((string)$issue->summary, "\n"), ':');
                    $lb['status'] = (string)($issue->state ?? $issue->statusVerbose ?? '');
                    if (isset($issue->labels) && is_array($issue->labels)) {
                        $lb['labels'] = array_values($issue->labels);
                    }
                    if (isset($issue->label_colors) && is_array($issue->label_colors)) {
                        $lb['label_colors'] = (object)$issue->label_colors;
                    }
                    $key = strtolower($lb['status']);
                    if (isset($statusColor[$key])) { $lb['color'] = $statusColor[$key]; }
                } else {
                    // issue deleted / no longer reachable on the tracker
                    $lb['unavailable'] = true;
                }
            } catch (\Throwable $e) {
                // tracker transient/fatal failure (incl. a getter that
                // delegates to a missing getIssue) - keep id/url only
                $lb['unavailable'] = true;
            }
        }
        unset($lb);
    }
    return $linkedBugs;
}

// Local (DB-only) issue view URL used by the FAST tcDetails path so we never
// instantiate the live ITS just to build a link. The GitHub REST adapter's
// buildViewBugURL() == getIssueURL() == getIssue(), i.e. one HTTP request per
// bug, and its constructor fires connect()->getRepo() (network!) too. Only the
// GitHub layout is derivable without calling the tracker; anything else (or
// any DB/parse failure) falls back to '' and the badge is non-clickable until
// the async tcLinkedBugs enrichment fills real links.
function execTestIssueViewUrl($db, $tprojectId, $bugId) {
    static $cache = [];
    // owner/repo/base are invariant per test project; resolve once per call.
    // Before that, try the already-parsed tracker cfg for this project.
    if (array_key_exists(intval($tprojectId), $cache)) {
        return execTestIssueUrlFromCfg(
            $cache[intval($tprojectId)], strval($bugId));
    }
    try {
        $itMgr = new tlIssueTracker($db);
        $linkedT = $itMgr->getLinkedTo(intval($tprojectId));
        if (is_null($linkedT)) { return ''; }
        $itd = $itMgr->getByID(intval($linkedT['issuetracker_id']));
        if (is_null($itd)) { return ''; }
        $cfgDoc = simplexml_load_string($itd['cfg']);
        if ($cfgDoc === false) { return ''; }
        $owner = trim((string)$cfgDoc->owner);
        $repo = trim((string)$cfgDoc->repo);
        $base = trim((string)$cfgDoc->url);
        $cache[intval($tprojectId)] = [
            'owner' => $owner,
            'repo' => $repo,
            'base' => $base,
        ];
        return execTestIssueUrlFromCfg($cache[intval($tprojectId)], strval($bugId));
    } catch (Exception $e) {
        return '';
    }
}

// Build the GitHub (web UI) issue URL from a parsed ITS-GitHub config.
// Returns '' when the tracker is not the GitHub layout (falls back to a
// non-clickable badge until the async tcLinkedBugs enrichment fills links).
function execTestIssueUrlFromCfg($cfg, $bugId) {
    if ($cfg['owner'] === '' || $cfg['repo'] === '' || $bugId === '') {
        return '';
    }
    $bugId = rawurlencode(strval($bugId));
    // GitHub web UI lives at github.com even though the API is api.github.com
    if (strpos($cfg['base'], 'api.github.com') !== false) {
        return (('https://github.com/' . rawurlencode($cfg['owner'])
                . '/' . rawurlencode($cfg['repo']) . '/issues/' . $bugId));
    }
    return '';
}

if ($action === 'init') {
    $tplanId = getIntParam('tplan_id');
    list($tplanMgr, , $tprojectId, $tplanName) =
        execTestResolveContext($db, $user, $tplanId);
    $tprojectMgr = new testproject($db);
    $tprojInfo = $tprojectMgr->get_by_id($tprojectId);
    if (is_null($tprojInfo)) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test project not found']);
    }

    $canExecute = $user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId);
    $roAccess = $user->hasRight($db, 'exec_ro_access', $tprojectId, $tplanId);
    if (!$canExecute && !$roAccess) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }
    // Refs #1162: legacy execSetResults.php:1425-1426 grants edit_testcase on
    // mgt_modify_tc (project+plan scope) to show the "edit on execution"
    // spec-edit icon next to the test case title.
    $canEditTestcase = $user->hasRight($db, 'mgt_modify_tc', $tprojectId, $tplanId);

    // builds of the plan (all of them; UI filters active+open for execution,
    // same as legacy execSetResults which only offers active & open builds)
    $builds = [];
    $defaultBuildId = 0;
    $rawBuilds = $tplanMgr->get_builds($tplanId);
    if (!is_null($rawBuilds)) {
        foreach ($rawBuilds as $bid => $b) {
            $isActive = intval($b['active']) === 1;
            $isOpen = intval($b['is_open']) === 1;
            $builds[] = [
                'id' => intval($b['id']),
                'name' => strval($b['name']),
                'active' => $isActive,
                'open' => $isOpen,
                'executable' => ($isActive && $isOpen),
                'release_date' => isset($b['release_date'])
                    ? strval($b['release_date']) : '',
                // legacy build notes shown in the collapsible notes panel
                // (execSetResults.tpl build_notes section, Refs #1163)
                'notes' => isset($b['notes']) ? strval($b['notes']) : '',
            ];
            }
    }
    usort($builds, function ($a, $b) { return $a['id'] < $b['id'] ? 1 : -1; });

    // Default build selection (#1031). Builds became project-scoped in Refs
    // #503 (builds.testproject_id, no testplan_id), so the legacy "newest
    // active+open build" heuristic can land on a project build that has ZERO
    // executions for this plan -> the whole TC list looks un-executed.
    // Prefer the newest executable build that already carries executions for
    // this test plan; fall back to the newest executable build (previous
    // behaviour) when the plan has no executions at all.
    $defaultBuildId = 0;
    $executableIds = [];
    foreach ($builds as $b) {
        if ($b['executable']) {
            $executableIds[] = $b['id'];
        }
    }
    if (count($executableIds) > 0) {
        $execTbl = tlObjectWithDB::getDBTables(['executions']);
        $executedBuildIds = [];
        $erows = $db->get_recordset(
            'SELECT DISTINCT E.build_id FROM ' . $execTbl['executions'] . ' E' .
            " WHERE E.testplan_id = {$tplanId}" .
            ' AND E.build_id IN (' . implode(',', $executableIds) . ')');
        if (!is_null($erows)) {
            foreach ($erows as $r) {
                $executedBuildIds[intval($r['build_id'])] = true;
            }
        }
        foreach ($builds as $b) {
            if ($b['executable'] && isset($executedBuildIds[$b['id']])) {
                $defaultBuildId = $b['id'];
                break;
            }
        }
        if ($defaultBuildId === 0) {
            foreach ($builds as $b) {
                if ($b['executable']) {
                    $defaultBuildId = $b['id'];
                    break;
                }
            }
        }
    }

    // platforms linked to the plan
    $platforms = [];
    try {
        $rawPlatforms = $tplanMgr->getPlatforms($tplanId);
        if (!is_null($rawPlatforms)) {
            foreach ($rawPlatforms as $p) {
                $platforms[] = [
                    'id' => intval($p['id']),
                    'name' => strval($p['name']),
                    // Refs #1163: legacy platform notes panel carries notes
                    'notes' => isset($p['notes']) ? strval($p['notes']) : '',
                ];
            }
        }
    } catch (Exception $e) {
        $platforms = [];
    }

    // execution status vocabulary (same source as legacy localize_tc_status)
    $resultsCfg = config_get('results');
    $statuses = [];
    foreach ($resultsCfg['code_status'] as $code => $suffix) {
        $statuses[] = [
            'code' => strval($code),
            'suffix' => strval($suffix),
            'label' => lang_get('test_status_' . $suffix),
        ];
    }

    // save-and-move navigation mode (legacy execSetResults.php:296)
    // 'unlimited' => move on the whole execution working set,
    // 'limited'   => move only within the current test suite.
    // Default 'unlimited' matches config.inc.php:1119.
    $execCfg = config_get('exec_cfg');
    $saveAndMove = (isset($execCfg->exec_mode)
        && isset($execCfg->exec_mode->save_and_move))
        ? strval($execCfg->exec_mode->save_and_move) : 'unlimited';

    // feature flags live in the serialized options blob (the option_* columns
    // are vestigial and never written - see #525); read them defensively so a
    // missing/unserializable blob can never raise an E_WARNING here (#662)
    $tprojOptions = null;
    if (!empty($tprojInfo['options'])) {
        $tprojOptions = @unserialize($tprojInfo['options']);
    }
    $platformFeature = is_object($tprojOptions)
        && !empty($tprojOptions->platformsEnabled);

    out([
        'status' => 'ok',
        'tproject' => [
            'id' => $tprojectId,
            'name' => strval($tprojInfo['name']),
            'prefix' => strval($tprojInfo['prefix']),
        ],
        'tplan' => [
            'id' => $tplanId,
            'name' => $tplanName,
            // Refs #1163: legacy testplan notes collapsible panel
            // (execSetResults.tpl tplan_notes section)
            'notes' => strval($tplanMgr->get_by_id($tplanId)['notes'] ?? ''),
        ],
        'grants' => ['can_execute' => $canExecute ? 1 : 0,
                     'ro_access' => $roAccess ? 1 : 0,
                     'edit_testcase' => $canEditTestcase ? 1 : 0],
        'builds' => $builds,
        'default_build_id' => $defaultBuildId,
        'platforms' => $platforms,
        'platform_feature_enabled' => $platformFeature,
        'save_and_move' => $saveAndMove,
        // legacy feature flag: render the Execution Time input on the exec
        // form and persist it (exec_cfg->features->exec_duration->enabled)
        'exec_duration_enabled' =>
            (isset($execCfg->features)
             && isset($execCfg->features->exec_duration)
             && !empty($execCfg->features->exec_duration->enabled)) ? 1 : 0,
        // legacy exec_mode->new_exec == 'latest' gates the "Copy attachments
        // from latest execution" checkbox (inc_exec_img_controls.tpl:68-73)
        'new_exec_latest' => (isset($execCfg->exec_mode)
            && isset($execCfg->exec_mode->new_exec)
            && strval($execCfg->exec_mode->new_exec) === 'latest') ? 1 : 0,
        // Refs #1161: legacy exec_cfg->copyLatestExecIssues (config.inc.php:
        // 1197-1208, default DISABLED) gates the "Copy issues from latest
        // execution" checkbox; ->default pre-checks it. Same contract as the
        // Set Results BFF (api/execsetresults/index.php:899-906).
        'copy_latest_exec_issues_enabled' =>
            (isset($execCfg->copyLatestExecIssues)
             && !empty($execCfg->copyLatestExecIssues->enabled)) ? 1 : 0,
        'copy_latest_exec_issues_default' =>
            (isset($execCfg->copyLatestExecIssues)
             && !empty($execCfg->copyLatestExecIssues->enabled)
             && !empty($execCfg->copyLatestExecIssues->default)) ? 1 : 0,
        // Refs #1157: legacy execute_cases button visibility
        // (execSetResults.tpl:275, exec_cfg->enable_test_automation).
        'test_automation_enabled' => empty($execCfg->enable_test_automation) ? 0 : 1,
        'statuses' => $statuses,
    ]);
}

if ($action === 'tcList') {
    $tplanId = getIntParam('tplan_id');
    list($tplanMgr, , $tprojectId, ) = execTestResolveContext($db, $user, $tplanId);

    $canExecute = $user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId);
    $roAccess = $user->hasRight($db, 'exec_ro_access', $tprojectId, $tplanId);
    if (!$canExecute && !$roAccess) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }

    $buildId = getIntParam('build_id');
    $platformId = getIntParam('platform_id');   // 0 / missing => no-platform mode
    $rawQ = $_GET['q'] ?? '';
    $search = is_string($rawQ) ? trim($rawQ) : '';

    $tables = tlObjectWithDB::getDBTables(array(
        'testplan_tcversions', 'nodes_hierarchy', 'tcversions', 'executions'));

    $sql = "SELECT NHTC.id AS tcase_id, NHTC.name AS tcase_name," .
           " NHTS.id AS tsuite_id, NHTS.name AS tsuite_name," .
           " TPTCV.tcversion_id, TCV.version, TCV.active, TCV.tc_external_id, TCV.importance," .
           " TCV.execution_type" .
           " FROM {$tables['testplan_tcversions']} TPTCV" .
           " JOIN {$tables['nodes_hierarchy']} NHTCV" .
           " ON NHTCV.id = TPTCV.tcversion_id" .
           " JOIN {$tables['nodes_hierarchy']} NHTC" .
           " ON NHTC.id = NHTCV.parent_id" .
           " JOIN {$tables['nodes_hierarchy']} NHTS" .
           " ON NHTS.id = NHTC.parent_id" .
           " JOIN {$tables['tcversions']} TCV ON TCV.id = TPTCV.tcversion_id" .
           " WHERE TPTCV.testplan_id = {$tplanId}" .
           " ORDER BY NHTC.node_order, NHTC.id, TCV.version DESC";

    $rows = $db->get_recordset($sql);
    if (is_null($rows)) { $rows = []; }

    // group the linked rows per test case keeping the LATEST version as the
    // list/display row, but PRESERVING every linked version in 'versions'
    // (newest first, per the ORDER BY TCV.version DESC) so older linked
    // versions stay selectable/executable like in the legacy exec tree (#794)
    $tcGroups = [];
    foreach ($rows as $r) {
        $tid = intval($r['tcase_id']);
        if (!isset($tcGroups[$tid])) {
            $tcGroups[$tid] = ['latest' => $r, 'versions' => []];
        }
        $tcGroups[$tid]['versions'][] = $r;
        if (intval($r['version']) > intval($tcGroups[$tid]['latest']['version'])) {
            $tcGroups[$tid]['latest'] = $r;
        }
    }

    // latest execution status per tcversion on the selected build/platform
    // (computed over ALL linked versions so the per-version status is present)
    $execMap = [];
    if ($buildId > 0 && count($tcGroups) > 0) {
        $tcvIds = [];
        foreach ($tcGroups as $g) {
            foreach ($g['versions'] as $rv) { $tcvIds[] = intval($rv['tcversion_id']); }
        }
        // plans without platforms store platform_id = 0 on executions
        $storedPlatform = $platformId > 0 ? $platformId : 0;
        $tcvSet = implode(',', $tcvIds);
        $sqlE =
            "SELECT E.tcversion_id, E.status, E.id AS execution_id," .
            " E.notes, E.execution_ts, E.tester_id, U.login AS tester_login" .
            " FROM {$tables['executions']} E" .
            " LEFT JOIN users U ON U.id = E.tester_id" .
            " JOIN (SELECT MAX(id) AS max_id FROM {$tables['executions']}" .
            "       WHERE testplan_id = {$tplanId}" .
            "       AND build_id = {$buildId}" .
            "       AND platform_id = {$storedPlatform}" .
            "       AND tcversion_id IN ({$tcvSet})" .
            "       GROUP BY tcversion_id) X ON X.max_id = E.id";
        $ers = $db->get_recordset($sqlE);
        if (!is_null($ers)) {
            foreach ($ers as $er) {
                $execMap[intval($er['tcversion_id'])] = [
                    'execution_id' => intval($er['execution_id']),
                    'status' => strval($er['status']),
                    'notes' => strval($er['notes']),
                    'execution_ts' => strval($er['execution_ts']),
                    'tester_login' => strval($er['tester_login']),
                ];
            }
        }
    }

    $suiteNameMap = [];
    foreach ($tcGroups as $g) {
        $suiteNameMap[intval($g['latest']['tsuite_id'])] =
            strval($g['latest']['tsuite_name'] ?? '');
    }
    // suite paths (for grouping display), resolved through the tree manager
    $pathMap = [];
    try {
        $tsuiteIds = array_values(array_unique(array_map(function ($r) {
            return intval($r['tsuite_id']); }, array_column($tcGroups, 'latest'))));
        if (count($tsuiteIds) > 0) {
            $treePaths = $tplanMgr->tree_manager->get_full_path_verbose($tsuiteIds);
            if (!is_null($treePaths)) {
                foreach ($treePaths as $sid => $parts) {
                    $parts = is_array($parts) ? $parts : [$parts];
                    $pathMap[$sid] = implode(' / ', array_map('strval', $parts));
                }
            }
        }
    } catch (Exception $e) {
        // cosmetic only - keep empty
    }

    $prefixGlue = config_get('testcase_cfg')->glue_character;

    // real prefix fetch (single query, reused for every row)
    $tprojectMgr = new testproject($db);
    $prefix = $tprojectMgr->getTestCasePrefix($tprojectId);

    $items = [];
    foreach ($tcGroups as $tid => $g) {
        $r = $g['latest'];
        $ext = intval($r['tc_external_id']);
        $fullExtId = ($ext > 0) ? ($prefix . $prefixGlue . $ext) : '';
        $tcvId = intval($r['tcversion_id']);
        $prior = isset($execMap[$tcvId]) ? $execMap[$tcvId] : null;
        $haystack = strtolower($fullExtId . ' ' . strval($r['tcase_name']));
        if ($search !== ''
            && strpos($haystack, strtolower($search)) === false) {
            continue;
        }
        // every linked version of this test case (newest first), with the
        // per-version last execution on the current build/platform context
        $versions = [];
        foreach ($g['versions'] as $rv) {
            $rvId = intval($rv['tcversion_id']);
            $versions[] = [
                'tcversion_id' => $rvId,
                'version' => intval($rv['version']),
                'active' => intval($rv['active']),
                'last_execution' => isset($execMap[$rvId])
                    ? $execMap[$rvId] : null,
            ];
        }
        $items[] = [
            'tcase_id' => intval($r['tcase_id']),
            'tcase_name' => strval($r['tcase_name']),
            'tcversion_id' => $tcvId,
            'version' => intval($r['version']),
            'active' => intval($r['active']),
            'full_external_id' => $fullExtId,
            'importance' => intval($r['importance']),
            'execution_type' => intval($r['execution_type']),
            'tsuite_id' => intval($r['tsuite_id']),
            'tsuite_path' => isset($pathMap[$r['tsuite_id']])
                ? $pathMap[$r['tsuite_id']] : '',
            'versions' => $versions,
            'last_execution' => $prior,
        ];
    }

    usort($items, function ($a, $b) {
        return strcasecmp($a['tcase_name'], $b['tcase_name']);
    });

    out(['status' => 'ok', 'count' => count($items), 'items' => $items]);
}

// ?action=tcLinkedBugs - async enrichment endpoint for the Execute Tests
// screen. tcDetails is intentionally served WITHOUT live issue-tracker
// enrichment (getIssue() = one network round-trip per bug, ~5s for 2 bugs);
// the frontend paints the Linked Bugs card instantly from the fast payload,
// then fires this action to fill titles/labels/status/colors asynchronously.
// Same rights gate + ITS gate as tcDetails.
if ($action === 'tcLinkedBugs') {
    $tplanId = getIntParam('tplan_id');
    list($tplanMgr, , $tprojectId, ) = execTestResolveContext($db, $user, $tplanId);

    $canExecute = $user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId);
    $roAccess = $user->hasRight($db, 'exec_ro_access', $tprojectId, $tplanId);
    if (!$canExecute && !$roAccess) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }

    $tprojectMgrT = new testproject($db);
    $infoT = $tprojectMgrT->get_by_id($tprojectId);
    $useITST = !empty($infoT['issue_tracker_enabled'])
        && config_get('exec_cfg')->features->issue_tracker->enabled;
    $itsT = null;
    if ($useITST) {
        try {
            $itMgrT = new tlIssueTracker($db);
            $itsT = $itMgrT->getInterfaceObject($tprojectId);
            unset($itMgrT);
        } catch (Exception $e) {
            $itsT = null;
        }
    }

    $tcaseId = getIntParam('tcase_id');
    $tcversionId = getIntParam('tcversion_id');
    $buildId = getIntParam('build_id');
    $platformId = getIntParam('platform_id');
    if ($tcaseId <= 0 || $tcversionId <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Missing tcase_id/tcversion_id']);
    }

    // aggregate every bug linked to any execution of this version in the plan
    // (same data source tcDetails consolidates, without rebuilding history)
    $linkedBugs = [];
    $tblT = tlObjectWithDB::getDBTables(array(
        'execution_bugs', 'tcsteps', 'executions'));
    $rsT = $db->get_recordset(
        "SELECT eb.bug_id, eb.tcstep_id, s.step_number, e.id AS exec_id" .
        " FROM {$tblT['execution_bugs']} eb" .
        " JOIN {$tblT['executions']} e ON e.id = eb.execution_id" .
        " LEFT JOIN {$tblT['tcsteps']} s ON s.id = eb.tcstep_id" .
        " WHERE e.testplan_id = {$tplanId}" .
        " AND e.tcversion_id = {$tcversionId}" .
        " ORDER BY e.id DESC");
    if (!is_null($rsT)) {
        foreach ($rsT as $brT) {
            $bidT = strval($brT['bug_id']);
            if (!isset($linkedBugs[$bidT])) {
                $linkedBugs[$bidT] = [
                    'id' => $bidT,
                    'url' => execTestIssueViewUrl($db, $tprojectId, $bidT),
                    'title' => '',
                    'labels' => [],
                    'label_colors' => [],
                    'status' => '',
                    'color' => '#8f8f8f',
                    'unavailable' => false,
                    'steps' => [],
                    'exec_count' => 0,
                ];
            }
            $linkedBugs[$bidT]['exec_count'] += 1;
            if (intval($brT['step_number']) > 0) {
                $linkedBugs[$bidT]['steps'][] = intval($brT['step_number']);
            }
        }
    }
    foreach ($linkedBugs as &$lbT) {
        $lbT['steps'] = array_values(array_unique($lbT['steps']));
        sort($lbT['steps']);
    }
    unset($lbT);
    $linkedBugs = array_values($linkedBugs);

    // live enrichment (the slow part) - this endpoint exists exactly to do it
    $linkedBugs = execTestEnrichLinkedBugs(
        $linkedBugs, ($useITST && !is_null($itsT)) ? $itsT : null);

    out(['status' => 'ok',
         'tcase_id' => $tcaseId,
         'tcversion_id' => $tcversionId,
         'linked_bugs' => $linkedBugs]);
}

if ($action === 'tcDetails') {
    $tplanId = getIntParam('tplan_id');
    list($tplanMgr, , $tprojectId, ) = execTestResolveContext($db, $user, $tplanId);

    $canExecute = $user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId);
    $roAccess = $user->hasRight($db, 'exec_ro_access', $tprojectId, $tplanId);
    if (!$canExecute && !$roAccess) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }
    // Refs #1162: legacy execSetResults.php:1425-1426 grants edit_testcase on
    // mgt_modify_tc (project+plan scope) to show the "edit on execution"
    // spec-edit icon next to the test case title.
    $canEditTestcase = $user->hasRight($db, 'mgt_modify_tc', $tprojectId, $tplanId);

    // issue tracker integration (bugs per execution), same gate as the
    // /history action - drives the clickable linked-bug badges.
    // The ITS is only instantiated when enrichment is explicitly requested
    // (?enrich=1): githubrestInterface::__construct() -> connect() does a
    // LIVE getRepo() HTTP call, and buildViewBugURL()==getIssueURL()==getIssue()
    // is another HTTP call per bug. The fast path (default) uses the local
    // execTestIssueViewUrl() for link badges and defers enrichment to the
    // ?action=tcLinkedBugs endpoint.
    $enrichNow = (getIntParam('enrich') === 1);
    $tprojectMgr = new testproject($db);
    $its = null;
    $info = $tprojectMgr->get_by_id($tprojectId);
    $useITS = !empty($info['issue_tracker_enabled'])
        && config_get('exec_cfg')->features->issue_tracker->enabled;
    if ($useITS && $enrichNow) {
        try {
            $itMgr = new tlIssueTracker($db);
            $its = $itMgr->getInterfaceObject($tprojectId);
            unset($itMgr);
        } catch (Exception $e) {
            $its = null;
        }
    }

    $tcaseId = getIntParam('tcase_id');
    $tcversionId = getIntParam('tcversion_id');
    $buildId = getIntParam('build_id');
    $platformId = getIntParam('platform_id');
    if ($tcaseId <= 0 || $tcversionId <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Missing tcase_id/tcversion_id']);
    }

    $tcaseMgr = new testcase($db);
    $basic = $tcaseMgr->tree_manager->get_node_hierarchy_info($tcaseId);
    if (is_null($basic)) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test case not found']);
    }
    // the requested version must belong to this test case AND be linked to
    // the current plan (same guarantee execSetResults relies on)
    $tables = tlObjectWithDB::getDBTables(array(
        'tcversions', 'testplan_tcversions', 'nodes_hierarchy'));
    $vr = $db->get_recordset(
        "SELECT V.id, V.version, V.active, V.summary, V.preconditions," .
        " V.importance, V.execution_type, V.tc_external_id," .
        " NH.parent_id" .
        " FROM {$tables['tcversions']} V" .
        " JOIN {$tables['nodes_hierarchy']} NH ON NH.id = V.id" .
        " WHERE V.id = {$tcversionId}");
    if (is_null($vr) || count($vr) == 0
        || intval($vr[0]['parent_id']) !== $tcaseId) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Version does not belong to test case']);
    }
    $linkRs = $db->get_recordset(
        "SELECT id FROM {$tables['testplan_tcversions']}" .
        " WHERE testplan_id = {$tplanId} AND tcversion_id = {$tcversionId}");
    if (is_null($linkRs) || count($linkRs) == 0) {
        http_response_code(404);
        out(['status' => 'error',
             'message' => 'This version is not linked to the test plan']);
    }
    $vinfo = $vr[0];

    // steps of the version
    $steps = [];
    try {
        $stepRows = $tcaseMgr->get_steps($tcversionId);
        if (!is_null($stepRows)) {
            foreach ($stepRows as $st) {
                $steps[] = [
                    'id' => intval($st['id']),
                    'step_number' => intval($st['step_number']),
                    'actions' => strval($st['actions']),
                    'expected_results' => strval($st['expected_results']),
                ];
            }
            usort($steps, function ($a, $b) {
                return $a['step_number'] - $b['step_number'];
            });
        }
    } catch (Exception $e) {
        $steps = [];
    }

    list($requirements, $requirementsEnabled) =
        execTestRequirements($db, $user, $tprojectId, $tcversionId);

    $keywords = [];
    try {
        $kwRows = $tcaseMgr->get_keywords_map($tcaseId, $tcversionId,
            ['output' => 'kwfull']);
        if (is_array($kwRows)) {
            foreach ($kwRows as $kwRow) {
                $keywords[] = [
                    'id' => intval($kwRow['keyword_id']),
                    'keyword' => strval($kwRow['keyword']),
                ];
            }
        }
    } catch (\Throwable $e) {
        $keywords = [];
    }

    // legacy exec_tc_relations.inc.tpl data (Refs #1152)
    $relations = execTestRelations($db, $tprojectId, $tcversionId);

    // execution-time custom field INPUTS (Refs #791): rendered through the same
    // legacy helper as execSetResults.php (html_table_of_custom_field_inputs),
    // so the input names carry the exact 'custom_field_<type>_<id>_<tcaseId>'
    // contract that write_execution() -> execution_values_to_db() persists.
    // Only surfaced to users holding the Execute right (they are inputs);
    // read-only access keeps the read-only recorded values via exec_history.
    $execCFieldsHtml = '';
    $execCFields = [];
    if ($canExecute) {
        try {
            $execCFieldsHtml = (string)$tcaseMgr->html_table_of_custom_field_inputs(
                $tcaseId, null, 'execution', '_' . $tcaseId, null, null, $tprojectId);
            // definitions for the frontend required/format validation
            // (testcase::get_linked_cfields_at_execution resolves the test
            //  project itself when $tproject_id is given)
            $cfDefs = $tcaseMgr->get_linked_cfields_at_execution(
                $tcversionId, null, null, null, null, $tprojectId);
            if (is_array($cfDefs)) {
                foreach ($cfDefs as $cf) {
                    $execCFields[] = [
                        'id' => intval($cf['id']),
                        'name' => 'custom_field_' . intval($cf['type']) . '_'
                                  . intval($cf['id']) . '_' . $tcaseId,
                        'label' => strval($cf['label']),
                        'type' => intval($cf['type']),
                        'required' => intval($cf['required'] ?? 0),
                    ];
                }
            }
        } catch (\Throwable $e) {
            $execCFieldsHtml = '';
            $execCFields = [];
        }
    }

    // latest execution of THIS version on THIS build(+platform), with the
    // recorded step-level results (partial execution feature)
    $prior = null;
    $priorSteps = [];
    if ($buildId > 0) {
        $execTables = tlObjectWithDB::getDBTables(array(
            'executions', 'execution_tcsteps', 'users'));
        $storedPlatform = $platformId > 0 ? $platformId : 0;
        $er = $db->get_recordset(
            "SELECT E.id AS execution_id, E.status, E.notes, E.execution_ts," .
            " E.execution_duration, E.tester_id, U.login AS tester_login" .
            " FROM {$execTables['executions']} E" .
            " LEFT JOIN {$execTables['users']} U ON U.id = E.tester_id" .
            " WHERE E.testplan_id = {$tplanId}" .
            " AND E.build_id = {$buildId}" .
            " AND E.platform_id = {$storedPlatform}" .
            " AND E.tcversion_id = {$tcversionId}" .
            " ORDER BY E.id DESC");
        if (!is_null($er) && count($er) > 0) {
            $prior = [
                'execution_id' => intval($er[0]['execution_id']),
                'status' => strval($er[0]['status']),
                'notes' => strval($er[0]['notes']),
                'execution_ts' => strval($er[0]['execution_ts']),
                'execution_duration' => strval($er[0]['execution_duration'] ?? ''),
                'tester_login' => strval($er[0]['tester_login']),
            ];
            // execution-level attachments of the prior run, so the modern
            // Execute Tests form can list them and offer copy-from-latest
            // (same sink as the execHistory /history action)
            $prior['attachments'] = [];
            try {
                $attachmentMgr = tlAttachmentRepository::create($db);
                $attItems = getAttachmentInfos($attachmentMgr,
                    intval($er[0]['execution_id']), 'executions', true, 1);
                if ($attItems) {
                    foreach ($attItems as $ai) {
                        // root-absolute so the link resolves from the page
                        // served under /gui/templates/execute/ (#792)
                        $prior['attachments'][] = [
                            'id' => intval($ai['id']),
                            'title' => strval($ai['title']),
                            'file_name' => strval($ai['file_name']),
                            'file_size' => intval($ai['file_size']),
                            'download_url' =>
                                '/api/attachments/index.php?action=download&id=' . intval($ai['id']),
                        ];
                    }
                }
            } catch (Exception $e) {
                $prior['attachments'] = [];
            }
            $sr = $db->get_recordset(
                "SELECT tcstep_id, notes, status" .
                " FROM {$execTables['execution_tcsteps']}" .
                " WHERE execution_id = " . intval($er[0]['execution_id']));
            if (!is_null($sr)) {
                foreach ($sr as $srow) {
                    $priorSteps[intval($srow['tcstep_id'])] = [
                        'notes' => strval($srow['notes']),
                        'status' => strval($srow['status']),
                    ];
                }
            }
        }

        // Steps Work-In-Progress residency (legacy "Save steps partial
        // execution" / resume, execSetResults.php:380-404 + 
        // testcase::getStepsPartialExec()): WIP rows OVERRIDE the recorded
        // step results of the last full execution, so a partially-saved run
        // is the state the tester resumes from next time.
        if (count($steps) > 0) {
            $wipCtx = new stdClass();
            $wipCtx->testplan_id = $tplanId;
            $wipCtx->platform_id = $storedPlatform;
            $wipCtx->build_id = $buildId;
            $wipRows = $tcaseMgr->getStepsPartialExec(
                array_map(function ($s) { return intval($s['id']); }, $steps),
                $wipCtx);
            if (!is_null($wipRows)) {
                foreach ($wipRows as $stepId => $wrow) {
                    $priorSteps[intval($stepId)] = [
                        'notes' => strval($wrow['notes']),
                        'status' => strval($wrow['status']),
                    ];
                }
            }
        }
    }

    // Full inline execution history for this version, mirroring the legacy
    // getOtherExecutions() (execSetResults.php) used to render the inline
    // execution_history table. We fetch the whole set for this plan (all
    // builds and platforms, like history_on + show_history_all_*), newest
    // first, and carry per-row grants (edit-notes / delete) + build state
    // so the modern Execute Tests form can show the same row actions.
    $execHistory = [];
    try {
        $execHistoryRows = $tcaseMgr->getExecutionSet(
            $tcaseId, $tcversionId,
            ['testplan_id' => $tplanId, 'build_id' => null, 'platform_id' => null],
            ['exec_id_order' => 'DESC']);
        $canEditNotesGlobal = $user->hasRight($db, 'exec_edit_notes', $tprojectId, $tplanId) ? 1 : 0;
        $canDeleteGlobal = $user->hasRight($db, 'exec_delete', $tprojectId, $tplanId) ? 1 : 0;
        $resultsCfgH = config_get('results');
        if (is_array($execHistoryRows)) {
            foreach ($execHistoryRows as $hVersionRows) {
                if (!is_array($hVersionRows)) { continue; }
                foreach ($hVersionRows as $h) {
                    $hExecId = intval($h['execution_id']);
                    $hStatus = strval($h['status']);
                    $hSuffix = isset($resultsCfgH['code_status'][$hStatus])
                        ? $resultsCfgH['code_status'][$hStatus] : '';
                    $buildOpen = intval($h['build_is_open']) === 1;
                    $hTester = trim(strval($h['tester_first_name'] ?? '') . ' ' .
                                    strval($h['tester_last_name'] ?? ''));
                    if ($hTester === '' && !empty($h['tester_login'])) $hTester = strval($h['tester_login']);
                    // bugs linked to this execution (with the tcstep link).
                    // NOTE: legacy get_bugs_for_exec() -> buildViewBugLink()
                    // fires a LIVE tracker getIssue() per bug (~seconds); the
                    // consolidated table below is enriched asynchronously via
                    // tcLinkedBugs instead, so here we only need ids/steps and
                    // a LOCAL view URL (no network).
                    $hBugs = [];
                    try {
                        $tblB = tlObjectWithDB::getDBTables(
                            array('execution_bugs', 'tcsteps'));
                        $brsB = $db->get_recordset(
                            "SELECT eb.bug_id, eb.tcstep_id, s.step_number " .
                            "FROM {$tblB['execution_bugs']} eb " .
                            "LEFT JOIN {$tblB['tcsteps']} s ON s.id = eb.tcstep_id " .
                            "WHERE eb.execution_id = {$hExecId}");
                        if (!is_null($brsB)) {
                            foreach ($brsB as $brB) {
                                // LOCAL url (no ITS instantiation / network) -
                                // see execTestIssueViewUrl()
                                $hBugs[] = [
                                    'id' => strval($brB['bug_id']),
                                    'link_to_bts' => '',
                                    'bug_url' => execTestIssueViewUrl(
                                        $db, $tprojectId, strval($brB['bug_id'])),
                                    'tcstep_id' => intval($brB['tcstep_id'] ?? 0),
                                    'step_number' => intval($brB['step_number'] ?? 0),
                                ];
                            }
                        }
                    } catch (Exception $e) { $hBugs = []; }
                    // attachments of this execution (same sink as /history)
                    $hAtts = [];
                    try {
                        $attachMgrH = tlAttachmentRepository::create($db);
                        $hItems = getAttachmentInfos($attachMgrH, $hExecId, 'executions', true, 1);
                        if ($hItems) {
                            foreach ($hItems as $hai) {
                                $hAtts[] = [
                                    'id' => intval($hai['id']),
                                    'title' => strval($hai['title']),
                                    'file_name' => strval($hai['file_name']),
                                    'file_size' => intval($hai['file_size']),
                                    'download_url' => '/api/attachments/index.php?action=download&id='
                                        . intval($hai['id']),
                                ];
                            }
                        }
                    } catch (Exception $e) {
                        $hAtts = [];
                    }
                    $execHistory[] = [
                    'execution_id' => $hExecId,
                    'tcversion_id' => intval($h['tcversion_id']),
                    'testplan_id' => intval($h['testplan_id']),
                    'tcversion_number' => intval($h['tcversion_number']),
                        'build_id' => intval($h['build_id']),
                        'build_name' => strval($h['build_name']),
                        'build_is_open' => $buildOpen,
                        'platform_name' => strval($h['platform_name']),
                        'tester_id' => intval($h['tester_id']),
                        'tester_login' => strval($h['tester_login']),
                        'tester_name' => $hTester,
                        'status_code' => $hStatus,
                        'status_suffix' => $hSuffix,
                        'status_label' => ($hSuffix != '')
                            ? lang_get('test_status_' . $hSuffix) : $hStatus,
                        'execution_ts' => strval($h['execution_ts']),
                        'execution_duration' => strval($h['execution_duration']),
                        'run_type' => intval($h['execution_run_type'])
                            === TESTCASE_EXECUTION_TYPE_AUTO ? 'automated' : 'manual',
                        'notes' => strval($h['execution_notes']),
                        'can_edit_notes' => ($canEditNotesGlobal && $buildOpen) ? 1 : 0,
                        'can_delete' => ($canDeleteGlobal && $buildOpen) ? 1 : 0,
                        'bugs' => $hBugs,
                        'attachments' => $hAtts,
                    ];
                }
            }
        }
    } catch (Exception $e) {
        $execHistory = [];
    }

    $tprojectMgr = new testproject($db);
    $prefix = $tprojectMgr->getTestCasePrefix($tprojectId);
    $ext = intval($vinfo['tc_external_id']);
    $glue = config_get('testcase_cfg')->glue_character;

    // Consolidated "Linked Bugs" table (Dashboard-style): every unique bug
    // linked to ANY execution of this test case/version, enriched live from
    // the issue tracker (title, labels, status, url) and listing which step
    // each bug is attached to.
    $linkedBugs = [];
    foreach ($execHistory as $h) {
        if (empty($h['bugs'])) { continue; }
        foreach ($h['bugs'] as $bg) {
            $bid = strval($bg['id']);
            if (!isset($linkedBugs[$bid])) {
$linkedBugs[$bid] = [
                    'id' => $bid,
                    'url' => strval($bg['bug_url'] ?? ''),
                    'title' => '',
                    'labels' => [],
                    'label_colors' => [],
                    'status' => '',
                    'color' => '#8f8f8f',
                    'unavailable' => false,
                    'steps' => [],
                    'exec_count' => 0,
                ];
            }
            $linkedBugs[$bid]['exec_count'] += 1;
            if (intval($bg['step_number']) > 0) {
                $linkedBugs[$bid]['steps'][] = intval($bg['step_number']);
            }
        }
    }
    foreach ($linkedBugs as &$lb) {
        $lb['steps'] = array_values(array_unique($lb['steps']));
        sort($lb['steps']);
    }
    unset($lb);
    $linkedBugs = array_values($linkedBugs);

// Tester assignment of THIS version in the current plan/build/platform
    // context (legacy execSetResults setTesterAssignment() via
    // testcase::get_version_exec_assignment()). user_assignments rows are
    // keyed by testplan_tcversions.id (= feature_id); empty/absent means the
    // test case has "no tester assigned" and the Execute form must offer the
    // "assign execution task to me" control. Refs #790.
    $assignedUser = '';
    $assignedUserId = '';
    try {
        $asg = $tcaseMgr->get_version_exec_assignment(
            $tcversionId, $tplanId, $buildId);
        $asgPlatform = $platformId > 0 ? $platformId : 0;
        if (is_array($asg) && isset($asg[$tcversionId][$asgPlatform])) {
            $names = [];
            $ids = [];
            foreach ($asg[$tcversionId][$asgPlatform] as $uu) {
                $uid = intval($uu['user_id']);
                if ($uid <= 0) { continue; }
                $ids[] = $uid;
                $aUser = tlUser::getByID($db, $uid);
                $names[] = $aUser ? $aUser->getDisplayName() : strval($uid);
            }
            $assignedUser = implode(',', $names);
            $assignedUserId = implode(',', $ids);
        }
    } catch (\Throwable $e) {
        $assignedUser = '';
        $assignedUserId = '';
    }

    $planApiKey = '';
    try {
        $planRow = $tplanMgr->get_by_id($tplanId);
        $planApiKey = strval($planRow['api_key'] ?? '');
    } catch (Exception $e) {
        $planApiKey = '';
    }

    // Enrichment against the live issue tracker (getIssue per bug) is SLOW
    // (network round-trips per bug). The Execute Tests screen therefore
    // requests tcDetails WITHOUT GitHub enrichment (fast path) and then
    // fills the Linked Bugs card asynchronously via ?action=tcLinkedBugs.
    // (?enrich=1 keeps the old all-in-one behaviour for other callers.)
    $linkedBugs = execTestEnrichLinkedBugs(
        $linkedBugs, $enrichNow ? $its : null);

    out([
        'status' => 'ok',
        'tcase' => ['id' => $tcaseId, 'name' => strval($basic['name'])],
        'linked_bugs' => $linkedBugs,
        'assigned_user' => $assignedUser,
        'assigned_user_id' => $assignedUserId,
        'linked_bug_ids' => array_map(function ($lb) { return $lb['id']; }, $linkedBugs),
        'grants' => [
            'edit_testcase' => $canEditTestcase ? 1 : 0,
        ],
        'version' => [
            'id' => $tcversionId,
            'number' => intval($vinfo['version']),
            'active' => intval($vinfo['active']),
            'summary' => strval($vinfo['summary']),
            'preconditions' => strval($vinfo['preconditions']),
            'importance' => intval($vinfo['importance']),
            'execution_type' => intval($vinfo['execution_type']),
            'full_external_id' =>
                $prefix . $glue . ($ext > 0 ? $ext : ''),
        ],
        'steps' => $steps,
        'keywords' => $keywords,
        'relations' => $relations,
        'requirements' => $requirements,
        'requirements_enabled' => $requirementsEnabled,
        'exec_cfields_html' => $execCFieldsHtml,
        'exec_cfields' => $execCFields,
        'prior_execution' => $prior,
        'prior_step_results' => $priorSteps,
        'exec_history' => $execHistory,
        'plan_apikey' => $planApiKey,
    ]);
}

// POST ?action=save  (JSON body)
// Writes ONE execution row through legacy write_execution(), so every side
// effect of a manual execution (req-link freezing, relation closing,
// step partial-execution rows, custom field values) keeps working.
if ($action === 'save') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        out(['status' => 'error', 'message' => 'POST required']);
    }
    $payload = execTestPayload();
    if (!is_array($payload) || count($payload) == 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid request body']);
    }
    $tplanId = intval($payload['tplan_id'] ?? 0);
    list($tplanMgr, , $tprojectId, ) = execTestResolveContext($db, $user, $tplanId);

    // WRITE right required here (exec_ro_access is NOT enough)
    if (!$user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }

    $tcaseId = intval($payload['tcase_id'] ?? 0);
    $tcversionId = intval($payload['tcversion_id'] ?? 0);
    $versionNumber = intval($payload['version_number'] ?? 0);
    $buildId = intval($payload['build_id'] ?? 0);
    $platformId = intval($payload['platform_id'] ?? -1); // -1 = plan has none
    $statusCode = strtolower(trim(strval($payload['status'] ?? '')));
    $notes = strval($payload['notes'] ?? '');
    // Execution duration (minutes, legacy 'execution_time' input) is optional
    // and only persisted when the feature is enabled (config exec_cfg->
    // features->exec_duration->enabled, read defensively like the init action).
    // Passed through to write_execution(), which maps an empty/invalid value
    // to NULL (exec.inc.php:153-158).
    $executionDuration = '';
    $execCfgSave = config_get('exec_cfg');
    if (isset($execCfgSave->features)
        && isset($execCfgSave->features->exec_duration)
        && !empty($execCfgSave->features->exec_duration->enabled)) {
        $executionDuration = strval($payload['execution_duration'] ?? '');
    }
    // legacy copyAttFromLEXEC checkbox -> '1' when checked (see
    // inc_exec_img_controls.tpl:71); surfaced to the frontend as
    // 'copy_att_from_lexec'
    $copyAttFromLEXEC = (isset($payload['copy_att_from_lexec'])
        && in_array(strtolower(strval($payload['copy_att_from_lexec'])),
                    ['1', 'true', 'on', 'yes']));
    // Refs #1161: legacy copyIssues checkbox (exec_controls.inc.tpl:74-79,
    // exec_img_controls.inc.tpl:91-97 -> name 'copyIssues[tcversion_id]').
    // Gated on exec_cfg->copyLatestExecIssues->enabled exactly like the legacy
    // form, so a forged payload cannot enable a config-disabled feature.
    $copyIssuesFlag = (isset($payload['copy_issues'])
        && in_array(strtolower(strval($payload['copy_issues'])),
                    ['1', 'true', 'on', 'yes'])
        && isset($execCfgSave->copyLatestExecIssues)
        && !empty($execCfgSave->copyLatestExecIssues->enabled));
    $stepsIn = isset($payload['steps']) && is_array($payload['steps'])
        ? $payload['steps'] : [];

    if ($tcaseId <= 0 || $tcversionId <= 0 || $versionNumber <= 0) {
        http_response_code(400);
        out(['status' => 'error',
             'message' => 'Missing tcase_id/tcversion_id/version_number']);
    }

    $resultsCfg = config_get('results');
    // payload carries STATUS CODES ('p','f','b','n',...) exactly as served
    // by ?action=init -> statuses[].code
    if (!isset($resultsCfg['code_status'][$statusCode])) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid status code']);
    }

    // build must belong to the plan and be executable (active+open), exactly
    // what the legacy UI offered; closed/inactive builds are rejected here
    $validBuild = false;
    $rawBuilds = $tplanMgr->get_builds($tplanId);
    if (!is_null($rawBuilds)) {
        foreach ($rawBuilds as $bid => $b) {
            if (intval($bid) === $buildId
                && intval($b['active']) === 1 && intval($b['is_open']) === 1) {
                $validBuild = true;
                break;
            }
        }
    }
    if (!$validBuild) {
        http_response_code(400);
        out(['status' => 'error',
             'message' => 'Invalid or non-executable build for this plan']);
    }

    // version must still be linked to the plan
    $lt = tlObjectWithDB::getDBTables(array('testplan_tcversions'));
    $lr = $db->get_recordset(
        "SELECT id FROM {$lt['testplan_tcversions']}" .
        " WHERE testplan_id = {$tplanId} AND tcversion_id = {$tcversionId}");
    if (is_null($lr) || count($lr) == 0) {
        http_response_code(400);
        out(['status' => 'error',
             'message' => 'Version is not linked to this test plan']);
    }

    $notRun = $resultsCfg['status_code']['not_run'];
    if ($statusCode === $notRun) {
        // legacy parity: write_execution() ignores not_run results entirely
        out(['status' => 'ok', 'saved' => false, 'reason' => 'not_run']);
    }

    // shape the data exactly the way exec.inc.php:write_execution() expects
    $execSign = new stdClass();
    $execSign->tproject_id = $tprojectId;
    $execSign->tplan_id = $tplanId;
    $execSign->build_id = $buildId;
    $execSign->platform_id = $platformId;
    $execSign->user_id = $userId;

    $execData = array();
    $execData['statusSingle'][$tcversionId] = $statusCode;
    $execData['tc_version'][$tcversionId] = $tcaseId;
    $execData['version_number'][$tcversionId] = $versionNumber;
    // write_execution() applies prepare_string() itself for single saves
    $execData['notes'][$tcversionId] = trim($notes);
    $execData['execution_duration'] = $executionDuration;

    // step-level results: keys are STEP IDS (like legacy step_notes[] inputs);
    // every submitted id must belong to THIS version (tcsteps.parent_id),
    // otherwise forged ids could touch unrelated partial-execution rows
    if (count($stepsIn) > 0) {
        $stepNotes = array();
        $stepStatus = array();
        $wanted = array_map('intval', array_keys($stepsIn));
        $validStepIds = array();
        if (count($wanted) > 0) {
            // NOTE: tcsteps is not part of tlObjectWithDB's table dictionary
            // (exec.inc.php references it as DB_TABLE_PREFIX.'tcsteps' too);
            // the step -> tcversion relation lives in nodes_hierarchy
            $nhTables = tlObjectWithDB::getDBTables(array('nodes_hierarchy'));
            $tcstepsTable = DB_TABLE_PREFIX . 'tcsteps';
            $stRs = $db->get_recordset(
                "SELECT S.id FROM {$tcstepsTable} S" .
                " JOIN {$nhTables['nodes_hierarchy']} NH ON NH.id = S.id" .
                " WHERE NH.parent_id = {$tcversionId}" .
                " AND S.id IN (" . implode(',', $wanted) . ")");
            if (!is_null($stRs)) {
                foreach ($stRs as $sr) { $validStepIds[intval($sr['id'])] = 1; }
            }
        }
        foreach ($stepsIn as $sid => $sv) {
            $sid = intval($sid);
            if ($sid <= 0 || !isset($validStepIds[$sid])) { continue; }
            $sn = isset($sv['notes']) ? strval($sv['notes']) : '';
            $ss = isset($sv['status'])
                ? strtolower(trim(strval($sv['status']))) : $notRun;
            if (!isset($resultsCfg['code_status'][$ss])) { $ss = $notRun; }
            $stepNotes[$sid] = $sn;
            $stepStatus[$sid] = $ss; // code, passed through unchanged
        }
        if (count($stepNotes) > 0) {
            $execData['step_notes'] = $stepNotes;
            $execData['step_status'] = $stepStatus;
            // deleteStepsPartialExec() reads the request superglobal
            $_REQUEST['step_notes'] = $stepNotes;
        }
    }

    // execution-time custom field values (Refs #791): the Execute Tests form
    // submits them under the exact legacy input names
    // 'custom_field_<type>_<id>_<tcaseId>' (checkbox / multiselection carry
    // '[]' which PHP folds into array values; date/datetime add '_input' /
    // '_hour' / '_minute' / '_second' segments). Forward them into $execData
    // so write_execution() -> execution_values_to_db() persists them onto the
    // new execution row. Only accept names whose (type,id) belongs to a real
    // execution-time custom field linked to this test case version, so a
    // forged payload cannot write unrelated values.
    $cfPrefix = 'custom_field_';
    $allowedCf = [];
    try {
        $saveTcaseMgr = new testcase($db);
        $cfDefs = $saveTcaseMgr->get_linked_cfields_at_execution(
            $tcversionId, null, null, null, null, $tprojectId);
        if (is_array($cfDefs)) {
            foreach ($cfDefs as $cf) {
                $allowedCf[intval($cf['type']) . '_' . intval($cf['id'])] = 1;
            }
        }
    } catch (\Throwable $e) {
        $allowedCf = [];
    }
    foreach ($payload as $pName => $pVal) {
        if (strncmp($pName, $cfPrefix, strlen($cfPrefix)) !== 0) { continue; }
        // input name 'custom_field_<type>_<id>_<tcaseId>' explodes on '_' with
        // 'custom_field' itself containing an underscore, so positions are:
        // 0='custom' 1='field' 2=type 3=id 4=tcaseId (5 parts).
        $parts = explode('_', $pName);
        if (count($parts) < 5) { continue; }
        $typeIdKey = $parts[2] . '_' . $parts[3];
        if (!isset($allowedCf[$typeIdKey])) { continue; }
        $execData[$pName] = $pVal;
    }

    // legacy copyAttFromLEXEC: capture the latest execution id on context
    // (tcversion + plan + platform + build) BEFORE writing, so we can copy
    // its attachments onto the brand-new execution after it is inserted.
    // Mirrors execSetResults.php processTestCase() -> testcase::getLatestExecIDInContext.
    $latestExecIDInContext = -1;
    if ($copyAttFromLEXEC) {
        try {
            $ctx = new stdClass();
            $ctx->testplan_id = $tplanId;
            $ctx->platform_id = $platformId > 0 ? $platformId : 0;
            $ctx->build_id = $buildId;
            $ctxTcaseMgr = new testcase($db);
            $latestExecIDInContext =
                $ctxTcaseMgr->getLatestExecIDInContext($tcversionId, $ctx);
        } catch (Exception $e) {
            $latestExecIDInContext = -1;
        }
    }

    // Refs #1161: 'Copy issues from latest execution' (legacy copyIssues ->
    // testcase::getSystemWideLastestExecutionID(), testcase.class.php:8433).
    // The source is the system-wide latest execution of THIS version, captured
    // BEFORE write_execution() so the fresh row cannot become the source.
    $copyLexecId = 0;
    if ($copyIssuesFlag) {
        try {
            $copyTcaseMgr = new testcase($db);
            $copyLexecId =
                intval($copyTcaseMgr->getSystemWideLastestExecutionID($tcversionId));
        } catch (Exception $e) {
            $copyLexecId = 0;
        }
    }

    $issueTracker = null;
    write_execution($db, $execSign, $execData, $issueTracker);

    // legacy "Assign execution task to me" checkbox (execSetResults.php:208-219):
    // claim this test case version for the current user when it has NO tester
    // assignment yet. assignment_mgr->assign() is idempotent (skips rows that
    // already exist), so re-checking on a later save cannot duplicate rows.
    if (isset($payload['assign_task'])
        && in_array(strtolower(strval($payload['assign_task'])),
                    ['1', 'true', 'on', 'yes'])) {
        try {
            $asgPlatform = $platformId > 0 ? $platformId : 0; // -1 => no-platform plans
            $fid = $tplanMgr->getFeatureID($tplanId, $asgPlatform, $tcversionId);
            if ($fid > 0) {
                $taskMgr = new assignment_mgr($db);
                $taskDomain = $taskMgr->get_available_types();
                $taskStatusDomain = $taskMgr->get_available_status();
                $fmap[$fid]['user_id'] = $fmap[$fid]['assigner_id'] = $userId;
                $fmap[$fid]['build_id'] = $buildId;
                $fmap[$fid]['type'] = $taskDomain['testcase_execution']['id'];
                $fmap[$fid]['status'] = $taskStatusDomain['open']['id'];
                $taskMgr->assign($fmap);
            }
        } catch (\Throwable $e) {
            // assignment creation is best-effort like the rest of the save
            // side-effects; never fail the whole execution write
        }
    }

    // read back the fresh execution row for the response
    $et = tlObjectWithDB::getDBTables(array('executions'));
    $storedPlatform = $platformId > 0 ? $platformId : 0;
    $fr = $db->get_recordset(
        "SELECT id, execution_ts FROM {$et['executions']}" .
        " WHERE testplan_id = {$tplanId} AND build_id = {$buildId}" .
        " AND platform_id = {$storedPlatform}" .
        " AND tcversion_id = {$tcversionId}" .
        " ORDER BY id DESC");
    $newExecId = (!is_null($fr) && count($fr) > 0)
        ? intval($fr[0]['id']) : 0;
    $newTs = (!is_null($fr) && count($fr) > 0)
        ? strval($fr[0]['execution_ts']) : '';

    // Copy attachments from the latest execution of this context onto the
    // fresh run (execution-level + step-level), the exact legacy flow from
    // execSetResults.php:168-205.
    if ($copyAttFromLEXEC && $newExecId > 0 && $latestExecIDInContext > 0) {
        try {
            $fileRepo = tlAttachmentRepository::create($db);
            $fileRepo->copyAttachments($latestExecIDInContext,
                $newExecId, 'executions');

            // step-level attachments: copy per execution_tcsteps row,
            // matched by step_number exactly like the legacy loop
            $stepsTbl = DB_TABLE_PREFIX . 'execution_tcsteps';
            $tcstepsTbl = DB_TABLE_PREFIX . 'tcsteps';
            $sql = "SELECT step_number, tcstep_id, EXTCS.id AS tcsexe_id" .
                   " FROM {$tcstepsTbl} TCS" .
                   " JOIN {$stepsTbl} EXTCS ON EXTCS.tcstep_id = TCS.id" .
                   " WHERE EXTCS.execution_id = ";
            $from = (array)$db->fetchRowsIntoMap(
                $sql . $latestExecIDInContext, 'step_number');
            $to = (array)$db->fetchRowsIntoMap(
                $sql . $newExecId, 'step_number');
            foreach ($from as $stepNum => $sxelem) {
                if (isset($to[$stepNum])) {
                    $fileRepo->copyAttachments($sxelem['tcsexe_id'],
                        $to[$stepNum]['tcsexe_id'], 'execution_tcsteps');
                }
            }
        } catch (Exception $e) {
            // copying is best-effort; never fail the whole save
        }
    }

    // Refs #1161: re-link the bug ids of the source execution onto the fresh
    // one (legend: lib/functions/exec.inc.php:766 copyIssues()).
    $copyIssuesInfo = ['status_ok' => 0, 'copied' => 0];
    if ($copyIssuesFlag && $newExecId > 0
        && $copyLexecId > 0 && $copyLexecId !== $newExecId) {
        try {
            $bugTbl = tlObjectWithDB::getDBTables(array('execution_bugs'));
            $blist = $db->fetchRowsIntoMap(
                "SELECT bug_id FROM {$bugTbl['execution_bugs']}" .
                " WHERE execution_id = " . intval($copyLexecId), 'bug_id');
            if (is_array($blist) && count($blist) > 0) {
                copyIssues($db, $copyLexecId, $newExecId);
                $copyIssuesInfo = ['status_ok' => 1, 'copied' => count($blist)];
                logAuditEvent('Issues copied from execution ' . $copyLexecId .
                    ' to execution ' . $newExecId,
                    'CREATE', $newExecId, 'executions');
            }
        } catch (\Throwable $e) {
            $copyIssuesInfo = ['status_ok' => 0, 'copied' => 0];
        }
    }

    // Upload attachments at EXECUTION level, same sink the legacy
    // write_execution() uses (addAttachmentsToExec, exec.inc.php:206-216,
    // 1036+). The frontend posts this dedicated 'exec_attachments' field
    // (NOT 'uploadedFile') so the legacy write_execution() upload branch
    // never inspects/var_dump-pollutes the response - the BFF owns the
    // execution-level attachment upload here.
    $uploadedCount = 0;
    $sentCount = 0;
    if ($newExecId > 0
        && isset($_FILES['exec_attachments'])
        && is_array($_FILES['exec_attachments']['name'])) {
        try {
            $fileRepo = isset($fileRepo) ? $fileRepo : tlAttachmentRepository::create($db);
            $names = (array)$_FILES['exec_attachments']['name'];
            foreach ($names as $i => $fname) {
                if ($fname === '') { continue; }
                $fInfo = array(
                    'name' => strval($fname),
                    'type' => strval($_FILES['exec_attachments']['type'][$i] ?? ''),
                    'size' => intval($_FILES['exec_attachments']['size'][$i] ?? 0),
                    'tmp_name' => strval($_FILES['exec_attachments']['tmp_name'][$i] ?? ''),
                    'error' => intval($_FILES['exec_attachments']['error'][$i] ?? 0),
                    'full_path' => strval($_FILES['exec_attachments']['full_path'][$i] ?? ''),
                );
                if ($fInfo['error'] !== UPLOAD_ERR_OK
                    || $fInfo['size'] <= 0 || $fInfo['tmp_name'] === '') {
                    continue;
                }
                $sentCount++;
                $repOpt = array('allow_empty_title' => TRUE);
                $upx = $fileRepo->insertAttachment(
                    $newExecId, DB_TABLE_PREFIX . 'executions', '',
                    $fInfo, $repOpt);
                if ($upx->statusOK) { $uploadedCount++; }
            }
        } catch (Exception $e) {
            // best-effort; not fatal for the execution write
        }
    }

    out([
        'status' => 'ok',
        'saved' => true,
        'execution_id' => $newExecId,
        'execution_ts' => $newTs,
        'recorded_status' => $statusCode,
        'attachments_uploaded' => $uploadedCount,
        // the user picked files but __none__ reached the repo (e.g. forbidden
        // extension/name filtered by allowed_files): surface it instead of the
        // silent success the legacy flow gives (attachments whitelist)
        'attachments_rejected' => ($sentCount > 0 && $uploadedCount === 0),
        // Refs #1161: outcome of the legacy copyIssues option
        'copy_issues' => [
            'requested' => $copyIssuesFlag ? 1 : 0,
            'status_ok' => $copyIssuesInfo['status_ok'],
            'copied' => $copyIssuesInfo['copied'],
        ],
    ]);
}

// ---------------------------------------------------------------------------
// POST ?action=remoteExec — Refs #1157: legacy "Execute and Save Results"
// (execSetResults.tpl:275 execute_cases -> launchRemoteExec ->
// do_remote_execution). Gated on exec_cfg->enable_test_automation and on the
// test case version being AUTOMATED (tcversions.execution_type = 2), which is
// what the issue asks for ("gate to automated TC versions"). XML-RPC settings
// come from the design-time custom fields via cfield_mgr::getXMLRPCServerParams.
// Mirrors api/execsetresults/index.php remote_exec: on a 'now' answer an
// execution row is written with execution_type = AUTO, and the feedback map is
// returned so the screen can show the server status/notes/scheduled/timestamp.
// ---------------------------------------------------------------------------
if ($action === 'remoteExec') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        out(['status' => 'error', 'message' => 'POST required']);
    }
    $payload = execTestPayload();
    if (!is_array($payload) || count($payload) == 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid request body']);
    }
    $execCfgRe = config_get('exec_cfg');
    if (empty($execCfgRe->enable_test_automation)) {
        http_response_code(403);
        out(['status' => 'error',
             'message' => 'Remote execution is not enabled by configuration']);
    }
    $tplanId = intval($payload['tplan_id'] ?? 0);
    list($tplanMgr, , $tprojectId, ) = execTestResolveContext($db, $user, $tplanId);

    if (!$user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }

    $tcaseId = intval($payload['tcase_id'] ?? 0);
    $tcversionId = intval($payload['tcversion_id'] ?? 0);
    $buildId = intval($payload['build_id'] ?? 0);
    $platformId = intval($payload['platform_id'] ?? 0);
    $platformId = $platformId > 0 ? $platformId : 0;
    if ($tcaseId <= 0 || $tcversionId <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Missing tcase_id/tcversion_id']);
    }

    $validBuild = false;
    $rawBuilds = $tplanMgr->get_builds($tplanId);
    if (!is_null($rawBuilds)) {
        foreach ($rawBuilds as $bid => $b) {
            if (intval($bid) === $buildId
                && intval($b['active']) === 1 && intval($b['is_open']) === 1) {
                $validBuild = true;
                break;
            }
        }
    }
    if (!$validBuild) {
        http_response_code(400);
        out(['status' => 'error',
             'message' => 'Invalid or non-executable build for this plan']);
    }
    // platform must belong to the plan (same guard as the save action above)
    $reLtPlat = tlObjectWithDB::getDBTables(array('testplan_platforms'));
    $validPlatform = ($platformId <= 0);
    if (!$validPlatform) {
        $prs = $db->get_recordset(
            "SELECT id FROM {$reLtPlat['testplan_platforms']}" .
            " WHERE testplan_id = {$tplanId} AND platform_id = {$platformId}");
        $validPlatform = (!is_null($prs) && count($prs) > 0);
    }
    if (!$validPlatform) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid platform for this plan']);
    }

    $tcaseMgr = new testcase($db);
    $basic = $tcaseMgr->tree_manager->get_node_hierarchy_info($tcaseId);
    if (is_null($basic)) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Test case not found']);
    }
    $reTables = tlObjectWithDB::getDBTables(array(
        'tcversions', 'testplan_tcversions', 'nodes_hierarchy'));
    $vr = $db->get_recordset(
        "SELECT V.id, V.version, V.execution_type, NH.parent_id" .
        " FROM {$reTables['tcversions']} V" .
        " JOIN {$reTables['nodes_hierarchy']} NH ON NH.id = V.id" .
        " WHERE V.id = {$tcversionId}");
    if (is_null($vr) || count($vr) == 0
        || intval($vr[0]['parent_id']) !== $tcaseId) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Version does not belong to test case']);
    }
    // "gate to automated TC versions" (issue #1157): only execution_type=2
    // (TESTCASE_EXECUTION_TYPE_AUTO) can be handed to the automation server.
    if (intval($vr[0]['execution_type']) !== TESTCASE_EXECUTION_TYPE_AUTO) {
        http_response_code(400);
        out(['status' => 'error',
             'message' => 'This test case version is not marked as automated']);
    }

    $linkRows = $db->get_recordset(
        "SELECT id FROM {$reTables['testplan_tcversions']}" .
        " WHERE testplan_id = {$tplanId} AND tcversion_id = {$tcversionId}" .
        " AND platform_id = {$platformId} ORDER BY id ASC LIMIT 1");
    if (is_null($linkRows) || count($linkRows) == 0) {
        $linkRows = $db->get_recordset(
            "SELECT id FROM {$reTables['testplan_tcversions']}" .
            " WHERE testplan_id = {$tplanId} AND tcversion_id = {$tcversionId}" .
            " ORDER BY platform_id ASC, id ASC LIMIT 1");
    }
    $featureId = (!is_null($linkRows) && count($linkRows) > 0)
        ? intval($linkRows[0]['id']) : 0;
    if ($featureId <= 0) {
        http_response_code(400);
        out(['status' => 'error',
             'message' => 'Test case is not linked to the test plan']);
    }

    require_once(TL_ABS_PATH . 'lib/functions/remote_exec.php');

    $tcaseInfo = array_merge((array)$basic,
        array('version_id' => $tcversionId));
    $serverCfg = $tcaseMgr->cfield_mgr->getXMLRPCServerParams(
        $tcversionId, $featureId);
    $context = array(
        'tproject_id' => $tprojectId,
        'tplan_id' => $tplanId,
        'platform_id' => $platformId,
        'build_id' => $buildId,
        'user_id' => $userId,
    );
    $execResult = executeTestCase($tcaseInfo, $serverCfg, $context);

    $feedback = array(
        'status' => null,
        'status_verbose' => '',
        'notes' => null,
        'system' => null,
        'scheduled' => null,
        'timestamp' => null,
        'execution_id' => null,
    );
    $systemStatus = strtolower(strval($execResult['system']['status'] ?? ''));
    if ($systemStatus === 'configproblems' || $systemStatus === 'connectionfailure') {
        $feedback['system'] = $execResult['system'];
    } else {
        $trun = isset($execResult['execution']) ? $execResult['execution'] : array();
        if (strval($trun['scheduled'] ?? '') === 'now') {
            $resultsCfgRe = config_get('results');
            $tcStatus = $resultsCfgRe['status_code'];
            $rawResult = strtolower(trim(strval($trun['result'] ?? '')));
            // Servers answer either with a status CODE ('p'/'f'/'b') or with
            // the domain word ('passed'/'failed'/'blocked'). Normalize both
            // before persisting (taeResolveResultStatus parity); unknown
            // answers fall back to Blocked like legacy do_remote_execution.
            if (isset($resultsCfgRe['code_status'][$rawResult])) {
                $statusCode = $rawResult;
            } else if (isset($tcStatus[$rawResult])) {
                $statusCode = $tcStatus[$rawResult];
            } else {
                $statusCode = $tcStatus['blocked'];
            }
            if ($statusCode !== $tcStatus['passed']
                && $statusCode !== $tcStatus['failed']
                && $statusCode !== $tcStatus['blocked']) {
                $statusCode = $tcStatus['blocked'];
            }
            $notes = trim(strval($trun['notes'] ?? ''));
            $versionNumber = intval($vr[0]['version'] ?? 1);
            $execTables = tlObjectWithDB::getDBTables(array('executions'))['executions'];
            $sql = "INSERT INTO {$execTables} " .
                " (testplan_id, platform_id, build_id, tester_id, execution_type," .
                "  tcversion_id, tcversion_number, execution_ts, status, notes)" .
                " VALUES ({$tplanId}, {$platformId}, {$buildId}, {$userId}," .
                TESTCASE_EXECUTION_TYPE_AUTO . ", {$tcversionId}, {$versionNumber}, " .
                $db->db_now() . ", '" .
                $db->prepare_string($statusCode) . "', '" .
                $db->prepare_string($notes) . "')";
            $db->exec_query($sql);
            $feedback['execution_id'] = $db->insert_id();
            $feedback['status'] = $statusCode;
            $feedback['status_verbose'] = strval($trun['resultVerbose'] ?? '');
            $feedback['notes'] = $notes;
        } else {
            $feedback['scheduled'] = strval($trun['scheduled'] ?? '');
            $feedback['timestamp'] = strval($trun['timestampISO'] ?? '');
        }
    }

    out(['status' => 'ok', 'feedback' => $feedback]);
}

if ($action === 'bulkFields') {
    $tplanId = getIntParam('tplan_id');
    $tcaseId = getIntParam('tcase_id');
    list($tplanMgr, , $tprojectId, ) = execTestResolveContext($db, $user, $tplanId);
    if (!$user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }
    $ltBulk = tlObjectWithDB::getDBTables(
        array('testplan_tcversions', 'nodes_hierarchy'));
    $tcMgr = new testcase($db);
    $html = '';
    if ($tcaseId > 0) {
        $lr = $db->get_recordset(
            "SELECT TPTCV.tcversion_id FROM {$ltBulk['testplan_tcversions']} TPTCV" .
            " JOIN {$ltBulk['nodes_hierarchy']} NHTCV" .
            " ON NHTCV.id = TPTCV.tcversion_id" .
            " JOIN {$ltBulk['nodes_hierarchy']} NHTC" .
            " ON NHTC.id = NHTCV.parent_id" .
            " WHERE TPTCV.testplan_id = {$tplanId} AND NHTC.id = {$tcaseId}");
        if (!is_null($lr) && count($lr) > 0) {
            $html = strval($tcMgr->html_table_of_custom_field_inputs(
                $tcaseId, null, 'execution', '_0', null, null, $tprojectId));
        }
    }
    out(['status' => 'ok', 'html' => $html]);
}

if ($action === 'saveBulk') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        out(['status' => 'error', 'message' => 'POST required']);
    }
    $payload = execTestPayload();
    if (!is_array($payload) || count($payload) == 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid request body']);
    }
    $tplanId = intval($payload['tplan_id'] ?? 0);
    list($tplanMgr, , $tprojectId, ) = execTestResolveContext($db, $user, $tplanId);
    if (!$user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }

    $items = isset($payload['items']) && is_array($payload['items'])
        ? $payload['items'] : [];
    if (count($items) == 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'No test cases selected']);
    }
    $rawStatus = $payload['status'] ?? '';
    $defaultStatus = is_array($rawStatus) ? '' : strtolower(trim(strval($rawStatus)));
    $statuses = isset($payload['statuses']) && is_array($payload['statuses'])
        ? $payload['statuses'] : [];
    $rawNotes = $payload['notes'] ?? '';
    $notes = is_array($rawNotes) ? '' : strval($rawNotes);
    $buildId = intval($payload['build_id'] ?? 0);
    $platformId = intval($payload['platform_id'] ?? -1);
    $resultsCfg = config_get('results');
    $notRun = $resultsCfg['status_code']['not_run'];

    $validBuild = false;
    $rawBuilds = $tplanMgr->get_builds($tplanId);
    if (!is_null($rawBuilds)) {
        foreach ($rawBuilds as $bid => $b) {
            if (intval($bid) === $buildId
                && intval($b['active']) === 1 && intval($b['is_open']) === 1) {
                $validBuild = true;
                break;
            }
        }
    }
    if (!$validBuild) {
        http_response_code(400);
        out(['status' => 'error',
             'message' => 'Invalid or non-executable build for this plan']);
    }
    $ltPlat = tlObjectWithDB::getDBTables(array('testplan_platforms'));
    $validPlatform = ($platformId <= 0);
    if (!$validPlatform) {
        $prs = $db->get_recordset(
            "SELECT id FROM {$ltPlat['testplan_platforms']}" .
            " WHERE testplan_id = {$tplanId} AND platform_id = {$platformId}");
        $validPlatform = (!is_null($prs) && count($prs) > 0);
    }
    if (!$validPlatform) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid platform for this plan']);
    }

    $lt = tlObjectWithDB::getDBTables(
        array('testplan_tcversions', 'nodes_hierarchy', 'tcversions'));
    $linked = [];
    $lr = $db->get_recordset(
        "SELECT TPTCV.tcversion_id, NHTC.id AS tcase_id, TCV.version" .
        " FROM {$lt['testplan_tcversions']} TPTCV" .
        " JOIN {$lt['nodes_hierarchy']} NHTCV" .
        " ON NHTCV.id = TPTCV.tcversion_id" .
        " JOIN {$lt['nodes_hierarchy']} NHTC" .
        " ON NHTC.id = NHTCV.parent_id" .
        " JOIN {$lt['tcversions']} TCV ON TCV.id = TPTCV.tcversion_id" .
        " WHERE TPTCV.testplan_id = {$tplanId}");
    if (!is_null($lr)) {
        foreach ($lr as $row) {
            $linked[intval($row['tcversion_id'])] = [
                'tcase_id' => intval($row['tcase_id']),
                'version' => intval($row['version']),
            ];
        }
    }

    $selected = [];
    foreach ($items as $item) {
        if (!is_array($item)) { continue; }
        $tcvId = intval($item['tcversion_id'] ?? 0);
        if ($tcvId <= 0 || !isset($linked[$tcvId])) {
            http_response_code(400);
            out(['status' => 'error',
                 'message' => 'A selected version is not linked to this test plan']);
        }
        $tcId = $linked[$tcvId]['tcase_id'];
        $versionNumber = $linked[$tcvId]['version'];
        $rowStatus = isset($statuses[$tcvId]) ? $statuses[$tcvId] : $defaultStatus;
        $code = is_array($rowStatus) ? '' : strtolower(trim(strval($rowStatus)));
        if (!isset($resultsCfg['code_status'][$code])) {
            http_response_code(400);
            out(['status' => 'error', 'message' => 'Invalid status code']);
        }
        if ($code === $notRun) { continue; }
        $selected[$tcvId] = [
            'tcase_id' => $tcId, 'version_number' => $versionNumber,
            'status' => $code,
        ];
    }
    if (count($selected) == 0) {
        out(['status' => 'ok', 'saved' => 0, 'skipped' => count($items),
             'reason' => 'not_run', 'executions' => []]);
    }

    $executionDuration = '';
    $execCfgBulk = config_get('exec_cfg');
    if (isset($execCfgBulk->features)
        && isset($execCfgBulk->features->exec_duration)
        && !empty($execCfgBulk->features->exec_duration->enabled)) {
        $rawDuration = $payload['execution_duration'] ?? '';
        $executionDuration = is_array($rawDuration) ? '' : strval($rawDuration);
    }

    $execSign = new stdClass();
    $execSign->tproject_id = $tprojectId;
    $execSign->tplan_id = $tplanId;
    $execSign->build_id = $buildId;
    $execSign->platform_id = $platformId;
    $execSign->user_id = $userId;

    $execData = array();
    $execData['do_bulk_save'] = 1;
    $execData['bulk_exec_notes'] = $notes;
    $execData['execution_duration'] = $executionDuration;
    foreach ($selected as $tcvId => $info) {
        $execData['status'][$tcvId] = $info['status'];
        $execData['tc_version'][$tcvId] = $info['tcase_id'];
        $execData['version_number'][$tcvId] = $info['version_number'];
    }

    $tcMgrBulk = new testcase($db);
    $allowedCf = [];
    try {
        $cfDefs = $tcMgrBulk->get_linked_cfields_at_execution(
            array_key_first($selected), null, null, null, null, $tprojectId);
        if (is_array($cfDefs)) {
            foreach ($cfDefs as $cf) {
                $allowedCf[intval($cf['type']) . '_' . intval($cf['id'])] = 1;
            }
        }
    } catch (\Throwable $e) {
        $allowedCf = [];
    }
    foreach ($payload as $pName => $pVal) {
        if (strncmp($pName, 'custom_field_', 13) !== 0) { continue; }
        $parts = explode('_', $pName);
        if (count($parts) < 5 || $parts[4] !== '0') { continue; }
        if (!isset($allowedCf[$parts[2] . '_' . $parts[3]])) { continue; }
        $execData[$pName] = $pVal;
    }

    $issueTrackerBulk = null;
    $written = write_execution($db, $execSign, $execData, $issueTrackerBulk);
    $execSet = is_array($written) && isset($written[0]) && is_array($written[0])
        ? $written[0] : [];
    $executionIds = [];
    foreach ($execSet as $tcvId => $execId) {
        $executionIds[] = ['tcversion_id' => intval($tcvId),
                           'execution_id' => intval($execId)];
    }
    logAuditEvent('Bulk execution: ' . count($executionIds) . ' result(s) saved',
                  'CREATE', $tplanId, 'testplans', 'API');
    out(['status' => 'ok', 'saved' => count($executionIds),
         'skipped' => count($items) - count($selected),
         'executions' => $executionIds]);
}

// POST ?action=savePartialSteps  (JSON body)
// Legacy parity for the "Save steps partial execution" / resume feature
// (lib/execute/execSetResults.php:333-343 handler + 
//  lib/functions/testcase.class.php:9664 saveStepsPartialExec()).
// Persists ONLY the WORK-IN-PROGRESS step results into execution_tcsteps_wip
// WITHOUT writing an executions row; a later full save (?action=save)
// clears these rows via write_execution() (lib/functions/exec.inc.php:111-118).
if ($action === 'savePartialSteps') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        out(['status' => 'error', 'message' => 'POST required']);
    }
    $payload = json_decode(file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid JSON body']);
    }
    $tplanId = intval($payload['tplan_id'] ?? 0);
    list($tplanMgr, , $tprojectId, ) = execTestResolveContext($db, $user, $tplanId);

    // WRITE right required (exec_ro_access is NOT enough), same as ?action=save
    if (!$user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }

    $tcversionId = intval($payload['tcversion_id'] ?? 0);
    $buildId = intval($payload['build_id'] ?? 0);
    $platformId = intval($payload['platform_id'] ?? -1); // -1 = plan has none
    $stepsIn = isset($payload['steps']) && is_array($payload['steps'])
        ? $payload['steps'] : [];

    if ($tcversionId <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Missing tcversion_id']);
    }

    // build must belong to the plan and be executable (active+open), the
    // same gate the full-save action applies
    $validBuild = false;
    $rawBuilds = $tplanMgr->get_builds($tplanId);
    if (!is_null($rawBuilds)) {
        foreach ($rawBuilds as $bid => $b) {
            if (intval($bid) === $buildId
                && intval($b['active']) === 1 && intval($b['is_open']) === 1) {
                $validBuild = true;
                break;
            }
        }
    }
    if (!$validBuild) {
        http_response_code(400);
        out(['status' => 'error',
             'message' => 'Invalid or non-executable build for this plan']);
    }

    // version must still be linked to the plan (same gate as ?action=save),
    // otherwise a privileged user could write WIP rows for a foreign version
    $lt = tlObjectWithDB::getDBTables(array('testplan_tcversions'));
    $lr = $db->get_recordset(
        "SELECT id FROM {$lt['testplan_tcversions']}" .
        " WHERE testplan_id = {$tplanId} AND tcversion_id = {$tcversionId}");
    if (is_null($lr) || count($lr) == 0) {
        http_response_code(400);
        out(['status' => 'error',
             'message' => 'Version is not linked to this test plan']);
    }

    $resultsCfg = config_get('results');
    $notRun = $resultsCfg['status_code']['not_run'];

    // step-level results: keys are STEP IDS; every submitted id must belong
    // to THIS version (tcsteps are nodes whose parent is the version),
    // otherwise forged ids could touch unrelated partial-execution rows
    $stepNotes = array();
    $stepStatus = array();
    if (count($stepsIn) > 0) {
        $wanted = array_map('intval', array_keys($stepsIn));
        $validStepIds = array();
        if (count($wanted) > 0) {
            $nhTables = tlObjectWithDB::getDBTables(array('nodes_hierarchy'));
            $tcstepsTable = DB_TABLE_PREFIX . 'tcsteps';
            $stRs = $db->get_recordset(
                "SELECT S.id FROM {$tcstepsTable} S" .
                " JOIN {$nhTables['nodes_hierarchy']} NH ON NH.id = S.id" .
                " WHERE NH.parent_id = {$tcversionId}" .
                " AND S.id IN (" . implode(',', $wanted) . ")");
            if (!is_null($stRs)) {
                foreach ($stRs as $sr) { $validStepIds[intval($sr['id'])] = 1; }
            }
        }
        foreach ($stepsIn as $sid => $sv) {
            $sid = intval($sid);
            if ($sid <= 0 || !isset($validStepIds[$sid])) { continue; }
            $sn = isset($sv['notes']) ? strval($sv['notes']) : '';
            $ss = isset($sv['status'])
                ? strtolower(trim(strval($sv['status']))) : $notRun;
            if (!isset($resultsCfg['code_status'][$ss])) { $ss = $notRun; }
            $stepNotes[$sid] = $sn;
            $stepStatus[$sid] = $ss;
        }
    }
    if (count($stepNotes) == 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'No step results to save']);
    }

    // ctx mirrors the legacy saveStepsPartialExec handler; platform is
    // normalized the same way the execution write paths store it
    $ctx = new stdClass();
    $ctx->testplan_id = $tplanId;
    $ctx->platform_id = $platformId > 0 ? $platformId : 0;
    $ctx->build_id = $buildId;
    $ctx->tester_id = $userId;

    $wipTcaseMgr = new testcase($db);
    $wipTcaseMgr->saveStepsPartialExec(
        array('notes' => $stepNotes, 'status' => $stepStatus), $ctx);

    out(['status' => 'ok', 'saved' => true,
         'steps' => count($stepNotes), 'build_id' => $buildId]);
}

// POST ?action=deleteExecution  (JSON body: execution_id)
// Deletes ONE execution, mirroring legacy execSetResults.php do_delete
// flow (exec_Delete right + build must be open). Reuses delete_execution()
// so child data (execution_bugs, cfield_execution_values,
// execution_tcsteps, attachments) is cleaned up exactly as the legacy path.
if ($action === 'deleteExecution') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        out(['status' => 'error', 'message' => 'POST required']);
    }
    $payload = json_decode(file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid JSON body']);
    }
    $tplanId = intval($payload['tplan_id'] ?? 0);
    list($tplanMgr, , $tprojectId, ) = execTestResolveContext($db, $user, $tplanId);

    $execId = intval($payload['execution_id'] ?? 0);
    if ($execId <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Missing execution_id']);
    }
    // legacy gate: testplan_execute (execute right) AND the delete right
    // (execSetResults.php checks grants->execute + grants->delete_execution)
    if (!$user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }
    if (!$user->hasRight($db, 'exec_delete', $tprojectId, $tplanId, true)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }

    // the execution must belong to this plan
    $et = tlObjectWithDB::getDBTables(['executions', 'builds']);
    $er = $db->get_recordset(
        "SELECT E.id, E.testplan_id, E.build_id, E.tcversion_id, B.is_open AS build_is_open" .
        " FROM {$et['executions']} E" .
        " LEFT JOIN {$et['builds']} B ON B.id = E.build_id" .
        " WHERE E.id = {$execId}");
    if (is_null($er) || count($er) == 0) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Execution not found']);
    }
    if (intval($er[0]['testplan_id']) !== $tplanId) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Execution does not belong to this test plan']);
    }
    // legacy only allows deleting executions belonging to an open build
    if (intval($er[0]['build_is_open']) !== 1) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Cannot delete an execution of a closed build']);
    }

    $ok = delete_execution($db, $execId);
    if (!$ok) {
        http_response_code(500);
        out(['status' => 'error', 'message' => 'Delete failed']);
    }

    // audit trail ONLY on success, like legacy execSetResults.php:347-355
    $buildInfo = $tplanMgr->get_build_by_id($tplanId, intval($er[0]['build_id']));
    $auditMsg = 'Execution ' . $execId . ' deleted (build: '
        . strval($buildInfo['name'] ?? '') . ', plan: ' . $tplanId . ')';
    logAuditEvent($auditMsg, 'DELETE', $execId, 'execution');

    out(['status' => 'ok', 'deleted' => true, 'execution_id' => $execId]);
}

// POST ?action=updateNotes  (JSON body: execution_id, notes)
// Updates ONLY the execution notes, mirroring legacy editExecution.php doUpdate
// (exec_edit_notes right + build open). Uses updateExecutionNotes().
if ($action === 'updateNotes') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        out(['status' => 'error', 'message' => 'POST required']);
    }
    $payload = json_decode(file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid JSON body']);
    }
    $tplanId = intval($payload['tplan_id'] ?? 0);
    list($tplanMgr, , $tprojectId, ) = execTestResolveContext($db, $user, $tplanId);

    $execId = intval($payload['execution_id'] ?? 0);
    if ($execId <= 0) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Missing execution_id']);
    }
    // legacy gate (editExecution.php checkRights): testplan_execute AND
    // exec_edit_notes; also the inline table only offers edit on open builds
    if (!$user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }
    if (!$user->hasRight($db, 'exec_edit_notes', $tprojectId, $tplanId)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights']);
    }

    $et = tlObjectWithDB::getDBTables(['executions', 'builds']);
    $er = $db->get_recordset(
        "SELECT E.id, E.testplan_id, E.build_id, B.is_open AS build_is_open" .
        " FROM {$et['executions']} E" .
        " LEFT JOIN {$et['builds']} B ON B.id = E.build_id" .
        " WHERE E.id = {$execId}");
    if (is_null($er) || count($er) == 0) {
        http_response_code(404);
        out(['status' => 'error', 'message' => 'Execution not found']);
    }
    if (intval($er[0]['testplan_id']) !== $tplanId) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Execution does not belong to this test plan']);
    }
    if (intval($er[0]['build_is_open']) !== 1) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Cannot edit notes of a closed build']);
    }

    $notes = strval($payload['notes'] ?? '');
    $ok = updateExecutionNotes($db, $execId, $notes) === tl::OK;
    if (!$ok) {
        http_response_code(500);
        out(['status' => 'error', 'message' => 'Update failed']);
    }
    out(['status' => 'ok', 'updated' => true, 'execution_id' => $execId]);
}

// Shared helpers for the "Link Bug to Execution" feature (legacy
// lib/execute/bugAdd.php ?user_action=link + write_execution_bug()).
// Resolve the execution that is the target of a bug link and enforce the
// same gate the legacy screen used (testplan_execute right).
function execBugLinkContext(&$db, &$user, $payload) {
    $tplanId = intval($payload['tplan_id'] ?? 0);
    list(, , $tprojectId, ) = execTestResolveContext($db, $user, $tplanId);
    if (!$user->hasRight($db, 'testplan_execute', $tprojectId, $tplanId)) {
        return null;
    }
    $execId = intval($payload['execution_id'] ?? 0);
    if ($execId <= 0) {
        return null;
    }
    // the execution must belong to the given test plan
    $tables = tlObjectWithDB::getDBTables(array('executions', 'builds'));
    $er = $db->get_recordset(
        "SELECT E.id, E.testplan_id, E.build_id, B.is_open AS build_is_open" .
        " FROM {$tables['executions']} E" .
        " LEFT JOIN {$tables['builds']} B ON B.id = E.build_id" .
        " WHERE E.id = {$execId}");
    if (is_null($er) || count($er) == 0) {
        return null;
    }
    if (intval($er[0]['testplan_id']) !== $tplanId) {
        return null;
    }
    return array('tplanId' => $tplanId, 'tprojectId' => $tprojectId,
                 'execId' => $execId, 'buildIsOpen' => intval($er[0]['build_is_open']) === 1);
}

// POST ?action=linkBug  (JSON body)
// Link an issue (bug) to an execution of the current test plan. Mirrors the
// legacy ?user_action=link flow of lib/execute/bugAdd.php: validate + normalize
// the bug id against the configured issue tracker, then write the linkage into
// execution_bugs via write_execution_bug(). tcstep_id is optional; when given
// the bug is bound to that step (legacy step-level linkage).
if ($action === 'linkBug') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        out(['status' => 'error', 'message' => 'POST required']);
    }
    $payload = json_decode(file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid JSON body']);
    }
    try {
        $ctx = execBugLinkContext($db, $user, $payload);
        if (is_null($ctx)) {
            http_response_code(403);
            out(['status' => 'error', 'message' => 'Insufficient rights or invalid execution']);
        }
        if (!$ctx['buildIsOpen']) {
            http_response_code(400);
            out(['status' => 'error', 'message' => 'Cannot link a bug to an execution of a closed build']);
        }
        $bugId = trim(strval($payload['bug_id'] ?? ''));
        $tcstepId = intval($payload['tcstep_id'] ?? 0);
        if ($bugId === '') {
            http_response_code(400);
            out(['status' => 'error', 'message' => 'Missing bug id']);
        }

        // resolve through the configured issue tracker, same as legacy bugAdd.php
        $tprojectMgr = new testproject($db);
        $info = $tprojectMgr->get_by_id($ctx['tprojectId']);
        $useITS = !empty($info['issue_tracker_enabled'])
            && config_get('exec_cfg')->features->issue_tracker->enabled;

        if ($useITS) {
            $itMgr = new tlIssueTracker($db);
            $its = $itMgr->getInterfaceObject($ctx['tprojectId']);
            if (is_null($its) || !method_exists($its, 'checkBugIDSyntax')) {
                http_response_code(500);
                out(['status' => 'error', 'message' => 'Issue tracker not available']);
            }
            if (!$its->checkBugIDSyntax($bugId)) {
                http_response_code(400);
                out(['status' => 'error',
                     'message' => 'wrong bug ID format (' . $bugId . ')']);
            }
            $bugID = method_exists($its, 'normalizeBugID')
                ? $its->normalizeBugID($bugId)
                : $bugId;
            if (method_exists($its, 'checkBugIDExistence')
                && !$its->checkBugIDExistence($bugID)) {
                http_response_code(400);
                out(['status' => 'error',
                     'message' => 'bug ' . $bugID . ' does not exist on the bug tracker']);
            }
            $bugId = $bugID;
        }

        $ok = write_execution_bug($db, $ctx['execId'], $bugId, $tcstepId);
        if (!$ok) {
            http_response_code(500);
            out(['status' => 'error', 'message' => 'Link failed']);
        }
        logAuditEvent(
            'Bug ' . $bugId . ' linked to execution ' . $ctx['execId'] .
            ($tcstepId > 0 ? ' (step ' . $tcstepId . ')' : ''),
            'CREATE', $ctx['execId'], 'executions');
        out(['status' => 'ok', 'linked' => true, 'execution_id' => $ctx['execId'],
             'tcstep_id' => $tcstepId, 'bug_id' => $bugId]);
    } catch (\Throwable $e) {
        http_response_code(500);
        out(['status' => 'error', 'message' => $e->getMessage()]);
    }
}

// POST ?action=createBug  (JSON body)
// Create a brand new issue on the configured issue tracker (GitHub) from
// TestLink and link it to the execution. Mirrors the legacy
// ?user_action=doCreate flow of lib/execute/bugAdd.php: build a title
// (summary) + description, call its->addIssue() which returns the new issue
// id, then write_execution_bug() to bind it to the execution (or a tcstep).
// Requires tlCanCreateIssue (the tracker adapter exposing addIssue()).
if ($action === 'createBug') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        out(['status' => 'error', 'message' => 'POST required']);
    }
    $payload = json_decode(file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid JSON body']);
    }
    try {
        $ctx = execBugLinkContext($db, $user, $payload);
        if (is_null($ctx)) {
            http_response_code(403);
            out(['status' => 'error', 'message' => 'Insufficient rights or invalid execution']);
        }
        if (!$ctx['buildIsOpen']) {
            http_response_code(400);
            out(['status' => 'error', 'message' => 'Cannot create a bug for an execution of a closed build']);
        }
        $summary = trim(strval($payload['bug_summary'] ?? ''));
        $tcstepId = intval($payload['tcstep_id'] ?? 0);
        if ($summary === '') {
            http_response_code(400);
            out(['status' => 'error', 'message' => 'Missing bug summary']);
        }

        $tprojectMgr = new testproject($db);
        $info = $tprojectMgr->get_by_id($ctx['tprojectId']);
        $useITS = !empty($info['issue_tracker_enabled'])
            && config_get('exec_cfg')->features->issue_tracker->enabled;
        if (!$useITS) {
            http_response_code(400);
            out(['status' => 'error', 'message' => 'Issue tracker is disabled']);
        }
        $itMgr = new tlIssueTracker($db);
        $its = $itMgr->getInterfaceObject($ctx['tprojectId']);
        if (is_null($its) || !method_exists($its, 'addIssue')) {
            http_response_code(500);
            out(['status' => 'error', 'message' => 'Issue tracker cannot create issues']);
        }

        $description = trim(strval($payload['bug_description'] ?? ''));
        if ($description === '') {
            $description = 'Created from TestLink execution ' . $ctx['execId'];
        }

        $rs = $its->addIssue($summary, $description);
        if (!is_array($rs) || empty($rs['status_ok']) || intval($rs['id']) <= 0) {
            http_response_code(500);
            out(['status' => 'error',
                 'message' => (is_array($rs) && !empty($rs['msg'])) ? $rs['msg'] : 'Bug creation failed']);
        }
        $newId = strval($rs['id']);

        $ok = write_execution_bug($db, $ctx['execId'], $newId, $tcstepId);
        if (!$ok) {
            http_response_code(500);
            out(['status' => 'error', 'message' => 'Link failed after creating the bug']);
        }
        logAuditEvent(
            'Bug ' . $newId . ' created and linked to execution ' . $ctx['execId'] .
            ($tcstepId > 0 ? ' (step ' . $tcstepId . ')' : ''),
            'CREATE', $ctx['execId'], 'executions');
        out(['status' => 'ok', 'created' => true, 'linked' => true,
             'execution_id' => $ctx['execId'], 'tcstep_id' => $tcstepId,
             'bug_id' => $newId]);
    } catch (\Throwable $e) {
        http_response_code(500);
        out(['status' => 'error', 'message' => $e->getMessage()]);
    }
}

// POST ?action=unlinkBug  (JSON body)
// Remove a bug link from an execution (legacy bugDelete.php).
if ($action === 'unlinkBug') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        out(['status' => 'error', 'message' => 'POST required']);
    }
    $payload = json_decode(file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Invalid JSON body']);
    }
    $ctx = execBugLinkContext($db, $user, $payload);
    if (is_null($ctx)) {
        http_response_code(403);
        out(['status' => 'error', 'message' => 'Insufficient rights or invalid execution']);
    }
    $bugId = trim(strval($payload['bug_id'] ?? ''));
    $tcstepId = intval($payload['tcstep_id'] ?? 0);
    if ($bugId === '') {
        http_response_code(400);
        out(['status' => 'error', 'message' => 'Missing bug id']);
    }
    $ok = write_execution_bug($db, $ctx['execId'], $bugId, $tcstepId, true);
    out(['status' => 'ok', 'unlinked' => true, 'execution_id' => $ctx['execId'],
         'tcstep_id' => $tcstepId, 'bug_id' => $bugId]);
}

http_response_code(400);
out(['status' => 'error', 'message' => 'Bad request']);