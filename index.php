<?php
/**
 * 网站导航 · PHP + SQLite 3
 * 参考 OneNav 的思路：一处部署、分类管理、后台增删改、前台搜索。
 * 入口：index.php（前台） index.php?c=login（登录） index.php?c=admin（后台）
 */
session_start();
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
require __DIR__ . '/core/db.php';
require __DIR__ . '/core/functions.php';
require __DIR__ . '/core/backup.php';
require __DIR__ . '/core/license.php';

$pdo = db();
$cfg = config();
foreach (get_settings($pdo) as $k => $v) {
    if ($v !== '') $cfg[$k] = $v;
}
function theme_palettes(): array
{
    // 主色 / 辅色为用户提供的原始色值；其余为同色系派生色，保证文字与侧栏可读。
    return [
        'rose'      => ['蔷薇', '湛蓝', '#ED765F', '#1F3D55', '#C8503C', '#1F3D55', '#F6F1EE', '#FBE9E4', '#E8D8D2'],
        'luodian'   => ['螺甸紫', '芡实白', '#737699', '#E2E2E4', '#5B5E7D', '#454866', '#ECECF0', '#E2E2E4', '#D2D3DC'],
        'wasong'    => ['瓦松绿', '凝脂', '#6C8C74', '#F1E7CC', '#4F7058', '#40584A', '#F1E7CC', '#E7EFE4', '#D8DCC8'],
        'coral'     => ['珊瑚红', '奶霜白', '#E8877D', '#F6E0C8', '#C75F54', '#6B443F', '#F8E9D8', '#FBE3DC', '#ECD2C2'],
        'qiubo'     => ['秋波', '浅米', '#68AEC6', '#F9F9DD', '#3F7F99', '#315E6E', '#F4F6DF', '#E2F0F4', '#D4E2D8'],
        'mihuang'   => ['蜜黄', '月魄', '#FBD159', '#B2B6B5', '#8A6D00', '#5F6663', '#F1F0E4', '#FFF0B8', '#DDD8BE'],
        'lotus'     => ['荷叶绿', '珍珠灰', '#8CB782', '#F2EFE7', '#527F4B', '#405A3D', '#F2EFE7', '#E6EFE0', '#D5DFCA'],
        'turquoise' => ['松石', '素灰色', '#6CA9AE', '#576570', '#3F7D83', '#576570', '#E9EEEE', '#DDEBEC', '#CBD8D8'],
    ];
}

function theme_palette_data(array $cfg): ?array
{
    $key = (string)($cfg['theme_palette'] ?? 'default');
    return theme_palettes()[$key] ?? null;
}

function theme_html_attr(array $cfg): string
{
    $key = (string)($cfg['theme_palette'] ?? 'default');
    return isset(theme_palettes()[$key]) ? ' data-palette="' . e($key) . '"' : '';
}

function theme_style(array $cfg): string
{
    $sidebarFont = max(12, min(18, (int)($cfg['sidebar_font'] ?? 12)));
    $palette = theme_palette_data($cfg);
    if (!$palette) {
        return '<style>:root{--green:' . e($cfg['theme_color']) . ';--sidebar-font:' . $sidebarFont . 'px}</style>';
    }
    return '<style>:root{--green:' . $palette[4]
        . ';--accent-text:' . $palette[4]
        . ';--palette-main:' . $palette[2]
        . ';--palette-aux:' . $palette[3]
        . ';--palette-sidebar:' . $palette[5]
        . ';--palette-bg:' . $palette[6]
        . ';--palette-soft:' . $palette[7]
        . ';--palette-line:' . $palette[8]
        . ';--sidebar-font:' . $sidebarFont . 'px}</style>';
}

$cfg['theme_color'] = preg_match('/^#[0-9a-fA-F]{6}$/', $cfg['theme_color'] ?? '')
    ? $cfg['theme_color'] : '#20a53a';
$cfg['theme_palette'] = isset(theme_palettes()[$cfg['theme_palette'] ?? ''])
    ? $cfg['theme_palette'] : 'default';
$c = $_GET['c'] ?? 'home';

/* ---------------- 定时备份触发（宝塔计划任务访问，密钥校验） ---------------- */
if ($c === 'backup_cron') {
    header('Content-Type: text/plain; charset=utf-8');
    $bk = bk_settings($pdo);
    $token = (string)($_GET['token'] ?? '');
    if (($bk['bk_token'] ?? '') === '' || !hash_equals($bk['bk_token'], $token)) {
        http_response_code(403);
        exit('forbidden');
    }
    if (($bk['bk_enabled'] ?? '0') !== '1') exit('backup disabled');
    if (!license_ok()) exit('license required');
    list($ok, $msg) = bk_run($pdo, $cfg, 'cron', $bk);
    echo ($ok ? 'ok: ' : 'fail: ') . $msg;
    exit;
}
// 伪定时：前台/后台 GET 访问时，响应后检查是否到期
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && in_array($c, ['home', 'admin'], true)) {
    if (license_ok()) bk_maybe_run($pdo, $cfg);
}

/* ---------------- API（JSON） ---------------- */
if ($c === 'api') {
    header('Content-Type: application/json; charset=utf-8');
    $where = is_admin() ? '' : 'WHERE l.is_private = 0';
    $rows = $pdo->query(
        "SELECT l.*, cat.name AS category_name FROM links l
         JOIN categories cat ON cat.id = l.category_id $where
         ORDER BY cat.sort, l.sort, l.id"
    )->fetchAll();
    echo json_encode(['code' => 0, 'data' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------------- 点击计数后跳转 ---------------- */
if ($c === 'go') {
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT url, is_private FROM links WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row || ($row['is_private'] && !is_admin())) {
        http_response_code(404);
        exit('链接不存在');
    }
    $pdo->prepare('UPDATE links SET clicks = clicks + 1 WHERE id = ?')->execute([$id]);
    header('Location: ' . $row['url']);
    exit;
}

/* ---------------- 登录 / 退出 ---------------- */
if ($c === 'login') {
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $att = $pdo->prepare('SELECT * FROM login_attempts WHERE ip = ?');
        $att->execute([$ip]);
        $att = $att->fetch();
        if ($att && (int)$att['locked_until'] > time()) {
            $error = '登录失败次数过多，请 ' . ceil(((int)$att['locked_until'] - time()) / 60) . ' 分钟后再试';
            render_login($cfg, $error);
            exit;
        }
        $admin = $pdo->query('SELECT * FROM admin WHERE id = 1')->fetch();
        if ($admin
            && hash_equals($admin['username'], $_POST['username'] ?? '')
            && password_verify($_POST['password'] ?? '', $admin['password_hash'])) {
            $pdo->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
            session_regenerate_id(true);
            $_SESSION['admin'] = $admin['username'];
            header('Location: index.php?c=admin');
            exit;
        }
        $fails = ($att && time() - (int)$att['last_at'] < 600) ? (int)$att['fails'] + 1 : 1;
        $locked = $fails >= 5 ? time() + 600 : 0;
        $pdo->prepare('INSERT INTO login_attempts (ip, fails, locked_until, last_at) VALUES (?, ?, ?, ?)
                       ON CONFLICT(ip) DO UPDATE SET fails = excluded.fails,
                       locked_until = excluded.locked_until, last_at = excluded.last_at')
            ->execute([$ip, $fails, $locked, time()]);
        $error = $locked ? '登录失败次数过多，已锁定 10 分钟' : '用户名或密码不正确';
    }
    render_login($cfg, $error);
    exit;
}

if ($c === 'logout') {
    session_destroy();
    header('Location: index.php');
    exit;
}

/* ---------------- 自动获取网站名称与图标（后台） ---------------- */
if ($c === 'fetch') {
    require_admin();
    header('Content-Type: application/json; charset=utf-8');
    $url = trim($_GET['url'] ?? '');
    if (!preg_match('#^https?://#i', $url)) $url = 'https://' . $url;
    $result = fetch_site_info($url);
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------------- 数据备份下载（后台） ---------------- */
if ($c === 'backup') {
    require_admin();
    $type = $_GET['type'] ?? 'db';
    if ($type === 'json') {
        $data = [
            'exported_at' => date('Y-m-d H:i:s'),
            'categories' => $pdo->query('SELECT * FROM categories ORDER BY sort, id')->fetchAll(),
            'links' => $pdo->query('SELECT * FROM links ORDER BY category_id, sort, id')->fetchAll(),
        ];
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="nav-backup-' . date('Ymd-His') . '.json"');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }
    // 下载 SQLite 数据库文件
    $dbFile = $cfg['db_path'];
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="nav-backup-' . date('Ymd-His') . '.db"');
    header('Content-Length: ' . filesize($dbFile));
    readfile($dbFile);
    exit;
}


/* ---------------- 图标代理：绕过防盗链，空白图标修复 ---------------- */
if ($c === 'icon') {
    $url = $_GET['url'] ?? '';
    if (!preg_match('#^https?://#i', $url)) { http_response_code(404); exit; }
    // 只放行卡片里已有的图标地址，防止代理被借用抓任意地址
    $stmt = $pdo->prepare('SELECT url FROM links WHERE icon = ? LIMIT 1');
    $stmt->execute([$url]);
    $linkUrl = $stmt->fetchColumn();
    if ($linkUrl === false) {
        // 允许按域名猜测的 favicon（图标字段为空时前端自动拼的地址）
        $iconHost = parse_url($url, PHP_URL_HOST);
        foreach ($pdo->query('SELECT url FROM links')->fetchAll(PDO::FETCH_COLUMN) as $u) {
            if (parse_url($u, PHP_URL_HOST) === $iconHost) { $linkUrl = $u; break; }
        }
    }
    if ($linkUrl === false) { http_response_code(404); exit; }
    // 拒绝解析到私有/保留 IP 的主机（防 SSRF 打内网）
    $host = parse_url($url, PHP_URL_HOST);
    $ips = $host ? (gethostbynamel($host) ?: []) : [];
    if (filter_var($host, FILTER_VALIDATE_IP)) $ips[] = $host;
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            http_response_code(404); exit;
        }
    }
    $data = false; $type = 'image/x-icon';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 8,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $data = curl_exec($ch);
        $type = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: $type;
        curl_close($ch);
    }
    if ($data === false || $data === '') {
        $ctx = stream_context_create(['http' => ['timeout' => 8, 'follow_location' => 1,
            'header' => "User-Agent: Mozilla/5.0\r\n"], 'ssl' => ['verify_peer' => false]]);
        $data = @file_get_contents($url, false, $ctx);
    }
    if ($data === false || $data === '' || strlen($data) > 1048576) {
        // 主图标拿不到时自动换备用图标源（按站点域名）
        $domain = parse_url($linkUrl, PHP_URL_HOST);
        $fallbacks = [
            'https://icons.duckduckgo.com/ip3/' . $domain . '.ico',
            'https://' . $domain . '/favicon.ico',
        ];
        foreach ($fallbacks as $fb) {
            $ctx = stream_context_create(['http' => ['timeout' => 6, 'follow_location' => 1,
                'header' => "User-Agent: Mozilla/5.0\r\n"], 'ssl' => ['verify_peer' => false]]);
            $data = @file_get_contents($fb, false, $ctx);
            if ($data !== false && $data !== '' && strlen($data) <= 1048576) {
                $type = 'image/x-icon';
                break;
            }
            $data = false;
        }
    }
    if ($data === false || $data === '' || strlen($data) > 1048576) {
        http_response_code(404); exit;
    }
    if (strpos($type, 'image/') !== 0) $type = 'image/x-icon';
    header('Content-Type: ' . $type);
    header('Cache-Control: public, max-age=604800');
    echo $data;
    exit;
}

/* ---------------- 一键刷新全部卡片图标/SEO（后台，逐个调用） ---------------- */
if ($c === 'refresh_list') {
    require_admin();
    header('Content-Type: application/json; charset=utf-8');
    $done = get_settings($pdo)['bulk_refresh_done'] ?? '';
    if ($done === '1') {
        echo json_encode(['done' => true, 'ids' => []]);
        exit;
    }
    // 全部底色先统一改白色
    $pdo->exec("UPDATE links SET color = '#ffffff'");
    $ids = $pdo->query('SELECT id FROM links ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    echo json_encode(['done' => false, 'ids' => array_map('intval', $ids)]);
    exit;
}
if ($c === 'refresh_one') {
    require_admin();
    header('Content-Type: application/json; charset=utf-8');
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM links WHERE id = ?');
    $stmt->execute([$id]);
    $link = $stmt->fetch();
    if (!$link) {
        echo json_encode(['ok' => false, 'message' => '站点不存在']);
        exit;
    }
    $info = fetch_site_info($link['url']);
    $icon = $info['icon'] !== '' ? $info['icon'] : $link['icon'];
    $desc = $info['description'] !== '' ? $info['description'] : $link['description'];
    $pdo->prepare('UPDATE links SET icon = ?, description = ?, color = ? WHERE id = ?')
        ->execute([$icon, $desc, '#ffffff', $id]);
    echo json_encode(['ok' => true, 'name' => $link['name'],
                      'icon' => $info['icon'] !== '', 'desc' => $info['description'] !== ''],
                     JSON_UNESCAPED_UNICODE);
    exit;
}
if ($c === 'refresh_done') {
    require_admin();
    set_setting($pdo, 'bulk_refresh_done', '1');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true]);
    exit;
}

/* ---------------- 拖拽排序（后台） ---------------- */
if ($c === 'sort') {
    require_admin();
    header('Content-Type: application/json; charset=utf-8');
    $type = $_POST['type'] ?? '';
    $ids = array_filter(array_map('intval', explode(',', $_POST['ids'] ?? '')));
    $table = $type === 'cats' ? 'categories' : 'links';
    $stmt = $pdo->prepare("UPDATE $table SET sort = ? WHERE id = ?");
    foreach (array_values($ids) as $i => $id) $stmt->execute([$i, $id]);
    echo json_encode(['ok' => true]);
    exit;
}

/* ---------------- 站点测活（后台，逐个） ---------------- */
if ($c === 'check_one') {
    require_admin();
    header('Content-Type: application/json; charset=utf-8');
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT url FROM links WHERE id = ?');
    $stmt->execute([$id]);
    $url = $stmt->fetchColumn();
    $ok = $url ? check_url_alive($url) : false;
    $pdo->prepare("UPDATE links SET status = ?, checked_at = datetime('now','localtime') WHERE id = ?")
        ->execute([$ok ? 1 : 0, $id]);
    echo json_encode(['ok' => true, 'alive' => $ok]);
    exit;
}

/* ---------------- 图标本地缓存（后台，逐个） ---------------- */
if ($c === 'cache_icon') {
    require_admin();
    header('Content-Type: application/json; charset=utf-8');
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM links WHERE id = ?');
    $stmt->execute([$id]);
    $link = $stmt->fetch();
    $local = $link ? cache_icon_local($link) : '';
    if ($local !== '') {
        $pdo->prepare('UPDATE links SET icon = ? WHERE id = ?')->execute([$local, $id]);
    }
    echo json_encode(['ok' => $local !== '', 'icon' => $local]);
    exit;
}

/* ---------------- 后台 ---------------- */
if ($c === 'admin') {
    require_admin();
    handle_admin($pdo, $cfg);
    exit;
}

/* ---------------- 前台首页 ---------------- */
render_home($pdo, $cfg);

