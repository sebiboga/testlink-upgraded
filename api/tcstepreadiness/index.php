<?php
/**
 * Test Case Step Readiness report - BFF (Refs #2197).
 *
 * Net-new read-only project report (gui/templates/testcases/tcStepReadiness.html).
 * Neither 1.9.20 nor 2.0.1 surfaced the step-level completeness of an entire
 * specification at once: an author could leave expected results blank, skip a
 * step number or save a case with no active steps and nothing flagged it.
 *
 * The unit is the TEST CASE of the addressed test project, profiled through its
 * LATEST design version (`tcversions`, highest version then highest id). Every
 * ACTIVE step (`nodes_hierarchy` node_type_id=9 joined to `tcsteps.active=1`) is
 * inspected for a non-blank action, a non-blank expected result, sequential
 * step numbering starting at 1, upload flags and execution type. The case's
 * `preconditions` are also evaluated.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *       -> context (project) + suite list + band catalogue
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S]
 *       -> summary KPIs + verdict + per-case rows
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C[&suite_id=S]
 *       -> one case + its active step list (and version history)
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&q=TEXT]
 *       -> guarded UTF-8 CSV of the (filtered) rows
 *
 * Scope semantics: the suite filter narrows the whole universe (KPIs, verdict,
 * suite catalogue and table); the band and search filters narrow ONLY the
 * returned table rows.
 *
 * Security: session authentication, the shared BFF same-origin guard and the
 * `mgt_view_tc` right on the ADDRESSED test project, checked BEFORE the project
 * is resolved (no existence oracle), denials logged at AUDIT.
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

function tsrOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tsrFail($httpCode, $code, $message = '')
{
    tsrOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tsrPositiveInt($raw)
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

function tsrDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tsrTrim($value)
{
    return trim((string)$value, " \t\n\r\0\x0B\xC2\xA0");
}

function tsrCsvCell($v)
{
    $s = (string)$v;
    if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
        $s = "'" . $s;
    }
    return '"' . str_replace('"', '""', $s) . '"';
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tsrFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tsrFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tsrFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tsrFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = tsrPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tsrPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tsrFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcstepreadiness: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tsrFail(403, 'no_right', 'mgt_view_tc right required');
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
    tsrFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tsrDecode($project['project_name']),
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
    "  WHERE t.depth < 32" .
    ") SELECT id, name, parent_id, node_type_id, depth FROM tree";

$suites = array();
$cases = array();
$treeRs = $db->get_recordset($treeSql);
if (is_array($treeRs)) {
    foreach ($treeRs as $r) {
        $id = intval($r['id']);
        if (intval($r['node_type_id']) === 2) {
            $suites[$id] = array('name' => tsrDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tsrDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePath = array();
$tsrWalk = function ($id) use (&$suitePath, &$suites) {
    if (isset($suitePath[$id])) {
        return $suitePath[$id];
    }
    $parts = array();
    $cur = $id;
    $guard = 0;
    while ($cur > 0 && isset($suites[$cur]) && $guard < 32) {
        $parts[] = $suites[$cur]['name'];
        $cur = intval($suites[$cur]['parent']);
        $guard++;
    }
    $suitePath[$id] = implode(' / ', array_reverse($parts));
    return $suitePath[$id];
};

$suiteList = array();
foreach ($suites as $id => $s) {
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $tsrWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$suiteId = tsrPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tsrFail(400, 'invalid_request', 'Unknown suite_id');
}

$bands = array('ready', 'partial', 'empty', 'no_steps');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'tsr.band.' . $b);
}
$bandFilter = strtolower(trim((string)($_GET['band'] ?? 'all')));
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    tsrFail(400, 'invalid_parameter', 'Unknown band');
}
$q = trim((string)($_GET['q'] ?? ''));
if (strlen($q) > 200) {
    tsrFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

if ($action === 'init') {
    tsrOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => array(
            'suites' => $suiteList,
            'bands' => $bandCatalogue,
        ),
        'filter' => array(
            'suite_id' => $suiteId,
            'band' => $bandFilter,
            'q' => $q,
        ),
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
$scopeIds = array_keys($scope);

$latest = array();
$versionsByCase = array();
if (count($scopeIds) > 0) {
    foreach (array_chunk($scopeIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.version, " .
            "       tv.tc_external_id, tv.summary, tv.preconditions, tv.importance, " .
            "       tv.active, tv.is_open, tv.creation_ts, tv.modification_ts " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $r) {
                $cid = intval($r['tcase_id']);
                $entry = array(
                    'tcversion_id' => intval($r['tcversion_id']),
                    'version' => intval($r['version']),
                    'external_id' => intval($r['tc_external_id']),
                    'summary' => tsrDecode($r['summary']),
                    'preconditions' => tsrDecode($r['preconditions']),
                    'importance' => intval($r['importance']),
                    'active' => intval($r['active']),
                    'is_open' => intval($r['is_open']),
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                );
                $versionsByCase[$cid][] = $entry;
                if (!isset($latest[$cid]) ||
                    $entry['version'] > $latest[$cid]['version'] ||
                    ($entry['version'] === $latest[$cid]['version'] &&
                     $entry['tcversion_id'] >= $latest[$cid]['tcversion_id'])) {
                    $latest[$cid] = $entry;
                }
            }
        }
    }
}

$latestVersionIds = array();
foreach ($latest as $m) {
    $latestVersionIds[] = intval($m['tcversion_id']);
}

$stepsByVersion = array();
$inactiveByVersion = array();
if (count($latestVersionIds) > 0) {
    foreach (array_chunk($latestVersionIds, 400) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $stepRs = $db->get_recordset(
            "SELECT n.parent_id AS tcversion_id, ts.id, ts.step_number, " .
            "       ts.actions, ts.expected_results, ts.active, " .
            "       ts.execution_type, ts.upload_on_execution_enabled, " .
            "       ts.upload_on_execution_mandatory " .
            "FROM {$tbl['nodes_hierarchy']} n " .
            "JOIN {$tbl['tcsteps']} ts ON ts.id = n.id " .
            "WHERE n.node_type_id = 9 AND n.parent_id IN (" . $in . ") " .
            "ORDER BY n.parent_id, ts.step_number, ts.id");
        if (is_array($stepRs)) {
            foreach ($stepRs as $r) {
                $vid = intval($r['tcversion_id']);
                if (intval($r['active']) !== 1) {
                    $inactiveByVersion[$vid] = intval($inactiveByVersion[$vid] ?? 0) + 1;
                    continue;
                }
                $stepsByVersion[$vid][] = array(
                    'id' => intval($r['id']),
                    'step_number' => intval($r['step_number']),
                    'actions' => tsrDecode($r['actions']),
                    'expected_results' => tsrDecode($r['expected_results']),
                    'execution_type' => intval($r['execution_type']),
                    'upload_enabled' => intval($r['upload_on_execution_enabled']) === 1,
                    'upload_mandatory' => intval($r['upload_on_execution_mandatory']) === 1,
                );
            }
        }
    }
}

function tsrNumberingOk($steps)
{
    $expected = 1;
    foreach ($steps as $s) {
        if (intval($s['step_number']) !== $expected) {
            return false;
        }
        $expected++;
    }
    return true;
}

$evaluate = function ($id) use ($cases, $latest, $stepsByVersion, $inactiveByVersion,
                                 $projectPrefix, $tsrWalk, $versionsByCase) {
    $m = $latest[$id] ?? null;
    $vid = $m ? intval($m['tcversion_id']) : 0;
    $steps = $vid > 0 ? ($stepsByVersion[$vid] ?? array()) : array();
    $n = count($steps);
    $withAction = 0;
    $withExpected = 0;
    $complete = 0;
    $mandatoryUploads = 0;
    foreach ($steps as $s) {
        $hasAction = tsrTrim($s['actions']) !== '';
        $hasExpected = tsrTrim($s['expected_results']) !== '';
        if ($hasAction) { $withAction++; }
        if ($hasExpected) { $withExpected++; }
        if ($hasAction && $hasExpected) { $complete++; }
        if ($s['upload_mandatory']) { $mandatoryUploads++; }
    }
    $numberingOk = tsrNumberingOk($steps);
    $expectedPct = $n > 0 ? round(100.0 * $withExpected / $n, 1) : 0.0;
    $completePct = $n > 0 ? round(100.0 * $complete / $n, 1) : 0.0;
    $preconditions = $m ? tsrTrim($m['preconditions']) : '';

    if ($n === 0) {
        $band = 'no_steps';
    } elseif ($withAction === 0) {
        $band = 'empty';
    } elseif ($complete < $n || !$numberingOk) {
        $band = 'partial';
    } else {
        $band = 'ready';
    }

    $ext = $m ? intval($m['external_id']) : 0;
    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $tsrWalk($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'tcversion_id' => $vid,
        'importance' => $m ? intval($m['importance']) : 0,
        'summary' => $m ? $m['summary'] : '',
        'preconditions' => $preconditions,
        'active' => $m ? intval($m['active']) : 0,
        'steps' => $n,
        'with_action' => $withAction,
        'with_expected' => $withExpected,
        'complete_steps' => $complete,
        'expected_pct' => $expectedPct,
        'complete_pct' => $completePct,
        'numbering_ok' => $numberingOk,
        'mandatory_uploads' => $mandatoryUploads,
        'inactive_steps' => $vid > 0 ? intval($inactiveByVersion[$vid] ?? 0) : 0,
        'with_preconditions' => $preconditions !== '',
        'band' => $band,
        'versions_count' => count($versionsByCase[$id] ?? array()),
        'modification_ts' => $m ? $m['modification_ts'] : '',
    );
};

$allCases = array();
foreach ($scope as $id => $c) {
    $allCases[] = $evaluate($id);
}

$countReady = 0;
$countPartial = 0;
$countEmpty = 0;
$countNoSteps = 0;
$totalSteps = 0;
$totalWithAction = 0;
$totalWithExpected = 0;
$totalComplete = 0;
$withPreconditions = 0;
$numberingIssues = 0;
$mandatoryUploads = 0;
$inactiveSteps = 0;
foreach ($allCases as $e) {
    if ($e['band'] === 'ready') { $countReady++; }
    elseif ($e['band'] === 'partial') { $countPartial++; }
    elseif ($e['band'] === 'empty') { $countEmpty++; }
    else { $countNoSteps++; }
    $totalSteps += $e['steps'];
    $totalWithAction += $e['with_action'];
    $totalWithExpected += $e['with_expected'];
    $totalComplete += $e['complete_steps'];
    if ($e['with_preconditions']) { $withPreconditions++; }
    if (!$e['numbering_ok'] && $e['steps'] > 0) { $numberingIssues++; }
    $mandatoryUploads += $e['mandatory_uploads'];
    $inactiveSteps += $e['inactive_steps'];
}
$totalCases = count($allCases);
$readyRate = $totalCases > 0 ? round(100.0 * $countReady / $totalCases, 1) : 0.0;
$expectedCoverage = $totalSteps > 0 ? round(100.0 * $totalWithExpected / $totalSteps, 1) : 0.0;
$actionCoverage = $totalSteps > 0 ? round(100.0 * $totalWithAction / $totalSteps, 1) : 0.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($countReady === 0) {
    $verdict = 'empty';
} elseif ($readyRate < 50.0) {
    $verdict = 'at_risk';
} elseif ($readyRate < 80.0 || $numberingIssues > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'healthy';
}

$summary = array(
    'cases' => $totalCases,
    'ready' => $countReady,
    'partial' => $countPartial,
    'empty' => $countEmpty,
    'no_steps' => $countNoSteps,
    'ready_rate' => $readyRate,
    'steps' => $totalSteps,
    'steps_with_action' => $totalWithAction,
    'steps_with_expected' => $totalWithExpected,
    'complete_steps' => $totalComplete,
    'action_coverage' => $actionCoverage,
    'expected_coverage' => $expectedCoverage,
    'with_preconditions' => $withPreconditions,
    'numbering_issues' => $numberingIssues,
    'mandatory_uploads' => $mandatoryUploads,
    'inactive_steps' => $inactiveSteps,
    'verdict' => $verdict,
);

$rows = array();
foreach ($allCases as $e) {
    if ($bandFilter !== 'all' && $e['band'] !== $bandFilter) {
        continue;
    }
    if ($q !== '') {
        $hay = function_exists('mb_strtolower')
            ? mb_strtolower($e['tcase_name'] . ' ' . $e['external_full'] . ' ' .
                            $e['suite_path'] . ' ' . $e['summary'], 'UTF-8')
            : strtolower($e['tcase_name'] . ' ' . $e['external_full'] . ' ' .
                         $e['suite_path'] . ' ' . $e['summary']);
        if (strpos($hay, $qLower) === false) {
            continue;
        }
    }
    $rows[] = $e;
}
usort($rows, function ($a, $b) {
    $rank = array('no_steps' => 0, 'empty' => 1, 'partial' => 2, 'ready' => 3);
    $ra = $rank[$a['band']] ?? 9;
    $rb = $rank[$b['band']] ?? 9;
    if ($ra !== $rb) {
        return $ra - $rb;
    }
    return strcasecmp($a['suite_path'] . '/' . $a['tcase_name'],
                      $b['suite_path'] . '/' . $b['tcase_name']);
});

if ($action === 'detail') {
    $tcaseId = tsrPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tsrFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($scope[$tcaseId])) {
        tsrFail(404, 'tcase_not_found', 'Test case not found in this scope');
    }
    $entry = $evaluate($tcaseId);
    $vid = intval($entry['tcversion_id']);
    $stepList = $vid > 0 ? ($stepsByVersion[$vid] ?? array()) : array();
    $versionList = array();
    foreach ($versionsByCase[$tcaseId] ?? array() as $v) {
        $versionList[] = array(
            'version' => $v['version'],
            'tcversion_id' => $v['tcversion_id'],
            'active' => $v['active'],
            'is_open' => $v['is_open'],
            'creation_ts' => $v['creation_ts'],
            'modification_ts' => $v['modification_ts'],
            'is_latest' => $v['tcversion_id'] === $vid,
        );
    }
    usort($versionList, function ($x, $y) {
        return $y['version'] - $x['version'];
    });
    tsrOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $entry,
        'steps' => $stepList,
        'versions' => $versionList,
    ));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'tc-step-readiness-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_id', 'tcase_name', 'suite_path', 'version',
        'band', 'steps', 'with_action', 'with_expected', 'complete_steps',
        'expected_pct', 'complete_pct', 'numbering_ok', 'with_preconditions',
        'mandatory_uploads', 'inactive_steps', 'modification_ts',
    );
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fwrite($out, implode(';', array_map('tsrCsvCell', $cols)) . "\r\n");
    foreach ($rows as $r) {
        $line = array(
            $r['tcase_id'],
            $r['external_full'],
            $r['tcase_name'],
            $r['suite_path'],
            $r['version'],
            $r['band'],
            $r['steps'],
            $r['with_action'],
            $r['with_expected'],
            $r['complete_steps'],
            $r['expected_pct'],
            $r['complete_pct'],
            $r['numbering_ok'] ? '1' : '0',
            $r['with_preconditions'] ? '1' : '0',
            $r['mandatory_uploads'],
            $r['inactive_steps'],
            $r['modification_ts'],
        );
        fwrite($out, implode(';', array_map('tsrCsvCell', $line)) . "\r\n");
    }
    fclose($out);
    exit;
}

tsrOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => array(
        'suites' => $suiteList,
        'bands' => $bandCatalogue,
    ),
    'filter' => array(
        'suite_id' => $suiteId,
        'band' => $bandFilter,
        'q' => $q,
    ),
    'summary' => $summary,
    'rows' => $rows,
));
