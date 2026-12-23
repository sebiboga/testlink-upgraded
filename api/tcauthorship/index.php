<?php
/**
 * Test Case Authorship Concentration report - BFF (Refs #2195).
 *
 * Net-new read-only project report (gui/templates/testcases/tcAuthorship.html).
 * Neither 1.9.20 nor 2.0.1 surfaced who actually authors a project's
 * specification, or how dependent a project is on a single author.
 *
 * The unit is the TEST CASE of the addressed test project, profiled through its
 * LATEST design version (`tcversions`, highest version then highest id) and
 * grouped by `tcversions.author_id`, resolved against `users`. The latest
 * version's `updater_id` is compared to `author_id` to detect handovers, and
 * every design version of the case is inspected to detect shared authorship
 * across revisions.
 *
 * Actions
 *   GET|HEAD ?action=init&tproject_id=P
 *       -> context (project) + suite list + author catalogue
 *   GET|HEAD ?action=report&tproject_id=P[&suite_id=S][&author_id=A][&q=TEXT]
 *       -> summary KPIs + verdict + per-author rows
 *   GET|HEAD ?action=detail&tproject_id=P&author_id=A[&suite_id=S]
 *       -> the case list attributed to one author
 *   GET|HEAD ?action=csv&tproject_id=P[&suite_id=S][&author_id=A][&q=TEXT]
 *       -> guarded UTF-8 CSV of the author rows
 *
 * Scope semantics: the suite filter narrows the whole universe (KPIs, verdict,
 * author catalogue and table); the author and search filters narrow ONLY the
 * returned author rows (the KPI strip keeps describing the selected scope).
 *
 * Security: session authentication, the shared BFF same-origin guard and the
 * `mgt_view_tc` right on the ADDRESSED test project, checked BEFORE the project
 * is resolved (a real and a bogus id answer the same 403, no existence oracle),
 * denials logged at AUDIT.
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

function tcaOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tcaFail($httpCode, $code, $message = '')
{
    tcaOut(array(
        'status' => 'error',
        'code' => $code,
        'message' => $message !== '' ? $message : $code,
    ), $httpCode);
}

function tcaPositiveInt($raw)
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

function tcaDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tcaPriorityBand($importance)
{
    $i = intval($importance);
    if ($i >= 3) {
        return 'high';
    }
    if ($i === 2) {
        return 'medium';
    }
    if ($i === 1) {
        return 'low';
    }
    return 'unknown';
}

function tcaExecLabel($type)
{
    $t = intval($type);
    if ($t === 2) {
        return 'automated';
    }
    if ($t === 1) {
        return 'manual';
    }
    return 'unknown';
}

function tcaAuthorKey($rawId)
{
    $id = intval($rawId);
    return $id > 0 ? (string)$id : 'unknown';
}

function tcaCsvCell($v)
{
    $s = (string)$v;
    if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
        $s = "'" . $s;
    }
    return '"' . str_replace('"', '""', $s) . '"';
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    tcaFail(405, 'method_not_allowed');
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    tcaFail(401, 'not_authenticated', 'Not authenticated');
}

bffEnforceSession($db);

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    tcaFail(401, 'not_authenticated', 'User not found');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail', 'csv'), true)) {
    tcaFail(400, 'invalid_request', 'Unknown action');
}

$tprojectId = tcaPositiveInt($_GET['tproject_id'] ?? null);
if ($tprojectId <= 0) {
    $tprojectId = tcaPositiveInt($_SESSION['testprojectID'] ?? null);
}
if ($tprojectId <= 0) {
    tcaFail(400, 'invalid_request', 'Missing or invalid tproject_id');
}

// Right checked on the ADDRESSED project before any lookup (no #1697 oracle).
if (!$user->hasRight($db, 'mgt_view_tc', $tprojectId, 0, true)) {
    tLog('BFF tcauthorship: user ' . intval($userId) .
         ' has no mgt_view_tc right on tproject ' . $tprojectId, 'AUDIT');
    tcaFail(403, 'no_right', 'mgt_view_tc right required');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testprojects', 'nodes_hierarchy', 'tcversions', 'tcsteps', 'users',
));

$projRs = $db->get_recordset(
    "SELECT p.id, p.prefix, n.name AS project_name " .
    "FROM {$tbl['testprojects']} p " .
    "JOIN {$tbl['nodes_hierarchy']} n ON n.id = p.id " .
    "WHERE p.id = " . intval($tprojectId));
if (!is_array($projRs) || count($projRs) === 0) {
    tcaFail(404, 'tproject_not_found', 'Test project not found');
}
$project = $projRs[0];
$projectPrefix = (string)$project['prefix'];
$context = array(
    'tproject_id' => intval($tprojectId),
    'tproject_name' => tcaDecode($project['project_name']),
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
            $suites[$id] = array('name' => tcaDecode($r['name']), 'parent' => intval($r['parent_id']));
        } elseif (intval($r['node_type_id']) === 3) {
            $cases[$id] = array('name' => tcaDecode($r['name']), 'suite' => intval($r['parent_id']));
        }
    }
}

$suitePath = array();
$tcaWalk = function ($id) use (&$suitePath, &$suites) {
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
    $suiteList[] = array('id' => $id, 'name' => $s['name'], 'path' => $tcaWalk($id));
}
usort($suiteList, function ($a, $b) {
    return strcasecmp($a['path'], $b['path']);
});

$userRows = array();
$userRs = $db->get_recordset(
    "SELECT id, login, first, last FROM {$tbl['users']}");
if (is_array($userRs)) {
    foreach ($userRs as $r) {
        $uid = intval($r['id']);
        $first = trim(tcaDecode($r['first']));
        $last = trim(tcaDecode($r['last']));
        $full = trim($first . ' ' . $last);
        $userRows[$uid] = array(
            'id' => $uid,
            'login' => trim(tcaDecode($r['login'])),
            'name' => $full !== '' ? $full : trim(tcaDecode($r['login'])),
        );
    }
}

$authorLabel = function ($rawId) use ($userRows) {
    $id = intval($rawId);
    if ($id > 0 && isset($userRows[$id])) {
        return $userRows[$id]['name'];
    }
    return '';
};

$suiteId = tcaPositiveInt($_GET['suite_id'] ?? null);
if ($suiteId > 0 && !isset($suites[$suiteId])) {
    tcaFail(400, 'invalid_request', 'Unknown suite_id');
}

// Scope: whole project or one suite subtree.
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
$versionAuthorSets = array();
if (count($scopeIds) > 0) {
    foreach (array_chunk($scopeIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $verRs = $db->get_recordset(
            "SELECT vn.id AS tcversion_id, vn.parent_id AS tcase_id, tv.version, " .
            "       tv.tc_external_id, tv.summary, tv.importance, tv.execution_type, " .
            "       tv.author_id, tv.updater_id, tv.active, tv.is_open, tv.status, " .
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
                    'summary' => tcaDecode($r['summary']),
                    'importance' => intval($r['importance']),
                    'execution_type' => intval($r['execution_type']),
                    'author_id' => intval($r['author_id']),
                    'updater_id' => intval($r['updater_id']),
                    'active' => intval($r['active']),
                    'is_open' => intval($r['is_open']),
                    'status' => intval($r['status']),
                    'creation_ts' => (string)$r['creation_ts'],
                    'modification_ts' => (string)$r['modification_ts'],
                );
                $versionsByCase[$cid][] = $entry;
                if ($entry['author_id'] > 0) {
                    $versionAuthorSets[$cid][tcaAuthorKey($entry['author_id'])] = true;
                }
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

// Active step count of each latest version (testcase_step nodes: type 9).
$stepCount = array();
$latestVersionIds = array();
foreach ($latest as $m) {
    $latestVersionIds[] = intval($m['tcversion_id']);
}
if (count($latestVersionIds) > 0) {
    foreach (array_chunk($latestVersionIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $stepRs = $db->get_recordset(
            "SELECT n.parent_id AS tcversion_id, COUNT(*) AS steps " .
            "FROM {$tbl['nodes_hierarchy']} n " .
            "JOIN {$tbl['tcsteps']} ts ON ts.id = n.id " .
            "WHERE n.node_type_id = 9 AND n.parent_id IN (" . $in . ") AND ts.active = 1 " .
            "GROUP BY n.parent_id");
        if (is_array($stepRs)) {
            foreach ($stepRs as $r) {
                $stepCount[intval($r['tcversion_id'])] = intval($r['steps']);
            }
        }
    }
}

$evaluate = function ($id) use ($cases, $latest, $stepCount, $versionAuthorSets,
                                 $versionsByCase, $projectPrefix, $authorLabel, $tcaWalk) {
    $m = $latest[$id] ?? null;
    $ext = $m ? intval($m['external_id']) : 0;
    $authorKey = $m ? tcaAuthorKey($m['author_id']) : 'unknown';
    $authorId = $m ? intval($m['author_id']) : 0;
    $updaterId = $m ? intval($m['updater_id']) : 0;
    $distinctAuthors = count($versionAuthorSets[$id] ?? array());
    return array(
        'tcase_id' => intval($id),
        'tcase_name' => $cases[$id]['name'],
        'external_id' => $ext,
        'external_full' => ($ext > 0)
            ? (($projectPrefix !== '' ? $projectPrefix . '-' : '') . $ext) : '',
        'suite_id' => intval($cases[$id]['suite']),
        'suite_path' => $tcaWalk($cases[$id]['suite']),
        'version' => $m ? intval($m['version']) : 0,
        'importance' => $m ? intval($m['importance']) : 0,
        'priority_band' => $m ? tcaPriorityBand($m['importance']) : 'unknown',
        'execution_type' => $m ? intval($m['execution_type']) : 0,
        'exec_label' => $m ? tcaExecLabel($m['execution_type']) : 'unknown',
        'steps' => $m ? intval($stepCount[intval($m['tcversion_id'])] ?? 0) : 0,
        'author_id' => $authorId,
        'author_key' => $authorKey,
        'author_name' => $m ? $authorLabel($authorId) : '',
        'updater_id' => $updaterId,
        'updater_name' => $m ? $authorLabel($updaterId) : '',
        'handover' => ($m && $updaterId > 0 && $updaterId !== $authorId),
        'versions_count' => count($versionsByCase[$id] ?? array()),
        'shared_authorship' => $distinctAuthors > 1,
        'active' => $m ? intval($m['active']) : 0,
        'status' => $m ? intval($m['status']) : 0,
        'summary' => $m ? $m['summary'] : '',
        'creation_ts' => $m ? $m['creation_ts'] : '',
        'modification_ts' => $m ? $m['modification_ts'] : '',
    );
};

// Per-author aggregates over the whole scope.
$authors = array();
$allCases = array();
foreach ($scope as $id => $c) {
    $e = $evaluate($id);
    $allCases[] = $e;
    $k = $e['author_key'];
    if (!isset($authors[$k])) {
        $authors[$k] = array(
            'author_key' => $k,
            'author_id' => $e['author_id'],
            'author_name' => $e['author_name'],
            'cases' => 0,
            'high' => 0,
            'medium' => 0,
            'low' => 0,
            'automated' => 0,
            'with_steps' => 0,
            'steps' => 0,
            'handovers' => 0,
            'shared' => 0,
            'version_total' => 0,
            'last_activity' => '',
            'case_ids' => array(),
        );
    }
    $a = &$authors[$k];
    $a['cases']++;
    if ($e['priority_band'] === 'high') { $a['high']++; }
    elseif ($e['priority_band'] === 'medium') { $a['medium']++; }
    elseif ($e['priority_band'] === 'low') { $a['low']++; }
    if ($e['exec_label'] === 'automated') { $a['automated']++; }
    if ($e['steps'] > 0) { $a['with_steps']++; }
    $a['steps'] += $e['steps'];
    if ($e['handover']) { $a['handovers']++; }
    if ($e['shared_authorship']) { $a['shared']++; }
    $a['version_total'] += max(1, $e['versions_count']);
    if ($e['modification_ts'] > $a['last_activity']) {
        $a['last_activity'] = $e['modification_ts'];
    }
    $a['case_ids'][] = $id;
    unset($a);
}

$authorCatalogue = array();
foreach ($authors as $k => $a) {
    $authorCatalogue[] = array(
        'key' => $k,
        'id' => $a['author_id'],
        'name' => $a['author_name'] !== '' ? $a['author_name'] : ($k === 'unknown' ? '' : $k),
        'cases' => $a['cases'],
    );
}
usort($authorCatalogue, function ($x, $y) {
    if ($y['cases'] !== $x['cases']) {
        return $y['cases'] - $x['cases'];
    }
    return strcasecmp($x['name'], $y['name']);
});

$filters = array(
    'suites' => $suiteList,
    'authors' => $authorCatalogue,
);

$totalCases = count($allCases);
$maxShare = 0.0;
$topAuthor = '';
$busFactor = 0;
$cumulative = 0;
$coveredAuthors = 0;
$sortedAuthors = array_values($authors);
usort($sortedAuthors, function ($x, $y) {
    return $y['cases'] - $x['cases'];
});
foreach ($sortedAuthors as $a) {
    $share = $totalCases > 0 ? (100.0 * $a['cases'] / $totalCases) : 0.0;
    if ($share > $maxShare) {
        $maxShare = $share;
        $topAuthor = $a['author_name'] !== '' ? $a['author_name'] : $a['author_key'];
    }
    $cumulative += $a['cases'];
    $coveredAuthors++;
    if ($busFactor === 0 && $totalCases > 0 && $cumulative >= ($totalCases / 2)) {
        $busFactor = $coveredAuthors;
    }
}
if ($busFactor === 0 && $totalCases > 0) {
    $busFactor = $coveredAuthors;
}

$summary = array(
    'total_cases' => $totalCases,
    'distinct_authors' => count($authors),
    'top_author' => $topAuthor,
    'top_share' => round($maxShare, 1),
    'bus_factor' => $busFactor,
    'unattributed' => isset($authors['unknown']) ? $authors['unknown']['cases'] : 0,
    'high' => 0,
    'automated' => 0,
    'with_steps' => 0,
    'handovers' => 0,
    'shared_authorship' => 0,
    'total_versions' => 0,
    'avg_versions' => 0.0,
    'last_activity' => '',
);
foreach ($allCases as $e) {
    if ($e['priority_band'] === 'high') { $summary['high']++; }
    if ($e['exec_label'] === 'automated') { $summary['automated']++; }
    if ($e['steps'] > 0) { $summary['with_steps']++; }
    if ($e['handover']) { $summary['handovers']++; }
    if ($e['shared_authorship']) { $summary['shared_authorship']++; }
    $summary['total_versions'] += max(1, $e['versions_count']);
}
foreach ($authors as $a) {
    if ($a['last_activity'] > $summary['last_activity']) {
        $summary['last_activity'] = $a['last_activity'];
    }
}
$summary['avg_versions'] = $totalCases > 0
    ? round($summary['total_versions'] / $totalCases, 1) : 0.0;

if ($totalCases === 0) {
    $summary['verdict'] = 'no_data';
} elseif ($summary['distinct_authors'] === 1 || $maxShare >= 70.0) {
    $summary['verdict'] = 'concentrated';
} elseif ($maxShare >= 45.0) {
    $summary['verdict'] = 'watch';
} else {
    $summary['verdict'] = 'balanced';
}

$authorFilterRaw = isset($_GET['author_id']) && !is_array($_GET['author_id'])
    ? trim((string)$_GET['author_id']) : '';
$authorFilter = '';
if ($authorFilterRaw !== '' && strtolower($authorFilterRaw) !== 'all' && $authorFilterRaw !== '0') {
    if (strtolower($authorFilterRaw) === 'unknown') {
        $authorFilter = 'unknown';
    } elseif (preg_match('/^[0-9]+$/', $authorFilterRaw) && isset($authors[$authorFilterRaw])) {
        $authorFilter = (string)intval($authorFilterRaw);
    } else {
        tcaFail(400, 'invalid_request', 'Unknown author_id');
    }
}

$q = isset($_GET['q']) && !is_array($_GET['q'])
    ? mb_strtolower(trim((string)$_GET['q']), 'UTF-8') : '';

$rows = array();
foreach ($sortedAuthors as $a) {
    if ($authorFilter !== '' && $a['author_key'] !== $authorFilter) {
        continue;
    }
    $label = $a['author_name'] !== '' ? $a['author_name'] : '';
    if ($q !== '' && mb_strpos(mb_strtolower($label, 'UTF-8'), $q) === false &&
        mb_strpos(mb_strtolower((string)$a['author_id'], 'UTF-8'), $q) === false) {
        continue;
    }
    $share = $totalCases > 0 ? round(100.0 * $a['cases'] / $totalCases, 1) : 0.0;
    $band = 'minor';
    if ($share >= 70.0) { $band = 'dominant'; }
    elseif ($share >= 25.0) { $band = 'major'; }
    $rows[] = array(
        'author_key' => $a['author_key'],
        'author_id' => $a['author_id'],
        'author_name' => $label,
        'cases' => $a['cases'],
        'share' => $share,
        'band' => $band,
        'high' => $a['high'],
        'medium' => $a['medium'],
        'low' => $a['low'],
        'automated' => $a['automated'],
        'with_steps' => $a['with_steps'],
        'steps' => $a['steps'],
        'handovers' => $a['handovers'],
        'shared' => $a['shared'],
        'versions' => $a['version_total'],
        'avg_versions' => $a['cases'] > 0
            ? round($a['version_total'] / $a['cases'], 1) : 0.0,
        'last_activity' => $a['last_activity'],
    );
}

if ($action === 'init') {
    tcaOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
    ));
}

if ($action === 'detail') {
    $rawDetail = trim((string)($_GET['author_id'] ?? ''));
    if ($rawDetail === 'unknown') {
        $detailKey = 'unknown';
    } else {
        $detailKey = tcaPositiveInt($rawDetail);
        if ($detailKey <= 0) {
            tcaFail(400, 'invalid_request', 'Missing or invalid author_id');
        }
        $detailKey = (string)$detailKey;
    }
    if (!isset($authors[$detailKey])) {
        tcaFail(404, 'author_not_found', 'Author not found in this scope');
    }
    $detailCases = array();
    foreach ($allCases as $e) {
        if ($e['author_key'] !== $detailKey) {
            continue;
        }
        $detailCases[] = $e;
    }
    usort($detailCases, function ($x, $y) {
        if ($y['importance'] !== $x['importance']) {
            return $y['importance'] - $x['importance'];
        }
        return strcasecmp($x['tcase_name'], $y['tcase_name']);
    });
    tcaOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'author' => array(
            'author_key' => $detailKey,
            'author_id' => $authors[$detailKey]['author_id'],
            'author_name' => $authors[$detailKey]['author_name'],
            'cases' => $authors[$detailKey]['cases'],
        ),
        'cases' => $detailCases,
    ));
}

if ($action === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $name = 'tc-authorship-' . intval($tprojectId) . '.csv';
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $cols = array(
        'author', 'author_id', 'cases', 'share_pct', 'band', 'high', 'medium',
        'low', 'automated', 'with_steps', 'steps', 'handovers',
        'shared_authorship', 'versions', 'avg_versions', 'last_activity',
    );
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fwrite($out, implode(';', array_map('tcaCsvCell', $cols)) . "\r\n");
    foreach ($rows as $r) {
        $line = array(
            $r['author_name'] !== '' ? $r['author_name'] : $r['author_key'],
            $r['author_id'],
            $r['cases'],
            $r['share'],
            $r['band'],
            $r['high'],
            $r['medium'],
            $r['low'],
            $r['automated'],
            $r['with_steps'],
            $r['steps'],
            $r['handovers'],
            $r['shared'],
            $r['versions'],
            $r['avg_versions'],
            $r['last_activity'],
        );
        fwrite($out, implode(';', array_map('tcaCsvCell', $line)) . "\r\n");
    }
    fclose($out);
    exit;
}

tcaOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filters,
    'filter' => array(
        'suite_id' => $suiteId,
        'author_id' => $authorFilter,
        'q' => $q,
    ),
    'summary' => $summary,
    'rows' => $rows,
));
