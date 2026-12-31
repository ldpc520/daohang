<?php
// 定时在线备份：对象存储（R2/OSS/COS）/ 邮箱（SMTP 附件）/ WebDAV
// 配置存 SQLite settings 表（bk_ 前缀）；备份包内的数据库副本会清除备份密钥。

function bk_defaults(): array
{
    return [
        'bk_enabled' => '0', 'bk_interval_days' => '1', 'bk_keep' => '7',
        'bk_content' => 'db_icons', 'bk_target' => 'r2',
        'bk_last_attempt' => '0', 'bk_last_success' => '0',
        'bk_last_status' => '', 'bk_last_msg' => '', 'bk_token' => '',
        'bk_r2_account_id' => '', 'bk_r2_access_key_id' => '', 'bk_r2_secret' => '',
        'bk_r2_bucket' => '', 'bk_r2_prefix' => 'nav-backup',
        'bk_oss_access_key_id' => '', 'bk_oss_secret' => '', 'bk_oss_endpoint' => '',
        'bk_oss_bucket' => '', 'bk_oss_prefix' => 'nav-backup',
        'bk_cos_secret_id' => '', 'bk_cos_secret_key' => '', 'bk_cos_region' => '',
        'bk_cos_bucket' => '', 'bk_cos_prefix' => 'nav-backup',
        'bk_mail_host' => '', 'bk_mail_port' => '465', 'bk_mail_encrypt' => 'ssl',
        'bk_mail_user' => '', 'bk_mail_pass' => '', 'bk_mail_from' => '', 'bk_mail_to' => '',
        'bk_dav_url' => '', 'bk_dav_user' => '', 'bk_dav_pass' => '', 'bk_dav_dir' => 'nav-backup',
    ];
}

function bk_secret_keys(): array
{
    return ['bk_r2_access_key_id', 'bk_r2_secret', 'bk_oss_access_key_id', 'bk_oss_secret',
        'bk_cos_secret_id', 'bk_cos_secret_key', 'bk_mail_pass', 'bk_dav_pass', 'bk_token'];
}

function bk_settings(PDO $pdo): array
{
    return array_merge(bk_defaults(), get_settings($pdo));
}

function bk_target_label(string $t): string
{
    return ['r2' => 'Cloudflare R2', 'oss' => '阿里云 OSS', 'cos' => '腾讯云 COS',
        'mail' => '邮箱', 'webdav' => 'WebDAV'][$t] ?? $t;
}

function bk_required(array $s): array
{
    $map = [
        'r2' => ['bk_r2_account_id' => 'R2 Account ID', 'bk_r2_access_key_id' => 'R2 AccessKey ID',
            'bk_r2_secret' => 'R2 Secret', 'bk_r2_bucket' => 'R2 Bucket'],
        'oss' => ['bk_oss_access_key_id' => 'OSS AccessKey ID', 'bk_oss_secret' => 'OSS AccessKey Secret',
            'bk_oss_endpoint' => 'OSS Endpoint', 'bk_oss_bucket' => 'OSS Bucket'],
        'cos' => ['bk_cos_secret_id' => 'COS SecretId', 'bk_cos_secret_key' => 'COS SecretKey',
            'bk_cos_region' => 'COS Region', 'bk_cos_bucket' => 'COS Bucket'],
        'mail' => ['bk_mail_host' => 'SMTP 服务器', 'bk_mail_user' => '邮箱账号',
            'bk_mail_pass' => '邮箱授权码/密码', 'bk_mail_to' => '收件人'],
        'webdav' => ['bk_dav_url' => 'WebDAV 地址', 'bk_dav_user' => 'WebDAV 账号', 'bk_dav_pass' => 'WebDAV 密码'],
    ];
    $missing = [];
    foreach ($map[$s['bk_target']] ?? [] as $k => $label) {
        if (trim((string)($s[$k] ?? '')) === '') $missing[] = $label;
    }
    return $missing;
}