/* ============================================================ */

function render_home(PDO $pdo, array $cfg): void
{
    $cats = $pdo->query('SELECT * FROM categories ORDER BY sort, id')->fetchAll();
    $where = is_admin() ? '' : 'WHERE is_private = 0';
    $links = $pdo->query("SELECT * FROM links $where ORDER BY sort, id")->fetchAll();
    $byCat = [];
    foreach ($links as $l) $byCat[$l['category_id']][] = $l;
    $total = count($links);
    ?>
<!DOCTYPE html>
<html lang="zh-CN"<?= theme_html_attr($cfg) ?>>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($cfg['site_name']) ?></title>
<meta name="description" content="<?= e($cfg['site_desc']) ?>">
<?php if (!empty($cfg['site_logo'])): ?><link rel="icon" href="<?= e($cfg['site_logo']) ?>"><?php endif; ?>
<link rel="stylesheet" href="assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: '1' ?>">
<?= theme_style($cfg) ?>
</head>
<body<?= ($cfg['show_host'] ?? '1') === '0' ? ' class="no-host"' : '' ?>>
<aside class="sidebar">
  <div class="logo"><?= logo_html($cfg) ?><span class="logo-text"><?= e($cfg['site_name']) ?><small>WEB NAVIGATION</small></span></div>
  <nav class="cat-nav">
    <a href="#all" data-cat="all"><span class="cat-ico"><?= svg_icon('grid') ?></span><span class="cat-name">全部站点</span><em><?= $total ?></em></a>
    <?php foreach ($cats as $cat): ?>
    <a href="#cat-<?= $cat['id'] ?>" data-cat="<?= $cat['id'] ?>">
      <span class="cat-ico"><?= category_icon($cat) ?></span>
      <span class="cat-name"><?= e($cat['name']) ?></span>
      <em><?= count($byCat[$cat['id']] ?? []) ?></em>
    </a>
    <?php endforeach; ?>
  </nav>
  <div class="side-foot">
    <?php if (is_admin()): ?>
      <a href="index.php?c=admin" target="_blank" rel="noopener">后台管理</a> · <a href="index.php?c=logout">退出</a>
    <?php else: ?>
      <a href="index.php?c=login">管理员登录</a>
    <?php endif; ?>
  </div>
</aside>

<main class="main">
  <div class="searchbar">
    <div class="engines">
      <?php foreach ($cfg['engines'] as $key => $eng): ?>
      <button type="button" class="engine<?= $key === array_key_first($cfg['engines']) ? ' active' : '' ?>"
              data-url="<?= e($eng['url']) ?>"><?= e($eng['name']) ?></button>
      <?php endforeach; ?>
    </div>
    <form id="search-form">
      <input id="search-input" type="search" placeholder="输入关键词筛选卡片，回车用所选引擎搜全网" autocomplete="off">
      <button type="submit">搜索</button>
    </form>
    <button type="button" id="dark-toggle" title="深色模式">🌙</button>
  </div>

  <?php $hot = array_values(array_filter($links, fn($l) => (int)$l['clicks'] > 0));
        usort($hot, fn($a, $b) => $b['clicks'] <=> $a['clicks']);
        $hot = array_slice($hot, 0, 8); ?>
  <?php if ($hot): ?>
  <section class="cat-section" id="cat-hot" data-cat="all">
    <h2><span class="bar"></span>常用站点</h2>
    <div class="cards"<?= !empty($cfg['cards_per_row']) ? ' style="--cols:' . (int)$cfg['cards_per_row'] . '"' : '' ?>>
      <?php foreach ($hot as $l): ?>
      <a class="card<?= isset($l['status']) && !(int)$l['status'] ? ' card-dead' : '' ?>" href="index.php?c=go&id=<?= $l['id'] ?>" target="_blank" rel="noopener"
         data-search="<?= e(mb_strtolower($l['name'] . ' ' . $l['description'] . ' ' . host_of($l['url']))) ?>">
        <?= icon_html($l) ?>
        <span class="card-text">
          <span class="card-name" title="<?= e($l['name']) ?>"><span class="card-name-text"><?= e($l['name']) ?></span></span>
          <span class="card-desc"><?= e($l['description']) ?></span>
          <span class="card-host"><?= e(host_of($l['url'])) ?> · 点击 <?= (int)$l['clicks'] ?></span>
        </span>
      </a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php foreach ($cats as $cat): if (empty($byCat[$cat['id']])) continue; ?>
  <section class="cat-section" id="cat-<?= $cat['id'] ?>" data-cat="<?= $cat['id'] ?>">
    <h2><span class="bar"></span><?= e($cat['name']) ?></h2>
    <div class="cards"<?= !empty($cfg['cards_per_row']) ? ' style="--cols:' . (int)$cfg['cards_per_row'] . '"' : '' ?>>
      <?php foreach ($byCat[$cat['id']] as $l): ?>
      <a class="card<?= isset($l['status']) && !(int)$l['status'] ? ' card-dead' : '' ?>" href="index.php?c=go&id=<?= $l['id'] ?>" target="_blank" rel="noopener"
         data-search="<?= e(mb_strtolower($l['name'] . ' ' . $l['description'] . ' ' . host_of($l['url']))) ?>">
        <?= icon_html($l) ?>
        <span class="card-text">
          <span class="card-name" title="<?= e($l['name']) ?>"><span class="card-name-text"><?= e($l['name']) ?></span>
            <?php if ($l['tag']): ?><span class="tag"><?= e($l['tag']) ?></span><?php endif; ?>
            <?php if ($l['is_private']): ?><span class="tag tag-private">私有</span><?php endif; ?>
          </span>
          <span class="card-desc"><?= e($l['description']) ?></span>
          <span class="card-host"><?= e(host_of($l['url'])) ?></span>
        </span>
      </a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>

  <p class="empty-tip" id="empty-tip" hidden>没有找到匹配的站点，换个关键词试试。</p>
  <footer><?= e($cfg['site_name']) ?> · 共 <?= $total ?> 个站点 · PHP + SQLite 3</footer>
</main>
<script src="assets/app.js?v=<?= @filemtime(__DIR__ . '/assets/app.js') ?: '1' ?>"></script>
<?php if (is_admin() && empty(get_settings($pdo)['bulk_refresh_done'])): ?>
<div id="bulk-tip" style="position:fixed;right:18px;bottom:18px;z-index:99;background:#1f2d3d;color:#fff;
  padding:12px 18px;border-radius:10px;font-size:14px;box-shadow:0 8px 24px rgba(0,0,0,.25)">
  正在一键刷新全部卡片图标与简介…</div>
<script>
(function () {
  var tip = document.getElementById('bulk-tip');
  fetch('index.php?c=refresh_list').then(function (r) { return r.json(); }).then(function (d) {
    if (d.done || !d.ids.length) { tip.remove(); return; }
    var i = 0, total = d.ids.length;
    function next() {
      if (i >= total) {
        fetch('index.php?c=refresh_done').then(function () {
          tip.textContent = '全部卡片已刷新完成（底色白色、图标与简介已更新），刷新页面查看';
          setTimeout(function () { location.reload(); }, 1500);
        });
        return;
      }
      tip.textContent = '正在刷新卡片图标与简介 ' + (i + 1) + ' / ' + total + ' …';
      fetch('index.php?c=refresh_one&id=' + d.ids[i])
        .then(function () { i++; next(); })
        .catch(function () { i++; next(); });
    }
    next();
  }).catch(function () { tip.remove(); });
})();
</script>
<?php endif; ?>
</body>
</html>
    <?php
}

function render_login(array $cfg, string $error): void
{
    ?>
<!DOCTYPE html>
<html lang="zh-CN"<?= theme_html_attr($cfg) ?>>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>登录 · <?= e($cfg['site_name']) ?></title>
<?php if (!empty($cfg['site_logo'])): ?><link rel="icon" href="<?= e($cfg['site_logo']) ?>"><?php endif; ?>
<link rel="stylesheet" href="assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: '1' ?>">
<?= theme_style($cfg) ?>
</head>
<body class="login-body">
<form class="login-box" method="post">
  <h1><span class="logo-dot"></span><?= e($cfg['site_name']) ?></h1>
  <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
  <label>用户名<input name="username" required autocomplete="username"></label>
  <label>密码<input name="password" type="password" required autocomplete="current-password"></label>
  <button type="submit">登 录</button>
  <a class="back" href="index.php">← 返回首页</a>
</form>
</body>
</html>
    <?php
}

function fetch_site_info(string $url): array
{
    $out = ['code' => 0, 'title' => '', 'icon' => '', 'description' => '', 'message' => ''];
    $host = parse_url($url, PHP_URL_HOST);
    if (!$host) {
        return ['code' => 1, 'title' => '', 'icon' => '', 'description' => '', 'message' => '网址格式不正确'];
    }
    $html = http_get($url);
    if ($html === null) {
        // 页面抓不到时，图标仍可猜 /favicon.ico
        $icon = guess_favicon($url);
        $out['icon'] = $icon;
        $out['message'] = $icon
            ? '网站名称获取失败，已填入猜测的图标地址，请核对'
            : '网站名称和图标都获取失败，请手动填写';
        return $out;
    }
    // 标题
    if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
        $title = html_entity_decode(trim(strip_tags($m[1])), ENT_QUOTES, 'UTF-8');
        $title = preg_replace('/\s+/u', ' ', $title);
        // 去掉常见后缀分隔后的站点名噪音时保留完整标题，由用户自行删改
        // 站点名只取标题主体，去掉 SEO 后缀，如「hao123_上网从这里开始」→「hao123」
        $short = preg_split('/\s*[-_|–—]\s*/u', $title)[0];
        if (mb_strlen($short, 'UTF-8') >= 2) $title = trim($short);
        $out['title'] = mb_substr($title, 0, 30, 'UTF-8');
    }
    // SEO 说明：meta description / og:description
    if (preg_match('/<meta[^>]+name=["\']description["\'][^>]*content=["\']([^"\']*)["\']/i', $html, $m)
        || preg_match('/<meta[^>]+content=["\']([^"\']*)["\'][^>]*name=["\']description["\']/i', $html, $m)
        || preg_match('/<meta[^>]+property=["\']og:description["\'][^>]*content=["\']([^"\']*)["\']/i', $html, $m)) {
        $desc = html_entity_decode(trim($m[1]), ENT_QUOTES, 'UTF-8');
        $desc = preg_replace('/\s+/u', ' ', $desc);
        $out['description'] = mb_substr($desc, 0, 120, 'UTF-8');
    }
    // 图标：优先 <link rel="icon">
    if (preg_match_all('/<link[^>]+>/i', $html, $tags)) {
        foreach ($tags[0] as $tag) {
            if (preg_match('/rel=["\'][^"\']*icon[^"\']*["\']/i', $tag)
                && preg_match('/href=["\']([^"\']+)["\']/i', $tag, $m)) {
                $out['icon'] = absolutize_url($url, html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
                break;
            }
        }
    }
    if ($out['icon'] === '') $out['icon'] = guess_favicon($url);

    if ($out['title'] === '' && $out['icon'] === '') {
        $out['message'] = '网站名称和图标都获取失败，请手动填写';
    } elseif ($out['title'] === '') {
        $out['message'] = '图标已获取，网站名称获取失败，请手动填写';
    } elseif ($out['icon'] === '') {
        $out['message'] = '名称已获取，图标获取失败，可留空用首字图标';
    } else {
        $out['message'] = '已自动获取名称、图标和简介，请核对后保存';
    }
    return $out;
}

function http_get(string $url): ?string
{
    // 联网前释放 session 锁：查版本/下载升级包/抓站点信息慢时不拖住其他标签页
    $paused = session_pause();
    try {
    $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => $ua,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_ENCODING => '',
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($body === false || $code >= 400) return null;
        return substr($body, 0, 512 * 1024);
    }
    $ctx = stream_context_create([
        'http' => ['timeout' => 8, 'user_agent' => $ua, 'follow_location' => 1],
        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
    ]);
    $body = @file_get_contents($url, false, $ctx, 0, 512 * 1024);
    return $body === false ? null : $body;
    } finally {
        session_resume($paused);
    }
}

function guess_favicon(string $url): string
{
    $p = parse_url($url);
    if (empty($p['scheme']) || empty($p['host'])) return '';
    $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    // 依次探测常见图标路径（和专业抓取工具一样的顺序）
    $paths = ['/favicon.ico', '/favicon.svg', '/favicon.png', '/icon.svg', '/icon.png',
              '/apple-touch-icon.png', '/apple-touch-icon-precomposed.png', '/favicon.gif'];
    // 逐个探测最长要等几十秒，期间释放 session 锁
    $paused = session_pause();
    try {
    foreach ($paths as $path) {
        $icon = $origin . $path;
        if (!function_exists('curl_init')) return $icon;
        $ch = curl_init($icon);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 4, CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124 Safari/537.36',
        ]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: '';
        curl_close($ch);
        if ($code >= 200 && $code < 400 && strpos($type, 'text/html') !== 0) return $icon;
    }
    // 都没有时用图标服务按域名取（1Panel 这类 favicon.ico 是 404 的站点靠这个）
    return 'https://icons.duckduckgo.com/ip3/' . $p['host'] . '.ico';
    } finally {
        session_resume($paused);
    }
}

function absolutize_url(string $base, string $rel): string
{
    if (preg_match('#^https?://#i', $rel)) return $rel;
    $p = parse_url($base);
    $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if (strpos($rel, '//') === 0) return $p['scheme'] . ':' . $rel;
    if (strpos($rel, '/') === 0) return $origin . $rel;
    $dir = isset($p['path']) ? preg_replace('#/[^/]*$#', '/', $p['path']) : '/';
    return $origin . $dir . $rel;
}

