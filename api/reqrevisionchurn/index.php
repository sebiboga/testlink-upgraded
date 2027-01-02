<?php
/**
 * Requirement Revision Churn report - BFF (Refs #2222).
 *
 * Net-new read-only project report (gui/templates/requirements/reqRevisionChurn.html).
 * For every requirement of the addressed project, reconstructs its design
 * versions (req_versions) and archived revision snapshots (req_revisions) to
 * measure how often the requirement's specification is being reworked.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&spec_id=S][&band=B][&window=D][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&req_id=R[&window=D]
 *   GET|HEAD ?action=csv&tproject_id=P[&spec_id=S][&band=B][&window=D][&q=TEXT]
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

function rrcOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    if (($GLOBALS['rrcMethod'] ?? 'GET') !== 'HEAD') {
        echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

function rrcFail($httpCode, $code, $message = '')
{
    rrcOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function rrcPositiveInt($raw)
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

function rrcDecode($value)
{
    $out = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $out);
    return $clean !== false ? $clean : $out;
}

function rrcTrim($value)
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

function rrcCsvCell($v)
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

function rrcStatusKey($code)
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

function rrcDaysSince($ts, $nowTs)
{
    $t = strtotime((string)$ts);
    if ($t === false) {
        return 0;
    }
    return max(0, (int)floor(($nowTs - $t) / 86400));
}

function rrcEvaluateRequirement($base, $versions, $revisions, $windowDays, $nowTs)
{
    $cutoffTs = $nowTs - ($windowDays * 86400);
    $latest = $versions[count($versions) - 1];
    $rework = max(0, intval($latest['version']) - 1);
    $recentRevisions = 0;
    $authors = array();
    $logEntries = 0;
    $lastChange = 0;
    $history = array();
    $revisionTotal = 0;

    foreach ($versions as $v) {
        $a = intval($v['author_id']);
        if ($a > 0) {
            $authors[$a] = $a;
        }
        if (rrcTrim($v['log_message']) !== '') {
            $logEntries++;
        }
        foreach (array($v['creation_ts'], $v['modification_ts']) as $ts) {
            $t = strtotime((string)$ts);
            if ($t !== false && $t > $lastChange) {
                $lastChange = $t;
            }
        }
        $vId = intval($v['id']);
        $history[] = array(
            'kind' => 'version',
            'version' => intval($v['version']),
            'revision' => intval($v['revision']),
            'status_key' => rrcStatusKey($v['status']),
            'expected_coverage' => intval($v['expected_coverage']),
            'author_id' => intval($v['author_id']),
            'creation_ts' => (string)$v['creation_ts'],
            'modification_ts' => (string)$v['modification_ts'],
            'log_message' => rrcDecode($v['log_message']),
            'is_latest' => ($vId === intval($latest['id'])) ? 1 : 0,
        );
        $revList = isset($revisions[$vId]) ? $revisions[$vId] : array();
        foreach ($revList as $rv) {
            $revisionTotal++;
            $ra = intval($rv['author_id']);
            if ($ra > 0) {
                $authors[$ra] = $ra;
            }
            if (rrcTrim($rv['log_message']) !== '') {
                $logEntries++;
            }
            foreach (array($rv['creation_ts'], $rv['modification_ts']) as $ts) {
                $t = strtotime((string)$ts);
                if ($t !== false && $t > $lastChange) {
                    $lastChange = $t;
                }
            }
            $revTs = strtotime((string)$rv['creation_ts']);
            if ($revTs !== false && $revTs >= $cutoffTs) {
                $recentRevisions++;
            }
            $history[] = array(
                'kind' => 'revision',
                'version' => intval($v['version']),
                'revision' => intval($rv['revision']),
                'status_key' => rrcStatusKey($rv['status']),
                'expected_coverage' => intval($rv['expected_coverage']),
                'author_id' => intval($rv['author_id']),
                'creation_ts' => (string)$rv['creation_ts'],
                'modification_ts' => (string)$rv['modification_ts'],
                'log_message' => rrcDecode($rv['log_message']),
                'is_latest' => 0,
            );
        }
    }

    usort($history, function ($a, $b) {
        $c = strcmp($a['creation_ts'], $b['creation_ts']);
        if ($c !== 0) {
            return $c;
        }
        $c = strcmp($a['modification_ts'], $b['modification_ts']);
        if ($c !== 0) {
            return $c;
        }
        if ($a['kind'] !== $b['kind']) {
            return $a['kind'] === 'version' ? 1 : -1;
        }
        return ($a['revision'] - $b['revision']);
    });

    if ($recentRevisions >= 4 || $rework >= 6 || $revisionTotal >= 8) {
        $band = 'volatile';
    } elseif ($recentRevisions >= 2 || $rework >= 3 || $revisionTotal >= 4) {
        $band = 'churning';
    } elseif ($recentRevisions >= 1 || $rework >= 1 || $revisionTotal >= 1) {
        $band = 'watch';
    } else {
        $band = 'stable';
    }

    $daysSince = $lastChange > 0
        ? max(0, (int)floor(($nowTs - $lastChange) / 86400))
        : rrcDaysSince($latest['creation_ts'], $nowTs);

    return array(
        'req_id' => intval($base['req_id']),
        'req_doc_id' => (string)$base['req_doc_id'],
        'req_name' => rrcDecode($base['req_name']),
        'spec_id' => intval($base['spec_id']),
        'spec_doc_id' => (string)$base['spec_doc_id'],
        'spec_name' => rrcDecode($base['spec_name']),
        'spec_path' => $base['spec_path'],
        'status_key' => rrcStatusKey($latest['status']),
        'version' => intval($latest['version']),
        'revision' => intval($latest['revision']),
        'versions_count' => count($versions),
        'revisions_count' => $revisionTotal,
        'rework' => $rework,
        'recent_revisions' => $recentRevisions,
        'authors_count' => count($authors),
        'log_entries' => $logEntries,
        'days_since' => $daysSince,
        'stale' => ($daysSince > 365) ? 1 : 0,
        'creation_ts' => (string)$latest['creation_ts'],
        'modification_ts' => (string)$latest['modification_ts'],
        'band' => $band,
        'history' => $history,
    );
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$GLOBALS['rrcMethod'] = $method;
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    rrcFail(405, 'method_not_allowed', 'Method not allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    rrcFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    rrcFail(401, 'not_authenticated', 'User not found');
}

if (is_array($_GET['action'] ?? null)) {
    rrcFail(400, 'invalid_parameter', 'Invalid action');
}
$action = strtolower(rrcTrim($_GET['action'] ?? 'init'));
if ($action === '') {
    $action = 'init';
}
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    rrcFail(400, 'invalid_request', 'Unknown action');
}

if (isset($_GET['tproject_id']) && trim((string)$_GET['tproject_id']) !== '') {
    $tprojectId = rrcPositiveInt($_GET['tproject_id']);
} else {
    $tprojectId = rrcPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    rrcFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_req', $tprojectId, 0, true)) {
    tLog('BFF reqrevisionchurn: user ' . intval($userId) .
         ' has no mgt_view_req right on tproject ' . $tprojectId, 'AUDIT');
    rrcFail(403, 'no_right', 'mgt_view_req right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'req_specs', 'requirements',
    'req_versions', 'req_revisions',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    if (intval($user->globalRoleID) !== TL_ROLES_ADMIN) {
        tLog('BFF reqrevisionchurn: user ' . intval($userId) .
             ' denied on missing tproject ' . $tprojectId, 'AUDIT');
        rrcFail(403, 'no_right', 'mgt_view_req right required');
    }
    rrcFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => rrcDecode($project['project_name']),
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
            'name' => rrcDecode($r['name']),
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

$bands = array('volatile', 'churning', 'watch', 'stable');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'rrc.band.' . $b);
}
$statuses = array('valid', 'not_testable', 'draft', 'review', 'rework',
                  'finish', 'implemented', 'obsolete', 'unknown');
$statusCatalogue = array();
foreach ($statuses as $s) {
    $statusCatalogue[] = array('key' => $s, 'label_key' => 'rrc.status.' . $s);
}
$filtersPayload = array(
    'specs' => $specList,
    'bands' => $bandCatalogue,
    'statuses' => $statusCatalogue,
    'default_window' => 90,
    'min_window' => 1,
    'max_window' => 3650,
);

$windowDays = 90;
if (isset($_GET['window']) && trim((string)$_GET['window']) !== '') {
    $w = rrcPositiveInt($_GET['window']);
    if ($w < 1 || $w > 3650) {
        rrcFail(400, 'invalid_parameter', 'Invalid window');
    }
    $windowDays = $w;
}

$specId = rrcPositiveInt($_GET['spec_id'] ?? null);
if (isset($_GET['spec_id']) && !is_array($_GET['spec_id']) &&
    trim((string)$_GET['spec_id']) !== '' && trim((string)$_GET['spec_id']) !== '0' &&
    $specId === 0) {
    rrcFail(400, 'invalid_parameter', 'Invalid spec_id');
}
if ($specId > 0 && !isset($specs[$specId])) {
    rrcFail(400, 'invalid_parameter', 'Unknown spec_id');
}

$bandFilter = strtolower(rrcTrim($_GET['band'] ?? 'all'));
if ($bandFilter === '') {
    $bandFilter = 'all';
}
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    rrcFail(400, 'invalid_parameter', 'Unknown band');
}

$statusFilter = strtolower(rrcTrim($_GET['status'] ?? 'all'));
if ($statusFilter === '') {
    $statusFilter = 'all';
}
if ($statusFilter !== 'all' && !in_array($statusFilter, $statuses, true)) {
    rrcFail(400, 'invalid_parameter', 'Unknown status');
}

$q = rrcTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    rrcFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

$filterPayload = array(
    'spec_id' => $specId,
    'band' => $bandFilter,
    'status' => $statusFilter,
    'window' => $windowDays,
    'q' => $q,
);

if ($action === 'init') {
    rrcOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filtersPayload,
        'filter' => $filterPayload,
    ));
}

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
            'req_name' => rrcDecode($r['req_name']),
            'spec_id' => intval($r['spec_id']),
            'spec_doc_id' => (string)$r['spec_doc_id'],
            'spec_name' => rrcDecode($r['spec_name']),
        );
    }
}

$reqIds = array_keys($requirements);
$versionsByReq = array();
if (count($reqIds) > 0) {
    foreach (array_chunk($reqIds, 400) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.parent_id AS req_id, rv.id, rv.version, rv.revision, " .
            "       rv.status, rv.expected_coverage, rv.author_id, " .
            "       rv.creation_ts, rv.modification_ts, rv.log_message " .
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

$versionIds = array();
foreach ($versionsByReq as $list) {
    foreach ($list as $v) {
        $versionIds[intval($v['id'])] = intval($v['id']);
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
                $revisionsByVersion[intval($rv['req_version_id'])][] = $rv;
            }
        }
    }
}

$nowTs = time();
$allItems = array();
foreach ($requirements as $reqId => $base) {
    $list = isset($versionsByReq[$reqId]) ? $versionsByReq[$reqId] : array();
    if (count($list) === 0) {
        continue;
    }
    $base['spec_path'] = $specPathFn(intval($base['spec_id']));
    $allItems[] = rrcEvaluateRequirement($base, $list, $revisionsByVersion, $windowDays, $nowTs);
}

if ($action === 'detail') {
    $reqId = rrcPositiveInt($_GET['req_id'] ?? null);
    if ($reqId <= 0) {
        rrcFail(400, 'invalid_parameter', 'Missing or invalid req_id');
    }
    $found = null;
    foreach ($allItems as $e) {
        if ($e['req_id'] === $reqId) {
            $found = $e;
            break;
        }
    }
    if ($found === null) {
        rrcFail(404, 'req_not_found', 'Requirement not found in this project');
    }
    rrcOut(array('status' => 'ok', 'code' => 200, 'context' => $context,
                 'filter' => $filterPayload, 'requirement' => $found));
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
$totalVersions = 0;
$totalRevisions = 0;
$totalRework = 0;
$totalRecent = 0;
$totalStale = 0;
$maxRevisions = 0;
foreach ($scope as $e) {
    $bandCounts[$e['band']]++;
    if (isset($statusCounts[$e['status_key']])) {
        $statusCounts[$e['status_key']]++;
    }
    $totalVersions += $e['versions_count'];
    $totalRevisions += $e['revisions_count'];
    $totalRework += $e['rework'];
    $totalRecent += $e['recent_revisions'];
    $totalStale += $e['stale'];
    if ($e['revisions_count'] > $maxRevisions) {
        $maxRevisions = $e['revisions_count'];
    }
}

$totalReqs = count($scope);
$avgRevisions = $totalReqs > 0 ? round($totalRevisions / $totalReqs, 1) : 0.0;
$churnReqs = $bandCounts['volatile'] + $bandCounts['churning'];
$churnRate = $totalReqs > 0 ? round(100.0 * $churnReqs / $totalReqs, 1) : 0.0;

if ($totalReqs === 0) {
    $verdict = 'no_data';
} elseif ($bandCounts['volatile'] > 0) {
    $verdict = 'volatile';
} elseif ($bandCounts['churning'] > 0) {
    $verdict = 'churning';
} elseif ($bandCounts['watch'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'stable';
}

$summary = array(
    'requirements' => $totalReqs,
    'specs' => count($specs),
    'versions' => $totalVersions,
    'revisions' => $totalRevisions,
    'rework' => $totalRework,
    'recent_revisions' => $totalRecent,
    'volatile' => $bandCounts['volatile'],
    'churning' => $bandCounts['churning'],
    'watch' => $bandCounts['watch'],
    'stable' => $bandCounts['stable'],
    'stale' => $totalStale,
    'avg_revisions' => $avgRevisions,
    'max_revisions' => $maxRevisions,
    'churn_rate' => $churnRate,
    'window' => $windowDays,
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
    unset($e['history']);
    $rows[] = $e;
}
$rank = array('volatile' => 0, 'churning' => 1, 'watch' => 2, 'stable' => 3);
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
    $name = 'req-revision-churn-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'req_id', 'req_doc_id', 'req_name', 'spec_doc_id', 'spec_name', 'spec_path',
        'status', 'version', 'revision', 'versions_count', 'revisions_count',
        'rework', 'recent_revisions', 'authors_count', 'log_entries',
        'days_since', 'stale', 'band', 'creation_ts', 'modification_ts',
    );
    if ($method !== 'HEAD') {
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fwrite($out, implode(';', array_map('rrcCsvCell', $cols)) . "\r\n");
        foreach ($rows as $r) {
            $line = array(
                intval($r['req_id']), $r['req_doc_id'], $r['req_name'],
                $r['spec_doc_id'], $r['spec_name'], $r['spec_path'],
                $r['status_key'], intval($r['version']), intval($r['revision']),
                intval($r['versions_count']), intval($r['revisions_count']),
                intval($r['rework']), intval($r['recent_revisions']),
                intval($r['authors_count']), intval($r['log_entries']),
                intval($r['days_since']), intval($r['stale']), $r['band'],
                $r['creation_ts'], $r['modification_ts'],
            );
            fwrite($out, implode(';', array_map('rrcCsvCell', $line)) . "\r\n");
        }
        fclose($out);
    }
    exit;
}

rrcOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filtersPayload,
    'filter' => $filterPayload,
    'summary' => $summary,
    'rows' => $rows,
));
