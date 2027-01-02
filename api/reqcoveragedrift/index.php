<?php
/**
 * Requirement Coverage Drift report - BFF (Refs #2221).
 *
 * Net-new read-only project report (gui/templates/requirements/reqCoverageDrift.html).
 * For every requirement of the addressed project, reconstructs the active and
 * historical test-case coverage links (req_coverage) of its latest version and
 * classifies coverage drift against closed links, stale test-case design versions
 * and the requirement's expected_coverage target.
 *
 * Legacy link_status constants (cfg/const.inc.php):
 *   1 LINK_TC_REQ_OPEN, 2 LINK_TC_REQ_CLOSED_BY_EXEC (still valid),
 *   3 LINK_TC_REQ_CLOSED_BY_NEW_TCVERSION, 4 LINK_TC_REQ_CLOSED_BY_NEW_REQVERSION.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&spec_id=S][&band=B][&status=ST][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&req_id=R
 *   GET|HEAD ?action=csv&tproject_id=P[&spec_id=S][&band=B][&status=ST][&q=TEXT]
 *
 * Security: session auth + same-origin guard + bffEnforceSession + `mgt_view_req`
 * on the ADDRESSED project before project resolution (no existence oracle),
 * AUDIT denials, 400/401/403/404/405 machine codes.
 */
require_once(__DIR__ . '/../../config.inc.php');
require_once('common.php');
require_once('testproject.class.php');

doSessionStart();
require_once(__DIR__ . '/../_guard.php');
bffSameOriginGuard();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function rcdOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    if (($GLOBALS['rcdMethod'] ?? 'GET') !== 'HEAD') {
        echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

function rcdFail($httpCode, $code, $message = '')
{
    rcdOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function rcdPositiveInt($raw)
{
    if ($raw === null || is_array($raw)) {
        return 0;
    }
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) {
        return 0;
    }
    $n = intval($raw);
    return $n > 0 ? $n : 0;
}

function rcdDecode($value)
{
    $out = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $out);
    return $clean !== false ? $clean : $out;
}

function rcdTrim($value)
{
    if ($value === null || is_array($value)) {
        return '';
    }
    $s = (string)$value;
    if (function_exists('mb_check_encoding') && function_exists('mb_scrub') &&
        !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_scrub($s, 'UTF-8');
    }
    $t = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $s);
    return is_string($t) ? $t : $s;
}

function rcdCsvCell($v)
{
    $s = (string)$v;
    if (function_exists('mb_check_encoding') && function_exists('mb_scrub') &&
        !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_scrub($s, 'UTF-8');
    }
    if (!is_int($v) && !is_float($v) && $s !== '') {
        if (preg_match('/^[\s\x{00A0}]*[=+\-@\t\r]/u', $s) === 1) {
            $s = "'" . $s;
        }
    }
    return '"' . str_replace('"', '""', $s) . '"';
}

function rcdStatusKey($code)
{
    static $map = array(
        'V' => 'valid',
        'N' => 'not_testable',
        'D' => 'draft',
        'R' => 'review',
        'W' => 'rework',
        'F' => 'finish',
        'I' => 'implemented',
        'O' => 'obsolete',
    );
    $code = strtoupper((string)$code);
    return isset($map[$code]) ? $map[$code] : 'unknown';
}

function rcdLinkStatusKey($code)
{
    static $map = array(
        1 => 'open',
        2 => 'closed_by_exec',
        3 => 'closed_by_new_tcversion',
        4 => 'closed_by_new_reqversion',
    );
    $code = intval($code);
    return isset($map[$code]) ? $map[$code] : 'unknown';
}

