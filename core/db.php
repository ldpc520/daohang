<?php
// 数据库层：PDO + SQLite 3，首次访问自动建表并写入示例数据

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $config = require dirname(__DIR__) . '/config.php';
    $dir = dirname($config['db_path']);
    if (!is_dir($dir)) mkdir($dir, 0775, true);

    $pdo = new PDO('sqlite:' . $config['db_path']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');

    init_schema($pdo, $config);
    return $pdo;
}

function init_schema(PDO $pdo, array $config): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS categories (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        icon TEXT DEFAULT '',
        sort INTEGER DEFAULT 0,
        created_at TEXT DEFAULT (datetime('now','localtime'))
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS links (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
        name TEXT NOT NULL,
        url TEXT NOT NULL,
        url_backup TEXT DEFAULT '',
        icon TEXT DEFAULT '',
        color TEXT DEFAULT '#ffffff',
        description TEXT DEFAULT '',
        tag TEXT DEFAULT '',
        is_private INTEGER DEFAULT 0,
        sort INTEGER DEFAULT 0,
        clicks INTEGER DEFAULT 0,
        created_at TEXT DEFAULT (datetime('now','localtime'))
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin (
        id INTEGER PRIMARY KEY CHECK (id = 1),
        username TEXT NOT NULL,
        password_hash TEXT NOT NULL
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        ip TEXT PRIMARY KEY,
        fails INTEGER DEFAULT 0,
        locked_until INTEGER DEFAULT 0,
        last_at INTEGER DEFAULT 0
    )");
    $cols = array_column($pdo->query('PRAGMA table_info(links)')->fetchAll(), 'name');
    if (!in_array('status', $cols)) $pdo->exec("ALTER TABLE links ADD COLUMN status INTEGER DEFAULT 1");
    if (!in_array('checked_at', $cols)) $pdo->exec("ALTER TABLE links ADD COLUMN checked_at TEXT DEFAULT ''");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        key TEXT PRIMARY KEY,
        value TEXT DEFAULT ''
    )");
    // 已有数据库补分类图标
    $iconMap = [
        '搜索引擎' => '🔍', '社交资讯' => '👥', '视频音乐' => '▶️', '开发技术' => '</>',
        '云服务·建站' => '☁️', '办公效率' => '💼', '学习阅读' => '📖',
        '购物生活' => '🛍️', '实用工具' => '🛠️',
    ];
    $upd = $pdo->prepare("UPDATE categories SET icon = ? WHERE name = ? AND (icon = '' OR icon IS NULL)");
    foreach ($iconMap as $n => $ic) $upd->execute([$ic, $n]);

    $count = (int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();
    if ($count > 0) return;

    // 管理员
    $stmt = $pdo->prepare('INSERT INTO admin (id, username, password_hash) VALUES (1, ?, ?)');
    $stmt->execute([$config['admin_user'], password_hash($config['admin_pass'], PASSWORD_DEFAULT)]);

    // 示例分类与站点（图标地址留空时前台自动用名称首字）
    $seed = [
        '搜索引擎' => [
            ['百度', 'https://www.baidu.com', 'https://www.baidu.com/favicon.ico', '#306eff', '中文搜索', '热门'],
            ['必应', 'https://www.bing.com', 'https://www.bing.com/favicon.ico', '#0c8484', '微软搜索', ''],
            ['搜狗', 'https://www.sogou.com', '', '#fd6853', '搜狗搜索', ''],
        ],
        '社交资讯' => [
            ['哔哩哔哩', 'https://www.bilibili.com', 'https://www.bilibili.com/favicon.ico', '#fb7299', '弹幕视频站', '热门'],
            ['知乎', 'https://www.zhihu.com', '', '#0066ff', '问答社区', ''],
            ['微博', 'https://weibo.com', '', '#e6162d', '社交媒体', ''],
            ['今日头条', 'https://www.toutiao.com', '', '#f04142', '新闻资讯', ''],
        ],
        '视频音乐' => [
            ['爱奇艺', 'https://www.iqiyi.com', '', '#00be06', '在线视频', ''],
            ['腾讯视频', 'https://v.qq.com', '', '#ff6022', '在线视频', ''],
            ['网易云音乐', 'https://music.163.com', '', '#c20c0c', '音乐平台', ''],
        ],
        '开发技术' => [
            ['GitHub', 'https://github.com', 'https://github.com/favicon.ico', '#24292f', '代码托管', '推荐'],
            ['Gitee', 'https://gitee.com', '', '#c71d23', '国内代码托管', ''],
            ['菜鸟教程', 'https://www.runoob.com', '', '#009688', '编程教程', ''],
            ['CSDN', 'https://www.csdn.net', '', '#fc5531', '技术社区', ''],
        ],
        '云服务·建站' => [
            ['宝塔面板', 'https://www.bt.cn', 'https://www.bt.cn/favicon.ico', '#20a53a', '服务器运维面板', '推荐'],
            ['阿里云', 'https://www.aliyun.com', '', '#ff6a00', '云服务器', ''],
            ['腾讯云', 'https://cloud.tencent.com', '', '#0052d9', '云服务器', ''],
            ['Cloudflare', 'https://www.cloudflare.com', '', '#f38020', 'CDN 与 DNS', ''],
        ],
        '办公效率' => [
            ['腾讯文档', 'https://docs.qq.com', '', '#1e6fff', '在线文档', ''],
            ['石墨文档', 'https://shimo.im', '', '#41464b', '在线文档', ''],
            ['百度网盘', 'https://pan.baidu.com', '', '#06a7ff', '云存储', ''],
        ],
        '学习阅读' => [
            ['中国大学MOOC', 'https://www.icourse163.org', '', '#00b38a', '在线课程', ''],
            ['微信读书', 'https://weread.qq.com', '', '#1b88ee', '电子书阅读', ''],
        ],
        '购物生活' => [
            ['淘宝', 'https://www.taobao.com', '', '#ff5000', '网上购物', '热门'],
            ['京东', 'https://www.jd.com', '', '#e1251b', '网上购物', ''],
            ['美团', 'https://www.meituan.com', '', '#ffc300', '外卖团购', ''],
        ],
        '实用工具' => [
            ['百度地图', 'https://map.baidu.com', 'https://www.baidu.com/favicon.ico', '#3385ff', '地图导航', ''],
            ['12306', 'https://www.12306.cn', '', '#2a6ebb', '火车票预订', ''],
            ['中国天气网', 'https://www.weather.com.cn', '', '#1f7ac0', '天气预报', ''],
        ],
    ];

    $catStmt = $pdo->prepare('INSERT INTO categories (name, icon, sort) VALUES (?, ?, ?)');
    $linkStmt = $pdo->prepare(
        'INSERT INTO links (category_id, name, url, icon, color, description, tag, sort)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $ci = 0;
    foreach ($seed as $catName => $links) {
        $catStmt->execute([$catName, $iconMap[$catName] ?? '📌', $ci++]);
        $catId = (int)$pdo->lastInsertId();
        foreach ($links as $i => $l) {
            $linkStmt->execute([$catId, $l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $i]);
        }
    }
}
