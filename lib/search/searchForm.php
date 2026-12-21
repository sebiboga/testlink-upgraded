<?php
session_start();
$base = str_replace(array("\r", "\n"), '', strval($_SESSION['basehref'] ?? ''));
if (preg_match('~^https?://[^/]+(/.+)$~i', $base, $m)) {
    $base = rtrim($m[1], '/') . '/';
}
if ($base === '' || $base[0] !== '/' || strpos($base, '//') === 0) {
    $base = '/';
}
$params = array();
if (isset($_REQUEST['tproject_id']) && is_scalar($_REQUEST['tproject_id'])) {
    $params['tproject_id'] = intval($_REQUEST['tproject_id']);
}
if (isset($_SESSION['testprojectID'])) {
    $params['tproject_id'] = intval($_SESSION['testprojectID']);
}
$query = http_build_query($params);
header('Location: ' . $base . 'gui/templates/testcases/tcSearchForm.html' .
       ($query !== '' ? '?' . $query : ''));
exit;