function handle_admin(PDO $pdo, array $cfg): void
{
    $msg = '';
    if (!empty($_SESSION['flash_msg'])) {
        $msg = $_SESSION['flash_msg'];
        unset($_SESSION['flash_msg']);
    }
    $tab = $_GET['tab'] ?? 'overview';
    if (!empty($_GET['edit'])) $tab = 'add';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $act = $_POST['action'] ?? '';

        if ($act === 'save_link') {
            $data = [
                (int)$_POST['category_id'],
                trim($_POST['name']),
                trim($_POST['url']),
                trim($_POST['url_backup'] ?? ''),
                trim($_POST['icon'] ?? ''),
                trim($_POST['color'] ?? '#ffffff'),
                trim($_POST['description'] ?? ''),
                trim($_POST['tag'] ?? ''),
                isset($_POST['is_private']) ? 1 : 0,
                (int)($_POST['sort'] ?? 0),
            ];
            if ($data[1] === '' || $data[2] === '') {
                $msg = '名称和网址不能为空';
                $tab = 'add';
            } elseif (!empty($_POST['id'])) {
                $data[] = (int)$_POST['id'];
                $pdo->prepare('UPDATE links SET category_id=?,name=?,url=?,url_backup=?,icon=?,color=?,
                    description=?,tag=?,is_private=?,sort=? WHERE id=?')->execute($data);
                $msg = '站点已更新';
                $tab = 'links';
            } else {
                $pdo->prepare('INSERT INTO links
                    (category_id,name,url,url_backup,icon,color,description,tag,is_private,sort)
                    VALUES (?,?,?,?,?,?,?,?,?,?)')->execute($data);
                $msg = '站点已添加';
                $tab = 'links';
            }
        } elseif ($act === 'delete_link') {
            $pdo->prepare('DELETE FROM links WHERE id = ?')->execute([(int)$_POST['id']]);
            $msg = '站点已删除';
            $tab = 'links';
        } elseif ($act === 'save_category') {
            $name = trim($_POST['name']);
            $icon = trim($_POST['icon'] ?? '');
            $sort = (int)($_POST['sort'] ?? 0);
            if ($name === '') {
                $msg = '分类名称不能为空';
            } elseif (!empty($_POST['id'])) {
                $pdo->prepare('UPDATE categories SET name=?, icon=?, sort=? WHERE id=?')
                    ->execute([$name, $icon, $sort, (int)$_POST['id']]);
                $msg = '分类已更新';
            } else {
                $pdo->prepare('INSERT INTO categories (name, icon, sort) VALUES (?, ?, ?)')
                    ->execute([$name, $icon, $sort]);
                $msg = '分类已添加';
            }
            $tab = 'cats';
        } elseif ($act === 'delete_category') {
            $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([(int)$_POST['id']]);
            $msg = '分类及其站点已删除';
            $tab = 'cats';
        } elseif ($act === 'save_basic') {
            set_setting($pdo, 'site_name', trim($_POST['site_name'] ?? ''));
            set_setting($pdo, 'site_desc', trim($_POST['site_desc'] ?? ''));
            set_setting($pdo, 'site_logo', trim($_POST['site_logo'] ?? ''));
            $color = trim($_POST['theme_color'] ?? '');
            if (preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                set_setting($pdo, 'theme_color', $color);
            }
            $palette = trim($_POST['theme_palette'] ?? 'default');
            if ($palette === 'default' || isset(theme_palettes()[$palette])) {
                set_setting($pdo, 'theme_palette', $palette);
            }
            $cols = (int)($_POST['cards_per_row'] ?? 0);
            set_setting($pdo, 'cards_per_row', (string)max(0, min(8, $cols)));
            $sfont = (int)($_POST['sidebar_font'] ?? 12);
            set_setting($pdo, 'sidebar_font', (string)max(12, min(18, $sfont)));
            set_setting($pdo, 'show_host', isset($_POST['show_host']) ? '1' : '0');
            $msg = '基本设置已保存，刷新前台即可看到效果';
            $tab = 'basic';
            foreach (get_settings($pdo) as $k => $v) {
                if ($v !== '') $cfg[$k] = $v;
            }
        } elseif ($act === 'change_password') {
            if (strlen($_POST['password'] ?? '') < 6) {
                $msg = '新密码至少 6 位';
            } else {
                $pdo->prepare('UPDATE admin SET password_hash = ? WHERE id = 1')
                    ->execute([password_hash($_POST['password'], PASSWORD_DEFAULT)]);
                $msg = '密码已修改';
            }
            $tab = 'settings';
        } elseif ($act === 'batch_links') {
            $ids = array_filter(array_map('intval', $_POST['ids'] ?? []));
            $op = $_POST['op'] ?? '';
            if ($ids && $op === 'delete') {
                $in = implode(',', $ids);
                $pdo->exec("DELETE FROM links WHERE id IN ($in)");
                $msg = '已批量删除 ' . count($ids) . ' 个站点';
            } elseif ($ids && $op === 'move') {
                $stmt = $pdo->prepare('UPDATE links SET category_id = ? WHERE id = ?');
                foreach ($ids as $id) $stmt->execute([(int)$_POST['to_category'], $id]);
                $msg = '已批量移动 ' . count($ids) . ' 个站点';
            } else {
                $msg = '请先勾选站点';
            }
        } elseif ($act === 'license_activate') {
            $tab = in_array($_POST['back_tab'] ?? '', ['backup', 'upgrade'], true) ? $_POST['back_tab'] : 'upgrade';
            list($lok, $msg) = license_activate((string)($_POST['license_code'] ?? ''));
        } elseif (in_array($act, ['save_backup', 'backup_test', 'backup_now', 'backup_reset_token'], true)) {
            $tab = 'backup';
            if ($act === 'backup_reset_token') {
                set_setting($pdo, 'bk_token', bin2hex(random_bytes(16)));
                $msg = '触发密钥已重置，旧触发地址立即失效，请更新宝塔计划任务里的地址';
            } else {
                $bk = bk_apply_form($pdo, $act !== 'backup_test');
                if ($act === 'backup_test') {
                    list($ok, $msg) = bk_test_target($bk);
                    $msg = ($ok ? '测试成功：' : '测试失败：') . $msg;
                } elseif ($act === 'backup_now' && !license_ok()) {
                    $msg = '远程备份为付费功能，请先在上方填激活码激活（绑域名永久有效）';
                } elseif ($act === 'backup_now') {
                    list($ok, $msg) = bk_run($pdo, $cfg, 'manual', $bk);
                    $msg = ($ok ? '备份成功：' : '备份失败：') . $msg;
                } else {
                    $missing = bk_required($bk);
                    if ($bk['bk_enabled'] === '1' && $missing) {
                        set_setting($pdo, 'bk_enabled', '0');
                        $msg = '设置已保存，但' . bk_target_label($bk['bk_target'])
                             . '配置不完整（缺：' . implode('、', $missing) . '），定时备份未启用';
                    } else {
                        $msg = '定时备份设置已保存' . ($bk['bk_enabled'] === '1'
                            ? '，已启用（' . bk_target_label($bk['bk_target']) . '）' : '（未启用）');
                    }
                }
            }
        } elseif ($act === 'import_bookmarks') {
            $msg = import_bookmarks($pdo);
        } elseif ($act === 'upgrade_remote' && !license_ok()) {
            $tab = 'upgrade';
            $msg = '远程在线升级为付费功能，请先填激活码激活（绑域名永久有效）';
        } elseif ($act === 'upgrade_remote') {
            $_SESSION['flash_msg'] = handle_upgrade_remote($pdo);
            header('Location: index.php?c=admin&tab=upgrade');
            exit;
        } elseif ($act === 'upgrade' || $act === 'upgrade_local') {
            // 升级后跳转刷新：避免旧代码的警告残留在页面上，也防止刷新重复提交
            $_SESSION['flash_msg'] = $act === 'upgrade'
                ? handle_upgrade_upload() : handle_upgrade_local();
            header('Location: index.php?c=admin&tab=upgrade');
            exit;
        } elseif ($act === 'restore_db') {
            $tab = 'backup';
            if (empty($_FILES['db_file']['tmp_name'])) {
                $msg = '请选择要恢复的 .db 备份文件';
            } else {
                $head = file_get_contents($_FILES['db_file']['tmp_name'], false, null, 0, 16);
                if (strpos($head, 'SQLite format 3') !== 0) {
                    $msg = '恢复失败：这不是有效的 SQLite 数据库文件';
                } else {
                    try {
                        $test = new PDO('sqlite:' . $_FILES['db_file']['tmp_name']);
                        $tables = $test->query(
                            "SELECT name FROM sqlite_master WHERE type='table'"
                        )->fetchAll(PDO::FETCH_COLUMN);
                        $test = null;
                        if (!in_array('categories', $tables) || !in_array('links', $tables)) {
                            $msg = '恢复失败：数据库里没有分类/站点表，不是本程序的备份';
                        } else {
                            $dbPath = $cfg['db_path'];
                            $backupDir = dirname($dbPath) . '/backups';
                            if (!is_dir($backupDir)) mkdir($backupDir, 0775, true);
                            copy($dbPath, $backupDir . '/before-restore-' . date('Ymd-His') . '.db');
                            $pdo = null;
                            copy($_FILES['db_file']['tmp_name'], $dbPath);
                            $msg = '恢复成功：数据已还原（恢复前的数据库已备份到 data/backups/），刷新页面查看';
                        }
                    } catch (Exception $ex) {
                        $msg = '恢复失败：' . $ex->getMessage();
                    }
                }
            }
        } elseif ($act === 'import_json') {
            $tab = 'backup';
            if (empty($_FILES['backup_file']['tmp_name'])) {
                $msg = '请选择要导入的 JSON 备份文件';
            } else {
                $json = file_get_contents($_FILES['backup_file']['tmp_name']);
                $data = json_decode($json, true);
                if (!is_array($data) || !isset($data['categories'], $data['links'])) {
                    $msg = '文件格式不正确，请选择本程序导出的 JSON 备份';
                } else {
                    $pdo->beginTransaction();
                    try {
                        $pdo->exec('DELETE FROM links');
                        $pdo->exec('DELETE FROM categories');
                        $catStmt = $pdo->prepare('INSERT INTO categories (id, name, icon, sort) VALUES (?, ?, ?, ?)');
                        foreach ($data['categories'] as $cat) {
                            $catStmt->execute([$cat['id'], $cat['name'], $cat['icon'] ?? '', $cat['sort'] ?? 0]);
                        }
                        $linkStmt = $pdo->prepare('INSERT INTO links
                            (id, category_id, name, url, url_backup, icon, color, description, tag, is_private, sort, clicks)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                        foreach ($data['links'] as $l) {
                            $linkStmt->execute([
                                $l['id'], $l['category_id'], $l['name'], $l['url'],
                                $l['url_backup'] ?? '', $l['icon'] ?? '', $l['color'] ?? '#ffffff',
                                $l['description'] ?? '', $l['tag'] ?? '', $l['is_private'] ?? 0,
                                $l['sort'] ?? 0, $l['clicks'] ?? 0,
                            ]);
                        }
                        $pdo->commit();
                        $msg = '导入成功：' . count($data['categories']) . ' 个分类、'
                             . count($data['links']) . ' 个站点（已覆盖原有数据）';
                    } catch (Exception $ex) {
                        $pdo->rollBack();
                        $msg = '导入失败：' . $ex->getMessage();
                    }
                }
            }
        }
    }

    $cats = $pdo->query('SELECT * FROM categories ORDER BY sort, id')->fetchAll();

    // 站点列表：分类筛选 + 关键词 + 分页
    $filterCat = (int)($_GET['cat'] ?? 0);
    $kw = trim($_GET['kw'] ?? '');
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = (int)($_GET['per_page'] ?? 10);
    if (!in_array($perPage, [10, 20, 30, 40, 50], true)) $perPage = 10;
    $where = [];
    $params = [];
    if ($filterCat > 0) { $where[] = 'l.category_id = ?'; $params[] = $filterCat; }
    if ($kw !== '') {
        $where[] = '(l.name LIKE ? OR l.url LIKE ? OR l.description LIKE ?)';
        $params[] = "%$kw%"; $params[] = "%$kw%"; $params[] = "%$kw%";
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM links l $whereSql");
    $countStmt->execute($params);
    $totalLinks = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalLinks / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;
    $listStmt = $pdo->prepare(
        "SELECT l.*, cat.name AS category_name FROM links l
         JOIN categories cat ON cat.id = l.category_id $whereSql
         ORDER BY cat.sort, l.sort, l.id LIMIT $perPage OFFSET $offset"
    );
    $listStmt->execute($params);
    $links = $listStmt->fetchAll();

    $edit = null;
    if (!empty($_GET['edit'])) {
        $stmt = $pdo->prepare('SELECT * FROM links WHERE id = ?');
        $stmt->execute([(int)$_GET['edit']]);
        $edit = $stmt->fetch() ?: null;
    }

    $statCats = count($cats);
    $statLinks = (int)$pdo->query('SELECT COUNT(*) FROM links')->fetchColumn();
    $statClicks = (int)$pdo->query('SELECT COALESCE(SUM(clicks),0) FROM links')->fetchColumn();
    $dbSize = file_exists($cfg['db_path']) ? filesize($cfg['db_path']) : 0;

    // v1.4.23 后台六步：状态统计 / 图表 / 看板 / 快速搜索 / 时间轴数据（只读，不改数据）
    $statusRow = $pdo->query(
        "SELECT SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) AS dead,
                SUM(CASE WHEN status = 1 AND checked_at <> '' THEN 1 ELSE 0 END) AS alive,
                SUM(CASE WHEN status = 1 AND (checked_at = '' OR checked_at IS NULL) THEN 1 ELSE 0 END) AS unchecked
         FROM links")->fetch();
    $statDead = (int)($statusRow['dead'] ?? 0);
    $statAlive = (int)($statusRow['alive'] ?? 0);
    $statUnchecked = (int)($statusRow['unchecked'] ?? 0);
    $statChecked = $statAlive + $statDead;
    $healthPct = $statChecked > 0 ? (int)round($statAlive * 100 / $statChecked) : 0;
    $catStats = $pdo->query(
        "SELECT cat.id, cat.name, COUNT(l.id) AS n, COALESCE(SUM(l.clicks),0) AS clicks
         FROM categories cat LEFT JOIN links l ON l.category_id = cat.id
         GROUP BY cat.id ORDER BY cat.sort, cat.id")->fetchAll();
    $topLinks = $pdo->query(
        "SELECT l.id, l.name, l.clicks, cat.name AS category_name FROM links l
         JOIN categories cat ON cat.id = l.category_id
         ORDER BY l.clicks DESC, l.id LIMIT 10")->fetchAll();
    $maxClicks = $topLinks ? max(1, (int)$topLinks[0]['clicks']) : 1;
    $boardStmt = $pdo->prepare(
        "SELECT l.*, cat.name AS category_name FROM links l
         JOIN categories cat ON cat.id = l.category_id $whereSql
         ORDER BY cat.sort, l.sort, l.id");
    $boardStmt->execute($params);
    $boardCols = ['alive' => [], 'unchecked' => [], 'dead' => []];
    foreach ($boardStmt->fetchAll() as $bl) {
        if ((int)$bl['status'] === 0) $boardCols['dead'][] = $bl;
        elseif (!empty($bl['checked_at'])) $boardCols['alive'][] = $bl;
        else $boardCols['unchecked'][] = $bl;
    }
    $quickLinks = $pdo->query(
        "SELECT l.id, l.name, cat.name AS category_name FROM links l
         JOIN categories cat ON cat.id = l.category_id ORDER BY cat.sort, l.sort, l.id")->fetchAll();
    $bkInfo = bk_settings($pdo);
    $bkNextInfo = bk_next_time($bkInfo);
    $upgradeLogLast = '';
    $upgradeLogFile = __DIR__ . '/data/upgrade.log';
    if (is_file($upgradeLogFile)) {
        $logLines = array_filter(array_map('trim', file($upgradeLogFile) ?: []));
        if ($logLines) $upgradeLogLast = end($logLines);
    }
    $chartColors = ['#20a53a','#1e88e5','#fb8c00','#00897b','#e53935','#3949ab','#8e24aa','#00acc1','#7cb342','#f4511e','#5e35b1','#00838f'];

    $versionFile = __DIR__ . '/version.txt';
    $appVersion = file_exists($versionFile) ? ltrim(trim(file_get_contents($versionFile)), 'vV') : '1.0.0';
    $updateInfo = check_remote_update($pdo);
    $tabs = [
        'overview' => ['chart', '概　　览'],
        'basic' => ['settings', '基本设置'],
        'add' => ['plus', $edit ? '编辑站点' : '添加站点'],
        'links' => ['link', '全部站点'],
        'cats' => ['folder', '分类管理'],
        'backup' => ['save', '数据备份'],
        'settings' => ['key', '修改密码'],
        'upgrade' => ['rocket', '在线升级'],
    ];
    $tabGroups = [
        '' => ['overview'],
        '站点' => ['add', 'links', 'cats'],
        '系统' => ['basic', 'backup', 'settings', 'upgrade'],
    ];
    $crumbLabel = $edit ? '编辑站点' : str_replace('　', '', $tabs[$tab][1] ?? '概览');
    ?>
<!DOCTYPE html>
<html lang="zh-CN"<?= theme_html_attr($cfg) ?>>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>后台管理 · <?= e($cfg['site_name']) ?></title>
<?php if (!empty($cfg['site_logo'])): ?><link rel="icon" href="<?= e($cfg['site_logo']) ?>"><?php endif; ?>
<link rel="stylesheet" href="assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: '1' ?>">
<?= theme_style($cfg) ?>
</head>
<body class="admin-page">
<aside class="sidebar admin-sidebar">
  <div class="logo"><?= logo_html($cfg) ?><span class="logo-text"><?= e($cfg['site_name']) ?><small>WEB NAVIGATION</small></span></div>
  <nav class="cat-nav admin-nav" id="admin-nav">
    <?php foreach ($tabGroups as $groupName => $groupKeys): ?>
    <?php if ($groupName !== ''): ?><div class="nav-label nav-group-label"><?= $groupName ?></div><?php endif; ?>
    <?php foreach ($groupKeys as $key): $item = $tabs[$key]; ?>
    <a href="index.php?c=admin&tab=<?= $key ?>" class="<?= $tab === $key ? 'active' : '' ?>" title="<?= str_replace('　', '', $item[1]) ?>">
      <span class="cat-ico"><?= svg_icon($item[0]) ?></span><span class="cat-name"><?= $item[1] ?></span><?php if ($key === 'upgrade' && $updateInfo): ?><em class="update-badge">v<?= e($updateInfo['version']) ?></em><?php endif; ?>
    </a>
    <?php endforeach; ?>
    <?php endforeach; ?>
  </nav>
  <div class="side-foot">版本 v<?= e($appVersion) ?></div>
</aside>

<main class="main admin-main">
  <header class="admin-topbar">
    <button type="button" id="sb-toggle" title="收起 / 展开侧栏" aria-label="收起或展开侧栏">☰</button>
    <nav class="crumbs" aria-label="面包屑"><a href="index.php?c=admin">后台</a><span>/</span><strong><?= e($crumbLabel) ?></strong></nav>
    <div class="quick-search">
      <input id="quick-search" type="search" placeholder="快速查找站点…" autocomplete="off">
      <div id="quick-results" class="quick-results" hidden></div>
    </div>
    <a class="btn-link topbar-btn" href="index.php" target="_blank" rel="noopener">查看前台</a>
    <a class="btn-link topbar-btn" href="index.php?c=logout">退出登录</a>
  </header>
  <?php if ($msg): ?><p class="notice"><?= e($msg) ?></p><?php endif; ?>
  <?php $adminRow = $pdo->query('SELECT password_hash FROM admin WHERE id = 1')->fetch();
        $cfgFile = require __DIR__ . '/config.php';
        if ($adminRow && password_verify($cfgFile['admin_pass'], $adminRow['password_hash'])): ?>
  <p class="notice danger-notice">⚠ 你还在使用初始默认密码，请到「修改密码」里立刻改掉。</p>
  <?php endif; ?>
  <?php if ($updateInfo && $tab !== 'upgrade'): ?>
  <p class="notice update-notice">发现新版本 v<?= e($updateInfo['version']) ?><?= $updateInfo['notes'] ? '：' . e($updateInfo['notes']) : '' ?>
    <a href="index.php?c=admin&tab=upgrade">去升级 →</a></p>
  <?php endif; ?>

  <?php if ($tab === 'overview'): ?>
  <section class="panel">
    <h2>概览</h2>
    <div class="stat-grid">
      <div class="stat-card"><div class="stat-num"><?= $statLinks ?></div><div>站点总数</div></div>
      <div class="stat-card"><div class="stat-num"><?= $statCats ?></div><div>分类数</div></div>
      <div class="stat-card"><div class="stat-num"><?= $statClicks ?></div><div>总点击</div></div>
      <div class="stat-card"><div class="stat-num"><?= round($dbSize / 1024, 1) ?> KB</div><div>数据库大小</div></div>
    </div>
    <div class="health-card<?= $statDead > 0 ? ' has-dead' : '' ?>">
      <div class="health-head">
        <strong>测活健康度</strong>
        <span><?= $statChecked > 0 ? $healthPct . '%（正常 ' . $statAlive . ' / 已测活 ' . $statChecked . '）' : '尚未测活' ?>
          · 待检测 <?= $statUnchecked ?><?php if ($statDead > 0): ?> · <a class="dead-link" href="index.php?c=admin&tab=links&view=board#board-dead">失效 <?= $statDead ?> 个，去处理 →</a><?php else: ?> · 失效 0<?php endif; ?></span>
      </div>
      <div class="health-bar" role="progressbar" aria-valuenow="<?= $healthPct ?>" aria-valuemin="0" aria-valuemax="100">
        <i style="width:<?= $healthPct ?>%"></i>
      </div>
      <?php if ($statChecked === 0): ?><p class="hint">到「全部站点」点「一键测活」后，这里会显示正常站点占比。</p><?php endif; ?>
    </div>
    <div class="chart-grid">
      <div class="chart-card">
        <h3>分类占比</h3>
        <?php if ($statLinks > 0): ?>
        <div class="donut-wrap">
          <svg class="donut" viewBox="0 0 140 140" role="img" aria-label="分类占比环形图">
            <circle cx="70" cy="70" r="52" fill="none" stroke="#e8ecef" stroke-width="20"></circle>
            <?php $acc = 0.0; $circ = 2 * M_PI * 52;
            foreach ($catStats as $ci => $cs):
              if ((int)$cs['n'] === 0) continue;
              $frac = (int)$cs['n'] / $statLinks; $len = $frac * $circ; ?>
            <circle cx="70" cy="70" r="52" fill="none" stroke="<?= $chartColors[$ci % count($chartColors)] ?>"
              stroke-width="20" stroke-dasharray="<?= round($len, 2) ?> <?= round($circ - $len, 2) ?>"
              stroke-dashoffset="<?= round(-$acc * $circ + $circ / 4, 2) ?>"></circle>
            <?php $acc += $frac; endforeach; ?>
            <text x="70" y="66" text-anchor="middle" class="donut-num"><?= $statLinks ?></text>
            <text x="70" y="86" text-anchor="middle" class="donut-label">个站点</text>
          </svg>
          <ul class="chart-legend">
            <?php foreach ($catStats as $ci => $cs): ?>
            <li><i style="background:<?= $chartColors[$ci % count($chartColors)] ?>"></i>
              <a href="index.php?c=admin&tab=links&cat=<?= (int)$cs['id'] ?>"><?= e($cs['name']) ?></a>
              <span><?= (int)$cs['n'] ?> · <?= $statLinks ? round((int)$cs['n'] * 100 / $statLinks) : 0 ?>%</span></li>
            <?php endforeach; ?>
          </ul>
        </div>
        <?php else: ?><p class="hint">暂无站点。</p><?php endif; ?>
      </div>
      <div class="chart-card">
        <h3>站点状态分布</h3>
        <div class="status-stack" role="img" aria-label="站点状态分布">
          <?php if ($statAlive): ?><i class="st-alive" style="width:<?= round($statAlive * 100 / max(1, $statLinks), 1) ?>%"></i><?php endif; ?>
          <?php if ($statUnchecked): ?><i class="st-unchecked" style="width:<?= round($statUnchecked * 100 / max(1, $statLinks), 1) ?>%"></i><?php endif; ?>
          <?php if ($statDead): ?><i class="st-dead" style="width:<?= round($statDead * 100 / max(1, $statLinks), 1) ?>%"></i><?php endif; ?>
        </div>
        <ul class="chart-legend status-legend">
          <li><i class="st-alive"></i>正常<span><?= $statAlive ?></span></li>
          <li><i class="st-unchecked"></i>待检测<span><?= $statUnchecked ?></span></li>
          <li><i class="st-dead"></i><a href="index.php?c=admin&tab=links&view=board#board-dead">失效</a><span><?= $statDead ?></span></li>
        </ul>
        <h3 class="chart-sub">点击排行 TOP 10</h3>
        <?php if ($topLinks): ?>
        <ol class="rank-list">
          <?php foreach ($topLinks as $tl): ?>
          <li><a class="rank-name" href="index.php?c=admin&edit=<?= (int)$tl['id'] ?>" title="<?= e($tl['category_name']) ?>"><?= e($tl['name']) ?></a>
            <span class="rank-bar"><i style="width:<?= round((int)$tl['clicks'] * 100 / $maxClicks, 1) ?>%"></i></span>
            <span class="rank-num"><?= (int)$tl['clicks'] ?></span></li>
          <?php endforeach; ?>
        </ol>
        <?php else: ?><p class="hint">暂无点击数据。</p><?php endif; ?>
      </div>
    </div>
    <div class="chart-card timeline-card">
      <h3>备份与升级时间轴</h3>
      <ol class="timeline">
        <li><span class="tl-dot"></span><div>
          <strong>上次备份</strong>
          <p><?= (int)$bkInfo['bk_last_attempt'] ? date('Y-m-d H:i', (int)$bkInfo['bk_last_attempt']) : '从未备份' ?>
            <?php if ($bkInfo['bk_last_status'] === 'ok'): ?><em class="bk-ok">成功</em>
            <?php elseif ($bkInfo['bk_last_status'] === 'fail'): ?><em class="bk-fail">失败</em><?php endif; ?>
            · 定时备份<?= $bkInfo['bk_enabled'] === '1' ? '已启用（' . e(bk_target_label($bkInfo['bk_target'])) . '）' : '未启用' ?></p>
        </div></li>
        <li><span class="tl-dot"></span><div>
          <strong>下次计划备份</strong>
          <p><?= $bkInfo['bk_enabled'] === '1' && $bkNextInfo ? date('Y-m-d H:i', $bkNextInfo) . '（每 ' . (int)$bkInfo['bk_interval_days'] . ' 天，保留 ' . (int)$bkInfo['bk_keep'] . ' 份）' : '未启用定时备份，可到「数据备份」开启' ?></p>
        </div></li>
        <li><span class="tl-dot"></span><div>
          <strong>当前版本 v<?= e($appVersion) ?></strong>
          <p><?= $updateInfo ? '发现新版本 v' . e($updateInfo['version']) . '，可到「在线升级」升级' : '已是最新版本（每次打开后台自动检测）' ?>
            <?php if ($upgradeLogLast !== ''): ?><br>最近升级记录：<?= e($upgradeLogLast) ?><?php endif; ?></p>
        </div></li>
      </ol>
    </div>
    <p class="hint">常用操作：<a href="index.php?c=admin&tab=add">添加站点</a> ·
      <a href="index.php?c=admin&tab=links">管理站点</a> ·
      <a href="index.php?c=admin&tab=backup">备份数据</a></p>
  </section>
  <?php endif; ?>

  <?php if ($tab === 'add'): ?>
  <section class="panel">
    <h2><?= $edit ? '编辑站点' : '添加站点' ?></h2>
    <form method="post" class="form-grid" id="link-form">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="save_link">
      <input type="hidden" name="id" value="<?= $edit['id'] ?? '' ?>">
      <label class="span2">网址 *
        <span class="url-row">
          <input name="url" id="f-url" required value="<?= e($edit['url'] ?? '') ?>"
                 placeholder="例：https://map.baidu.com，填好后点右侧按钮自动获取名称和图标">
          <button type="button" id="fetch-btn">自动获取</button>
        </span>
        <span class="hint" id="fetch-tip"></span>
      </label>
      <label>站点名称 *
        <input name="name" id="f-name" required value="<?= e($edit['name'] ?? '') ?>" placeholder="例：百度地图">
      </label>
      <label>图标地址（留空自动用名称首字）
        <input name="icon" id="f-icon" value="<?= e($edit['icon'] ?? '') ?>" placeholder="例：https://www.baidu.com/favicon.ico">
      </label>
      <label>分类
        <select name="category_id">
          <?php foreach ($cats as $cat): ?>
          <option value="<?= $cat['id'] ?>"<?= ($edit && $edit['category_id'] == $cat['id']) ? ' selected' : '' ?>>
            <?= e($cat['name']) ?>
          </option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>简介
        <input name="description" id="f-desc" value="<?= e($edit['description'] ?? '') ?>" placeholder="一句话介绍，自动获取时会填入网站 SEO 说明">
      </label>
      <label>标签
        <input name="tag" value="<?= e($edit['tag'] ?? '') ?>" placeholder="例：热门 / 推荐，可留空">
      </label>
      <label>备用网址
        <input name="url_backup" value="<?= e($edit['url_backup'] ?? '') ?>" placeholder="内网地址等，可留空">
      </label>
      <label>图标底色
        <input name="color" type="color" value="<?= e($edit['color'] ?? '#ffffff') ?>">
      </label>
      <label>排序（小在前）
        <input name="sort" type="number" value="<?= e($edit['sort'] ?? 0) ?>">
      </label>
      <label class="check">
        <input name="is_private" type="checkbox" value="1"<?= ($edit && $edit['is_private']) ? ' checked' : '' ?>>
        私有链接（仅登录后可见）
      </label>
      <div class="form-actions">
        <button type="submit"><?= $edit ? '保存修改' : '添加站点' ?></button>
        <?php if ($edit): ?><a class="btn-link cancel-edit" href="index.php?c=admin&tab=links">取消编辑</a><?php endif; ?>
      </div>
    </form>
  </section>
  <script>
  (function () {
    var btn = document.getElementById('fetch-btn');
    var tip = document.getElementById('fetch-tip');
    var urlInput = document.getElementById('f-url');
    var nameInput = document.getElementById('f-name');
    var iconInput = document.getElementById('f-icon');
    var descInput = document.getElementById('f-desc');
    function doFetch() {
      var url = urlInput.value.trim();
      if (!url) { tip.textContent = '请先填写网址'; tip.className = 'hint warn'; return; }
      btn.disabled = true;
      btn.textContent = '获取中…';
      tip.textContent = '';
      fetch('index.php?c=fetch&url=' + encodeURIComponent(url))
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (d.title) nameInput.value = d.title;
          if (d.icon) iconInput.value = d.icon;
          if (d.description) descInput.value = d.description;
          tip.textContent = d.message || '';
          tip.className = 'hint' + ((d.title && d.icon) ? ' ok' : ' warn');
        })
        .catch(function () {
          tip.textContent = '获取失败，请手动填写名称和图标';
          tip.className = 'hint warn';
        })
        .finally(function () {
          btn.disabled = false;
          btn.textContent = '自动获取';
        });
    }
    btn.addEventListener('click', doFetch);
    // 网址填好离开输入框、且名称还空着时，自动获取一次
    urlInput.addEventListener('blur', function () {
      if (urlInput.value.trim() && !nameInput.value.trim()) doFetch();
    });
  })();
  </script>
  <?php endif; ?>

  <?php if ($tab === 'links'): ?>
  <section class="panel">
    <h2>全部站点（<?= $totalLinks ?>）</h2>
    <form method="get" class="filter-bar">
      <input type="hidden" name="c" value="admin">
      <input type="hidden" name="tab" value="links">
      <select name="cat" onchange="this.form.submit()">
        <option value="0">全部分类</option>
        <?php foreach ($cats as $cat): ?>
        <option value="<?= $cat['id'] ?>"<?= $filterCat === (int)$cat['id'] ? ' selected' : '' ?>>
          <?= e($cat['name']) ?>
        </option>
        <?php endforeach; ?>
      </select>
      <input name="kw" value="<?= e($kw) ?>" placeholder="搜索名称 / 网址 / 简介">
      <select name="per_page" onchange="this.form.submit()" title="每页显示">
        <?php foreach ([10, 20, 30, 40, 50] as $n): ?>
        <option value="<?= $n ?>"<?= $perPage === $n ? ' selected' : '' ?>>每页 <?= $n ?> 个</option>
        <?php endforeach; ?>
      </select>
      <button type="submit">筛选</button>
      <?php if ($filterCat || $kw): ?><a href="index.php?c=admin&tab=links">清除筛选</a><?php endif; ?>
      <a class="add-link" href="index.php?c=admin&tab=add">＋ 添加站点</a>
    </form>
    <div class="view-toggle" role="tablist" aria-label="站点视图">
      <button type="button" data-view="table" class="active">表格</button>
      <button type="button" data-view="board">看板（按测活状态）</button>
    </div>
    <form method="post" id="batch-form">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="batch_links">
      <div class="batch-bar">
        <label><input type="checkbox" id="check-all"> 全选</label>
        <select name="to_category">
          <?php foreach ($cats as $cat): ?><option value="<?= $cat['id'] ?>"><?= e($cat['name']) ?></option><?php endforeach; ?>
        </select>
        <button type="submit" name="op" value="move">批量移动</button>
        <button type="submit" name="op" value="delete" class="danger"
                onclick="return confirm('删除勾选的站点？')">批量删除</button>
        <button type="button" id="check-all-alive">一键测活</button>
        <button type="button" id="cache-all-icons">图标缓存到本地</button>
        <span class="hint">按住行首 ☰ 拖拽排序</span>
      </div>
    </form>
    <table class="table" id="links-table">
      <tr><th></th><th></th><th>图标</th><th>名称</th><th>分类</th><th>网址</th><th>点击</th><th>操作</th></tr>
      <?php foreach ($links as $l): ?>
      <tr data-id="<?= $l['id'] ?>">
        <td><span class="drag-handle" title="按住拖拽排序">☰</span></td>
        <td><input type="checkbox" class="row-check" form="batch-form" name="ids[]" value="<?= $l['id'] ?>"></td>
        <td><?= icon_html($l) ?></td>
        <td><?= e($l['name']) ?><?= $l['is_private'] ? ' <span class="tag tag-private">私有</span>' : '' ?></td>
        <td><?= e($l['category_name']) ?></td>
        <td class="url-cell"><?= e($l['url']) ?></td>
        <td><?= (int)$l['clicks'] ?></td>
        <td class="ops"><span class="ops-inner">
          <a href="index.php?c=admin&edit=<?= $l['id'] ?>">编辑</a>
          <form method="post" onsubmit="return confirm('删除这个站点？')">
            <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="delete_link">
            <input type="hidden" name="id" value="<?= $l['id'] ?>">
            <button class="danger" type="submit">删除</button>
          </form></span>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$links): ?><tr><td colspan="8" class="empty-tip">没有符合条件的站点</td></tr><?php endif; ?>
    </table>
    <div class="board" id="links-board" hidden>
      <?php foreach (['alive' => '正常', 'unchecked' => '待检测', 'dead' => '失效'] as $colKey => $colName): ?>
      <div class="board-col board-<?= $colKey ?>"<?= $colKey === 'dead' ? ' id="board-dead"' : '' ?>>
        <div class="board-head"><strong><?= $colName ?></strong><em><?= count($boardCols[$colKey]) ?></em></div>
        <div class="board-cards">
          <?php foreach ($boardCols[$colKey] as $bl): ?>
          <article class="board-card" data-id="<?= (int)$bl['id'] ?>">
            <div class="board-card-main"><?= icon_html($bl) ?>
              <div class="board-card-text">
                <strong title="<?= e($bl['url']) ?>"><?= e($bl['name']) ?></strong>
                <small><?= e($bl['category_name']) ?> · 点击 <?= (int)$bl['clicks'] ?><?= !empty($bl['checked_at']) ? ' · ' . e(substr($bl['checked_at'], 0, 10)) : '' ?></small>
              </div>
            </div>
            <div class="board-ops">
              <a href="index.php?c=admin&edit=<?= (int)$bl['id'] ?>">编辑</a>
              <button type="button" class="board-check" data-id="<?= (int)$bl['id'] ?>">重新测活</button>
              <?php if ($colKey === 'dead'): ?>
              <form method="post" onsubmit="return confirm('删除这个失效站点？')">
                <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="delete_link">
                <input type="hidden" name="id" value="<?= (int)$bl['id'] ?>">
                <button class="danger" type="submit">删除</button>
              </form>
              <?php endif; ?>
            </div>
          </article>
          <?php endforeach; ?>
          <?php if (!$boardCols[$colKey]): ?><p class="board-empty">暂无</p><?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>

    <?php if ($totalPages > 1): ?>
    <nav class="pagination">
      <?php
      $qs = ['c' => 'admin', 'tab' => 'links', 'cat' => $filterCat, 'kw' => $kw, 'per_page' => $perPage];
      for ($i = 1; $i <= $totalPages; $i++):
          $qs['page'] = $i;
      ?>
      <a class="<?= $i === $page ? 'active' : '' ?>"
         href="index.php?<?= http_build_query($qs) ?>"><?= $i ?></a>
      <?php endfor; ?>
      <span class="page-info">第 <?= $page ?> / <?= $totalPages ?> 页</span>
    </nav>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($tab === 'cats'): ?>
  <section class="panel">
    <h2>分类管理</h2>
    <form method="post" class="inline-form">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="save_category">
      <span class="cat-icon-preview" id="cat-icon-preview"><?= svg_icon('grid') ?></span>
    <details class="icon-dropdown" id="icon-dropdown">
      <summary>选择分类图标 <span class="dropdown-arrow">▾</span></summary>
      <div class="icon-grid" id="icon-grid">
        <?php foreach (['search','users','play','code','cloud','briefcase','book','bag','wrench','music','game','news','wallet','home','plane','camera','monitor','phone','star','heart','globe','folder','cap','bike','car','map','compass','sun','coffee','gift','bell','mail','message','calendar','clock','database','server','shield','lock','image','headphones','cpu','wifi','download','eye','zap','flame','grid'] as $key): ?>
        <button type="button" class="icon-choice" data-icon="<?= $key ?>"><?= svg_icon($key) ?></button>
        <?php endforeach; ?>
      </div>
    </details>
      <input type="hidden" name="icon" id="cat-icon-input" value="grid">
    <input name="name" required placeholder="新分类名称，例：我的收藏">
      <input name="sort" type="number" value="0" title="排序">
      <button type="submit">添加分类</button>
    </form>
    <script>
    (function () {
      var grid = document.getElementById('icon-grid');
      var input = document.getElementById('cat-icon-input');
      var preview = document.getElementById('cat-icon-preview');
      var dropdown = document.getElementById('icon-dropdown');
      grid.querySelectorAll('.icon-choice').forEach(function (b) {
        b.addEventListener('click', function () {
          input.value = b.dataset.icon;
          preview.innerHTML = b.innerHTML;
          grid.querySelectorAll('.icon-choice').forEach(function (x) { x.classList.remove('picked'); });
          b.classList.add('picked');
          dropdown.removeAttribute('open');
        });
      });
    })();
    </script>
    <p class="hint">分类可拖拽排序。</p>
    <ul class="cat-list" id="cat-list">
      <?php foreach ($cats as $cat): ?>
      <li draggable="true" data-id="<?= $cat['id'] ?>">
        <form method="post" class="inline-form cat-edit">
          <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="action" value="save_category">
          <input type="hidden" name="id" value="<?= $cat['id'] ?>">
          <span class="cat-icon-preview dark"><?= category_icon($cat) ?></span>
          <input type="hidden" name="icon" value="<?= preg_match('/^[a-z]+$/', $cat['icon'] ?? '') ? e($cat['icon']) : '' ?>">
          <input name="name" value="<?= e($cat['name']) ?>" required>
          <input name="sort" type="number" value="<?= (int)$cat['sort'] ?>" title="排序">
          <button type="submit">保存</button>
        </form>
        <form method="post" onsubmit="return confirm('删除该分类及其全部站点？')">
          <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="action" value="delete_category">
          <input type="hidden" name="id" value="<?= $cat['id'] ?>">
          <button class="danger" type="submit">删除</button>
        </form>
      </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>

  <?php if ($tab === 'basic'): ?>
  <section class="panel">
    <h2>基本设置</h2>
    <form method="post" class="form-grid">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="save_basic">
      <label>网站名称
        <input name="site_name" value="<?= e($cfg['site_name']) ?>" placeholder="例：网站导航">
      </label>
      <label>网站图标地址（Logo，留空用默认图标）
        <input name="site_logo" value="<?= e($cfg['site_logo'] ?? '') ?>" placeholder="例：https://example.com/logo.png">
      </label>
      <label class="span2">网站简介
        <input name="site_desc" value="<?= e($cfg['site_desc']) ?>" placeholder="例：常用站点，一处直达">
      </label>
      <label>主题颜色
        <span class="url-row">
          <input name="theme_color" id="theme-color" type="color" value="<?= e($cfg['theme_color']) ?>">
        </span>
      </label>
      <label>预设配色
        <span class="preset-row">
          <?php foreach (['#20a53a' => '宝塔绿', '#1e88e5' => '天空蓝', '#fb8c00' => '活力橙',
                          '#e53935' => '中国红', '#00897b' => '松石青', '#3949ab' => '靛蓝'] as $hex => $label): ?>
          <button type="button" class="preset" title="<?= $label ?>"
                  style="background:<?= $hex ?> !important" data-color="<?= $hex ?>"></button>
          <?php endforeach; ?>
        </span>
      </label>
      <div class="span2 palette-field">
        <span class="palette-title">主题配色</span>
        <span class="palette-grid" id="palette-grid">
          <label class="palette-choice">
            <input type="radio" name="theme_palette" value="default"<?= ($cfg['theme_palette'] ?? 'default') === 'default' ? ' checked' : '' ?>>
            <span class="palette-swatches"><i id="default-palette-main" style="background:<?= e($cfg['theme_color']) ?>"></i><i style="background:#2c323b"></i></span>
            <span class="palette-name">默认配色</span>
            <small>保留现有主题颜色</small>
          </label>
          <?php foreach (theme_palettes() as $key => $palette): ?>
          <label class="palette-choice" data-main="<?= $palette[2] ?>" data-aux="<?= $palette[3] ?>"
                 data-accent="<?= $palette[4] ?>" data-sidebar="<?= $palette[5] ?>" data-bg="<?= $palette[6] ?>"
                 data-soft="<?= $palette[7] ?>" data-line="<?= $palette[8] ?>">
            <input type="radio" name="theme_palette" value="<?= $key ?>"<?= ($cfg['theme_palette'] ?? '') === $key ? ' checked' : '' ?>>
            <span class="palette-swatches"><i style="background:<?= $palette[2] ?>"></i><i style="background:<?= $palette[3] ?>"></i></span>
            <span class="palette-name"><?= $palette[0] ?> + <?= $palette[1] ?></span>
            <small><?= $palette[2] ?> / <?= $palette[3] ?></small>
          </label>
          <?php endforeach; ?>
        </span>
        <span class="hint">点选可即时预览，保存后前台、登录页和后台一起生效；切回「默认配色」会恢复上方主题颜色。</span>
      </div>
      <label>前台每排卡片数
        <select name="cards_per_row">
          <?php $cols = (int)($cfg['cards_per_row'] ?? 0); ?>
          <option value="0" <?= $cols === 0 ? 'selected' : '' ?>>自动（按屏幕宽度）</option>
          <?php for ($i = 2; $i <= 8; $i++): ?>
          <option value="<?= $i ?>" <?= $cols === $i ? 'selected' : '' ?>><?= $i ?> 个 / 排</option>
          <?php endfor; ?>
        </select>
      </label>
      <label>左侧栏字体大小
        <select name="sidebar_font">
          <?php $sf = (int)($cfg['sidebar_font'] ?? 12); ?>
          <?php for ($i = 12; $i <= 18; $i++): ?>
          <option value="<?= $i ?>" <?= $sf === $i ? 'selected' : '' ?>><?= $i ?>px<?= $i === 12 ? '（默认）' : '' ?></option>
          <?php endfor; ?>
        </select>
      </label>
      <label>卡片显示网址
        <span style="display:flex;align-items:center;gap:8px;height:30px">
          <input type="checkbox" name="show_host" value="1" style="width:auto;height:auto"
            <?= ($cfg['show_host'] ?? '1') !== '0' ? 'checked' : '' ?>> 勾选后卡片显示网址一行，不勾选则隐藏且图标缩小
        </span>
      </label>
      <div class="form-actions span2">
        <button type="submit">保存设置</button>
      </div>
    </form>
    <script>
    (function () {
      var root = document.documentElement;
      var colorInput = document.getElementById('theme-color');
      var defaultSwatch = document.getElementById('default-palette-main');
      function previewDefault() {
        root.removeAttribute('data-palette');
        root.style.setProperty('--green', colorInput.value);
        if (defaultSwatch) defaultSwatch.style.background = colorInput.value;
      }
      function previewPalette(choice) {
        if (!choice || choice.querySelector('input').value === 'default') {
          previewDefault();
          return;
        }
        root.dataset.palette = choice.querySelector('input').value;
        root.style.setProperty('--green', choice.dataset.accent);
        root.style.setProperty('--accent-text', choice.dataset.accent);
        root.style.setProperty('--palette-main', choice.dataset.main);
        root.style.setProperty('--palette-aux', choice.dataset.aux);
        root.style.setProperty('--palette-sidebar', choice.dataset.sidebar);
        root.style.setProperty('--palette-bg', choice.dataset.bg);
        root.style.setProperty('--palette-soft', choice.dataset.soft);
        root.style.setProperty('--palette-line', choice.dataset.line);
      }
      document.querySelectorAll('.palette-choice input').forEach(function (radio) {
        radio.addEventListener('change', function () {
          previewPalette(radio.closest('.palette-choice'));
        });
      });
      document.querySelectorAll('.preset').forEach(function (b) {
        b.addEventListener('click', function () {
          colorInput.value = b.dataset.color;
          document.querySelector('.palette-choice input[value="default"]').checked = true;
          previewDefault();
        });
      });
      colorInput.addEventListener('input', function () {
        document.querySelector('.palette-choice input[value="default"]').checked = true;
        previewDefault();
      });
    })();
    </script>
  </section>
  <?php endif; ?>

  <?php if ($tab === 'backup'): ?>
  <?php $lic = license_status(); if (!$lic[0] || !license_ok()): ?>
  <section class="panel">
    <h2>付费功能激活</h2>
    <p class="hint"><?php if ($lic[0]): ?>授权需要重新验证（旧版激活记录不完整或授权已变更），请重新填入激活码。<?php endif; ?>远程在线升级与远程备份为付费功能。填入激活码后绑当前域名
      <strong><?= e(license_current_domain()) ?></strong> 永久开放，重装同域名填同一激活码即可恢复。</p>
    <form method="post" class="inline-form">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="license_activate">
      <input type="hidden" name="back_tab" value="<?= e($tab) ?>">
      <input type="text" name="license_code" placeholder="粘贴激活码" required style="flex:1;min-width:260px">
      <button type="submit">激活</button>
      <a href="https://dzxp.me/product/AAB6DEC38181AEB7" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;height:30px;padding:0 14px;border:1px solid var(--green,#20a53a);border-radius:6px;color:var(--green,#20a53a);text-decoration:none;font-size:14px;white-space:nowrap">购买激活码 ¥19.9</a>
    </form>
  </section>
  <?php else: ?>
  <p class="notice">已激活：远程升级与远程备份已开放（授权域名 <?= e($lic[2]['domain'] ?? '') ?>）。</p>
  <?php endif; ?>
  <div class="sub-tabs" id="backup-tabs">
    <button type="button" class="active" data-btab="manual">手动备份 / 恢复</button>
    <button type="button" data-btab="import">导入书签</button>
    <button type="button" data-btab="schedule">定时在线备份</button>
  </div>
  <section class="panel" data-bpanel="manual">
    <h2>数据备份</h2>
    <p class="hint">当前数据库大小 <?= round($dbSize / 1024, 1) ?> KB，共 <?= $statCats ?> 个分类、<?= $statLinks ?> 个站点。</p>
    <div class="backup-actions">
      <a class="btn-link" href="index.php?c=backup&type=db">下载数据库备份（.db）</a>
      <a class="btn-link" href="index.php?c=backup&type=json">导出 JSON 备份</a>
    </div>
    <p class="hint">恢复方式：.db 文件直接覆盖服务器上的 <code>data/nav.db</code>；
      JSON 备份用下面的导入功能恢复（会覆盖现有分类和站点，管理员账号不受影响）。</p>
    <form method="post" enctype="multipart/form-data" class="inline-form"
          onsubmit="return confirm('导入会覆盖现有全部分类和站点，确定继续？')">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="import_json">
      <label class="file-picker"><span class="file-btn">选择文件</span><input type="file" name="backup_file" accept=".json,application/json" required hidden><span class="file-name">未选择任何文件</span></label>
      <button type="submit">导入 JSON 备份</button>
    </form>
    <h3>用 .db 文件恢复</h3>
    <p class="hint">选择之前下载的数据库备份（.db）上传恢复，分类、站点、设置、管理员账号会一并还原为备份时的状态。</p>
    <form method="post" enctype="multipart/form-data" class="inline-form"
          onsubmit="return confirm('恢复会覆盖当前全部数据，确定继续？（当前数据库会自动备份）')">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="restore_db">
      <label class="file-picker"><span class="file-btn">选择文件</span><input type="file" name="db_file" accept=".db" required hidden><span class="file-name">未选择任何文件</span></label>
      <button type="submit">恢复数据库</button>
    </form>
  </section>
  <section class="panel" data-bpanel="import" hidden>
    <h2>导入浏览器书签</h2>
    <p class="hint">在浏览器里导出书签为 HTML 文件后上传，文件夹自动变成分类，同名分类合并、重复网址跳过。</p>
    <form method="post" enctype="multipart/form-data" class="inline-form">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="import_bookmarks">
      <label class="file-picker"><span class="file-btn">选择文件</span><input type="file" name="bookmarks" accept=".html,.htm" required hidden><span class="file-name">未选择任何文件</span></label>
      <button type="submit">导入书签</button>
    </form>
  </section>
  <section class="panel" id="bk-panel" data-bpanel="schedule" hidden>
    <h2>定时在线备份</h2>
    <?php
      $bk = bk_settings($pdo);
      if (($bk['bk_token'] ?? '') === '') {
          $bk['bk_token'] = bin2hex(random_bytes(16));
          set_setting($pdo, 'bk_token', $bk['bk_token']);
      }
      $bkNext = bk_next_time($bk);
      $bkSecret = function ($key, $label, $placeholder = '') use ($bk) {
          $set = trim((string)$bk[$key]) !== '';
          echo '<label>' . e($label)
             . '<input name="' . $key . '" type="password" value="" readonly'
             . ' onfocus="this.removeAttribute(\'readonly\')" autocomplete="new-password"'
             . ' data-lpignore="true" data-1p-ignore placeholder="'
             . ($set ? '已设置（留空不修改）' : e($placeholder)) . '"></label>';
      };
      $bkText = function ($key, $label, $placeholder = '') use ($bk) {
          echo '<label>' . e($label) . '<input name="' . $key . '" value="'
             . e($bk[$key]) . '" placeholder="' . e($placeholder) . '" autocomplete="off"></label>';
      };
    ?>
    <div class="bk-status">
      <span>状态：<strong><?= $bk['bk_enabled'] === '1' ? '已启用' : '未启用' ?></strong>
        （<?= e(bk_target_label($bk['bk_target'])) ?>）</span>
      <span>上次备份：<?= (int)$bk['bk_last_attempt'] ? date('Y-m-d H:i:s', (int)$bk['bk_last_attempt']) : '从未' ?>
        <?php if ($bk['bk_last_status'] === 'ok'): ?><em class="bk-ok">成功</em>
        <?php elseif ($bk['bk_last_status'] === 'fail'): ?><em class="bk-fail">失败</em><?php endif; ?></span>
      <span>下次预计：<?= $bkNext ? date('Y-m-d H:i:s', $bkNext) : '—' ?></span>
    </div>
    <?php if ($bk['bk_last_msg'] !== ''): ?>
    <p class="hint <?= $bk['bk_last_status'] === 'fail' ? 'warn' : 'ok' ?>"><?= e($bk['bk_last_msg']) ?></p>
    <?php endif; ?>
    <ol class="timeline">
      <li><span class="tl-dot"></span><div><strong>上次尝试</strong>
        <p><?= (int)$bk['bk_last_attempt'] ? date('Y-m-d H:i:s', (int)$bk['bk_last_attempt']) : '从未' ?>
        <?php if ($bk['bk_last_status'] === 'ok'): ?><em class="bk-ok">成功</em>
        <?php elseif ($bk['bk_last_status'] === 'fail'): ?><em class="bk-fail">失败</em><?php endif; ?></p></div></li>
      <li><span class="tl-dot"></span><div><strong>上次成功</strong>
        <p><?= (int)($bk['bk_last_success'] ?? 0) ? date('Y-m-d H:i:s', (int)$bk['bk_last_success']) : '暂无成功记录' ?></p></div></li>
      <li><span class="tl-dot"></span><div><strong>下次计划</strong>
        <p><?= $bk['bk_enabled'] === '1' && $bkNext ? date('Y-m-d H:i:s', $bkNext) . '（每 ' . (int)$bk['bk_interval_days'] . ' 天，保留 ' . (int)$bk['bk_keep'] . ' 份，目标 ' . e(bk_target_label($bk['bk_target'])) . '）' : '未启用定时备份' ?></p></div></li>
    </ol>
    <form method="post" class="form-grid" id="bk-form">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <label>启用定时备份
        <span class="bk-check"><input type="checkbox" name="bk_enabled" value="1"
          <?= $bk['bk_enabled'] === '1' ? 'checked' : '' ?>> 到期自动备份（有人访问前台/后台时触发）</span>
      </label>
      <label>备份间隔
        <select name="bk_interval_days">
          <?php foreach ([1 => '每天', 3 => '每 3 天', 7 => '每周', 30 => '每月'] as $d => $label): ?>
          <option value="<?= $d ?>" <?= (int)$bk['bk_interval_days'] === $d ? 'selected' : '' ?>><?= $label ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>保留份数（超出自动清理旧备份）
        <input name="bk_keep" type="number" min="1" max="100" value="<?= e($bk['bk_keep']) ?>">
      </label>
      <label>备份内容
        <span class="bk-radio">
          <label><input type="radio" name="bk_content" value="db_icons"
            <?= $bk['bk_content'] !== 'db' ? 'checked' : '' ?>> 数据库 + 图标</label>
          <label><input type="radio" name="bk_content" value="db"
            <?= $bk['bk_content'] === 'db' ? 'checked' : '' ?>> 仅数据库</label>
        </span>
      </label>
      <label class="span2">备份目标
        <span class="bk-radio" id="bk-targets">
          <?php foreach (['r2' => 'Cloudflare R2（默认，免费额度内）', 'oss' => '阿里云 OSS',
                          'cos' => '腾讯云 COS', 'mail' => '邮箱', 'webdav' => 'WebDAV 网盘'] as $t => $label): ?>
          <label><input type="radio" name="bk_target" value="<?= $t ?>"
            <?= $bk['bk_target'] === $t ? 'checked' : '' ?>> <?= $label ?></label>
          <?php endforeach; ?>
        </span>
      </label>

      <div class="bk-target span2" data-target="r2">
        <div class="form-grid">
          <?php $bkText('bk_r2_account_id', 'Account ID', 'Cloudflare 账号 ID'); ?>
          <?php $bkText('bk_r2_bucket', 'Bucket', '如 nav-backup'); ?>
          <?php $bkSecret('bk_r2_access_key_id', 'AccessKey ID'); ?>
          <?php $bkSecret('bk_r2_secret', 'Secret Access Key'); ?>
          <?php $bkText('bk_r2_prefix', '路径前缀', 'nav-backup'); ?>
        </div>
      </div>
      <div class="bk-target span2" data-target="oss">
        <div class="form-grid">
          <?php $bkSecret('bk_oss_access_key_id', 'AccessKey ID'); ?>
          <?php $bkSecret('bk_oss_secret', 'AccessKey Secret'); ?>
          <?php $bkText('bk_oss_endpoint', 'Endpoint', '如 oss-cn-guangzhou.aliyuncs.com'); ?>
          <?php $bkText('bk_oss_bucket', 'Bucket'); ?>
          <?php $bkText('bk_oss_prefix', '路径前缀', 'nav-backup'); ?>
        </div>
      </div>
      <div class="bk-target span2" data-target="cos">
        <div class="form-grid">
          <?php $bkSecret('bk_cos_secret_id', 'SecretId'); ?>
          <?php $bkSecret('bk_cos_secret_key', 'SecretKey'); ?>
          <?php $bkText('bk_cos_region', 'Region', '如 ap-guangzhou'); ?>
          <?php $bkText('bk_cos_bucket', 'Bucket', '如 mybucket-1250000000'); ?>
          <?php $bkText('bk_cos_prefix', '路径前缀', 'nav-backup'); ?>
        </div>
      </div>
      <div class="bk-target span2" data-target="mail">
        <div class="form-grid">
          <?php $bkText('bk_mail_host', 'SMTP 服务器', '如 smtp.qq.com'); ?>
          <label>端口
            <input name="bk_mail_port" type="number" value="<?= e($bk['bk_mail_port']) ?>">
          </label>
          <label>加密方式
            <select name="bk_mail_encrypt">
              <?php foreach (['ssl' => 'SSL（465 端口）', 'tls' => 'TLS / STARTTLS（587 端口）', 'none' => '无加密'] as $v => $label): ?>
              <option value="<?= $v ?>" <?= $bk['bk_mail_encrypt'] === $v ? 'selected' : '' ?>><?= $label ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <?php $bkText('bk_mail_user', '邮箱账号', '如 you@qq.com'); ?>
          <?php $bkSecret('bk_mail_pass', '授权码 / 密码', '邮箱 SMTP 授权码'); ?>
          <?php $bkText('bk_mail_from', '发件人（留空同账号）'); ?>
          <?php $bkText('bk_mail_to', '收件人（多个用逗号分隔）'); ?>
        </div>
        <p class="hint">邮箱备份以附件发送 zip，无法自动清理旧邮件，请定期手动删除；保留份数只对本地副本生效。</p>
      </div>
      <div class="bk-target span2" data-target="webdav">
        <div class="form-grid">
          <?php $bkText('bk_dav_url', 'WebDAV 地址', '如 https://dav.jianguoyun.com/dav/'); ?>
          <?php $bkText('bk_dav_dir', '目录', 'nav-backup'); ?>
          <?php $bkText('bk_dav_user', '账号'); ?>
          <?php $bkSecret('bk_dav_pass', '密码 / 应用密码'); ?>
        </div>
      </div>

      <div class="form-actions span2">
        <button type="submit" name="action" value="save_backup">保存备份设置</button>
        <button type="submit" name="action" value="backup_test">测试连接</button>
        <button type="submit" name="action" value="backup_now"
          onclick="return confirm('立即执行一次备份？会先保存当前表单设置。')">立即备份</button>
      </div>
    </form>
    <h3>宝塔计划任务触发（可选，更准时）</h3>
    <p class="hint">在宝塔「计划任务」里建一个每天访问下面地址的任务（类型选「访问 URL」），
      到期才会真正备份，没到期访问不会重复备份。地址含密钥，不要外泄。</p>
    <div class="bk-trigger">
      <input id="bk-trigger-url" readonly value="<?= e(bk_trigger_url($bk)) ?>">
      <button type="button" id="bk-copy">复制地址</button>
      <form method="post" class="inline-form"
            onsubmit="return confirm('重置后旧触发地址立即失效，确定？')">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <button type="submit" name="action" value="backup_reset_token" class="danger">重置密钥</button>
      </form>
    </div>
    <p class="hint">备份包为 zip（nav.db<?= $bk['bk_content'] === 'db' ? '' : ' + icons/ 图标' ?>），
      本地同时留一份在 <code>data/backups/</code>。包内数据库已清除备份密钥与触发令牌，
      恢复后需重新填写本页配置；备份含私有链接与管理员密码哈希，请妥善保管。</p>
    <script>
    (function () {
      var radios = document.querySelectorAll('#bk-targets input[name=bk_target]');
      function show() {
        var cur = document.querySelector('#bk-targets input[name=bk_target]:checked');
        document.querySelectorAll('.bk-target').forEach(function (el) {
          el.style.display = cur && el.dataset.target === cur.value ? '' : 'none';
        });
      }
      radios.forEach(function (r) { r.addEventListener('change', show); });
      show();
      var copyBtn = document.getElementById('bk-copy');
      if (copyBtn) copyBtn.addEventListener('click', function () {
        var input = document.getElementById('bk-trigger-url');
        input.select();
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(input.value).then(function () { copyBtn.textContent = '已复制'; });
        } else if (document.execCommand('copy')) { copyBtn.textContent = '已复制'; }
        setTimeout(function () { copyBtn.textContent = '复制地址'; }, 2000);
      });
    })();
    </script>
  </section>
  <script>
  (function () {
    var tabs = document.querySelectorAll('#backup-tabs button');
    tabs.forEach(function (b) {
      b.addEventListener('click', function () {
        tabs.forEach(function (x) { x.classList.remove('active'); });
        b.classList.add('active');
        document.querySelectorAll('[data-bpanel]').forEach(function (el) {
          el.hidden = el.dataset.bpanel !== b.dataset.btab;
        });
      });
    });
  })();
  </script>
  <?php endif; ?>

  <?php if ($tab === 'upgrade'): ?>
  <?php $lic = license_status(); if (!$lic[0] || !license_ok()): ?>
  <section class="panel">
    <h2>付费功能激活</h2>
    <p class="hint"><?php if ($lic[0]): ?>授权需要重新验证（旧版激活记录不完整或授权已变更），请重新填入激活码。<?php endif; ?>远程在线升级与远程备份为付费功能。填入激活码后绑当前域名
      <strong><?= e(license_current_domain()) ?></strong> 永久开放，重装同域名填同一激活码即可恢复。</p>
    <form method="post" class="inline-form">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="license_activate">
      <input type="hidden" name="back_tab" value="<?= e($tab) ?>">
      <input type="text" name="license_code" placeholder="粘贴激活码" required style="flex:1;min-width:260px">
      <button type="submit">激活</button>
      <a href="https://dzxp.me/product/AAB6DEC38181AEB7" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;height:30px;padding:0 14px;border:1px solid var(--green,#20a53a);border-radius:6px;color:var(--green,#20a53a);text-decoration:none;font-size:14px;white-space:nowrap">购买激活码 ¥19.9</a>
    </form>
  </section>
  <?php else: ?>
  <p class="notice">已激活：远程升级与远程备份已开放（授权域名 <?= e($lic[2]['domain'] ?? '') ?>）。</p>
  <?php endif; ?>
  <section class="panel">
    <h2>在线升级</h2>
    <ol class="timeline">
      <li><span class="tl-dot"></span><div><strong>当前版本 v<?= e($appVersion) ?></strong>
        <p><?= $updateInfo ? '发现新版本 v' . e($updateInfo['version']) . ($updateInfo['notes'] ? '：' . e($updateInfo['notes']) : '') : '已是最新版本（每次打开后台自动检测）' ?></p></div></li>
      <li><span class="tl-dot"></span><div><strong>最近升级记录</strong>
        <p><?= $upgradeLogLast !== '' ? e($upgradeLogLast) : '暂无升级记录，升级后日志写入 data/upgrade.log' ?></p></div></li>
    </ol>
    <p class="hint">当前版本 v<?= e($appVersion) ?>。上传新版源码压缩包（zip），程序会自动覆盖更新，
      <strong>不会动你的数据库（data/）和配置文件（config.php）</strong>，
      升级前会自动把旧文件备份到 <code>data/backups/</code>，出问题可手动还原。</p>
    <?php if (!class_exists('ZipArchive')): ?>
    <p class="notice">服务器 PHP 未开启 zip 扩展，无法在线升级。请在宝塔 PHP 设置里安装 zip 扩展，或手动上传覆盖。</p>
    <?php else: ?>
    <form method="post" enctype="multipart/form-data" class="inline-form"
          onsubmit="return confirm('确定用这个压缩包升级？旧文件会自动备份。')">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="upgrade">
      <label class="file-picker"><span class="file-btn">选择文件</span><input type="file" name="upgrade_file" accept=".zip,application/zip" required hidden><span class="file-name">未选择任何文件</span></label>
      <button type="submit">上传并升级</button>
    </form>
    <p class="hint">压缩包结构：根目录直接包含 index.php，或只包含一个源码文件夹均可。</p>
    <h3>远程在线升级</h3>
    <p class="hint">源码仓库：<a href="https://gitee.com/ldtv/daohang" target="_blank" rel="noopener">gitee.com/ldtv/daohang</a></p>
    <?php if ($updateInfo): ?>
    <p class="notice update-notice">发现新版本 v<?= e($updateInfo['version']) ?>（当前 v<?= e($appVersion) ?>）<?= $updateInfo['notes'] ? '：' . e($updateInfo['notes']) : '' ?>，点下方按钮即可升级。</p>
    <?php else: ?>
    <p class="hint">当前已是最新版本 v<?= e($appVersion) ?>。每次打开后台会自动检测，有新版会在这里和左侧菜单提示。</p>
    <?php endif; ?>
    <form method="post" class="inline-form"
          onsubmit="return confirm('检查远程更新并在有新版时自动升级？旧文件会自动备份。')">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="upgrade_remote">
      <button type="submit"><?= $updateInfo ? '升级到 v' . e($updateInfo['version']) : '立即检查' ?></button>
    </form>
    <h3>方式二：从服务器本地文件升级（浏览器上传被防火墙拦截时用）</h3>
    <p class="hint">先用宝塔文件管理把新版 zip 传到站点根目录（或 <code>data/</code> 目录），
      再在下面填文件名点升级，全程不经过浏览器上传。升级过程会写日志到
      <code>data/upgrade.log</code>，中途断开时看日志最后一行就知道卡在哪一步。</p>
    <form method="post" class="inline-form"
          onsubmit="return confirm('确定用服务器上的这个压缩包升级？旧文件会自动备份。')">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="upgrade_local">
      <input name="local_file" required placeholder="如 导航源码.zip（只填文件名）">
      <button type="submit">从本地文件升级</button>
    </form>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($tab === 'settings'): ?>
  <section class="panel">
    <h2>修改管理员密码</h2>
    <form method="post" class="inline-form">
      <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="change_password">
      <input name="password" type="password" required minlength="6" placeholder="新密码（至少 6 位）">
      <button type="submit">修改密码</button>
    </form>
  </section>
  <?php endif; ?>
</main>
<script>
/* v1.4.23 后台六步：侧栏收起、流体高亮、快速搜索、看板切换 */
(function () {
  var body = document.body;
  try {
    if (localStorage.getItem('nav-admin-collapsed') === '1') body.classList.add('sb-collapsed');
  } catch (e) {}
  var toggle = document.getElementById('sb-toggle');
  if (toggle) toggle.addEventListener('click', function () {
    var on = body.classList.toggle('sb-collapsed');
    try { localStorage.setItem('nav-admin-collapsed', on ? '1' : '0'); } catch (e) {}
    setTimeout(function () { moveGlider(activeLink, false); }, 320);
  });

  var nav = document.getElementById('admin-nav');
  var glider = null, activeLink = null;
  function moveGlider(a, animate) {
    if (!glider) return;
    if (!a) { glider.style.opacity = '0'; return; }
    var nr = nav.getBoundingClientRect(), ar = a.getBoundingClientRect();
    if (animate === false) glider.style.transition = 'none';
    glider.style.width = ar.width + 'px';
    glider.style.height = ar.height + 'px';
    glider.style.transform = 'translate(' + (ar.left - nr.left + nav.scrollLeft) + 'px,'
      + (ar.top - nr.top + nav.scrollTop) + 'px)';
    glider.style.opacity = '1';
    if (animate === false) requestAnimationFrame(function () { glider.style.transition = ''; });
  }
  if (nav) {
    glider = document.createElement('span');
    glider.className = 'admin-glider';
    nav.insertBefore(glider, nav.firstChild);
    nav.classList.add('has-glider');
    activeLink = nav.querySelector('a.active');
    nav.querySelectorAll('a').forEach(function (a) {
      a.addEventListener('mouseenter', function () { moveGlider(a, true); });
      a.addEventListener('focus', function () { moveGlider(a, true); });
    });
    nav.addEventListener('mouseleave', function () { moveGlider(activeLink, true); });
    addEventListener('resize', function () { moveGlider(activeLink, false); });
    moveGlider(activeLink, false);
  }

  var quickData = <?= json_encode($quickLinks, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var qInput = document.getElementById('quick-search');
  var qBox = document.getElementById('quick-results');
  function renderQuick() {
    var kw = qInput.value.trim().toLowerCase();
    if (!kw) { qBox.hidden = true; qBox.innerHTML = ''; return; }
    var hits = quickData.filter(function (l) {
      return l.name.toLowerCase().indexOf(kw) !== -1
        || (l.category_name || '').toLowerCase().indexOf(kw) !== -1;
    }).slice(0, 8);
    qBox.innerHTML = hits.length ? hits.map(function (l) {
      var d = document.createElement('div');
      d.textContent = l.name;
      return '<a href="index.php?c=admin&edit=' + l.id + '"><strong>' + d.innerHTML
        + '</strong><small>' + (l.category_name || '') + '</small></a>';
    }).join('') : '<p class="quick-empty">无匹配站点</p>';
    qBox.hidden = false;
  }
  if (qInput && qBox) {
    qInput.addEventListener('input', renderQuick);
    qInput.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        var first = qBox.querySelector('a');
        if (first) location.href = first.href;
      } else if (e.key === 'Escape') { qBox.hidden = true; }
    });
    document.addEventListener('click', function (e) {
      if (!e.target.closest('.quick-search')) qBox.hidden = true;
    });
  }

  var board = document.getElementById('links-board');
  if (board) {
    var viewBtns = document.querySelectorAll('.view-toggle button');
    function setView(view) {
      var isBoard = view === 'board';
      board.hidden = !isBoard;
      ['batch-form', 'links-table'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) el.hidden = isBoard;
      });
      document.querySelectorAll('.pagination').forEach(function (el) { el.hidden = isBoard; });
      viewBtns.forEach(function (b) { b.classList.toggle('active', b.dataset.view === view); });
      try { localStorage.setItem('nav-links-view', view); } catch (e) {}
    }
    viewBtns.forEach(function (b) {
      b.addEventListener('click', function () { setView(b.dataset.view); });
    });
    var paramView = new URLSearchParams(location.search).get('view');
    var savedView = null;
    try { savedView = localStorage.getItem('nav-links-view'); } catch (e) {}
    setView(paramView === 'board' || paramView === 'table' ? paramView
      : (savedView === 'board' ? 'board' : 'table'));
    board.querySelectorAll('.board-check').forEach(function (btn) {
      btn.addEventListener('click', function () {
        btn.disabled = true;
        btn.textContent = '测活中…';
        fetch('index.php?c=check_one&id=' + btn.dataset.id)
          .then(function () { location.reload(); })
          .catch(function () { btn.disabled = false; btn.textContent = '重新测活'; });
      });
    });
  }
})();
</script>
<script>
document.querySelectorAll('.file-picker input[type=file]').forEach(function (input) {
  input.addEventListener('change', function () {
    var name = input.files.length ? input.files[0].name : '未选择任何文件';
    input.parentNode.querySelector('.file-name').textContent = name;
  });
});
</script>
<script>
/* v1.4.0 拖拽排序 / 全选 / 测活 / 图标缓存 */
(function () {
  function dragSort(container, itemSel, type) {
    if (!container) return;
    var dragEl = null;
    container.querySelectorAll(itemSel).forEach(function (el) {
      var handle = el.querySelector('.drag-handle');
      if (handle) {
        el.draggable = false;
        handle.addEventListener('mousedown', function () { el.draggable = true; });
        handle.addEventListener('mouseup', function () { el.draggable = false; });
      } else { el.draggable = true; }
      el.addEventListener('dragstart', function () { dragEl = el; el.classList.add('dragging'); });
      el.addEventListener('dragend', function () {
        el.classList.remove('dragging');
        var ids = Array.from(container.querySelectorAll(itemSel)).map(function (x) { return x.dataset.id; });
        var body = new URLSearchParams({ type: type, ids: ids.join(',') });
        fetch('index.php?c=sort', { method: 'POST', body: body });
      });
      el.addEventListener('dragover', function (e) {
        e.preventDefault();
        if (!dragEl || dragEl === el) return;
        var rect = el.getBoundingClientRect();
        var after = (e.clientY - rect.top) > rect.height / 2;
        container.insertBefore(dragEl, after ? el.nextSibling : el);
      });
    });
  }
  var table = document.getElementById('links-table');
  dragSort(table ? table.querySelector('tbody') || table : null, 'tr[data-id]', 'links');
  dragSort(document.getElementById('cat-list'), 'li[data-id]', 'cats');

  var checkAll = document.getElementById('check-all');
  if (checkAll) checkAll.addEventListener('change', function () {
    document.querySelectorAll('.row-check').forEach(function (c) { c.checked = checkAll.checked; });
  });

  function runBatch(btnId, endpoint, label) {
    var btn = document.getElementById(btnId);
    if (!btn) return;
    btn.addEventListener('click', function () {
      var rows = Array.from(document.querySelectorAll('#links-table tr[data-id]'));
      if (!rows.length) return;
      btn.disabled = true;
      var i = 0;
      function next() {
        if (i >= rows.length) { btn.textContent = label + '完成'; setTimeout(function(){location.reload();}, 800); return; }
        btn.textContent = label + ' ' + (i + 1) + '/' + rows.length;
        fetch('index.php?c=' + endpoint + '&id=' + rows[i].dataset.id)
          .then(function () { i++; next(); }).catch(function () { i++; next(); });
      }
      next();
    });
  }
  runBatch('check-all-alive', 'check_one', '测活');
  runBatch('cache-all-icons', 'cache_icon', '缓存图标');
})();
</script>

<?php if (is_admin() && empty(get_settings($pdo)['bulk_refresh_done'])): ?>
<div id="bulk-tip" style="position:fixed;right:18px;bottom:18px;z-index:99;background:#1f2d3d;color:#fff;
  padding:12px 18px;border-radius:10px;font-size:14px;box-shadow:0 8px 24px rgba(0,0,0,.25)">
  正在一键刷新全部卡片图标与简介…</div>
<script>
(function () {
  var tip = document.getElementById('bulk-tip');
  fetch('index.php?c=refresh_list').then(function (r) { return r.json(); }).then(function (d) {
    if (d.done || !d.ids.length) { tip.remove(); return; }
    var i = 0, total = d.ids.length;
    function next() {
      if (i >= total) {
        fetch('index.php?c=refresh_done').then(function () {
          tip.textContent = '全部卡片已刷新完成（底色白色、图标与简介已更新），刷新页面查看';
          setTimeout(function () { location.reload(); }, 1500);
        });
        return;
      }
      tip.textContent = '正在刷新卡片图标与简介 ' + (i + 1) + ' / ' + total + ' …';
      fetch('index.php?c=refresh_one&id=' + d.ids[i])
        .then(function () { i++; next(); })
        .catch(function () { i++; next(); });
    }
    next();
  }).catch(function () { tip.remove(); });
})();
</script>
<?php endif; ?>
</body>
</html>
    <?php
}

/* ---------------- 在线升级：zip 覆盖，保留 data/ 与 config.php ----------------
   两种来源：浏览器上传，或服务器本地文件（宝塔先把 zip 传到站点根目录/data/，
   后台填文件名升级，绕开浏览器上传被防火墙/WAF 拦截的情况）。
   每一步写 data/upgrade.log；请求中途断开时，日志最后一行即卡住的位置，
   完全没有新日志则说明请求没到达 PHP（多半被防火墙拦截）。 */
function upgrade_log(string $step): void
{
    $logDir = __DIR__ . '/data';
    if (is_dir($logDir) && is_writable($logDir)) {
        @file_put_contents($logDir . '/upgrade.log',
            date('Y-m-d H:i:s') . ' ' . $step . PHP_EOL, FILE_APPEND);
    }
}

function handle_upgrade_upload(): string
{
    if (!class_exists('ZipArchive')) {
        return '升级失败：服务器 PHP 未开启 zip 扩展';
    }
    $err = $_FILES['upgrade_file']['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err !== UPLOAD_ERR_OK || empty($_FILES['upgrade_file']['tmp_name'])) {
        $tips = [
            UPLOAD_ERR_INI_SIZE   => '文件超过 PHP 的 upload_max_filesize 限制',
            UPLOAD_ERR_FORM_SIZE  => '文件超过表单大小限制',
            UPLOAD_ERR_PARTIAL    => '文件只上传了一部分，网络中断',
            UPLOAD_ERR_NO_FILE    => '没有选择文件',
            UPLOAD_ERR_NO_TMP_DIR => '服务器缺少临时目录',
            UPLOAD_ERR_CANT_WRITE => '服务器临时目录不可写',
        ];
        return '升级失败：上传出错（' . ($tips[$err] ?? '错误码 ' . $err) . '）';
    }
    return handle_upgrade_from_zip($_FILES['upgrade_file']['tmp_name'], '浏览器上传');
}

function handle_upgrade_local(): string
{
    if (!class_exists('ZipArchive')) {
        return '升级失败：服务器 PHP 未开启 zip 扩展';
    }
    // 只接受文件名，不接受路径，防止读到站点目录之外的文件
    $name = basename(trim($_POST['local_file'] ?? ''));
    if ($name === '' || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
        return '升级失败：请填写 zip 文件名（只填文件名，如 导航源码.zip）';
    }
    foreach ([__DIR__, __DIR__ . '/data'] as $dir) {
        if (is_file($dir . '/' . $name)) {
            return handle_upgrade_from_zip($dir . '/' . $name, '本地文件 ' . $name);
        }
    }
    return '升级失败：站点根目录和 data/ 里都没找到 ' . $name
         . '，请先用宝塔文件管理把 zip 传到站点根目录，再回来点升级';
}

function handle_upgrade_from_zip(string $zipPath, string $sourceLabel): string
{
    $root = __DIR__;
    upgrade_log('开始升级（来源：' . $sourceLabel . '）');
    $tmpDir = $root . '/data/upgrade_tmp_' . date('YmdHis');
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        upgrade_log('失败：压缩包无法打开');
        return '升级失败：压缩包无法打开，请确认是 zip 格式';
    }
    // 安全检查：拒绝路径穿越条目
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = str_replace('\\', '/', $zip->getNameIndex($i));
        if (strpos($name, '..') !== false || strpos($name, '/') === 0
            || preg_match('#^[a-zA-Z]:/#', $name)) {
            $zip->close();
            upgrade_log('失败：压缩包包含不安全路径 ' . $name);
            return '升级失败：压缩包包含不安全路径，已拒绝';
        }
    }
    if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0775, true)) {
        $zip->close();
        upgrade_log('失败：无法创建临时目录 data/，多半是 data/ 权限不足');
        return '升级失败：无法在 data/ 下创建临时目录，请检查 data/ 目录权限（需可写）';
    }
    if (!$zip->extractTo($tmpDir)) {
        $zip->close();
        rrmdir($tmpDir);
        upgrade_log('失败：解压失败');
        return '升级失败：解压失败，请检查 data/ 目录权限和磁盘空间';
    }
    $zip->close();
    upgrade_log('解压完成');

    // 定位源码根目录：根目录有 index.php，或只有一个子文件夹且其中有 index.php
    $src = null;
    if (file_exists($tmpDir . '/index.php')) {
        $src = $tmpDir;
    } else {
        $scan = scandir($tmpDir);
        $entries = $scan ? array_values(array_diff($scan, ['.', '..'])) : [];
        if (count($entries) === 1 && is_dir($tmpDir . '/' . $entries[0])
            && file_exists($tmpDir . '/' . $entries[0] . '/index.php')) {
            $src = $tmpDir . '/' . $entries[0];
        }
    }
    if ($src === null) {
        rrmdir($tmpDir);
        upgrade_log('失败：压缩包里没找到 index.php');
        return '升级失败：压缩包里没找到 index.php，请确认是本程序的源码包';
    }

    // 备份将被覆盖的旧文件
    $backupDir = $root . '/data/backups';
    if (!is_dir($backupDir)) @mkdir($backupDir, 0775, true);
    $backupFile = $backupDir . '/before-upgrade-' . date('Ymd-His') . '.zip';
    $files = collect_files($src, $src);
    $bz = new ZipArchive();
    if ($bz->open($backupFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        foreach ($files as $rel) {
            if (is_upgrade_skip($rel)) continue;
            $old = $root . '/' . $rel;
            if (is_file($old)) $bz->addFile($old, $rel);
        }
        $bz->close();
        upgrade_log('旧文件已备份到 data/backups/' . basename($backupFile));
    } else {
        upgrade_log('警告：备份文件创建失败，继续升级');
    }

    // 覆盖更新（跳过 data/ 与 config.php）；index.php 最后覆盖，
    // 每个文件先写临时文件再 rename，避免中途断开留下半截文件
    $ordered = [];
    foreach ($files as $rel) {
        if (!is_upgrade_skip($rel) && $rel !== 'index.php') $ordered[] = $rel;
    }
    if (in_array('index.php', $files, true)) $ordered[] = 'index.php';
    $updated = 0;
    $failed = [];
    foreach ($ordered as $rel) {
        $dest = $root . '/' . $rel;
        $dir = dirname($dest);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $tmpFile = $dest . '.upgrade-tmp';
        if (@copy($src . '/' . $rel, $tmpFile) && @rename($tmpFile, $dest)) {
            $updated++;
        } else {
            @unlink($tmpFile);
            $failed[] = $rel;
        }
    }
    rrmdir($tmpDir);
    if (function_exists('opcache_reset')) @opcache_reset();

    $versionFile = $root . '/version.txt';
    $newVersion = file_exists($versionFile)
        ? ltrim(trim(file_get_contents($versionFile)), 'vV') : '?';
    upgrade_log('升级完成：更新 ' . $updated . ' 个文件，版本 v' . $newVersion
        . ($failed ? '，失败：' . implode('、', $failed) : ''));
    $msg = "升级成功：已更新 {$updated} 个文件，当前版本 v{$newVersion}。"
         . '旧文件备份在 data/backups/' . basename($backupFile) . '，请刷新页面查看。';
    if ($failed) {
        $msg .= '注意：以下文件覆盖失败（多半是权限问题）：' . implode('、', $failed);
    }
    return $msg;
}

