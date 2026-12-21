-- ============================================================
-- 留言板 - 数据表迁移
-- 从 lyb/data.php 文件存储 迁移到 MySQL
-- ============================================================
SET NAMES utf8mb4;

DROP TABLE IF EXISTS `messages`;
CREATE TABLE `messages` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `nickname` VARCHAR(32) NOT NULL COMMENT '昵称',
  `content` TEXT NOT NULL COMMENT '留言内容(最多500字)',
  `user_token` VARCHAR(64) NOT NULL COMMENT '发布者标识(浏览器Cookie)',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_time` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='留言板';
