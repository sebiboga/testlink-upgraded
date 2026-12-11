<?php
/**
 * Test Specification Design Churn report - BFF (Refs #2165).
 *
 * Net-new read-only project report (gui/templates/testcases/specChurn.html).
 * TestLink keeps EVERY design revision of a test case in `tcversions`
 * (`creation_ts`, `modification_ts`, `version`) but ships no project-wide view
 * of how much a test specification is being REWRITTEN. The plan-scoped
 * versionChurn screen only covers versions pinned on one plan; this screen
 * answers the Test Specification governance question for the WHOLE project:
 * which test cases are churning, where is the design stale, and which suites
 * carry the rework.
 *
 * Semantics (documented because the screen relies on them):
 *   - the universe is every test case of the addressed test project (optionally
 *     narrowed to a suite subtree).
 *   - `total_versions`  = every version of the test case (active + retired).
 *   - `rework`          = total_versions - 1 (redesigns after v1).
 *   - `in_window`       = versions whose `creation_ts` falls inside the selected
 *                         trailing window (1..3650 days, default 90).
 *   - `last_change`     = max(creation_ts, modification_ts) over the versions.
 *   - `days_since`      = whole days from `last_change` to now.
 *   - `plans`           = distinct test plans that pin at least one version of
 *                         the case (relevance signal, never judged).
 *   - per-case band: volatile  (in_window >= 4 OR rework >= 6)
 *                    churning  (in_window >= 2 OR rework >= 3)
 *                    watch     (in_window >= 1 OR rework >= 1)
 *                    stable    (single version, nothing recent)
 *   - `stale`           = last design change older than 365 days.
 *   - plan verdict precedence: no_data > volatile > churning > watch > stable.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *       -> context (project) + suite list + band catalogue + window default
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&band=B][&window_days=D]
 *       -> summary KPIs + per-test-case rows + per-suite roll-up
 *   GET|HEAD ?action=detail&tproject_id=P&tcase_id=C
 *       -> full version history of one test case in the project
 *
 * Security: session authentication, the shared BFF same-origin guard and the
 * `mgt_view_tc` right on the ADDRESSED test project, checked BEFORE the project
 * is resolved (a real and a bogus id answer the same 403, no existence oracle).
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

function schOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function schFail($httpCode, $code, $message = '')
{
    schOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function schPositiveInt($raw)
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

function schDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function schBandRank($band)
{
    $ranks = array('volatile' => 4, 'churning' => 3, 'watch' => 2, 'stable' => 1);
    return $ranks[$band] ?? 0;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    schFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    schFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    schFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail'), true)) {
    schFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = schPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = schPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    schFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

// Right checked on the ADDRESSED project before any lookup (no #1697 oracle).
if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF specchurn: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    schFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions', 'testplan_tcversions',
    'testplans',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    schFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => schDecode($project['project_name']),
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
            $suites[$id] = array('name' => schDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => schDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePath = array();
$schWalk = function ($id) use (&$suitePath, &$suites) {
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
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $schWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$bands = array('stable', 'watch', 'churning', 'volatile');
$windowDefault = 90;
$filters = array(
    'suites' => $suiteList,
    'bands' => $bands,
    'window_days' => $windowDefault,
);

if ($action === 'init') {
    schOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
        'limits' => array('window_days_min' => 1, 'window_days_max' => 3650),
    ));
}

$windowDays = $windowDefault;
if (isset($_GET['window_days']) && !is_array($_GET['window_days'])) {
    $rawWin = trim((string)$_GET['window_days']);
    if ($rawWin === '' || !preg_match('/^[0-9]+$/', $rawWin)) {
        schFail(400, 'invalid_request', 'Invalid window_days');
    }
    $windowDays = intval($rawWin);
    if ($windowDays < 1 || $windowDays > 3650) {
        schFail(400, 'invalid_request', 'window_days out of range');
    }
}

$suiteId = schPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    schFail(400, 'invalid_request', 'Unknown suite_id');
}

$bandFilter = isset($_GET['band']) && !is_array($_GET['band'])
    ? strtolower(trim((string)$_GET['band'])) : '';
if ($bandFilter === '' || $bandFilter === 'all' || $bandFilter === '0') {
    $bandFilter = '';
}
if ($bandFilter !== '' && !in_array($bandFilter, $bands, true)) {
    schFail(400, 'invalid_request', 'Unknown band');
}

$tcaseId = 0;
if ($action === 'detail') {
    $tcaseId = schPositiveInt($_GET['tcase_id'] ?? null);
    if ($tcaseId <= 0 || !isset($cases[$tcaseId])) {
        schFail(404, 'tcase_not_found', 'Test case not found in this project');
    }
}

// Scope: the whole project, or one suite subtree, or a single case (detail).
$onlyCase = ($action === 'detail');
$scope = array();
foreach ($cases as $id => $c) {
    if ($onlyCase) {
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

$now = time();
$history = array();
$versionMeta = array();
$versionsByCase = array();
if (count($scopeIds) > 0) {
    foreach (array_chunk($scopeIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.version, " .
            "       tv.tc_external_id, tv.summary, tv.importance, tv.active, " .
            "       tv.creation_ts, tv.modification_ts " .
            "FROM {$tbl['nodes_hierarchy']} vn " .
            "JOIN {$tbl['tcversions']} tv ON tv.id = vn.id " .
            "WHERE vn.node_type_id = 4 AND vn.parent_id IN (" . $in . ") " .
            "ORDER BY tv.version, vn.id");
        if (is_array($verRs)) {
            foreach ($verRs as $r) {
                $cid = intval($r['tcase_id']);
                if (!isset($history[$cid])) {
                    $history[$cid] = array(
                        'total_versions' => 0,
                        'newest_version' => 0,
                        'in_window' => 0,
                        'last_change' => '',
                        'external_id' => 0,
                        'latest_summary' => '',
                    );
                }
                $history[$cid]['total_versions']++;
                $ver = intval($r['version']);
                $created = (string)$r['creation_ts'];
                $modified = (string)$r['modification_ts'];
                $changed = ($modified !== '' && $modified > $created) ? $modified : $created;
                if ($ver > $history[$cid]['newest_version']) {
                    $history[$cid]['newest_version'] = $ver;
                    $history[$cid]['external_id'] = intval($r['tc_external_id']);
                    $history[$cid]['latest_summary'] = schDecode($r['summary']);
                }
                if ($changed > $history[$cid]['last_change']) {
                    $history[$cid]['last_change'] = $changed;
                }
                $createdTs = strtotime($created);
                if ($createdTs !== false && $createdTs >= ($now - ($windowDays * 86400))) {
                    $history[$cid]['in_window']++;
                }
                $versionMeta[intval($r['tcversion_id'])] = array(
                    'tcase_id' => $cid,
                    'version' => $ver,
                    'external_id' => intval($r['tc_external_id']),
                    'summary' => schDecode($r['summary']),
                    'importance' => intval($r['importance']),
                    'active' => intval($r['active']),
                    'creation_ts' => $created,
                    'modification_ts' => $modified,
                );
                $versionsByCase[$cid][] = intval($r['tcversion_id']);
            }
        }
    }
}

// Distinct plans pinning any version of each case (relevance signal).
$planCount = array();
if (count($versionMeta) > 0) {
    foreach (array_chunk(array_keys($versionMeta), 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $planRs = $db->get_recordset(
            "SELECT DISTINCT tpt.tcversion_id, tpt.testplan_id " .
            "FROM {$tbl['testplan_tcversions']} tpt " .
            "WHERE tpt.tcversion_id IN (" . $in . ")");
        if (is_array($planRs)) {
            $perCase = array();
            foreach ($planRs as $r) {
                $cid = $versionMeta[intval($r['tcversion_id'])]['tcase_id'] ?? 0;
                if ($cid > 0) {
                    $perCase[$cid][intval($r['testplan_id'])] = true;
                }
            }
            foreach ($perCase as $cid => $plans) {
                $planCount[$cid] = count($plans);
            }
        }
    }
}

$evaluate = function ($id) use ($cases, $history, $planCount, $projectPrefix, $schWalk, $now) {
    $h = $history[$id] ?? array('total_versions' => 0, 'newest_version' => 0,
        'in_window' => 0, 'last_change' => '', 'external_id' => 0, 'latest_summary' => '');
    $total = intval($h['total_versions']);
    $rework = max(0, $total - 1);
    $inWindow = intval($h['in_window']);
    if ($inWindow >= 4 || $rework >= 6) {
        $band = 'volatile';
    } elseif ($inWindow >= 2 || $rework >= 3) {
        $band = 'churning';
    } elseif ($inWindow >= 1 || $rework >= 1) {
        $band = 'watch';
    } else {
        $band = 'stable';
    }
    $lastChange = (string)$h['last_change'];
    $daysSince = null;
    $stale = false;
    if ($lastChange !== '') {
        $ts = strtotime($lastChange);
        if ($ts !== false) {
            $daysSince = max(0, (int)floor(($now - $ts) / 86400));
            $stale = ($daysSince > 365);
        }
    }
    $ext = intval($h['external_id']);
    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $schWalk($cases[$id]['suite']),
        'total_versions' => $total,
        'rework' => $rework,
        'in_window' => $inWindow,
        'newest_version' => intval($h['newest_version']),
        'last_change' => $lastChange,
        'days_since_change' => $daysSince,
        'stale' => $stale,
        'plans' => intval($planCount[$id] ?? 0),
        'band' => $band,
        'summary' => $h['latest_summary'],
    );
};

if ($action === 'detail') {
    $e = $evaluate($tcaseId);
    $versions = array();
    foreach ($versionsByCase[$tcaseId] ?? array() as $vid) {
        $m = $versionMeta[$vid];
        $versions[] = array(
            'tcversion_id' => intval($vid),
            'version' => intval($m['version']),
            'external_id' => intval($m['external_id']),
            'summary' => $m['summary'],
            'importance' => intval($m['importance']),
            'active' => intval($m['active']),
            'creation_ts' => $m['creation_ts'],
            'modification_ts' => $m['modification_ts'],
        );
    }
    usort($versions, function ($a, $b) {
        return $b['version'] - $a['version'];
    });
    $e['versions_list'] = $versions;
    schOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'window_days' => $windowDays,
        'case' => $e,
    ));
}

$summary = array(
    'total_cases' => count($scope),
    'total_versions' => 0,
    'avg_versions' => 0.0,
    'max_versions' => 0,
    'reworked_cases' => 0,
    'rework_rate' => 0.0,
    'recent_cases' => 0,
    'versions_in_window' => 0,
    'stale_cases' => 0,
    'stable' => 0,
    'watch' => 0,
    'churning' => 0,
    'volatile' => 0,
);

$allRows = array();
$suiteRoll = array();
foreach ($scope as $id => $c) {
    $e = $evaluate($id);
    $summary['total_versions'] += $e['total_versions'];
    if ($e['total_versions'] > $summary['max_versions']) {
        $summary['max_versions'] = $e['total_versions'];
    }
    if ($e['rework'] > 0) {
        $summary['reworked_cases']++;
    }
    if ($e['in_window'] > 0) {
        $summary['recent_cases']++;
    }
    $summary['versions_in_window'] += $e['in_window'];
    if ($e['stale']) {
        $summary['stale_cases']++;
    }
    $summary[$e['band']]++;

    $sid = $e['suite_id'];
    if (!isset($suiteRoll[$sid])) {
        $suiteRoll[$sid] = array(
            'suite_id' => $sid,
            'suite_path' => $e['suite_path'],
            'cases' => 0,
            'versions' => 0,
            'reworked' => 0,
            'recent' => 0,
            'churning_plus' => 0,
        );
    }
    $suiteRoll[$sid]['cases']++;
    $suiteRoll[$sid]['versions'] += $e['total_versions'];
    if ($e['rework'] > 0) {
        $suiteRoll[$sid]['reworked']++;
    }
    if ($e['in_window'] > 0) {
        $suiteRoll[$sid]['recent']++;
    }
    if ($e['band'] === 'churning' || $e['band'] === 'volatile') {
        $suiteRoll[$sid]['churning_plus']++;
    }

    $allRows[] = $e;
}

$summary['avg_versions'] = $summary['total_cases'] > 0
    ? round($summary['total_versions'] / $summary['total_cases'], 1) : 0.0;
$summary['rework_rate'] = $summary['total_cases'] > 0
    ? round(100.0 * $summary['reworked_cases'] / $summary['total_cases'], 1) : 0.0;

if ($summary['total_cases'] === 0) {
    $summary['verdict'] = 'no_data';
} elseif ($summary['volatile'] > 0) {
    $summary['verdict'] = 'volatile';
} elseif ($summary['churning'] > 0) {
    $summary['verdict'] = 'churning';
} elseif ($summary['watch'] > 0) {
    $summary['verdict'] = 'watch';
} else {
    $summary['verdict'] = 'stable';
}

$rows = array();
foreach ($allRows as $e) {
    if ($bandFilter !== '' && $e['band'] !== $bandFilter) {
        continue;
    }
    $rows[] = $e;
}
usort($rows, function ($a, $b) {
    $ra = schBandRank($a['band']);
    $rb = schBandRank($b['band']);
    if ($ra !== $rb) {
        return $rb - $ra;
    }
    if ($a['total_versions'] !== $b['total_versions']) {
        return $b['total_versions'] - $a['total_versions'];
    }
    return strcasecmp($a['tcase_name'], $b['tcase_name']);
});

$suiteRows = array_values($suiteRoll);
usort($suiteRows, function ($a, $b) {
    if ($a['churning_plus'] !== $b['churning_plus']) {
        return $b['churning_plus'] - $a['churning_plus'];
    }
    if ($a['reworked'] !== $b['reworked']) {
        return $b['reworked'] - $a['reworked'];
    }
    return strcasecmp($a['suite_path'], $b['suite_path']);
});

schOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filters,
    'filter' => array(
        'suite_id' => $suiteId,
        'band' => $bandFilter,
        'window_days' => $windowDays,
    ),
    'summary' => $summary,
    'rows' => $rows,
    'suites' => $suiteRows,
));
