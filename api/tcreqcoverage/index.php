<?php
/**
 * Test Case Requirement Coverage BFF (Refs #2168).
 *
 * Read-only project report answering which test cases of the latest design are
 * actually traced to requirements, and which lost their traceability when the
 * design was reworked (links remain only on older versions).
 *
 * Actions: GET|HEAD ?action=init|report|detail&tproject_id=N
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

function trqOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload);
    exit;
}

function trqFail($httpCode, $code, $message = '')
{
    trqOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function trqPositiveInt($raw)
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

function trqDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function trqPct($num, $den)
{
    return $den > 0 ? round(100.0 * $num / $den, 1) : 0.0;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    trqFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    trqFail(401, 'not_authenticated');
}
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    trqFail(401, 'not_authenticated');
}

$rawAction = $_GET['action'] ?? 'init';
if (is_array($rawAction)) {
    trqFail(400, 'invalid_request');
}
$action = strtolower(trim((string)$rawAction));
if (!in_array($action, array('init', 'report', 'detail'), true)) {
    trqFail(400, 'invalid_request');
}

$tprojectId = trqPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = trqPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    trqFail(400, 'invalid_request');
}

// Rights are proved on the ADDRESSED project BEFORE it is resolved so a real
// and a bogus id answer the same 403 (no existence oracle).
if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcreqcoverage: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . intval($tprojectId), 'AUDIT');
    trqFail(403, 'no_right');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions',
    'req_coverage', 'requirements', 'req_specs',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    trqFail(404, 'tproject_not_found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => trqDecode($project['project_name']),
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
            $suites[$id] = array('name' => trqDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => trqDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePath = array();
$trqWalk = function ($id) use (&$suitePath, &$suites) {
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
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $trqWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$bandCatalogue = array('covered', 'stale', 'uncovered');
$filters = array(
    'suites' => $suiteList,
    'bands' => $bandCatalogue,
);

if ($action === 'init') {
    trqOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
    ));
}

$suiteId = trqPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    trqFail(400, 'invalid_request');
}
$bandFilter = isset($_GET['band']) && !is_array($_GET['band'])
    ? strtolower(trim((string)$_GET['band'])) : '';
if ($bandFilter === '' || $bandFilter === 'all' || $bandFilter === '0') {
    $bandFilter = '';
}
if ($bandFilter !== '' && !in_array($bandFilter, $bandCatalogue, true)) {
    trqFail(400, 'invalid_request');
}

$tcaseId = 0;
if ($action === 'detail') {
    $tcaseId = trqPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        trqFail(400, 'invalid_request');
    }
    if (!isset($cases[$tcaseId])) {
        trqFail(404, 'tcase_not_found');
    }
}

// Requirement specifications of the addressed project (for spec labels).
$specs = array();
$specRs = $db->get_recordset(
    "SELECT RS.id, RS.doc_id, NH.name AS spec_name " .
    "FROM {$tbl['req_specs']} RS " .
    "LEFT JOIN {$tbl['nodes_hierarchy']} NH ON NH.id = RS.id " .
    "WHERE RS.testproject_id = " . intval($tprojectId));
if (is_array($specRs)) {
    foreach ($specRs as $s) {
        $specs[intval($s['id'])] = array(
            'doc_id' => trqDecode($s['doc_id']),
            'name' => trqDecode($s['spec_name']),
        );
    }
}

// Latest design + total version count of every case in the project.
$versions = array();
$latestVersion = array();
$externalId = array();
$versionCount = array();
$versionsByCase = array();
$allCaseIds = array_keys($cases);
if (count($allCaseIds) > 0) {
    foreach (array_chunk($allCaseIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.tc_external_id, " .
            "       tv.version, tv.summary " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $r) {
                $tvid = intval($r['tcversion_id']);
                $cid = intval($r['tcase_id']);
                $verNo = intval($r['version']);
                $versions[$tvid] = array(
                    'tcase_id' => $cid,
                    'version' => $verNo,
                    'summary' => trqDecode($r['summary']),
                );
                $prev = $latestVersion[$cid] ?? 0;
                if ($prev <= 0) {
                    $latestVersion[$cid] = $tvid;
                } else {
                    $prevNo = intval($versions[$prev]['version'] ?? 0);
                    if ($verNo > $prevNo || ($verNo === $prevNo && $tvid > $prev)) {
                        $latestVersion[$cid] = $tvid;
                    }
                }
                $externalId[$cid] = intval($r['tc_external_id']);
                $versionCount[$cid] = ($versionCount[$cid] ?? 0) + 1;
                $versionsByCase[$cid][] = $tvid;
            }
        }
    }
}

// Active requirement links of these cases, scoped to the addressed project.
$linksByCase = array();
if (count($allCaseIds) > 0) {
    foreach (array_chunk($allCaseIds, 400) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $linkRs = $db->get_recordset(
            "SELECT RC.testcase_id, RC.tcversion_id, RC.req_id, RC.link_status, " .
            "       RC.creation_ts, R.srs_id, R.req_doc_id, NH.name AS req_name " .
            "FROM {$tbl['req_coverage']} RC " .
            "JOIN {$tbl['requirements']} R ON R.id = RC.req_id " .
            "JOIN {$tbl['req_specs']} RS ON RS.id = R.srs_id " .
            "LEFT JOIN {$tbl['nodes_hierarchy']} NH ON NH.id = R.id " .
            "WHERE RS.testproject_id = " . intval($tprojectId) .
            "  AND RC.is_active = 1 " .
            "  AND RC.testcase_id IN (" . $in . ") " .
            "ORDER BY R.req_doc_id");
        if (is_array($linkRs)) {
            foreach ($linkRs as $r) {
                $cid = intval($r['testcase_id']);
                $rid = intval($r['req_id']);
                if ($cid <= 0 || $rid <= 0) {
                    continue;
                }
                if (!isset($linksByCase[$cid])) {
                    $linksByCase[$cid] = array();
                }
                $tvid = intval($r['tcversion_id']);
                if (!isset($linksByCase[$cid][$rid])) {
                    $linksByCase[$cid][$rid] = array(
                        'req_id' => $rid,
                        'req_doc_id' => trqDecode($r['req_doc_id']),
                        'req_name' => trqDecode($r['req_name']),
                        'spec_id' => intval($r['srs_id']),
                        'link_status' => intval($r['link_status']),
                        'latest' => false,
                        'older' => false,
                        'creation_ts' => (string)$r['creation_ts'],
                    );
                }
                if ($tvid === intval($latestVersion[$cid] ?? 0)) {
                    $linksByCase[$cid][$rid]['latest'] = true;
                } else {
                    $linksByCase[$cid][$rid]['older'] = true;
                }
                if (strcmp((string)$r['creation_ts'], $linksByCase[$cid][$rid]['creation_ts']) > 0) {
                    $linksByCase[$cid][$rid]['creation_ts'] = (string)$r['creation_ts'];
                }
            }
        }
    }
}

$trqEval = function ($id) use ($cases, $latestVersion, $versions, $versionCount,
    $externalId, $linksByCase, $projectPrefix, $trqWalk) {
    $tvid = $latestVersion[$id] ?? 0;
    $v = $tvid > 0 ? $versions[$tvid] : null;
    $ext = intval($externalId[$id] ?? 0);
    $links = isset($linksByCase[$id]) ? $linksByCase[$id] : array();

    $latestReqs = 0;
    $olderReqs = 0;
    $specSet = array();
    foreach ($links as $rid => $l) {
        if ($l['latest']) {
            $latestReqs++;
        } else {
            $olderReqs++;
        }
        $specSet[$l['spec_id']] = true;
    }
    $totalReqs = count($links);

    if ($latestReqs > 0) {
        $band = 'covered';
    } elseif ($olderReqs > 0) {
        $band = 'stale';
    } else {
        $band = 'uncovered';
    }

    return array(
        'tcase_id' => $id,
        'tcase_name' => $cases[$id]['name'],
        'external_raw' => $ext,
        'external_id' => ($ext > 0) ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $trqWalk($cases[$id]['suite']),
        'version' => $v ? intval($v['version']) : 0,
        'versions' => intval($versionCount[$id] ?? 0),
        'reqs' => $totalReqs,
        'latest_reqs' => $latestReqs,
        'older_reqs' => $olderReqs,
        'specs' => count($specSet),
        'band' => $band,
    );
};

$evaluated = array();
foreach ($cases as $id => $c) {
    $evaluated[$id] = $trqEval($id);
}

// Detail: which requirements trace this case, and on which version.
if ($action === 'detail') {
    if (!isset($evaluated[$tcaseId])) {
        trqFail(404, 'tcase_not_found');
    }
    $e = $evaluated[$tcaseId];
    $reqRows = array();
    foreach (($linksByCase[$tcaseId] ?? array()) as $l) {
        $spec = $specs[$l['spec_id']] ?? array('doc_id' => '', 'name' => '');
        $reqRows[] = array(
            'req_id' => intval($l['req_id']),
            'req_doc_id' => $l['req_doc_id'],
            'req_name' => $l['req_name'],
            'spec_id' => intval($l['spec_id']),
            'spec_doc_id' => $spec['doc_id'],
            'spec_name' => $spec['name'],
            'link_status' => intval($l['link_status']),
            'on_latest' => $l['latest'] ? 1 : 0,
            'on_older' => $l['older'] ? 1 : 0,
            'creation_ts' => $l['creation_ts'],
        );
    }
    usort($reqRows, function ($a, $b) {
        if ($a['on_latest'] !== $b['on_latest']) {
            return $b['on_latest'] - $a['on_latest'];
        }
        $c = strcasecmp($a['req_doc_id'], $b['req_doc_id']);
        return $c !== 0 ? $c : strcasecmp($a['req_name'], $b['req_name']);
    });
    $e['requirements_detail'] = $reqRows;
    trqOut(array('status' => 'ok', 'code' => 200, 'context' => $context, 'case' => $e));
}

// Suite scope narrows KPIs, verdict, roll-up and table.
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

$summary = array(
    'total_cases' => count($scope),
    'total_versions' => 0,
    'covered_cases' => 0,
    'stale_cases' => 0,
    'uncovered_cases' => 0,
    'coverage_rate_pct' => 0.0,
    'uncovered_rate_pct' => 0.0,
    'total_links' => 0,
    'latest_links' => 0,
    'distinct_requirements' => 0,
    'distinct_specs' => 0,
    'multi_req_cases' => 0,
    'total_specs_in_project' => count($specs),
    'verdict' => 'no_data',
);
$scopeReqs = array();
$scopeSpecs = array();
foreach ($scope as $id => $c) {
    $e = $evaluated[$id];
    $summary['total_versions'] += $e['versions'];
    $summary['total_links'] += $e['reqs'];
    $summary['latest_links'] += $e['latest_reqs'];
    if ($e['band'] === 'covered') {
        $summary['covered_cases']++;
    } elseif ($e['band'] === 'stale') {
        $summary['stale_cases']++;
    } else {
        $summary['uncovered_cases']++;
    }
    if ($e['latest_reqs'] >= 2) {
        $summary['multi_req_cases']++;
    }
    foreach (($linksByCase[$id] ?? array()) as $rid => $l) {
        $scopeReqs[$rid] = true;
        $scopeSpecs[$l['spec_id']] = true;
    }
}
$summary['distinct_requirements'] = count($scopeReqs);
$summary['distinct_specs'] = count($scopeSpecs);
$summary['coverage_rate_pct'] = trqPct($summary['covered_cases'], $summary['total_cases']);
$summary['uncovered_rate_pct'] = trqPct($summary['uncovered_cases'], $summary['total_cases']);
if ($summary['total_cases'] === 0) {
    $summary['verdict'] = 'no_data';
} elseif ($summary['distinct_requirements'] === 0) {
    $summary['verdict'] = 'no_requirements';
} elseif ($summary['uncovered_rate_pct'] >= 50.0) {
    $summary['verdict'] = 'at_risk';
} elseif ($summary['uncovered_cases'] > 0 || $summary['stale_cases'] > 0) {
    $summary['verdict'] = 'watch';
} else {
    $summary['verdict'] = 'healthy';
}

$rows = array();
foreach ($scope as $id => $c) {
    $e = $evaluated[$id];
    if ($bandFilter !== '' && $e['band'] !== $bandFilter) {
        continue;
    }
    $rows[] = $e;
}
$bandRank = array('uncovered' => 0, 'stale' => 1, 'covered' => 2);
usort($rows, function ($a, $b) use ($bandRank) {
    $ra = $bandRank[$a['band']] ?? 9;
    $rb = $bandRank[$b['band']] ?? 9;
    if ($ra !== $rb) {
        return $ra - $rb;
    }
    return strcasecmp($a['tcase_name'], $b['tcase_name']);
});

// Per-suite roll-up over the addressed scope (band filter not applied so the
// roll-up always reflects the full traceability shape of the scope).
$rollup = array();
foreach ($scope as $id => $c) {
    $e = $evaluated[$id];
    $sid = intval($c['suite']);
    if (!isset($rollup[$sid])) {
        $rollup[$sid] = array(
            'suite_id' => $sid,
            'suite_path' => $trqWalk($sid),
            'cases' => 0,
            'covered' => 0,
            'stale' => 0,
            'uncovered' => 0,
            'links' => 0,
        );
    }
    $rollup[$sid]['cases']++;
    $rollup[$sid][$e['band']]++;
    $rollup[$sid]['links'] += $e['reqs'];
}
$rollupRows = array_values($rollup);
usort($rollupRows, function ($a, $b) {
    if ($a['uncovered'] !== $b['uncovered']) {
        return $b['uncovered'] - $a['uncovered'];
    }
    return strcasecmp($a['suite_path'], $b['suite_path']);
});

trqOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filters,
    'filter' => array('suite_id' => $suiteId, 'band' => $bandFilter),
    'summary' => $summary,
    'suites' => $rollupRows,
    'rows' => $rows,
));
