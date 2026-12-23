<?php
/**
 * api/reqlinkfreshness — Test Plan Requirement Link Freshness BFF.
 *
 * Net-new read-only 2.0.1 report (Refs #2188). 1.9.20/2.0.1 expose requirement
 * coverage as a current-status snapshot only: a req_coverage row can keep
 * pointing at an old test-case DESIGN version or an old REQUIREMENT version
 * after either side is reworked, and the link still looks "covered". This
 * report answers which plan-assigned links are stale and which have no latest
 * execution evidence at all.
 *
 * Routes (GET|HEAD, session auth, bffSameOriginGuard, bffEnforceSession):
 *   ?action=init               context, builds, platforms
 *   ?action=report            KPIs, verdict banner, rows, filters
 *   ?action=detail&link_key=   evidence for one requirement/test-version link
 *   ?action=csv               guarded UTF-8 CSV of the filtered rows
 *
 * Rights: testplan_metrics on the OWNING project of the plan, checked before
 * the client tproject_id assertion (#1697 no-existence-oracle). Denials AUDIT.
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

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || $userId <= 0) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'code' => 'not_authenticated',
                      'message' => 'Not authenticated']);
    exit;
}
$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'code' => 'not_authenticated',
                      'message' => 'User not found']);
    exit;
}
bffEnforceSession($db);

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    echo json_encode(['status' => 'error', 'code' => 'method_not_allowed',
                      'message' => 'Method not allowed']);
    exit;
}

function rlf_csv_cell($value)
{
    $s = (string)$value;
    if (preg_match('/^[=+\-@\t\r]/', $s)) {
        $s = "'" . $s;
    }
    return '"' . str_replace('"', '""', $s) . '"';
}

function rlf_rows($recordset)
{
    return is_array($recordset) ? $recordset : [];
}

function rlf_latest(array $rows, $keyField, $versionField)
{
    $out = [];
    foreach ($rows as $row) {
        $key = (string)$row[$keyField];
        $v = (int)$row[$versionField];
        if (!isset($out[$key]) || $v > $out[$key]) {
            $out[$key] = $v;
        }
    }
    return $out;
}

$tables = tlObjectWithDB::getDBTables();
$q = $_GET;
$action = isset($q['action']) ? (string)$q['action'] : '';
if (!in_array($action, ['init', 'report', 'detail', 'csv'], true)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'code' => 'invalid_request',
                      'message' => 'Unknown or missing action']);
    exit;
}

$tplan_id = isset($q['tplan_id']) ? intval($q['tplan_id']) : 0;
if ($tplan_id <= 0) {
    $tplan_id = isset($_SESSION['testplanID']) ? intval($_SESSION['testplanID']) : 0;
}
if ($tplan_id <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'code' => 'invalid_request',
                      'message' => 'No test plan in context']);
    exit;
}

$owning = $db->fetchOneValue(
    'SELECT TP.testproject_id FROM ' . $tables['testplans'] . ' TP WHERE TP.id = ' . intval($tplan_id));
if (!$owning) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'code' => 'tplan_not_found',
                      'message' => 'Unknown test plan']);
    exit;
}
$tproject_id = intval($owning);

if (!$user->hasRight($db, 'testplan_metrics', $tproject_id, $tplan_id, true)) {
    logAuditEvent('RLF_DENIED: requirement link freshness on plan ' . $tplan_id,
                  'RLF_DENIED', $userId, 'users');
    http_response_code(403);
    echo json_encode(['status' => 'error', 'code' => 'no_right',
                      'message' => 'Missing rights: testplan_metrics']);
    exit;
}
if (isset($q['tproject_id']) && intval($q['tproject_id']) > 0
    && intval($q['tproject_id']) !== $tproject_id) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'code' => 'project_mismatch',
                      'message' => 'Project mismatch']);
    exit;
}

$tplan_name = (string)$db->fetchOneValue(
    'SELECT NH.name FROM ' . $tables['nodes_hierarchy'] . ' NH WHERE NH.id = ' . intval($tplan_id));
$tproject_name = (string)$db->fetchOneValue(
    'SELECT NH.name FROM ' . $tables['nodes_hierarchy'] . ' NH WHERE NH.id = ' . intval($tproject_id));

$tprojMgr = new testproject($db);
$opts = $tprojMgr->getOptions($tproject_id);
$reqEnabled = !empty($opts) && isset($opts->requirementsEnabled)
    ? (bool)$opts->requirementsEnabled : false;

$builds = [];
foreach (rlf_rows($db->get_recordset(
    'SELECT B.id, B.name FROM ' . $tables['builds'] . ' B WHERE B.testproject_id = '
    . intval($tproject_id) . ' AND B.active = 1 ORDER BY B.creation_ts, B.id')) as $row) {
    $builds[] = ['id' => intval($row['id']), 'name' => (string)$row['name']];
}
$platforms = [];
$tplanMgr = new testplan($db);
$platMap = $tplanMgr->getPlatforms($tplan_id, ['outputFormat' => 'map']);
foreach ((array)$platMap as $pid => $pname) {
    $platforms[] = ['id' => intval($pid), 'name' => (string)$pname];
}
if (count($platforms) === 0) {
    $platforms[] = ['id' => 0, 'name' => ''];
}

$build_id = isset($q['build_id']) ? intval($q['build_id']) : 0;
$platform_id = isset($q['platform_id']) ? intval($q['platform_id']) : 0;
$verdict_filter = isset($q['verdict']) ? (string)$q['verdict'] : 'all';
$search = isset($q['q']) ? trim((string)$q['q']) : '';
if (!in_array($verdict_filter, ['all', 'stale_design', 'stale_req', 'no_evidence',
                               'failed', 'blocked', 'fresh'], true)
    || strlen($search) > 100) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'code' => 'invalid_parameter',
                      'message' => 'Invalid verdict or search filter']);
    exit;
}

$buildIds = array_map(function ($b) { return $b['id']; }, $builds);
$platformIds = array_merge([0], array_map(function ($p) { return $p['id']; }, $platforms));
if (($build_id > 0 && !in_array($build_id, $buildIds, true))
    || ($platform_id > 0 && !in_array($platform_id, $platformIds, true))) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'code' => 'invalid_parameter',
                      'message' => 'Invalid build or platform filter']);
    exit;
}

if ($action === 'init') {
    echo json_encode([
        'status' => 'ok',
        'tplan_id' => $tplan_id, 'tproject_id' => $tproject_id,
        'tplan_name' => $tplan_name, 'tproject_name' => $tproject_name,
        'requirements_enabled' => $reqEnabled,
        'builds' => $builds, 'platforms' => $platforms,
    ]);
    exit;
}

$empty = [
    'status' => 'ok', 'requirements_enabled' => $reqEnabled,
    'tplan_id' => $tplan_id, 'tproject_id' => $tproject_id,
    'tplan_name' => $tplan_name, 'tproject_name' => $tproject_name,
    'build_id' => $build_id, 'platform_id' => $platform_id,
    'filters' => ['builds' => $builds, 'platforms' => $platforms],
    'filter' => ['build_id' => $build_id, 'platform_id' => $platform_id,
                 'verdict' => $verdict_filter, 'q' => $search],
    'summary' => ['links' => 0, 'requirements' => 0, 'cases' => 0,
                  'stale_design' => 0, 'stale_req' => 0, 'no_evidence' => 0,
                  'failed' => 0, 'blocked' => 0, 'fresh' => 0,
                  'fresh_pct' => 0, 'high_risk' => 0, 'oldest_days' => 0],
    'verdict' => 'no_data', 'rows' => [],
];

if (!$reqEnabled) {
    if ($action === 'csv') {
        $ob = ob_get_level();
        while ($ob > 0) { ob_end_clean(); $ob--; }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="requirement-link-freshness.csv"');
        echo "\xEF\xBB\xBF" . implode(';', array_map('rlf_csv_cell', [
            'req_doc_id', 'req_title', 'spec_doc_id', 'spec_title',
            'req_version', 'latest_req_version', 'tc_name', 'external_id',
            'suite_name', 'tc_version', 'latest_tc_version', 'verdict',
            'status', 'execution_ts', 'build_name', 'tester_name', 'age_days',
        ])) . "\r\n";
        exit;
    }
    if ($action === 'detail') {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'code' => 'link_not_found',
                          'message' => 'Unknown requirement link']);
        exit;
    }
    echo json_encode($empty);
    exit;
}

$assignments = [];
foreach (rlf_rows($db->get_recordset(
    'SELECT tcversion_id, platform_id FROM ' . $tables['testplan_tcversions']
    . ' WHERE testplan_id = ' . intval($tplan_id))) as $row) {
    $tcv = (int)$row['tcversion_id'];
    if (!isset($assignments[$tcv])) {
        $assignments[$tcv] = [];
    }
    $assignments[$tcv][] = (int)$row['platform_id'];
}
if (count($assignments) === 0) {
    if ($action === 'detail') {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'code' => 'link_not_found',
                          'message' => 'Unknown requirement link']);
        exit;
    }
    if ($action === 'csv') {
        $ob = ob_get_level();
        while ($ob > 0) { ob_end_clean(); $ob--; }
        $out = "ï»¿";
        $headers = ['req_doc_id', 'req_title', 'spec_doc_id', 'spec_title',
                    'req_version', 'latest_req_version', 'tc_name', 'external_id',
                    'suite_name', 'tc_version', 'latest_tc_version', 'verdict',
                    'status', 'execution_ts', 'build_name', 'tester_name', 'age_days'];
        $out .= implode(';', array_map('rlf_csv_cell', $headers)) . "
";
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="requirement-link-freshness.csv"');
        echo $out;
        exit;
    }
    echo json_encode($empty);
    exit;
}

$reqVerRows = rlf_rows($db->get_recordset(
    'SELECT RV.version, NHV.parent_id AS req_id FROM ' . $tables['req_versions'] . ' RV'
    . ' JOIN ' . $tables['nodes_hierarchy'] . ' NHV ON NHV.id = RV.id'));
$latestReq = rlf_latest($reqVerRows, 'req_id', 'version');

$tcVerRows = rlf_rows($db->get_recordset(
    'SELECT TV.id, TV.version, NH.parent_id FROM ' . $tables['tcversions'] . ' TV'
    . ' JOIN ' . $tables['nodes_hierarchy'] . ' NH ON NH.id = TV.id'));
$latestTc = [];
foreach ($tcVerRows as $row) {
    $tcid = (string)$row['parent_id'];
    $v = (int)$row['version'];
    if (!isset($latestTc[$tcid]) || $v > $latestTc[$tcid]) {
        $latestTc[$tcid] = $v;
    }
}

$buildWhereSql = $build_id > 0 ? ' AND build_id = ' . intval($build_id) : '';
$platformWhereSql = $platform_id > 0 ? ' AND platform_id = ' . intval($platform_id) : '';
$execRows = rlf_rows($db->get_recordset(
    'SELECT E.id, E.tcversion_id, E.platform_id, E.status, E.execution_ts, E.tester_id,'
    . ' B.name AS build_name, NH.name AS tester_name'
    . ' FROM ' . $tables['executions'] . ' E'
    . ' JOIN ' . $tables['builds'] . ' B ON B.id = E.build_id'
    . ' LEFT JOIN ' . $tables['nodes_hierarchy'] . ' NH ON NH.id = E.tester_id'
    . ' WHERE E.testplan_id = ' . intval($tplan_id) . $buildWhereSql . $platformWhereSql
    . ' ORDER BY E.execution_ts DESC, E.id DESC'));
$latestExec = [];
foreach ($execRows as $row) {
    $key = (int)$row['tcversion_id'] . ':' . (int)$row['platform_id'];
    if (isset($latestExec[$key])) {
        continue; // rows are ordered newest-first
    }
    $latestExec[$key] = [
        'id' => (int)$row['id'], 'status' => (string)$row['status'],
        'execution_ts' => (string)$row['execution_ts'],
        'build_name' => (string)$row['build_name'],
        'platform_id' => (int)$row['platform_id'],
        'tester_name' => (string)$row['tester_name'],
    ];
}

$linkRows = rlf_rows($db->get_recordset(
    'SELECT RC.req_id, RC.req_version_id, RC.tcversion_id, RC.testcase_id, RC.link_status,'
    . ' R.req_doc_id, NR.name AS req_title, RS.doc_id AS spec_doc_id,'
    . ' NRS.name AS spec_title, RV.version AS req_version, RV.status AS req_status,'
    . ' TV.version AS tc_version, TV.tc_external_id, NTC.name AS tc_name,'
    . ' PN.name AS suite_name, RC.creation_ts AS link_created'
    . ' FROM ' . $tables['req_coverage'] . ' RC'
    . ' JOIN ' . $tables['requirements'] . ' R ON R.id = RC.req_id'
    . ' JOIN ' . $tables['nodes_hierarchy'] . ' NR ON NR.id = R.id'
    . ' JOIN ' . $tables['req_specs'] . ' RS ON RS.id = R.srs_id'
    . ' JOIN ' . $tables['nodes_hierarchy'] . ' NRS ON NRS.id = RS.id'
    . ' JOIN ' . $tables['req_versions'] . ' RV ON RV.id = RC.req_version_id'
    . ' JOIN ' . $tables['tcversions'] . ' TV ON TV.id = RC.tcversion_id'
    . ' JOIN ' . $tables['nodes_hierarchy'] . ' NVT ON NVT.id = TV.id'
    . ' JOIN ' . $tables['nodes_hierarchy'] . ' NTC ON NTC.id = NVT.parent_id'
    . ' LEFT JOIN ' . $tables['nodes_hierarchy'] . ' PN ON PN.id = NTC.parent_id'
    . ' WHERE RC.is_active = 1 AND RS.testproject_id = ' . intval($tproject_id)
    . ' ORDER BY RS.doc_id, R.req_doc_id, NTC.name'));

$allRows = [];
foreach ($linkRows as $row) {
    $tcv = (int)$row['tcversion_id'];
    if (!isset($assignments[$tcv])) {
        continue;
    }
    $assignedPlatforms = $assignments[$tcv];
    $hasDefault = in_array(0, $assignedPlatforms, true);
    if ($platform_id > 0 && !$hasDefault && !in_array($platform_id, $assignedPlatforms, true)) {
        continue;
    }
    $reqId = (int)$row['req_id'];
    $reqVer = (int)$row['req_version'];
    $latestReqVer = isset($latestReq[(string)$row['req_id']])
        ? $latestReq[(string)$row['req_id']] : $reqVer;
    $tcVer = (int)$row['tc_version'];
    $latestTcVer = isset($latestTc[(string)$row['testcase_id']])
        ? $latestTc[(string)$row['testcase_id']] : $tcVer;
    $staleDesign = $tcVer < $latestTcVer;
    $staleReq = $reqVer < $latestReqVer;

    $candidates = $platform_id > 0 ? [$platform_id, 0] : $assignedPlatforms;
    $candidates[] = 0;
    $exec = null;
    foreach (array_unique($candidates) as $candidate) {
        if ($candidate !== 0 && $platform_id <= 0 && !$hasDefault && !in_array($candidate, $assignedPlatforms, true)) {
            continue;
        }
        if (isset($latestExec[$tcv . ':' . $candidate])) {
            $exec = $latestExec[$tcv . ':' . $candidate];
            break;
        }
    }
    $status = $exec ? (string)$exec['status'] : '';

    if ($staleDesign) {
        $verdict = 'stale_design';
    } elseif ($staleReq) {
        $verdict = 'stale_req';
    } elseif (!$exec) {
        $verdict = 'no_evidence';
    } elseif ($status === 'f') {
        $verdict = 'failed';
    } elseif ($status === 'b') {
        $verdict = 'blocked';
    } else {
        $verdict = 'fresh';
    }

    $age = 0;
    $ageSource = $exec ? $exec['execution_ts'] : (string)$row['link_created'];
    $ageTs = $ageSource !== '' ? strtotime($ageSource) : false;
    if ($ageTs !== false) {
        $age = max(0, (int)floor((time() - $ageTs) / 86400));
    }

    $allRows[] = [
        'link_key' => $reqId . '/' . $tcv,
        'req_id' => $reqId, 'tcversion_id' => $tcv,
        'req_doc_id' => (string)$row['req_doc_id'],
        'req_title' => (string)$row['req_title'],
        'spec_doc_id' => (string)$row['spec_doc_id'],
        'spec_title' => (string)$row['spec_title'],
        'req_version' => $reqVer, 'latest_req_version' => $latestReqVer,
        'req_status' => (string)$row['req_status'],
        'tc_name' => (string)$row['tc_name'],
        'external_id' => (string)$row['tc_external_id'],
        'suite_name' => (string)$row['suite_name'],
        'tc_version' => $tcVer, 'latest_tc_version' => $latestTcVer,
        'link_status' => (int)$row['link_status'],
        'verdict' => $verdict,
        'status' => $status,
        'execution_ts' => $exec ? $exec['execution_ts'] : '',
        'build_name' => $exec ? $exec['build_name'] : '',
        'tester_name' => $exec ? $exec['tester_name'] : '',
        'age_days' => $age,
        'risk' => in_array($verdict, ['stale_design', 'stale_req', 'no_evidence'], true)
            ? 'high' : ($verdict === 'failed' || $verdict === 'blocked' ? 'medium' : 'low'),
    ];
}

$rows = [];
foreach ($allRows as $row) {
    if ($verdict_filter !== 'all' && $row['verdict'] !== $verdict_filter) {
        continue;
    }
    if ($search !== '') {
        $hay = $row['req_doc_id'] . ' ' . $row['req_title'] . ' ' . $row['spec_doc_id']
            . ' ' . $row['spec_title'] . ' ' . $row['tc_name'] . ' ' . $row['external_id']
            . ' ' . $row['suite_name'];
        if (stripos($hay, $search) === false) {
            continue;
        }
    }
    $rows[] = $row;
}
usort($rows, function ($a, $b) {
    $order = ['stale_design' => 0, 'stale_req' => 1, 'no_evidence' => 2,
              'failed' => 3, 'blocked' => 4, 'fresh' => 5];
    if ($order[$a['verdict']] !== $order[$b['verdict']]) {
        return $order[$a['verdict']] < $order[$b['verdict']] ? -1 : 1;
    }
    if ($a['age_days'] !== $b['age_days']) {
        return $a['age_days'] > $b['age_days'] ? -1 : 1;
    }
    return strcmp($a['req_doc_id'], $b['req_doc_id']);
});

$summary = ['links' => count($rows), 'requirements' => 0, 'cases' => 0,
            'stale_design' => 0, 'stale_req' => 0, 'no_evidence' => 0,
            'failed' => 0, 'blocked' => 0, 'fresh' => 0,
            'fresh_pct' => 0, 'high_risk' => 0, 'oldest_days' => 0];
$reqSet = [];
$caseSet = [];
foreach ($rows as $row) {
    $reqSet[(string)$row['req_id']] = true;
    $caseSet[(string)$row['tcversion_id']] = true;
    $summary[$row['verdict']]++;
    if ($row['risk'] === 'high') {
        $summary['high_risk']++;
    }
    $summary['oldest_days'] = max($summary['oldest_days'], $row['age_days']);
}
$summary['requirements'] = count($reqSet);
$summary['cases'] = count($caseSet);
$summary['fresh_pct'] = $summary['links']
    ? round(100 * $summary['fresh'] / $summary['links'], 1) : 0;

if ($summary['links'] === 0) {
    $verdict = count($allRows) === 0 ? 'no_data' : 'no_match';
} elseif ($summary['stale_design'] > 0 || $summary['no_evidence'] > 0) {
    $verdict = 'at_risk';
} elseif ($summary['stale_req'] > 0 || $summary['failed'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'healthy';
}

$payload = [
    'status' => 'ok', 'requirements_enabled' => true,
    'tplan_id' => $tplan_id, 'tproject_id' => $tproject_id,
    'tplan_name' => $tplan_name, 'tproject_name' => $tproject_name,
    'build_id' => $build_id, 'platform_id' => $platform_id,
    'filters' => ['builds' => $builds, 'platforms' => $platforms],
    'filter' => ['build_id' => $build_id, 'platform_id' => $platform_id,
                 'verdict' => $verdict_filter, 'q' => $search],
    'summary' => $summary, 'verdict' => $verdict, 'rows' => $rows,
];

if ($action === 'detail') {
    $key = isset($q['link_key']) ? (string)$q['link_key'] : '';
    $found = null;
    foreach ($allRows as $row) {
        if ($row['link_key'] === $key) {
            $found = $row;
            break;
        }
    }
    if (!$found) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'code' => 'link_not_found',
                          'message' => 'Unknown requirement link']);
        exit;
    }
    $history = [];
    $hrows = rlf_rows($db->get_recordset(
        'SELECT E.id, E.status, E.execution_ts, B.name AS build_name, P.name AS platform_name,'
        . ' NH.name AS tester_name, E.notes'
        . ' FROM ' . $tables['executions'] . ' E'
        . ' JOIN ' . $tables['builds'] . ' B ON B.id = E.build_id'
        . ' LEFT JOIN ' . $tables['platforms'] . ' P ON P.id = E.platform_id'
        . ' LEFT JOIN ' . $tables['nodes_hierarchy'] . ' NH ON NH.id = E.tester_id'
        . ' WHERE E.testplan_id = ' . intval($tplan_id)
        . ' AND E.tcversion_id = ' . intval($found['tcversion_id'])
        . ($build_id > 0 ? ' AND E.build_id = ' . intval($build_id) : '')
        . ($platform_id > 0 ? ' AND E.platform_id = ' . intval($platform_id) : '')
        . ' ORDER BY E.execution_ts DESC, E.id DESC LIMIT 100'));
    foreach ($hrows as $row) {
        $history[] = [
            'status' => (string)$row['status'],
            'execution_ts' => (string)$row['execution_ts'],
            'build_name' => (string)$row['build_name'],
            'platform_name' => (string)$row['platform_name'],
            'tester_name' => (string)$row['tester_name'],
            'notes' => strip_tags((string)$row['notes']),
        ];
    }
    echo json_encode(['status' => 'ok', 'link' => $found, 'history' => $history]);
    exit;
}

if ($action === 'csv') {
    $ob = ob_get_level();
    while ($ob > 0) { ob_end_clean(); $ob--; }
    $out = "\xEF\xBB\xBF";
    $headers = ['req_doc_id', 'req_title', 'spec_doc_id', 'spec_title',
                'req_version', 'latest_req_version', 'tc_name', 'external_id',
                'suite_name', 'tc_version', 'latest_tc_version', 'verdict',
                'status', 'execution_ts', 'build_name', 'tester_name', 'age_days'];
    $out .= implode(';', array_map('rlf_csv_cell', $headers)) . "\r\n";
    foreach ($rows as $row) {
        $out .= implode(';', array_map('rlf_csv_cell', array_map(function ($h) use ($row) {
            return $row[$h];
        }, $headers))) . "\r\n";
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="requirement-link-freshness.csv"');
    echo $out;
    exit;
}

echo json_encode($payload);
