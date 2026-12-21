<?php
/**
 * 留言板 API
 * 整合到主应用 SPA 中
 */
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/db.php';

try {
    $pdo   = db();
    $input = input();
    $action = $_GET['action'] ?? 'list';

    switch ($action) {
        // ----- 留言列表 -----
        case 'list':
            check_rate_limit($pdo, client_ip(), 'msg_list', 30, 60);
            $page = max(1, intval($input['page'] ?? 1));
            $size = min(50, max(1, intval($input['size'] ?? 30)));
            $offset = ($page - 1) * $size;
            $stmt = $pdo->prepare('SELECT id, nickname, content, user_token, created_at FROM messages ORDER BY created_at DESC LIMIT ? OFFSET ?');
            $stmt->execute([$size, $offset]);
            $list = $stmt->fetchAll();
            // 总数
            $total = $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn();
            // 返回时不暴露完整 user_token（只返回前8位做身份标识）
            foreach ($list as &$row) {
                $row['token_prefix'] = substr($row['user_token'], 0, 8);
                unset($row['user_token']);
            }
            ok(['list' => $list, 'total' => intval($total), 'page' => $page, 'size' => $size]);
            break;

        // ----- 发表留言 -----
        case 'create':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('仅支持POST');
            check_rate_limit($pdo, client_ip(), 'msg_create', 3, 60);
            $nickname = trim($input['nickname'] ?? '');
            $content  = trim($input['content'] ?? '');
            $user_token = trim($input['user_token'] ?? '');

            if (empty($nickname)) fail('昵称不能为空');
            if (mb_strlen($nickname, 'UTF-8') < 2) fail('昵称至少2个字符');
            if (mb_strlen($nickname, 'UTF-8') > 20) fail('昵称最多20个字符');
            if (empty($content)) fail('留言内容不能为空');
            if (mb_strlen($content, 'UTF-8') < 3) fail('留言内容至少3个字符');
            if (mb_strlen($content, 'UTF-8') > 500) fail('留言内容最多500个字符');
            if (empty($user_token) || strlen($user_token) !== 32) fail('身份验证失败');

            // 安全检查：去掉 HTML 标签，但不做 htmlspecialchars（前端用 textNode 渲染，天然防 XSS）
            $nickname = strip_tags($nickname);
            $content  = strip_tags($content);

            $stmt = $pdo->prepare('INSERT INTO messages (nickname, content, user_token, created_at) VALUES (?, ?, ?, NOW())');
            $stmt->execute([$nickname, $content, $user_token]);
            ok(['id' => intval($pdo->lastInsertId())]);
            break;

        // ----- 删除留言（仅自己可删）-----
        case 'delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('仅支持POST');
            check_rate_limit($pdo, client_ip(), 'msg_delete', 10, 60);
            $msg_id    = intval($input['msg_id'] ?? 0);
            $user_token = trim($input['user_token'] ?? '');

            if ($msg_id <= 0) fail('无效的留言ID');
            if (empty($user_token)) fail('身份验证失败');

            $stmt = $pdo->prepare('SELECT * FROM messages WHERE id = ? LIMIT 1');
            $stmt->execute([$msg_id]);
            $msg = $stmt->fetch();
            if (!$msg) fail('留言不存在或已删除');

            // 验证身份：user_token 必须完全匹配
            if (!hash_equals($msg['user_token'], $user_token)) fail('只能删除自己发表的留言', 403);

            $pdo->prepare('DELETE FROM messages WHERE id = ?')->execute([$msg_id]);
            ok(['deleted' => $msg_id]);
            break;

        default:
            fail('未知操作', 400);
    }
} catch (PDOException $e) {
    $msg = $e->getMessage();
    error_log('[pjjz] message DB Error: ' . $msg);
    if (stripos($msg, "doesn't exist") !== false || stripos($msg, 'Base table') !== false) {
        fail('留言板数据表未创建，请重新运行 sql/install.php 完成升级安装', 500);
    }
    fail('服务器繁忙，请稍后重试', 500);
} catch (Throwable $e) {
    error_log('[pjjz] message Error: ' . $e->getMessage());
    fail('服务器繁忙，请稍后重试', 500);
}