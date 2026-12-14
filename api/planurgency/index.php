<?php
$pathInfo = isset($_SERVER['PATH_INFO']) ? (string)$_SERVER['PATH_INFO'] : '';
if ($pathInfo === '') {
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $pathInfo = preg_replace('#^/api/planurgency(/index\.php)?#', '', (string)$requestPath);
}
$segments = array_values(array_filter(explode('/', trim($pathInfo, '/')), 'strlen'));
$route = implode('/', $segments);

if (!in_array($route, ['urgency', 'urgency/suite', 'urgency/tcases'], true)) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Unknown route']);
    exit;
}

$_SERVER['PATH_INFO'] = '/' . $route;
require __DIR__ . '/../plans/index.php';