/** 把后台表单合并进设置（密钥留空=不修改）；$persist 时写入 settings 表 */
function bk_apply_form(PDO $pdo, bool $persist): array
{
    $s = bk_settings($pdo);
    $s['bk_enabled'] = isset($_POST['bk_enabled']) ? '1' : '0';
    $interval = (int)($_POST['bk_interval_days'] ?? 1);
    $s['bk_interval_days'] = (string)(in_array($interval, [1, 3, 7, 30], true) ? $interval : 1);
    $s['bk_keep'] = (string)max(1, min(100, (int)($_POST['bk_keep'] ?? 7)));
    $s['bk_content'] = ($_POST['bk_content'] ?? '') === 'db' ? 'db' : 'db_icons';
    $target = $_POST['bk_target'] ?? 'r2';
    $s['bk_target'] = in_array($target, ['r2', 'oss', 'cos', 'mail', 'webdav'], true) ? $target : 'r2';
    $plain = ['bk_r2_account_id', 'bk_r2_bucket', 'bk_r2_prefix', 'bk_oss_endpoint', 'bk_oss_bucket',
        'bk_oss_prefix', 'bk_cos_region', 'bk_cos_bucket', 'bk_cos_prefix', 'bk_mail_host',
        'bk_mail_port', 'bk_mail_encrypt', 'bk_mail_user', 'bk_mail_from', 'bk_mail_to',
        'bk_dav_url', 'bk_dav_user', 'bk_dav_dir'];
    foreach ($plain as $k) {
        if (isset($_POST[$k])) $s[$k] = trim((string)$_POST[$k]);
    }
    if (!in_array($s['bk_mail_encrypt'], ['ssl', 'tls', 'none'], true)) $s['bk_mail_encrypt'] = 'ssl';
    $port = (int)$s['bk_mail_port'];
    $s['bk_mail_port'] = (string)($port > 0 && $port < 65536 ? $port : 465);
    foreach (bk_secret_keys() as $k) {
        if ($k === 'bk_token') continue;
        $v = (string)($_POST[$k] ?? '');
        // 浏览器自动填充的掩码/占位文字不算新密钥
        if ($v !== '' && !preg_match('/^[•·*]{4,}$/u', $v)) $s[$k] = trim($v);
    }
    if ($persist) {
        foreach (bk_defaults() as $k => $_) {
            if (strpos($k, 'bk_last_') === 0) continue;
            set_setting($pdo, $k, (string)$s[$k]);
        }
    }
    return $s;
}

function bk_log(array $cfg, string $msg): void
{
    $dir = dirname($cfg['db_path']);
    if (is_dir($dir) && is_writable($dir)) {
        $f = $dir . '/backup.log';
        if (file_exists($f) && filesize($f) > 512 * 1024) @file_put_contents($f, '');
        @file_put_contents($f, date('Y-m-d H:i:s') . ' ' . $msg . PHP_EOL, FILE_APPEND);
    }
}

function bk_http(string $method, string $url, array $headers = [], ?string $body = null,
                 int $timeout = 30): array
{
    // 手动备份/测试连接联网期间释放 session 锁；自动备份 shutdown 阶段
    // session 已关闭，session_pause 返回 false、不会凭空重开
    $paused = session_pause();
    try {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return ['code' => $code, 'body' => (string)$resp, 'error' => $err];
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers),
        'content' => $body ?? '', 'timeout' => $timeout, 'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) $code = (int)$m[1];
    }
    return ['code' => $code, 'body' => (string)$resp,
        'error' => $resp === false ? '请求失败（服务器未开启 curl 扩展）' : ''];
    } finally {
        session_resume($paused);
    }
}

function bk_encode_path(string $path): string
{
    return implode('/', array_map('rawurlencode', explode('/', $path)));
}

function bk_prefix(array $s, string $target): string
{
    $p = trim((string)($s['bk_' . $target . '_prefix'] ?? ''), " \t/");
    return $p === '' ? '' : $p . '/';
}

function bk_err_text(array $r, string $what): string
{
    if ($r['error'] !== '') return $what . '失败：' . $r['error'];
    $snippet = trim(preg_replace('/\s+/', ' ', strip_tags($r['body'])));
    if (preg_match('/<Code>([^<]+)<\/Code>/', $r['body'], $m)) $snippet = $m[1];
    elseif (preg_match('/<Message>([^<]+)<\/Message>/', $r['body'], $m)) $snippet = $m[1];
    return $what . '失败（HTTP ' . $r['code'] . '）' . ($snippet !== '' ? '：' . mb_substr($snippet, 0, 160) : '');
}

