<?php
/**
 * 房间 API
 *  action=create         创建房间
 *  action=join           加入房间
 *  action=info           房间详情
 *  action=poll           轮询增量(返回最新局号后的局 + 玩家列表)
 *  action=close          关闭房间
 *  action=reset_score    清零所有玩家分数(并清空 rounds, 仅房主)
 *  action=kick           踢人(仅房主)
 */
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/db.php';

$action = $_GET['action'] ?? '';
$pdo = db();
$data = input();

try {

switch ($action) {

    // ---------- 创建房间 ----------
    case 'create': {
        check_rate_limit($pdo, client_ip(), 'create_room', 5, 60);
        $name = '新房间'; // 房间名固定,前端不再输入
        $owner_nick = trim($data['nickname'] ?? '房主');
        $owner_avatar = trim($data['avatar'] ?? '🀄');

        // 生成唯一房间码
        $attempt = 0;
        do {
            $code = gen_room_code();
            $stmt = $pdo->prepare('SELECT id FROM rooms WHERE code = ?');
            $stmt->execute([$code]);
            $exists = $stmt->fetch();
            $attempt++;
        } while ($exists && $attempt < 20);
        if ($exists) fail('房间码生成失败,请重试', 500);

        $owner_token = gen_token();
        $user_token  = gen_token();

        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO rooms (code, name, owner_token) VALUES (?, ?, ?)')
            ->execute([$code, $name, $owner_token]);
        $room_id = $pdo->lastInsertId();

        $pdo->prepare('INSERT INTO players (room_id, nickname, avatar, user_token, is_owner) VALUES (?, ?, ?, ?, 1)')
            ->execute([$room_id, $owner_nick, $owner_avatar, $user_token]);
        $player_id = $pdo->lastInsertId();
        $pdo->commit();

        // 防御性验证: 确保 players 表中确实有这个 user_token
        $stmt = $pdo->prepare('SELECT id FROM players WHERE room_id = ? AND user_token = ?');
        $stmt->execute([$room_id, $user_token]);
        if (!$stmt->fetch()) {
            fail('玩家创建异常,请重试', 500);
        }

        ok([
            'code'         => $code,
            'room_id'      => (int)$room_id,
            'owner_token'  => $owner_token,
            'user_token'   => $user_token,
            'player_id'    => (int)$player_id,
        ]);
        break;
    }

    // ---------- 加入房间 ----------
    case 'join': {
        check_rate_limit($pdo, client_ip(), 'join_room', 20, 60);
        $code = strtoupper(trim($data['code'] ?? ''));
        $nick = trim($data['nickname'] ?? '');
        $avatar = trim($data['avatar'] ?? '🀄');
        $reconnect_token = trim($data['user_token'] ?? ''); // 客户端可传旧 token 复用
        if ($code === '' || $nick === '') fail('房间码和昵称不能为空');
        if (mb_strlen($nick) > 32) $nick = mb_substr($nick, 0, 32);

        $stmt = $pdo->prepare('SELECT * FROM rooms WHERE code = ?');
        $stmt->execute([$code]);
        $room = $stmt->fetch();
        if (!$room) fail('房间不存在', 404);
        if ((int)$room['status'] === 0) fail('房间已关闭', 410);

        // ----- 重连复用: 传了 user_token 且本房间存在 → 复用, 不创建新行 -----
        if ($reconnect_token !== '') {
            $stmt = $pdo->prepare('SELECT * FROM players WHERE room_id = ? AND user_token = ?');
            $stmt->execute([$room['id'], $reconnect_token]);
            $existing = $stmt->fetch();
            if ($existing) {
                // 检查昵称是否被别人占了
                if ($nick !== $existing['nickname']) {
                    $stmt = $pdo->prepare('SELECT id FROM players WHERE room_id = ? AND nickname = ? AND id <> ?');
                    $stmt->execute([$room['id'], $nick, $existing['id']]);
                    if ($stmt->fetch()) {
                        fail('昵称 "' . $nick . '" 已被其他人占用, 请换一个');
                    }
                }
                // 更新昵称/头像 + 刷新 last_seen(忽略字段不存在)
                try {
                    $pdo->prepare('UPDATE players SET nickname = ?, avatar = ?, last_seen_at = NOW() WHERE id = ?')
                        ->execute([$nick, $avatar, $existing['id']]);
                } catch (PDOException $e) {
                    $pdo->prepare('UPDATE players SET nickname = ?, avatar = ? WHERE id = ?')
                        ->execute([$nick, $avatar, $existing['id']]);
                }
                ok([
                    'code'         => $code,
                    'room_id'      => (int)$room['id'],
                    'user_token'   => $reconnect_token,
                    'player_id'    => (int)$existing['id'],
                    'reconnected'  => true,
                ]);
                break;
            }
            // 传了 token 但本房间没有这个玩家, 继续走"新建"逻辑(忽略旧 token)
        }

        // ----- 新建玩家 -----
        // 昵称去重(只针对本房间其他玩家)
        $base = $nick; $i = 2;
        while (true) {
            $stmt = $pdo->prepare('SELECT id FROM players WHERE room_id = ? AND nickname = ?');
            $stmt->execute([$room['id'], $nick]);
            if (!$stmt->fetch()) break;
            $nick = $base . $i;
            $i++;
        }

        $user_token = gen_token();
        $pdo->prepare('INSERT INTO players (room_id, nickname, avatar, user_token) VALUES (?, ?, ?, ?)')
            ->execute([$room['id'], $nick, $avatar, $user_token]);
        $player_id = $pdo->lastInsertId();

        ok([
            'code'        => $code,
            'room_id'     => (int)$room['id'],
            'user_token'  => $user_token,
            'player_id'   => (int)$player_id,
            'reconnected' => false,
        ]);
        break;
    }

    // ---------- 重连验证(轻量, 仅验证 token 是否还有效) ----------
    case 'reconnect': {
        check_rate_limit($pdo, client_ip(), 'reconnect', 10, 60);
        $code = strtoupper(trim($data['code'] ?? ''));
        $user_token = trim($data['user_token'] ?? '');
        if ($code === '' || $user_token === '') fail('缺少参数');
        $stmt = $pdo->prepare('SELECT id, status FROM rooms WHERE code = ?');
        $stmt->execute([$code]);
        $room = $stmt->fetch();
        if (!$room) fail('房间不存在', 404);
        if ((int)$room['status'] === 0) fail('房间已关闭', 410);

        $stmt = $pdo->prepare('SELECT id, nickname, avatar, is_owner FROM players WHERE room_id = ? AND user_token = ?');
        $stmt->execute([$room['id'], $user_token]);
        $player = $stmt->fetch();
        if (!$player) {
            fail('你已不在该房间, 请重新加入', 404);
        }

        // 刷新心跳(忽略字段不存在,兼容老库)
        try {
            $pdo->prepare('UPDATE players SET last_seen_at = NOW() WHERE id = ?')
                ->execute([$player['id']]);
        } catch (PDOException $e) {
            // last_seen_at 字段不存在时静默忽略
        }

        ok([
            'code'         => $code,
            'room_id'      => (int)$room['id'],
            'room_status'  => (int)$room['status'],
            'player'       => [
                'id'       => (int)$player['id'],
                'nickname' => $player['nickname'],
                'avatar'   => $player['avatar'],
                'is_owner' => (int)$player['is_owner'],
            ],
        ]);
        break;
    }

    // ---------- 心跳(批量更新 last_seen) ----------
    case 'heartbeat': {
        check_rate_limit($pdo, $data['user_token'] ?? client_ip(), 'heartbeat', 120, 60);
        $code = strtoupper(trim($data['code'] ?? ''));
        $user_token = trim($data['user_token'] ?? '');
        if ($code === '' || $user_token === '') fail('缺少参数');
        $stmt = $pdo->prepare('SELECT r.id AS rid, p.id AS pid FROM rooms r
                                JOIN players p ON p.room_id = r.id
                                WHERE r.code = ? AND p.user_token = ?');
        $stmt->execute([$code, $user_token]);
        $row = $stmt->fetch();
        if (!$row) fail('不在房间内', 404);
        try {
            $pdo->prepare('UPDATE players SET last_seen_at = NOW() WHERE id = ?')->execute([$row['pid']]);
        } catch (PDOException $e) {
            // 兼容老库
        }
        ok(['ts' => time()]);
        break;
    }

    // ---------- 房间详情 ----------
    case 'info': {
        check_rate_limit($pdo, client_ip(), 'room_info', 60, 60);
        $code = strtoupper(trim($_GET['code'] ?? ''));
        if ($code === '') fail('缺少房间码');
        $stmt = $pdo->prepare('SELECT * FROM rooms WHERE code = ?');
        $stmt->execute([$code]);
        $room = $stmt->fetch();
        if (!$room) fail('房间不存在', 404);

        auto_close_stale_rooms($pdo);

        $players = get_players_with_online($pdo, $room['id']);

        $stmt = $pdo->prepare('SELECT id, round_no, round_type, note, operator_id, created_at FROM rounds WHERE room_id = ? ORDER BY round_no DESC LIMIT 20');
        $stmt->execute([$room['id']]);
        $rounds = $stmt->fetchAll();

        ok([
            'code'        => $code,
            'name'        => $room['name'],
            'status'      => (int)$room['status'],
            'current_round' => (int)$room['current_round'],
            'created_at'  => $room['created_at'],
            'players'     => array_map(function($p){
                $p['is_owner'] = (int)$p['is_owner'];
                $p['total_score'] = (int)$p['total_score'];
                $p['win_count'] = (int)$p['win_count'];
                $p['lose_count'] = (int)$p['lose_count'];
                $p['id'] = (int)$p['id'];
                return $p;
            }, $players),
            'recent_rounds' => array_map(function($r){
                $r['id'] = (int)$r['id'];
                $r['round_no'] = (int)$r['round_no'];
                $r['operator_id'] = (int)$r['operator_id'];
                return $r;
            }, $rounds),
        ]);
        break;
    }

    // ---------- 轮询增量 ----------
    case 'poll': {
        check_rate_limit($pdo, $_GET['user_token'] ?? client_ip(), 'poll', 60, 60);
        $code = strtoupper(trim($_GET['code'] ?? ''));
        $since = (int)($_GET['since'] ?? 0);
        $user_token = trim($_GET['user_token'] ?? '');
        if ($code === '') fail('缺少房间码');
        $stmt = $pdo->prepare('SELECT * FROM rooms WHERE code = ?');
        $stmt->execute([$code]);
        $room = $stmt->fetch();
        if (!$room) fail('房间不存在', 404);

        // 心跳: 顺便刷新自己的 last_seen(兼容老库)
        if ($user_token !== '') {
            try {
                $pdo->prepare('UPDATE players SET last_seen_at = NOW()
                                WHERE room_id = ? AND user_token = ?')
                    ->execute([$room['id'], $user_token]);
            } catch (PDOException $e) {
                // 忽略
            }
        }

        // 顺便触发过期房间清理
        auto_close_stale_rooms($pdo);

        $players = get_players_with_online($pdo, $room['id']);

        $stmt = $pdo->prepare('SELECT r.id, r.round_no, r.round_type, r.note, r.operator_id, r.created_at, d.player_id, d.delta
                                FROM rounds r
                                JOIN round_details d ON d.round_id = r.id
                                WHERE r.room_id = ? AND r.round_no > ?
                                ORDER BY r.round_no, d.id');
        $stmt->execute([$room['id'], $since]);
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
                'delta' => (int)$row['delta'],
            ];
        }
        $rounds = array_values($rounds);

        ok([
            'code'        => $code,
            'current_round' => (int)$room['current_round'],
            'status'      => (int)$room['status'],
            'players'     => array_map(function($p){
                $p['id'] = (int)$p['id'];
                $p['is_owner'] = (int)$p['is_owner'];
                foreach (['total_score','win_count','lose_count'] as $k) {
                    $p[$k] = (int)$p[$k];
                }
                return $p;
            }, $players),
            'new_rounds'  => $rounds,
            'server_time' => time(),
        ]);
        break;
    }

    // ---------- 关闭房间(仅房主) ----------
    case 'close': {
        $code = strtoupper(trim($data['code'] ?? ''));
        $owner_token = $data['owner_token'] ?? '';
        check_rate_limit($pdo, $owner_token, 'close_room', 5, 60);
        $room = check_owner($pdo, $code, $owner_token);
        $pdo->prepare('UPDATE rooms SET status = 0, closed_at = NOW() WHERE id = ?')
            ->execute([$room['id']]);
        ok(['closed' => true]);
        break;
    }

    // ---------- 重开房间(仅房主) ----------
    case 'reopen': {
        $code = strtoupper(trim($data['code'] ?? ''));
        $owner_token = $data['owner_token'] ?? '';
        check_rate_limit($pdo, $owner_token, 'reopen_room', 5, 60);
        $room = check_owner($pdo, $code, $owner_token);
        $pdo->prepare('UPDATE rooms SET status = 1, closed_at = NULL WHERE id = ?')
            ->execute([$room['id']]);
        ok(['reopened' => true]);
        break;
    }

    // ---------- 清零分数(仅房主) ----------
    case 'reset_score': {
        $code = strtoupper(trim($data['code'] ?? ''));
        $owner_token = $data['owner_token'] ?? '';
        check_rate_limit($pdo, $owner_token, 'reset_score', 3, 60);
        $room = check_owner($pdo, $code, $owner_token);
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM round_details WHERE round_id IN (SELECT id FROM rounds WHERE room_id = ?)')
            ->execute([$room['id']]);
        $pdo->prepare('DELETE FROM rounds WHERE room_id = ?')->execute([$room['id']]);
        $pdo->prepare('UPDATE players SET total_score=0, win_count=0, lose_count=0 WHERE room_id = ?')
            ->execute([$room['id']]);
        $pdo->prepare('UPDATE rooms SET current_round=0 WHERE id = ?')->execute([$room['id']]);
        $pdo->commit();
        ok(['reset' => true]);
        break;
    }

    // ---------- 踢人(仅房主) ----------
    case 'kick': {
        $code = strtoupper(trim($data['code'] ?? ''));
        $owner_token = $data['owner_token'] ?? '';
        check_rate_limit($pdo, $owner_token, 'kick_player', 5, 60);
        $player_id = (int)($data['player_id'] ?? 0);
        $room = check_owner($pdo, $code, $owner_token);
        if ($player_id <= 0) fail('参数错误');

        $stmt = $pdo->prepare('SELECT * FROM players WHERE id = ? AND room_id = ?');
        $stmt->execute([$player_id, $room['id']]);
        $p = $stmt->fetch();
        if (!$p) fail('玩家不存在', 404);
        if ((int)$p['is_owner'] === 1) fail('不能踢房主');

        // 移除该玩家（保留 round_details 历史记录以保证数据完整性）
        // 该玩家的分数变动已写入 round_details，其他玩家的 total_score/胜负统计不受影响
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM players WHERE id = ?')->execute([$player_id]);
        $pdo->commit();
        ok(['kicked' => true, 'player_id' => $player_id]);
        break;
    }

    default:
        fail('未知 action: ' . $action, 400);
}

} catch (PDOException $e) {
    error_log('[pjjz] room DB Error: ' . $e->getMessage());
    fail('服务器繁忙，请稍后重试', 500);
} catch (Throwable $e) {
    error_log('[pjjz] room Error: ' . $e->getMessage());
    fail('服务器繁忙，请稍后重试', 500);
}
