<?php
require_once(dirname(__FILE__) . '/../../config.inc.php');
require_once('common.php');

doSessionStart();
setPaths();
$db = new database(DB_TYPE);
doDBConnect($db);

if (!checkSessionValid($db)) {
    exit;
}

$method = strtoupper(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    http_response_code(405);
    echo json_encode(array('status' => 'error', 'code' => 'modern_endpoint_only',
        'message' => 'the screen is served by gui/templates/plans/planUrgency.html'));
    exit;
}

$allowed = array('tproject_id', 'tplan_id', 'id', 'node_id', 'level', 'build_id',
    'platform_id', 'form_token', 'testcases', 'testcases_to_show',
    'high_urgency', 'medium_urgency', 'low_urgency');
$qs = array();
foreach ((array)($_GET ?? array()) as $key => $value) {
    if (!in_array($key, $allowed, true) && strpos($key, 'filter_') !== 0) {
        continue;
    }
    if (is_scalar($value)) {
        $qs[$key] = (string)$value;
    } elseif (is_array($value)) {
        $flat = array();
        foreach ($value as $item) {
            if (is_scalar($item)) {
                $flat[] = (string)$item;
            }
        }
        if (count($flat) > 0) {
            $qs[$key] = $flat;
        }
    }
}

$base = str_replace(array("\r", "\n"), '', strval($_SESSION['basehref'] ?? ''));
if (preg_match('~^https?://[^/]+(/.+)$~i', $base, $m)) {
    $base = rtrim($m[1], '/') . '/';
}
if ($base === '' || $base[0] !== '/' || strpos($base, '//') === 0) {
    $base = '/';
}
$url = $base . 'gui/templates/plans/planUrgency.html';
if (count($qs) > 0) {
    $url .= '?' . http_build_query($qs);
}

header('Location: ' . $url, true, 302);
exit;
