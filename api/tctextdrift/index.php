<?php
/**
 * Test Case Narrative Drift report - BFF (Refs #2206).
 *
 * Net-new read-only project report (gui/templates/testcases/tcTextDrift.html).
 * Reconstructs the narrative (summary + preconditions) of EVERY design version
 * of every test case of the addressed project and compares the latest design
 * version with the union of all earlier versions, classifying text continuity.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&field=F][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C[&suite_id=S]
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&field=F][&q=TEXT]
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

function tctdOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tctdFail($httpCode, $code, $message = '')
{
    tctdOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tctdPositiveInt($raw)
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

function tctdDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tctdLen($value)
{
    $s = (string)$value;
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function tctdTrim($value)
{
    if (is_array($value)) {
        tctdFail(400, 'invalid_parameter', 'Invalid text parameter');
    }
    $s = (string)$value;
    if (function_exists('mb_scrub') && function_exists('mb_check_encoding') &&
        !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_scrub($s, 'UTF-8');
    }
    $t = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $s);
    return is_string($t) ? $t : $s;
}

function tctdNormalize($value)
{
    $s = tctdDecode($value);
    if (function_exists('mb_scrub') && function_exists('mb_check_encoding') &&
        !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_scrub($s, 'UTF-8');
    }
    $s = strip_tags($s);
    $s = preg_replace('/[\s\x{00A0}]+/u', ' ', $s);
    return is_string($s) ? tctdTrim($s) : '';
}

function tctdLower($s)
{
    return function_exists('mb_strtolower')
        ? mb_strtolower((string)$s, 'UTF-8')
        : strtolower((string)$s);
}

function tctdWords($text)
{
    $words = array();
    if (preg_match_all('/[\p{L}\p{N}]+/u', tctdLower($text), $m)) {
        foreach ($m[0] as $w) {
            $words[$w] = true;
        }
    }
    return array_keys($words);
}

function tctdCsvCell($v)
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
    tctdFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tctdFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tctdFail(401, 'not_authenticated', 'User not found');
}

if (isset($_GET['action']) && is_array($_GET['action'])) {
    tctdFail(400, 'invalid_request', 'Unknown action');
}
$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tctdFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = tctdPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tctdPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tctdFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tctextdrift: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tctdFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array('testprojects', 'nodes_hierarchy', 'tcversions'));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    tctdFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tctdDecode($project['project_name']),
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
            $suites[$id] = array('name' => tctdDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tctdDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePathCache = array();
$tctdWalk = function ($id) use (&$suitePathCache, &$suites) {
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
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $tctdWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$suiteId = tctdPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tctdFail(400, 'invalid_request', 'Unknown suite_id');
}

$bands = array('lost_all', 'lost_some', 'changed', 'added', 'stable', 'single', 'blank');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'tctd.band.' . $b);
}
if (isset($_GET['band']) && is_array($_GET['band'])) {
    tctdFail(400, 'invalid_parameter', 'Unknown band');
}
$bandFilter = strtolower(trim((string)($_GET['band'] ?? 'all')));
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    tctdFail(400, 'invalid_parameter', 'Unknown band');
}

$fields = array('summary', 'preconditions');
if (isset($_GET['field']) && is_array($_GET['field'])) {
    tctdFail(400, 'invalid_parameter', 'Unknown field');
}
$fieldFilter = strtolower(trim((string)($_GET['field'] ?? 'all')));
if ($fieldFilter !== 'all' && !in_array($fieldFilter, $fields, true)) {
    tctdFail(400, 'invalid_parameter', 'Unknown field');
}
$fieldCatalogue = array();
foreach ($fields as $f) {
    $fieldCatalogue[] = array('key' => $f, 'label_key' => 'tctd.field.' . $f);
}

$q = tctdTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    tctdFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = tctdLower($q);

$filterPayload = array(
    'suite_id' => $suiteId,
    'band' => $bandFilter,
    'field' => $fieldFilter,
    'q' => $q,
);
$filtersPayload = array(
    'suites' => $suiteList,
    'bands' => $bandCatalogue,
    'fields' => $fieldCatalogue,
);

if ($action === 'init') {
    tctdOut(array(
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
if (count($scopeIds) > 0) {
    foreach (array_chunk($scopeIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.version, " .
            "       tv.tc_external_id, tv.summary, tv.preconditions, tv.active, " .
            "       tv.creation_ts, tv.modification_ts " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $r) {
                $cid = intval($r['tcase_id']);
                $versionsByCase[$cid][] = array(
                    'tcversion_id' => intval($r['tcversion_id']),
                    'version' => intval($r['version']),
                    'external_id' => intval($r['tc_external_id']),
                    'summary' => tctdNormalize($r['summary']),
                    'preconditions' => tctdNormalize($r['preconditions']),
                    'active' => intval($r['active']),
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                );
            }
        }
    }
}

$latest = array();
foreach ($versionsByCase as $cid => $list) {
    $count = count($list);
    for ($i = 0; $i < $count; $i++) {
        $v = $list[$i];
        if (!isset($latest[$cid]) ||
            $v['version'] > $latest[$cid]['version'] ||
            ($v['version'] === $latest[$cid]['version'] &&
             $v['tcversion_id'] >= $latest[$cid]['tcversion_id'])) {
            $latest[$cid] = $v;
        }
    }
}

$evaluate = function ($id) use ($cases, $latest, $versionsByCase, $fields,
                                  $projectPrefix, $tctdWalk) {
    $m = $latest[$id] ?? null;
    $versionList = $versionsByCase[$id] ?? array();
    $fieldInfo = array();
    $lost = array();
    $changed = array();
    $added = array();
    $stable = array();

    foreach ($fields as $f) {
        $latestVal = $m ? $m[$f] : '';
        $olderVals = array();
        $olderSeen = array();
        $olderWords = array();
        $nOlderVersions = 0;
        foreach ($versionList as $v) {
            if ($m !== null && intval($v['tcversion_id']) === intval($m['tcversion_id'])) {
                continue;
            }
            $nOlderVersions++;
            $val = $v[$f];
            if ($val === '') {
                continue;
            }
            $key = tctdLower($val);
            if (!isset($olderSeen[$key])) {
                $olderSeen[$key] = true;
                $olderVals[] = $val;
            }
            foreach (tctdWords($val) as $w) {
                $olderWords[$w] = true;
            }
        }

        $status = 'blank';
        $retention = 0;
        $entry = array(
            'field' => $f,
            'label_key' => 'tctd.field.' . $f,
            'status' => 'blank',
            'retention_pct' => 0,
            'latest_len' => tctdLen($latestVal),
            'older_count' => count($olderVals),
            'value' => $latestVal,
            'older_value' => '',
        );

        if ($latestVal === '' && count($olderVals) === 0) {
            $status = 'blank';
        } elseif (count($versionList) === 1 && $latestVal !== '') {
            $status = 'single';
            $retention = 100;
        } elseif ($latestVal === '' && count($olderVals) > 0) {
            $status = 'lost';
            $entry['older_value'] = $olderVals[0];
        } elseif ($latestVal !== '' && count($olderVals) === 0) {
            $status = 'added';
            $retention = 100;
        } else {
            $equal = true;
            foreach ($olderVals as $ov) {
                if (tctdLower($ov) !== tctdLower($latestVal)) {
                    $equal = false;
                    break;
                }
            }
            if ($equal) {
                $status = 'stable';
                $retention = 100;
            } else {
                $status = 'changed';
                $olderWordKeys = array_keys($olderWords);
                $latestWords = tctdWords($latestVal);
                if (count($olderWordKeys) > 0) {
                    $kept = 0;
                    foreach ($latestWords as $w) {
                        if (isset($olderWords[$w])) {
                            $kept++;
                        }
                    }
                    $retention = (int)round(100.0 * $kept / count($olderWordKeys));
                } else {
                    $retention = 100;
                }
                $entry['older_value'] = $olderVals[0];
            }
        }

        $entry['status'] = $status;
        $entry['retention_pct'] = $retention;
        $fieldInfo[$f] = $entry;

        if ($status === 'lost') {
            $lost[] = $entry;
        } elseif ($status === 'changed') {
            $changed[] = $entry;
        } elseif ($status === 'added' && $nOlderVersions > 0) {
            $added[] = $entry;
        } elseif ($status === 'stable') {
            $stable[] = $entry;
        }
    }

    $nLost = count($lost);
    $nChanged = count($changed);
    $nAdded = count($added);
    $nStable = count($stable);
    $nVersions = count($versionList);

    if ($nLost === count($fields) && $nLost > 0) {
        $band = 'lost_all';
    } elseif ($nLost > 0) {
        $band = 'lost_some';
    } elseif ($nChanged > 0) {
        $band = 'changed';
    } elseif ($nAdded > 0) {
        $band = 'added';
    } elseif ($nStable > 0) {
        $band = 'stable';
    } elseif ($fieldInfo['summary']['status'] === 'single' ||
              $fieldInfo['preconditions']['status'] === 'single') {
        $band = 'single';
    } else {
        $band = 'blank';
    }

    $ext = $m ? intval($m['external_id']) : 0;
    $versionRows = array();
    foreach ($versionList as $v) {
        $versionRows[] = array(
            'tcversion_id' => intval($v['tcversion_id']),
            'version' => intval($v['version']),
            'active' => intval($v['active']),
            'creation_ts' => $v['creation_ts'],
            'modification_ts' => $v['modification_ts'],
            'is_latest' => ($m !== null && intval($v['tcversion_id']) === intval($m['tcversion_id'])),
            'summary' => $v['summary'],
            'preconditions' => $v['preconditions'],
            'summary_len' => tctdLen($v['summary']),
            'preconditions_len' => tctdLen($v['preconditions']),
        );
    }
    usort($versionRows, function ($a, $b) {
        return $b['version'] - $a['version'];
    });

    $searchText = $cases[$id]['name'] . ' ' .
                  (($ext > 0) ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '') . ' ' .
                  $tctdWalk($cases[$id]['suite']) . ' ' .
                  ($m ? ($m['summary'] . ' ' . $m['preconditions']) : '');
    foreach ($versionList as $v) {
        $searchText .= ' ' . $v['summary'] . ' ' . $v['preconditions'];
    }

    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'has_external_id' => ($ext > 0),
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $tctdWalk($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'tcversion_id' => $m ? intval($m['tcversion_id']) : 0,
        'summary' => $m ? $m['summary'] : '',
        'preconditions' => $m ? $m['preconditions'] : '',
        'active' => $m ? intval($m['active']) : 0,
        'modification_ts' => $m ? $m['modification_ts'] : '',
        'versions_count' => $nVersions,
        'fields' => $fieldInfo,
        'lost_count' => $nLost,
        'changed_count' => $nChanged,
        'added_count' => $nAdded,
        'stable_count' => $nStable,
        'lost' => $lost,
        'changed' => $changed,
        'added' => $added,
        'stable' => $stable,
        'narrative_chars' => ($m ? tctdLen($m['summary']) + tctdLen($m['preconditions']) : 0),
        'band' => $band,
        'versions' => $versionRows,
        'search_text' => $searchText,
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
$totalNarrativeChars = 0;
$narrativeCases = 0;
$fieldStatusCounts = array();
foreach ($fields as $f) {
    $fieldStatusCounts[$f] = array('blank' => 0, 'single' => 0, 'lost' => 0,
                                   'changed' => 0, 'added' => 0, 'stable' => 0);
}
$retentionSum = 0;
$retentionCount = 0;
foreach ($allCases as $e) {
    $bandCounts[$e['band']]++;
    $totalVersions += $e['versions_count'];
    $totalNarrativeChars += $e['narrative_chars'];
    if ($e['narrative_chars'] > 0) {
        $narrativeCases++;
    }
    foreach ($fields as $f) {
        $st = $e['fields'][$f]['status'];
        $fieldStatusCounts[$f][$st]++;
        if (in_array($st, array('changed', 'stable', 'single'), true)) {
            $retentionSum += $e['fields'][$f]['retention_pct'];
            $retentionCount++;
        }
    }
}

$coverage = $totalCases > 0 ? round(100.0 * $narrativeCases / $totalCases, 1) : 0.0;
$lossCases = $bandCounts['lost_all'] + $bandCounts['lost_some'];
$driftCases = $lossCases + $bandCounts['changed'] + $bandCounts['added'];
$driftRate = $totalCases > 0 ? round(100.0 * $driftCases / $totalCases, 1) : 0.0;
$avgChars = $totalCases > 0 ? (int)round($totalNarrativeChars / $totalCases) : 0;
$avgRetention = $retentionCount > 0 ? round($retentionSum / $retentionCount, 1) : 0.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($lossCases > 0) {
    $verdict = 'lost';
} elseif ($bandCounts['changed'] > 0 || $bandCounts['added'] > 0) {
    $verdict = 'drift';
} elseif ($bandCounts['blank'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'stable';
}

$summary = array(
    'cases' => $totalCases,
    'versions' => $totalVersions,
    'narrative_cases' => $narrativeCases,
    'blank_cases' => $bandCounts['blank'],
    'narrative_coverage_pct' => $coverage,
    'avg_narrative_chars' => $avgChars,
    'avg_retention_pct' => $avgRetention,
    'lost_all' => $bandCounts['lost_all'],
    'lost_some' => $bandCounts['lost_some'],
    'loss_cases' => $lossCases,
    'changed' => $bandCounts['changed'],
    'added' => $bandCounts['added'],
    'stable' => $bandCounts['stable'],
    'single' => $bandCounts['single'],
    'drift_cases' => $driftCases,
    'drift_rate' => $driftRate,
    'fields' => $fieldStatusCounts,
    'verdict' => $verdict,
);

$rows = array();
foreach ($allCases as $e) {
    if ($bandFilter !== 'all' && $e['band'] !== $bandFilter) {
        continue;
    }
    if ($fieldFilter !== 'all') {
        $fi = $e['fields'][$fieldFilter];
        if ($fi['latest_len'] === 0 && $fi['older_count'] === 0) {
            continue;
        }
    }
    if ($q !== '') {
        if (strpos(tctdLower($e['search_text']), $qLower) === false) {
            continue;
        }
    }
    unset($e['versions'], $e['search_text']);
    $rows[] = $e;
}
$rank = array('lost_all' => 0, 'lost_some' => 1, 'changed' => 2,
              'added' => 3, 'stable' => 4, 'single' => 5, 'blank' => 6);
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
    $tcaseId = tctdPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tctdFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($scope[$tcaseId])) {
        tctdFail(404, 'tcase_not_found', 'Test case not found in this scope');
    }
    $case = $evaluate($tcaseId);
    unset($case['search_text']);
    tctdOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $case,
    ));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'tc-narrative-drift-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_full', 'tcase_name', 'suite_path', 'version',
        'versions_count', 'band', 'summary_status', 'summary_retention_pct',
        'preconditions_status', 'preconditions_retention_pct',
        'lost_count', 'changed_count', 'added_count', 'stable_count',
        'narrative_chars', 'modification_ts',
    );
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fwrite($out, implode(';', array_map('tctdCsvCell', $cols)) . "\r\n");
    foreach ($rows as $r) {
        $line = array(
            $r['tcase_id'], $r['external_full'], $r['tcase_name'], $r['suite_path'],
            $r['version'], $r['versions_count'], $r['band'],
            $r['fields']['summary']['status'], $r['fields']['summary']['retention_pct'],
            $r['fields']['preconditions']['status'], $r['fields']['preconditions']['retention_pct'],
            $r['lost_count'], $r['changed_count'], $r['added_count'], $r['stable_count'],
            $r['narrative_chars'], $r['modification_ts'],
        );
        fwrite($out, implode(';', array_map('tctdCsvCell', $line)) . "\r\n");
    }
    fclose($out);
    exit;
}

tctdOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filtersPayload,
    'filter' => $filterPayload,
    'summary' => $summary,
    'rows' => $rows,
));
