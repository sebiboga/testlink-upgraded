<?php
/**
 * TestLink Open Source Project - http://testlink.sourceforge.net/
 * This script is distributed under the GNU General Public License 2 or later.
 *
 * Legacy Classic Requirement Search form controller.
 * Modernized in Refs #2185: redirects to the Dashio screen backed by the
 * reqclassicsearch BFF (api/reqclassicsearch/index.php).
 */

require_once('../../config.inc.php');
require_once('common.php');

doSessionStart();

$basePath = rtrim((string)(parse_url(TL_BASE_HREF, PHP_URL_PATH) ?? '/'), '/');
$dest = $basePath . '/gui/templates/requirements/reqClassicSearch.html';
$params = array();
foreach (array('tproject_id') as $k) {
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
