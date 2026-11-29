<?php
/**
 * Test Plan Cross-Platform Result Divergence report BFF (Refs #2097).
 *
 * Read-only report over the latest execution of every assigned test-case
 * version on each applicable platform of one test plan. Actions:
 * GET|HEAD ?action=init|report|detail
 */
require_once(__DIR__ . '/../../config.inc.php');
require_once('common.php');
require_once('testplan.class.php');
require_once('testproject.class.php');

doSessionStart();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    http_response_code(405);
    echo json_encode(array('status' => 'error', 'code' => 'method_not_allowed',
        'message' => 'method_not_allowed'));
    exit;
}

require_once(__DIR__ . '/../_guard.php');
bffSameOriginGuard();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function pdvOut($payload, $code = null)
{
    if ($code !== null) {
        http_response_code($code);
    }
    echo json_encode($payload);
    exit;
}

function pdvFail($httpCode, $code)
{
    pdvOut(array('status' => 'error', 'code' => $code, 'message' => $code), $httpCode);
}

function pdvPositiveInt($raw)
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

function pdvDecode($value)
{
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function pdvPct($part, $total)
{
    return $total > 0 ? round(100.0 * $part / $total, 1) : 0.0;
}

function pdvResult($letter)
{
    switch ((string)$letter) {
        case 'p': return 'passed';
        case 'f': return 'failed';
        case 'b': return 'blocked';
    }
    return 'not_run';
}

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || intval($userId) <= 0) {
    pdvFail(401, 'not_authenticated');
}
bffEnforceSession($db);
$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    pdvFail(401, 'not_authenticated');
}

$action = strtolower(trim((string)($_GET['action'] ?? 'init')));
if (!in_array($action, array('init', 'report', 'detail'), true)) {
    pdvFail(400, 'invalid_request');
}

$tplanId = pdvPositiveInt($_GET['tplan_id'] ?? null);
$assertedProjectId = pdvPositiveInt($_GET['tproject_id'] ?? null);
if ($tplanId <= 0) {
    pdvFail(400, 'invalid_request');
}

$tbl = tlObjectWithDB::getDBTables(array(
    'testplans', 'testprojects', 'builds', 'platforms', 'testplan_platforms',
    'testplan_tcversions', 'tcversions', 'nodes_hierarchy', 'executions', 'users',
));

$planRs = $db->get_recordset(
    "SELECT id, testproject_id FROM {$tbl['testplans']} WHERE id = " . intval($tplanId));
if (!is_array($planRs) || count($planRs) === 0) {
    pdvFail(404, 'tplan_not_found');
}
$owningProjectId = intval($planRs[0]['testproject_id']);
if ($owningProjectId <= 0) {
    pdvFail(404, 'tplan_not_found');
}
if (!$user->hasRight($db, 'testplan_metrics', $owningProjectId, $tplanId, true)) {
    tLog('BFF platformdivergence: user ' . intval($userId) .
         ' has no testplan_metrics right on tproject ' . $owningProjectId .
         ' (tplan ' . $tplanId . ')', 'AUDIT');
    pdvFail(403, 'no_right');
}
if ($assertedProjectId > 0 && $assertedProjectId !== $owningProjectId) {
    pdvFail(404, 'project_mismatch');
}

$planName = testplan::getName($db, $tplanId);
$projectName = testproject::getName($db, $owningProjectId);
$prefixRs = $db->get_recordset(
    "SELECT prefix FROM {$tbl['testprojects']} WHERE id = " . intval($owningProjectId));
$prefix = is_array($prefixRs) && count($prefixRs) > 0 ? (string)$prefixRs[0]['prefix'] : '';
if (is_null($planName) || trim((string)$planName) === '') {
    pdvFail(404, 'tplan_not_found');
}

$context = array(
    'tplan_id' => $tplanId,
    'tplan_name' => pdvDecode((string)$planName),
    'tproject_id' => $owningProjectId,
    'tproject_name' => pdvDecode((string)$projectName),
    'prefix' => $prefix,
);

