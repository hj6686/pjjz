-- ============================================================
-- 牌局记账 · 取消转账5的倍数限制
-- 将 rooms 表中 rule_config 的 base_amount 从 5 改为 1
-- 执行方式: mysql -u<用户> -p<库名> < sql/migrate_base_amount.sql
-- 或在 phpMyAdmin 中导入本文件
-- ============================================================
SET NAMES utf8mb4;

-- 更新所有房间的 base_amount 为 1
UPDATE rooms
SET rule_config = JSON_SET(
    COALESCE(rule_config, '{}'),
    '$.base_amount',
    1
)
WHERE JSON_EXTRACT(rule_config, '$.base_amount') = 5
   OR rule_config IS NULL
   OR JSON_EXTRACT(rule_config, '$.base_amount') IS NULL;

-- 查看更新后的结果
SELECT id, code, name, rule_config
FROM rooms
ORDER BY id;