function rcdLatestTcVersions($db, $tbl, $tcIds)
{
    $latest = array();
    $ids = array();
    foreach ((array)$tcIds as $id) {
        $id = intval($id);
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    if (count($ids) === 0) {
        return $latest;
    }
    foreach (array_chunk(array_values($ids), 400) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $rs = $db->get_recordset(
            "SELECT vn.parent_id AS tcase_id, tv.id AS tcversion_id, tv.version, " .
            "       tv.tc_external_id " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($rs)) {
            foreach ($rs as $r) {
                $cid = intval($r['tcase_id']);
                $latest[$cid] = array(
                    'tcversion_id' => intval($r['tcversion_id']),
                    'version' => intval($r['version']),
                    'external_id' => intval($r['tc_external_id']),
                );
            }
        }
    }
    return $latest;
}

function rcdEvaluateRequirement($item, $coverageByVersion, $revisionsByVersion, $latestTc)
{
    $rvId = intval($item['req_version_id']);
    $links = isset($coverageByVersion[$rvId]) ? $coverageByVersion[$rvId] : array();
    $activeTc = array();
    $lostTc = array();
    $staleLinks = 0;
    $linkRows = array();
    foreach ($links as $l) {
        $tcId = intval($l['testcase_id']);
        $tcvId = intval($l['tcversion_id']);
        $statusCode = intval($l['link_status']);
        $isActive = intval($l['is_active']) === 1;
        $isCurrent = $isActive && ($statusCode === 1 || $statusCode === 2);
        $latest = isset($latestTc[$tcId]) ? $latestTc[$tcId] : null;
        $isStale = $isCurrent && ($latest === null || intval($latest['tcversion_id']) !== $tcvId);
        if ($isCurrent) {
            $activeTc[$tcId] = true;
            if ($isStale) {
                $staleLinks++;
            }
        } elseif (!isset($activeTc[$tcId])) {
            $lostTc[$tcId] = true;
        }
        $linkRows[] = array(
            'testcase_id' => $tcId,
            'tcase_name' => rcdDecode($l['tcase_name']),
            'external_id' => intval($l['tc_external_id']),
            'tcversion_id' => $tcvId,
            'tcversion' => intval($l['tcversion']),
            'latest_tcversion' => $latest !== null ? intval($latest['version']) : 0,
            'link_status' => rcdLinkStatusKey($statusCode),
            'is_active' => $isActive ? 1 : 0,
            'is_current' => $isCurrent ? 1 : 0,
            'is_stale' => $isStale ? 1 : 0,
            'creation_ts' => (string)$l['creation_ts'],
        );
    }
    $currentLost = array();
    foreach (array_keys($lostTc) as $tcId) {
        if (!isset($activeTc[$tcId])) {
            $currentLost[$tcId] = true;
        }
    }
    $activeCount = count($activeTc);
    $lostCount = count($currentLost);
    $revisions = isset($revisionsByVersion[$rvId]) ? $revisionsByVersion[$rvId] : array();

    if ($activeCount === 0 && $lostCount === 0) {
        $band = 'uncovered';
    } elseif ($activeCount === 0) {
        $band = 'lost_all';
    } elseif ($lostCount > 0) {
        $band = 'lost_some';
    } elseif ($staleLinks > 0) {
        $band = 'stale';
    } elseif (count($revisions) > 0) {
        $band = 'added';
    } elseif ($activeCount === 1) {
        $band = 'single';
    } else {
        $band = 'stable';
    }

    $expected = intval($item['expected_coverage']);
    $coverageRate = $expected > 0 ? round(100.0 * min($activeCount, $expected) / $expected, 1) : null;

    return array(
        'req_id' => intval($item['req_id']),
        'req_doc_id' => (string)$item['req_doc_id'],
        'req_name' => rcdDecode($item['req_name']),
        'spec_id' => intval($item['spec_id']),
        'spec_doc_id' => (string)$item['spec_doc_id'],
        'spec_name' => rcdDecode($item['spec_name']),
        'spec_path' => $item['spec_path'],
        'req_version_id' => $rvId,
        'version' => intval($item['version']),
        'revision' => intval($item['revision']),
        'revisions_count' => count($revisions),
        'status_key' => rcdStatusKey($item['status']),
        'expected_coverage' => $expected,
        'active_links' => $activeCount,
        'lost_links' => $lostCount,
        'stale_links' => $staleLinks,
        'total_links' => count($linkRows),
        'coverage_rate' => $coverageRate,
        'creation_ts' => (string)$item['creation_ts'],
        'modification_ts' => (string)$item['modification_ts'],
        'band' => $band,
        'links' => $linkRows,
        'revisions' => $revisions,
    );
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$GLOBALS['rcdMethod'] = $method;
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    rcdFail(405, 'method_not_allowed', 'Method not allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    rcdFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    rcdFail(401, 'not_authenticated', 'User not found');
}

if (is_array($_GET['action'] ?? null)) {
    rcdFail(400, 'invalid_parameter', 'Invalid action');
}
$action = strtolower(rcdTrim($_GET['action'] ?? 'init'));
if ($action === '') {
    $action = 'init';
}
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    rcdFail(400, 'invalid_request', 'Unknown action');
}

if (isset($_GET['tproject_id']) && trim((string)$_GET['tproject_id']) !== '') {
    $tprojectId = rcdPositiveInt($_GET['tproject_id']);
} else {
    $tprojectId = rcdPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    rcdFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_req', $tprojectId, 0, true)) {
    tLog('BFF reqcoveragedrift: user ' . intval($userId) .
         ' has no mgt_view_req right on tproject ' . $tprojectId, 'AUDIT');
    rcdFail(403, 'no_right', 'mgt_view_req right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'req_specs', 'requirements',
    'req_versions', 'req_revisions', 'req_coverage', 'tcversions',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    if (intval($user->globalRoleID) !== TL_ROLES_ADMIN) {
        tLog('BFF reqcoveragedrift: user ' . intval($userId) .
             ' denied on missing tproject ' . $tprojectId, 'AUDIT');
        rcdFail(403, 'no_right', 'mgt_view_req right required');
    }
    rcdFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => rcdDecode($project['project_name']),
    'prefix' => (string)$project['prefix'],
);

$specRs = $db->get_recordset(
    "WITH RECURSIVE tree AS (" .
    "  SELECT n.id, n.name, n.parent_id, 0 AS depth " .
    "  FROM {$tbl['nodes_hierarchy']} n " .
    "  JOIN {$tbl['req_specs']} rs ON rs.id = n.id " .
    "  WHERE n.parent_id = " . intval($tprojectId) .
    "    AND n.node_type_id = 6 AND rs.testproject_id = " . intval($tprojectId) .
    "  UNION ALL " .
    "  SELECT c.id, c.name, c.parent_id, t.depth + 1 " .
    "  FROM {$tbl['nodes_hierarchy']} c " .
    "  JOIN tree t ON c.parent_id = t.id AND c.node_type_id = 6 " .
    "  JOIN {$tbl['req_specs']} rs ON rs.id = c.id AND rs.testproject_id = " . intval($tprojectId) .
    "  WHERE t.depth < 31" .
    ") SELECT t.id, nh.name, t.parent_id, t.depth, rs.doc_id " .
    "FROM tree t JOIN {$tbl['req_specs']} rs ON rs.id = t.id " .
    "JOIN {$tbl['nodes_hierarchy']} nh ON nh.id = t.id " .
    "ORDER BY t.id");
$specs = array();
if (is_array($specRs)) {
    foreach ($specRs as $r) {
        $id = intval($r['id']);
        $specs[$id] = array(
            'name' => rcdDecode($r['name']),
            'doc_id' => (string)$r['doc_id'],
            'parent' => intval($r['parent_id']),
        );
    }
}

$specPathCache = array();
$specPathFn = function ($id) use (&$specPathCache, &$specs) {
    if (isset($specPathCache[$id])) {
        return $specPathCache[$id];
    }
    $parts = array();
    $cur = $id;
    $guard = 0;
    while ($cur > 0 && isset($specs[$cur]) && $guard < 32) {
        $parts[] = $specs[$cur]['name'];
        $cur = intval($specs[$cur]['parent']);
        $guard++;
    }
    $specPathCache[$id] = implode(' / ', array_reverse($parts));
    return $specPathCache[$id];
};

$specList = array();
foreach ($specs as $id => $s) {
    $specList[] = array('id' => $id, 'name' => $s['name'], 'path' => $specPathFn($id));
}
usort($specList, function ($a, $b) {
    $c = strcasecmp($a['path'], $b['path']);
    return ($c !== 0) ? $c : ($a['id'] - $b['id']);
});

$bands = array('lost_all', 'lost_some', 'stale', 'uncovered', 'added', 'stable', 'single');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'rcd.band.' . $b);
}
$statuses = array('valid', 'not_testable', 'draft', 'review', 'rework',
                  'finish', 'implemented', 'obsolete', 'unknown');
