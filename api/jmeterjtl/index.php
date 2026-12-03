<?php
/**
 * JMeter JTL Viewer BFF API (Refs #2145, parent #1063)
 *
 * Net-new Reports slice: upload/parse an Apache JMeter JTL result file
 * (XML or CSV), compute response-time / throughput / error metrics, keep the
 * raw artifact as execution evidence and expose the saved runs.
 *
 * Routes:
 *   GET  ?action=init[&tproject_id=N]
 *   GET  ?action=runs[&tproject_id=N][&tplan_id=N][&build_id=N]
 *   GET  ?action=detail&id=N[&tproject_id=N]
 *   POST ?action=upload (multipart: jtlFile, tproject_id, title, ...)
 *   POST ?action=delete (JSON: id, tproject_id)
 *
 * Security: session auth + inactivity timeout + same-origin guard; the
 * addressed project is checked for rights BEFORE it is resolved (no
 * existence oracle); reads need testplan_metrics OR mgt_view_tc, writes need
 * mgt_modify_tc. XML is parsed with LIBXML_NONET and network access is never
 * used. Uploads are capped by size and sample count.
 */
require_once(__DIR__ . '/../../config.inc.php');
require_once('common.php');

doSessionStart();
require_once(__DIR__ . '/../_guard.php');
bffSameOriginGuard();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$db = null;
doDBConnect($db);

set_exception_handler(function ($e) {
    error_log('api/jmeterjtl: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(array('status' => 'error', 'code' => 'internal_error',
        'message' => 'Internal error'));
    exit;
});

function jjvOut($data, $code = null) {
    if ($code !== null) { http_response_code($code); }
    echo json_encode($data);
    exit;
}

function jjvFail($code, $message, $http) {
    jjvOut(array('status' => 'error', 'code' => $code, 'message' => $message), $http);
}

$jjvBody = array();
if (strpos(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json') !== false) {
    $decoded = json_decode((string)file_get_contents('php://input'), true);
    if (is_array($decoded)) { $jjvBody = $decoded; }
}

function jjvParam($key, $default = null) {
    global $jjvBody;
    if (array_key_exists($key, $_REQUEST)) { return $_REQUEST[$key]; }
    if (array_key_exists($key, $jjvBody)) { return $jjvBody[$key]; }
    return $default;
}

function jjvInt($key, $default = 0) {
    $v = jjvParam($key, $default);
    return (is_scalar($v) && is_numeric($v)) ? (int)$v : (int)$default;
}

function jjvStr($key, $default = '') {
    $v = jjvParam($key, $default);
    return is_scalar($v) ? trim((string)$v) : (string)$default;
}

$userId = (int)($_SESSION['userID'] ?? 0);
if ($userId <= 0) {
    jjvFail('not_authenticated', 'Not authenticated', 401);
}
$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    jjvFail('user_not_found', 'User not found', 401);
}
bffEnforceSession($db);

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = jjvStr('action');