/* ---------------- 对象存储：R2 (S3 SigV4) ---------------- */
function bk_r2_request(array $s, string $method, string $key, ?string $body = null,
                       array $query = []): array
{
    $host = trim($s['bk_r2_account_id']) . '.r2.cloudflarestorage.com';
    $path = '/' . trim($s['bk_r2_bucket']) . ($key !== '' ? '/' . bk_encode_path($key) : '');
    ksort($query);
    $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $now = gmdate('Ymd\THis\Z');
    $date = gmdate('Ymd');
    $payloadHash = hash('sha256', $body ?? '');
    $canonHeaders = "host:$host\nx-amz-content-sha256:$payloadHash\nx-amz-date:$now\n";
    $signed = 'host;x-amz-content-sha256;x-amz-date';
    $canon = "$method\n$path\n$qs\n$canonHeaders\n$signed\n$payloadHash";
    $scope = "$date/auto/s3/aws4_request";
    $toSign = "AWS4-HMAC-SHA256\n$now\n$scope\n" . hash('sha256', $canon);
    $k = hash_hmac('sha256', $date, 'AWS4' . trim($s['bk_r2_secret']), true);
    $k = hash_hmac('sha256', 'auto', $k, true);
    $k = hash_hmac('sha256', 's3', $k, true);
    $k = hash_hmac('sha256', 'aws4_request', $k, true);
    $sig = hash_hmac('sha256', $toSign, $k);
    $headers = [
        "x-amz-content-sha256: $payloadHash", "x-amz-date: $now",
        'Authorization: AWS4-HMAC-SHA256 Credential=' . trim($s['bk_r2_access_key_id'])
            . "/$scope, SignedHeaders=$signed, Signature=$sig",
    ];
    if ($body !== null) $headers[] = 'Content-Type: application/zip';
    return bk_http($method, "https://$host$path" . ($qs !== '' ? "?$qs" : ''), $headers, $body);
}

/* ---------------- 对象存储：阿里云 OSS (V1 签名) ---------------- */
function bk_oss_request(array $s, string $method, string $key, ?string $body = null,
                        array $query = []): array
{
    $endpoint = preg_replace('#^https?://#', '', trim($s['bk_oss_endpoint']));
    $endpoint = rtrim($endpoint, '/');
    $bucket = trim($s['bk_oss_bucket']);
    $host = strpos($endpoint, $bucket . '.') === 0 ? $endpoint : $bucket . '.' . $endpoint;
    $date = gmdate('D, d M Y H:i:s \G\M\T');
    $ctype = $body !== null ? 'application/zip' : '';
    $resource = '/' . $bucket . ($key !== '' ? '/' . $key : '/');
    $toSign = "$method\n\n$ctype\n$date\n$resource";
    $sig = base64_encode(hash_hmac('sha1', $toSign, trim($s['bk_oss_secret']), true));
    $headers = ["Date: $date", 'Authorization: OSS ' . trim($s['bk_oss_access_key_id']) . ':' . $sig];
    if ($ctype !== '') $headers[] = "Content-Type: $ctype";
    $url = "https://$host" . ($key !== '' ? '/' . bk_encode_path($key) : '/');
    if ($query) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    return bk_http($method, $url, $headers, $body);
}

/* ---------------- 对象存储：腾讯云 COS (v5 签名) ---------------- */
function bk_cos_request(array $s, string $method, string $key, ?string $body = null,
                        array $query = []): array
{
    $bucket = trim($s['bk_cos_bucket']);
    $host = $bucket . '.cos.' . trim($s['bk_cos_region']) . '.myqcloud.com';
    $path = '/' . bk_encode_path($key);
    $start = time() - 60;
    $end = time() + 3600;
    $keyTime = "$start;$end";
    $signKey = hash_hmac('sha1', $keyTime, trim($s['bk_cos_secret_key']));
    ksort($query);
    $paramList = implode(';', array_map('strtolower', array_keys($query)));
    $paramPairs = [];
    foreach ($query as $k => $v) $paramPairs[] = strtolower($k) . '=' . rawurlencode((string)$v);
    $httpString = strtolower($method) . "\n$path\n" . implode('&', $paramPairs) . "\nhost=$host\n";
    $toSign = "sha1\n$keyTime\n" . sha1($httpString) . "\n";
    $sig = hash_hmac('sha1', $toSign, $signKey);
    $auth = 'q-sign-algorithm=sha1&q-ak=' . trim($s['bk_cos_secret_id'])
        . "&q-sign-time=$keyTime&q-key-time=$keyTime&q-header-list=host"
        . "&q-url-param-list=$paramList&q-signature=$sig";
    $headers = ["Authorization: $auth"];
    if ($body !== null) $headers[] = 'Content-Type: application/zip';
    $url = "https://$host$path";
    if ($query) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    return bk_http($method, $url, $headers, $body);
}