$statusCatalogue = array();
foreach ($statuses as $s) {
    $statusCatalogue[] = array('key' => $s, 'label_key' => 'rcd.status.' . $s);
}
$filtersPayload = array(
    'specs' => $specList,
    'bands' => $bandCatalogue,
    'statuses' => $statusCatalogue,
);

$reqRows = $db->get_recordset(
    "SELECT r.id AS req_id, r.req_doc_id, r.srs_id AS spec_id, " .
    "       nh.name AS req_name, rs.doc_id AS spec_doc_id, nh_spec.name AS spec_name " .
    "FROM {$tbl['requirements']} r " .
    "JOIN {$tbl['req_specs']} rs ON rs.id = r.srs_id " .
    "JOIN {$tbl['nodes_hierarchy']} nh ON nh.id = r.id " .
    "JOIN {$tbl['nodes_hierarchy']} nh_spec ON nh_spec.id = rs.id " .
    "WHERE rs.testproject_id = " . intval($tprojectId) . " " .
    "ORDER BY r.id");
$requirements = array();
if (is_array($reqRows)) {
    foreach ($reqRows as $r) {
        $requirements[intval($r['req_id'])] = array(
            'req_id' => intval($r['req_id']),
            'req_doc_id' => (string)$r['req_doc_id'],
            'req_name' => rcdDecode($r['req_name']),
            'spec_id' => intval($r['spec_id']),
            'spec_doc_id' => (string)$r['spec_doc_id'],
            'spec_name' => rcdDecode($r['spec_name']),
        );
    }
}