function jjvTable($db, $ensure = true) {
    $tables = tlObjectWithDB::getDBTables(array('tc_jmeter_runs'));
    $table = $tables['tc_jmeter_runs'];
    if (!$ensure) {
        $exists = $db->db->GetOne('SHOW TABLES LIKE ' . $db->db->qstr($table));
        if (!$exists) { return ''; }
        return $table;
    }
    $db->exec_query(
        'CREATE TABLE IF NOT EXISTS ' . $table . ' (' .
        ' id INT UNSIGNED NOT NULL AUTO_INCREMENT,' .
        ' testproject_id INT UNSIGNED NOT NULL DEFAULT 0,' .
        ' testplan_id INT UNSIGNED NOT NULL DEFAULT 0,' .
        ' build_id INT UNSIGNED NOT NULL DEFAULT 0,' .
        ' tcase_id INT UNSIGNED NOT NULL DEFAULT 0,' .
        ' title VARCHAR(255) NOT NULL DEFAULT \'\',' .
        ' environment VARCHAR(128) NOT NULL DEFAULT \'\',' .
        ' file_name VARCHAR(255) NOT NULL DEFAULT \'\',' .
        ' file_type VARCHAR(8) NOT NULL DEFAULT \'xml\',' .
        ' started_at BIGINT NOT NULL DEFAULT 0,' .
        ' finished_at BIGINT NOT NULL DEFAULT 0,' .
        ' samples INT UNSIGNED NOT NULL DEFAULT 0,' .
        ' failures INT UNSIGNED NOT NULL DEFAULT 0,' .
        ' error_rate DECIMAL(6,2) NOT NULL DEFAULT 0,' .
        ' avg_ms DECIMAL(12,2) NOT NULL DEFAULT 0,' .
        ' summary_json MEDIUMTEXT NULL,' .
        ' raw_jtl MEDIUMTEXT NULL,' .
        ' created_by INT UNSIGNED NOT NULL DEFAULT 0,' .
        ' creation_ts TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,' .
        ' PRIMARY KEY (id), KEY idx_jjv_project (testproject_id),' .
        ' KEY idx_jjv_plan (testplan_id), KEY idx_jjv_build (build_id)' .
        ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8');
    return $table;
}

/** Resolve + authorize the addressed project before reading its name. */
function jjvProject($db, $user, $write = false, $explicitId = 0) {
    $id = $explicitId > 0 ? (int)$explicitId : jjvInt('tproject_id');
    if ($id <= 0) {
        jjvFail('invalid_request', 'A test project is required', 400);
    }
    $canWrite = $user->hasRight($db, 'mgt_modify_tc', $id);
    if (!$canWrite) {
        $canRead = $user->hasRight($db, 'testplan_metrics', $id) ||
                   $user->hasRight($db, 'mgt_view_tc', $id);
        if ($write || !$canRead) {
            jjvFail('no_right', 'No permission for this test project', 403);
        }
    }
    $mgr = new testproject($db);
    $p = $mgr->get_by_id($id);
    if (!$p) {
        jjvFail('project_not_found', 'Test project not found', 404);
    }
    $name = is_array($p) ? (string)($p['name'] ?? '') : (string)$p->name;
    return array('id' => $id, 'name' => $name, 'write' => (bool)$canWrite);
}

function jjvProjects($db, $user) {
    $mgr = new testproject($db);
    $list = (array)$mgr->get_accessible_for_user((int)$user->dbID);
    $out = array();
    foreach ($list as $p) {
        $id = (int)($p['id'] ?? 0);
        if ($id <= 0) { continue; }
        if (!$user->hasRight($db, 'testplan_metrics', $id) &&
            !$user->hasRight($db, 'mgt_view_tc', $id)) { continue; }
        $out[] = array('id' => $id, 'name' => (string)($p['name'] ?? ''));
    }
    usort($out, function ($a, $b) {
        return strcasecmp($a['name'], $b['name']);
    });
    return $out;
}

function jjvOptions($db, $projectId) {
    $plans = (array)$db->db->GetAll(
        'SELECT n.id, n.name FROM testplans p ' .
        'JOIN nodes_hierarchy n ON n.id = p.id ' .
        'WHERE p.testproject_id = ? ORDER BY n.name', array($projectId));
    $builds = (array)$db->db->GetAll(
        'SELECT id, name FROM builds WHERE testproject_id = ? ' .
        'AND active = 1 ORDER BY name', array($projectId));
    return array(
        'plans' => array_map(function ($r) {
            return array('id' => (int)$r['id'], 'name' => (string)$r['name']);
        }, $plans),
        'builds' => array_map(function ($r) {
            return array('id' => (int)$r['id'], 'name' => (string)$r['name']);
        }, $builds),
    );
}

/** Parse JTL XML/CSV into normalized sample rows. */
function jjvParse($raw, $type) {
    $rows = array();
    if ($type === 'csv') {
        $lines = preg_split('/\r\n|\n|\r/', $raw);
        $header = null;
        foreach ($lines as $line) {
            if (trim($line) === '') { continue; }
            $cells = str_getcsv($line);
            if ($header === null) { $header = array_map('strtolower', $cells); continue; }
            if (count($rows) >= 10000) { break; }
            $row = array();
            foreach ($header as $i => $key) { $row[$key] = $cells[$i] ?? ''; }
            $rows[] = array(
                'ts' => (float)($row['timestamp'] ?? $row['timestramp'] ?? $row['timeStamp'] ?? 0),
                't' => (float)($row['elapsed'] ?? 0),
                's' => jjvBool($row['success'] ?? ''),
                'lb' => (string)($row['label'] ?? ''),
                'rc' => (string)($row['responsecode'] ?? $row['responseCode'] ?? ''),
                'by' => (float)($row['bytes'] ?? $row['sentbytes'] ?? 0),
            );
        }
    } else {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false) { jjvFail('invalid_jtl', 'Not a valid JTL file', 422); }
        $walk = function ($node) use (&$walk, &$rows) {
            foreach ($node->children() as $child) {
                $tag = strtolower($child->getName());
                if ($tag === 'httpsample' || $tag === 'sample') {
                    if (count($rows) >= 10000) { return; }
                    $a = $child->attributes();
                    $rows[] = array(
                        'ts' => (float)($a['ts'] ?? 0),
                        't' => (float)($a['t'] ?? 0),
                        's' => jjvBool((string)($a['s'] ?? 'true')),
                        'lb' => (string)($a['lb'] ?? ''),
                        'rc' => (string)($a['rc'] ?? ''),
                        'by' => (float)($a['by'] ?? 0),
                    );
                }
                $walk($child);
            }
        };
        $walk($xml);
    }
    if (count($rows) === 0) { jjvFail('invalid_jtl', 'No samples found in the JTL file', 422); }
    return $rows;
}

