<?php
/** 离线授权：激活码 = base64url(JSON).base64url(RSA签名)，绑域名，永久有效。
 *  私钥只在卖家本地发码工具里，程序内只有公钥，改码任何一字签名失效。 */
function license_public_key(): string {
    return "-----BEGIN PUBLIC KEY-----\n"
        . "MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAwgrV5lMLfOOdwwnlLVex\n"
        . "AuGgsvlXJTb/avGep4FtqqzBdAYLKBIh4tvle1N56TnoWdupK8suolKZj75v4xiJ\n"
        . "Bwqz3eHT73AEfXdtgPpNuCsAA0lHKwECtLPbl8M3Qkue2KygXWzY3dWbRE0vZ98F\n"
        . "Z99fL7D5golAByM0qRyUD0W+vbJGfjsTPocLkmeexIsSBczqmTYOEzanuHf3zuxj\n"
        . "6+ipv6Et57xLsvTXLmusYvyhqrjLML8SyxH6v6vAENXNxsSO2U78dei3umnSP4Me\n"
        . "YXDvn6QMaAzSrcFvvPFWpImtO07pzZH9VuVBQwXOb0ZZtsWdUmnOD4njS9cGUVQ4\n"
        . "1QIDAQAB\n-----END PUBLIC KEY-----\n";
}
function license_norm_domain(string $host): string {
    $host = strtolower(trim($host));
    $host = preg_replace('/:\d+$/', '', $host);
    if (strpos($host, 'www.') === 0) $host = substr($host, 4);
    return $host;
}
function license_current_domain(): string {
    return license_norm_domain((string)($_SERVER['HTTP_HOST'] ?? ''));
}
function license_b64d(string $s) {
    $s = strtr($s, '-_', '+/');
    $s .= str_repeat('=', (4 - strlen($s) % 4) % 4);
    return base64_decode($s, true);
}
/** 校验激活码，返回 [ok, 说明, payload] */
function license_verify_code(string $code, string $domain): array {
    $parts = explode('.', trim($code));
    if (count($parts) !== 2) return [false, '激活码格式不对', null];
    $json = license_b64d($parts[0]);
    $sig = license_b64d($parts[1]);
    if ($json === false || $sig === false) return [false, '激活码格式不对', null];
    if (!function_exists('openssl_verify')) return [false, '服务器 PHP 未开启 openssl 扩展', null];
    if (openssl_verify($json, $sig, license_public_key(), OPENSSL_ALGO_SHA256) !== 1) {
        return [false, '激活码无效（签名校验失败）', null];
    }
    $p = json_decode($json, true);
    if (!is_array($p) || empty($p['domain'])) return [false, '激活码内容不完整', null];
    if (($p['product'] ?? '') !== 'daohang') return [false, '授权不适用于本产品', null];
    if (license_norm_domain((string)$p['domain']) !== license_norm_domain($domain)) {
        return [false, '激活码与当前域名不匹配（授权域名：' . $p['domain'] . '）', null];
    }
    return [true, '已激活', $p];
}
function license_file(): string { return __DIR__ . '/../data/license.json'; }
/** 当前授权状态 [ok, 说明, payload]，结果静态缓存 */
function license_status(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $f = license_file();
    if (!is_file($f)) return $cache = [false, '未激活', null];
    $d = json_decode((string)@file_get_contents($f), true);
    if (!is_array($d) || empty($d['code'])) return $cache = [false, '未激活', null];
    return $cache = license_verify_code((string)$d['code'], license_current_domain());
}
function license_ok(): bool {
    if (!license_status()[0]) return false;
    // 在线复查：解绑/禁用后付费功能失效。结果缓存 1 天；
    // 连不上授权服务器时宽限 7 天（从上次复查成功算），超期锁定。
    $f = license_file();
    $d = json_decode((string)@file_get_contents($f), true);
    if (!is_array($d) || empty($d['activation_code'])) return false;
    $last = (int)($d['last_check'] ?? 0);
    if (time() - $last < 86400) return true;
    // 联网复查前释放 session 锁，慢时不拖住其他标签页
    $paused = session_pause();
    try {
        $ch = curl_init(license_server_url());
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
            CURLOPT_POSTFIELDS => ['a' => 'check', 'code' => $d['activation_code'],
                'domain' => license_current_domain(), 'product' => 'daohang'],
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
    } finally {
        session_resume($paused);
    }
    $r = $body ? json_decode($body, true) : null;
    if (!is_array($r)) return time() - $last < 7 * 86400;
    if (empty($r['ok'])) return false;
    $d['last_check'] = time();
    @file_put_contents($f, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    return true;
}
/** 激活服务器地址（卖家部署 license-server 后填这里） */
function license_server_url(): string {
    return 'https://kami.sdjy.eu.org/';
}
/** 在线激活：激活码 + 当前域名发给激活服务器，首次绑域名，返回签名令牌后离线验签保存 */
function license_activate(string $code): array {
    $code = strtoupper(trim($code));
    if ($code === '') return [false, '请填激活码'];
    $paused = session_pause();
    try {
        $ch = curl_init(license_server_url());
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_POSTFIELDS => ['a' => 'activate', 'code' => $code, 'domain' => license_current_domain(), 'product' => 'daohang'],
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
    } finally {
        session_resume($paused);
    }
    $r = $body ? json_decode($body, true) : null;
    if (!is_array($r)) return [false, '连不上激活服务器，请稍后再试'];
    if (empty($r['ok'])) return [false, (string)($r['msg'] ?? '激活失败')];
    $token = (string)($r['data']['token'] ?? '');
    list($ok, $msg, $p) = license_verify_code($token, license_current_domain());
    if (!$ok) return [false, '授权令牌校验失败：' . $msg];
    $activationCode = $code;
    $code = $token;
    $dir = dirname(license_file());
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $saved = @file_put_contents(license_file(), json_encode(
        ['code' => trim($code), 'activation_code' => $activationCode, 'domain' => $p['domain'],
         'activated_at' => date('Y-m-d H:i:s'), 'last_check' => time()],
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    if ($saved === false) return [false, '激活码保存失败，请检查 data/ 目录写权限'];
    return [true, '激活成功，远程升级与远程备份已开放（授权域名：' . $p['domain'] . '）'];
}
