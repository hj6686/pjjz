# 牌局记账 (PJJZ)

一个轻量的亲友棋牌**实时记分 / 转账算账**系统：开一个 4 位房间号，牌友输入房间号即可加入，输赢实时记账，散场自动结算谁该给谁多少钱。适配斗地主、牛牛等多种纸牌玩法。

技术栈：**PHP (无框架) + MySQL + 原生 JS**，无需构建，上传即可运行。

## 功能特性

- **房间制**：4 位数字房间号，创建 / 加入 / 断线重连，支持关闭、重开、清空分数、踢人
- **实时记分**：服务端算分、事务落库，分数变动自动累计到玩家战绩
- **转账记账**：点对点转账（收款人确认后生效）+ 群转账（一人给多人），支持取消
- **战绩统计**：个人战绩、房间排行、散场结算清单、记录导出
- **留言板**：房间外的公共留言，支持删除自己的留言
- **在线状态**：基于心跳的在线判断，长时间无人活跃的房间自动关闭
- **防刷限流**：按 IP / 用户 token 对接口做频次限制
- **安装向导**：5 步 Web 安装，自动建库建表并写入配置

## 环境要求

| 项目 | 要求 |
|------|------|
| PHP | >= 7.0，启用 `pdo`、`pdo_mysql`、`json` 扩展 |
| 数据库 | MySQL 5.7+ 或 MariaDB 10.2+（utf8mb4） |
| Web 服务器 | Nginx / Apache 均可，需支持 PHP |

## 快速部署

### 方式一：安装向导（推荐）

1. 把整个项目上传到网站根目录（如 `/www/wwwroot/你的域名/pjjz/`）
2. 浏览器访问 `https://你的域名/pjjz/sql/install.php`
3. 按向导填写 MySQL 连接信息（主机 / 端口 / 账号 / 密码 / 库名），点击「开始安装」
4. 向导会自动建库、建表，并把数据库配置写入 `config.php`
5. **安装完成后请立即删除 `sql/install.php`**，防止被反复触发
6. 打开首页 → 创建房间 → 把房间码发给牌友 → 开打

宝塔面板的详细步骤见 [`sql/宝塔部署.md`](sql/宝塔部署.md)。

### 方式二：手动导入

1. 在 MySQL 中创建数据库（如 `mahjong_score`，字符集 `utf8mb4`）
2. 导入 `sql/schema.sql`
3. 复制并修改 `config.php` 中的数据库配置：

```php
define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'mahjong_score');
define('DB_USER', 'your_user');
define('DB_PASS', 'your_password');
```

4. 删除 `sql/install.php`（或确保 `config.php` 已配置后向导会自动锁定）

## 配置说明（config.php）

| 常量 | 默认值 | 说明 |
|------|--------|------|
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `3306` | 数据库地址与端口 |
| `DB_NAME` | `mahjong_score` | 数据库名 |
| `DB_USER` / `DB_PASS` | `root` / 空 | 数据库账号密码，**部署前务必修改** |
| `SITE_NAME` | `牌局记账` | 站点名称 |
| `ROOM_CODE_LEN` | `4` | 房间号位数 |
| `BASE_AMOUNT` | `1` | 每份分数对应的人民币金额（元） |
| `DEBUG_MODE` | `false` | 调试模式，生产环境保持 `false` |
| `CORS_ORIGIN` | 空 | 允许跨域的来源，空白表示任意；生产环境建议填具体域名 |

## 目录结构

```
.
├── index.html            # 单页前端（模板 + 样式 + 脚本）
├── config.php            # 数据库与全局配置
├── assets/
│   ├── css/style.css     # 页面样式
│   └── js/
│       ├── app.js        # 页面逻辑与交互
│       └── lib/          # api.js 请求封装 / state.js 状态 / poll.js 轮询 / core.js 公共工具
├── api/
│   ├── common.php        # 公共函数：JSON 输出、Token、限流、记分事务
│   ├── db.php            # PDO 连接
│   ├── config.php        # 公开配置接口
│   ├── room.php          # 房间：create/join/reconnect/heartbeat/info/poll/close/reopen/reset_score/kick
│   ├── round.php         # 局记录：list/detail/delete
│   ├── transfer.php      # 转账：create/batch/cancel
│   ├── stats.php         # 统计：overview/player/leaderboard/settle/export
│   ├── message.php       # 留言板：list/create/delete
│   ├── visitor.php       # 访问计数
│   └── health.php        # 健康检查
└── sql/
    ├── install.php       # Web 安装向导（安装后请删除）
    ├── install.css       # 安装向导样式
    ├── schema.sql        # 数据库结构
    ├── migrate_*.sql     # 增量迁移脚本
    └── 宝塔部署.md        # 宝塔面板部署说明
```

## 安全提示

- 生产环境请使用**非 root 的专用数据库账号**并设置强密码
- 安装完成后**删除 `sql/install.php`**
- 保持 `DEBUG_MODE = false`，生产环境将 `CORS_ORIGIN` 设为具体域名
- 建议开启 HTTPS
- 身份凭证（`user_token` / `owner_token`）保存在浏览器本地，请勿在公共设备上使用

## 开源协议

[MIT](LICENSE)