function jjvBool($v) {
    if (is_bool($v)) { return $v; }
    $v = strtolower(trim((string)$v));
    return !in_array($v, array('false', '0', 'no', 'n', 'error', 'fail'), true);
}

function jjvPercentile($values, $pct) {
    $n = count($values);
    if ($n === 0) { return 0; }
    $pos = ($n - 1) * $pct / 100;
    $lo = (int)floor($pos);
    $hi = (int)ceil($pos);
    if ($lo === $hi) { return $values[$lo]; }
    return $values[$lo] + ($values[$hi] - $values[$lo]) * ($pos - $lo);
}

function jjvMetrics($rows) {
    $times = array();
    $labels = array();
    $errors = array();
    $failures = 0;
    $bytes = 0;
    $minTs = PHP_INT_MAX;
    $maxTs = 0;
    foreach ($rows as $r) {
        $times[] = $r['t'];
        if (!$r['s']) { $failures++; $key = $r['rc'] !== '' ? $r['rc'] : 'failure';
            $errors[$key] = ($errors[$key] ?? 0) + 1; }
        $labels[$r['lb'] !== '' ? $r['lb'] : '(unlabelled)'] =
            ($labels[$r['lb'] !== '' ? $r['lb'] : '(unlabelled)'] ?? 0) + 1;
        $bytes += $r['by'];
        if ($r['ts'] > 0) { $minTs = min($minTs, (int)$r['ts']); $maxTs = max($maxTs, (int)$r['ts']); }
    }
    sort($times);
    $sum = array_sum($times);
    $n = count($times);
    $duration = ($minTs === PHP_INT_MAX) ? 0 : max(1, ($maxTs - $minTs) / 1000);
    arsort($labels);
    arsort($errors);
    $timeline = array_fill(0, 12, 0);
    if ($maxTs > $minTs) {
        foreach ($rows as $r) {
            $idx = min(11, max(0, (int)floor(($r['ts'] - $minTs) / ($maxTs - $minTs + 1) * 12)));
            $timeline[$idx]++;
        }
    } else {
        $timeline[0] = $n;
    }
    return array(
        'samples' => $n,
        'failures' => $failures,
        'successes' => $n - $failures,
        'error_rate' => round($failures * 100 / $n, 2),
        'avg_ms' => round($sum / $n, 2),
        'min_ms' => round($times[0], 2),
        'max_ms' => round($times[$n - 1], 2),
        'median_ms' => round(jjvPercentile($times, 50), 2),
        'p90_ms' => round(jjvPercentile($times, 90), 2),
        'p95_ms' => round(jjvPercentile($times, 95), 2),
        'p99_ms' => round(jjvPercentile($times, 99), 2),
        'throughput' => round($n / $duration, 2),
        'bytes' => (int)$bytes,
        'duration_s' => round($duration, 2),
        'started_at' => $minTs === PHP_INT_MAX ? 0 : $minTs,
        'finished_at' => $maxTs,
        'labels' => array_slice($labels, 0, 20, true),
        'errors' => array_slice($errors, 0, 20, true),
        'timeline' => $timeline,
    );
}

