<?php
// 函数集

function logMsg($message, $type = 'info') {
    global $CONFIG;
    $timestamp = date('Y-m-d\TH:i:s.v\Z');
    $prefix = $type === 'error' ? '[ERROR]' : ($type === 'success' ? '[SUCCESS]' : '[INFO]');
    $line = "[{$timestamp}] {$prefix} {$message}" . PHP_EOL;
    @file_put_contents($CONFIG['logFile'], $line, FILE_APPEND | LOCK_EX);
}

function getClientIP() {
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        return trim($_SERVER['HTTP_CF_CONNECTING_IP']);
    }
    if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
        return trim($_SERVER['HTTP_X_REAL_IP']);
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
        foreach ($ips as $ip) {
            if (
                strpos($ip, '10.') !== 0 &&
                strpos($ip, '192.168.') !== 0 &&
                strpos($ip, '172.') !== 0 &&
                $ip !== '127.0.0.1' &&
                $ip !== '::1' &&
                strpos($ip, '::ffff:127.') !== 0
            ) {
                return $ip;
            }
        }
        return $ips[0];
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function setSecurityHeaders() {
    header('X-Frame-Options: DENY');
    header('X-XSS-Protection: 1; mode=block');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; style-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; font-src 'self' https://cdnjs.cloudflare.com; img-src 'self' data:; connect-src 'self'");
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
}

function serveFile($filePath) {
    global $MIME_TYPES;

    $ext = strtolower(strrchr($filePath, '.') ?: '');
    $contentType = isset($MIME_TYPES[$ext]) ? $MIME_TYPES[$ext] : 'application/octet-stream';

    if (!file_exists($filePath)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo '404 Page Not Found';
        return;
    }

    $textExts = ['.html', '.css', '.js', '.json', '.svg'];
    $charset = in_array($ext, $textExts) ? '; charset=utf-8' : '';
    header('Content-Type: ' . $contentType . $charset);
    header('Cache-Control: public, max-age=3600');
    http_response_code(200);
    readfile($filePath);
}

function getRateLimitFile() {
    global $CONFIG;
    return dirname($CONFIG['statsFile']) . DIRECTORY_SEPARATOR . 'ratelimit.json';
}