$reqIds = array_keys($requirements);
$versionsByReq = array();
if (count($reqIds) > 0) {
    foreach (array_chunk($reqIds, 400) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.parent_id AS req_id, rv.id AS req_version_id, rv.version, " .
            "       rv.revision, rv.status, rv.expected_coverage, rv.active, " .
            "       rv.creation_ts, rv.modification_ts " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['req_versions']} rv ON rv.id = vn.id " .
            "WHERE vn.node_type_id = 8 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY rv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $v) {
                $versionsByReq[intval($v['req_id'])][] = $v;
            }
        }
    }
}

$items = array();
foreach ($requirements as $reqId => $base) {
    $list = isset($versionsByReq[$reqId]) ? $versionsByReq[$reqId] : array();
    if (count($list) === 0) {
        continue;
    }
    $latest = $list[count($list) - 1];
    $base['req_version_id'] = intval($latest['req_version_id']);
    $base['version'] = intval($latest['version']);
    $base['revision'] = intval($latest['revision']);
    $base['status'] = (string)$latest['status'];
    $base['expected_coverage'] = intval($latest['expected_coverage']);
    $base['creation_ts'] = (string)$latest['creation_ts'];
    $base['modification_ts'] = (string)$latest['modification_ts'];
    $base['spec_path'] = $specPathFn(intval($base['spec_id']));
    $items[$reqId] = $base;
}

$versionIds = array();
foreach ($items as $it) {
    $versionIds[$it['req_version_id']] = $it['req_version_id'];
}

$coverageByVersion = array();
$tcIds = array();
if (count($versionIds) > 0) {
    foreach (array_chunk(array_values($versionIds), 400) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $covRs = $db->get_recordset(
            "SELECT rc.req_version_id, rc.testcase_id, rc.tcversion_id, " .
            "       rc.link_status, rc.is_active, rc.creation_ts, " .
            "       nh_tc.name AS tcase_name, tv.version AS tcversion, " .
            "       tv.tc_external_id " .
            "FROM {$tbl['req_coverage']} rc " .
            "JOIN {$tbl['nodes_hierarchy']} nh_tcv ON nh_tcv.id = rc.tcversion_id " .
            "JOIN {$tbl['nodes_hierarchy']} nh_tc ON nh_tc.id = rc.testcase_id " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = nh_tcv.id " .
            "WHERE rc.req_version_id IN (" . $in . ") " .
            "ORDER BY rc.creation_ts, rc.id");
        if (is_array($covRs)) {
            foreach ($covRs as $c) {
                $tcIds[intval($c['testcase_id'])] = intval($c['testcase_id']);
                $coverageByVersion[intval($c['req_version_id'])][] = $c;
            }
        }
    }
}

$revisionsByVersion = array();
if (count($versionIds) > 0) {
    foreach (array_chunk(array_values($versionIds), 400) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $revRs = $db->get_recordset(
            "SELECT rr.parent_id AS req_version_id, rr.id AS revision_id, " .
            "       rr.revision, rr.name, rr.status, rr.expected_coverage, " .
            "       rr.author_id, rr.creation_ts, rr.modification_ts, rr.log_message " .
            "FROM {$tbl['req_revisions']} rr " .
            "WHERE rr.parent_id IN (" . $in . ") " .
            "ORDER BY rr.revision, rr.id");
        if (is_array($revRs)) {
            foreach ($revRs as $rv) {
                $vId = intval($rv['req_version_id']);
                $revisionsByVersion[$vId][] = array(
                    'revision' => intval($rv['revision']),
                    'name' => rcdDecode($rv['name']),
                    'status_key' => rcdStatusKey($rv['status']),
                    'expected_coverage' => intval($rv['expected_coverage']),
                    'author_id' => intval($rv['author_id']),
                    'creation_ts' => (string)$rv['creation_ts'],
                    'modification_ts' => (string)$rv['modification_ts'],
                    'log_message' => rcdDecode($rv['log_message']),
                );
            }
        }
    }
}