function jjvLinkIds($db, $projectId) {
    $plan = jjvInt('tplan_id');
    $build = jjvInt('build_id');
    $tcase = jjvInt('tcase_id');
    if ($plan > 0) {
        $ok = $db->db->GetOne('SELECT COUNT(*) FROM testplans WHERE id = ? AND testproject_id = ?',
            array($plan, $projectId));
        if (!$ok) { jjvFail('invalid_plan', 'Test plan does not belong to this project', 400); }
    }
    if ($build > 0) {
        $ok = $db->db->GetOne('SELECT COUNT(*) FROM builds WHERE id = ? AND testproject_id = ?',
            array($build, $projectId));
        if (!$ok) { jjvFail('invalid_build', 'Build does not belong to this project', 400); }
    }
    if ($tcase > 0) {
        $nodeId = $tcase;
        $guard = 0;
        $owner = 0;
        while ($nodeId > 0 && $guard++ < 20) {
            $node = $db->db->GetRow('SELECT id, parent_id, node_type_id FROM nodes_hierarchy WHERE id = ?',
                array($nodeId));
            if (!$node) { break; }
            if ((int)$node['node_type_id'] === 1) { $owner = (int)$node['id']; break; }
            $nodeId = (int)$node['parent_id'];
        }
        if ($owner !== $projectId) {
            jjvFail('invalid_tcase', 'Test case does not belong to this project', 400);
        }
    }
    return array($plan, $build, $tcase);
}

function jjvRunRow($r) {
    return array(
        'id' => (int)$r['id'],
        'testproject_id' => (int)$r['testproject_id'],
        'testplan_id' => (int)$r['testplan_id'],
        'build_id' => (int)$r['build_id'],
        'tcase_id' => (int)$r['tcase_id'],
        'title' => (string)$r['title'],
        'environment' => (string)$r['environment'],
        'file_name' => (string)$r['file_name'],
        'file_type' => (string)$r['file_type'],
        'samples' => (int)$r['samples'],
        'failures' => (int)$r['failures'],
        'error_rate' => (float)$r['error_rate'],
        'avg_ms' => (float)$r['avg_ms'],
        'created_at' => (string)$r['creation_ts'],
    );
}

// ---------------------------------------------------------------------------
// Routing
// ---------------------------------------------------------------------------
$table = jjvTable($db, false);

if ($method === 'GET' || $method === 'HEAD') {
    if ($table === '' && $action === 'runs') {
        jjvOut(array('status' => 'ok', 'runs' => array()));
    }
    if ($table === '' && $action === 'detail') {
        jjvFail('run_not_found', 'Run not found', 404);
    }
    if ($action === 'init') {
        $projects = jjvProjects($db, $user);
        $pid = jjvInt('tproject_id');
        if ($pid <= 0 && count($projects) > 0) { $pid = (int)$projects[0]['id']; }
        if ($pid <= 0) {
            jjvOut(array('status' => 'ok', 'context' => null, 'projects' => array(),
                'options' => array('plans' => array(), 'builds' => array()),
                'grants' => array('write' => false)));
        }
        $p = jjvProject($db, $user, false, $pid);
        jjvOut(array(
            'status' => 'ok',
            'context' => array('id' => $p['id'], 'name' => $p['name']),
            'projects' => $projects,
            'options' => jjvOptions($db, $p['id']),
            'grants' => array('write' => $p['write']),
            'limits' => array('max_bytes' => 2097152, 'max_samples' => 10000),
        ));
    }
    if ($action === 'runs') {
        $p = jjvProject($db, $user, false);
        $sql = 'SELECT * FROM ' . $table . ' WHERE testproject_id = ?';
        $params = array($p['id']);
        if (jjvInt('tplan_id') > 0) { $sql .= ' AND testplan_id = ?'; $params[] = jjvInt('tplan_id'); }
        if (jjvInt('build_id') > 0) { $sql .= ' AND build_id = ?'; $params[] = jjvInt('build_id'); }
        $sql .= ' ORDER BY id DESC LIMIT 200';
        $rows = (array)$db->db->GetAll($sql, $params);
        jjvOut(array('status' => 'ok', 'runs' => array_map('jjvRunRow', $rows)));
    }
    if ($action === 'detail') {
        $p = jjvProject($db, $user, false);
        $id = jjvInt('id');
        if ($id <= 0) { jjvFail('invalid_request', 'A run id is required', 400); }
        $row = $db->db->GetRow('SELECT * FROM ' . $table . ' WHERE id = ? AND testproject_id = ?',
            array($id, $p['id']));
        if (!$row) { jjvFail('run_not_found', 'Run not found', 404); }
        $summary = json_decode((string)$row['summary_json'], true);
        if (!is_array($summary)) { $summary = array(); }
        jjvOut(array('status' => 'ok', 'run' => jjvRunRow($row), 'summary' => $summary,
            'raw_preview' => mb_substr((string)$row['raw_jtl'], 0, 6000),
            'grants' => array('write' => $p['write'])));
    }
    jjvFail('invalid_action', 'Unknown action', 400);
}