function bk_storage_request(array $s, string $method, string $key, ?string $body = null,
                            array $query = []): array
{
    if ($s['bk_target'] === 'oss') return bk_oss_request($s, $method, $key, $body, $query);
    if ($s['bk_target'] === 'cos') return bk_cos_request($s, $method, $key, $body, $query);
    return bk_r2_request($s, $method, $key, $body, $query);
}

function bk_parse_keys(string $xml): array
{
    $keys = [];
    if (preg_match_all('/<Key>([^<]+)<\/Key>/', $xml, $m)) {
        foreach ($m[1] as $k) $keys[] = html_entity_decode($k, ENT_XML1, 'UTF-8');
    }
    return $keys;
}

/** 对象存储：上传 + 清理超额旧备份，返回 [ok, msg] */
function bk_upload_storage(array $s, string $zipPath, string $fileName): array
{
    $prefix = bk_prefix($s, $s['bk_target']);
    $key = $prefix . $fileName;
    $body = file_get_contents($zipPath);
    $r = bk_storage_request($s, 'PUT', $key, $body);
    if (!in_array($r['code'], [200, 201, 204], true)) return [false, bk_err_text($r, '上传到' . bk_target_label($s['bk_target']))];
    // 清理：列前缀下备份，保留最新 keep 份
    $keep = max(1, (int)$s['bk_keep']);
    $q = $s['bk_target'] === 'r2'
        ? ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => '1000']
        : ['prefix' => $prefix, 'max-keys' => '1000'];
    $lr = bk_storage_request($s, 'GET', '', null, $q);
    $cleanMsg = '';
    if ($lr['code'] === 200) {
        $keys = array_filter(bk_parse_keys($lr['body']), function ($k) {
            return preg_match('/nav-backup-\d{8}-\d{6}\.zip$/', $k);
        });
        sort($keys);
        $excess = array_slice($keys, 0, max(0, count($keys) - $keep));
        $deleted = 0;
        foreach ($excess as $old) {
            $dr = bk_storage_request($s, 'DELETE', $old);
            if (in_array($dr['code'], [200, 204], true)) $deleted++;
        }
        if ($deleted) $cleanMsg = "，已清理 $deleted 份旧备份";
    } else {
        $cleanMsg = '（旧备份清理失败：' . bk_err_text($lr, '列表') . '）';
    }
    return [true, '已上传到 ' . bk_target_label($s['bk_target']) . '：' . $key . $cleanMsg];
}

function bk_test_storage(array $s): array
{
    $prefix = bk_prefix($s, $s['bk_target']);
    $q = $s['bk_target'] === 'r2'
        ? ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => '1']
        : ['prefix' => $prefix, 'max-keys' => '1'];
    $r = bk_storage_request($s, 'GET', '', null, $q);
    if ($r['code'] === 200) return [true, bk_target_label($s['bk_target']) . ' 连接成功，Bucket 可访问'];
    return [false, bk_err_text($r, bk_target_label($s['bk_target']) . ' 连接') . '，请检查密钥/Bucket/地域'];
}

/* ---------------- WebDAV ---------------- */
function bk_dav_base(array $s): string
{
    $url = rtrim(trim($s['bk_dav_url']), '/') . '/';
    $dir = trim((string)$s['bk_dav_dir'], " \t/");
    if ($dir !== '') $url .= bk_encode_path($dir) . '/';
    return $url;
}

function bk_dav_request(array $s, string $method, string $url, ?string $body = null,
                        array $extraHeaders = []): array
{
    $headers = array_merge([
        'Authorization: Basic ' . base64_encode(trim($s['bk_dav_user']) . ':' . $s['bk_dav_pass']),
    ], $extraHeaders);
    if ($body !== null) $headers[] = 'Content-Type: application/zip';
    return bk_http($method, $url, $headers, $body);
}