function is_upgrade_skip(string $rel): bool
{
    $rel = str_replace('\\', '/', $rel);
    return $rel === 'config.php' || strpos($rel, 'data/') === 0;
}

function collect_files(string $dir, string $base): array
{
    $out = [];
    $scan = scandir($dir);
    if ($scan === false) return $out;
    foreach ($scan as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $path = $dir . '/' . $entry;
        if (is_dir($path)) {
            $out = array_merge($out, collect_files($path, $base));
        } else {
            $out[] = ltrim(str_replace($base, '', $path), '/');
        }
    }
    return $out;
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $path = $dir . '/' . $entry;
        is_dir($path) ? rrmdir($path) : unlink($path);
    }
    rmdir($dir);
}



/* 拉更新清单：R2 第一优先，Gitee/jsDelivr/GitHub raw 兜底 */
function fetch_update_manifest(): ?array
{
    $urls = [
        'https://img.sdjy.eu.org/Online-Update/daohang/version.json',
        'https://gitee.com/ldtv/daohang/raw/main/version.json',
        'https://cdn.jsdelivr.net/gh/ldpc520/daohang@main/version.json',
        'https://raw.githubusercontent.com/ldpc520/daohang/main/version.json',
    ];
    foreach ($urls as $u) {
        $json = http_get($u . '?t=' . time());
        if ($json === null) continue;
        $m = json_decode($json, true);
        if (is_array($m) && !empty($m['version'])) return $m;
    }
    return null;
}

