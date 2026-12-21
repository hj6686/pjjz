<?php
/**
 * 健康检查端点
 * 用于监控系统运行状态, 返回 DB 连接 + 基本服务状态
 * 生产环境建议通过内网或 Token 访问
 */
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/db.php';

$checks = [];
$healthy = true;

// 1. DB 连接检查
try {
    $pdo = db();
    $pdo->query('SELECT 1');
    $checks['database'] = 'ok';
} catch (Throwable $e) {
    $checks['database'] = 'error: ' . $e->getMessage();
    $healthy = false;
}

// 2. 磁盘空间检查 (日志/数据目录)
$data_dir = dirname(__DIR__);
$free = @disk_free_space($data_dir);
if ($free !== false) {
    $free_mb = round($free / 1024 / 1024, 1);
    $checks['disk_free_mb'] = $free_mb;
    if ($free_mb < 50) {
        $checks['disk_warning'] = true;
    }
}

// 3. PHP 版本
$checks['php_version'] = PHP_VERSION;

ok([
    'status'    => $healthy ? 'healthy' : 'degraded',
    'checks'    => $checks,
    'timestamp' => date('Y-m-d H:i:s'),
]);
