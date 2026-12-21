<?php
/**
 * 公共函数: 输出 / Token / 校验
 */
require_once __DIR__ . '/../config.php';

function json_out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    $origin = defined('CORS_ORIGIN') && CORS_ORIGIN !== '' ? CORS_ORIGIN : '*';
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('X-XSS-Protection: 1; mode=block');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function ok($data = []) {
    json_out(['code' => 0, 'msg' => 'ok', 'data' => $data]);
}

function fail($msg, $code = 400) {
    json_out(['code' => $code, 'msg' => $msg], $code === 0 ? 400 : $code);
}

function input() {
    $raw = file_get_contents('php://input');
    $data = [];
    if ($raw) {
        $parsed = json_decode($raw, true);
        if (is_array($parsed)) $data = $parsed;
    }
    // 仅当请求 Content-Type 为 JSON 且无 JSON body 时, 才从 GET/POST 读取
    // 防止 CSRF 利用表单提交绕过 JSON 验证
    $ct = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
    if (empty($data) && stripos($ct, 'application/json') === false) {
        $data = array_merge($_GET ?: [], $_POST ?: []);
    }
    return $data;
}

function gen_token($len = 32) {
    return bin2hex(random_bytes($len / 2));
}

function gen_room_code() {
    // 4 位纯数字房间号 (0000-9999)
    $code = '';
    for ($i = 0; $i < ROOM_CODE_LEN; $i++) {
        $code .= random_int(0, 9);
    }
    return $code;
}

function check_owner($pdo, $code, $owner_token) {
    $stmt = $pdo->prepare('SELECT * FROM rooms WHERE code = ? LIMIT 1');
    $stmt->execute([$code]);
    $room = $stmt->fetch();
    if (!$room) fail('房间不存在', 404);
    if ($room['owner_token'] !== $owner_token) fail('仅房主可操作', 403);
    return $room;
}

function check_user($pdo, $code, $user_token) {
    $stmt = $pdo->prepare('SELECT * FROM rooms WHERE code = ? LIMIT 1');
    $stmt->execute([$code]);
    $room = $stmt->fetch();
    if (!$room) fail('房间不存在', 404);
    $stmt = $pdo->prepare('SELECT * FROM players WHERE room_id = ? AND user_token = ? LIMIT 1');
    $stmt->execute([$room['id'], $user_token]);
    $player = $stmt->fetch();
    if (!$player) fail('请先加入房间', 403);
    return ['room' => $room, 'player' => $player];
}

// 获取房间玩家列表（含在线状态判断，兼容老库无 last_seen_at 字段）
// 返回: [[id, nickname, avatar, is_owner, total_score, win_count, lose_count, is_online], ...]
function get_players_with_online($pdo, $room_id) {
    try {
        $stmt = $pdo->prepare('SELECT id, nickname, avatar, is_owner, total_score, win_count, lose_count, joined_at, last_seen_at FROM players WHERE room_id = ? ORDER BY id');
        $stmt->execute([$room_id]);
        $players = $stmt->fetchAll();
        $now = time();
        foreach ($players as &$p) {
            $seen = $p['last_seen_at'] ? strtotime($p['last_seen_at']) : 0;
            $p['is_online'] = ($now - $seen) <= 60 ? 1 : 0;
        }
        unset($p);
    } catch (Throwable $e) {
        // 老库无 last_seen_at 字段时回退，其他异常继续抛出
        $msg = $e->getMessage();
        if (stripos($msg, 'last_seen_at') === false && stripos($msg, 'Unknown column') === false) {
            throw $e;
        }
        error_log('[pjjz] get_players_with_online fallback: ' . $msg);
        $stmt = $pdo->prepare('SELECT id, nickname, avatar, is_owner, total_score, win_count, lose_count, joined_at FROM players WHERE room_id = ? ORDER BY id');
        $stmt->execute([$room_id]);
        $players = $stmt->fetchAll();
        foreach ($players as &$p) {
            $p['is_online'] = 1;
        }
        unset($p);
    }
    return $players;
}