if ($method !== 'POST') {
    jjvFail('method_not_allowed', 'Method not allowed', 405);
}

if ($action === 'upload') {
    $p = jjvProject($db, $user, true);
    $table = jjvTable($db, true);
    $file = $_FILES['jtlFile'] ?? null;
    if (!is_array($file) || (int)($file['error'] ?? 1) !== UPLOAD_ERR_OK ||
        !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        jjvFail('missing_file', 'A JTL file is required', 400);
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 2097152) { jjvFail('file_too_large', 'File too large', 413); }
    $raw = file_get_contents((string)$file['tmp_name']);
    if ($raw === false || trim($raw) === '') { jjvFail('invalid_jtl', 'Empty JTL file', 422); }
    if (preg_match('/<[^>]*testResults/i', $raw) || preg_match('/^\s*<\?xml/', $raw)) {
        $type = 'xml';
    } elseif (strpos(strtok($raw, "\n"), ',') !== false) {
        $type = 'csv';
    } else {
        jjvFail('invalid_jtl', 'Not a JTL file', 422);
    }
    $rows = jjvParse($raw, $type);
    $linkIds = jjvLinkIds($db, $p['id']);
    $summary = jjvMetrics($rows);
    $name = basename((string)($file['name'] ?? 'results.jtl'));
    $title = jjvStr('title');
    if ($title === '') { $title = $name; }
    $db->db->Execute(
        'INSERT INTO ' . $table . ' (testproject_id, testplan_id, build_id, tcase_id,' .
        ' title, environment, file_name, file_type, started_at, finished_at, samples,' .
        ' failures, error_rate, avg_ms, summary_json, raw_jtl, created_by)' .
        ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        array($p['id'], $linkIds[0], $linkIds[1], $linkIds[2],
            mb_substr($title, 0, 255), mb_substr(jjvStr('environment'), 0, 128),
            mb_substr($name, 0, 255), $type, $summary['started_at'], $summary['finished_at'],
            $summary['samples'], $summary['failures'], $summary['error_rate'],
            $summary['avg_ms'], json_encode($summary), $raw, $userId));
    $id = (int)$db->insert_id($table);
    jjvOut(array('status' => 'ok', 'id' => $id, 'summary' => $summary), 201);
}

if ($action === 'delete') {
    $p = jjvProject($db, $user, true);
    $table = jjvTable($db, true);
    $id = jjvInt('id');
    if ($id <= 0) { jjvFail('invalid_request', 'A run id is required', 400); }
    $row = $db->db->GetRow('SELECT id FROM ' . $table . ' WHERE id = ? AND testproject_id = ?',
        array($id, $p['id']));
    if (!$row) { jjvFail('run_not_found', 'Run not found', 404); }
    $db->db->Execute('DELETE FROM ' . $table . ' WHERE id = ?', array($id));
    jjvOut(array('status' => 'ok', 'deleted' => true));
}

jjvFail('invalid_action', 'Unknown action', 400);