function checkRateLimit($clientIP) {
    global $CONFIG;
    $rateLimitFile = getRateLimitFile();
    $now = intval(microtime(true) * 1000);
    $windowStart = $now - $CONFIG['rateLimitWindow'];

    $fp = @fopen($rateLimitFile, 'c+');
    if (!$fp) {
        return true;
    }

    if (flock($fp, LOCK_EX)) {
        $content = '';
        while (!feof($fp)) {
            $content .= fread($fp, 8192);
        }
        $data = $content ? json_decode($content, true) : [];
        if (!is_array($data)) {
            $data = [];
        }

        if (!isset($data[$clientIP]) || !is_array($data[$clientIP])) {
            $data[$clientIP] = [];
        }

        $validRequests = [];
        foreach ($data[$clientIP] as $time) {
            if ($time > $windowStart) {
                $validRequests[] = $time;
            }
        }

        if (count($validRequests) >= $CONFIG['rateLimitMax']) {
            flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }

        $validRequests[] = $now;
        $data[$clientIP] = $validRequests;

        foreach ($data as $ip => $times) {
            if (empty($times)) {
                unset($data[$ip]);
            }
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        flock($fp, LOCK_UN);
    }
    fclose($fp);
    return true;
}

function hashIP($ip) {
    $hash = 0;
    $len = strlen($ip);
    for ($i = 0; $i < $len; $i++) {
        $char = ord($ip[$i]);
        $hash = (($hash << 5) - $hash) + $char;
        $hash = $hash & $hash;
    }
    return dechex($hash);
}

function getDefaultModuleUsage() {
    return [
        'guessNumber' => 0, 'whatToEat' => 0, 'fortune' => 0, 'blessing' => 0,
        'aiChat' => 0, 'whackAMole' => 0, 'luckyWheel' => 0, 'passwordGen' => 0, 'moodDiary' => 0
    ];
}

function loadStats() {
    global $CONFIG;
    $defaultModuleUsage = getDefaultModuleUsage();
    $today = date('D M j Y');

    $stats = [
        'today' => [
            'date' => $today,
            'uniqueVisitors' => 0,
            'totalVisits' => 0,
            'visitorIPs' => [],
            'moduleUsage' => $defaultModuleUsage
        ],
        'total' => [
            'uniqueVisitors' => 0,
            'totalVisits' => 0,
            'moduleUsage' => $defaultModuleUsage,
            'lastUpdated' => date('c')
        ]
    ];

    try {
        if (file_exists($CONFIG['statsFile'])) {
            $data = json_decode(file_get_contents($CONFIG['statsFile']), true);
            if ($data) {
                if (isset($data['today']) && isset($data['today']['date']) && $data['today']['date'] === $today) {
                    $stats['today'] = array_merge($stats['today'], $data['today']);
                    if (!isset($stats['today']['visitorIPs']) || !is_array($stats['today']['visitorIPs'])) {
                        $stats['today']['visitorIPs'] = [];
                    }
                }
                if (isset($data['total'])) {
                    $stats['total'] = array_merge($stats['total'], $data['total']);
                }
            }
        }
    } catch (Exception $e) {
        logMsg('Failed to load statistics: ' . $e->getMessage(), 'error');
    }

    return $stats;
}

function saveStats($stats) {
    global $CONFIG;
    try {
        $dir = dirname($CONFIG['statsFile']);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($CONFIG['statsFile'], json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    } catch (Exception $e) {
        logMsg('Failed to save statistics: ' . $e->getMessage(), 'error');
    }
}

function recordVisit($clientIP, &$stats) {
    $today = date('D M j Y');
    $hashedIP = hashIP($clientIP);

    if ($stats['today']['date'] !== $today) {
        $stats['today'] = [
            'date' => $today,
            'uniqueVisitors' => 0,
            'totalVisits' => 0,
            'visitorIPs' => [],
            'moduleUsage' => getDefaultModuleUsage()
        ];
    }

    $stats['today']['totalVisits']++;
    $stats['total']['totalVisits']++;

    if (!in_array($hashedIP, $stats['today']['visitorIPs'])) {
        $stats['today']['visitorIPs'][] = $hashedIP;
        $stats['today']['uniqueVisitors']++;
        $stats['total']['uniqueVisitors']++;
    }

    $stats['total']['lastUpdated'] = date('c');
}

function recordModuleUsage($moduleName, &$stats) {
    if (!isset($stats['today']['moduleUsage'][$moduleName])) {
        $stats['today']['moduleUsage'][$moduleName] = 0;
    }
    if (!isset($stats['total']['moduleUsage'][$moduleName])) {
        $stats['total']['moduleUsage'][$moduleName] = 0;
    }

    $stats['today']['moduleUsage'][$moduleName]++;
    $stats['total']['moduleUsage'][$moduleName]++;
    $stats['total']['lastUpdated'] = date('c');
}

function getStats($stats) {
    return [
        'today' => [
            'date' => $stats['today']['date'],
            'uniqueVisitors' => $stats['today']['uniqueVisitors'],
            'totalVisits' => $stats['today']['totalVisits'],
            'moduleUsage' => $stats['today']['moduleUsage']
        ],
        'total' => $stats['total']
    ];
}

function getConnectionsFile() {
    global $CONFIG;
    return dirname($CONFIG['statsFile']) . DIRECTORY_SEPARATOR . 'connections.json';
}

function connectionManagerLoad() {
    $file = getConnectionsFile();
    if (!file_exists($file)) {
        return [];
    }
    $content = @file_get_contents($file);
    if ($content === false) {
        return [];
    }
    $data = json_decode($content, true);
    return is_array($data) ? $data : [];
}

function connectionManagerSave($connections) {
    $file = getConnectionsFile();
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents($file, json_encode($connections));
}

function connectionManagerCleanup(&$connections) {
    $now = time();
    $timeout = 5 * 60;
    foreach ($connections as $ip => $conn) {
        if ($now - $conn['lastActivity'] > $timeout) {
            unset($connections[$ip]);
            logMsg('Cleaned up timeout connection: ' . $ip);
        }
    }
}

function connectionManagerAdd($clientIP) {
    global $CONFIG;
    $connections = connectionManagerLoad();
    connectionManagerCleanup($connections);

    if (count($connections) >= $CONFIG['maxConcurrentUsers']) {
        return false;
    }

    $now = time();
    $connections[$clientIP] = [
        'ip' => $clientIP,
        'connectedAt' => $now,
        'lastActivity' => $now
    ];
    connectionManagerSave($connections);
    return true;
}

function connectionManagerUpdate($clientIP) {
    $connections = connectionManagerLoad();
    if (isset($connections[$clientIP])) {
        $connections[$clientIP]['lastActivity'] = time();
        connectionManagerSave($connections);
    }
}

function connectionManagerRemove($clientIP) {
    $connections = connectionManagerLoad();
    unset($connections[$clientIP]);
    connectionManagerSave($connections);
}

function connectionManagerGetCount() {
    $connections = connectionManagerLoad();
    connectionManagerCleanup($connections);
    return count($connections);
}

function connectionManagerIsFull() {
    global $CONFIG;
    return connectionManagerGetCount() >= $CONFIG['maxConcurrentUsers'];
}

function connectionManagerHas($clientIP) {
    $connections = connectionManagerLoad();
    connectionManagerCleanup($connections);
    return isset($connections[$clientIP]);
}

function validateRequestBody($body) {
    $data = json_decode($body, true);
    if ($data === null) {
        return ['valid' => false, 'error' => 'Invalid JSON format'];
    }
    if (isset($data['messages']) && is_array($data['messages'])) {
        foreach ($data['messages'] as $msg) {
            if (isset($msg['content']) && is_string($msg['content'])) {
                if (mb_strlen($msg['content']) > 4000) {
                    return ['valid' => false, 'error' => 'Message content too long'];
                }
                if (preg_match('/<script|<iframe|<object|<embed/i', $msg['content'])) {
                    return ['valid' => false, 'error' => 'Message contains illegal content'];
                }
            }
        }
    }
    return ['valid' => true];
}

function proxyDeepSeekAPI() {
    global $CONFIG;

    $body = file_get_contents('php://input');
    $bodySize = strlen($body);

    if ($bodySize > $CONFIG['maxRequestSize']) {
        http_response_code(413);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Request body too large']);
        return;
    }

    logMsg('Received AI chat request');

    $validation = validateRequestBody($body);
    if (!$validation['valid']) {
        logMsg('Request body validation failed: ' . $validation['error'], 'error');
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => $validation['error']]);
        return;
    }

    $requestData = json_decode($body, true);
    if ($requestData === null) {
        logMsg('Failed to parse request body', 'error');
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invalid request body']);
        return;
    }

    $apiRequestBody = json_encode([
        'model' => isset($requestData['model']) ? $requestData['model'] : 'deepseek-chat',
        'messages' => isset($requestData['messages']) ? $requestData['messages'] : [],
        'max_tokens' => isset($requestData['max_tokens']) ? $requestData['max_tokens'] : 1000,
        'temperature' => isset($requestData['temperature']) ? $requestData['temperature'] : 0.7,
        'stream' => false
    ]);

    logMsg('Sending request to DeepSeek API...');

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => 'https://' . $CONFIG['apiEndpoint'] . $CONFIG['apiPath'],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $apiRequestBody,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $CONFIG['apiKey'],
            'Content-Length: ' . strlen($apiRequestBody),
            'Accept: application/json'
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADER => true
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        logMsg('Proxy request error: ' . $curlError, 'error');
        http_response_code(500);
        header('Content-Type: application/json');
        header('Access-Control-Allow-Origin: *');
        echo json_encode(['error' => 'Proxy request failed', 'message' => $curlError]);
        return;
    }

    $responseBody = substr($response, $headerSize);

    http_response_code($httpCode);
    header('Content-Type: application/json');
    header('Access-Control-Allow-Origin: *');
    echo $responseBody;

    if ($httpCode === 200) {
        logMsg('AI request successful', 'success');
    } else {
        logMsg('AI request failed with status: ' . $httpCode, 'error');
    }
}

