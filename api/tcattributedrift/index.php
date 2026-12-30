<?php
/**
 * Test Case Design Attribute Drift report - BFF (Refs #2208).
 *
 * Net-new read-only project report (gui/templates/testcases/tcAttributeDrift.html).
 * Compares the LATEST design version's importance, urgency and execution_type
 * against the union of all earlier design versions of every test case of the
 * addressed project, exposing priority downgrades, upgrades and automation flips.
 * Importance and execution_type come from tcversions; urgency is resolved per
 * tcversion from testplan_tcversions of the addressed project's plans (MAX
 * urgency across assignments, 0 when unassigned), matching planUrgency semantics.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&attribute=A][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C[&suite_id=S]
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&band=B][&attribute=A][&q=TEXT]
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

function tcadOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    if (($GLOBALS['method'] ?? 'GET') !== 'HEAD') {
        echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

function tcadFail($httpCode, $code, $message = '')
{
    tcadOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tcadPositiveInt($raw)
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

function tcadDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tcadTrim($value)
{
    $s = (string)$value;
    if (function_exists('mb_scrub') && function_exists('mb_check_encoding') &&
        !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_scrub($s, 'UTF-8');
    }
    $t = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $s);
    return is_string($t) ? $t : $s;
}

function tcadCsvCell($v)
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
    tcadFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tcadFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tcadFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tcadFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = tcadPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tcadPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tcadFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcattributedrift: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tcadFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions',
    'testplan_tcversions', 'testplans',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    tcadFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tcadDecode($project['project_name']),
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
            $suites[$id] = array('name' => tcadDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tcadDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePathCache = array();
$tcadWalk = function ($id) use (&$suitePathCache, &$suites) {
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
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $tcadWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$suiteId = tcadPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tcadFail(400, 'invalid_request', 'Unknown suite_id');
}

$bands = array('downgraded', 'upgraded', 'type_changed', 'stable', 'single');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'tcad.band.' . $b);
}
$bandFilter = strtolower(trim((string)($_GET['band'] ?? 'all')));
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    tcadFail(400, 'invalid_parameter', 'Unknown band');
}

$attributes = array('importance', 'urgency', 'execution_type');
$attributeCatalogue = array();
foreach ($attributes as $a) {
    $attributeCatalogue[] = array('key' => $a, 'label_key' => 'tcad.attr.' . $a);
}
$attributeFilter = strtolower(trim((string)($_GET['attribute'] ?? 'all')));
if ($attributeFilter !== 'all' && !in_array($attributeFilter, $attributes, true)) {
    tcadFail(400, 'invalid_parameter', 'Unknown attribute');
}

$q = tcadTrim($_GET['q'] ?? '');
if (strlen($q) > 200) {
    tcadFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

$filterPayload = array(
    'suite_id' => $suiteId,
    'band' => $bandFilter,
    'attribute' => $attributeFilter,
    'q' => $q,
);
$filtersPayload = array(
    'suites' => $suiteList,
    'bands' => $bandCatalogue,
    'attributes' => $attributeCatalogue,
);

if ($action === 'init') {
    tcadOut(array(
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
$latest = array();
$allVersionIds = array();
if (count($scopeIds) > 0) {
    foreach (array_chunk($scopeIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.version, " .
            "       tv.tc_external_id, tv.summary, tv.active, tv.importance, " .
            "       tv.execution_type, tv.estimated_exec_duration, " .
            "       tv.creation_ts, tv.modification_ts " .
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
                    'summary' => tcadDecode($r['summary']),
                    'active' => intval($r['active']),
                    'importance' => intval($r['importance']),
                    'urgency' => 0,
                    'execution_type' => intval($r['execution_type']),
                    'estimated_exec_duration' => ($r['estimated_exec_duration'] === null)
                        ? null : (float)$r['estimated_exec_duration'],
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                );
                $versionsByCase[$cid][] = $entry;
                $allVersionIds[] = $entry['tcversion_id'];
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

$urgencyByVersion = array();
foreach (array_chunk(array_unique($allVersionIds), 500) as $chunk) {
    $in = implode(',', array_map('intval', $chunk));
    $urgRs = $db->get_recordset(
        "SELECT tptcv.tcversion_id, MAX(tptcv.urgency) AS urgency " .
        "FROM {$tbl['testplan_tcversions']} tptcv " .
        "JOIN {$tbl['testplans']} tp ON tp.id = tptcv.testplan_id " .
        "WHERE tp.testproject_id = " . intval($tprojectId) .
        " AND tptcv.tcversion_id IN (" . $in . ") " .
        "GROUP BY tptcv.tcversion_id");
    if (is_array($urgRs)) {
        foreach ($urgRs as $r) {
            $urgencyByVersion[intval($r['tcversion_id'])] = intval($r['urgency']);
        }
    }
}
foreach ($versionsByCase as $cid => $vs) {
    foreach ($vs as $i => $v) {
        $versionsByCase[$cid][$i]['urgency'] = $urgencyByVersion[$v['tcversion_id']] ?? 0;
    }
}
foreach ($latest as $cid => $v) {
    $latest[$cid]['urgency'] = $urgencyByVersion[$v['tcversion_id']] ?? 0;
}

$attrLabel = function ($attr, $value) {
    $raw = (string)$value;
    if ($attr === 'importance' || $attr === 'urgency') {
        if ($value === 3) {
            return 'tcad.value.high';
        }
        if ($value === 2) {
            return 'tcad.value.medium';
        }
        if ($value === 1) {
            return 'tcad.value.low';
        }
        return 'tcad.value.unknown';
    }
    if ($attr === 'execution_type') {
        if ($value === 1) {
            return 'tcad.value.manual';
        }
        if ($value === 2) {
            return 'tcad.value.automated';
        }
        return 'tcad.value.unknown';
    }
    return $raw;
};

$evaluate = function ($id) use ($cases, $latest, $versionsByCase,
                                   $projectPrefix, $tcadWalk, $attrLabel) {
    $m = $latest[$id] ?? null;
    $versionList = $versionsByCase[$id] ?? array();
    usort($versionList, function ($a, $b) {
        return $b['version'] - $a['version'];
    });
    $versionRows = array();
    $olderValues = array('importance' => array(), 'urgency' => array(), 'execution_type' => array());
    foreach ($versionList as $v) {
        $isLatest = ($m !== null && intval($v['tcversion_id']) === intval($m['tcversion_id']));
        if (!$isLatest && $m !== null) {
            foreach ($olderValues as $attr => $dummy) {
                $olderValues[$attr][$v[$attr]] = true;
            }
        }
        $row = $v;
        $row['is_latest'] = $isLatest;
        $row['importance_key'] = $attrLabel('importance', $v['importance']);
        $row['urgency_key'] = $attrLabel('urgency', $v['urgency']);
        $row['execution_type_key'] = $attrLabel('execution_type', $v['execution_type']);
        $versionRows[] = $row;
    }

    $nVersions = count($versionRows);
    $drift = array();
    foreach ($olderValues as $attr => $values) {
        $changed = ($m !== null && count($values) > 0 && !isset($values[$m[$attr]]));
        $direction = 'none';
        if ($changed && count($values) > 0 && ($attr === 'importance' || $attr === 'urgency')) {
            $maxOlder = max(array_keys($values));
            $minOlder = min(array_keys($values));
            if ($m[$attr] < $maxOlder) {
                $direction = 'down';
            } elseif ($m[$attr] > $minOlder) {
                $direction = 'up';
            }
        } elseif ($changed) {
            $direction = 'changed';
        }
        $drift[$attr] = array(
            'changed' => $changed,
            'direction' => $direction,
            'older_count' => count($values),
        );
    }

    $downgraded = ($drift['importance']['direction'] === 'down' ||
                   $drift['urgency']['direction'] === 'down');
    $upgraded = ($drift['importance']['direction'] === 'up' ||
                 $drift['urgency']['direction'] === 'up');
    $typeChanged = $drift['execution_type']['changed'];

    if ($nVersions <= 1) {
        $band = 'single';
    } elseif ($downgraded) {
        $band = 'downgraded';
    } elseif ($typeChanged) {
        $band = 'type_changed';
    } elseif ($upgraded) {
        $band = 'upgraded';
    } else {
        $band = 'stable';
    }

    $changedCount = 0;
    foreach ($drift as $d) {
        if ($d['changed']) {
            $changedCount++;
        }
    }
    $ext = $m ? intval($m['external_id']) : 0;
    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $tcadWalk($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'tcversion_id' => $m ? intval($m['tcversion_id']) : 0,
        'summary' => $m ? $m['summary'] : '',
        'active' => $m ? intval($m['active']) : 0,
        'modification_ts' => $m ? $m['modification_ts'] : '',
        'importance' => $m ? intval($m['importance']) : 0,
        'urgency' => $m ? intval($m['urgency']) : 0,
        'execution_type' => $m ? intval($m['execution_type']) : 0,
        'estimated_exec_duration' => $m ? $m['estimated_exec_duration'] : null,
        'importance_key' => $m ? $attrLabel('importance', $m['importance']) : 'tcad.value.unknown',
        'urgency_key' => $m ? $attrLabel('urgency', $m['urgency']) : 'tcad.value.unknown',
        'execution_type_key' => $m ? $attrLabel('execution_type', $m['execution_type']) : 'tcad.value.unknown',
        'versions_count' => $nVersions,
        'drift' => $drift,
        'changed_attributes' => $changedCount,
        'downgraded' => $downgraded,
        'upgraded' => $upgraded,
        'type_changed' => $typeChanged,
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
$attrCounts = array('importance' => 0, 'urgency' => 0, 'execution_type' => 0);
$totalVersions = 0;
$highImportance = 0;
$highUrgency = 0;
$automated = 0;
$downImp = 0;
$downUrg = 0;
$upImp = 0;
$upUrg = 0;
foreach ($allCases as $e) {
    $bandCounts[$e['band']]++;
    $totalVersions += $e['versions_count'];
    if ($e['importance'] === 3) {
        $highImportance++;
    }
    if ($e['urgency'] === 3) {
        $highUrgency++;
    }
    if ($e['execution_type'] === 2) {
        $automated++;
    }
    foreach ($attrCounts as $attr => $dummy) {
        if (!empty($e['drift'][$attr]['changed'])) {
            $attrCounts[$attr]++;
        }
    }
    if ($e['drift']['importance']['direction'] === 'down') {
        $downImp++;
    }
    if ($e['drift']['urgency']['direction'] === 'down') {
        $downUrg++;
    }
    if ($e['drift']['importance']['direction'] === 'up') {
        $upImp++;
    }
    if ($e['drift']['urgency']['direction'] === 'up') {
        $upUrg++;
    }
}

$driftCases = $totalCases - $bandCounts['single'] - $bandCounts['stable'];
$driftRate = $totalCases > 0 ? round(100.0 * $driftCases / $totalCases, 1) : 0.0;
$automationRate = $totalCases > 0 ? round(100.0 * $automated / $totalCases, 1) : 0.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($bandCounts['downgraded'] > 0) {
    $verdict = 'at_risk';
} elseif ($driftCases > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'stable';
}

$summary = array(
    'cases' => $totalCases,
    'versions' => $totalVersions,
    'single' => $bandCounts['single'],
    'multi_version' => $totalCases - $bandCounts['single'],
    'stable' => $bandCounts['stable'],
    'drift_cases' => $driftCases,
    'drift_rate' => $driftRate,
    'downgraded' => $bandCounts['downgraded'],
    'upgraded' => $bandCounts['upgraded'],
    'type_changed' => $bandCounts['type_changed'],
    'importance_changed' => $attrCounts['importance'],
    'urgency_changed' => $attrCounts['urgency'],
    'execution_type_changed' => $attrCounts['execution_type'],
    'downgraded_importance' => $downImp,
    'downgraded_urgency' => $downUrg,
    'upgraded_importance' => $upImp,
    'upgraded_urgency' => $upUrg,
    'high_importance' => $highImportance,
    'high_urgency' => $highUrgency,
    'automated' => $automated,
    'automation_rate' => $automationRate,
    'verdict' => $verdict,
);

$rows = array();
foreach ($allCases as $e) {
    if ($bandFilter !== 'all' && $e['band'] !== $bandFilter) {
        continue;
    }
    if ($attributeFilter !== 'all' && empty($e['drift'][$attributeFilter]['changed'])) {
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
$rank = array('downgraded' => 0, 'type_changed' => 1, 'upgraded' => 2,
              'stable' => 3, 'single' => 4);
usort($rows, function ($a, $b) use ($rank) {
    $ra = $rank[$a['band']] ?? 9;
    $rb = $rank[$b['band']] ?? 9;
    if ($ra !== $rb) {
        return $ra - $rb;
    }
    if ($a['changed_attributes'] !== $b['changed_attributes']) {
        return $b['changed_attributes'] - $a['changed_attributes'];
    }
    return strcasecmp($a['suite_path'] . '/' . $a['tcase_name'],
                      $b['suite_path'] . '/' . $b['tcase_name']);
});

if ($action === 'detail') {
    $tcaseId = tcadPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tcadFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($scope[$tcaseId])) {
        tcadFail(404, 'tcase_not_found', 'Test case not found in this scope');
    }
    tcadOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $evaluate($tcaseId),
    ));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'tc-design-attribute-drift-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_id', 'tcase_name', 'suite_path', 'version',
        'versions_count', 'band', 'importance', 'urgency', 'execution_type',
        'importance_changed', 'urgency_changed', 'execution_type_changed',
        'changed_attributes', 'modification_ts',
    );
    if ($method !== 'HEAD') {
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fwrite($out, implode(';', array_map('tcadCsvCell', $cols)) . "\r\n");
        foreach ($rows as $r) {
            $line = array(
                $r['tcase_id'], $r['external_full'], $r['tcase_name'], $r['suite_path'],
                $r['version'], $r['versions_count'], $r['band'], $r['importance'],
                $r['urgency'], $r['execution_type'],
                $r['drift']['importance']['changed'] ? 1 : 0,
                $r['drift']['urgency']['changed'] ? 1 : 0,
                $r['drift']['execution_type']['changed'] ? 1 : 0,
                $r['changed_attributes'], $r['modification_ts'],
            );
            fwrite($out, implode(';', array_map('tcadCsvCell', $line)) . "\r\n");
        }
        fclose($out);
    }
    exit;
}

tcadOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filtersPayload,
    'filter' => $filterPayload,
    'summary' => $summary,
    'rows' => $rows,
));