$builds = array();
$buildRs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['builds']} WHERE testproject_id = " . intval($owningProjectId) .
    " AND active = 1 ORDER BY id");
if (is_array($buildRs)) {
    foreach ($buildRs as $b) {
        $builds[] = array('id' => intval($b['id']), 'name' => pdvDecode($b['name']));
    }
}

$platforms = array();
$platformRs = $db->get_recordset(
    "SELECT id, name FROM {$tbl['platforms']} WHERE testproject_id = " . intval($owningProjectId) .
    " ORDER BY name");
if (is_array($platformRs)) {
    foreach ($platformRs as $p) {
        $platforms[] = array('id' => intval($p['id']), 'name' => pdvDecode($p['name']));
    }
}
$platformNames = array();
foreach ($platforms as $p) {
    $platformNames[$p['id']] = $p['name'];
}
$planPlatformIds = array();
$planPlatformQueries = array(
    "SELECT platform_id FROM {$tbl['testplan_platforms']} WHERE testplan_id = " .
        intval($tplanId) . " AND active = 1",
    "SELECT platform_id FROM {$tbl['testplan_tcversions']} WHERE testplan_id = " .
        intval($tplanId) . " AND platform_id > 0",
    "SELECT platform_id FROM {$tbl['executions']} WHERE testplan_id = " .
        intval($tplanId) . " AND platform_id > 0",
);
foreach ($planPlatformQueries as $sql) {
    $planPlatformRs = $db->get_recordset($sql);
    if (is_array($planPlatformRs)) {
        foreach ($planPlatformRs as $r) {
            $pid = intval($r['platform_id']);
            if ($pid > 0 && isset($platformNames[$pid])) {
                $planPlatformIds[$pid] = true;
            }
        }
    }
}
if (count($planPlatformIds) === 0) {
    foreach ($platformNames as $pid => $unused) {
        $planPlatformIds[intval($pid)] = true;
    }
}
$buildNames = array();
foreach ($builds as $b) {
    $buildNames[$b['id']] = $b['name'];
}

$buildId = pdvPositiveInt($_GET['build_id'] ?? null);
$platformId = pdvPositiveInt($_GET['platform_id'] ?? null);
$divergence = isset($_GET['divergence']) && !is_array($_GET['divergence'])
    ? strtolower(trim((string)$_GET['divergence'])) : 'all';
$resultFilter = isset($_GET['result']) && !is_array($_GET['result'])
    ? strtolower(trim((string)$_GET['result'])) : 'all';
$search = isset($_GET['q']) && !is_array($_GET['q']) ? trim((string)$_GET['q']) : '';

$knownBuild = false;
foreach ($builds as $b) {
    if ($b['id'] === $buildId) { $knownBuild = true; break; }
}
if ($buildId > 0 && !$knownBuild) {
    pdvFail(400, 'invalid_request');
}
$knownPlatform = false;
foreach (array_keys($planPlatformIds) as $pid) {
    if (intval($pid) === $platformId) { $knownPlatform = true; break; }
}
if ($platformId > 0 && !$knownPlatform) {
    pdvFail(400, 'invalid_request');
}
$divergenceKinds = array('all', 'consistent', 'mixed_pass_fail', 'mixed_pass_blocked',
    'mixed_fail_blocked', 'mixed_unknown');
if (!in_array($divergence, $divergenceKinds, true)) {
    pdvFail(400, 'invalid_request');
}
$resultKinds = array('all', 'passed', 'failed', 'blocked');
if (!in_array($resultFilter, $resultKinds, true)) {
    pdvFail(400, 'invalid_request');
}

$planPlatforms = array();
foreach ($platforms as $p) {
    if (isset($planPlatformIds[$p['id']])) {
        $planPlatforms[] = $p;
    }
}

$filters = array(
    'builds' => $builds,
    'platforms' => $planPlatforms,
    'divergences' => $divergenceKinds,
    'results' => $resultKinds,
);
$filterEcho = array(
    'build_id' => $buildId,
    'platform_id' => $platformId,
    'divergence' => $divergence,
    'result' => $resultFilter,
    'q' => $search,
);

