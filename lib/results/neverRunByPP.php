<?php
/**
 * TestLink Open Source Project - http://testlink.sourceforge.net/
 * This script is distributed under the GNU General Public License 2 or later.
 *
 * Legacy "Test Cases Never Run" (by Test Plan / Platform) controller.
 * Modernized in Refs #2219: redirects to the Dashio screen backed by the
 * reports BFF (api/reports/index.php?action=never_run_init|never_run_result).
 */

require_once('../../config.inc.php');
require_once('common.php');

doSessionStart();

$dest = TL_BASE_HREF . 'gui/templates/results/neverRun.html';
$params = array();
foreach (array('tproject_id', 'tplan_id', 'format') as $k) {
    if (isset($_REQUEST[$k]) && $_REQUEST[$k] !== '' && !is_array($_REQUEST[$k])) {
        $params[$k] = (string)$_REQUEST[$k];
    }
}
if (!empty($params)) {
    $dest .= '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

if (!isset($_SESSION['userID']) || intval($_SESSION['userID']) <= 0) {
    header('Location: ' . TL_BASE_HREF . 'login.php?note=expired&destination=' .
           urlencode($dest));
    exit;
}

header('Location: ' . $dest, true, 302);
exit;
