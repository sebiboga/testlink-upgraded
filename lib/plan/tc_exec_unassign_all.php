<?php
/**
 * Legacy entry point - modernized (Refs #1434, #2178).
 *
 * The standalone Dashio screen + BFF now own this flow:
 *   gui/templates/execute/tcUnassignAll.html
 *   api/tcunassignall/index.php
 *
 * This file is kept as a session-guarded, non-mutating redirect shim so
 * stale deep links (filter panel, bookmarks) land on the modern screen.
 */
require_once(dirname(__FILE__) . '/../../config.inc.php');
require_once('common.php');

testlinkInitPage($db, false, false);

$build_id = isset($_REQUEST['build_id']) ? intval($_REQUEST['build_id']) : 0;
$tproject_id = isset($_SESSION['testprojectID']) ? intval($_SESSION['testprojectID']) : 0;
$tplan_id = isset($_SESSION['testplanID']) ? intval($_SESSION['testplanID']) : 0;

$base = rtrim((isset($_SESSION['basehref']) ? $_SESSION['basehref'] : ''), '/');
$target = $base . '/gui/templates/execute/tcUnassignAll.html'
        . '?build_id=' . $build_id
        . '&tproject_id=' . $tproject_id
        . '&tplan_id=' . $tplan_id;

header('Location: ' . $target, true, 302);
exit;

