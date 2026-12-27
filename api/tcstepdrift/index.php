<?php
/**
 * Test Case Step Continuity Drift report - BFF (Refs #2203).
 *
 * Net-new read-only project report (gui/templates/testcases/tcStepDrift.html).
 * For EVERY design version of every test case of the addressed project it
 * reconstructs the active step set from tcsteps and compares the latest design
 * version with the union of all earlier versions, exposing lost steps,
 * dropped/changed expected results and growing step sets.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C[&suite_id=S]
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&q=TEXT]
 *
 * Security: session auth + same-origin guard + `mgt_view_tc` on the ADDRESSED
 * project checked BEFORE project resolution (no existence oracle), AUDIT denials.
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

function tsdOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tsdFail($httpCode, $code, $message = '')
{
    tsdOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tsdPositiveInt($raw)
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

function tsdDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tsdTrim($value)
{
    $s = (string)$value;
    if (function_exists('mb_scrub') && function_exists('mb_check_encoding') &&
        !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_scrub($s, 'UTF-8');
    }
    $t = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $s);
    return is_string($t) ? $t : $s;
}

function tsdSignature($action, $expected)
{
    $norm = function ($v) {
        $s = mb_strtolower(tsdTrim(tsdDecode($v)), 'UTF-8');
        $s = preg_replace('/\s+/u', ' ', $s);
        return is_string($s) ? $s : '';
    };
    return $norm($action) . "\x1f" . $norm($expected);
}

function tsdCsvCell($v)
{
    $s = (string)$v;
    if ($s !== '' && preg_match('/^[\s\x{00A0}]*[=+\-@\t\r]/u', $s)) {
        $s = "'" . $s;
    }
    return '"' . str_replace('"', '""', $s) . '"';
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tsdFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tsdFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tsdFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tsdFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = tsdPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tsdPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tsdFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcstepdrift: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tsdFail(403, 'no_right', 'mgt_view_tc right required');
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
    tsdFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];

$suiteId = tsdPositiveInt($_GET['suite_id'] ?? null);
$band = strtolower(trim((string)($_GET['band'] ?? '')));
$validBands = array('lost_all', 'lost_some', 'expected_drift', 'added',
                    'stable', 'single', 'no_steps');
if ($band !== '' && !in_array($band, $validBands, true)) {
    $band = '';
}
$q = tsdDecode(tsdTrim($_GET['q'] ?? ''));

$treeRs = $db->get_recordset(
    "WITH RECURSIVE tree(id, name, parent_id, node_type_id, depth) AS ( " .
    "  SELECT n.id, n.name, n.parent_id, n.node_type_id, 1 " .
    "  FROM {$tbl['nodes_hierarchy']} n " .
    "  WHERE n.id = " . intval($tprojectId) . " AND n.node_type_id = 1 " .
    "  UNION ALL " .
    "  SELECT c.id, c.name, c.parent_id, c.node_type_id, t.depth + 1 " .
    "  FROM {$tbl['nodes_hierarchy']} c " .
    "  JOIN tree t ON c.parent_id = t.id " .
    "  WHERE t.depth < 32 AND c.node_type_id IN (2, 3) " .
    ") SELECT id, name, parent_id, node_type_id, depth FROM tree " .
    "ORDER BY depth, id");

$cases = array();
$suites = array();
$byId = array();
if (is_array($treeRs)) {
    foreach ($treeRs as $node) {
        $byId[intval($node['id'])] = $node;
        if (intval($node['node_type_id']) === 2) {
            $suites[] = $node;
        } elseif (intval($node['node_type_id']) === 3) {
            $cases[] = $node;
        }
    }
}

$suitePaths = array();
$pathOf = function ($id) use (&$pathOf, &$byId, &$suitePaths) {
    $id = intval($id);
    if (isset($suitePaths[$id])) {
        return $suitePaths[$id];
    }
    $parts = array();
    $seen = array();
    $cur = $id;
    while ($cur > 0 && !isset($seen[$cur]) && isset($byId[$cur])) {
        $seen[$cur] = true;
        $parts[] = tsdDecode(tsdTrim($byId[$cur]['name']));
        $cur = intval($byId[$cur]['parent_id']);
    }
    $parts = array_reverse($parts);
    $full = implode(' / ', $parts);
    $suitePaths[$id] = $full;
    return $full;
};

$suiteOptions = array();
foreach ($suites as $s) {
    $sid = intval($s['id']);
    $suiteOptions[] = array(
        'id' => $sid,
        'name' => tsdDecode(tsdTrim($s['name'])),
        'path' => $pathOf($sid),
        'parent_id' => intval($s['parent_id']),
        'depth' => intval($s['depth']),
    );
}

if ($suiteId > 0) {
    $inScope = (isset($byId[$suiteId]) && intval($byId[$suiteId]['node_type_id']) === 2);
    if (!$inScope) {
        tsdFail(404, 'suite_not_found', 'Test suite not found in project');
    }
    $cases = array_values(array_filter($cases, function ($c) use ($suiteId) {
        $cur = intval($c['parent_id']);
        $seen = array();
        while ($cur > 0 && !isset($seen[$cur])) {
            if ($cur === $suiteId) {
                return true;
            }
            $seen[$cur] = true;
            $cur = isset($byId[$cur]) ? intval($byId[$cur]['parent_id']) : 0;
        }
        return false;
    }));
}

$caseIds = array();
foreach ($cases as $c) {
    $caseIds[] = intval($c['id']);
}

$versionsByCase = array();
$versionIds = array();
if (count($caseIds) > 0) {
    foreach (array_chunk($caseIds, 400) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $rs = $db->get_recordset(
            "SELECT v.id AS version_node_id, v.parent_id AS tcase_id, " .
            "       v.name AS version_name, v.node_order, " .
            "       tv.id AS tcversion_id, tv.version, tv.status, tv.active, " .
            "       tv.is_open, tv.summary, tv.preconditions, " .
            "       tv.creation_ts, tv.modification_ts, tv.author_id, tv.updater_id " .
            "FROM {$tbl['nodes_hierarchy']} v " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = v.id " .
            "WHERE v.parent_id IN ({$in}) AND v.node_type_id = 4 " .
            "ORDER BY v.parent_id, tv.version, tv.id");
        if (is_array($rs)) {
            foreach ($rs as $v) {
                $tc = intval($v['tcase_id']);
                $versionsByCase[$tc][] = $v;
                $versionIds[] = intval($v['version_node_id']);
            }
        }
    }
}

$stepsByVersion = array();
if (count($versionIds) > 0) {
    foreach (array_chunk($versionIds, 400) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $rs = $db->get_recordset(
            "SELECT s.id, s.step_number, s.actions, s.expected_results, " .
            "       s.active, s.execution_type, s.upload_on_execution_enabled, " .
            "       s.upload_on_execution_mandatory, n.parent_id AS version_node_id " .
            "FROM {$tbl['tcsteps']} s " .
            "JOIN {$tbl['nodes_hierarchy']} n ON n.id = s.id " .
            "WHERE n.parent_id IN ({$in}) AND n.node_type_id = 9 " .
            "ORDER BY n.parent_id, s.step_number, s.id");
        if (is_array($rs)) {
            foreach ($rs as $st) {
                $stepsByVersion[intval($st['version_node_id'])][] = $st;
            }
        }
    }
}

$rows = array();
$versionHistory = array();
$kpiCounts = array_fill_keys($validBands, 0);
$kpi = array(
    'cases' => 0,
    'design_versions' => 0,
    'latest_active_steps' => 0,
    'older_max_steps' => 0,
    'lost_steps_total' => 0,
    'dropped_signatures_total' => 0,
    'added_steps_total' => 0,
    'changed_expected_total' => 0,
    'cases_with_steps' => 0,
);
$verdict = 'no_data';

foreach ($cases as $c) {
    $tc = intval($c['id']);
    $vers = isset($versionsByCase[$tc]) ? $versionsByCase[$tc] : array();
    if (count($vers) === 0) {
        continue;
    }
    usort($vers, function ($a, $b) {
        $va = intval($a['version']);
        $vb = intval($b['version']);
        if ($va !== $vb) {
            return $vb - $va;
        }
        return intval($b['tcversion_id']) - intval($a['tcversion_id']);
    });
    $latest = $vers[0];
    $older = array_slice($vers, 1);

    $vHistory = array();
    foreach ($vers as $v) {
        $vn = intval($v['version_node_id']);
        $allSteps = isset($stepsByVersion[$vn]) ? $stepsByVersion[$vn] : array();
        $activeSteps = array_values(array_filter($allSteps, function ($s) {
            return intval($s['active']) === 1;
        }));
        $stepList = array();
        foreach ($allSteps as $s) {
            $stepList[] = array(
                'id' => intval($s['id']),
                'step_number' => intval($s['step_number']),
                'actions' => tsdDecode(tsdTrim($s['actions'])),
                'expected_results' => tsdDecode(tsdTrim($s['expected_results'])),
                'active' => intval($s['active']) === 1,
                'execution_type' => intval($s['execution_type']),
            );
        }
        $vHistory[] = array(
            'version' => intval($v['version']),
            'version_id' => intval($v['tcversion_id']),
            'active' => intval($v['active']) === 1,
            'is_open' => intval($v['is_open']) === 1,
            'creation_ts' => (string)$v['creation_ts'],
            'modification_ts' => (string)$v['modification_ts'],
            'summary' => tsdDecode(tsdTrim($v['summary'])),
            'step_count' => count($activeSteps),
            'all_step_count' => count($allSteps),
            'steps' => $stepList,
        );
    }
    $versionHistory[$tc] = $vHistory;

    $latestActive = array_values(array_filter(
        isset($stepsByVersion[intval($latest['version_node_id'])]) ?
            $stepsByVersion[intval($latest['version_node_id'])] : array(),
        function ($s) {
            return intval($s['active']) === 1;
        }));
    $latestCount = count($latestActive);
    $latestSigs = array();
    $latestActionToExpected = array();
    foreach ($latestActive as $s) {
        $a = tsdTrim(tsdDecode($s['actions']));
        $e = tsdTrim(tsdDecode($s['expected_results']));
        $sig = tsdSignature($s['actions'], $s['expected_results']);
        $latestSigs[$sig] = true;
        $key = mb_strtolower(preg_replace('/\s+/u', ' ', $a), 'UTF-8');
        if (!isset($latestActionToExpected[$key]) || $e !== '') {
            $latestActionToExpected[$key] = $e;
        }
    }

    $olderSigs = array();
    $olderMaxSteps = 0;
    $changedExpected = 0;
    foreach ($older as $v) {
        $vn = intval($v['version_node_id']);
        $oSteps = array_values(array_filter(
            isset($stepsByVersion[$vn]) ? $stepsByVersion[$vn] : array(),
            function ($s) {
                return intval($s['active']) === 1;
            }));
        $olderMaxSteps = max($olderMaxSteps, count($oSteps));
        foreach ($oSteps as $s) {
            $sig = tsdSignature($s['actions'], $s['expected_results']);
            $olderSigs[$sig] = true;
            $a = mb_strtolower(preg_replace('/\s+/u', ' ',
                tsdTrim(tsdDecode($s['actions']))), 'UTF-8');
            if ($a !== '' && array_key_exists($a, $latestActionToExpected)) {
                $oldExpected = tsdTrim(tsdDecode($s['expected_results']));
                if ($oldExpected !== '' && $latestActionToExpected[$a] !== $oldExpected) {
                    $changedExpected++;
                }
            }
        }
    }

    $droppedSigs = count(array_diff(array_keys($olderSigs), array_keys($latestSigs)));
    $newSigs = count(array_diff(array_keys($latestSigs), array_keys($olderSigs)));
    $lostSteps = max(0, $olderMaxSteps - $latestCount);
    $addedSteps = max(0, $latestCount - $olderMaxSteps);

    if (count($older) === 0) {
        $rowBand = $latestCount === 0 ? 'no_steps' : 'single';
    } elseif ($latestCount === 0 && $olderMaxSteps > 0) {
        $rowBand = 'lost_all';
    } elseif ($lostSteps > 0) {
        $rowBand = 'lost_some';
    } elseif ($changedExpected > 0) {
        $rowBand = 'expected_drift';
    } elseif ($droppedSigs > 0) {
        $rowBand = 'lost_some';
    } elseif ($addedSteps > 0 || $newSigs > 0) {
        $rowBand = 'added';
    } else {
        $rowBand = 'stable';
    }

    $kpiCounts[$rowBand]++;
    $kpi['cases']++;
    $kpi['design_versions'] += count($vers);
    $kpi['latest_active_steps'] += $latestCount;
    $kpi['older_max_steps'] += $olderMaxSteps;
    $kpi['lost_steps_total'] += $lostSteps;
    $kpi['dropped_signatures_total'] += $droppedSigs;
    $kpi['added_steps_total'] += $addedSteps;
    $kpi['changed_expected_total'] += $changedExpected;
    if ($latestCount > 0) {
        $kpi['cases_with_steps']++;
    }

    $rows[] = array(
        'tcase_id' => $tc,
        'name' => tsdDecode(tsdTrim($c['name'])),
        'external_id' => intval($latest['tc_external_id'] ?? 0),
        'suite_path' => $pathOf(intval($c['parent_id'])),
        'suite_id' => intval($c['parent_id']),
        'version_count' => count($vers),
        'latest_version' => intval($latest['version']),
        'latest_version_id' => intval($latest['tcversion_id']),
        'latest_steps' => $latestCount,
        'older_max_steps' => $olderMaxSteps,
        'lost_steps' => $lostSteps,
        'dropped_signatures' => $droppedSigs,
        'added_steps' => $addedSteps,
        'changed_expected' => $changedExpected,
        'band' => $rowBand,
        'modification_ts' => (string)$latest['modification_ts'],
    );
}

if ($kpi['cases'] === 0) {
    $verdict = 'no_data';
} elseif ($kpiCounts['lost_all'] > 0 || $kpiCounts['lost_some'] > 0) {
    $verdict = 'at_risk';
} elseif ($kpiCounts['expected_drift'] > 0) {
    $verdict = 'watch';
} elseif ($kpiCounts['added'] > 0) {
    $verdict = 'growing';
} else {
    $verdict = 'stable';
}

if ($q !== '') {
    $needle = mb_strtolower($q, 'UTF-8');
    $rows = array_values(array_filter($rows, function ($r) use ($needle) {
        return mb_strpos(mb_strtolower($r['name'], 'UTF-8'), $needle, 0, 'UTF-8') !== false
            || mb_strpos(mb_strtolower($r['suite_path'], 'UTF-8'), $needle, 0, 'UTF-8') !== false
            || mb_strpos((string)$r['external_id'], $needle, 0, 'UTF-8') !== false;
    }));
}
if ($band !== '') {
    $rows = array_values(array_filter($rows, function ($r) use ($band) {
        return $r['band'] === $band;
    }));
}

$base = array(
    'status' => 'ok',
    'tproject_id' => $tprojectId,
    'project_name' => tsdDecode(tsdTrim($project['project_name'])),
    'prefix' => (string)$project['prefix'],
    'suite_id' => $suiteId,
    'band' => $band,
    'q' => $q,
    'bands' => $validBands,
);

if ($action === 'init') {
    tsdOut($base + array(
        'suites' => $suiteOptions,
        'kpi_keys' => array_keys($kpi),
        'band_keys' => $validBands,
        'verdicts' => array('no_data', 'at_risk', 'watch', 'growing', 'stable'),
    ));
}

if ($action === 'report') {
    tsdOut($base + array(
        'suites' => $suiteOptions,
        'kpi' => $kpi,
        'band_counts' => $kpiCounts,
        'verdict' => $verdict,
        'rows' => $rows,
        'total' => count($rows),
    ));
}

if ($action === 'detail') {
    $tcaseId = tsdPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tsdFail(400, 'invalid_request', 'Missing or invalid tcase_id');
    }
    if (!isset($versionHistory[$tcaseId])) {
        tsdFail(404, 'tcase_not_found', 'Test case not found in project scope');
    }
    $match = null;
    foreach ($rows as $r) {
        if ($r['tcase_id'] === $tcaseId) {
            $match = $r;
            break;
        }
    }
    if ($match === null) {
        foreach ($cases as $c) {
            if (intval($c['id']) === $tcaseId) {
                $match = array(
                    'tcase_id' => $tcaseId,
                    'name' => tsdDecode(tsdTrim($c['name'])),
                    'suite_path' => $pathOf(intval($c['parent_id'])),
                );
                break;
            }
        }
    }
    tsdOut($base + array(
        'tcase' => $match,
        'versions' => $versionHistory[$tcaseId],
    ));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tc_step_drift_' .
           intval($tprojectId) . '.csv"');
    $cols = array('tcase_id', 'external_id', 'name', 'suite_path',
                  'band', 'version_count', 'latest_version', 'latest_steps',
                  'older_max_steps', 'lost_steps', 'dropped_signatures',
                  'added_steps', 'changed_expected', 'modification_ts');
    echo "\xEF\xBB\xBF";
    echo implode(';', array_map('tsdCsvCell', $cols)) . "\r\n";
    foreach ($rows as $r) {
        $line = array();
        foreach ($cols as $col) {
            $line[] = tsdCsvCell($r[$col]);
        }
        echo implode(';', $line) . "\r\n";
    }
    exit;
}
