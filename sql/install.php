<?php
/**
 * 牌局记账 - Web 安装向导
 * 5 步: 欢迎 → 环境检测 → 填写配置 → 创建数据库 → 完成
 *
 * 访问: /sql/install.php
 *
 * ⚠️ 安全提醒: 部署完成后请务必删除此文件！
 */
require_once __DIR__ . '/../config.php';

// ===== 安装后防护: 如果数据库已配置且能正常连接, 阻止重复安装 =====
$already_installed = false;
if (DB_HOST !== '127.0.0.1' || DB_PASS !== '') {
    try {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
        $test_pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $test_pdo->query('SELECT 1 FROM rooms LIMIT 1');
        $already_installed = true;
    } catch (Exception $e) {
        // 数据库连接失败, 允许重新安装
    }
}
if ($already_installed) {
    http_response_code(403);
    die('<h2 style="text-align:center;margin-top:80px;font-family:sans-serif;">安装向导已锁定</h2>
         <p style="text-align:center;color:#999;">系统已安装完成。如需重新安装，请先删除 <code>sql/install.php</code> 文件。</p>');
}

$step = max(1, min(5, (int)($_GET['step'] ?? 1)));
$error = '';
$db_cfg = [
    'host' => $_POST['dbhost'] ?? '127.0.0.1',
    'port' => $_POST['dbport'] ?? '3306',
    'user' => $_POST['dbuser'] ?? 'root',
    'pass' => $_POST['dbpw']   ?? '',
    'name' => $_POST['dbname'] ?? 'mahjong_score',
    'prefix' => $_POST['dbtablepre'] ?? '',
];

$base = '../';

// ============ 处理 step=4 提交(建库建表) ============
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === 4) {
    try {
        // 1. 测连接(无库名)
        $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $db_cfg['host'], $db_cfg['port']);
        $pdo = new PDO($dsn, $db_cfg['user'], $db_cfg['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        // 2. 建库(IF NOT EXISTS)
        $dbn = preg_replace('/[^a-zA-Z0-9_]/', '', $db_cfg['name']);
        $prefix = preg_replace('/[^a-zA-Z0-9_]/', '', $db_cfg['prefix']);
        if ($dbn === '') throw new Exception('库名不合法');
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbn}` DEFAULT CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `{$dbn}`");

        // 3. 建表
        $sql = file_get_contents(__DIR__ . '/schema.sql');
        if (!$sql) throw new Exception('schema.sql 读取失败');
        $sql = str_replace('CREATE TABLE `', 'CREATE TABLE `' . $prefix, $sql);
        $pdo->exec($sql);

        // 3.5 迁移: 如果是老库(没有 last_seen_at), 加上
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM `{$prefix}players` LIKE 'last_seen_at'");
            if (!$stmt->fetch()) {
                $pdo->exec("ALTER TABLE `{$prefix}players`
                              ADD COLUMN `last_seen_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '最近活跃时间',
                              ADD KEY `idx_seen` (`room_id`, `last_seen_at`)");
            }
        } catch (Exception $e) {
            // 忽略: 如果是全新库, schema.sql 已经建好了
        }

        // 3.6 留言板表: 兼容已有部署,没有则创建
        try {
            $stmt = $pdo->query("SHOW TABLES LIKE '{$prefix}messages'");
            if (!$stmt->fetch()) {
                $pdo->exec("CREATE TABLE `{$prefix}messages` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `nickname` VARCHAR(32) NOT NULL,
                    `content` TEXT NOT NULL,
                    `user_token` VARCHAR(64) NOT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    KEY `idx_time` (`created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
        } catch (Exception $e) {
            // 忽略
        }

        // 3.7 访问统计表
        try {
            $stmt = $pdo->query("SHOW TABLES LIKE '{$prefix}site_visitors'");
            if ($stmt->fetch()) {
                // 兼容旧表(之前有 IP 唯一键)
                try { $pdo->exec("ALTER TABLE `{$prefix}site_visitors` DROP INDEX `uk_ip`"); } catch (Exception $e) {}
                try { $pdo->exec("ALTER TABLE `{$prefix}site_visitors` MODIFY `ip` VARCHAR(45) DEFAULT ''"); } catch (Exception $e) {}
            } else {
                $pdo->exec("CREATE TABLE `{$prefix}site_visitors` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `ip` VARCHAR(45) DEFAULT '',
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
        } catch (Exception $e) {
            // 忽略
        }

        // 3.8 限流表（防刷）
        try {
            $stmt = $pdo->query("SHOW TABLES LIKE '{$prefix}rate_limits'");
            if (!$stmt->fetch()) {
                $pdo->exec("CREATE TABLE `{$prefix}rate_limits` (
                    `ident`     VARCHAR(64) NOT NULL,
                    `action`    VARCHAR(32) NOT NULL,
                    `window_ts` INT UNSIGNED NOT NULL,
                    `hits`      INT UNSIGNED NOT NULL DEFAULT 1,
                    PRIMARY KEY (`ident`, `action`, `window_ts`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
        } catch (Exception $e) {
            // 忽略
        }

        // 4. 写 config.php
        $config_path = __DIR__ . '/../config.php';
        $config = file_get_contents($config_path);
        $config = preg_replace("/define\('DB_HOST'.*?\);/", "define('DB_HOST', '" . addslashes($db_cfg['host']) . "');", $config);
        $config = preg_replace("/define\('DB_PORT'.*?\);/", "define('DB_PORT', '" . addslashes($db_cfg['port']) . "');", $config);
        $config = preg_replace("/define\('DB_NAME'.*?\);/", "define('DB_NAME', '" . addslashes($dbn) . "');", $config);
        $config = preg_replace("/define\('DB_USER'.*?\);/", "define('DB_USER', '" . addslashes($db_cfg['user']) . "');", $config);
        $config = preg_replace("/define\('DB_PASS'.*?\);/", "define('DB_PASS', '" . addslashes($db_cfg['pass']) . "');", $config);
        if (!is_writable($config_path)) throw new Exception('config.php 不可写,请检查文件权限');
        file_put_contents($config_path, $config);

        // 5. 跳到 step 5
        header('Location: ?step=5');
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
        $step = 3; // 回到配置页显示错误
    }
}

// ============ 渲染 HTML ============
?>
<!DOCTYPE html>
<html lang="zh-cn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <title>牌局记账 - 安装向导</title>
    <link rel="stylesheet" href="install.css">
</head>
<body>
    <div class="container">
        <div class="logo">
            <h1>🀄</h1>
            <h2>牌局记账 · 安装向导</h2>
        </div>
    </div>

    <div class="container">
        <ul class="progressbar">
            <li class="<?= $step >= 1 ? 'active' : '' ?>" style="width:20%"><span class="dot">1</span><span class="label">欢迎</span></li>
            <li class="<?= $step >= 2 ? 'active' : '' ?>" style="width:20%"><span class="dot">2</span><span class="label">环境检测</span></li>
            <li class="<?= $step >= 3 ? 'active' : '' ?>" style="width:20%"><span class="dot">3</span><span class="label">数据库配置</span></li>
            <li class="<?= $step >= 4 ? 'active' : '' ?>" style="width:20%"><span class="dot">4</span><span class="label">创建数据库</span></li>
            <li class="<?= $step >= 5 ? 'active' : '' ?>" style="width:20%"><span class="dot">5</span><span class="label">完成</span></li>
        </ul>
    </div>

    <div class="container">
        <?php if ($step === 1): ?>
            <!-- ============ STEP 1: 欢迎 ============ -->
            <div class="welcome">
                <h3>欢迎使用牌局记账</h3>
                <p>本程序将引导您完成数据库配置。整个过程只需 1-2 分钟。</p>
                <ul class="feature-list">
                    <li>📋 <strong>简单易用</strong> - 适配斗地主、牛牛等多种纸牌玩法，实时转账记分</li>
                    <li>👥 <strong>多人共享</strong> - 4 位房间号,牌友输入即入</li>
                    <li>🧮 <strong>服务端算分</strong> - 规则统一管理,自动算账防出错</li>
                    <li>📊 <strong>战绩排行 + 结算清单</strong> - 散场自动算清谁给谁多少</li>
                </ul>
                <p class="muted">本向导会自动创建数据库与表结构,并写入 config.php。请确保:</p>
                <ul class="check-list">
                    <li>✓ PHP 7.0+ 已安装,pdo_mysql 扩展已启用</li>
                    <li>✓ MySQL 服务已启动,知道主机/端口/账号/密码</li>
                    <li>✓ <code>config.php</code> 文件可写 (权限 644 或更高)</li>
                </ul>
                <p class="button">
                    <button type="button" class="button-prev" onclick="location.href='<?= $base ?>index.html'" style="opacity:.5">先逛逛</button>
                    <button type="button" class="button-next" onclick="location.href='?step=2'">下一步: 环境检测</button>
                </p>
            </div>

        <?php elseif ($step === 2): ?>
            <!-- ============ STEP 2: 环境检测 ============ -->
            <div class="check">
                <h3>环境检测</h3>
                <?php
                $checks = [];
                $checks[] = ['PHP 版本 ≥ 7.0', version_compare(PHP_VERSION, '7.0', '>='), PHP_VERSION];
                $checks[] = ['PDO 扩展', extension_loaded('pdo'), phpversion('pdo') ?: '未安装'];
                $checks[] = ['PDO MySQL 驱动', extension_loaded('pdo_mysql'), 'pdo_mysql ' . (extension_loaded('pdo_mysql') ? '已启用' : '未启用')];
                $checks[] = ['JSON 扩展', extension_loaded('json'), 'json'];
                $checks[] = ['config.php 可写', is_writable(__DIR__ . '/../config.php'), is_writable(__DIR__ . '/../config.php') ? '可写' : '不可写'];
                $checks[] = ['schema.sql 可读', is_readable(__DIR__ . '/schema.sql'), '存在'];

                $all_pass = true;
                foreach ($checks as $c) {
                    if (!$c[1]) $all_pass = false;
                    echo '<div class="check-item ' . ($c[1] ? 'ok' : 'err') . '">';
                    echo '<span class="icon">' . ($c[1] ? '✓' : '✗') . '</span>';
                    echo '<span class="name">' . htmlspecialchars($c[0]) . '</span>';
                    echo '<span class="value">' . htmlspecialchars($c[2]) . '</span>';
                    echo '</div>';
                }
                ?>
                <?php if ($all_pass): ?>
                    <div class="alert alert-success">✅ 所有检测通过,可以继续</div>
                <?php else: ?>
                    <div class="alert alert-danger">❌ 有项目未通过,请先解决再继续</div>
                <?php endif; ?>

                <p class="button">
                    <button type="button" class="button-prev" onclick="location.href='?step=1'">上一步</button>
                    <?php if ($all_pass): ?>
                        <button type="button" class="button-next" onclick="location.href='?step=3'">下一步: 数据库配置</button>
                    <?php else: ?>
                        <button type="button" class="button-prev" onclick="location.reload()">重新检测</button>
                    <?php endif; ?>
                </p>
            </div>

        <?php elseif ($step === 3): ?>
            <!-- ============ STEP 3: 数据库配置 ============ -->
            <div class="setup">
                <h3>数据库配置</h3>
                <?php if ($error): ?>
                    <div class="alert alert-danger">
                        <strong>连接失败:</strong> <?= htmlspecialchars($error) ?>
                        <div class="hint">请检查:
                            <ol>
                                <li>主机/端口是否正确(宝塔默认 127.0.0.1:3306)</li>
                                <li>用户名/密码是否正确(<strong>宝塔的 root 默认有密码,不是空</strong>)</li>
                                <li>用户是否有 CREATE DATABASE 权限</li>
                            </ol>
                        </div>
                    </div>
                <?php else: ?>
                    <p class="muted">填写你的 MySQL 连接信息。本向导会尝试自动创建库 <code><?= htmlspecialchars($db_cfg['name']) ?></code>,如已存在则直接使用。</p>
                <?php endif; ?>

                <form method="post" action="?step=4" id="form-db">
                    <div class="form-grid">
                        <div class="form-group">
                            <label>数据库主机</label>
                            <input class="form-control" type="text" name="dbhost" value="<?= htmlspecialchars($db_cfg['host']) ?>" placeholder="127.0.0.1" required>
                        </div>
                        <div class="form-group">
                            <label>数据库端口</label>
                            <input class="form-control" type="number" name="dbport" value="<?= htmlspecialchars($db_cfg['port']) ?>" placeholder="3306" required>
                        </div>
                        <div class="form-group">
                            <label>数据库用户</label>
                            <input class="form-control" type="text" name="dbuser" value="<?= htmlspecialchars($db_cfg['user']) ?>" placeholder="root" required>
                        </div>
                        <div class="form-group">
                            <label>数据库密码</label>
                            <input class="form-control" type="password" name="dbpw" value="<?= htmlspecialchars($db_cfg['pass']) ?>" placeholder="宝塔的 root 密码(不是空)">
                        </div>
                        <div class="form-group">
                            <label>数据库名称</label>
                            <input class="form-control" type="text" name="dbname" value="<?= htmlspecialchars($db_cfg['name']) ?>" placeholder="mahjong_score" required>
                        </div>
                        <div class="form-group">
                            <label>表前缀 (可选)</label>
                            <input class="form-control" type="text" name="dbtablepre" value="<?= htmlspecialchars($db_cfg['prefix']) ?>" placeholder="留空">
                        </div>
                    </div>

                    <p class="button">
                        <button type="button" class="button-prev" onclick="location.href='?step=2'">上一步</button>
                        <button type="submit" class="button-next" id="btn-submit">开始安装</button>
                    </p>
                </form>
            </div>

        <?php elseif ($step === 4): ?>
            <!-- ============ STEP 4: 创建中(应该不会到这里,会自动跳 step 5) ============ -->
            <div class="creating">
                <h3>正在创建数据库…</h3>
                <p>如果没有自动跳转,<a href="?step=5">点这里</a>。</p>
            </div>

        <?php elseif ($step === 5): ?>
            <!-- ============ STEP 5: 完成 ============ -->
            <div class="finish">
                <h3 style="color:#0e7a4d">🎉 安装成功!</h3>
                <p>数据库已建好,配置已写入 <code>config.php</code>。</p>

                <div class="alert alert-warning">
                    <strong>⚠️ 重要: 请删除安装文件防止被反复触发</strong>
                    <pre>sql/install.php</pre>
                    <p>可用 FTP/宝塔文件管理直接删除,或 SSH 执行:</p>
                    <pre>rm sql/install.php</pre>
                </div>

                <p class="button">
                    <a class="button-next" href="<?= $base ?>index.html" style="text-decoration:none;display:inline-block;line-height:1.4">🏠 打开首页开始使用</a>
                </p>

                <details class="next-steps">
                    <summary>后续使用说明</summary>
                    <ol>
                        <li>打开首页,点"创建房间",填写昵称开房,获得 4 位房间号</li>
                        <li>把房间码发给牌友,对方在"加入房间"输入码即可</li>
                        <li>在房间内点击其他玩家头像即可转账记分</li>
                    </ol>
                </details>
            </div>
        <?php endif; ?>
    </div>

    <div class="container">
        <div class="copyright">
            Copyright &copy; <?= date('Y') ?> 牌局记账 · Powered by PHP + MySQL
        </div>
    </div>

    <script>
        // 防止重复提交
        document.getElementById('form-db')?.addEventListener('submit', function() {
            var btn = document.getElementById('btn-submit');
            if (btn) {
                btn.disabled = true;
                btn.textContent = '正在安装…';
            }
        });
    </script>
</body>
</html>