if ($action === 'init') {
    pdvOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'filters' => $filters,
        'filter' => $filterEcho,
    ));
}

// Test-case versions assigned to this plan and the platforms they apply to.
$versionSql =
    "SELECT tpt.id AS tpt_id, tpt.tcversion_id, tpt.platform_id, " .
    "       ntc.id AS tcase_node_id, ntc.name AS tcase_name, ntc.parent_id AS suite_id, " .
    "       tcv.version, tcv.tc_external_id, tcv.importance " .
    "FROM {$tbl['testplan_tcversions']} tpt " .
    "JOIN {$tbl['nodes_hierarchy']} ntcv ON ntcv.id = tpt.tcversion_id " .
    "JOIN {$tbl['nodes_hierarchy']} ntc ON ntc.id = ntcv.parent_id " .
    "JOIN {$tbl['tcversions']} tcv ON tcv.id = tpt.tcversion_id " .
    "WHERE tpt.testplan_id = " . intval($tplanId);
$versionRs = $db->get_recordset($versionSql);
$versions = array();
$suiteParents = array();
$suiteNames = array();
$suiteIds = array();
if (is_array($versionRs)) {
    foreach ($versionRs as $v) {
        $tcv = intval($v['tcversion_id']);
        $plat = intval($v['platform_id']);
        if (!isset($versions[$tcv])) {
            $versions[$tcv] = array(
                'tcversion_id' => $tcv,
                'tcase_name' => pdvDecode($v['tcase_name']),
                'suite_id' => intval($v['suite_id']),
                'version' => intval($v['version']),
                'external_id' => intval($v['tc_external_id']),
                'importance' => intval($v['importance']),
                'platform_ids' => array(),
            );
        }
        if ($plat === 0) {
            foreach (array_keys($planPlatformIds) as $pid) {
                $versions[$tcv]['platform_ids'][intval($pid)] = true;
            }
        } elseif ($plat > 0 && isset($planPlatformIds[$plat])) {
            $versions[$tcv]['platform_ids'][$plat] = true;
        }
        $suiteIds[intval($v['suite_id'])] = true;
    }
}
if (count($suiteIds) > 0) {
    $queue = array_keys($suiteIds);
    $guard = 0;
    while (count($queue) > 0 && $guard < 500) {
        $guard++;
        $ids = array_splice($queue, 0, 200);
        $in = implode(',', array_map('intval', $ids));
        $suiteRs = $db->get_recordset(
            "SELECT id, name, parent_id, node_type_id FROM {$tbl['nodes_hierarchy']} " .
            "WHERE id IN (" . $in . ")");
        if (!is_array($suiteRs)) {
            continue;
        }
        foreach ($suiteRs as $s) {
            $sid = intval($s['id']);
            $suiteNames[$sid] = pdvDecode($s['name']);
            $parent = intval($s['parent_id']);
            $suiteParents[$sid] = $parent;
            if ($parent > 0 && intval($s['node_type_id']) === 2 && !isset($suiteNames[$parent])) {
                $queue[] = $parent;
            }
        }
    }
}
$pdvSuitePath = function ($suiteId) use (&$suiteParents, &$suiteNames) {
    $parts = array();
    $cur = intval($suiteId);
    $guard = 0;
    while ($cur > 0 && $guard < 32) {
        if (!isset($suiteNames[$cur])) { break; }
        $parts[] = $suiteNames[$cur];
        $cur = intval($suiteParents[$cur] ?? 0);
        $guard++;
    }
    return implode(' / ', array_reverse($parts));
};

// Latest execution per (tcversion, platform) in the scope; one row per event.
$execSql =
    "SELECT e.id, e.tcversion_id, e.platform_id, e.build_id, e.tester_id, " .
    "       e.status, e.execution_ts, e.notes " .
    "FROM {$tbl['executions']} e WHERE e.testplan_id = " . intval($tplanId) .
    " AND EXISTS (SELECT 1 FROM {$tbl['testplan_tcversions']} tpt" .
    "             WHERE tpt.testplan_id = " . intval($tplanId) .
    "               AND tpt.tcversion_id = e.tcversion_id" .
    "               AND (tpt.platform_id = 0 OR tpt.platform_id = e.platform_id))";