function bk_dav_ensure_dir(array $s): array
{
    $base = rtrim(trim($s['bk_dav_url']), '/') . '/';
    $dir = trim((string)$s['bk_dav_dir'], " \t/");
    if ($dir === '') return [true, ''];
    $cur = $base;
    foreach (explode('/', $dir) as $seg) {
        if ($seg === '') continue;
        $cur .= rawurlencode($seg) . '/';
        $r = bk_dav_request($s, 'MKCOL', $cur);
        if (!in_array($r['code'], [200, 201, 204, 301, 405], true)) {
            // 405=已存在；其他错误再 PROPFIND 确认目录是否可用
            $pr = bk_dav_request($s, 'PROPFIND', $cur, null, ['Depth: 0']);
            if (!in_array($pr['code'], [200, 207], true)) {
                return [false, bk_err_text($r, 'WebDAV 创建目录')];
            }
        }
    }
    return [true, ''];
}

function bk_upload_webdav(array $s, string $zipPath, string $fileName): array
{
    list($ok, $err) = bk_dav_ensure_dir($s);
    if (!$ok) return [false, $err];
    $base = bk_dav_base($s);
    $r = bk_dav_request($s, 'PUT', $base . rawurlencode($fileName), file_get_contents($zipPath));
    if (!in_array($r['code'], [200, 201, 204], true)) return [false, bk_err_text($r, 'WebDAV 上传')];
    // 清理超额
    $keep = max(1, (int)$s['bk_keep']);
    $pr = bk_dav_request($s, 'PROPFIND', $base, null, ['Depth: 1']);
    $cleanMsg = '';
    if (in_array($pr['code'], [200, 207], true)
        && preg_match_all('/<(?:[a-zA-Z0-9]+:)?href>([^<]+)<\/(?:[a-zA-Z0-9]+:)?href>/', $pr['body'], $m)) {
        $names = [];
        foreach ($m[1] as $href) {
            $name = basename(urldecode(rtrim($href, '/')));
            if (preg_match('/^nav-backup-\d{8}-\d{6}\.zip$/', $name)) $names[] = $name;
        }
        sort($names);
        $deleted = 0;
        foreach (array_slice($names, 0, max(0, count($names) - $keep)) as $old) {
            $dr = bk_dav_request($s, 'DELETE', $base . rawurlencode($old));
            if (in_array($dr['code'], [200, 204], true)) $deleted++;
        }
        if ($deleted) $cleanMsg = "，已清理 $deleted 份旧备份";
    }
    return [true, '已上传到 WebDAV：' . trim($s['bk_dav_dir'], '/') . '/' . $fileName . $cleanMsg];
}

function bk_test_webdav(array $s): array
{
    list($ok, $err) = bk_dav_ensure_dir($s);
    if (!$ok) return [false, $err . '，请检查地址/账号/密码'];
    $r = bk_dav_request($s, 'PROPFIND', bk_dav_base($s), null, ['Depth: 0']);
    if (in_array($r['code'], [200, 207], true)) return [true, 'WebDAV 连接成功，目录可访问'];
    return [false, bk_err_text($r, 'WebDAV 连接') . '，请检查地址/账号/密码'];
}

/* ---------------- 邮箱 SMTP ---------------- */
function bk_smtp_read($fp): string
{
    $data = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $data .= $line;
        if (preg_match('/^\d{3} /', $line)) break;
    }
    return $data;
}

function bk_smtp_cmd($fp, string $cmd, array $expect): array
{
    fwrite($fp, $cmd . "\r\n");
    $resp = bk_smtp_read($fp);
    $code = (int)substr($resp, 0, 3);
    return [in_array($code, $expect, true), trim($resp)];
}

