<?php
/**
 * Test Case Requirement Link Drift report - BFF (Refs #2207).
 *
 * Net-new read-only project report (gui/templates/testcases/tcReqDrift.html).
 * Answers whether requirement links survive redesign: for EVERY design version
 * of every test case of the addressed project it reads active req_coverage rows
 * and reconstructs the per-version requirement sets, then compares the latest
 * design version's requirement links with the union of all earlier versions.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&req_id=R][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C[&suite_id=S]
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&req_id=R][&q=TEXT]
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

function trdrOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function trdrFail($httpCode, $code, $message = '')
{
    trdrOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function trdrPositiveInt($raw)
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

function trdrDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function trdrTrim($value)
{
    $s = (string)$value;
    if (function_exists('mb_scrub') && function_exists('mb_check_encoding') &&
        !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_scrub($s, 'UTF-8');
    }
    $t = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $s);
    return is_string($t) ? $t : $s;
}

function trdrCsvCell($v)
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
    trdrFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    trdrFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    trdrFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    trdrFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = trdrPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = trdrPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    trdrFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcreqdrift: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    trdrFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions', 'req_coverage',
    'requirements', 'req_specs',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    trdrFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => trdrDecode($project['project_name']),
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
            $suites[$id] = array('name' => trdrDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => trdrDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePathCache = array();
$trdrWalk = function ($id) use (&$suitePathCache, &$suites) {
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
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $trdrWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$suiteId = trdrPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    trdrFail(400, 'invalid_request', 'Unknown suite_id');
}

$bands = array('lost_all', 'lost_some', 'added', 'stable', 'single', 'unlinked');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'trdr.band.' . $b);
}
$bandFilter = strtolower(trim((string)($_GET['band'] ?? 'all')));
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    trdrFail(400, 'invalid_parameter', 'Unknown band');
}

$reqRs = $db->get_recordset(
    "SELECT R.id, R.req_doc_id, NH.name AS req_name " .
    "FROM {$tbl['requirements']} R " .
    "JOIN {$tbl['req_specs']} RS ON RS.id = R.srs_id " .
    "LEFT JOIN {$tbl['nodes_hierarchy']} NH ON NH.id = R.id " .
    "WHERE RS.testproject_id = " . intval($tprojectId) . " " .
    "ORDER BY R.req_doc_id, R.id");
$reqNames = array();
$reqList = array();
if (is_array($reqRs)) {
    foreach ($reqRs as $r) {
        $rid = intval($r['id']);
        $label = trdrDecode($r['req_doc_id']);
        $name = trdrDecode($r['req_name']);
        $reqNames[$rid] = array(
            'req_doc_id' => $label,
            'req_name' => $name,
            'display' => ($label !== '' ? $label : '#' . $rid) .
                         ($name !== '' ? ' : ' . $name : ''),
        );
        $reqList[] = array('id' => $rid, 'name' => $reqNames[$rid]['display']);
    }
}
usort($reqList, function ($a, $b) {
    return strcasecmp($a['name'], $b['name']);
});

$reqId = trdrPositiveInt($_GET['req_id'] ?? null);
if ($reqId > 0 && !isset($reqNames[$reqId])) {
    trdrFail(400, 'invalid_parameter', 'Unknown req_id');
}

$q = trdrTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    trdrFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

$filterPayload = array(
    'suite_id' => $suiteId,
    'band' => $bandFilter,
    'req_id' => $reqId,
    'q' => $q,
);
$filtersPayload = array(
    'suites' => $suiteList,
    'bands' => $bandCatalogue,
    'requirements' => $reqList,
);

if ($action === 'init') {
    trdrOut(array(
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
$scopeIds = array_keys($scope);

$versionsByCase = array();
$versionToCase = array();
$allVersionIds = array();
if (count($scopeIds) > 0) {
    foreach (array_chunk($scopeIds, 500) as $chunk) {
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
                $cid = intval($r['tcase_id']);
                $vid = intval($r['tcversion_id']);
                $entry = array(
                    'tcversion_id' => $vid,
                    'version' => intval($r['version']),
                    'external_id' => intval($r['tc_external_id']),
                    'summary' => trdrDecode($r['summary']),
                    'active' => intval($r['active']),
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                    'requirements' => array(),
                );
                $versionsByCase[$cid][] = $entry;
                $versionToCase[$vid] = $cid;
                $allVersionIds[] = $vid;
            }
        }
    }
}

$linksByVersion = array();
if (count($allVersionIds) > 0) {
    foreach (array_chunk($allVersionIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $linkRs = $db->get_recordset(
            "SELECT RC.tcversion_id, RC.req_id, RC.link_status, RC.creation_ts " .
            "FROM {$tbl['req_coverage']} RC " .
            "JOIN {$tbl['requirements']} R ON R.id = RC.req_id " .
            "JOIN {$tbl['req_specs']} RS ON RS.id = R.srs_id " .
            "WHERE RS.testproject_id = " . intval($tprojectId) .
            " AND RC.is_active = 1 " .
            " AND RC.tcversion_id IN (" . $in . ") " .
            "ORDER BY RC.tcversion_id, RC.req_id");
        if (is_array($linkRs)) {
            foreach ($linkRs as $r) {
                $vid = intval($r['tcversion_id']);
                $rid = intval($r['req_id']);
                if (!isset($reqNames[$rid])) {
                    continue;
                }
                $linksByVersion[$vid][$rid] = array(
                    'req_id' => $rid,
                    'req_doc_id' => $reqNames[$rid]['req_doc_id'],
                    'req_name' => $reqNames[$rid]['req_name'],
                    'display' => $reqNames[$rid]['display'],
                    'link_status' => intval($r['link_status']),
                    'creation_ts' => (string)$r['creation_ts'],
                );
            }
        }
    }
}

$latest = array();
foreach ($versionsByCase as $cid => $list) {
    $count = count($list);
    for ($i = 0; $i < $count; $i++) {
        $v = &$list[$i];
        $rv = isset($linksByVersion[$v['tcversion_id']]) ? $linksByVersion[$v['tcversion_id']] : array();
        $reqs = array();
        foreach ($rv as $rid => $info) {
            $reqs[] = $info;
        }
        usort($reqs, function ($a, $b) {
            return strcasecmp($a['display'], $b['display']);
        });
        $v['requirements'] = $reqs;
        unset($v);
        if (!isset($latest[$cid]) ||
            $list[$i]['version'] > $latest[$cid]['version'] ||
            ($list[$i]['version'] === $latest[$cid]['version'] &&
             $list[$i]['tcversion_id'] >= $latest[$cid]['tcversion_id'])) {
            $latest[$cid] = $list[$i];
        }
    }
    $versionsByCase[$cid] = $list;
}

$evaluate = function ($id) use ($cases, $latest, $versionsByCase,
                                  $projectPrefix, $trdrWalk) {
    $m = $latest[$id] ?? null;
    $versionList = $versionsByCase[$id] ?? array();
    $latestMap = array();
    $olderMap = array();
    $versionRows = array();
    foreach ($versionList as $v) {
        $isLatest = ($m !== null && intval($v['tcversion_id']) === intval($m['tcversion_id']));
        $map = array();
        foreach ($v['requirements'] as $t) {
            $rid = intval($t['req_id']);
            $map[$rid] = $t;
            if ($isLatest) {
                $latestMap[$rid] = $t;
            } else {
                $olderMap[$rid] = $t;
            }
        }
        $versionRows[] = array(
            'tcversion_id' => intval($v['tcversion_id']),
            'version' => intval($v['version']),
            'active' => intval($v['active']),
            'creation_ts' => $v['creation_ts'],
            'modification_ts' => $v['modification_ts'],
            'summary' => $v['summary'],
            'is_latest' => $isLatest,
            'requirements' => $v['requirements'],
            'requirement_count' => count($map),
        );
    }
    usort($versionRows, function ($a, $b) {
        return $b['version'] - $a['version'];
    });

    $nVersions = count($versionRows);
    $nLatest = count($latestMap);
    $nOlder = count($olderMap);

    $lostMap = array();
    foreach ($olderMap as $rid => $info) {
        if (!isset($latestMap[$rid])) {
            $lostMap[$rid] = $info;
        }
    }
    $addedMap = array();
    if ($nVersions > 1) {
        foreach ($latestMap as $rid => $info) {
            if (!isset($olderMap[$rid])) {
                $addedMap[$rid] = $info;
            }
        }
    }
    $stableMap = array();
    foreach ($latestMap as $rid => $info) {
        if (isset($olderMap[$rid])) {
            $stableMap[$rid] = $info;
        }
    }
    ksort($lostMap);
    ksort($addedMap);
    ksort($stableMap);
    $toList = function ($map) {
        $out = array();
        foreach ($map as $rid => $info) {
            $out[] = $info;
        }
        return $out;
    };
    $lost = $toList($lostMap);
    $added = $toList($addedMap);
    $stable = $toList($stableMap);
    $nLost = count($lost);
    $nAdded = count($added);
    $nStable = count($stable);

    if ($nOlder > 0 && $nLatest === 0) {
        $band = 'lost_all';
    } elseif ($nLost > 0) {
        $band = 'lost_some';
    } elseif ($nAdded > 0 && $nVersions > 1) {
        $band = 'added';
    } elseif ($nLatest > 0 && $nVersions > 1) {
        $band = 'stable';
    } elseif ($nLatest > 0) {
        $band = 'single';
    } else {
        $band = 'unlinked';
    }

    $allReqs = $latestMap;
    foreach ($olderMap as $rid => $info) {
        $allReqs[$rid] = $info;
    }
    $ext = $m ? intval($m['external_id']) : 0;
    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $trdrWalk($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'tcversion_id' => $m ? intval($m['tcversion_id']) : 0,
        'summary' => $m ? $m['summary'] : '',
        'active' => $m ? intval($m['active']) : 0,
        'modification_ts' => $m ? $m['modification_ts'] : '',
        'versions_count' => $nVersions,
        'latest_requirements' => $nLatest,
        'older_requirements' => $nOlder,
        'lost_count' => $nLost,
        'added_count' => $nAdded,
        'stable_count' => $nStable,
        'lost' => $lost,
        'added' => $added,
        'stable' => $stable,
        'all_requirements' => $toList($allReqs),
        'latest_reqs' => $m ? $m['requirements'] : array(),
        'band' => $band,
        'versions' => $versionRows,
    );
};

$allCases = array();
foreach ($scope as $id => $c) {
    $allCases[] = $evaluate($id);
}

$totalCases = count($allCases);
$bandCounts = array();
foreach ($bands as $b) {
    $bandCounts[$b] = 0;
}
$totalVersions = 0;
$totalLatestLinks = 0;
$totalOlderLinks = 0;
$totalLostLinks = 0;
$totalAddedLinks = 0;
$totalStableLinks = 0;
$linkedCases = 0;
$everLinkedCases = 0;
$reqUsage = array();
foreach ($allCases as $e) {
    $bandCounts[$e['band']]++;
    $totalVersions += $e['versions_count'];
    $totalLatestLinks += $e['latest_requirements'];
    $totalOlderLinks += $e['older_requirements'];
    $totalLostLinks += $e['lost_count'];
    $totalAddedLinks += $e['added_count'];
    $totalStableLinks += $e['stable_count'];
    if ($e['latest_requirements'] > 0) {
        $linkedCases++;
    }
    if (!empty($e['all_requirements'])) {
        $everLinkedCases++;
    }
    foreach ($e['all_requirements'] as $t) {
        $rid = intval($t['req_id']);
        $reqUsage[$rid] = ($reqUsage[$rid] ?? 0) + 1;
    }
}

$coverage = $totalCases > 0 ? round(100.0 * $linkedCases / $totalCases, 1) : 0.0;
$lossCases = $bandCounts['lost_all'] + $bandCounts['lost_some'];
$driftCases = $lossCases + $bandCounts['added'];
$driftRate = $totalCases > 0 ? round(100.0 * $driftCases / $totalCases, 1) : 0.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($lossCases > 0) {
    $verdict = 'lost';
} elseif ($bandCounts['added'] > 0) {
    $verdict = 'growing';
} elseif ($bandCounts['unlinked'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'stable';
}

$summary = array(
    'cases' => $totalCases,
    'versions' => $totalVersions,
    'req_catalogue' => count($reqNames),
    'reqs_in_use' => count($reqUsage),
    'linked_cases' => $linkedCases,
    'unlinked_cases' => $bandCounts['unlinked'],
    'ever_linked_cases' => $everLinkedCases,
    'coverage_pct' => $coverage,
    'latest_links' => $totalLatestLinks,
    'older_links' => $totalOlderLinks,
    'lost_links' => $totalLostLinks,
    'added_links' => $totalAddedLinks,
    'stable_links' => $totalStableLinks,
    'lost_all' => $bandCounts['lost_all'],
    'lost_some' => $bandCounts['lost_some'],
    'loss_cases' => $lossCases,
    'added' => $bandCounts['added'],
    'stable' => $bandCounts['stable'],
    'single' => $bandCounts['single'],
    'drift_cases' => $driftCases,
    'drift_rate' => $driftRate,
    'verdict' => $verdict,
);

$rows = array();
foreach ($allCases as $e) {
    if ($bandFilter !== 'all' && $e['band'] !== $bandFilter) {
        continue;
    }
    if ($reqId > 0) {
        $found = false;
        foreach ($e['all_requirements'] as $t) {
            if (intval($t['req_id']) === $reqId) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            continue;
        }
    }
    if ($q !== '') {
        $hayParts = array($e['tcase_name'], $e['external_full'], $e['suite_path'], $e['summary']);
        foreach ($e['all_requirements'] as $t) {
            $hayParts[] = $t['display'];
        }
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
$rank = array('lost_all' => 0, 'lost_some' => 1, 'added' => 2,
              'stable' => 3, 'single' => 4, 'unlinked' => 5);
usort($rows, function ($a, $b) use ($rank) {
    $ra = $rank[$a['band']] ?? 9;
    $rb = $rank[$b['band']] ?? 9;
    if ($ra !== $rb) {
        return $ra - $rb;
    }
    if ($a['lost_count'] !== $b['lost_count']) {
        return $b['lost_count'] - $a['lost_count'];
    }
    return strcasecmp($a['suite_path'] . '/' . $a['tcase_name'],
                      $b['suite_path'] . '/' . $b['tcase_name']);
});

if ($action === 'detail') {
    $tcaseId = trdrPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        trdrFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($scope[$tcaseId])) {
        trdrFail(404, 'tcase_not_found', 'Test case not found in this scope');
    }
    trdrOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $evaluate($tcaseId),
    ));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'tc-requirement-link-drift-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_id', 'tcase_name', 'suite_path', 'version',
        'versions_count', 'band', 'latest_requirements', 'older_requirements',
        'lost_count', 'added_count', 'stable_count', 'lost_requirements',
        'added_requirements', 'stable_requirements', 'latest_requirements_list',
        'modification_ts',
    );
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fwrite($out, implode(';', array_map('trdrCsvCell', $cols)) . "\r\n");
    foreach ($rows as $r) {
        $reqs = function ($list) {
            return implode(', ', array_map(function ($t) { return $t['display']; }, $list));
        };
        $line = array(
            $r['tcase_id'], $r['external_full'], $r['tcase_name'], $r['suite_path'],
            $r['version'], $r['versions_count'], $r['band'], $r['latest_requirements'],
            $r['older_requirements'], $r['lost_count'], $r['added_count'], $r['stable_count'],
            $reqs($r['lost']), $reqs($r['added']), $reqs($r['stable']),
            $reqs($r['latest_reqs']), $r['modification_ts'],
        );
        fwrite($out, implode(';', array_map('trdrCsvCell', $line)) . "\r\n");
    }
    fclose($out);
    exit;
}

trdrOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filtersPayload,
    'filter' => $filterPayload,
    'summary' => $summary,
    'rows' => $rows,
));