function generateBlessing() {
    global $CONFIG;

    logMsg('Received blessing generation request');

    $apiRequestBody = json_encode([
        'model' => 'deepseek-chat',
        'messages' => [
            ['role' => 'system', 'content' => $CONFIG['blessingSystemPrompt']],
            ['role' => 'user', 'content' => $CONFIG['blessingUserPrompt']]
        ],
        'max_tokens' => 200,
        'temperature' => 0.9,
        'stream' => false
    ]);

    logMsg('Requesting blessing from DeepSeek...');

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => 'https://' . $CONFIG['apiEndpoint'] . $CONFIG['apiPath'],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $apiRequestBody,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $CONFIG['apiKey'],
            'Content-Length: ' . strlen($apiRequestBody),
            'Accept: application/json'
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10
    ]);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        logMsg('API request error: ' . $curlError, 'error');
        http_response_code(500);
        header('Content-Type: application/json');
        header('Access-Control-Allow-Origin: *');
        echo json_encode(['error' => 'API request failed']);
        return;
    }

    try {
        $data = json_decode($response, true);
        if ($data === null) {
            throw new Exception('Invalid JSON response');
        }

        if (isset($data['choices'][0]['message'])) {
            $aiResponse = $data['choices'][0]['message']['content'];

            $blessing = null;
            if (preg_match('/\{[\s\S]*\}/', $aiResponse, $matches)) {
                $parsed = json_decode($matches[0], true);
                if ($parsed) {
                    $blessing = $parsed;
                }
            }

            if ($blessing === null) {
                $blessing = [
                    'text' => mb_substr($aiResponse, 0, 15) ?: 'Fufu wishes you good fortune',
                    'emoji' => '🎀',
                    'desc' => 'Fufu special blessing for you'
                ];
            }

            http_response_code(200);
            header('Content-Type: application/json');
            header('Access-Control-Allow-Origin: *');
            echo json_encode(['blessing' => $blessing]);
            logMsg('Blessing generated successfully', 'success');
        } else {
            throw new Exception('Invalid API response');
        }
    } catch (Exception $e) {
        logMsg('Blessing generation failed: ' . $e->getMessage(), 'error');
        http_response_code(500);
        header('Content-Type: application/json');
        header('Access-Control-Allow-Origin: *');
        echo json_encode(['error' => 'Generation failed']);
    }
}