/** 连接并登录 SMTP，返回 [fp|null, errMsg] */
function bk_smtp_connect(array $s): array
{
    $host = trim($s['bk_mail_host']);
    $port = (int)$s['bk_mail_port'];
    $encrypt = $s['bk_mail_encrypt'];
    $remote = ($encrypt === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return [null, "连接 SMTP 服务器失败（$host:$port）：$errstr"];
    stream_set_timeout($fp, 20);
    $greet = bk_smtp_read($fp);
    if ((int)substr($greet, 0, 3) !== 220) { fclose($fp); return [null, 'SMTP 服务器拒绝连接：' . trim($greet)]; }
    $ehloHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $ehloHost = preg_replace('/[^a-zA-Z0-9.\-]/', '', explode(':', $ehloHost)[0]) ?: 'localhost';
    list($ok, $resp) = bk_smtp_cmd($fp, "EHLO $ehloHost", [250]);
    if (!$ok) { fclose($fp); return [null, 'SMTP EHLO 失败：' . $resp]; }
    if ($encrypt === 'tls') {
        list($ok, $resp) = bk_smtp_cmd($fp, 'STARTTLS', [220]);
        if (!$ok) { fclose($fp); return [null, 'SMTP STARTTLS 失败：' . $resp]; }
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($fp);
            return [null, 'SMTP TLS 加密协商失败，请确认端口与加密方式匹配（465 用 SSL，587 用 TLS）'];
        }
        list($ok, $resp) = bk_smtp_cmd($fp, "EHLO $ehloHost", [250]);
        if (!$ok) { fclose($fp); return [null, 'SMTP EHLO 失败：' . $resp]; }
    }
    list($ok, $resp) = bk_smtp_cmd($fp, 'AUTH LOGIN', [334]);
    if (!$ok) { fclose($fp); return [null, 'SMTP 不支持 AUTH LOGIN：' . $resp]; }
    list($ok, $resp) = bk_smtp_cmd($fp, base64_encode(trim($s['bk_mail_user'])), [334]);
    if (!$ok) { fclose($fp); return [null, 'SMTP 账号被拒绝：' . $resp]; }
    list($ok, $resp) = bk_smtp_cmd($fp, base64_encode((string)$s['bk_mail_pass']), [235]);
    if (!$ok) { fclose($fp); return [null, 'SMTP 登录失败，请检查账号与授权码：' . $resp]; }
    return [$fp, ''];
}

function bk_mail_from(array $s): string
{
    $from = trim($s['bk_mail_from']);
    return $from !== '' ? $from : trim($s['bk_mail_user']);
}

function bk_mail_recipients(array $s): array
{
    $list = preg_split('/[,;\s]+/', trim($s['bk_mail_to']));
    return array_values(array_filter($list, function ($a) {
        return filter_var($a, FILTER_VALIDATE_EMAIL);
    }));
}

function bk_send_mail(array $s, string $zipPath, string $fileName): array
{
    $recipients = bk_mail_recipients($s);
    if (!$recipients) return [false, '收件人邮箱格式不正确'];
    list($fp, $err) = bk_smtp_connect($s);
    if (!$fp) return [false, $err];
    $from = bk_mail_from($s);
    $fail = function ($msg) use ($fp) { @fwrite($fp, "QUIT\r\n"); fclose($fp); return [false, $msg]; };
    list($ok, $resp) = bk_smtp_cmd($fp, "MAIL FROM:<$from>", [250]);
    if (!$ok) return $fail('SMTP 发件人被拒绝：' . $resp);
    foreach ($recipients as $to) {
        list($ok, $resp) = bk_smtp_cmd($fp, "RCPT TO:<$to>", [250, 251]);
        if (!$ok) return $fail("SMTP 收件人 $to 被拒绝：" . $resp);
    }
    list($ok, $resp) = bk_smtp_cmd($fp, 'DATA', [354]);
    if (!$ok) return $fail('SMTP DATA 失败：' . $resp);
    $boundary = 'navbk_' . bin2hex(random_bytes(8));
    $subject = '导航站备份 ' . date('Y-m-d H:i:s') . '（' . $fileName . '）';
    $headers = [
        'From: <' . $from . '>',
        'To: ' . implode(', ', $recipients),
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'Date: ' . date('r'),
        'MIME-Version: 1.0',
        'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
    ];
    $bodyText = "这是导航站自动备份，附件为 {$fileName}。\r\n"
        . "恢复：解压后把 nav.db 覆盖到站点 data/nav.db，icons/ 覆盖到站点 icons/ 目录。\r\n"
        . "备份包内的数据库已清除备份密钥，恢复后请到后台重新填写备份配置。\r\n";
    $mail = implode("\r\n", $headers) . "\r\n\r\n"
        . "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($bodyText)) . "\r\n"
        . "--$boundary\r\nContent-Type: application/zip; name=\"$fileName\"\r\n"
        . "Content-Transfer-Encoding: base64\r\n"
        . "Content-Disposition: attachment; filename=\"$fileName\"\r\n\r\n"
        . chunk_split(base64_encode(file_get_contents($zipPath))) . "\r\n"
        . "--$boundary--\r\n";
    // SMTP 点填充：行首的 . 要双写
    $mail = preg_replace('/^\./m', '..', $mail);
    fwrite($fp, $mail . ".\r\n");
    $resp = bk_smtp_read($fp);
    if ((int)substr($resp, 0, 3) !== 250) return $fail('邮件发送失败：' . trim($resp));
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return [true, '备份已发送到邮箱：' . implode(', ', $recipients) . '（邮箱备份无法自动清理旧邮件，请定期手动删除）'];
}

