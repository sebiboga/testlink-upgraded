<?php
/**
 * Classic Requirement Search - BFF API
 * URL: /api/reqclassicsearch/index.php
 *
 * Modern replacement for the legacy pair lib/requirements/reqSearchForm.php +
 * lib/requirements/reqSearch.php (Refs #2185). The legacy controllers rendered
 * a criteria form and an ExtJS results table; authorization was a bare session
 * check and the criteria were interpolated straight into SQL.
 *
 * Contract:
 *   GET|HEAD ?action=init&tproject_id=N[&<criteria>=..]
 *      -> criteria domains + echoed (deep-linkable) criteria
 *   GET|HEAD ?action=search&tproject_id=N[&<criteria>=..]
 *      -> grouped requirement matches
 *
 *   400 invalid_parameter | 401 not_authenticated | 403 no_right
 *   404 tproject_not_found | 405 wrong_method | 500 server_error
 */
require_once(__DIR__ . '/../../config.inc.php');
require_once(__DIR__ . '/../../config_db.inc.php');
require_once('common.php');

doSessionStart();
require_once(__DIR__ . '/../_guard.php');
bffSameOriginGuard();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$db = new database(DB_TYPE);
doDBConnect($db);

function out($data) { echo json_encode($data); exit; }

function failOut($http, $message, $machine)
{
    http_response_code($http);
    out(array('status' => 'error', 'code' => $machine, 'message' => $message));
}

set_exception_handler(function ($e) {
    error_log('api/reqclassicsearch: ' . $e->getMessage());
    if (!headers_sent()) { http_response_code(500); }
    echo json_encode(array('status' => 'error', 'code' => 'server_error',
        'message' => 'Internal error'));
    exit;
});

$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    failOut(405, 'This action only accepts GET', 'wrong_method');
}

$action = 'init';
if (isset($_REQUEST['action'])) {
    if (!is_scalar($_REQUEST['action'])) {
        tLog('non-scalar action - Classic Requirement Search refused', 'WARNING');
        failOut(400, 'Invalid value for action', 'invalid_parameter');
    }
    $action = trim((string)$_REQUEST['action']);
}
if ($action !== 'init' && $action !== 'search') {
    failOut(400, 'Unknown action', 'unknown_action');
}

$userId = isset($_SESSION['userID']) ? intval($_SESSION['userID']) : 0;
if ($userId <= 0) {
    failOut(401, 'Not authenticated', 'not_authenticated');
}
$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    failOut(401, 'Not authenticated', 'not_authenticated');
}
bffEnforceSession($db);

// --- test project resolution -------------------------------------------------
if (isset($_REQUEST['tproject_id']) && !is_scalar($_REQUEST['tproject_id'])) {
    tLog('non-scalar tproject_id - Classic Requirement Search refused', 'WARNING');
    failOut(400, 'Invalid value for tproject_id', 'invalid_parameter');
}
$rawTp = isset($_REQUEST['tproject_id']) ? trim((string)$_REQUEST['tproject_id']) : '';
if ($rawTp === '') {
    $tprojectId = isset($_SESSION['testprojectID']) ? intval($_SESSION['testprojectID']) : 0;
} elseif (preg_match('/^[0-9]+$/', $rawTp) === 1) {
    $tprojectId = intval($rawTp);
} else {
    failOut(400, 'Invalid test project id', 'invalid_tproject');
}
if ($tprojectId <= 0) {
    failOut(400, 'Invalid test project id', 'invalid_tproject');
}

// Checked on the ADDRESSED project BEFORE it is resolved, so an unauthorized
// caller cannot use this endpoint as a test-project existence oracle.
if (!($user->hasRight($db, 'mgt_view_req', $tprojectId) ||
      $user->hasRight($db, 'mgt_modify_req', $tprojectId))) {
    tLog('mgt_view_req missing on test project ' . $tprojectId
        . ' - Classic Requirement Search refused', 'WARNING');
    failOut(403, 'You are not authorized to view requirements of this test project', 'no_right');
}

$tprojectMgr = new testproject($db);
$info = $tprojectMgr->get_by_id($tprojectId);
if (is_null($info)) {
    failOut(404, 'Test project not found', 'tproject_not_found');
}

