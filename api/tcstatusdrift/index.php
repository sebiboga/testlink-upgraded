<?php
/**
 * Test Case Lifecycle Status Drift report - BFF (Refs #2213).
 *
 * Net-new read-only project report (gui/templates/testcases/tcStatusDrift.html).
 * Compares the LATEST design version's lifecycle status (tcversions.status and
 * tcversions.is_open) against earlier design versions of every test case of the
 * addressed project, exposing first final approvals, status regressions,
 * closures, reopenings, status oscillation, single transitions and stable cases.
 *
 * Status codes mirror cfg/const.inc.php $tlCfg->testCaseStatus:
 *   1 draft, 2 readyForReview, 3 reviewInProgress, 4 rework,
 *   5 obsolete, 6 future, 7 final.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&status=S][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&status=S][&q=TEXT]
 *
 * Security: session auth + same-origin guard + bffEnforceSession + `mgt_view_tc`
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

function tcsdOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    if (($GLOBALS['tcsdMethod'] ?? 'GET') !== 'HEAD') {
        echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

function tcsdFail($httpCode, $code, $message = '')
{
    tcsdOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tcsdPositiveInt($raw)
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

function tcsdDecode($value)
{
    $out = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $out);
    return $clean !== false ? $clean : $out;
}

function tcsdTrim($value)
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

function tcsdCsvCell($v)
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

function tcsdStatusKey($code)
{
    static $map = array(
        1 => 'draft',
        2 => 'ready_for_review',
        3 => 'review_in_progress',
        4 => 'rework',
        5 => 'obsolete',
        6 => 'future',
        7 => 'final',
    );
    return isset($map[$code]) ? $map[$code] : 'unknown';
}

function tcsdStateKey($statusKey, $isOpen)
{
    if (!$isOpen) {
        return 'closed';
    }
    return $statusKey;
}

function tcsdLoadVersions($db, $tbl, $caseIds)
{
    $versionsByCase = array();
    $ids = array();
    foreach ((array)$caseIds as $id) {
        $id = intval($id);
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    if (count($ids) === 0) {
        return $versionsByCase;
    }
    foreach (array_chunk(array_values($ids), 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.version, " .
            "       tv.tc_external_id, tv.summary, tv.active, tv.status, tv.is_open, " .
            "       tv.author_id, tv.creation_ts, tv.modification_ts " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $r) {
                $cid = intval($r['tcase_id']);
                $statusCode = intval($r['status']);
                $isOpen = intval($r['is_open']) === 0 ? 0 : 1;
                $statusKey = tcsdStatusKey($statusCode);
                $versionsByCase[$cid][] = array(
                    'tcversion_id' => intval($r['tcversion_id']),
                    'version' => intval($r['version']),
                    'external_id' => intval($r['tc_external_id']),
                    'summary' => tcsdDecode($r['summary']),
                    'active' => intval($r['active']),
                    'status_code' => $statusCode,
                    'status_key' => $statusKey,
                    'is_open' => $isOpen,
                    'state_key' => tcsdStateKey($statusKey, $isOpen),
                    'author_id' => intval($r['author_id']),
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                );
            }
        }
    }
    return $versionsByCase;
}

function tcsdEvaluateCase($id, $cases, $versionsByCase, $projectPrefix, $suitePathFn)
{
    $versionList = isset($versionsByCase[$id]) ? $versionsByCase[$id] : array();
    usort($versionList, function ($a, $b) {
        if ($a['version'] !== $b['version']) {
            return $a['version'] - $b['version'];
        }
        return $a['tcversion_id'] - $b['tcversion_id'];
    });

    $nVersions = count($versionList);
    $m = ($nVersions > 0) ? $versionList[$nVersions - 1] : null;
    $prev = ($nVersions > 1) ? $versionList[$nVersions - 2] : null;

    $versionRows = array();
    $earlierStates = array();
    $earlierStatuses = array();
    $earlierOpenFlags = array();
    for ($i = $nVersions - 1; $i >= 0; $i--) {
        $v = $versionList[$i];
        $isLatest = ($i === $nVersions - 1);
        if (!$isLatest) {
            $earlierStates[$v['state_key']] = true;
            $earlierStatuses[$v['status_key']] = true;
            $earlierOpenFlags[$v['is_open']] = true;
        }
        $v['is_latest'] = $isLatest;
        $v['changed_from_prev'] = ($i > 0 && $versionList[$i]['state_key'] !== $versionList[$i - 1]['state_key']);
        $versionRows[] = $v;
    }

    $latestState = $m ? $m['state_key'] : '';
    $latestStatus = $m ? $m['status_key'] : '';
    $latestOpen = $m ? intval($m['is_open']) : 1;
    $prevState = $prev ? $prev['state_key'] : '';

    $hadEarlierClosed = isset($earlierOpenFlags[0]);
    $hadEarlierOpen = isset($earlierOpenFlags[1]);
    $stateTransitions = 0;
    for ($i = 1; $i < $nVersions; $i++) {
        if ($versionList[$i]['state_key'] !== $versionList[$i - 1]['state_key']) {
            $stateTransitions++;
        }
    }
    $distinctStates = array();
    foreach ($versionList as $v) {
        $distinctStates[$v['state_key']] = true;
    }
    $distinctStateCount = count($distinctStates);

    $regressedStatuses = array('draft', 'rework', 'obsolete');
    $matureStatuses = array('ready_for_review', 'review_in_progress', 'final');

    if ($nVersions <= 1) {
        $band = 'single';
    } elseif ($latestOpen === 0 && $hadEarlierOpen) {
        $band = 'closed';
    } elseif ($latestOpen === 1 && $hadEarlierClosed) {
        $band = 'reopened';
    } elseif ($latestStatus === 'final' && !isset($earlierStatuses['final'])) {
        $band = 'promoted';
    } elseif (in_array($latestStatus, $regressedStatuses, true) &&
              (array_intersect(array_keys($earlierStatuses), $matureStatuses))) {
        $band = 'regressed';
    } elseif ($distinctStateCount >= 3 || $stateTransitions > 1) {
        $band = 'fluctuating';
    } elseif (count($earlierStates) === 1 &&
              !isset($earlierStates[$latestState]) &&
              $stateTransitions === 1) {
        $band = 'status_changed';
    } else {
        $band = 'stable';
    }

    $ext = $m ? intval($m['external_id']) : 0;
    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $suitePathFn($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'tcversion_id' => $m ? intval($m['tcversion_id']) : 0,
        'summary' => $m ? $m['summary'] : '',
        'active' => $m ? intval($m['active']) : 0,
        'status_code' => $m ? intval($m['status_code']) : 0,
        'status_key' => $latestStatus,
        'is_open' => $latestOpen,
        'state_key' => $latestState,
        'prev_state_key' => $prevState,
        'versions_count' => $nVersions,
        'state_transitions' => $stateTransitions,
        'distinct_states' => $distinctStateCount,
        'modification_ts' => $m ? $m['modification_ts'] : '',
        'band' => $band,
        'versions' => $versionRows,
    );
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$GLOBALS['tcsdMethod'] = $method;
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tcsdFail(405, 'method_not_allowed', 'Method not allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tcsdFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tcsdFail(401, 'not_authenticated', 'User not found');
}

if (is_array($_GET['action'] ?? null)) {
    tcsdFail(400, 'invalid_parameter', 'Invalid action');
}
$action = strtolower(tcsdTrim($_GET['action'] ?? 'init'));
if ($action === '') {
    $action = 'init';
}
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tcsdFail(400, 'invalid_request', 'Unknown action');
}

if (isset($_GET['tproject_id']) && trim((string)$_GET['tproject_id']) !== '') {
    $tprojectId = tcsdPositiveInt($_GET['tproject_id']);
} else {
    $tprojectId = tcsdPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tcsdFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcstatusdrift: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tcsdFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    tcsdFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tcsdDecode($project['project_name']),
    'prefix' => $projectPrefix,
);

$treeSql =
    "WITH RECURSIVE tree AS (" .
    "  SELECT n.id, n.name, n.parent_id, n.node_type_id, 0 AS depth " .
    "  FROM {$tbl['nodes_hierarchy']} n " .
    "  WHERE n.parent_id = " . intval($tprojectId) . " AND n.node_type_id IN (2,3) " .
    "  UNION ALL " .
    "  SELECT c.id, c.name, c.parent_id, c.node_type_id, t.depth + 1 " .
    "  FROM {$tbl['nodes_hierarchy']} c " .
    "  JOIN tree t ON c.parent_id = t.id AND c.node_type_id IN (2,3) " .
    "  WHERE t.depth < 31" .
    ") SELECT id, name, parent_id, node_type_id, depth FROM tree ORDER BY id";

$suites = array();
$cases = array();
$treeRs = $db->get_recordset($treeSql);
if (is_array($treeRs)) {
    foreach ($treeRs as $r) {
        $id = intval($r['id']);
        if (intval($r['node_type_id']) === 2) {
            $suites[$id] = array('name' => tcsdDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tcsdDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePathCache = array();
$suitePathFn = function ($id) use (&$suitePathCache, &$suites) {
    if (isset($suitePathCache[$id])) {
        return $suitePathCache[$id];
    }
    $parts = array();
    $cur = $id;
    $guard = 0;
    while ($cur > 0 && isset($suites[$cur]) && $guard < 32) {
        $parts[] = $suites[$cur]['name'];
        $cur = intval($suites[$cur]['parent']);
        $guard++;
    }
    $suitePathCache[$id] = implode(' / ', array_reverse($parts));
    return $suitePathCache[$id];
};

$suiteList = array();
foreach ($suites as $id => $s) {
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $suitePathFn($id));
}
usort($suiteList, function ($a, $b) {
    $c = strcasecmp($a['path'], $b['path']);
    return ($c !== 0) ? $c : ($a['id'] - $b['id']);
});

$bands = array(
    'promoted', 'regressed', 'closed', 'reopened',
    'fluctuating', 'status_changed', 'stable', 'single',
);
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'tcsd.band.' . $b);
}
$statuses = array(
    'draft', 'ready_for_review', 'review_in_progress', 'rework',
    'obsolete', 'future', 'final', 'unknown',
);
$statusCatalogue = array();
foreach ($statuses as $s) {
    $statusCatalogue[] = array('key' => $s, 'label_key' => 'tcsd.status.' . $s);
}
$filtersPayload = array(
    'suites' => $suiteList,
    'bands' => $bandCatalogue,
    'statuses' => $statusCatalogue,
);

if ($action === 'detail') {
    $tcaseId = tcsdPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tcsdFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($cases[$tcaseId])) {
        tcsdFail(404, 'tcase_not_found', 'Test case not found in this project');
    }
    $versionsByCase = tcsdLoadVersions($db, $tbl, array($tcaseId));
    $full = tcsdEvaluateCase($tcaseId, $cases, $versionsByCase, $projectPrefix, $suitePathFn);
    tcsdOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $full,
    ));
}

$suiteId = tcsdPositiveInt($_GET['suite_id'] ?? null);
if (isset($_GET['suite_id']) && !is_array($_GET['suite_id']) &&
    trim((string)$_GET['suite_id']) !== '' && trim((string)$_GET['suite_id']) !== '0' &&
    $suiteId === 0) {
    tcsdFail(400, 'invalid_parameter', 'Invalid suite_id');
}
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tcsdFail(400, 'invalid_parameter', 'Unknown suite_id');
}

$bandFilter = strtolower(tcsdTrim($_GET['band'] ?? 'all'));
if ($bandFilter === '') {
    $bandFilter = 'all';
}
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    tcsdFail(400, 'invalid_parameter', 'Unknown band');
}

$statusFilter = strtolower(tcsdTrim($_GET['status'] ?? 'all'));
if ($statusFilter === '') {
    $statusFilter = 'all';
}
if ($statusFilter !== 'all' && !in_array($statusFilter, $statuses, true)) {
    tcsdFail(400, 'invalid_parameter', 'Unknown status');
}

$q = tcsdTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    tcsdFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

$filterPayload = array(
    'suite_id' => $suiteId,
    'band' => $bandFilter,
    'status' => $statusFilter,
    'q' => $q,
);

if ($action === 'init') {
    tcsdOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filtersPayload,
        'filter' => $filterPayload,
    ));
}

$scope = array();
foreach ($cases as $id => $c) {
    if ($suiteId > 0) {
        $inScope = false;
        $cur = intval($c['suite']);
        $guard = 0;
        while ($cur > 0 && $guard < 32) {
            if ($cur === $suiteId) {
                $inScope = true;
                break;
            }
            $cur = isset($suites[$cur]) ? intval($suites[$cur]['parent']) : 0;
            $guard++;
        }
        if (!$inScope) {
            continue;
        }
    }
    $scope[$id] = $c;
}

$versionsByCase = tcsdLoadVersions($db, $tbl, array_keys($scope));
$allCases = array();
foreach ($scope as $id => $c) {
    $allCases[] = tcsdEvaluateCase($id, $cases, $versionsByCase, $projectPrefix, $suitePathFn);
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
$openLatest = 0;
$closedLatest = 0;
$finalLatest = 0;
$transitionsTotal = 0;
foreach ($allCases as $e) {
    $bandCounts[$e['band']]++;
    $totalVersions += $e['versions_count'];
    $transitionsTotal += $e['state_transitions'];
    if ($e['is_open']) {
        $openLatest++;
    } else {
        $closedLatest++;
    }
    if ($e['status_key'] === 'final') {
        $finalLatest++;
    }
    if (isset($statusCounts[$e['status_key']])) {
        $statusCounts[$e['status_key']]++;
    }
}

$totalCases = count($allCases);
$driftCases = $totalCases - $bandCounts['stable'] - $bandCounts['single'];
$driftRate = $totalCases > 0 ? round(100.0 * $driftCases / $totalCases, 1) : 0.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($bandCounts['regressed'] > 0 || $bandCounts['reopened'] > 0) {
    $verdict = 'at_risk';
} elseif ($driftCases > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'stable';
}

$summary = array(
    'cases' => $totalCases,
    'versions' => $totalVersions,
    'open_latest' => $openLatest,
    'closed_latest' => $closedLatest,
    'final_latest' => $finalLatest,
    'stable' => $bandCounts['stable'],
    'single' => $bandCounts['single'],
    'promoted' => $bandCounts['promoted'],
    'regressed' => $bandCounts['regressed'],
    'closed' => $bandCounts['closed'],
    'reopened' => $bandCounts['reopened'],
    'fluctuating' => $bandCounts['fluctuating'],
    'status_changed' => $bandCounts['status_changed'],
    'drift_cases' => $driftCases,
    'drift_rate' => $driftRate,
    'transitions' => $transitionsTotal,
    'filtered_cases' => 0,
    'verdict' => $verdict,
);

$rows = array();
foreach ($allCases as $e) {
    if ($bandFilter !== 'all' && $e['band'] !== $bandFilter) {
        continue;
    }
    if ($statusFilter !== 'all' && $e['status_key'] !== $statusFilter) {
        continue;
    }
    if ($q !== '') {
        $hayParts = array($e['tcase_name'], $e['external_full'], $e['suite_path'], $e['summary']);
        $hay = function_exists('mb_strtolower')
            ? mb_strtolower(implode(' ', $hayParts), 'UTF-8')
            : strtolower(implode(' ', $hayParts));
        if (strpos($hay, $qLower) === false) {
            continue;
        }
    }
    unset($e['versions']);
    $rows[] = $e;
}
$rank = array(
    'regressed' => 0, 'reopened' => 1, 'fluctuating' => 2, 'closed' => 3,
    'status_changed' => 4, 'promoted' => 5, 'stable' => 6, 'single' => 7,
);
usort($rows, function ($a, $b) use ($rank) {
    $ra = isset($rank[$a['band']]) ? $rank[$a['band']] : 9;
    $rb = isset($rank[$b['band']]) ? $rank[$b['band']] : 9;
    if ($ra !== $rb) {
        return $ra - $rb;
    }
    $c = strcasecmp($a['suite_path'] . '/' . $a['tcase_name'],
                    $b['suite_path'] . '/' . $b['tcase_name']);
    return ($c !== 0) ? $c : ($a['tcase_id'] - $b['tcase_id']);
});

$summary['filtered_cases'] = count($rows);

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'tc-status-drift-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_id', 'tcase_name', 'suite_path', 'version',
        'versions_count', 'band', 'status', 'is_open', 'state', 'prev_state',
        'state_transitions', 'distinct_states', 'modification_ts',
    );
    if ($method !== 'HEAD') {
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fwrite($out, implode(';', array_map('tcsdCsvCell', $cols)) . "\r\n");
        foreach ($rows as $r) {
            $line = array(
                intval($r['tcase_id']), $r['external_full'], $r['tcase_name'], $r['suite_path'],
                intval($r['version']), intval($r['versions_count']), $r['band'],
                $r['status_key'], $r['is_open'] ? 1 : 0, $r['state_key'], $r['prev_state_key'],
                intval($r['state_transitions']), intval($r['distinct_states']),
                $r['modification_ts'],
            );
            fwrite($out, implode(';', array_map('tcsdCsvCell', $line)) . "\r\n");
        }
        fclose($out);
    }
    exit;
}

tcsdOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filtersPayload,
    'filter' => $filterPayload,
    'summary' => $summary,
    'rows' => $rows,
));