function bk_test_mail(array $s): array
{
    if (!bk_mail_recipients($s)) return [false, '收件人邮箱格式不正确'];
    list($fp, $err) = bk_smtp_connect($s);
    if (!$fp) return [false, $err];
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return [true, 'SMTP 连接与登录成功（测试不发送邮件）'];
}

function bk_test_target(array $s): array
{
    $missing = bk_required($s);
    if ($missing) return [false, '请先填写：' . implode('、', $missing)];
    $paused = session_pause();
    try {
        if ($s['bk_target'] === 'mail') return bk_test_mail($s);
        if ($s['bk_target'] === 'webdav') return bk_test_webdav($s);
        return bk_test_storage($s);
    } catch (Throwable $ex) {
        return [false, '测试失败：' . $ex->getMessage()];
    } finally {
        session_resume($paused);
    }
}

/* ---------------- 打包与执行 ---------------- */
function bk_make_zip(PDO $pdo, array $cfg, array $s, string $zipPath): array
{
    if (!class_exists('ZipArchive')) return [false, '服务器 PHP 未开启 zip 扩展，无法打包备份'];
    $tmpDb = $zipPath . '.tmpdb';
    @unlink($tmpDb);
    try {
        // VACUUM INTO 生成一致性副本
        $pdo->exec('VACUUM INTO ' . $pdo->quote($tmpDb));
    } catch (Throwable $ex) {
        // 老 SQLite 不支持时退回复制
        if (!@copy($cfg['db_path'], $tmpDb)) return [false, '复制数据库失败：' . $ex->getMessage()];
    }
    // 清除副本里的备份密钥与触发令牌，避免备份包泄露
    try {
        $copy = new PDO('sqlite:' . $tmpDb);
        $copy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $in = implode(',', array_map(function ($k) use ($copy) { return $copy->quote($k); }, bk_secret_keys()));
        $copy->exec("DELETE FROM settings WHERE key IN ($in)");
        $copy->exec('DELETE FROM login_attempts');
        $copy = null;
    } catch (Throwable $ex) {
        @unlink($tmpDb);
        return [false, '处理数据库副本失败：' . $ex->getMessage()];
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($tmpDb);
        return [false, '创建备份压缩包失败，请检查 data/ 目录写权限'];
    }
    $zip->addFile($tmpDb, 'nav.db');
    $iconCount = 0;
    if ($s['bk_content'] === 'db_icons') {
        $iconDir = dirname($cfg['db_path'], 2) . '/icons';
        if (is_dir($iconDir)) {
            foreach (scandir($iconDir) as $f) {
                $full = $iconDir . '/' . $f;
                if (is_file($full) && $f !== '.gitkeep') {
                    $zip->addFile($full, 'icons/' . $f);
                    $iconCount++;
                }
            }
        }
    }
    $zip->addFromString('说明.txt',
        "导航站备份 " . date('Y-m-d H:i:s') . "\r\n"
        . "内容：" . ($s['bk_content'] === 'db_icons' ? "数据库 nav.db + 图标 icons/（$iconCount 个）" : '仅数据库 nav.db') . "\r\n"
        . "恢复：把 nav.db 覆盖到站点 data/nav.db" . ($s['bk_content'] === 'db_icons' ? '，icons/ 覆盖到站点 icons/ 目录' : '') . "。\r\n"
        . "注意：备份包内数据库已清除备份密钥与触发令牌，恢复后请到后台「数据备份」重新填写定时备份配置。\r\n"
        . "备份含站点全部数据（含私有链接与管理员密码哈希），请妥善保管，不要公开分享。\r\n");
    $zip->close();
    @unlink($tmpDb);
    return [true, $iconCount];
}

function bk_prune_local(string $dir, int $keep): void
{
    $files = glob($dir . '/nav-backup-*.zip') ?: [];
    sort($files);
    foreach (array_slice($files, 0, max(0, count($files) - $keep)) as $old) @unlink($old);
}

