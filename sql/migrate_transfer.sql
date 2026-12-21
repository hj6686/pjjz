-- ============================================================
-- 牌局记账 · 转账功能迁移脚本
-- 适用于已部署(已有 rooms/players/rounds 表)的数据库
-- 执行方式: mysql -u<用户> -p<库名> < sql/migrate_transfer.sql
-- 或在 phpMyAdmin 中导入本文件
-- ============================================================
SET NAMES utf8mb4;

-- 新增 transfers 表(待确认转账缓冲)
CREATE TABLE IF NOT EXISTS `transfers` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `room_id` INT UNSIGNED NOT NULL,
  `round_no` INT NOT NULL DEFAULT 0 COMMENT '确认后对应的局号',
  `from_player_id` INT UNSIGNED NOT NULL COMMENT '付款人(输家)',
  `to_player_id` INT UNSIGNED NOT NULL COMMENT '收款人(赢家)',
  `units` INT NOT NULL DEFAULT 1 COMMENT '底分份数',
  `amount` INT NOT NULL DEFAULT 0 COMMENT '金额(元) = units * base_amount',
  `status` TINYINT NOT NULL DEFAULT 0 COMMENT '0=待确认 1=已确认 2=已拒绝/已取消',
  `operator_id` INT UNSIGNED NOT NULL COMMENT '发起转账者',
  `confirmed_by` INT UNSIGNED NULL COMMENT '确认者(收款人)',
  `note` VARCHAR(255) DEFAULT '' COMMENT '备注',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_room` (`room_id`),
  KEY `idx_status` (`room_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='转账记录(输家给赢家)';

-- 说明: base_amount(每底分对应金额) 由应用层 get_rule() 自动补全默认值(5),
--       无需修改 rooms.rule_config 中已有的 JSON, 旧房间也能正常使用转账功能。
