<?php
/**
 * Test Case Step Text Drift report - BFF (Refs #2216).
 *
 * Net-new read-only project report (gui/templates/testcases/tcStepTextDrift.html).
 * Compares the LATEST design version's active step actions + expected results
 * against the union of all earlier design versions' step texts of every test
 * case of the addressed project, exposing lost step text, reworded steps,
 * newly introduced step text and stable specifications.
 *
 * Actions (missing/empty action defaults to init)
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&field=F][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C[&field=F]
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&field=F][&q=TEXT]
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

function tssdOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    if (($GLOBALS['tssdMethod'] ?? 'GET') !== 'HEAD') {
        echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

function tssdFail($httpCode, $code, $message = '')
{
    tssdOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tssdPositiveInt($raw)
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

function tssdDecode($value)
{
    $out = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $out);
    return $clean !== false ? $clean : $out;
}

function tssdTrim($value)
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

function tssdCsvCell($v)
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

function tssdNormalise($value)
{
    $s = tssdDecode(strip_tags((string)$value));
    $s = str_replace("\xC2\xA0", ' ', $s);
    $s = preg_replace('/\s+/u', ' ', $s);
    return tssdTrim($s);
}

function tssdTokens($text)
{
    if ($text === '') {
        return array();
    }
    $lower = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    preg_match_all('/[\p{L}\p{N}]+/u', $lower, $m);
    $out = array();
    foreach ((array)($m[0] ?? array()) as $tok) {
        if ($tok !== '') {
            $out[$tok] = true;
        }
    }
    return $out;
}

function tssdLoadVersions($db, $tbl, $caseIds, $field)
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

    $allVersionIds = array();
    $versionMeta = array();
    foreach (array_chunk(array_values($ids), 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.version, " .
            "       tv.tc_external_id, tv.summary, tv.active, tv.creation_ts, tv.modification_ts " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $r) {
                $vid = intval($r['tcversion_id']);
                $cid = intval($r['tcase_id']);
                $versionMeta[$vid] = array(
                    'tcversion_id' => $vid,
                    'tcase_id' => $cid,
                    'version' => intval($r['version']),
                    'external_id' => intval($r['tc_external_id']),
                    'summary' => tssdDecode($r['summary']),
                    'active' => intval($r['active']),
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                );
                $allVersionIds[$vid] = $vid;
            }
        }
    }
    if (count($allVersionIds) === 0) {
        return $versionsByCase;
    }

    $stepsByVersion = array();
    foreach (array_chunk(array_values($allVersionIds), 400) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $stepRs = $db->get_recordset(
            "SELECT sn.id AS step_id, sn.parent_id AS tcversion_id, " .
            "       st.step_number, st.actions, st.expected_results, st.active " .
            "FROM {$tbl['nodes_hierarchy']} sn " .
            "JOIN {$tbl['tcsteps']} st ON st.id = sn.id " .
            "WHERE sn.node_type_id = 9 AND st.active = 1 AND sn.parent_id IN (" . $in . ") " .
            "ORDER BY sn.parent_id, st.step_number, sn.id");
        if (is_array($stepRs)) {
            foreach ($stepRs as $r) {
                $vid = intval($r['tcversion_id']);
                $stepsByVersion[$vid][] = array(
                    'step_number' => intval($r['step_number']),
                    'actions' => tssdNormalise($r['actions']),
                    'expected_results' => tssdNormalise($r['expected_results']),
                );
            }
        }
    }

    foreach ($versionMeta as $vid => $v) {
        $steps = isset($stepsByVersion[$vid]) ? $stepsByVersion[$vid] : array();
        $actionParts = array();
        $expectedParts = array();
        foreach ($steps as $st) {
            if ($st['actions'] !== '') {
                $actionParts[] = $st['actions'];
            }
            if ($st['expected_results'] !== '') {
                $expectedParts[] = $st['expected_results'];
            }
        }
        $actionsText = implode(' ', $actionParts);
        $expectedText = implode(' ', $expectedParts);
        if ($field === 'actions') {
            $compareText = $actionsText;
        } elseif ($field === 'expected') {
            $compareText = $expectedText;
        } else {
            $compareText = trim($actionsText . ' ' . $expectedText);
        }
        $v['step_count'] = count($steps);
        $v['actions_text'] = $actionsText;
        $v['expected_text'] = $expectedText;
        $v['compare_text'] = $compareText;
        $v['tokens'] = tssdTokens($compareText);
        $v['token_count'] = count($v['tokens']);
        $v['signature'] = implode('|', array_keys($v['tokens']));
        $versionsByCase[$v['tcase_id']][] = $v;
    }
    return $versionsByCase;
}

function tssdEvaluateCase($id, $cases, $versionsByCase, $projectPrefix, $suitePathFn)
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
    $earlierTokens = array();
    $earlierSignatures = array();
    for ($i = $nVersions - 1; $i >= 0; $i--) {
        $v = $versionList[$i];
        $isLatest = ($i === $nVersions - 1);
        if (!$isLatest) {
            foreach ($v['tokens'] as $tok => $_) {
                $earlierTokens[$tok] = true;
            }
            $earlierSignatures[$v['signature']] = true;
        }
        $versionRows[] = array(
            'tcversion_id' => $v['tcversion_id'],
            'version' => $v['version'],
            'step_count' => $v['step_count'],
            'actions_text' => $v['actions_text'],
            'expected_text' => $v['expected_text'],
            'token_count' => $v['token_count'],
            'signature' => $v['signature'],
            'is_latest' => $isLatest,
            'changed_from_prev' => ($i > 0 && $versionList[$i]['signature'] !== $versionList[$i - 1]['signature']),
            'creation_ts' => $v['creation_ts'],
            'modification_ts' => $v['modification_ts'],
        );
    }

    $latestTokens = $m ? $m['tokens'] : array();
    $prevTokens = $prev ? $prev['tokens'] : array();
    $earlierCount = count($earlierTokens);
    $latestCount = count($latestTokens);
    $shared = $earlierCount > 0 ? count(array_intersect_key($latestTokens, $earlierTokens)) : 0;
    $lostCount = $earlierCount - $shared;
    $addedCount = $latestCount - $shared;
    $retention = $earlierCount > 0 ? round(100.0 * $shared / $earlierCount, 1) : ($latestCount > 0 ? 100.0 : 0.0);
    $retentionPrev = count($prevTokens) > 0
        ? round(100.0 * count(array_intersect_key($latestTokens, $prevTokens)) / count($prevTokens), 1)
        : ($latestCount > 0 ? 100.0 : 0.0);

    if ($nVersions <= 1) {
        $band = 'single';
    } elseif ($earlierCount === 0 && $latestCount === 0) {
        $band = 'no_steps';
    } elseif ($earlierCount > 0 && $latestCount === 0) {
        $band = 'lost_all';
    } elseif ($earlierCount === 0) {
        $band = 'added';
    } elseif ($shared === 0) {
        $band = 'lost_all';
    } elseif ($retention < 70.0 || $lostCount > 0 && $addedCount === 0) {
        $band = 'lost_some';
    } elseif ($addedCount === 0 && $lostCount === 0 && isset($earlierSignatures[$m['signature']])) {
        $band = 'stable';
    } elseif ($addedCount > 0 && $lostCount === 0) {
        $band = 'added';
    } else {
        $band = 'changed';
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
        'versions_count' => $nVersions,
        'step_count' => $m ? intval($m['step_count']) : 0,
        'prev_step_count' => $prev ? intval($prev['step_count']) : 0,
        'token_count' => $latestCount,
        'earlier_token_count' => $earlierCount,
        'lost_tokens' => $lostCount,
        'added_tokens' => $addedCount,
        'retention_pct' => $retention,
        'retention_prev_pct' => $retentionPrev,
        'modification_ts' => $m ? $m['modification_ts'] : '',
        'band' => $band,
        'versions' => $versionRows,
    );
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$GLOBALS['tssdMethod'] = $method;
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tssdFail(405, 'method_not_allowed', 'Method not allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tssdFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tssdFail(401, 'not_authenticated', 'User not found');
}

if (is_array($_GET['action'] ?? null)) {
    tssdFail(400, 'invalid_parameter', 'Invalid action');
}
$action = strtolower(tssdTrim($_GET['action'] ?? 'init'));
if ($action === '') {
    $action = 'init';
}
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tssdFail(400, 'invalid_request', 'Unknown action');
}

if (isset($_GET['tproject_id']) && trim((string)$_GET['tproject_id']) !== '') {
    $tprojectId = tssdPositiveInt($_GET['tproject_id']);
} else {
    $tprojectId = tssdPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tssdFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcsteptextdrift: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tssdFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions', 'tcsteps',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    if (intval($user->globalRoleID) !== TL_ROLES_ADMIN) {
        tLog('BFF tcsteptextdrift: user ' . intval($userId) .
             ' denied on missing tproject ' . $tprojectId, 'AUDIT');
        tssdFail(403, 'no_right', 'mgt_view_tc right required');
    }
    tssdFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tssdDecode($project['project_name']),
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
            $suites[$id] = array('name' => tssdDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tssdDecode($r['name']), 'suite' => intval($r['parent_id']));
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

$bands = array('lost_all', 'lost_some', 'changed', 'added', 'stable', 'single', 'no_steps');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'tssd.band.' . $b);
}
$fields = array('both', 'actions', 'expected');
$fieldCatalogue = array();
foreach ($fields as $f) {
    $fieldCatalogue[] = array('key' => $f, 'label_key' => 'tssd.field.' . $f);
}
$filtersPayload = array(
    'suites' => $suiteList,
    'bands' => $bandCatalogue,
    'fields' => $fieldCatalogue,
);

$fieldFilter = strtolower(tssdTrim($_GET['field'] ?? 'both'));
if ($fieldFilter === '') {
    $fieldFilter = 'both';
}
if (!in_array($fieldFilter, $fields, true)) {
    tssdFail(400, 'invalid_parameter', 'Unknown field');
}

if ($action === 'detail') {
    $tcaseId = tssdPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tssdFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($cases[$tcaseId])) {
        tssdFail(404, 'tcase_not_found', 'Test case not found in this project');
    }
    $versionsByCase = tssdLoadVersions($db, $tbl, array($tcaseId), $fieldFilter);
    $full = tssdEvaluateCase($tcaseId, $cases, $versionsByCase, $projectPrefix, $suitePathFn);
    tssdOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filter' => array('field' => $fieldFilter),
        'case' => $full,
    ));
}

$suiteId = tssdPositiveInt($_GET['suite_id'] ?? null);
if (isset($_GET['suite_id']) && !is_array($_GET['suite_id']) &&
    trim((string)$_GET['suite_id']) !== '' && trim((string)$_GET['suite_id']) !== '0' &&
    $suiteId === 0) {
    tssdFail(400, 'invalid_parameter', 'Invalid suite_id');
}
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tssdFail(400, 'invalid_parameter', 'Unknown suite_id');
}

$bandFilter = strtolower(tssdTrim($_GET['band'] ?? 'all'));
if ($bandFilter === '') {
    $bandFilter = 'all';
}
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    tssdFail(400, 'invalid_parameter', 'Unknown band');
}

$q = tssdTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    tssdFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

$filterPayload = array(
    'suite_id' => $suiteId,
    'band' => $bandFilter,
    'field' => $fieldFilter,
    'q' => $q,
);

if ($action === 'init') {
    tssdOut(array(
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

$versionsByCase = tssdLoadVersions($db, $tbl, array_keys($scope), $fieldFilter);
$allCases = array();
foreach ($scope as $id => $c) {
    $allCases[] = tssdEvaluateCase($id, $cases, $versionsByCase, $projectPrefix, $suitePathFn);
}

$bandCounts = array();
foreach ($bands as $b) {
    $bandCounts[$b] = 0;
}
$totalVersions = 0;
$totalSteps = 0;
$totalLost = 0;
$totalAdded = 0;
$retentionSum = 0.0;
foreach ($allCases as $e) {
    $bandCounts[$e['band']]++;
    $totalVersions += $e['versions_count'];
    $totalSteps += $e['step_count'];
    $totalLost += $e['lost_tokens'];
    $totalAdded += $e['added_tokens'];
    $retentionSum += $e['retention_pct'];
}

$totalCases = count($allCases);
$driftCases = $totalCases - $bandCounts['stable'] - $bandCounts['single'] - $bandCounts['no_steps'];
$driftRate = $totalCases > 0 ? round(100.0 * $driftCases / $totalCases, 1) : 0.0;
$avgRetention = $totalCases > 0 ? round($retentionSum / $totalCases, 1) : 0.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($bandCounts['lost_all'] > 0) {
    $verdict = 'lost';
} elseif ($bandCounts['lost_some'] > 0 || $bandCounts['changed'] > 0) {
    $verdict = 'drift';
} elseif ($bandCounts['added'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'stable';
}

$summary = array(
    'cases' => $totalCases,
    'versions' => $totalVersions,
    'steps_latest' => $totalSteps,
    'lost_all' => $bandCounts['lost_all'],
    'lost_some' => $bandCounts['lost_some'],
    'changed' => $bandCounts['changed'],
    'added' => $bandCounts['added'],
    'stable' => $bandCounts['stable'],
    'single' => $bandCounts['single'],
    'no_steps' => $bandCounts['no_steps'],
    'drift_cases' => $driftCases,
    'drift_rate' => $driftRate,
    'avg_retention' => $avgRetention,
    'lost_tokens' => $totalLost,
    'added_tokens' => $totalAdded,
    'filtered_cases' => 0,
    'verdict' => $verdict,
);

$rows = array();
foreach ($allCases as $e) {
    if ($bandFilter !== 'all' && $e['band'] !== $bandFilter) {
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
    'lost_all' => 0, 'lost_some' => 1, 'changed' => 2, 'added' => 3,
    'no_steps' => 4, 'stable' => 5, 'single' => 6,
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
    $name = 'tc-step-text-drift-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_full', 'tcase_name', 'suite_path', 'version',
        'versions_count', 'band', 'field', 'step_count', 'prev_step_count',
        'retention_pct', 'lost_tokens', 'added_tokens', 'modification_ts',
    );
    if ($method !== 'HEAD') {
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fwrite($out, implode(';', array_map('tssdCsvCell', $cols)) . "\r\n");
        foreach ($rows as $r) {
            $line = array(
                intval($r['tcase_id']), $r['external_full'], $r['tcase_name'], $r['suite_path'],
                intval($r['version']), intval($r['versions_count']), $r['band'], $fieldFilter,
                intval($r['step_count']), intval($r['prev_step_count']),
                $r['retention_pct'], intval($r['lost_tokens']), intval($r['added_tokens']),
                $r['modification_ts'],
            );
            fwrite($out, implode(';', array_map('tssdCsvCell', $line)) . "\r\n");
        }
        fclose($out);
    }
    exit;
}

tssdOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filtersPayload,
    'filter' => $filterPayload,
    'summary' => $summary,
    'rows' => $rows,
));