/** 执行一次备份，返回 [ok, msg]；$source: manual/cron/auto */
function bk_run(PDO $pdo, array $cfg, string $source, ?array $settings = null): array
{
    // 打包+上传（含邮件 socket）期间释放 session 锁，手动备份不拖住其他标签页；
    // cron/auto 时 session 未开或已关，pause 返回 false 不会重开
    $paused = session_pause();
    try {
    $s = $settings ?: bk_settings($pdo);
    $dataDir = dirname($cfg['db_path']);
    $backupDir = $dataDir . '/backups';
    if (!is_dir($backupDir)) @mkdir($backupDir, 0775, true);
    $lockFp = @fopen($dataDir . '/backup.lock', 'c');
    if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
        if ($lockFp) fclose($lockFp);
        return [false, '已有备份正在执行，本次跳过'];
    }
    $now = time();
    set_setting($pdo, 'bk_last_attempt', (string)$now);
    try {
        // 先打包留本地副本，远程配置不完整/上传失败也不丢备份（本地兜底）
        $missing = bk_required($s);
        $fileName = 'nav-backup-' . date('Ymd-His') . '.zip';
        $zipPath = $backupDir . '/' . $fileName;
        list($ok, $info) = bk_make_zip($pdo, $cfg, $s, $zipPath);
        if (!$ok) throw new RuntimeException((string)$info);
        bk_prune_local($backupDir, max(1, (int)$s['bk_keep']));
        if ($missing) {
            $full = '备份已保存在本地 data/backups/' . $fileName
                . '；远程备份未执行，配置不完整，请填写：' . implode('、', $missing);
        } else {
            if ($s['bk_target'] === 'mail') {
                list($ok, $msg) = bk_send_mail($s, $zipPath, $fileName);
            } elseif ($s['bk_target'] === 'webdav') {
                list($ok, $msg) = bk_upload_webdav($s, $zipPath, $fileName);
            } else {
                list($ok, $msg) = bk_upload_storage($s, $zipPath, $fileName);
            }
            // 远程失败不算备份失败：本地副本已留，状态记成功并在消息里说明
            $full = $ok
                ? $msg . '；本地副本 data/backups/' . $fileName
                : '备份已保存在本地 data/backups/' . $fileName . '；远程备份失败：' . $msg;
        }
        set_setting($pdo, 'bk_last_success', (string)$now);
        set_setting($pdo, 'bk_last_status', 'ok');
        set_setting($pdo, 'bk_last_msg', $full);
        bk_log($cfg, "[$source] 成功 $full");
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        return [true, $full];
    } catch (Throwable $ex) {
        $msg = $ex->getMessage();
        set_setting($pdo, 'bk_last_status', 'fail');
        set_setting($pdo, 'bk_last_msg', $msg);
        bk_log($cfg, "[$source] 失败 $msg");
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        return [false, $msg];
    }
    } finally {
        session_resume($paused);
    }
}

function bk_due(array $s, ?int $now = null): bool
{
    if (($s['bk_enabled'] ?? '0') !== '1') return false;
    $now = $now ?? time();
    $last = (int)($s['bk_last_attempt'] ?? 0);
    if ($last <= 0) return true;
    return $now >= $last + max(1, (int)$s['bk_interval_days']) * 86400;
}

function bk_next_time(array $s): ?int
{
    if (($s['bk_enabled'] ?? '0') !== '1') return null;
    $last = (int)($s['bk_last_attempt'] ?? 0);
    if ($last <= 0) return time();
    return $last + max(1, (int)$s['bk_interval_days']) * 86400;
}

/** 伪定时：页面响应后检查到期并执行，失败不影响访问 */
function bk_maybe_run(PDO $pdo, array $cfg): void
{
    register_shutdown_function(function () use ($pdo, $cfg) {
        try {
            $s = bk_settings($pdo);
            if (!bk_due($s)) return;
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            ignore_user_abort(true);
            bk_run($pdo, $cfg, 'auto', $s);
        } catch (Throwable $ex) {
            bk_log($cfg, '[auto] 异常 ' . $ex->getMessage());
        }
    });
}

function bk_trigger_url(array $s): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path = strtok($_SERVER['REQUEST_URI'] ?? '/index.php', '?');
    if (substr($path, -4) !== '.php') $path = rtrim($path, '/') . '/index.php';
    return $scheme . '://' . $host . $path . '?c=backup_cron&token=' . urlencode($s['bk_token']);
}
