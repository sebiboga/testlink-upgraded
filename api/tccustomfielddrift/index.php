<?php
/**
 * Test Case Custom Field Value Drift report - BFF (Refs #2205).
 *
 * Net-new read-only project report (gui/templates/testcases/tcCustomFieldDrift.html).
 * Answers whether design custom-field values survive redesign: for EVERY design
 * version of every test case of the addressed project it reads
 * cfield_design_values and reconstructs the per-version field-value maps, then
 * compares the latest design version with the union of all earlier versions.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&field_id=F][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C[&suite_id=S]
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&field_id=F][&q=TEXT]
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

function tcfdOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tcfdFail($httpCode, $code, $message = '')
{
    tcfdOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tcfdPositiveInt($raw)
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

function tcfdDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tcfdTrim($value)
{
    $s = (string)$value;
    if (function_exists('mb_scrub') && function_exists('mb_check_encoding') &&
        !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_scrub($s, 'UTF-8');
    }
    $t = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $s);
    return is_string($t) ? $t : $s;
}

function tcfdLower($s)
{
    return function_exists('mb_strtolower')
        ? mb_strtolower((string)$s, 'UTF-8')
        : strtolower((string)$s);
}

function tcfdCsvCell($v)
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
    tcfdFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tcfdFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tcfdFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tcfdFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = tcfdPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tcfdPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tcfdFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tccustomfielddrift: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tcfdFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions', 'custom_fields',
    'cfield_testprojects', 'cfield_design_values',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    tcfdFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tcfdDecode($project['project_name']),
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
            $suites[$id] = array('name' => tcfdDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tcfdDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePathCache = array();
$tcfdWalk = function ($id) use (&$suitePathCache, &$suites) {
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
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $tcfdWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$suiteId = tcfdPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tcfdFail(400, 'invalid_request', 'Unknown suite_id');
}

$bands = array('lost_all', 'lost_some', 'changed', 'added', 'stable', 'single', 'untagged');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'tcfd.band.' . $b);
}
$bandFilter = strtolower(trim((string)($_GET['band'] ?? 'all')));
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    tcfdFail(400, 'invalid_parameter', 'Unknown band');
}

$fieldRs = $db->get_recordset(
    "SELECT cf.id, cf.name, cf.label " .
    "FROM {$tbl['custom_fields']} cf " .
    "JOIN {$tbl['cfield_testprojects']} ct ON ct.field_id = cf.id " .
    "WHERE ct.testproject_id = " . intval($tprojectId) .
    " AND ct.active = 1 AND cf.enable_on_design = 1 AND cf.show_on_design = 1 " .
    "ORDER BY ct.display_order, cf.name");
$fieldNames = array();
$fieldLabels = array();
$fieldList = array();
if (is_array($fieldRs)) {
    foreach ($fieldRs as $r) {
        $fid = intval($r['id']);
        $name = tcfdDecode($r['name']);
        $label = tcfdTrim(tcfdDecode($r['label'] !== '' ? $r['label'] : $r['name']));
        $fieldNames[$fid] = $name;
        $fieldLabels[$fid] = $label;
        $fieldList[] = array('id' => $fid, 'name' => $name, 'label' => $label);
    }
}
usort($fieldList, function ($a, $b) {
    return strcasecmp($a['label'], $b['label']);
});

$fieldId = tcfdPositiveInt($_GET['field_id'] ?? null);
if ($fieldId > 0 && !isset($fieldNames[$fieldId])) {
    tcfdFail(400, 'invalid_parameter', 'Unknown field_id');
}

$q = tcfdTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    tcfdFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

$filterPayload = array(
    'suite_id' => $suiteId,
    'band' => $bandFilter,
    'field_id' => $fieldId,
    'q' => $q,
);
$filtersPayload = array(
    'suites' => $suiteList,
    'bands' => $bandCatalogue,
    'fields' => $fieldList,
);

if ($action === 'init') {
    tcfdOut(array(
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
                    'summary' => tcfdDecode($r['summary']),
                    'active' => intval($r['active']),
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                    'fields' => array(),
                );
                $versionsByCase[$cid][] = $entry;
                $versionToCase[$vid] = $cid;
                $allVersionIds[] = $vid;
            }
        }
    }
}

$valuesByVersion = array();
if (count($allVersionIds) > 0) {
    foreach (array_chunk($allVersionIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $valRs = $db->get_recordset(
            "SELECT cdv.node_id, cdv.field_id, cdv.value " .
            "FROM {$tbl['cfield_design_values']} cdv " .
            "WHERE cdv.node_id IN (" . $in . ") " .
            "ORDER BY cdv.node_id, cdv.field_id");
        if (is_array($valRs)) {
            foreach ($valRs as $r) {
                $vid = intval($r['node_id']);
                $fid = intval($r['field_id']);
                if (!isset($fieldNames[$fid])) {
                    continue;
                }
                $val = tcfdTrim(tcfdDecode($r['value']));
                if ($val === '') {
                    continue;
                }
                $valuesByVersion[$vid][$fid] = $val;
            }
        }
    }
}

$latest = array();
foreach ($versionsByCase as $cid => $list) {
    $count = count($list);
    for ($i = 0; $i < $count; $i++) {
        $v = &$list[$i];
        $vals = isset($valuesByVersion[$v['tcversion_id']]) ? $valuesByVersion[$v['tcversion_id']] : array();
        $fields = array();
        foreach ($vals as $fid => $val) {
            $fields[] = array('field_id' => intval($fid), 'name' => $fieldNames[$fid], 'label' => $fieldLabels[$fid], 'value' => $val);
        }
        usort($fields, function ($a, $b) {
            return strcasecmp($a['label'], $b['label']);
        });
        $v['fields'] = $fields;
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
                                  $fieldNames, $fieldLabels,
                                  $projectPrefix, $tcfdWalk) {
    $m = $latest[$id] ?? null;
    $versionList = $versionsByCase[$id] ?? array();
    $latestMap = array();
    $olderMap = array();
    $olderMulti = array();
    $versionRows = array();
    foreach ($versionList as $v) {
        $isLatest = ($m !== null && intval($v['tcversion_id']) === intval($m['tcversion_id']));
        $map = array();
        foreach ($v['fields'] as $f) {
            $fid = intval($f['field_id']);
            $map[$fid] = $f['value'];
            if ($isLatest) {
                $latestMap[$fid] = $f['value'];
            } else {
                if (!isset($olderMap[$fid])) {
                    $olderMap[$fid] = $f['value'];
                } elseif (tcfdLower($olderMap[$fid]) !== tcfdLower($f['value'])) {
                    $olderMulti[$fid] = true;
                }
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
            'fields' => $v['fields'],
            'field_count' => count($map),
        );
    }
    usort($versionRows, function ($a, $b) {
        return $b['version'] - $a['version'];
    });

    $nVersions = count($versionRows);
    $nLatest = count($latestMap);
    $nOlder = count($olderMap);

    $lost = array();
    $changed = array();
    $added = array();
    $stable = array();
    foreach ($latestMap as $fid => $val) {
        if (!isset($olderMap[$fid])) {
            if ($nVersions > 1) {
                $added[] = array('field_id' => intval($fid), 'name' => $fieldNames[$fid], 'label' => $fieldLabels[$fid], 'value' => $val);
            }
        } elseif (!empty($olderMulti[$fid]) || tcfdLower($olderMap[$fid]) !== tcfdLower($val)) {
            $changed[] = array('field_id' => intval($fid), 'name' => $fieldNames[$fid], 'label' => $fieldLabels[$fid], 'value' => $val, 'older_value' => empty($olderMulti[$fid]) ? $olderMap[$fid] : '');
        } else {
            $stable[] = array('field_id' => intval($fid), 'name' => $fieldNames[$fid], 'label' => $fieldLabels[$fid], 'value' => $val);
        }
    }
    foreach ($olderMap as $fid => $val) {
        if (!isset($latestMap[$fid])) {
            $lost[] = array('field_id' => intval($fid), 'name' => $fieldNames[$fid], 'label' => $fieldLabels[$fid], 'value' => $val);
        }
    }
    usort($lost, function ($a, $b) { return strcasecmp($a['label'], $b['label']); });
    usort($changed, function ($a, $b) { return strcasecmp($a['label'], $b['label']); });
    usort($added, function ($a, $b) { return strcasecmp($a['label'], $b['label']); });
    usort($stable, function ($a, $b) { return strcasecmp($a['label'], $b['label']); });

    $nLost = count($lost);
    $nChanged = count($changed);
    $nAdded = count($added);
    $nStable = count($stable);

    if ($nOlder > 0 && $nLatest === 0) {
        $band = 'lost_all';
    } elseif ($nLost > 0) {
        $band = 'lost_some';
    } elseif ($nChanged > 0) {
        $band = 'changed';
    } elseif ($nAdded > 0) {
        $band = 'added';
    } elseif ($nLatest > 0 && $nVersions > 1) {
        $band = 'stable';
    } elseif ($nLatest > 0) {
        $band = 'single';
    } else {
        $band = 'untagged';
    }

    $allFields = $latestMap;
    foreach ($olderMap as $fid => $val) {
        $allFields[$fid] = $val;
    }
    $ext = $m ? intval($m['external_id']) : 0;
    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'has_external_id' => ($ext > 0),
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $tcfdWalk($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'tcversion_id' => $m ? intval($m['tcversion_id']) : 0,
        'summary' => $m ? $m['summary'] : '',
        'active' => $m ? intval($m['active']) : 0,
        'modification_ts' => $m ? $m['modification_ts'] : '',
        'versions_count' => $nVersions,
        'latest_fields' => $nLatest,
        'older_fields' => $nOlder,
        'lost_count' => $nLost,
        'changed_count' => $nChanged,
        'added_count' => $nAdded,
        'stable_count' => $nStable,
        'lost' => $lost,
        'changed' => $changed,
        'added' => $added,
        'stable' => $stable,
        'all_field_ids' => array_map('intval', array_keys($allFields)),
        'latest_field_values' => $m ? $m['fields'] : array(),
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
$totalLatestValues = 0;
$totalOlderValues = 0;
$totalLostValues = 0;
$totalChangedValues = 0;
$totalAddedValues = 0;
$totalStableValues = 0;
$valuedCases = 0;
$everValuedCases = 0;
$fieldUsage = array();
foreach ($allCases as $e) {
    $bandCounts[$e['band']]++;
    $totalVersions += $e['versions_count'];
    $totalLatestValues += $e['latest_fields'];
    $totalOlderValues += $e['older_fields'];
    $totalLostValues += $e['lost_count'];
    $totalChangedValues += $e['changed_count'];
    $totalAddedValues += $e['added_count'];
    $totalStableValues += $e['stable_count'];
    if ($e['latest_fields'] > 0) {
        $valuedCases++;
    }
    if (!empty($e['all_field_ids'])) {
        $everValuedCases++;
    }
    foreach ($e['all_field_ids'] as $fid) {
        $fieldUsage[$fid] = ($fieldUsage[$fid] ?? 0) + 1;
    }
}

$coverage = $totalCases > 0 ? round(100.0 * $valuedCases / $totalCases, 1) : 0.0;
$lossCases = $bandCounts['lost_all'] + $bandCounts['lost_some'];
$driftCases = $lossCases + $bandCounts['changed'] + $bandCounts['added'];
$driftRate = $totalCases > 0 ? round(100.0 * $driftCases / $totalCases, 1) : 0.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($lossCases > 0) {
    $verdict = 'lost';
} elseif ($bandCounts['changed'] > 0 || $bandCounts['added'] > 0) {
    $verdict = 'drift';
} elseif ($bandCounts['untagged'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'stable';
}

$summary = array(
    'cases' => $totalCases,
    'versions' => $totalVersions,
    'fields_catalogue' => count($fieldNames),
    'fields_in_use' => count($fieldUsage),
    'valued_cases' => $valuedCases,
    'untagged_cases' => $bandCounts['untagged'],
    'ever_valued_cases' => $everValuedCases,
    'coverage_pct' => $coverage,
    'latest_values' => $totalLatestValues,
    'older_values' => $totalOlderValues,
    'lost_values' => $totalLostValues,
    'changed_values' => $totalChangedValues,
    'added_values' => $totalAddedValues,
    'stable_values' => $totalStableValues,
    'lost_all' => $bandCounts['lost_all'],
    'lost_some' => $bandCounts['lost_some'],
    'loss_cases' => $lossCases,
    'changed' => $bandCounts['changed'],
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
    if ($fieldId > 0 && !in_array($fieldId, $e['all_field_ids'], true)) {
        continue;
    }
    if ($q !== '') {
        $hayParts = array($e['tcase_name'], $e['external_full'], $e['suite_path'], $e['summary']);
        foreach ($e['latest_field_values'] as $f) {
            $hayParts[] = $f['label'];
            $hayParts[] = $f['value'];
        }
        foreach (array_merge($e['lost'], $e['changed'], $e['added']) as $f) {
            $hayParts[] = $f['label'];
            $hayParts[] = $f['value'];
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
$rank = array('lost_all' => 0, 'lost_some' => 1, 'changed' => 2,
              'added' => 3, 'stable' => 4, 'single' => 5, 'untagged' => 6);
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
    $tcaseId = tcfdPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tcfdFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($scope[$tcaseId])) {
        tcfdFail(404, 'tcase_not_found', 'Test case not found in this scope');
    }
    tcfdOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $evaluate($tcaseId),
    ));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'tc-custom-field-drift-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_full', 'tcase_name', 'suite_path', 'version',
        'versions_count', 'band', 'latest_fields', 'older_fields',
        'lost_count', 'changed_count', 'added_count', 'stable_count',
        'lost_fields', 'changed_fields', 'added_fields', 'latest_values',
        'modification_ts',
    );
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fwrite($out, implode(';', array_map('tcfdCsvCell', $cols)) . "\r\n");
    foreach ($rows as $r) {
        $pairs = function ($list) {
            return implode(', ', array_map(function ($f) {
                if (isset($f['older_value']) && $f['older_value'] !== '') {
                    return $f['label'] . ': ' . $f['older_value'] . ' -> ' . $f['value'];
                }
                return $f['label'] . ': ' . $f['value'];
            }, $list));
        };
        $line = array(
            $r['tcase_id'], $r['external_full'], $r['tcase_name'], $r['suite_path'],
            $r['version'], $r['versions_count'], $r['band'], $r['latest_fields'],
            $r['older_fields'], $r['lost_count'], $r['changed_count'],
            $r['added_count'], $r['stable_count'],
            $pairs($r['lost']), $pairs($r['changed']), $pairs($r['added']),
            $pairs($r['latest_field_values']), $r['modification_ts'],
        );
        fwrite($out, implode(';', array_map('tcfdCsvCell', $line)) . "\r\n");
    }
    fclose($out);
    exit;
}

tcfdOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filtersPayload,
    'filter' => $filterPayload,
    'summary' => $summary,
    'rows' => $rows,
));
