<?php
/**
 * Legacy shim: fix_tplans was modernized (fixTPlans.html + api/fixplans).
 * GET -> redirect to the modern Dashio screen.
 * Any non-GET is rejected (legacy wrote on POST).
 */
require_once('../../config.inc.php');
require_once('common.php');

doSessionStart();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Method not allowed. Use the modern Fix Test Plans screen.';
    exit;
}

if (!isset($_SESSION['userID']) || intval($_SESSION['userID']) <= 0) {
    $dest = '/lib/project/fix_tplans.php';
    redirect(TL_BASE_HREF . 'login.php?note=expired&destination=' . urlencode($dest));
    exit;
}

$target = TL_BASE_HREF . 'gui/templates/projects/fixTPlans.html';
header('Location: ' . $target, true, 302);
exit;