/* ---------------- 远程在线升级：拉清单 → 比版本 → 下载 zip → 校验 → 升级 ---------------- */
function handle_upgrade_remote(PDO $pdo): string
{
    $m = fetch_update_manifest();
    if ($m === null) return '远程升级失败：更新清单拉取不到（CDN 与 GitHub 都连不上），请稍后再试';
    if (!is_array($m) || empty($m['version']) || empty($m['url'])) {
        return '远程升级失败：清单格式不对，需要包含 version 和 url';
    }
    $versionFile = __DIR__ . '/version.txt';
    $current = file_exists($versionFile) ? ltrim(trim(file_get_contents($versionFile)), 'vV') : '0';
    $latest = ltrim(trim($m['version']), 'vV');
    if (version_compare($latest, $current, '<=')) {
        return "已是最新版本 v{$current}（远程清单版本 v{$latest}），无需升级";
    }
    if (!preg_match('#^https?://#i', $m['url'])) {
        return '远程升级失败：清单里的下载地址不合法';
    }
    // 下载 zip 到 data/
    // 多源依次尝试: 清单地址（R2）→ R2 版本包 → GitHub 加速镜像 → GitHub 直连 → Gitee
    $zipData = null;
    foreach (array_unique([
        $m['url'],
        'https://img.sdjy.eu.org/Online-Update/daohang/daohang-v' . $latest . '.zip',
        'https://gh-proxy.com/https://github.com/ldpc520/daohang/archive/refs/heads/main.zip',
        'https://ghfast.top/https://github.com/ldpc520/daohang/archive/refs/heads/main.zip',
        'https://github.com/ldpc520/daohang/archive/refs/heads/main.zip',
        'https://gitee.com/ldtv/daohang/repository/archive/main.zip',
    ]) as $src) {
        $zipData = http_get($src);
        if ($zipData !== null && substr($zipData, 0, 2) === 'PK') break;
    }
    if ($zipData === null || substr($zipData, 0, 2) !== 'PK' || strlen($zipData) < 1000) {
        return '远程升级失败：新版压缩包下载失败';
    }
    if (!empty($m['sha256']) && !hash_equals(strtolower($m['sha256']), hash('sha256', $zipData))) {
        return '远程升级失败：压缩包校验和不匹配，已放弃升级（文件可能损坏或被篡改）';
    }
    $tmpZip = __DIR__ . '/data/remote-upgrade-' . $latest . '.zip';
    if (file_put_contents($tmpZip, $zipData) === false) {
        return '远程升级失败：无法写入 data/ 目录，请检查权限';
    }
    $msg = handle_upgrade_from_zip($tmpZip, '远程下载 v' . $latest);
    @unlink($tmpZip);
    if (!empty($m['notes'])) $msg .= ' 更新说明：' . $m['notes'];
    return $msg;
}


