<?php
/**
 * 历史记录 API
 *  action=list      历史记录
 *  action=detail    单局明细
 *  action=delete    删除一局 (房主或记账人)
 */
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/db.php';

$action = $_GET['action'] ?? '';
$pdo = db();
$data = input();

try {

switch ($action) {

    // ---------- 历史记录 ----------
    case 'list': {
        check_rate_limit($pdo, client_ip(), 'round_list', 20, 60);
        $code = strtoupper(trim($_GET['code'] ?? ''));
        $page = max(1, (int)($_GET['page'] ?? 1));
        $size = min(100, max(5, (int)($_GET['size'] ?? 20)));
        $stmt = $pdo->prepare('SELECT id, current_round FROM rooms WHERE code = ?');
        $stmt->execute([$code]);
        $room = $stmt->fetch();
        if (!$room) fail('房间不存在', 404);

        $offset = ($page - 1) * $size;
        $stmt = $pdo->prepare('SELECT r.id, r.round_no, r.round_type, r.note, r.operator_id, r.created_at,
                                       d.player_id, d.delta, p.nickname
                                FROM rounds r
                                JOIN round_details d ON d.round_id = r.id
                                JOIN players p ON p.id = d.player_id
                                WHERE r.room_id = ?
                                ORDER BY r.round_no DESC, d.id
                                LIMIT ? OFFSET ?');
        $stmt->execute([$room['id'], $size, $offset]);
        $rows = $stmt->fetchAll();

        $rounds = [];
        foreach ($rows as $row) {
            $rid = (int)$row['id'];
            if (!isset($rounds[$rid])) {
                $rounds[$rid] = [
                    'id' => $rid,
                    'round_no' => (int)$row['round_no'],
                    'round_type' => $row['round_type'],
                    'note' => $row['note'],
                    'operator_id' => (int)$row['operator_id'],
                    'created_at' => $row['created_at'],
                    'details' => [],
                ];
            }
            $rounds[$rid]['details'][] = [
                'player_id' => (int)$row['player_id'],
                'nickname'  => $row['nickname'],
                'delta'     => (int)$row['delta'],
            ];
        }

        ok([
            'list'  => array_values($rounds),
            'total' => (int)$room['current_round'],
            'page'  => $page,
            'size'  => $size,
        ]);
        break;
    }

    // ---------- 单局明细 ----------
    case 'detail': {
        check_rate_limit($pdo, client_ip(), 'round_detail', 30, 60);
        $code = strtoupper(trim($_GET['code'] ?? ''));
        $round_id = (int)($_GET['round_id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM rooms WHERE code = ?');
        $stmt->execute([$code]);
        $room = $stmt->fetch();
        if (!$room) fail('房间不存在', 404);

        $stmt = $pdo->prepare('SELECT * FROM rounds WHERE id = ? AND room_id = ?');
        $stmt->execute([$round_id, $room['id']]);
        $r = $stmt->fetch();
        if (!$r) fail('记录不存在', 404);

        $stmt = $pdo->prepare('SELECT d.player_id, d.delta, p.nickname
                                FROM round_details d
                                JOIN players p ON p.id = d.player_id
                                WHERE d.round_id = ?
                                ORDER BY d.id');
        $stmt->execute([$round_id]);
        $details = $stmt->fetchAll();
        foreach ($details as &$d) {
            $d['player_id'] = (int)$d['player_id'];
            $d['delta'] = (int)$d['delta'];
        }
        $r['id'] = (int)$r['id'];
        $r['round_no'] = (int)$r['round_no'];
        $r['operator_id'] = (int)$r['operator_id'];
        $r['details'] = $details;
        ok($r);
        break;
    }

    // ---------- 删除一局(房主或记账人) ----------
    case 'delete': {
        $code = strtoupper(trim($data['code'] ?? ''));
        $user_token = $data['user_token'] ?? '';
        check_rate_limit($pdo, $user_token, 'round_delete', 5, 60);
        $round_id = (int)($data['round_id'] ?? 0);
        $info = check_user($pdo, $code, $user_token);
        $room = $info['room']; $op = $info['player'];

        $stmt = $pdo->prepare('SELECT * FROM rounds WHERE id = ? AND room_id = ?');
        $stmt->execute([$round_id, $room['id']]);
        $r = $stmt->fetch();
        if (!$r) fail('记录不存在', 404);

        $is_owner = (int)$op['is_owner'] === 1;
        // 简化: 仅房主或记账人本人可删
        if ((int)$r['operator_id'] !== (int)$op['id'] && !$is_owner) {
            fail('无权删除', 403);
        }

        $pdo->beginTransaction();
        // 倒推分数和统计
        $stmt = $pdo->prepare('SELECT player_id, delta FROM round_details WHERE round_id = ?');
        $stmt->execute([$round_id]);
        $details = $stmt->fetchAll();

        foreach ($details as $d) {
            $pid = (int)$d['player_id'];
            $delta = (int)$d['delta'];
            $pdo->prepare('UPDATE players SET total_score = total_score - ? WHERE id = ?')
                ->execute([$delta, $pid]);
            // 倒推赢/负次数
            if ($delta > 0) {
                $pdo->prepare('UPDATE players SET win_count = GREATEST(0, win_count - 1) WHERE id = ?')->execute([$pid]);
            } elseif ($delta < 0) {
                $pdo->prepare('UPDATE players SET lose_count = GREATEST(0, lose_count - 1) WHERE id = ?')->execute([$pid]);
            }
        }

        $pdo->prepare('DELETE FROM round_details WHERE round_id = ?')->execute([$round_id]);
        $pdo->prepare('DELETE FROM rounds WHERE id = ?')->execute([$round_id]);
        // 仅当删除的是最后一局时才递减 current_round
        if ((int)$r['round_no'] === (int)$room['current_round']) {
            $pdo->prepare('UPDATE rooms SET current_round = GREATEST(0, current_round - 1) WHERE id = ?')
                ->execute([$room['id']]);
        }
        $pdo->commit();

        ok(['deleted' => true]);
        break;
    }

    default:
        fail('未知 action: ' . $action, 400);
}

} catch (PDOException $e) {
    error_log('[pjjz] round DB Error: ' . $e->getMessage());
    fail('服务器繁忙，请稍后重试', 500);
} catch (Throwable $e) {
    error_log('[pjjz] round Error: ' . $e->getMessage());
    fail('服务器繁忙，请稍后重试', 500);
}
