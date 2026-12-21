<?php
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
$dbResult = doDBConnect($db);
if (empty($dbResult['status'])) {
    tcsfFail(500, 'Database connection failed', 'db_error');
}

function tcsfOut($data, $code = null) {
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($data);
    exit;
}

function tcsfFail($code, $message, $machine) {
    tcsfOut(array('status' => 'error', 'code' => $machine, 'message' => $message), $code);
}

set_exception_handler(function ($e) {
    error_log('api/tcsearchform: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo json_encode(array('status' => 'error', 'code' => 'server_error',
                           'message' => 'Internal error'));
    exit;
});

$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tcsfFail(405, 'This action only accepts GET', 'wrong_method');
}

$action = isset($_GET['action']) ? $_GET['action'] : 'init';
if (!is_scalar($action)) {
    tcsfFail(400, 'Invalid value for action', 'invalid_parameter');
}
if (trim((string)$action) !== 'init') {
    tcsfFail(400, 'Unknown action', 'unknown_action');
}

function tcsfParam($key, $max = 255) {
    if (!isset($_GET[$key])) {
        return '';
    }
    if (!is_scalar($_GET[$key])) {
        tcsfFail(400, 'Invalid value for ' . $key, 'invalid_parameter');
    }
    $value = trim((string)$_GET[$key]);
    if (strlen($value) > $max) {
        $value = substr($value, 0, $max);
    }
    return $value;
}

function tcsfIdParam($key) {
    $value = tcsfParam($key, 20);
    if ($value === '') {
        return 0;
    }
    if (preg_match('/^[0-9]+$/', $value) !== 1) {
        tcsfFail(400, 'Invalid value for ' . $key, 'invalid_parameter');
    }
    return intval($value);
}

function tcsfNameValue($item, $nameKey, $fallbackKey) {
    if (is_object($item)) {
        if (isset($item->$nameKey)) {
            return (string)$item->$nameKey;
        }
        if (isset($item->$fallbackKey)) {
            return (string)$item->$fallbackKey;
        }
        return '';
    }
    if (is_array($item)) {
        if (isset($item[$nameKey])) {
            return (string)$item[$nameKey];
        }
        if (isset($item[$fallbackKey])) {
            return (string)$item[$fallbackKey];
        }
    }
    return '';
}

$userId = isset($_SESSION['userID']) ? intval($_SESSION['userID']) : 0;
if ($userId <= 0) {
    tcsfFail(401, 'Not authenticated', 'not_authenticated');
}
$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tcsfFail(401, 'Not authenticated', 'not_authenticated');
}
$_SESSION['currentUser'] = $user;
bffEnforceSession($db);

$rawTp = isset($_GET['tproject_id']) ? $_GET['tproject_id'] : '';
if (is_array($rawTp) || is_object($rawTp)) {
    tcsfFail(400, 'Invalid test project id', 'invalid_tproject');
}
$rawTp = trim((string)$rawTp);
if ($rawTp === '') {
    $tprojectId = isset($_SESSION['testprojectID']) ? intval($_SESSION['testprojectID']) : 0;
} elseif (preg_match('/^[0-9]+$/', $rawTp) !== 1) {
    tcsfFail(400, 'Invalid test project id', 'invalid_tproject');
} else {
    $tprojectId = intval($rawTp);
}
if ($tprojectId <= 0) {
    tcsfFail(400, 'Invalid test project id', 'invalid_tproject');
}

if (!($user->hasRight($db, 'mgt_view_tc', $tprojectId) ||
      $user->hasRight($db, 'mgt_modify_tc', $tprojectId))) {
    tcsfFail(403, 'You are not authorized to view test cases of this test project', 'no_right');
}

$projectMgr = new testproject($db);
$project = $projectMgr->get_by_id($tprojectId);
if (is_null($project) || !is_array($project)) {
    tcsfFail(404, 'Test project not found', 'tproject_not_found');
}
$projectName = isset($project['name']) ? (string)$project['name'] : '';

$prefix = '';
try {
    $prefix = (string)$projectMgr->getTestCasePrefix($tprojectId);
} catch (Throwable $e) {
    $prefix = '';
}
$glue = '';
$caseCfg = config_get('testcase_cfg');
if (is_object($caseCfg) && isset($caseCfg->glue_character)) {
    $glue = (string)$caseCfg->glue_character;
}
$tcasePrefix = $prefix . $glue;

$keywords = array();
try {
    $rawKeywords = $projectMgr->getKeywords($tprojectId);
    if (is_array($rawKeywords) || is_object($rawKeywords)) {
        foreach ($rawKeywords as $key => $keyword) {
            $id = is_object($keyword) && isset($keyword->dbID) ? intval($keyword->dbID)
                : (is_array($keyword) && isset($keyword['id']) ? intval($keyword['id']) : intval($key));
            if ($id <= 0) {
                continue;
            }
            $keywords[] = array('id' => $id,
                                'name' => tcsfNameValue($keyword, 'name', 'keyword'));
        }
    }
} catch (Throwable $e) {
    $keywords = array();
}

$reqSpecs = array();
try {
    $rawSpecs = $projectMgr->genComboReqSpec($tprojectId);
    if (is_array($rawSpecs) || is_object($rawSpecs)) {
        foreach ($rawSpecs as $id => $name) {
            if (is_scalar($name)) {
                $reqSpecs[] = array('id' => (string)$id, 'name' => (string)$name);
            }
        }
    }
} catch (Throwable $e) {
    $reqSpecs = array();
}