/* 自动检测远程新版本：每次打开后台实时检测，不做定时任务 */
function check_remote_update(PDO $pdo): ?array
{
    $m = fetch_update_manifest();
    if ($m === null) return null;
    $versionFile = __DIR__ . '/version.txt';
    $current = file_exists($versionFile) ? ltrim(trim(file_get_contents($versionFile)), 'vV') : '0';
    $latest = ltrim($m['version'], 'vV');
    if (!version_compare($latest, $current, '>')) return null;
    return ['version' => $latest, 'notes' => $m['notes'] ?? ''];
}


/* ---------------- 测活 / 数据库暴露自检 / 书签导入 / 图标本地缓存 ---------------- */
function check_url_alive(string $url): bool
{
    if (!function_exists('curl_init')) return http_get($url) !== null;
    $paused = session_pause();
    try {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124 Safari/537.36',
    ]);
    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($code === 405 || $code === 403) { // 有些站拒 HEAD/爬虫, 再 GET 一次
        return http_get($url) !== null;
    }
    return $code >= 200 && $code < 400;
    } finally {
        session_resume($paused);
    }
}

function check_db_exposed(): ?bool
{
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === '') return null;
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $dir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
    $url = $scheme . '://' . $host . $dir . '/data/nav.db';
    if (!function_exists('curl_init')) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => false, CURLOPT_RANGE => '0-15',
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($body === false) return null;
    return $code === 200 && strpos($body, 'SQLite format 3') === 0;
}

