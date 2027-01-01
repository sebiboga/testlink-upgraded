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

// Build a root-relative destination so both login gates accept it:
// - api/auth/index.php safeDestination() allows only root-relative (/...)
//   paths with no ':' / control chars (anti-open-redirect).
// - login.php authorizePostProcessing() allows same-app root-relative paths.
// Using an absolute TL_BASE_HREF URL here was rejected (issue #2220).
$basePath = rtrim((string)(parse_url(TL_BASE_HREF, PHP_URL_PATH) ?? '/'), '/');
$dest = $basePath . '/gui/templates/results/neverRun.html';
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
