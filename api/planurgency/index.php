<?php
$pathInfo = isset($_SERVER['PATH_INFO']) ? (string)$_SERVER['PATH_INFO'] : '';
if ($pathInfo === '') {
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $pathInfo = preg_replace('#^/api/planurgency(/index\.php)?#', '', (string)$requestPath);
}
$segments = array_values(array_filter(explode('/', trim($pathInfo, '/')), 'strlen'));
$route = implode('/', $segments);

$methods = [
    'urgency' => ['GET'],
    'urgency/suite' => ['GET', 'POST'],
    'urgency/tcases' => ['POST'],
];
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if (!isset($methods[$route])) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Unknown route']);
    exit;
}
if (!in_array($method, $methods[$route], true)) {
    if (!headers_sent()) {
        header('Allow: ' . implode(', ', $methods[$route]));
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

$_SERVER['PATH_INFO'] = '/' . $route;
require __DIR__ . '/../plans/index.php';