// --- criteria ----------------------------------------------------------------
// Every criterion is scalar, trimmed and bounded; no value is ever treated as
// markup by the client and every string is escaped through prepare_string().
function crit($key, $max)
{
    if (!isset($_REQUEST[$key])) { return ''; }
    if (!is_scalar($_REQUEST[$key])) {
        tLog('non-scalar criterion ' . $key . ' - Classic Requirement Search refused', 'WARNING');
        failOut(400, 'Invalid value for ' . $key, 'invalid_parameter');
    }
    $v = trim((string)$_REQUEST[$key]);
    if (strlen($v) > $max) { $v = substr($v, 0, $max); }
    return $v;
}

function intCrit($key)
{
    if (!isset($_REQUEST[$key])) { return 0; }
    if (!is_scalar($_REQUEST[$key])) {
        tLog('non-scalar criterion ' . $key . ' - Classic Requirement Search refused', 'WARNING');
        failOut(400, 'Invalid value for ' . $key, 'invalid_parameter');
    }
    $v = trim((string)$_REQUEST[$key]);
    return preg_match('/^[0-9]+$/', $v) === 1 ? intval($v) : 0;
}

$textKeys = array(
    'requirement_document_id' => 255, 'version' => 32, 'name' => 255,
    'scope' => 2000, 'log_message' => 2000, 'tcid' => 255,
    'creation_date_from' => 10, 'creation_date_to' => 10,
    'modification_date_from' => 10, 'modification_date_to' => 10,
);
$criteria = array();
foreach ($textKeys as $key => $max) {
    $criteria[$key] = crit($key, $max);
}
foreach (array('creation_date_from', 'creation_date_to', 'modification_date_from', 'modification_date_to') as $dk) {
    if ($criteria[$dk] !== '' && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $criteria[$dk]) !== 1) {
        failOut(400, 'Invalid value for ' . $dk, 'invalid_parameter');
    }
}
$criteria['reqStatus'] = crit('reqStatus', 32);
$criteria['reqType'] = crit('reqType', 32);
$criteria['relation_type'] = crit('relation_type', 32);
$criteria['coverage'] = intCrit('coverage');
$criteria['custom_field_id'] = intCrit('custom_field_id');
$criteria['custom_field_value'] = crit('custom_field_value', 2000);

// --- domains -----------------------------------------------------------------
$reqCfg = config_get('req_cfg');
$statuses = array();
foreach (init_labels($reqCfg->status_labels) as $code => $label) {
    $statuses[] = array('code' => (string)$code, 'label' => (string)$label);
}
$types = array();
foreach (init_labels($reqCfg->type_labels) as $code => $label) {
    $types[] = array('code' => (string)$code, 'label' => (string)$label);
}

$relations = array();
$reqMgr = new requirement_mgr($db);
$relSelect = $reqMgr->init_relation_type_select();
$equalRelations = isset($relSelect['equal_relations']) && is_array($relSelect['equal_relations'])
    ? $relSelect['equal_relations'] : array();
if (isset($relSelect['items']) && is_array($relSelect['items'])) {
    foreach ($relSelect['items'] as $code => $label) {
        // Legacy reqSearchForm.php:65-73 turns direction-less ("related to")
        // relations into a bare type id; reqSearch.php then searches BOTH
        // source and destination for it. Directional relations keep their
        // _source / _destination suffix and search one side only.
        if (in_array($code, $equalRelations, true)) {
            $code = str_replace('_source', '', (string)$code);
        }
        $relations[] = array('code' => (string)$code, 'label' => (string)$label);
    }
}

$cfields = array();
$designCf = $tprojectMgr->cfield_mgr->get_linked_cfields_at_design(
    $tprojectId, cfield_mgr::ENABLED, null, 'requirement');
if (!is_null($designCf)) {
    foreach ($designCf as $cfId => $cf) {
        $cfields[] = array('id' => intval($cfId), 'label' => (string)$cf['label']);
    }
}

$tcPrefix = (string)$tprojectMgr->getTestCasePrefix($tprojectId)
    . config_get('testcase_cfg')->glue_character;

$context = array(
    'tproject_id'   => $tprojectId,
    'tproject_name' => (string)$info['name'],
    'tc_prefix'     => $tcPrefix,
    'user_login'    => (string)$user->login,
    'can_manage'    => $user->hasRight($db, 'mgt_modify_req', $tprojectId) ? 1 : 0,
);

