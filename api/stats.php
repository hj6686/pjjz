<?php
/**
 * 战绩统计 API
 *  action=overview   战绩总览(每个玩家的总分/胜场/输场/最大单局赢)
 *  action=player     单人详细战绩
 *  action=leaderboard 排行榜(按总分降序)
 *  action=settle     结算建议(转账最小化)
 *  action=export     导出 JSON 全量数据
 */
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/db.php';

$action = $_GET['action'] ?? '';
$pdo = db();

try {

switch ($action) {

    // ---------- 战绩总览 ----------
    case 'overview': {
        check_rate_limit($pdo, client_ip(), 'stats_overview', 30, 60);
        $code = strtoupper(trim($_GET['code'] ?? ''));
        $stmt = $pdo->prepare('SELECT * FROM rooms WHERE code = ?');
        $stmt->execute([$code]);
        $room = $stmt->fetch();
        if (!$room) fail('房间不存在', 404);

        // 玩家基础统计
        $stmt = $pdo->prepare('SELECT id, nickname, avatar, is_owner, total_score, win_count, lose_count, joined_at
                                FROM players WHERE room_id = ? ORDER BY id');
        $stmt->execute([$room['id']]);
        $players = $stmt->fetchAll();

        // 每局每人 delta(用于算最大单局赢/输)
        $stmt = $pdo->prepare('SELECT d.player_id, d.delta
                                FROM round_details d
                                JOIN rounds r ON r.id = d.round_id
                                WHERE r.room_id = ?');
        $stmt->execute([$room['id']]);
        $rows = $stmt->fetchAll();

        $max_win = []; $max_lose = [];
        foreach ($rows as $row) {
            $pid = (int)$row['player_id'];
            $delta = (int)$row['delta'];
            if (!isset($max_win[$pid]) || $delta > $max_win[$pid]) $max_win[$pid] = $delta;
            if (!isset($max_lose[$pid]) || $delta < $max_lose[$pid]) $max_lose[$pid] = $delta;
        }

        $out = [];
        foreach ($players as $p) {
            $pid = (int)$p['id'];
            $win = (int)$p['win_count'];
            $lose = (int)$p['lose_count'];
            $total_round = $win + $lose;
            $out[] = [
                'id'            => $pid,
                'nickname'      => $p['nickname'],
                'avatar'        => $p['avatar'],
                'is_owner'      => (int)$p['is_owner'],
                'total_score'   => (int)$p['total_score'],
                'win_count'     => $win,
                'lose_count'    => $lose,
                'total_round'   => $total_round,
                'win_rate'      => $total_round > 0 ? round($win * 100 / $total_round, 1) : 0,
                'max_win'       => (int)($max_win[$pid] ?? 0),
                'max_lose'      => (int)($max_lose[$pid] ?? 0),
                'joined_at'     => $p['joined_at'],
            ];
        }

        // 排序: 总分降序
        usort($out, function($a, $b) {
            return $b['total_score'] - $a['total_score'];
        });

        ok([
            'code'          => $code,
            'room_name'     => $room['name'],
            'total_rounds'  => (int)$room['current_round'],
            'players'       => $out,
        ]);
        break;
    }

    // ---------- 单人详细 ----------
    case 'player': {
        check_rate_limit($pdo, client_ip(), 'stats_player', 30, 60);
        $code = strtoupper(trim($_GET['code'] ?? ''));
        $player_id = (int)($_GET['player_id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM rooms WHERE code = ?');
        $stmt->execute([$code]);
        $room = $stmt->fetch();
        if (!$room) fail('房间不存在', 404);

        $stmt = $pdo->prepare('SELECT * FROM players WHERE id = ? AND room_id = ?');
        $stmt->execute([$player_id, $room['id']]);
        $p = $stmt->fetch();
        if (!$p) fail('玩家不存在', 404);

        // 该玩家参与的局
        $stmt = $pdo->prepare('SELECT r.id, r.round_no, r.round_type, r.note, r.created_at, d.delta
                                FROM rounds r
                                JOIN round_details d ON d.round_id = r.id
                                WHERE r.room_id = ? AND d.player_id = ?
                                ORDER BY r.round_no DESC');
        $stmt->execute([$room['id'], $player_id]);
        $rows = $stmt->fetchAll();

        $rounds = array_map(function($row) {
            return [
                'id'         => (int)$row['id'],
                'round_no'   => (int)$row['round_no'],
                'round_type' => $row['round_type'],
                'note'       => $row['note'],
                'delta'      => (int)$row['delta'],
                'created_at' => $row['created_at'],
            ];
        }, $rows);

        $total_score = 0; $max_win = 0; $max_lose = 0;
        $win_amount = 0; $lose_amount = 0;
        $base = BASE_AMOUNT;
        foreach ($rounds as $r) {
            $total_score += $r['delta'];
            if ($r['delta'] > 0) { $win_amount += $r['delta']; if ($r['delta'] > $max_win) $max_win = $r['delta']; }
            if ($r['delta'] < 0) { $lose_amount += abs($r['delta']); if ($r['delta'] < $max_lose) $max_lose = $r['delta']; }
        }

        ok([
            'player' => [
                'id'            => (int)$p['id'],
                'nickname'      => $p['nickname'],
                'avatar'        => $p['avatar'],
                'is_owner'      => (int)$p['is_owner'],
                'total_score'   => $total_score,
                'win_count'     => (int)$p['win_count'],
                'lose_count'    => (int)$p['lose_count'],
                'win_amount'    => $win_amount * $base,
                'lose_amount'   => $lose_amount * $base,
                'max_win'       => $max_win,
                'max_lose'      => $max_lose,
            ],
            'rounds' => $rounds,
        ]);
        break;
    }

    // ---------- 排行榜 ----------
    case 'leaderboard': {
        check_rate_limit($pdo, client_ip(), 'stats_leaderboard', 20, 60);
        $code = strtoupper(trim($_GET['code'] ?? ''));
        $stmt = $pdo->prepare('SELECT id, name FROM rooms WHERE code = ?');
        $stmt->execute([$code]);
        $room = $stmt->fetch();
        if (!$room) fail('房间不存在', 404);

        $stmt = $pdo->prepare('SELECT id, nickname, avatar, total_score, win_count, lose_count
                                FROM players WHERE room_id = ? ORDER BY total_score DESC, win_count DESC');
        $stmt->execute([$room['id']]);
        $list = $stmt->fetchAll();
        $out = [];
        foreach ($list as $i => $p) {
            $out[] = [
                'rank'         => $i + 1,
                'id'           => (int)$p['id'],
                'nickname'     => $p['nickname'],
                'avatar'       => $p['avatar'],
                'total_score'  => (int)$p['total_score'],
                'win_count'    => (int)$p['win_count'],
                'lose_count'   => (int)$p['lose_count'],
            ];
        }
        ok(['room' => ['code' => $code, 'name' => $room['name']], 'list' => $out]);
        break;
    }

    // ---------- 结算建议(转账最小化) ----------
    case 'settle': {
        check_rate_limit($pdo, client_ip(), 'stats_settle', 10, 60);
        $code = strtoupper(trim($_GET['code'] ?? ''));
        $stmt = $pdo->prepare('SELECT id FROM rooms WHERE code = ?');
        $stmt->execute([$code]);
        $room = $stmt->fetch();
        if (!$room) fail('房间不存在', 404);

        $stmt = $pdo->prepare('SELECT id, nickname, total_score FROM players WHERE room_id = ?');
        $stmt->execute([$room['id']]);
        $players = $stmt->fetchAll();

        $balances = []; // positive = 收, negative = 付
        foreach ($players as $p) {
            $balances[] = [
                'id'       => (int)$p['id'],
                'nickname' => $p['nickname'],
                'balance'  => (int)$p['total_score'], // 已按"分"算, 用户最终自换算成钱
            ];
        }

        // 转账最小化算法: 贪心, 一头多收、一头多付, 配对抵消
        $debtors  = array_filter($balances, fn($x) => $x['balance'] < 0);
        $creditors = array_filter($balances, fn($x) => $x['balance'] > 0);
        $debtors = array_values($debtors);
        $creditors = array_values($creditors);

        $transfers = [];
        $i = 0; $j = 0;
        while ($i < count($debtors) && $j < count($creditors)) {
            $pay = min(-$debtors[$i]['balance'], $creditors[$j]['balance']);
            if ($pay > 0) {
                $transfers[] = [
                    'from_id'   => $debtors[$i]['id'],
                    'from_name' => $debtors[$i]['nickname'],
                    'to_id'     => $creditors[$j]['id'],
                    'to_name'   => $creditors[$j]['nickname'],
                    'amount'    => $pay,
                ];
            }
            $debtors[$i]['balance']  += $pay;
            $creditors[$j]['balance'] -= $pay;
            if ($debtors[$i]['balance'] === 0) $i++;
            if ($creditors[$j]['balance'] === 0) $j++;
        }

        ok([
            'code'      => $code,
            'balances'  => $balances,
            'transfers' => $transfers,
        ]);
        break;
    }

    // ---------- 导出全量数据 ----------
    case 'export': {
        check_rate_limit($pdo, client_ip(), 'stats_export', 5, 60);
        $code = strtoupper(trim($_GET['code'] ?? ''));
        $stmt = $pdo->prepare('SELECT * FROM rooms WHERE code = ?');
        $stmt->execute([$code]);
        $room = $stmt->fetch();
        if (!$room) fail('房间不存在', 404);

        $stmt = $pdo->prepare('SELECT * FROM players WHERE room_id = ?');
        $stmt->execute([$room['id']]);
        $players = $stmt->fetchAll();

        // 防止 GROUP_CONCAT 截断（默认 1024 字节，大数据量可能丢失明细）
        $pdo->exec('SET SESSION group_concat_max_len = 1048576');

        $stmt = $pdo->prepare('SELECT r.*, GROUP_CONCAT(CONCAT(d.player_id, ":", d.delta) SEPARATOR "|") AS deltas
                                FROM rounds r
                                LEFT JOIN round_details d ON d.round_id = r.id
                                WHERE r.room_id = ?
                                GROUP BY r.id
                                ORDER BY r.round_no');
        $stmt->execute([$room['id']]);
        $rounds = $stmt->fetchAll();

        $export = [
            'room' => [
                'code'        => $room['code'],
                'name'        => $room['name'],
                'created_at'  => $room['created_at'],
            ],
            'players' => $players,
            'rounds'  => $rounds,
            'exported_at' => date('Y-m-d H:i:s'),
        ];

        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="mahjong_' . $code . '_' . date('Ymd_His') . '.json"');
        echo json_encode($export, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    default:
        fail('未知 action: ' . $action, 400);
}

} catch (PDOException $e) {
    error_log('[pjjz] stats DB Error: ' . $e->getMessage());
    fail('服务器繁忙，请稍后重试', 500);
} catch (Throwable $e) {
    error_log('[pjjz] stats Error: ' . $e->getMessage());
    fail('服务器繁忙，请稍后重试', 500);
}
