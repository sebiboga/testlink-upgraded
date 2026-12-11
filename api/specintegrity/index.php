<?php
/**
 * Test Specification Integrity Audit BFF (Refs #2166).
 *
 * Read-only project report auditing every test case of the latest design for
 * duplicate external ids, missing external ids, duplicate sibling names,
 * empty cases and cases without steps.
 *
 * Actions: GET|HEAD ?action=init|report|case&tproject_id=N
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

function spiOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload);
    exit;
}

function spiFail($httpCode, $code, $message = '')
{
    spiOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function spiPositiveInt($raw)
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

function spiDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function spiPct($num, $den)
{
    return $den > 0 ? round(100.0 * $num / $den, 1) : 0.0;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    spiFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    spiFail(401, 'not_authenticated');
}
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    spiFail(401, 'not_authenticated');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'case'), true)) {
    spiFail(400, 'invalid_request');
}

$tprojectId = spiPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = spiPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    spiFail(400, 'invalid_request');
}

// Rights are proved on the ADDRESSED project BEFORE it is resolved so a real
// and a bogus id answer the same 403 (no existence oracle).
if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF specintegrity: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . intval($tprojectId), 'AUDIT');
    spiFail(403, 'no_right');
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
    spiFail(404, 'tproject_not_found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => spiDecode($project['project_name']),
    'prefix' => (string)$project['prefix'],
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
            $suites[$id] = array('name' => spiDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => spiDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePath = array();
$spiWalk = function ($id) use (&$suitePath, &$suites) {
    if (isset($suitePath[$id])) {
        return $suitePath[$id];
    }
    $parts = array();
    $cur = $id;
    $guard = 0;
    while ($cur > 0 && isset($suites[$cur]) && $guard < 32) {
        $parts[] = $suites[$cur]['name'];
        $cur = $suites[$cur]['parent'];
        $guard++;
    }
    $suitePath[$id] = implode(' / ', array_reverse($parts));
    return $suitePath[$id];
};

$suiteList = array();
foreach ($suites as $id => $s) {
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $spiWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$issueCatalogue = array('dup_external', 'duplicate_name', 'missing_external', 'empty_case', 'no_steps');
$filters = array(
    'suites' => $suiteList,
    'issues' => $issueCatalogue,
);

if ($action === 'init') {
    spiOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
    ));
}

$suiteId = spiPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    spiFail(400, 'invalid_request');
}
$issueFilter = isset($_GET['issue']) && !is_array($_GET['issue'])
    ? strtolower(trim((string)$_GET['issue'])) : '';
if ($issueFilter === '' || $issueFilter === 'all' || $issueFilter === '0') {
    $issueFilter = '';
}
if ($issueFilter !== '' && !in_array($issueFilter, $issueCatalogue, true)) {
    spiFail(400, 'invalid_request');
}

$tcaseId = 0;
if ($action === 'case') {
    $tcaseId = spiPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0 || !isset($cases[$tcaseId])) {
        spiFail(404, 'tcase_not_found');
    }
}

$scope = array();
foreach ($cases as $id => $c) {
    if ($action === 'case') {
        if ($id === $tcaseId) {
            $scope[$id] = $c;
        }
        continue;
    }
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

// Always carry the latest design of every case in the project so the
// duplicate detection is project-wide even when the table is filtered.
$versions = array();
$latestVersion = array();
$externalId = array();
$allCaseIds = array_keys($cases);
if (count($allCaseIds) > 0) {
    foreach (array_chunk($allCaseIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.tc_external_id, " .
            "       tv.version, tv.summary, tv.preconditions, tv.importance " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $r) {
                $tvid = intval($r['tcversion_id']);
                $cid = intval($r['tcase_id']);
                $versions[$tvid] = array(
                    'version' => intval($r['version']),
                    'summary' => spiDecode($r['summary']),
                    'preconditions' => spiDecode($r['preconditions']),
                    'importance' => intval($r['importance']),
                );
                $latestVersion[$cid] = $tvid;
                $externalId[$cid] = intval($r['tc_external_id']);
            }
        }
    }
}

$stepCounts = array();
$versionIds = array_keys($versions);
foreach (array_chunk($versionIds, 400) as $chunk) {
    $in = implode(',', array_map('intval', $chunk));
    $stepRs = $db->get_recordset(
        "SELECT n.parent_id AS tcversion_id, COUNT(*) AS steps " .
        "FROM {$tbl['nodes_hierarchy']} n " .
        "JOIN {$tbl['tcsteps']} ts ON ts.id = n.id " .
        "WHERE n.node_type_id = 9 AND n.parent_id IN (" . $in . ") AND ts.active = 1 " .
        "GROUP BY n.parent_id");
    if (is_array($stepRs)) {
        foreach ($stepRs as $r) {
            $stepCounts[intval($r['tcversion_id'])] = intval($r['steps']);
        }
    }
}

// Project-wide duplicate detection.
$extGroups = array();
$nameGroups = array();
foreach ($cases as $id => $c) {
    $ext = intval($externalId[$id] ?? 0);
    if ($ext > 0) {
        $extGroups[$ext][] = $id;
    }
    $nameKey = intval($c['suite']) . '|' . mb_strtolower(trim($c['name']), 'UTF-8');
    $nameGroups[$nameKey][] = $id;
}

$spiEval = function ($id) use ($cases, $latestVersion, $versions, $stepCounts,
    $externalId, $extGroups, $nameGroups, $projectPrefix, $spiWalk) {
    $tvid = $latestVersion[$id] ?? 0;
    $v = $tvid > 0 ? $versions[$tvid] : null;
    $steps = $stepCounts[$tvid] ?? 0;
    $summary = $v ? $v['summary'] : '';
    $preconditions = $v ? $v['preconditions'] : '';
    $ext = intval($externalId[$id] ?? 0);
    $nameKey = intval($cases[$id]['suite']) . '|' . mb_strtolower(trim($cases[$id]['name']), 'UTF-8');

    $issues = array();
    if ($ext <= 0) {
        $issues[] = 'missing_external';
    } elseif (isset($extGroups[$ext]) && count($extGroups[$ext]) > 1) {
        $issues[] = 'dup_external';
    }
    if (isset($nameGroups[$nameKey]) && count($nameGroups[$nameKey]) > 1) {
        $issues[] = 'duplicate_name';
    }
    if (trim($summary) === '' && $steps === 0) {
        $issues[] = 'empty_case';
    }
    if ($steps === 0) {
        $issues[] = 'no_steps';
    }

    if (in_array('dup_external', $issues, true) || in_array('duplicate_name', $issues, true)) {
        $severity = 'high';
    } elseif (in_array('missing_external', $issues, true) || in_array('empty_case', $issues, true)) {
        $severity = 'medium';
    } elseif (in_array('no_steps', $issues, true)) {
        $severity = 'low';
    } else {
        $severity = 'ok';
    }

    return array(
        'tcase_id' => $id,
        'tcase_name' => $cases[$id]['name'],
        'external_raw' => $ext,
        'external_id' => ($projectPrefix !== '' && $ext > 0) ? $projectPrefix . '-' . $ext : (string)$ext,
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $spiWalk($cases[$id]['suite']),
        'version' => $v ? intval($v['version']) : 0,
        'version_id' => $tvid,
        'steps' => $steps,
        'summary_chars' => mb_strlen(trim($summary), 'UTF-8'),
        'preconditions_chars' => mb_strlen(trim($preconditions), 'UTF-8'),
        'issues' => $issues,
        'severity' => $severity,
        'summary' => $summary,
        'preconditions' => $preconditions,
    );
};

$evaluated = array();
$summary = array(
    'total_cases' => count($scope),
    'clean' => 0,
    'flagged' => 0,
    'issue_rate_pct' => 0.0,
    'high' => 0,
    'medium' => 0,
    'low' => 0,
    'dup_external_cases' => 0,
    'dup_external_groups' => 0,
    'duplicate_name_cases' => 0,
    'duplicate_name_groups' => 0,
    'missing_external' => 0,
    'empty_cases' => 0,
    'no_steps_cases' => 0,
    'verdict' => 'no_data',
);
foreach ($scope as $id => $c) {
    $e = $spiEval($id);
    $evaluated[$id] = $e;
    if ($e['severity'] === 'ok') {
        $summary['clean']++;
    } else {
        $summary['flagged']++;
        $summary[$e['severity']]++;
    }
    if (in_array('dup_external', $e['issues'], true)) {
        $summary['dup_external_cases']++;
    }
    if (in_array('duplicate_name', $e['issues'], true)) {
        $summary['duplicate_name_cases']++;
    }
    if (in_array('missing_external', $e['issues'], true)) {
        $summary['missing_external']++;
    }
    if (in_array('empty_case', $e['issues'], true)) {
        $summary['empty_cases']++;
    }
    if (in_array('no_steps', $e['issues'], true)) {
        $summary['no_steps_cases']++;
    }
}
foreach ($extGroups as $ext => $ids) {
    $inScope = 0;
    foreach ($ids as $other) {
        if (isset($scope[$other])) {
            $inScope++;
        }
    }
    if ($inScope > 1) {
        $summary['dup_external_groups']++;
    }
}
foreach ($nameGroups as $key => $ids) {
    $inScope = 0;
    foreach ($ids as $other) {
        if (isset($scope[$other])) {
            $inScope++;
        }
    }
    if ($inScope > 1) {
        $summary['duplicate_name_groups']++;
    }
}
$summary['issue_rate_pct'] = spiPct($summary['flagged'], $summary['total_cases']);
if ($summary['total_cases'] === 0) {
    $summary['verdict'] = 'no_data';
} elseif ($summary['flagged'] === 0) {
    $summary['verdict'] = 'clean';
} elseif ($summary['issue_rate_pct'] <= 10.0) {
    $summary['verdict'] = 'watch';
} else {
    $summary['verdict'] = 'at_risk';
}

if ($action === 'case') {
    $e = $evaluated[$tcaseId];
    $conflicts = array('dup_external' => array(), 'duplicate_name' => array());
    $ext = intval($e['external_raw']);
    if ($ext > 0 && isset($extGroups[$ext])) {
        foreach ($extGroups[$ext] as $other) {
            if ($other === $tcaseId) {
                continue;
            }
            $conflicts['dup_external'][] = array(
                'tcase_id' => $other,
                'tcase_name' => $cases[$other]['name'],
                'suite_path' => $spiWalk($cases[$other]['suite']),
            );
        }
    }
    $nameKey = intval($cases[$tcaseId]['suite']) . '|' . mb_strtolower(trim($cases[$tcaseId]['name']), 'UTF-8');
    if (isset($nameGroups[$nameKey])) {
        foreach ($nameGroups[$nameKey] as $other) {
            if ($other === $tcaseId) {
                continue;
            }
            $conflicts['duplicate_name'][] = array(
                'tcase_id' => $other,
                'tcase_name' => $cases[$other]['name'],
                'suite_path' => $spiWalk($cases[$other]['suite']),
            );
        }
    }
    $e['conflicts'] = $conflicts;
    spiOut(array('status' => 'ok', 'code' => 200, 'context' => $context, 'case' => $e));
}

$rows = array();
foreach ($scope as $id => $c) {
    $e = $evaluated[$id];
    if ($issueFilter !== '' && !in_array($issueFilter, $e['issues'], true)) {
        continue;
    }
    $rows[] = $e;
}
$severityRank = array('high' => 0, 'medium' => 1, 'low' => 2, 'ok' => 3);
usort($rows, function ($a, $b) use ($severityRank) {
    $ra = $severityRank[$a['severity']] ?? 9;
    $rb = $severityRank[$b['severity']] ?? 9;
    if ($ra !== $rb) {
        return $ra - $rb;
    }
    return strcasecmp($a['tcase_name'], $b['tcase_name']);
});

// Per-suite roll-up over the addressed scope (issue filter not applied so the
// roll-up always reflects the full specification shape of the scope).
$rollup = array();
foreach ($scope as $id => $c) {
    $e = $evaluated[$id];
    $sid = intval($c['suite']);
    if (!isset($rollup[$sid])) {
        $rollup[$sid] = array(
            'suite_id' => $sid,
            'suite_path' => $spiWalk($sid),
            'cases' => 0,
            'flagged' => 0,
            'dup_external' => 0,
            'duplicate_name' => 0,
            'missing_external' => 0,
            'empty_case' => 0,
            'no_steps' => 0,
        );
    }
    $rollup[$sid]['cases']++;
    if ($e['severity'] !== 'ok') {
        $rollup[$sid]['flagged']++;
    }
    if (in_array('dup_external', $e['issues'], true)) {
        $rollup[$sid]['dup_external']++;
    }
    if (in_array('duplicate_name', $e['issues'], true)) {
        $rollup[$sid]['duplicate_name']++;
    }
    if (in_array('missing_external', $e['issues'], true)) {
        $rollup[$sid]['missing_external']++;
    }
    if (in_array('empty_case', $e['issues'], true)) {
        $rollup[$sid]['empty_case']++;
    }
    if (in_array('no_steps', $e['issues'], true)) {
        $rollup[$sid]['no_steps']++;
    }
}
$rollupRows = array_values($rollup);
usort($rollupRows, function ($a, $b) {
    if ($a['flagged'] !== $b['flagged']) {
        return $b['flagged'] - $a['flagged'];
    }
    return strcasecmp($a['suite_path'], $b['suite_path']);
});

spiOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filters,
    'filter' => array('suite_id' => $suiteId, 'issue' => $issueFilter),
    'summary' => $summary,
    'suites' => $rollupRows,
    'rows' => $rows,
));
