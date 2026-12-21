<?php
/**
 * PDO 数据库连接
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/common.php';

function db() {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
        );
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            error_log('[pjjz] DB Connection Error: ' . $e->getMessage());
            json_out(['code' => 500, 'msg' => '数据库连接失败，请稍后重试'], 500);
        }
    }
    return $pdo;
}
