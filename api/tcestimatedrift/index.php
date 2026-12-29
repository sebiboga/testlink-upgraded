<?php
/**
 * Test Case Execution Estimate Drift report - BFF (Refs #2209).
 *
 * Net-new read-only project report (gui/templates/testcases/tcEstimateDrift.html).
 * Compares the LATEST design version's estimated_exec_duration (minutes) against
 * earlier design versions of every test case of the addressed project, exposing
 * estimate growth, estimate cuts, mid-range fluctuations, stable estimates,
 * estimates lost on redesign, newly estimated cases and single-version cases.
 *
 * Estimates are decimal(6,2) minutes; values <= 0 or NULL are treated as untimed
 * (no usable estimate). Comparisons use integer cents to avoid float drift.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&direction=D][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&direction=D][&q=TEXT]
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

function tedOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tedFail($httpCode, $code, $message = '')
{
    tedOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tedPositiveInt($raw)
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

function tedDecode($value)
{
    $out = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $out);
    return $clean !== false ? $clean : $out;
}

function tedTrim($value)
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

function tedCsvCell($v)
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

function tedCentsToMin($cents)
{
    return ($cents === null) ? null : round(intval($cents) / 100.0, 2);
}

function tedToCents($raw)
{
    if ($raw === null || $raw === '') {
        return 0;
    }
    return intval(round(((float)$raw) * 100));
}

function tedLoadVersions($db, $tbl, $caseIds)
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
            "       tv.tc_external_id, tv.summary, tv.active, tv.status, " .
            "       tv.estimated_exec_duration, tv.author_id, " .
            "       tv.creation_ts, tv.modification_ts " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $r) {
                $cid = intval($r['tcase_id']);
                $rawEst = $r['estimated_exec_duration'];
                $estCents = null;
                if ($rawEst !== null && $rawEst !== '' && (float)$rawEst > 0) {
                    $c = tedToCents($rawEst);
                    if ($c > 0) {
                        $estCents = $c;
                    }
                }
                $versionsByCase[$cid][] = array(
                    'tcversion_id' => intval($r['tcversion_id']),
                    'version' => intval($r['version']),
                    'external_id' => intval($r['tc_external_id']),
                    'summary' => tedDecode($r['summary']),
                    'active' => intval($r['active']),
                    'status' => intval($r['status']),
                    'estimate' => tedCentsToMin($estCents),
                    'has_estimate' => ($estCents !== null),
                    'est_cents' => $estCents,
                    'author_id' => intval($r['author_id']),
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                );
            }
        }
    }
    return $versionsByCase;
}

function tedEvaluateCase($id, $cases, $versionsByCase, $projectPrefix, $suitePathFn)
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
    $earlierCents = array();
    for ($i = $nVersions - 1; $i >= 0; $i--) {
        $v = $versionList[$i];
        $isLatest = ($i === $nVersions - 1);
        $deltaCents = null;
        if ($i > 0 &&
            $versionList[$i]['est_cents'] !== null &&
            $versionList[$i - 1]['est_cents'] !== null) {
            $deltaCents = $versionList[$i]['est_cents'] - $versionList[$i - 1]['est_cents'];
        }
        if (!$isLatest && $v['est_cents'] !== null) {
            $earlierCents[] = $v['est_cents'];
        }
        unset($v['est_cents']);
        $v['is_latest'] = $isLatest;
        $v['delta_prev'] = tedCentsToMin($deltaCents);
        $versionRows[] = $v;
    }

    $latestCents = ($m !== null) ? $m['est_cents'] : null;
    $prevCents = ($prev !== null) ? $prev['est_cents'] : null;

    $deltaPrevCents = ($latestCents !== null && $prevCents !== null)
        ? ($latestCents - $prevCents) : null;
    if ($deltaPrevCents === null) {
        $direction = 'none';
    } elseif ($deltaPrevCents > 0) {
        $direction = 'up';
    } elseif ($deltaPrevCents < 0) {
        $direction = 'down';
    } else {
        $direction = 'flat';
    }

    $minE = count($earlierCents) > 0 ? min($earlierCents) : null;
    $maxE = count($earlierCents) > 0 ? max($earlierCents) : null;
    $avgE = count($earlierCents) > 0
        ? intval(round(array_sum($earlierCents) / count($earlierCents))) : null;

    $estimateRemoved = ($latestCents === null && count($earlierCents) > 0);
    if ($latestCents === null) {
        $band = 'no_estimate';
    } elseif ($nVersions <= 1) {
        $band = 'single';
    } elseif (count($earlierCents) === 0) {
        $band = 'no_baseline';
    } elseif ($latestCents > $maxE) {
        $band = 'increased';
    } elseif ($latestCents < $minE) {
        $band = 'decreased';
    } elseif (!in_array($latestCents, $earlierCents, true)) {
        $band = 'fluctuating';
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
        'modification_ts' => $m ? $m['modification_ts'] : '',
        'latest_estimate' => tedCentsToMin($latestCents),
        'has_estimate' => ($latestCents !== null),
        'prev_estimate' => tedCentsToMin($prevCents),
        'delta_vs_prev' => tedCentsToMin($deltaPrevCents),
        'direction' => $direction,
        'earlier_min' => tedCentsToMin($minE),
        'earlier_max' => tedCentsToMin($maxE),
        'earlier_avg' => tedCentsToMin($avgE),
        'versions_count' => $nVersions,
        'estimate_removed' => $estimateRemoved,
        'band' => $band,
        'versions' => $versionRows,
    );
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tedFail(405, 'method_not_allowed', 'Method not allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tedFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tedFail(401, 'not_authenticated', 'User not found');
}

if (is_array($_GET['action'] ?? null)) {
    tedFail(400, 'invalid_parameter', 'Invalid action');
}
$action = strtolower(tedTrim($_GET['action'] ?? 'init'));
if ($action === '') {
    $action = 'init';
}
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tedFail(400, 'invalid_request', 'Unknown action');
}

if (isset($_GET['tproject_id']) && trim((string)$_GET['tproject_id']) !== '') {
    $tprojectId = tedPositiveInt($_GET['tproject_id']);
} else {
    $tprojectId = tedPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tedFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcestimatedrift: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tedFail(403, 'no_right', 'mgt_view_tc right required');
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
    tedFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tedDecode($project['project_name']),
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
            $suites[$id] = array('name' => tedDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tedDecode($r['name']), 'suite' => intval($r['parent_id']));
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
    'increased', 'decreased', 'fluctuating', 'stable',
    'no_estimate', 'no_baseline', 'single',
);
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'ted.band.' . $b);
}
$directions = array('up', 'down', 'flat', 'none');
$directionCatalogue = array();
foreach ($directions as $d) {
    $directionCatalogue[] = array('key' => $d, 'label_key' => 'ted.direction.' . $d);
}
$filtersPayload = array(
    'suites' => $suiteList,
    'bands' => $bandCatalogue,
    'directions' => $directionCatalogue,
);

if ($action === 'detail') {
    $tcaseId = tedPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tedFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($cases[$tcaseId])) {
        tedFail(404, 'tcase_not_found', 'Test case not found in this project');
    }
    $versionsByCase = tedLoadVersions($db, $tbl, array($tcaseId));
    $full = tedEvaluateCase($tcaseId, $cases, $versionsByCase, $projectPrefix, $suitePathFn);
    tedOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $full,
    ));
}

$suiteId = tedPositiveInt($_GET['suite_id'] ?? null);
if (isset($_GET['suite_id']) && !is_array($_GET['suite_id']) &&
    trim((string)$_GET['suite_id']) !== '' && trim((string)$_GET['suite_id']) !== '0' &&
    $suiteId === 0) {
    tedFail(400, 'invalid_parameter', 'Invalid suite_id');
}
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tedFail(400, 'invalid_parameter', 'Unknown suite_id');
}

$bandFilter = strtolower(tedTrim($_GET['band'] ?? 'all'));
if ($bandFilter === '') {
    $bandFilter = 'all';
}
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    tedFail(400, 'invalid_parameter', 'Unknown band');
}

$directionFilter = strtolower(tedTrim($_GET['direction'] ?? 'all'));
if ($directionFilter === '') {
    $directionFilter = 'all';
}
if ($directionFilter !== 'all' && !in_array($directionFilter, $directions, true)) {
    tedFail(400, 'invalid_parameter', 'Unknown direction');
}

$q = tedTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    tedFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

$filterPayload = array(
    'suite_id' => $suiteId,
    'band' => $bandFilter,
    'direction' => $directionFilter,
    'q' => $q,
);

if ($action === 'init') {
    tedOut(array(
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

$versionsByCase = tedLoadVersions($db, $tbl, array_keys($scope));
$allCases = array();
foreach ($scope as $id => $c) {
    $allCases[] = tedEvaluateCase($id, $cases, $versionsByCase, $projectPrefix, $suitePathFn);
}

$bandCounts = array();
foreach ($bands as $b) {
    $bandCounts[$b] = 0;
}
$totalVersions = 0;
$estimatedCases = 0;
$latestSumCents = 0;
$estimateRemoved = 0;
$directionCounts = array('up' => 0, 'down' => 0, 'flat' => 0, 'none' => 0);
foreach ($allCases as $e) {
    $bandCounts[$e['band']]++;
    $totalVersions += $e['versions_count'];
    if ($e['has_estimate']) {
        $estimatedCases++;
        $latestSumCents += tedToCents($e['latest_estimate']);
    }
    if ($e['estimate_removed']) {
        $estimateRemoved++;
    }
    if (isset($directionCounts[$e['direction']])) {
        $directionCounts[$e['direction']]++;
    }
}

$totalCases = count($allCases);
$driftCases = $bandCounts['increased'] + $bandCounts['decreased'] + $bandCounts['fluctuating'];
$driftRate = $totalCases > 0 ? round(100.0 * $driftCases / $totalCases, 1) : 0.0;
$estimatedPct = $totalCases > 0 ? round(100.0 * $estimatedCases / $totalCases, 1) : 0.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($estimateRemoved > 0) {
    $verdict = 'at_risk';
} elseif ($driftCases > 0 || $bandCounts['no_estimate'] > 0 || $bandCounts['no_baseline'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'stable';
}

$summary = array(
    'cases' => $totalCases,
    'versions' => $totalVersions,
    'estimated_cases' => $estimatedCases,
    'estimated_pct' => $estimatedPct,
    'total_latest_min' => tedCentsToMin($latestSumCents),
    'avg_latest_min' => ($estimatedCases > 0) ? tedCentsToMin(intval(round($latestSumCents / $estimatedCases))) : 0,
    'single' => $bandCounts['single'],
    'no_baseline' => $bandCounts['no_baseline'],
    'no_estimate' => $bandCounts['no_estimate'],
    'estimate_removed' => $estimateRemoved,
    'stable' => $bandCounts['stable'],
    'increased' => $bandCounts['increased'],
    'decreased' => $bandCounts['decreased'],
    'fluctuating' => $bandCounts['fluctuating'],
    'drift_cases' => $driftCases,
    'drift_rate' => $driftRate,
    'direction_up' => $directionCounts['up'],
    'direction_down' => $directionCounts['down'],
    'direction_flat' => $directionCounts['flat'],
    'direction_none' => $directionCounts['none'],
    'filtered_cases' => 0,
    'verdict' => $verdict,
);

$rows = array();
foreach ($allCases as $e) {
    if ($bandFilter !== 'all' && $e['band'] !== $bandFilter) {
        continue;
    }
    if ($directionFilter !== 'all' && $e['direction'] !== $directionFilter) {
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
    'no_estimate' => 0, 'increased' => 1, 'decreased' => 2, 'fluctuating' => 3,
    'no_baseline' => 4, 'stable' => 5, 'single' => 6,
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
    $name = 'tc-estimate-drift-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_id', 'tcase_name', 'suite_path', 'version',
        'versions_count', 'band', 'latest_estimate_min', 'prev_estimate_min',
        'delta_vs_prev_min', 'earlier_min_min', 'earlier_max_min', 'direction',
        'estimate_removed', 'modification_ts',
    );
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fwrite($out, implode(';', array_map('tedCsvCell', $cols)) . "\r\n");
    foreach ($rows as $r) {
        $line = array(
            intval($r['tcase_id']), $r['external_full'], $r['tcase_name'], $r['suite_path'],
            intval($r['version']), intval($r['versions_count']), $r['band'],
            $r['latest_estimate'] !== null ? floatval($r['latest_estimate']) : '',
            $r['prev_estimate'] !== null ? floatval($r['prev_estimate']) : '',
            $r['delta_vs_prev'] !== null ? floatval($r['delta_vs_prev']) : '',
            $r['earlier_min'] !== null ? floatval($r['earlier_min']) : '',
            $r['earlier_max'] !== null ? floatval($r['earlier_max']) : '',
            $r['direction'],
            $r['estimate_removed'] ? 1 : 0,
            $r['modification_ts'],
        );
        fwrite($out, implode(';', array_map('tedCsvCell', $line)) . "\r\n");
    }
    fclose($out);
    exit;
}

tedOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filtersPayload,
    'filter' => $filterPayload,
    'summary' => $summary,
    'rows' => $rows,
));
