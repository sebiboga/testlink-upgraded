<?php
/**
 * Test Case Custom Field Completeness report - BFF (Refs #2198).
 *
 * Net-new read-only project report (gui/templates/testcases/tcCustomFieldCoverage.html).
 * 1.9.20 showed a custom field on one test case at a time; this report answers
 * which active design custom fields are actually filled across the whole
 * specification's LATEST design version, and which required ones are missing.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&field_id=F][&band=B][&q=TEXT]
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C[&suite_id=S]
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&field_id=F][&band=B][&q=TEXT]
 *
 * Suite filter narrows the whole universe (KPIs, verdict, suite/field catalogues
 * and rows); field, band and search filters narrow ONLY the returned rows.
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

function tcfcOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tcfcFail($httpCode, $code, $message = '')
{
    tcfcOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tcfcPositiveInt($raw)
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

function tcfcDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tcfcTrim($value)
{
    return preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string)$value);
}

function tcfcCsvCell($v)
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
    tcfcFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tcfcFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tcfcFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tcfcFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = tcfcPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tcfcPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tcfcFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tccustomfieldcoverage: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tcfcFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions', 'custom_fields',
    'cfield_testprojects', 'cfield_node_types', 'cfield_design_values',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    tcfcFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tcfcDecode($project['project_name']),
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
            $suites[$id] = array('name' => tcfcDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tcfcDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePath = array();
$tcfcWalk = function ($id) use (&$suitePath, &$suites) {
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
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $tcfcWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$suiteId = tcfcPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tcfcFail(400, 'invalid_request', 'Unknown suite_id');
}

$fieldCatalogue = array();
$fields = array();
$fieldRs = $db->get_recordset(
    "SELECT cf.id, cf.name, cf.label, cf.type, cf.possible_values, " .
    "       ctp.display_order, ctp.required_on_design " .
    "FROM {$tbl['custom_fields']} cf " .
    "JOIN {$tbl['cfield_testprojects']} ctp ON ctp.field_id = cf.id " .
    "JOIN {$tbl['cfield_node_types']} cnt ON cnt.field_id = cf.id " .
    "WHERE ctp.testproject_id = " . intval($tprojectId) .
    "  AND ctp.active = 1 AND cf.show_on_design = 1 AND cf.enable_on_design = 1 " .
    "  AND cnt.node_type_id = 3 " .
    "ORDER BY ctp.display_order, cf.id");
if (is_array($fieldRs)) {
    foreach ($fieldRs as $r) {
        $fid = intval($r['id']);
        $fields[$fid] = array(
            'id' => $fid,
            'name' => tcfcDecode($r['name']),
            'label' => tcfcDecode($r['label']),
            'type' => intval($r['type']),
            'possible_values' => tcfcDecode($r['possible_values']),
            'display_order' => intval($r['display_order']),
            'required' => intval($r['required_on_design']) === 1,
        );
        $fieldCatalogue[] = array(
            'id' => $fid,
            'label' => $fields[$fid]['label'] !== '' ? $fields[$fid]['label'] : $fields[$fid]['name'],
            'required' => $fields[$fid]['required'],
        );
    }
}

$fieldIds = array_keys($fields);
$fieldId = tcfcPositiveInt($_GET['field_id'] ?? null);
if ($fieldId > 0 && !isset($fields[$fieldId])) {
    tcfcFail(400, 'invalid_parameter', 'Unknown field_id');
}

$bands = array('no_fields', 'empty', 'partial', 'complete');
$bandCatalogue = array();
foreach ($bands as $b) {
    $bandCatalogue[] = array('key' => $b, 'label_key' => 'tcfc.band.' . $b);
}
$bandFilter = strtolower(trim((string)($_GET['band'] ?? 'all')));
if ($bandFilter !== 'all' && !in_array($bandFilter, $bands, true)) {
    tcfcFail(400, 'invalid_parameter', 'Unknown band');
}
$q = trim((string)($_GET['q'] ?? ''));
if (strlen($q) > 200) {
    tcfcFail(400, 'invalid_parameter', 'Search text too long');
}
$qLower = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

if ($action === 'init') {
    tcfcOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => array(
            'suites' => $suiteList,
            'fields' => $fieldCatalogue,
            'bands' => $bandCatalogue,
        ),
        'filter' => array(
            'suite_id' => $suiteId,
            'field_id' => $fieldId,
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
            "       tv.tc_external_id, tv.summary, tv.active, tv.creation_ts, tv.modification_ts " .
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
                    'summary' => tcfcDecode($r['summary']),
                    'active' => intval($r['active']),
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

$valuesByVersion = array();
$staleValuesByCase = array();
if (count($latestVersionIds) > 0 && count($fieldIds) > 0) {
    foreach (array_chunk($latestVersionIds, 400) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $valRs = $db->get_recordset(
            "SELECT node_id, field_id, value " .
            "FROM {$tbl['cfield_design_values']} " .
            "WHERE node_id IN (" . $in . ") " .
            "ORDER BY node_id, field_id");
        if (is_array($valRs)) {
            foreach ($valRs as $r) {
                $vid = intval($r['node_id']);
                $fid = intval($r['field_id']);
                if (!isset($fields[$fid])) {
                    continue;
                }
                $valuesByVersion[$vid][$fid] = tcfcDecode($r['value']);
            }
        }
    }
    if (count($fieldIds) > 0) {
        $fieldIn = implode(',', array_map('intval', $fieldIds));
        foreach (array_chunk($scopeIds, 300) as $chunk) {
            $chunkLatest = array();
            foreach ($chunk as $cid) {
                if (isset($latest[$cid])) {
                    $chunkLatest[] = intval($latest[$cid]['tcversion_id']);
                }
            }
            if (count($chunkLatest) === 0) {
                continue;
            }
            $caseIn = implode(',', array_map('intval', $chunk));
            $oldRs = $db->get_recordset(
                "SELECT vn.parent_id AS tcase_id, COUNT(*) AS cnt " .
                "FROM {$tbl['cfield_design_values']} cdv " .
                "JOIN {$tbl['nodes_hierarchy']} vn ON vn.id = cdv.node_id " .
                "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $caseIn . ") " .
                "  AND cdv.field_id IN (" . $fieldIn . ") " .
                "  AND cdv.node_id NOT IN (" . implode(',', $chunkLatest) . ") " .
                "GROUP BY vn.parent_id");
            if (is_array($oldRs)) {
                foreach ($oldRs as $r) {
                    $staleValuesByCase[intval($r['tcase_id'])] = intval($r['cnt']);
                }
            }
        }
    }
}

$evaluate = function ($id) use ($cases, $latest, $fields, $fieldIds, $valuesByVersion,
                                  $staleValuesByCase, $projectPrefix, $tcfcWalk, $versionsByCase) {
    $m = $latest[$id] ?? null;
    $vid = $m ? intval($m['tcversion_id']) : 0;
    $values = $vid > 0 ? ($valuesByVersion[$vid] ?? array()) : array();
    $fieldEntries = array();
    $filled = 0;
    $missing = 0;
    $requiredAssigned = 0;
    $requiredMissing = 0;
    foreach ($fieldIds as $fid) {
        $f = $fields[$fid];
        $raw = $values[$fid] ?? '';
        $hasValue = tcfcTrim($raw) !== '';
        if ($hasValue) {
            $filled++;
        } else {
            $missing++;
        }
        if ($f['required']) {
            $requiredAssigned++;
            if (!$hasValue) {
                $requiredMissing++;
            }
        }
        $fieldEntries[] = array(
            'field_id' => $fid,
            'field_name' => $f['name'],
            'field_label' => $f['label'] !== '' ? $f['label'] : $f['name'],
            'type' => $f['type'],
            'required' => $f['required'],
            'value' => $hasValue ? $raw : '',
            'filled' => $hasValue,
        );
    }
    $assigned = count($fieldIds);
    $completenessPct = $assigned > 0 ? round(100.0 * $filled / $assigned, 1) : 0.0;
    if ($assigned === 0) {
        $band = 'no_fields';
    } elseif ($filled === 0) {
        $band = 'empty';
    } elseif ($missing === 0) {
        $band = 'complete';
    } else {
        $band = 'partial';
    }
    $ext = $m ? intval($m['external_id']) : 0;
    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $tcfcWalk($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'tcversion_id' => $vid,
        'summary' => $m ? $m['summary'] : '',
        'active' => $m ? intval($m['active']) : 0,
        'assigned_fields' => $assigned,
        'filled_fields' => $filled,
        'missing_fields' => $missing,
        'required_assigned' => $requiredAssigned,
        'required_missing' => $requiredMissing,
        'completeness_pct' => $completenessPct,
        'stale_values' => intval($staleValuesByCase[$id] ?? 0),
        'band' => $band,
        'versions_count' => count($versionsByCase[$id] ?? array()),
        'modification_ts' => $m ? $m['modification_ts'] : '',
        'fields' => $fieldEntries,
    );
};

$allCases = array();
foreach ($scope as $id => $c) {
    $allCases[] = $evaluate($id);
}

$totalCases = count($allCases);
$assignedFields = count($fieldIds);
$countComplete = 0;
$countPartial = 0;
$countEmpty = 0;
$countNoFields = 0;
$totalFilled = 0;
$totalMissing = 0;
$totalRequiredAssigned = 0;
$totalRequiredMissing = 0;
$casesWithRequiredGap = 0;
$totalStale = 0;
foreach ($allCases as $e) {
    if ($e['band'] === 'complete') { $countComplete++; }
    elseif ($e['band'] === 'partial') { $countPartial++; }
    elseif ($e['band'] === 'empty') { $countEmpty++; }
    else { $countNoFields++; }
    $totalFilled += $e['filled_fields'];
    $totalMissing += $e['missing_fields'];
    $totalRequiredAssigned += $e['required_assigned'];
    $totalRequiredMissing += $e['required_missing'];
    if ($e['required_missing'] > 0) { $casesWithRequiredGap++; }
    $totalStale += $e['stale_values'];
}
$completenessRate = ($totalCases * $assignedFields) > 0
    ? round(100.0 * $totalFilled / ($totalCases * $assignedFields), 1) : 0.0;
$requiredRate = $totalRequiredAssigned > 0
    ? round(100.0 * ($totalRequiredAssigned - $totalRequiredMissing) / $totalRequiredAssigned, 1) : 100.0;

if ($totalCases === 0) {
    $verdict = 'no_data';
} elseif ($assignedFields === 0) {
    $verdict = 'no_fields';
} elseif ($totalRequiredMissing > 0 || $completenessRate < 50.0) {
    $verdict = 'at_risk';
} elseif ($countComplete < $totalCases || $totalStale > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'healthy';
}

$summary = array(
    'cases' => $totalCases,
    'assigned_fields' => $assignedFields,
    'required_fields' => count(array_filter($fields, function ($f) { return $f['required']; })),
    'complete' => $countComplete,
    'partial' => $countPartial,
    'empty' => $countEmpty,
    'no_fields' => $countNoFields,
    'filled_values' => $totalFilled,
    'missing_values' => $totalMissing,
    'required_assigned' => $totalRequiredAssigned,
    'required_missing' => $totalRequiredMissing,
    'cases_with_required_gap' => $casesWithRequiredGap,
    'completeness_rate' => $completenessRate,
    'required_rate' => $requiredRate,
    'stale_values' => $totalStale,
    'verdict' => $verdict,
);

$rows = array();
foreach ($allCases as $e) {
    if ($bandFilter !== 'all' && $e['band'] !== $bandFilter) {
        continue;
    }
    if ($fieldId > 0) {
        $filledSelected = false;
        foreach ($e['fields'] as $fe) {
            if (intval($fe['field_id']) === $fieldId && !empty($fe['filled'])) {
                $filledSelected = true;
                break;
            }
        }
        if (!$filledSelected) {
            continue;
        }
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
    $rank = array('no_fields' => 0, 'empty' => 1, 'partial' => 2, 'complete' => 3);
    $ra = $rank[$a['band']] ?? 9;
    $rb = $rank[$b['band']] ?? 9;
    if ($ra !== $rb) {
        return $ra - $rb;
    }
    if ($a['required_missing'] !== $b['required_missing']) {
        return $b['required_missing'] - $a['required_missing'];
    }
    return strcasecmp($a['suite_path'] . '/' . $a['tcase_name'],
                      $b['suite_path'] . '/' . $b['tcase_name']);
});

if ($action === 'detail') {
    $tcaseId = tcfcPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0) {
        tcfcFail(400, 'invalid_parameter', 'Missing or invalid tcase_id');
    }
    if (!isset($scope[$tcaseId])) {
        tcfcFail(404, 'tcase_not_found', 'Test case not found in this scope');
    }
    $entry = $evaluate($tcaseId);
    $versionList = array();
    foreach ($versionsByCase[$tcaseId] ?? array() as $v) {
        $versionList[] = array(
            'version' => $v['version'],
            'tcversion_id' => $v['tcversion_id'],
            'active' => $v['active'],
            'creation_ts' => $v['creation_ts'],
            'modification_ts' => $v['modification_ts'],
            'is_latest' => $v['tcversion_id'] === intval($entry['tcversion_id']),
        );
    }
    usort($versionList, function ($x, $y) {
        return $y['version'] - $x['version'];
    });
    tcfcOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'case' => $entry,
        'versions' => $versionList,
    ));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'tc-custom-field-coverage-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'tcase_id', 'external_id', 'tcase_name', 'suite_path', 'version',
        'band', 'assigned_fields', 'filled_fields', 'missing_fields',
        'completeness_pct', 'required_assigned', 'required_missing',
        'stale_values', 'modification_ts',
    );
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fwrite($out, implode(';', array_map('tcfcCsvCell', $cols)) . "\r\n");
    foreach ($rows as $r) {
        $line = array(
            $r['tcase_id'],
            $r['external_full'],
            $r['tcase_name'],
            $r['suite_path'],
            $r['version'],
            $r['band'],
            $r['assigned_fields'],
            $r['filled_fields'],
            $r['missing_fields'],
            $r['completeness_pct'],
            $r['required_assigned'],
            $r['required_missing'],
            $r['stale_values'],
            $r['modification_ts'],
        );
        fwrite($out, implode(';', array_map('tcfcCsvCell', $line)) . "\r\n");
    }
    fclose($out);
    exit;
}

tcfcOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => array(
        'suites' => $suiteList,
        'fields' => $fieldCatalogue,
        'bands' => $bandCatalogue,
    ),
    'filter' => array(
        'suite_id' => $suiteId,
        'field_id' => $fieldId,
        'band' => $bandFilter,
        'q' => $q,
    ),
    'summary' => $summary,
    'rows' => $rows,
));