$domains = array(
    'statuses' => $statuses,
    'types' => $types,
    'relations' => $relations,
    'customFields' => $cfields,
    'coverageEnabled' => !is_null($reqCfg->expected_coverage_management) ? 1 : 0,
    'relationsEnabled' => !empty($reqCfg->relations->enable) ? 1 : 0,
    'maxRows' => isset($reqCfg->search->max_qty_for_display)
        ? intval($reqCfg->search->max_qty_for_display) : 0,
);

// An arbitrary custom-field id is not a valid criterion for this project;
// drop it rather than letting a caller probe values of unrelated fields.
if ($criteria['custom_field_id'] > 0) {
    $knownCf = false;
    foreach ($cfields as $cf) {
        if ($cf['id'] === $criteria['custom_field_id']) { $knownCf = true; break; }
    }
    if (!$knownCf) {
        $criteria['custom_field_id'] = 0;
        $criteria['custom_field_value'] = '';
    }
}

if ($action === 'init') {
    out(array('status' => 'ok', 'context' => $context,
        'domains' => $domains, 'criteria' => $criteria));
}

// --- search ------------------------------------------------------------------
// Legacy build_search_sql() searches BOTH versions and revisions with a UNION.
// The two branches are built separately because some criteria live only on
// req_versions (version number, coverage, linked test case) while the free-text
// fields exist on revisions too. Values are escaped with prepare_string() /
// prepare_int() - unlike the legacy string interpolation.
$tables = tlObjectWithDB::getDBTables(array('cfield_design_values', 'nodes_hierarchy',
    'req_relations', 'req_specs', 'req_versions', 'req_revisions', 'requirements',
    'req_coverage', 'tcversions'));

function branchSql($db, $tables, $criteria, $tprojectId, $tcPrefix, $revision)
{
    $alias = $revision ? 'REQR' : 'REQV';
    $objAlias = $revision ? 'REQR' : 'REQV';
    $where = array();
    $joins = '';

    $likeFields = array(
        'name' => $revision ? 'REQR.name' : 'NH_REQ.name',
        'requirement_document_id' => $revision ? 'REQR.req_doc_id' : 'REQ.req_doc_id',
        'scope' => $alias . '.scope',
        'log_message' => $alias . '.log_message',
    );
    foreach ($likeFields as $key => $field) {
        if ($criteria[$key] !== '') {
            $where[] = $field . " LIKE '%" . $db->prepare_string($criteria[$key]) . "%'";
        }
    }
    foreach (array('reqStatus' => 'status', 'reqType' => 'type') as $key => $field) {
        if ($criteria[$key] !== '') {
            $where[] = $alias . '.' . $field . " = '" . $db->prepare_string($criteria[$key]) . "'";
        }
    }
    $dateExpr = array(
        'creation_date_from' => 'creation_ts >= ', 'creation_date_to' => 'creation_ts <= ',
        'modification_date_from' => 'modification_ts >= ', 'modification_date_to' => 'modification_ts <= ',
    );
    foreach ($dateExpr as $key => $expr) {
        if ($criteria[$key] !== '') {
            $suffix = strpos($key, '_to') !== false ? ' 23:59:59' : ' 00:00:00';
            $where[] = $alias . '.' . $expr . "'"
                . $db->prepare_string($criteria[$key] . $suffix) . "'";
        }
    }

    if (!$revision && $criteria['version'] !== '') {
        $where[] = 'REQV.version = ' . $db->prepare_int($criteria['version']);
    }
    if ($criteria['coverage'] > 0) {
        $where[] = $alias . '.expected_coverage = ' . $db->prepare_int($criteria['coverage']);
    }
    if ($criteria['custom_field_id'] > 0) {
        $joins .= ' JOIN ' . $tables['cfield_design_values'] . ' CFD ON CFD.node_id = '
            . $objAlias . '.id';
        $where[] = 'CFD.field_id = ' . $db->prepare_int($criteria['custom_field_id']);
        if ($criteria['custom_field_value'] !== '') {
            $where[] = "CFD.value LIKE '%" . $db->prepare_string($criteria['custom_field_value']) . "%'";
        }
    }
    if ($criteria['tcid'] !== '' && $criteria['tcid'] !== $tcPrefix) {
        $externalId = str_replace($tcPrefix, '', $criteria['tcid']);
        $joins .= ' JOIN ' . $tables['req_coverage'] . ' RC ON RC.req_version_id = REQV.id'
            . ' JOIN ' . $tables['tcversions'] . ' TCV ON TCV.id = RC.tcversion_id';
        $where[] = 'TCV.tc_external_id = ' . $db->prepare_string($externalId);
    }
    if ($criteria['relation_type'] !== '') {
        $parts = explode('_', $criteria['relation_type'], 2);
        $relType = $db->prepare_int($parts[0]);
        if (isset($parts[1]) && in_array($parts[1], array('source', 'destination'), true)) {
            $side = 'RR.' . $parts[1] . '_id = REQ.id';
        } else {
            $side = '(RR.source_id = REQ.id OR RR.destination_id = REQ.id)';
        }
        $joins .= ' JOIN ' . $tables['req_relations'] . ' RR ON (' . $side . ')'
            . ' AND RR.relation_type = ' . $relType;
    }

    // A requirement belongs to the addressed project through its specification.
    $where[] = 'REQ.srs_id IN (SELECT id FROM ' . $tables['req_specs']
        . ' WHERE testproject_id = ' . $db->prepare_int($tprojectId) . ')';

    if ($revision) {
        $select = 'SELECT REQ.id, REQR.req_doc_id, REQR.name, REQR.parent_id AS version_id,'
            . ' REQV.version, REQR.revision, REQR.id AS revision_id';
        $from = ' FROM ' . $tables['requirements'] . ' REQ'
            . ' JOIN ' . $tables['nodes_hierarchy'] . ' NH_REQ ON NH_REQ.id = REQ.id'
            . ' JOIN ' . $tables['nodes_hierarchy'] . ' NH_REQV ON NH_REQV.parent_id = REQ.id'
            . ' JOIN ' . $tables['req_versions'] . ' REQV ON REQV.id = NH_REQV.id'
            . ' JOIN ' . $tables['req_revisions'] . ' REQR ON REQR.parent_id = REQV.id';
    } else {
        $select = 'SELECT REQ.id, REQ.req_doc_id, NH_REQ.name, REQV.id AS version_id,'
            . ' REQV.version, REQV.revision, -1 AS revision_id';
        $from = ' FROM ' . $tables['requirements'] . ' REQ'
            . ' JOIN ' . $tables['nodes_hierarchy'] . ' NH_REQ ON NH_REQ.id = REQ.id'
            . ' JOIN ' . $tables['nodes_hierarchy'] . ' NH_REQV ON NH_REQV.parent_id = REQ.id'
            . ' JOIN ' . $tables['req_versions'] . ' REQV ON REQV.id = NH_REQV.id';
    }
    return $select . $from . $joins
        . (count($where) ? ' WHERE ' . implode(' AND ', $where) : '');
}

