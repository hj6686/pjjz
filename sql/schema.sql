-- ============================================================
-- 牌局记账 数据库结构
-- 兼容 MySQL 5.7+ / MariaDB 10.2+
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ------------------------------------------------------------
-- 房间表
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `rooms`;
CREATE TABLE `rooms` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `code` CHAR(4) NOT NULL COMMENT '4位房间号',
  `name` VARCHAR(64) NOT NULL DEFAULT '新房间' COMMENT '房间名',
  `owner_token` VARCHAR(32) NOT NULL COMMENT '房主标识 token',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '1=进行中 0=已关闭',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `closed_at` DATETIME NULL,
  `current_round` INT NOT NULL DEFAULT 0 COMMENT '当前局号',
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='房间';

-- ------------------------------------------------------------
-- 玩家表
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `players`;
CREATE TABLE `players` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `room_id` INT UNSIGNED NOT NULL,
  `nickname` VARCHAR(32) NOT NULL COMMENT '昵称',
  `avatar` VARCHAR(16) DEFAULT '' COMMENT '头像 emoji',
  `user_token` VARCHAR(32) NOT NULL COMMENT '玩家在本房间的 token',
  `is_owner` TINYINT NOT NULL DEFAULT 0,
  `total_score` INT NOT NULL DEFAULT 0 COMMENT '当前累计分数(冗余)',
  `win_count` INT NOT NULL DEFAULT 0 COMMENT '赢局数',
  `lose_count` INT NOT NULL DEFAULT 0 COMMENT '输局数',
  `joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '最近活跃时间(用于在线状态)',
  KEY `idx_room` (`room_id`),
  KEY `idx_seen` (`room_id`, `last_seen_at`),
  UNIQUE KEY `uk_room_user` (`room_id`, `user_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='玩家';

-- ------------------------------------------------------------
-- 一局记录
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `rounds`;
CREATE TABLE `rounds` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `room_id` INT UNSIGNED NOT NULL,
  `round_no` INT NOT NULL COMMENT '局号(房间内自增)',
  `round_type` VARCHAR(16) NOT NULL COMMENT 'round/transfer/custom',
  `total_delta` INT NOT NULL DEFAULT 0 COMMENT '所有人分数变动总和(校验用,应为 0)',
  `note` VARCHAR(255) DEFAULT '' COMMENT '备注',
  `operator_id` INT UNSIGNED NOT NULL COMMENT '记帐人',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_room_no` (`room_id`, `round_no`),
  KEY `idx_created` (`room_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每局记录';

-- ------------------------------------------------------------
-- 记分明细
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `round_details`;
CREATE TABLE `round_details` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `round_id` INT UNSIGNED NOT NULL,
  `player_id` INT UNSIGNED NOT NULL,
  `delta` INT NOT NULL COMMENT '正=赢 负=输',
  KEY `idx_round` (`round_id`),
  KEY `idx_player` (`player_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='记分明细';

-- ------------------------------------------------------------
-- 转账记录(待确认缓冲: 输家发起 → 赢家确认后落地为 round)
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `transfers`;
CREATE TABLE `transfers` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `room_id` INT UNSIGNED NOT NULL,
  `round_no` INT NOT NULL DEFAULT 0 COMMENT '确认后对应的局号',
  `from_player_id` INT UNSIGNED NOT NULL COMMENT '付款人(输家)',
  `to_player_id` INT UNSIGNED NOT NULL COMMENT '收款人(赢家)',
  `units` INT NOT NULL DEFAULT 1 COMMENT '份数',
  `amount` INT NOT NULL DEFAULT 0 COMMENT '金额(元) = units * base_amount',
  `status` TINYINT NOT NULL DEFAULT 0 COMMENT '0=待确认 1=已确认 2=已拒绝/已取消',
  `operator_id` INT UNSIGNED NOT NULL COMMENT '发起转账者',
  `confirmed_by` INT UNSIGNED NULL COMMENT '确认者(收款人)',
  `note` VARCHAR(255) DEFAULT '' COMMENT '备注',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_room` (`room_id`),
  KEY `idx_status` (`room_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='转账记录(输家给赢家)';

SET FOREIGN_KEY_CHECKS = 1;

-- ------------------------------------------------------------
-- 留言板
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `messages`;
CREATE TABLE `messages` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `nickname` VARCHAR(32) NOT NULL COMMENT '昵称',
  `content` TEXT NOT NULL COMMENT '留言内容(最多500字)',
  `user_token` VARCHAR(64) NOT NULL COMMENT '发布者标识',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_time` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='留言板';

-- ------------------------------------------------------------
-- 限流表（防刷）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `rate_limits`;
CREATE TABLE `rate_limits` (
  `ident`     VARCHAR(64) NOT NULL COMMENT '标识(IP或user_token)',
  `action`    VARCHAR(32) NOT NULL COMMENT '操作类型',
  `window_ts` INT UNSIGNED NOT NULL COMMENT '窗口起始时间戳',
  `hits`      INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '命中次数',
  PRIMARY KEY (`ident`, `action`, `window_ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='限流记录';