$latestTc = rcdLatestTcVersions($db, $tbl, array_keys($tcIds));

$allItems = array();
foreach ($items as $reqId => $it) {
    $allItems[] = rcdEvaluateRequirement($it, $coverageByVersion, $revisionsByVersion, $latestTc);
}

if ($action === 'detail') {
    $reqId = rcdPositiveInt($_GET['req_id'] ?? null);
    if ($reqId <= 0) {
        rcdFail(400, 'invalid_parameter', 'Missing or invalid req_id');
    }
    $found = null;
    foreach ($allItems as $e) {
        if ($e['req_id'] === $reqId) {
            $found = $e;
            break;
        }
    }
    if ($found === null) {
        rcdFail(404, 'req_not_found', 'Requirement not found in this project');
    }
    rcdOut(array('status' => 'ok', 'code' => 200, 'context' => $context, 'requirement' => $found));
}

$specId = rcdPositiveInt($_GET['spec_id'] ?? null);
if (isset($_GET['spec_id']) && !is_array($_GET['spec_id']) &&
    trim((string)$_GET['spec_id']) !== '' && trim((string)$_GET['spec_id']) !== '0' &&
    $specId === 0) {
    rcdFail(400, 'invalid_parameter', 'Invalid spec_id');
}
if ($specId > 0 && !isset($specs[$specId])) {
    rcdFail(400, 'invalid_parameter', 'Unknown spec_id');
}

$bandFilter = strtolower(rcdTrim($_GET['band'] ?? 'all'));
if ($bandFilter === '') {
    $bandFilter = 'all';
}
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    rcdFail(400, 'invalid_parameter', 'Unknown band');
}

$statusFilter = strtolower(rcdTrim($_GET['status'] ?? 'all'));
if ($statusFilter === '') {
    $statusFilter = 'all';
}
if ($statusFilter !== 'all' && !in_array($statusFilter, $statuses, true)) {
    rcdFail(400, 'invalid_parameter', 'Unknown status');
}

$q = rcdTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    rcdFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

$filterPayload = array(
    'spec_id' => $specId,
    'band' => $bandFilter,
    'status' => $statusFilter,
    'q' => $q,
);

if ($action === 'init') {
    rcdOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filtersPayload,
        'filter' => $filterPayload,
    ));
}

$scope = array();
foreach ($allItems as $e) {
    if ($specId > 0) {
        $inScope = false;
        $cur = intval($e['spec_id']);
        $guard = 0;
        while ($cur > 0 && isset($specs[$cur]) && $guard < 32) {
            if ($cur === $specId) {
                $inScope = true;
                break;
            }
            $cur = intval($specs[$cur]['parent']);
            $guard++;
        }
        if (!$inScope) {
            continue;
        }
    }
    $scope[] = $e;
}

$bandCounts = array();
foreach ($bands as $b) {
    $bandCounts[$b] = 0;
}
$statusCounts = array();
foreach ($statuses as $s) {
    $statusCounts[$s] = 0;
}
$totalActive = 0;
$totalLost = 0;
$totalStale = 0;
$totalExpected = 0;
$totalRevisions = 0;
$underCovered = 0;
$metCoverage = 0;
foreach ($scope as $e) {
    $bandCounts[$e['band']]++;
    if (isset($statusCounts[$e['status_key']])) {
        $statusCounts[$e['status_key']]++;
    }
    $totalActive += $e['active_links'];
    $totalLost += $e['lost_links'];
    $totalStale += $e['stale_links'];
    $totalExpected += $e['expected_coverage'];
    $totalRevisions += $e['revisions_count'];
    if ($e['expected_coverage'] > 0) {
        if ($e['active_links'] < $e['expected_coverage']) {
            $underCovered++;
        } else {
            $metCoverage++;
        }
    }
}