function import_bookmarks(PDO $pdo): string
{
    if (empty($_FILES['bookmarks']['tmp_name']) || !is_uploaded_file($_FILES['bookmarks']['tmp_name'])) {
        return '书签导入失败：没有收到文件';
    }
    $html = file_get_contents($_FILES['bookmarks']['tmp_name']);
    if ($html === false || stripos($html, '<A ') === false) {
        return '书签导入失败：文件里没有找到书签链接，请确认是浏览器导出的书签 HTML';
    }
    $catStmt = $pdo->prepare('SELECT id FROM categories WHERE name = ?');
    $catIns = $pdo->prepare('INSERT INTO categories (name, icon, sort) VALUES (?, ?, ?)');
    $linkExists = $pdo->prepare('SELECT COUNT(*) FROM links WHERE url = ?');
    $linkIns = $pdo->prepare(
        "INSERT INTO links (category_id, name, url, icon, color, description, sort)
         VALUES (?, ?, ?, ?, '#ffffff', '', ?)");
    $currentCat = '导入书签';
    $added = 0; $skipped = 0; $sort = 1000;
    $pdo->beginTransaction();
    try {
        foreach (preg_split('/\r\n|\r|\n/', $html) as $line) {
            if (preg_match('/<H3[^>]*>(.*?)<\/H3>/i', $line, $m)) {
                $currentCat = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')) ?: '导入书签';
                continue;
            }
            if (preg_match('/<A\s+HREF="([^"]+)"[^>]*>(.*?)<\/A>/i', $line, $m)) {
                $url = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
                $name = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES, 'UTF-8'));
                if (!preg_match('#^https?://#i', $url) || $name === '') { $skipped++; continue; }
                $linkExists->execute([$url]);
                if ((int)$linkExists->fetchColumn() > 0) { $skipped++; continue; }
                $catStmt->execute([$currentCat]);
                $catId = $catStmt->fetchColumn();
                if ($catId === false) {
                    $catIns->execute([$currentCat, 'grid', 100]);
                    $catId = $pdo->lastInsertId();
                }
                $host = parse_url($url, PHP_URL_HOST);
                $icon = $host ? 'https://icons.duckduckgo.com/ip3/' . $host . '.ico' : '';
                $linkIns->execute([$catId, mb_substr($name, 0, 60, 'UTF-8'), $url, $icon, $sort++]);
                $added++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return '书签导入失败：' . $e->getMessage();
    }
    return "书签导入完成：新增 {$added} 个，跳过 {$skipped} 个（重复或无效）";
}

/* 图标缓存到站点根目录 icons/ 独立文件夹, 返回本地相对路径 */
function cache_icon_local(array $link): string
{
    $dir = __DIR__ . '/icons';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $host = parse_url($link['url'], PHP_URL_HOST) ?: ('link' . $link['id']);
    $candidates = [];
    if (!empty($link['icon']) && preg_match('#^https?://#i', $link['icon'])) $candidates[] = $link['icon'];
    $candidates[] = 'https://icons.duckduckgo.com/ip3/' . $host . '.ico';
    $candidates[] = 'https://' . $host . '/favicon.ico';
    foreach (array_unique($candidates) as $src) {
        $data = http_get($src);
        if ($data === null || strlen($data) < 100) continue;
        $ext = 'png';
        if (substr($data, 0, 4) === "\x00\x00\x01\x00") $ext = 'ico';
        elseif (substr($data, 0, 2) === "\xff\xd8") $ext = 'jpg';
        elseif (stripos(substr($data, 0, 200), '<svg') !== false) $ext = 'svg';
        elseif (substr($data, 0, 4) !== "\x89PNG" && substr($data, 0, 3) !== 'GIF') continue;
        $name = preg_replace('/[^a-z0-9.-]/i', '_', $host) . '.' . $ext;
        if (file_put_contents($dir . '/' . $name, $data) !== false) {
            return 'icons/' . $name;
        }
    }
    return '';
}
