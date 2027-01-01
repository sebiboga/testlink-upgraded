<?php
/**
 * TestLink Open Source Project - http://testlink.sourceforge.net/
 * This script is distributed under the GNU General Public License 2 or later.
 *
 * Legacy Classic Requirement Search results controller.
 * Modernized in Refs #2185: redirects to the Dashio screen backed by the
 * reqclassicsearch BFF (api/reqclassicsearch/index.php).
 *
 * The modern screen accepts the legacy form field names as deep-link query
 * params (name, reqStatus, reqType, version, reqSpecId, coverage, ...), so
 * we forward the full request to preserve bookmarked/posted searches.
 */

require_once('../../config.inc.php');
require_once('common.php');

doSessionStart();

$basePath = rtrim((string)(parse_url(TL_BASE_HREF, PHP_URL_PATH) ?? '/'), '/');
$dest = $basePath . '/gui/templates/requirements/reqClassicSearch.html';
$params = array();
foreach ($_REQUEST as $k => $v) {
    if (is_array($v) || $v === '' || $v === null) {
        continue;
    }
    // Skip framework/internal params; keep search criteria.
    if (in_array($k, array('doAction', 'submit', 'PHPSESSID'), true)) {
        continue;
    }
    $params[$k] = (string)$v;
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
