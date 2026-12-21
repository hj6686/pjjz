<?php
/**
 * 转账 API（输家给赢家转账，即时生效，无需赢家确认）
 *  action=create  发起单笔转账(房间内任意玩家, from≠to, units>0)
 *  action=batch   批量群转账(操作者→多人, transfers:[{to_player_id, units},...])
 *  action=cancel  撤回转账(10秒内, 仅操作者本人)
 */
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/db.php';

$action = $_GET['action'] ?? '';
$pdo = db();
$data = input();

try {

switch ($action) {

    // ---------- 发起转账(即时生效, 不需要赢家确认) ----------
    case 'create': {
        $code = strtoupper(trim($data['code'] ?? ''));
        $user_token = $data['user_token'] ?? '';
        check_rate_limit($pdo, $user_token, 'transfer', 15, 60);
        $info = check_user($pdo, $code, $user_token);
        $room = $info['room']; $op = $info['player'];

        $from_id = (int)($data['from_player_id'] ?? 0);
        $to_id   = (int)($data['to_player_id'] ?? 0);
        $units   = (int)($data['units'] ?? 0);
        $note    = trim((string)($data['note'] ?? ''));

        if ($from_id <= 0 || $to_id <= 0) fail('请选择付款人和收款人', 400);
        if ($from_id === $to_id) fail('付款人和收款人不能相同', 400);
        if ($units <= 0) fail('转账份数必须大于 0', 400);
        if (mb_strlen($note) > 255) $note = mb_substr($note, 0, 255);

        // 双方都必须在房间内
        $stmt = $pdo->prepare('SELECT id, nickname FROM players WHERE room_id = ? AND id IN (?, ?)');
        $stmt->execute([$room['id'], $from_id, $to_id]);
        if (count($stmt->fetchAll()) !== 2) fail('付款人或收款人不在房间内', 400);

        $amount = $units * BASE_AMOUNT;

        // 事务包裹: 写流水 + 落地分数必须原子性，避免流水已写但分数未更新
        $pdo->beginTransaction();
        try {
            $details = [ $from_id => -$units, $to_id => $units ];
            $round_id = apply_score_change($pdo, $room, $details, $note, (int)$op['id'], 'transfer', true);

            // apply_score_change 内部已用 FOR UPDATE 锁行并更新 current_round,
            // 这里从已锁定的行中读取最新值, 保证 transfers.round_no 一致
            $stmt = $pdo->prepare('SELECT current_round FROM rooms WHERE id = ?');
            $stmt->execute([$room['id']]);
            $new_no = (int)$stmt->fetchColumn();

            $pdo->prepare('INSERT INTO transfers (room_id, from_player_id, to_player_id, units, amount, status, operator_id, confirmed_by, round_no, note) VALUES (?,?,?,?,?,1,?,?,?,?)')
                ->execute([$room['id'], $from_id, $to_id, $units, $amount, $op['id'], $op['id'], $new_no, $note]);
            $tid = (int)$pdo->lastInsertId();

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[pjjz] transfer 转账异常: ' . $e->getMessage());
            fail('转账失败,请稍后重试', 500);
        }

        ok(['transfer_id' => $tid, 'units' => $units, 'amount' => $amount, 'round_no' => $new_no, 'round_id' => $round_id]);
        break;
    }

    // ---------- 群转账(批量发起, 即时生效) ----------
    case 'batch': {
        $code = strtoupper(trim($data['code'] ?? ''));
        $user_token = $data['user_token'] ?? '';
        check_rate_limit($pdo, $user_token, 'transfer', 15, 60);
        $info = check_user($pdo, $code, $user_token);
        $room = $info['room']; $op = $info['player'];

        $transfers = $data['transfers'] ?? [];
        if (!is_array($transfers) || count($transfers) === 0) fail('请选择至少一个收款人', 400);
        if (count($transfers) > 20) fail('单次最多向 20 人转账', 400);

        // 收集所有收款人 ID 并验证
        $to_ids = [];
        foreach ($transfers as $t) {
            $tid = (int)($t['to_player_id'] ?? 0);
            $units = (int)($t['units'] ?? 0);
            if ($tid <= 0) fail('收款人信息不完整', 400);
            if ($tid === (int)$op['id']) fail('收款人不能是自己', 400);
            if ($units <= 0) fail('转账份数必须大于 0', 400);
            $to_ids[] = $tid;
        }
        $to_ids = array_unique($to_ids);

        // 验证所有收款人都在房间内
        $placeholders = implode(',', array_fill(0, count($to_ids), '?'));
        $stmt = $pdo->prepare("SELECT id, nickname FROM players WHERE room_id = ? AND id IN ($placeholders)");
        $stmt->execute(array_merge([$room['id']], $to_ids));
        $valid_players = $stmt->fetchAll();
        if (count($valid_players) !== count($to_ids)) fail('部分收款人不在房间内', 400);

        $results = [];
        $pdo->beginTransaction();
        try {
            // 锁定房间行, 读取最新 current_round
            $stmt = $pdo->prepare('SELECT current_round FROM rooms WHERE id = ? FOR UPDATE');
            $stmt->execute([$room['id']]);
            $base_round_no = (int)$stmt->fetchColumn();

            foreach ($transfers as $t) {
                $tid = (int)$t['to_player_id'];
                $units = (int)$t['units'];
                $amount = $units * BASE_AMOUNT;

                $details = [ (int)$op['id'] => -$units, $tid => $units ];
                $round_id = apply_score_change($pdo, $room, $details, '', (int)$op['id'], 'transfer', true);

                $base_round_no++;
                $pdo->prepare('UPDATE rooms SET current_round = ? WHERE id = ?')
                    ->execute([$base_round_no, $room['id']]);

                $pdo->prepare('INSERT INTO transfers (room_id, from_player_id, to_player_id, units, amount, status, operator_id, confirmed_by, round_no, note) VALUES (?,?,?,?,?,1,?,?,?,?)')
                    ->execute([$room['id'], (int)$op['id'], $tid, $units, $amount, (int)$op['id'], (int)$op['id'], $base_round_no, '']);

                $results[] = [
                    'transfer_id' => (int)$pdo->lastInsertId(),
                    'to_player_id' => $tid,
                    'units' => $units,
                    'amount' => $amount,
                    'round_no' => $base_round_no,
                    'round_id' => $round_id,
                ];
            }

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[pjjz] transfer batch 异常: ' . $e->getMessage());
            fail('群转账失败,请稍后重试', 500);
        }

        ok(['results' => $results, 'total' => count($results)]);
        break;
    }

    // ---------- 撤回转账(10 秒内,仅操作者本人) ----------
    case 'cancel': {
        $code = strtoupper(trim($data['code'] ?? ''));
        $user_token = $data['user_token'] ?? '';
        check_rate_limit($pdo, $user_token, 'transfer_cancel', 5, 60);
        $info = check_user($pdo, $code, $user_token);
        $room = $info['room']; $op = $info['player'];
        $transfer_id = (int)($data['transfer_id'] ?? 0);
        if ($transfer_id <= 0) fail('无效的转账ID', 400);

        // 查找转账记录
        $stmt = $pdo->prepare('SELECT * FROM transfers WHERE id = ? AND room_id = ?');
        $stmt->execute([$transfer_id, $room['id']]);
        $tx = $stmt->fetch();
        if (!$tx) fail('转账记录不存在', 404);
        if ((int)$tx['status'] !== 1) fail('转账已被处理', 400);
        if ((int)$tx['operator_id'] !== (int)$op['id']) fail('只有转账发起人才能撤回', 403);
        // 10 秒内可撤回
        $created = strtotime($tx['created_at']);
        if (time() - $created > 10) fail('已超过10秒，无法撤回', 400);

        // 查找关联的 round
        $round_no = (int)$tx['round_no'];
        $stmt = $pdo->prepare('SELECT * FROM rounds WHERE room_id = ? AND round_no = ? AND round_type = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$room['id'], $round_no, 'transfer']);
        $round = $stmt->fetch();
        if (!$round) fail('关联局记录不存在', 500);

        $pdo->beginTransaction();
        try {
            // 倒推分数
            $stmt = $pdo->prepare('SELECT player_id, delta FROM round_details WHERE round_id = ?');
            $stmt->execute([$round['id']]);
            $details = $stmt->fetchAll();
            foreach ($details as $d) {
                $pid = (int)$d['player_id'];
                $delta = (int)$d['delta'];
                $pdo->prepare('UPDATE players SET total_score = total_score - ? WHERE id = ?')
                    ->execute([$delta, $pid]);
                if ($delta > 0) {
                    $pdo->prepare('UPDATE players SET win_count = GREATEST(0, win_count - 1) WHERE id = ?')->execute([$pid]);
                } elseif ($delta < 0) {
                    $pdo->prepare('UPDATE players SET lose_count = GREATEST(0, lose_count - 1) WHERE id = ?')->execute([$pid]);
                }
            }
            // 删除局记录
            $pdo->prepare('DELETE FROM round_details WHERE round_id = ?')->execute([$round['id']]);
            $pdo->prepare('DELETE FROM rounds WHERE id = ?')->execute([$round['id']]);
            // 如果是最新局则回退 current_round
            if ($round_no === (int)$room['current_round']) {
                $pdo->prepare('UPDATE rooms SET current_round = GREATEST(0, current_round - 1) WHERE id = ?')
                    ->execute([$room['id']]);
            }
            // 标记转账为已撤回
            $pdo->prepare('UPDATE transfers SET status = 2 WHERE id = ?')->execute([$transfer_id]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[pjjz] transfer 撤回异常: ' . $e->getMessage());
            fail('撤回失败,请稍后重试', 500);
        }

        ok(['cancelled' => true, 'transfer_id' => $transfer_id]);
        break;
    }

    default:
        fail('未知 action: ' . $action, 400);
}

} catch (PDOException $e) {
    error_log('[pjjz] transfer DB Error: ' . $e->getMessage());
    fail('服务器繁忙，请稍后重试', 500);
} catch (Throwable $e) {
    error_log('[pjjz] transfer Error: ' . $e->getMessage());
    fail('服务器繁忙，请稍后重试', 500);
}
