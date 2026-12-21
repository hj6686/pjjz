<?php
/**
 * 访问统计
 * - record: 每次访问记录一条，返回累计总次数
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/common.php';

$origin = defined('CORS_ORIGIN') && CORS_ORIGIN !== '' ? CORS_ORIGIN : '*';
header('Access-Control-Allow-Origin: ' . $origin);
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Content-Type: application/json; charset=utf-8');

// CORS 预检
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$action = $_GET['action'] ?? '';

if ($action !== 'record') {
    fail('未知 action', 400);
}

try {
    $pdo = db();

    // 限流: 每个 IP 每分钟最多统计 30 次
    check_rate_limit($pdo, client_ip(), 'visitor', 30, 60);

    // 每次访问插入一条记录（ip 填唯一值兼容旧表 UNIQUE KEY）
    $pdo->prepare("INSERT INTO site_visitors (ip, created_at) VALUES (?, NOW())")->execute([uniqid('', true)]);

    // 返回累计总次数
    $total = $pdo->query('SELECT COUNT(*) FROM site_visitors')->fetchColumn();

    json_out([
        'code' => 0,
        'msg'  => 'ok',
        'data' => ['total' => (int)$total]
    ]);
} catch (Throwable $e) {
    error_log('[pjjz] visitor Error: ' . $e->getMessage());
    json_out(['code' => 500, 'msg' => '服务器繁忙，请稍后重试'], 500);
}