// 自动解散过期房间(超过 1 小时无人活动且 status=1 的房间标记为关闭)
// 在 info/poll 等高频接口中附带执行，无需独立 cron
function auto_close_stale_rooms($pdo) {
    try {
        $pdo->prepare("UPDATE rooms SET status = 0, closed_at = NOW()
                        WHERE status = 1
                        AND id NOT IN (
                            SELECT DISTINCT room_id FROM players WHERE last_seen_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
                        )")
            ->execute();
    } catch (Throwable $e) {
        // 清理失败不影响主流程（老库可能无 last_seen_at 字段）
        error_log('[pjjz] auto_close_stale_rooms: ' . $e->getMessage());
    }
}

// ==================== 限流 ====================
// $ident: 标识(IP 或 user_token)
// $action: 操作名(create_room / join_room / transfer / message 等)
// $max: 窗口内最大次数
// $window: 窗口秒数(默认 60)
// 超过限制直接 fail(429), 未超过返回当前命中数
function check_rate_limit($pdo, $ident, $action, $max = 10, $window = 60) {
    $window_ts = intdiv(time(), $window) * $window;
    try {
        $pdo->prepare('INSERT INTO rate_limits (ident, action, window_ts, hits) VALUES (?,?,?,1)
                        ON DUPLICATE KEY UPDATE hits = hits + 1')
            ->execute([$ident, $action, $window_ts]);
        $stmt = $pdo->prepare('SELECT hits FROM rate_limits WHERE ident=? AND action=? AND window_ts=?');
        $stmt->execute([$ident, $action, $window_ts]);
        $hits = (int)$stmt->fetchColumn();
        if ($hits > $max) {
            fail('操作过于频繁，请稍后再试', 429);
        }
        // 约 1/50 概率触发清理，删除超过 1 小时的过期记录，防止表无限增长
        if (mt_rand(1, 50) === 1) {
            try {
                $clean_before = intdiv(time() - 3600, $window) * $window;
                $pdo->prepare('DELETE FROM rate_limits WHERE window_ts < ?')->execute([$clean_before]);
            } catch (Throwable $e) {
                // 清理失败不影响主流程
                error_log('[pjjz] rate_limits cleanup: ' . $e->getMessage());
            }
        }
        return $hits;
    } catch (Throwable $e) {
        // 表不存在时静默跳过(老部署可能需要先运行 install.php)
        if (stripos($e->getMessage(), 'rate_limits') !== false) return 0;
        throw $e;
    }
}

// 获取客户端 IP（兼容反向代理）
function client_ip() {
    $keys = ['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'REMOTE_ADDR'];
    foreach ($keys as $k) {
        $ip = $_SERVER[$k] ?? '';
        if ($ip) {
            $ip = trim(explode(',', $ip)[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
    }
    return '127.0.0.1';
}

// 落地一笔分数变动(写 rounds + round_details + 累加 players 分数/胜负)
// $deltas: [player_id => delta(份)]，仅处理非零项
// $external_tx: 调用方已开启事务时传 true，本函数不再 begin/commit
function apply_score_change($pdo, $room, $deltas, $note, $operator_id, $round_type = 'custom', $external_tx = false) {
    $deltas = array_filter($deltas, function($v){ return $v != 0; });
    if (empty($deltas)) return 0;
    if (!$external_tx) { $pdo->beginTransaction(); }
    try {
        // 悲观锁: 锁定房间行, 读取最新 current_round, 防止并发写导致局号重复
        $stmt = $pdo->prepare('SELECT current_round FROM rooms WHERE id = ? FOR UPDATE');
        $stmt->execute([$room['id']]);
        $new_no = (int)$stmt->fetchColumn() + 1;
        $pdo->prepare('UPDATE rooms SET current_round = ? WHERE id = ?')->execute([$new_no, $room['id']]);
        // 写入局记录
        $pdo->prepare('INSERT INTO rounds (room_id, round_no, round_type, total_delta, note, operator_id) VALUES (?,?,?,?,?,?)')
            ->execute([$room['id'], $new_no, $round_type, array_sum($deltas), $note, $operator_id]);
        $round_id = (int)$pdo->lastInsertId();
        foreach ($deltas as $pid => $delta) {
            $pdo->prepare('INSERT INTO round_details (round_id, player_id, delta) VALUES (?,?,?)')->execute([$round_id, $pid, $delta]);
            $pdo->prepare('UPDATE players SET total_score = total_score + ? WHERE id = ?')->execute([$delta, $pid]);
            if ($delta > 0) {
                $pdo->prepare('UPDATE players SET win_count = win_count + 1 WHERE id = ?')->execute([$pid]);
            } elseif ($delta < 0) {
                $pdo->prepare('UPDATE players SET lose_count = lose_count + 1 WHERE id = ?')->execute([$pid]);
            }
        }
        if (!$external_tx) { $pdo->commit(); }
    } catch (Throwable $e) {
        if (!$external_tx) { $pdo->rollBack(); }
        throw $e;
    }
    return $round_id;
}

// 处理 CORS 预检
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    $origin = defined('CORS_ORIGIN') && CORS_ORIGIN !== '' ? CORS_ORIGIN : '*';
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    http_response_code(204);
    exit;
}

// 生产环境关闭错误显示
if (defined('DEBUG_MODE') && !DEBUG_MODE) {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
}