if ($buildId > 0) {
    $execSql .= " AND e.build_id = " . intval($buildId);
}
$execSql .= " ORDER BY e.id";
$execRs = $db->get_recordset($execSql);

$latest = array();
$history = array();
if (is_array($execRs)) {
    foreach ($execRs as $e) {
        $tcv = intval($e['tcversion_id']);
        $plat = intval($e['platform_id']);
        $key = $tcv . '|' . $plat;
        $latest[$key] = $e;
        $history[$key][] = array(
            'id' => intval($e['id']),
            'build_id' => intval($e['build_id']),
            'build' => $buildNames[intval($e['build_id'])] ?? '',
            'tester_id' => intval($e['tester_id']),
            'status' => pdvResult($e['status']),
            'execution_ts' => (string)$e['execution_ts'],
            'notes' => pdvDecode((string)$e['notes']),
        );
    }
}

// One row per test-case version with evidence on at least two platforms.
$rows = array();
foreach ($versions as $tcv => $ver) {
    $plats = array_keys($ver['platform_ids']);
    sort($plats);
    $evidence = array();
    foreach ($plats as $pid) {
        $key = $tcv . '|' . intval($pid);
        if (!isset($latest[$key])) {
            continue;
        }
        $e = $latest[$key];
        $evidence[] = array(
            'platform_id' => intval($pid),
            'platform' => $platformNames[intval($pid)] ?? ('platform ' . intval($pid)),
            'result' => pdvResult($e['status']),
            'build_id' => intval($e['build_id']),
            'build' => $buildNames[intval($e['build_id'])] ?? '',
            'tester_id' => intval($e['tester_id']),
            'execution_ts' => (string)$e['execution_ts'],
            'notes' => pdvDecode((string)$e['notes']),
        );
    }
    if (count($evidence) < 2) {
        continue;
    }
    if ($platformId > 0) {
        $hasFiltered = false;
        foreach ($evidence as $ev) {
            if ($ev['platform_id'] === $platformId) { $hasFiltered = true; break; }
        }
        if (!$hasFiltered) {
            continue;
        }
    }

    $counts = array('passed' => 0, 'failed' => 0, 'blocked' => 0, 'not_run' => 0);
    foreach ($evidence as $ev) {
        $counts[$ev['result']]++;
    }
    $distinct = array();
    foreach ($counts as $result => $count) {
        if ($count > 0 && $result !== 'not_run') { $distinct[$result] = true; }
    }
    if ($counts['not_run'] > 0 && count($distinct) > 0) {
        $kind = 'mixed_unknown';
    } elseif (count($distinct) <= 1) {
        $kind = 'consistent';
    } elseif ($counts['passed'] > 0 && $counts['failed'] > 0) {
        $kind = 'mixed_pass_fail';
    } elseif ($counts['passed'] > 0 && $counts['blocked'] > 0) {
        $kind = 'mixed_pass_blocked';
    } elseif ($counts['failed'] > 0 && $counts['blocked'] > 0) {
        $kind = 'mixed_fail_blocked';
    } else {
        $kind = 'mixed_unknown';
    }
    if ($divergence !== 'all' && $divergence !== $kind) {
        continue;
    }
    if ($resultFilter !== 'all' && $counts[$resultFilter] === 0) {
        continue;
    }
    $name = $ver['tcase_name'];
    $suite = $pdvSuitePath($ver['suite_id']);
    $externalId = $prefix . '-' . intval($ver['external_id']);
    if ($search !== '') {
        $haystack = $name . ' ' . $suite . ' ' . $externalId;
        if (stripos($haystack, $search) === false) {
            continue;
        }
    }
    usort($evidence, function ($a, $b) {
        return strcasecmp($a['platform'], $b['platform']);
    });
    $rows[] = array(
        'tcversion_id' => $tcv,
        'external_id' => $externalId,
        'tcase_name' => $name,
        'suite_path' => $suite,
        'version' => $ver['version'],
        'importance' => $ver['importance'],
        'kind' => $kind,
        'divergent' => $kind !== 'consistent' ? 1 : 0,
        'platforms_count' => count($evidence),
        'passed' => $counts['passed'],
        'failed' => $counts['failed'],
        'blocked' => $counts['blocked'],
        'not_run' => $counts['not_run'],
        'evidence' => $evidence,
    );
}

