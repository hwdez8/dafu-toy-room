<?php
// 路由

function handleStatsAPI($method, $clientIP, &$stats) {
    logMsg('Stats API request: ' . $method . ' from ' . $clientIP);

    if ($method === 'GET') {
        http_response_code(200);
        header('Content-Type: application/json');
        header('Access-Control-Allow-Origin: *');
        echo json_encode(getStats($stats));
    } elseif ($method === 'POST') {
        recordVisit($clientIP, $stats);
        saveStats($stats);
        http_response_code(200);
        header('Content-Type: application/json');
        header('Access-Control-Allow-Origin: *');
        echo json_encode(['success' => true]);
    }
}

function handleModuleStatsAPI($method, &$stats) {
    if ($method === 'POST') {
        $body = file_get_contents('php://input');
        try {
            $data = json_decode($body, true);
            if ($data === null) {
                throw new Exception('Invalid JSON');
            }
            if (isset($data['module'])) {
                recordModuleUsage($data['module'], $stats);
                saveStats($stats);
            }
            http_response_code(200);
            header('Content-Type: application/json');
            header('Access-Control-Allow-Origin: *');
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Invalid data']);
        }
    }
}

function handleHealth() {
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode([
        'status' => 'ok',
        'timestamp' => date('c'),
        'service' => 'Dafu Toy Room'
    ]);
}

function handleRateLimit() {
    global $CONFIG;
    $rateLimitPage = $CONFIG['websiteDir'] . DIRECTORY_SEPARATOR . 'rate-limit.html';

    if (file_exists($rateLimitPage)) {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        readfile($rateLimitPage);
    } else {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        echo '<h1>Service Busy, Please Try Again Later</h1>';
    }
}

function handleStaticFiles($pathname) {
    global $CONFIG;

    if ($pathname === '/') {
        $filePath = $CONFIG['websiteDir'] . DIRECTORY_SEPARATOR . 'index.html';
    } else {
        $websitePath = $CONFIG['websiteDir'] . str_replace('/', DIRECTORY_SEPARATOR, $pathname);
        if (file_exists($websitePath) && is_file($websitePath)) {
            $filePath = $websitePath;
        } else {
            $filePath = $CONFIG['coreDir'] . str_replace('/', DIRECTORY_SEPARATOR, $pathname);
        }
    }

    $resolvedPath = realpath($filePath);
    $rootPath = realpath($CONFIG['coreDir']);

    if ($resolvedPath === false) {
        serveFileFallback($filePath);
        return;
    }

    if (strpos($resolvedPath, $rootPath) !== 0) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo '403 Forbidden';
        return;
    }

    serveFile($filePath);
}

function serveFileFallback($filePath) {
    $normalized = str_replace('\\', '/', $filePath);
    if (!file_exists($filePath)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo '404 Page Not Found';
        return;
    }
    serveFile($filePath);
}
