<?php
/**
 * 数据库配置 & 全局常量
 * 直接访问此文件返回 403
 */

if (basename($_SERVER['SCRIPT_FILENAME']) === basename(__FILE__)) {
    http_response_code(403);
    exit('Forbidden');
}

// ===== 数据库配置 =====
// ⚠️ 部署前必须通过 sql/install.php 修改为实际数据库连接信息
// ⚠️ 生产环境请使用专用 MySQL 账号(非 root)并设置强密码
// ⚠️ 以下为占位默认值, 实际部署后会由安装向导覆盖
define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'mahjong_score');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// ===== 站点配置 =====
define('SITE_NAME', '牌局记账');
define('ROOM_CODE_LEN', 4);
define('BASE_AMOUNT', 1);   // 每份对应的人民币金额（元）

// ===== 安全配置 =====
// 生产环境建议关闭错误显示
define('DEBUG_MODE', false);
// CORS 允许的来源域名（空字符串=任意来源, 生产建议设为具体域名）
define('CORS_ORIGIN', '');