$customFields = array();
try {
    $rawFields = $projectMgr->cfield_mgr->get_linked_cfields_at_design(
        $tprojectId, cfield_mgr::ENABLED, null, 'testcase');
    if (is_array($rawFields) || is_object($rawFields)) {
        foreach ($rawFields as $cfId => $cf) {
            $id = intval($cfId);
            if ($id <= 0) {
                continue;
            }
            $customFields[] = array(
                'id' => $id,
                'label' => tcsfNameValue($cf, 'label', 'name'),
                'type' => is_object($cf) && isset($cf->type) ? intval($cf->type)
                    : (is_array($cf) && isset($cf['type']) ? intval($cf['type']) : 0)
            );
        }
    }
} catch (Throwable $e) {
    $customFields = array();
}

$statusOptions = array(array('code' => '0', 'label' => ''));
try {
    $statusCfg = getConfigAndLabels('testCaseStatus', 'code');
    if (is_array($statusCfg) && isset($statusCfg['lbl']) && is_array($statusCfg['lbl'])) {
        foreach ($statusCfg['lbl'] as $code => $label) {
            if (is_scalar($label)) {
                $statusOptions[] = array('code' => (string)$code, 'label' => (string)$label);
            }
        }
    }
} catch (Throwable $e) {
}

$importanceEnabled = false;
$options = $projectMgr->getOptions($tprojectId);
if (is_object($options) && !empty($options->testPriorityEnabled)) {
    $importanceEnabled = true;
}
$importanceDefault = 0;
try {
    $importanceDefault = intval(config_get('testcase_importance_default'));
} catch (Throwable $e) {
    $importanceDefault = 0;
}
$importanceOptions = array(
    array('value' => 0, 'label' => ''),
    array('value' => intval(HIGH), 'label' => (string)lang_get('high_importance')),
    array('value' => intval(MEDIUM), 'label' => (string)lang_get('medium_importance')),
    array('value' => intval(LOW), 'label' => (string)lang_get('low_importance'))
);

$knownStatus = array();
foreach ($statusOptions as $option) {
    $knownStatus[$option['code']] = true;
}
$rawStatus = tcsfParam('status', 20);
if (!isset($knownStatus[$rawStatus])) {
    $rawStatus = '0';
}
$knownImportance = array();
foreach ($importanceOptions as $option) {
    $knownImportance[(string)$option['value']] = true;
}
$rawImportance = isset($_GET['importance']) ? (string)tcsfIdParam('importance') : '';
if (!isset($knownImportance[$rawImportance])) {
    $rawImportance = (string)$importanceDefault;
}

$keywordId = tcsfIdParam('keyword_id');
$knownKeyword = false;
foreach ($keywords as $keyword) {
    if ($keyword['id'] === $keywordId) {
        $knownKeyword = true;
        break;
    }
}
if (!$knownKeyword) {
    $keywordId = 0;
}
$customFieldId = tcsfIdParam('custom_field_id');
$knownCustomField = false;
foreach ($customFields as $cf) {
    if ($cf['id'] === $customFieldId) {
        $knownCustomField = true;
        break;
    }
}
if (!$knownCustomField) {
    $customFieldId = 0;
}

$version = tcsfIdParam('version');
if ($version > 999) {
    $version = 0;
}

$target = tcsfParam('targetTestCase', 30);
if ($target === '') {
    $target = $tcasePrefix;
}
$target = str_replace(array(' ', '<', '>', '(', ')'), '', $target);

$criteria = array(
    'targetTestCase' => $target,
    'version' => $version > 0 ? (string)$version : '',
    'name' => tcsfParam('name', 50),
    'created_by' => tcsfParam('created_by', 50),
    'edited_by' => tcsfParam('edited_by', 50),
    'summary' => tcsfParam('summary', 50),
    'preconditions' => tcsfParam('preconditions', 50),
    'steps' => tcsfParam('steps', 50),
    'expected_results' => tcsfParam('expected_results', 50),
    'creation_date_from' => tcsfParam('creation_date_from', 10),
    'creation_date_to' => tcsfParam('creation_date_to', 10),
    'modification_date_from' => tcsfParam('modification_date_from', 10),
    'modification_date_to' => tcsfParam('modification_date_to', 10),
    'importance' => intval($rawImportance),
    'status' => $rawStatus,
    'keyword_id' => $keywordId,
    'custom_field_id' => $customFieldId,
    'custom_field_value' => tcsfParam('custom_field_value', 20),
    'requirement_doc_id' => tcsfParam('requirement_doc_id', 32)
);

tcsfOut(array(
    'status' => 'ok',
    'code' => 'ok',
    'context' => array(
        'tproject_id' => $tprojectId,
        'tproject_name' => $projectName,
        'tcasePrefix' => $tcasePrefix,
        'user_id' => $userId,
        'user_login' => (string)$user->login,
        'importanceDefault' => $importanceDefault,
        'importanceEnabled' => $importanceEnabled ? 1 : 0,
        'hasKeywords' => count($keywords) > 0 ? 1 : 0,
        'hasReqSpecs' => count($reqSpecs) > 0 ? 1 : 0,
        'hasCustomFields' => count($customFields) > 0 ? 1 : 0
    ),
    'importanceOptions' => $importanceOptions,
    'statusOptions' => $statusOptions,
    'keywords' => $keywords,
    'reqSpecs' => $reqSpecs,
    'customFields' => $customFields,
    'criteria' => $criteria
));