usort($rows, function ($a, $b) {
    if ($a['divergent'] !== $b['divergent']) {
        return $b['divergent'] - $a['divergent'];
    }
    if ($a['failed'] !== $b['failed']) {
        return $b['failed'] - $a['failed'];
    }
    return strcasecmp($a['external_id'], $b['external_id']);
});

$summary = array(
    'versions' => count($rows),
    'divergent' => 0,
    'consistent' => 0,
    'mixed_pass_fail' => 0,
    'mixed_pass_blocked' => 0,
    'mixed_fail_blocked' => 0,
    'mixed_unknown' => 0,
    'passed' => 0,
    'failed' => 0,
    'blocked' => 0,
    'evidence' => 0,
    'divergence_pct' => 0.0,
);
foreach ($rows as $r) {
    $summary[$r['kind']]++;
    $summary['divergent'] += $r['divergent'];
    $summary['passed'] += $r['passed'];
    $summary['failed'] += $r['failed'];
    $summary['blocked'] += $r['blocked'];
    $summary['evidence'] += $r['platforms_count'];
}
$summary['consistent'] = $summary['versions'] - $summary['divergent'];
$summary['divergence_pct'] = pdvPct($summary['divergent'], $summary['versions']);

if ($summary['versions'] === 0) {
    $verdict = 'no_data';
} elseif ($summary['mixed_pass_fail'] > 0 || $summary['divergence_pct'] >= 50.0) {
    $verdict = 'critical';
} elseif ($summary['divergent'] > 0) {
    $verdict = 'watch';
} else {
    $verdict = 'healthy';
}

if ($action === 'detail') {
    $tcversionId = pdvPositiveInt($_GET['tcversion_id'] ?? null);
    if ($tcversionId <= 0) {
        pdvFail(400, 'invalid_request');
    }
    $found = null;
    foreach ($rows as $r) {
        if ($r['tcversion_id'] === $tcversionId) { $found = $r; break; }
    }
    if (is_null($found)) {
        pdvFail(404, 'version_not_found');
    }
    $events = array();
    $eventsTruncated = false;
    foreach ($found['evidence'] as $ev) {
        $key = $tcversionId . '|' . $ev['platform_id'];
        if (!isset($history[$key])) {
            continue;
        }
        $platformHistory = array_reverse($history[$key]);
        if (count($platformHistory) > 20) {
            $eventsTruncated = true;
        }
        foreach (array_slice($platformHistory, 0, 20) as $h) {
            $h['platform'] = $ev['platform'];
            $events[] = $h;
        }
    }
    usort($events, function ($a, $b) {
        $cmp = strcmp($b['execution_ts'], $a['execution_ts']);
        if ($cmp !== 0) {
            return $cmp;
        }
        return $b['id'] - $a['id'];
    });
    $eventsTruncated = $eventsTruncated || count($events) > 100;
    pdvOut(array(
        'status' => 'ok',
        'code' => 200,
        'context' => $context,
        'report_row' => $found,
        'history' => array_slice($events, 0, 100),
        'history_truncated' => $eventsTruncated,
    ));
}

$rowsTruncated = count($rows) > 500;
pdvOut(array(
    'status' => 'ok',
    'code' => 200,
    'context' => $context,
    'filters' => $filters,
    'filter' => $filterEcho,
    'summary' => $summary,
    'verdict' => $verdict,
    'rows' => $rowsTruncated ? array_slice($rows, 0, 500) : $rows,
    'rows_truncated' => $rowsTruncated,
));