$totalReqs = count($scope);
$coverageRate = $totalExpected > 0 ? round(100.0 * min($totalActive, $totalExpected) / $totalExpected, 1) : 0.0;
$driftReqs = $bandCounts['lost_all'] + $bandCounts['lost_some'] + $bandCounts['stale'];
$driftRate = $totalReqs > 0 ? round(100.0 * $driftReqs / $totalReqs, 1) : 0.0;

if ($totalReqs === 0) {
    $verdict = 'no_data';
} elseif ($bandCounts['lost_all'] > 0 || $bandCounts['lost_some'] > 0) {
    $verdict = 'lost';
} elseif ($bandCounts['uncovered'] > 0 || $bandCounts['stale'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'stable';
}

$summary = array(
    'requirements' => $totalReqs,
    'specs' => count($specs),
    'active_links' => $totalActive,
    'lost_links' => $totalLost,
    'stale_links' => $totalStale,
    'expected_coverage' => $totalExpected,
    'revisions' => $totalRevisions,
    'under_covered' => $underCovered,
    'met_coverage' => $metCoverage,
    'coverage_rate' => $coverageRate,
    'drift_requirements' => $driftReqs,
    'drift_rate' => $driftRate,
    'uncovered' => $bandCounts['uncovered'],
    'lost_all' => $bandCounts['lost_all'],
    'lost_some' => $bandCounts['lost_some'],
    'stale' => $bandCounts['stale'],
    'added' => $bandCounts['added'],
    'stable' => $bandCounts['stable'],
    'single' => $bandCounts['single'],
    'filtered_requirements' => 0,
    'verdict' => $verdict,
);

$rows = array();
foreach ($scope as $e) {
    if ($bandFilter !== 'all' && $e['band'] !== $bandFilter) {
        continue;
    }
    if ($statusFilter !== 'all' && $e['status_key'] !== $statusFilter) {
        continue;
    }
    if ($q !== '') {
        $hayParts = array($e['req_name'], $e['req_doc_id'], $e['spec_name'],
                          $e['spec_doc_id'], $e['spec_path']);
        $hay = function_exists('mb_strtolower')
            ? mb_strtolower(implode(' ', $hayParts), 'UTF-8')
            : strtolower(implode(' ', $hayParts));
        if (strpos($hay, $qLower) === false) {
            continue;
        }
    }
    unset($e['links'], $e['revisions']);
    $rows[] = $e;
}
$rank = array(
    'lost_all' => 0, 'lost_some' => 1, 'stale' => 2, 'uncovered' => 3,
    'added' => 4, 'stable' => 5, 'single' => 6,
);
usort($rows, function ($a, $b) use ($rank) {
    $ra = isset($rank[$a['band']]) ? $rank[$a['band']] : 9;
    $rb = isset($rank[$b['band']]) ? $rank[$b['band']] : 9;
    if ($ra !== $rb) {
        return $ra - $rb;
    }
    $c = strcasecmp($a['spec_path'] . '/' . $a['req_doc_id'],
                    $b['spec_path'] . '/' . $b['req_doc_id']);
    return ($c !== 0) ? $c : ($a['req_id'] - $b['req_id']);
});

$summary['filtered_requirements'] = count($rows);

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'req-coverage-drift-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'req_id', 'req_doc_id', 'req_name', 'spec_doc_id', 'spec_name', 'spec_path',
        'version', 'revision', 'revisions_count', 'status', 'expected_coverage',
        'active_links', 'lost_links', 'stale_links', 'coverage_rate', 'band',
        'creation_ts', 'modification_ts',
    );
    if ($method !== 'HEAD') {
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fwrite($out, implode(';', array_map('rcdCsvCell', $cols)) . "\r\n");
        foreach ($rows as $r) {
            $line = array(
                intval($r['req_id']), $r['req_doc_id'], $r['req_name'],
                $r['spec_doc_id'], $r['spec_name'], $r['spec_path'],
                intval($r['version']), intval($r['revision']), intval($r['revisions_count']),
                $r['status_key'], intval($r['expected_coverage']),
                intval($r['active_links']), intval($r['lost_links']), intval($r['stale_links']),
                $r['coverage_rate'] === null ? '' : $r['coverage_rate'], $r['band'],
                $r['creation_ts'], $r['modification_ts'],
            );
            fwrite($out, implode(';', array_map('rcdCsvCell', $line)) . "\r\n");
        }
        fclose($out);
    }
    exit;
}

rcdOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filtersPayload,
    'filter' => $filterPayload,
    'summary' => $summary,
    'rows' => $rows,
));