$versionSql = branchSql($db, $tables, $criteria, $tprojectId, $tcPrefix, false);
$revisionSql = branchSql($db, $tables, $criteria, $tprojectId, $tcPrefix, true);
$sql = 'SELECT * FROM (' . $versionSql . ' UNION ' . $revisionSql . ') AS matches'
    . ' ORDER BY id ASC, version DESC, revision DESC';

$rows = $db->get_recordset($sql);
$result = array();
if ($rows) {
    foreach ($rows as $row) {
        $id = intval($row['id']);
        if (!isset($result[$id])) {
            $result[$id] = array(
                'id' => $id,
                'req_doc_id' => (string)$row['req_doc_id'],
                'name' => (string)$row['name'],
                'path' => '',
                'matches' => array(),
            );
        }
        $result[$id]['matches'][] = array(
            'version' => intval($row['version']),
            'revision' => intval($row['revision']),
            'version_id' => intval($row['version_id']),
            'revision_id' => intval($row['revision_id']),
        );
    }
    $ids = array_keys($result);
    $paths = $tprojectMgr->tree_manager->get_full_path_verbose(
        $ids, array('output_format' => 'path_as_string'));
    foreach ($result as $id => $unused) {
        if (isset($paths[$id])) {
            $result[$id]['path'] = (string)$paths[$id];
        }
    }
}

$matches = array_values($result);
$maxRows = intval($domains['maxRows']);
out(array(
    'status' => 'ok',
    'context' => $context,
    'total' => count($matches),
    'maxRows' => $maxRows,
    'truncated' => ($maxRows > 0 && count($matches) > $maxRows) ? 1 : 0,
    'rows' => $maxRows > 0 ? array_slice($matches, 0, $maxRows) : $matches,
));
