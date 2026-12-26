<?php
/**
 * Test Case Keyword Tagging Drift report - BFF (Refs #2202).
 *
 * Net-new read-only project report (gui/templates/testcases/tcKeywordDrift.html).
 * Answers whether keyword tags survive redesign: for EVERY design version of
 * every test case of the addressed project it reads testcase_keywords and
 * reconstructs the per-version tag sets, then compares the latest design
 * version's tags with the union of all earlier versions' tags.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&keyword_id=K][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C[&suite_id=S]
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&keyword_id=K][&q=TEXT]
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

function tkdOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tkdFail($httpCode, $code, $message = '')
{
    tkdOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tkdPositiveInt($raw)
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

function tkdDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tkdTrim($value)
{
    $s = (string)$value;
    if (function_exists('mb_scrub') && function_exists('mb_check_encoding') &&
        !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_scrub($s, 'UTF-8');
    }
    $t = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $s);
    return is_string($t) ? $t : $s;
}

function tkdCsvCell($v)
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
    tkdFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tkdFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tkdFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tkdFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = tkdPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tkdPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tkdFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tckeyworddrift: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tkdFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions', 'keywords', 'testcase_keywords',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    tkdFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tkdDecode($project['project_name']),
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
            $suites[$id] = array('name' => tkdDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tkdDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePathCache = array();
$tkdWalk = function ($id) use (&$suitePathCache, &$suites) {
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
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $tkdWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$suiteId = tkdPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tkdFail(400, 'invalid_request', 'Unknown suite_id');
}

$bands = array('lost_all', 'lost_some', 'added', 'stable', 'single', 'untagged');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'tkd.band.' . $b);
}
$bandFilter = strtolower(trim((string)($_GET['band'] ?? 'all')));
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    tkdFail(400, 'invalid_parameter', 'Unknown band');
}

$keywordRs = $db->get_recordset(
    "SELECT id, keyword FROM {$tbl['keywords']} " .
    "WHERE testproject_id = " . intval($tprojectId) . " ORDER BY keyword");
$keywordNames = array();
$keywordList = array();
if (is_array($keywordRs)) {
    foreach ($keywordRs as $r) {
        $kid = intval($r['id']);
        $name = tkdDecode($r['keyword']);
        $keywordNames[$kid] = $name;
        $keywordList[] = array('id' => $kid, 'name' => $name);
    }
}
usort($keywordList, function ($a, $b) {
    return strcasecmp($a['name'], $b['name']);
});

$keywordId = tkdPositiveInt($_GET['keyword_id'] ?? null);
if ($keywordId > 0 && !isset($keywordNames[$keywordId])) {
    tkdFail(400, 'invalid_parameter', 'Unknown keyword_id');
}

$q = tkdTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    tkdFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

$filterPayload = array(
    'suite_id' => $suiteId,
    'band' => $bandFilter,
    'keyword_id' => $keywordId,
    'q' => $q,
);
$filtersPayload = array(
    'suites' => $suiteList,
    'bands' => $bandCatalogue,
    'keywords' => $keywordList,
);

if ($action === 'init') {
    tkdOut(array(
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
                    'summary' => tkdDecode($r['summary']),
                    'active' => intval($r['active']),
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                    'keywords' => array(),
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
            "SELECT tk.tcversion_id, tk.keyword_id " .
            "FROM {$tbl['testcase_keywords']} tk " .
            "JOIN {$tbl['keywords']} k ON k.id = tk.keyword_id " .
            "WHERE k.testproject_id = " . intval($tprojectId) .
            " AND tk.tcversion_id IN (" . $in . ") " .
            "ORDER BY tk.tcversion_id, tk.keyword_id");
        if (is_array($linkRs)) {
            foreach ($linkRs as $r) {
                $vid = intval($r['tcversion_id']);
                $kid = intval($r['keyword_id']);
                if (!isset($keywordNames[$kid])) {
                    continue;
                }
                $linksByVersion[$vid][$kid] = $keywordNames[$kid];
            }
        }
    }
}

$latest = array();
foreach ($versionsByCase as $cid => $list) {
    $count = count($list);
    for ($i = 0; $i < $count; $i++) {
        $v = &$list[$i];
        $kv = isset($linksByVersion[$v['tcversion_id']]) ? $linksByVersion[$v['tcversion_id']] : array();
        $tags = array();
        foreach ($kv as $kid => $name) {
            $tags[] = array('keyword_id' => intval($kid), 'name' => $name);
        }
        usort($tags, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        $v['keywords'] = $tags;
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
                                  $projectPrefix, $tkdWalk) {
    $m = $latest[$id] ?? null;
    $versionList = $versionsByCase[$id] ?? array();
    $latestMap = array();
    $olderMap = array();
    $versionRows = array();
    foreach ($versionList as $v) {
        $isLatest = ($m !== null && intval($v['tcversion_id']) === intval($m['tcversion_id']));
        $map = array();
        foreach ($v['keywords'] as $t) {
            $kid = intval($t['keyword_id']);
            $map[$kid] = $t['name'];
            if ($isLatest) {
                $latestMap[$kid] = $t['name'];
            } else {
                $olderMap[$kid] = $t['name'];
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
            'keywords' => $v['keywords'],
            'keyword_count' => count($map),
        );
    }
    usort($versionRows, function ($a, $b) {
        return $b['version'] - $a['version'];
    });

    $nVersions = count($versionRows);
    $nLatest = count($latestMap);
    $nOlder = count($olderMap);

    $lostMap = array();
    foreach ($olderMap as $kid => $name) {
        if (!isset($latestMap[$kid])) {
            $lostMap[$kid] = $name;
        }
    }
    $addedMap = array();
    if ($nVersions > 1) {
        foreach ($latestMap as $kid => $name) {
            if (!isset($olderMap[$kid])) {
                $addedMap[$kid] = $name;
            }
        }
    }
    $stableMap = array();
    foreach ($latestMap as $kid => $name) {
        if (isset($olderMap[$kid])) {
            $stableMap[$kid] = $name;
        }
    }
    ksort($lostMap);
    ksort($addedMap);
    ksort($stableMap);
    $toList = function ($map) {
        $out = array();
        foreach ($map as $kid => $name) {
            $out[] = array('keyword_id' => intval($kid), 'name' => $name);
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
        $band = 'untagged';
    }

    $allTags = $latestMap;
    foreach ($olderMap as $kid => $name) {
        $allTags[$kid] = $name;
    }
    $ext = $m ? intval($m['external_id']) : 0;
    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $tkdWalk($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'tcversion_id' => $m ? intval($m['tcversion_id']) : 0,
        'summary' => $m ? $m['summary'] : '',
        'active' => $m ? intval($m['active']) : 0,
        'modification_ts' => $m ? $m['modification_ts'] : '',
        'versions_count' => $nVersions,
        'latest_keywords' => $nLatest,
        'older_keywords' => $nOlder,
        'lost_count' => $nLost,
        'added_count' => $nAdded,
        'stable_count' => $nStable,
        'lost' => $lost,
        'added' => $added,
        'stable' => $stable,
        'all_keywords' => $toList($allTags),
        'latest_tags' => $m ? $m['keywords'] : array(),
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
$taggedCases = 0;
$everTaggedCases = 0;
$keywordUsage = array();
foreach ($allCases as $e) {
    $bandCounts[$e['band']]++;
    $totalVersions += $e['versions_count'];
    $totalLatestLinks += $e['latest_keywords'];
    $totalOlderLinks += $e['older_keywords'];
    $totalLostLinks += $e['lost_count'];
    $totalAddedLinks += $e['added_count'];
    $totalStableLinks += $e['stable_count'];
    if ($e['latest_keywords'] > 0) {
        $taggedCases++;
    }
    if (!empty($e['all_keywords'])) {
        $everTaggedCases++;
    }
    foreach ($e['all_keywords'] as $t) {
        $kid = intval($t['keyword_id']);
        $keywordUsage[$kid] = ($keywordUsage[$kid] ?? 0) + 1;
    }
}

$coverage = $totalCases > 0 ? round(100.0 * $taggedCases / $totalCases, 1) : 0.0;
$lossCases = $bandCounts['lost_all'] + $bandCounts['lost_some'];
$driftCases = $lossCases + $bandCounts['added'];
$driftRate = $totalCases > 0 ? round(100.0 * $driftCases / $totalCases, 1) : 0.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($lossCases > 0) {
    $verdict = 'lost';
} elseif ($bandCounts['added'] > 0) {
    $verdict = 'growing';
} elseif ($bandCounts['untagged'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'stable';
}

$summary = array(
    'cases' => $totalCases,
    'versions' => $totalVersions,
    'keywords_catalogue' => count($keywordNames),
    'keywords_in_use' => count($keywordUsage),
    'tagged_cases' => $taggedCases,
    'untagged_cases' => $bandCounts['untagged'],
    'ever_tagged_cases' => $everTaggedCases,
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
    if ($keywordId > 0) {
        $found = false;
        foreach ($e['all_keywords'] as $t) {
            if (intval($t['keyword_id']) === $keywordId) {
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
        foreach ($e['all_keywords'] as $t) {
            $hayParts[] = $t['name'];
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
              'stable' => 3, 'single' => 4, 'untagged' => 5);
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
    $tcaseId = tkdPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tkdFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($scope[$tcaseId])) {
        tkdFail(404, 'tcase_not_found', 'Test case not found in this scope');
    }
    tkdOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $evaluate($tcaseId),
    ));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'tc-keyword-drift-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_id', 'tcase_name', 'suite_path', 'version',
        'versions_count', 'band', 'latest_keywords', 'older_keywords',
        'lost_count', 'added_count', 'stable_count', 'lost_tags',
        'added_tags', 'stable_tags', 'latest_tags', 'modification_ts',
    );
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fwrite($out, implode(';', array_map('tkdCsvCell', $cols)) . "\r\n");
    foreach ($rows as $r) {
        $tags = function ($list) {
            return implode(', ', array_map(function ($t) { return $t['name']; }, $list));
        };
        $line = array(
            $r['tcase_id'], $r['external_full'], $r['tcase_name'], $r['suite_path'],
            $r['version'], $r['versions_count'], $r['band'], $r['latest_keywords'],
            $r['older_keywords'], $r['lost_count'], $r['added_count'], $r['stable_count'],
            $tags($r['lost']), $tags($r['added']), $tags($r['stable']),
            $tags($r['latest_tags']), $r['modification_ts'],
        );
        fwrite($out, implode(';', array_map('tkdCsvCell', $line)) . "\r\n");
    }
    fclose($out);
    exit;
}

tkdOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filtersPayload,
    'filter' => $filterPayload,
    'summary' => $summary,
    'rows' => $rows,
));
