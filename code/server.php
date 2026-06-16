<?php
// 执行服务

require_once __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'functions.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'router.php';

$statsDir = $CONFIG['dataDir'];
if (!is_dir($statsDir)) {
    mkdir($statsDir, 0755, true);
}
if (!file_exists($CONFIG['statsFile'])) {
    $defaultStats = [
        'today' => [
            'date' => date('D M j Y'),
            'uniqueVisitors' => 0,
            'totalVisits' => 0,
            'visitorIPs' => [],
            'moduleUsage' => getDefaultModuleUsage()
        ],
        'total' => [
            'uniqueVisitors' => 0,
            'totalVisits' => 0,
            'moduleUsage' => getDefaultModuleUsage(),
            'lastUpdated' => date('c')
        ]
    ];
    file_put_contents($CONFIG['statsFile'], json_encode($defaultStats, JSON_PRETTY_PRINT));
}

$stats = loadStats();

$clientIP = getClientIP();
$method = $_SERVER['REQUEST_METHOD'];
$pathname = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($pathname === false || $pathname === null) {
    $pathname = '/';
}

setSecurityHeaders();

if (!checkRateLimit($clientIP)) {
    http_response_code(429);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Too many requests, please try again later']);
    logMsg('Rate limit triggered: ' . $clientIP, 'error');
    exit;
}

if (!empty($_SERVER['HTTP_ORIGIN'])) {
    header('Access-Control-Allow-Origin: ' . $_SERVER['HTTP_ORIGIN']);
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Max-Age: 86400');

if ($method === 'OPTIONS') {
    http_response_code(200);
    exit;
}

logMsg($method . ' ' . $pathname);

$isMainPage = ($pathname === '/' || $pathname === '/index.html');
$isAPI = (strpos($pathname, '/api/') === 0);

if ($isMainPage || $isAPI) {
    if (connectionManagerIsFull() && !connectionManagerHas($clientIP)) {
        handleRateLimit();
        logMsg('Concurrency limit triggered: ' . $clientIP . ', active connections: ' . connectionManagerGetCount(), 'error');
        exit;
    }

    connectionManagerAdd($clientIP);
    register_shutdown_function(function() use ($clientIP) {
        connectionManagerRemove($clientIP);
    });
    connectionManagerUpdate($clientIP);
}

if ($pathname === '/api/chat' && $method === 'POST') {
    proxyDeepSeekAPI();
} elseif ($pathname === '/api/blessing' && $method === 'POST') {
    generateBlessing();
} elseif ($pathname === '/api/stats') {
    handleStatsAPI($method, $clientIP, $stats);
} elseif ($pathname === '/api/stats/module') {
    handleModuleStatsAPI($method, $stats);
} elseif ($pathname === '/health') {
    handleHealth();
} else {
    handleStaticFiles($pathname);
}
