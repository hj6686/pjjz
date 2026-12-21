<?php
/**
 * 公共配置 API
 *  提供前端需要的运行时配置（BASE_AMOUNT 等），避免前后端硬编码不同步
 */
require_once __DIR__ . '/common.php';

$action = $_GET['action'] ?? '';

try {
    switch ($action) {
        // 公开配置（前端初始化时拉取）
        case 'public':
            ok([
                'site_name'   => SITE_NAME,
                'base_amount' => BASE_AMOUNT,
                'room_code_len' => ROOM_CODE_LEN,
            ]);
            break;

        default:
            fail('未知 action: ' . $action, 400);
    }
} catch (Throwable $e) {
    error_log('[pjjz] config Error: ' . $e->getMessage());
    fail('服务器繁忙，请稍后重试', 500);
}
