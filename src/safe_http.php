<?php
// 外のサイトに安全にアクセスする部品（SSRF対策）
//
// SSRF とは：利用者が登録したURLにサーバーがアクセスする仕組みを悪用して、
// サーバーの内側（127.0.0.1 や 192.168.x.x、クラウドの管理用アドレス 169.254.169.254 など）を
// のぞかせる攻撃。このサービスは「登録されたURLにアクセスする」のが仕事なので、一番気をつける。
//
// 対策（設計書 7章）：
//  1. http:// と https:// 以外は拒否する
//  2. 名前解決したIPアドレスが内部のアドレスなら拒否する
//  3. 確かめたIPアドレスに固定してアクセスする（CURLOPT_RESOLVE）
//  4. 転送（リダイレクト）は自動で追わない。追うときは転送先も 1〜3 を確かめる
//  5. タイムアウトと、受け取る大きさの上限を付ける
declare(strict_types=1);

final class UnsafeUrlException extends RuntimeException
{
}

/** 受け取ったデータをためておく入れ物 */
final class FetchState
{
    public string $body = '';
    /** @var array<string, string[]> ヘッダー名（小文字）=> 値の一覧 */
    public array $headers = [];
    public bool $truncated = false;

    public function __construct(public int $maxBytes)
    {
    }
}

/** インターネット上の普通のアドレスなら true。内部・予約済みのアドレスなら false */
function is_public_ip(string $ip): bool
{
    // IPv4 を IPv6 の形で書いたもの（::ffff:127.0.0.1）は、IPv4 に直してから調べる
    if (stripos($ip, '::ffff:') === 0) {
        $v4 = substr($ip, 7);
        if (filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $ip = $v4;
        }
    }
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (defined('FILTER_FLAG_GLOBAL_RANGE')) {
        $flags |= FILTER_FLAG_GLOBAL_RANGE; // PHP 8.2 から。より厳しく「グローバルなアドレスだけ」にする
    }
    return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
}

/** ホスト名からIPアドレスの一覧を引く（IPv4 を先に並べる） */
function resolve_host(string $host): array
{
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return [$host];
    }
    $ips = gethostbynamel($host) ?: [];
    $v6 = @dns_get_record($host, DNS_AAAA);
    if (is_array($v6)) {
        foreach ($v6 as $r) {
            if (!empty($r['ipv6'])) {
                $ips[] = $r['ipv6'];
            }
        }
    }
    return array_values(array_unique($ips));
}

/**
 * URLを調べて、アクセスしてよい行き先なら情報を返す。だめなら UnsafeUrlException を投げる。
 * @return array{url:string, scheme:string, host:string, port:int, ip:string}
 */
function prepare_target(string $url): array
{
    if ($url === '' || strlen($url) > 2048) {
        throw new UnsafeUrlException('URLが空か、長すぎます。');
    }
    $p = parse_url($url);
    if ($p === false || !isset($p['scheme'], $p['host'])) {
        throw new UnsafeUrlException('URLの形が正しくありません。');
    }
    $scheme = strtolower($p['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') {
        throw new UnsafeUrlException('http:// か https:// で始まるURLだけ使えます。');
    }
    if (isset($p['user']) || isset($p['pass'])) {
        throw new UnsafeUrlException('URLにユーザー名やパスワードを入れないでください。');
    }
    $host = strtolower(trim($p['host'], '[]')); // IPv6 の [ ] を外す
    $port = $p['port'] ?? ($scheme === 'https' ? 443 : 80);

    $ips = resolve_host($host);
    if ($ips === []) {
        throw new UnsafeUrlException('サイトの名前（ドメイン）が見つかりません。');
    }
    $devAllowed = in_array($host, (array)config('dev_allowed_hosts', []), true);
    foreach ($ips as $ip) {
        // 1つでも内部のアドレスが混ざっていたら拒否する
        if (!$devAllowed && !is_public_ip($ip)) {
            throw new UnsafeUrlException('内部のアドレスにはアクセスできません。');
        }
    }
    return ['url' => $url, 'scheme' => $scheme, 'host' => $host, 'port' => (int)$port, 'ip' => $ips[0]];
}

/** cURL のハンドルを、安全な設定で作る */
function make_handle(array $t, FetchState $s): CurlHandle
{
    $ch = curl_init();
    $opts = [
        CURLOPT_URL            => $t['url'],
        CURLOPT_FOLLOWLOCATION => false,  // 転送は自分で確かめてから追う
        CURLOPT_CONNECTTIMEOUT => (int)config('http.connect_timeout', 5),
        CURLOPT_TIMEOUT        => (int)config('http.timeout', 10),
        CURLOPT_USERAGENT      => (string)config('http.user_agent'),
        CURLOPT_SSL_VERIFYPEER => true,   // 証明書が正しいか確かめる
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROXY          => '',     // 環境変数のプロキシを使わない（IPの固定が効かなくなるため）
        CURLOPT_ENCODING       => '',     // gzip などの圧縮を受け付ける
        CURLOPT_HTTPHEADER     => ['Accept: text/html,application/json;q=0.9,*/*;q=0.8'],
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use ($s): int {
            $trim = trim($line);
            if (str_starts_with($trim, 'HTTP/')) {
                $s->headers = []; // 新しい応答が始まったら、前のヘッダーは捨てる
            } elseif (str_contains($trim, ':')) {
                [$name, $value] = explode(':', $trim, 2);
                $s->headers[strtolower(trim($name))][] = trim($value);
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use ($s): int {
            $room = $s->maxBytes - strlen($s->body);
            if ($room <= 0) {
                $s->truncated = true;
                return 0; // 上限を超えたので受け取りをやめる
            }
            $s->body .= substr($chunk, 0, $room);
            if (strlen($chunk) > $room) {
                $s->truncated = true;
                return 0;
            }
            return strlen($chunk);
        },
    ];
    // 確かめたIPアドレスに固定する（確かめたあとにDNSの答えを変えられる攻撃の対策）
    if (filter_var($t['host'], FILTER_VALIDATE_IP) === false) {
        $ip = str_contains($t['ip'], ':') ? '[' . $t['ip'] . ']' : $t['ip'];
        $opts[CURLOPT_RESOLVE] = ["{$t['host']}:{$t['port']}:{$ip}"];
    }
    if (defined('CURLOPT_PROTOCOLS_STR')) {
        $opts[CURLOPT_PROTOCOLS_STR] = 'http,https';
    } else {
        $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
    }
    curl_setopt_array($ch, $opts);
    return $ch;
}

/** cURL の結果を、使いやすい配列にまとめる */
function fetch_result(CurlHandle $ch, FetchState $s, array $t, int $errno): array
{
    $info = curl_getinfo($ch);
    // 大きさの上限で止めたときは「途中まで受け取れた」ので成功として扱う
    $stoppedBySize = ($errno === CURLE_WRITE_ERROR && $s->truncated);
    $ok = ($errno === 0 || $stoppedBySize) && (int)$info['http_code'] > 0;
    return [
        'ok'        => $ok,
        'error'     => $ok ? null : curl_strerror($errno),
        'errno'     => $errno,
        'status'    => (int)$info['http_code'],
        'headers'   => $s->headers,
        'body'      => $s->body,
        'truncated' => $s->truncated,
        'time_ms'   => (int)round(((float)$info['total_time']) * 1000),
        'url'       => $t['url'],
        'target'    => $t,
    ];
}

/** 失敗の結果（アクセスする前に止めたとき） */
function blocked_result(string $url, string $message): array
{
    return [
        'ok' => false, 'error' => $message, 'errno' => -1, 'status' => 0, 'headers' => [],
        'body' => '', 'truncated' => false, 'time_ms' => 0, 'url' => $url, 'target' => null, 'blocked' => true,
    ];
}

/** 応答ヘッダーの値を1つ取り出す（なければ null） */
function header_value(array $result, string $name): ?string
{
    return $result['headers'][strtolower($name)][0] ?? null;
}

/** 転送先（Location）を、完全なURLに直す */
function resolve_location(string $base, string $location): string
{
    if (preg_match('~^https?://~i', $location)) {
        return $location;
    }
    $b = parse_url($base);
    if (str_starts_with($location, '//')) {
        return $b['scheme'] . ':' . $location;
    }
    $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
    if (str_starts_with($location, '/')) {
        return $origin . $location;
    }
    $dir = isset($b['path']) ? preg_replace('~/[^/]*$~', '/', $b['path']) : '/';
    return $origin . $dir . $location;
}

/**
 * 1つのURLに安全にアクセスする。
 * $maxRedirects 回まで転送を追う（追うたびに、転送先もSSRF対策の確認をする）。
 * 戻り値の 'redirects' に、たどったURLの一覧が入る。
 */
function safe_fetch(string $url, ?int $maxRedirects = null, ?int $maxBytes = null): array
{
    $maxRedirects ??= (int)config('http.max_redirects', 3);
    $maxBytes ??= (int)config('http.max_bytes', 1048576);
    $visited = [];
    $totalMs = 0;
    for ($hop = 0; ; $hop++) {
        try {
            $t = prepare_target($url);
        } catch (UnsafeUrlException $e) {
            $r = blocked_result($url, $e->getMessage());
            $r['redirects'] = $visited;
            return $r;
        }
        $s = new FetchState($maxBytes);
        $ch = make_handle($t, $s);
        curl_exec($ch);
        $r = fetch_result($ch, $s, $t, curl_errno($ch));
        curl_close($ch);
        $totalMs += $r['time_ms'];
        $visited[] = $url;

        $location = header_value($r, 'location');
        $isRedirect = $r['ok'] && $r['status'] >= 300 && $r['status'] < 400 && $location !== null;
        if (!$isRedirect || $hop >= $maxRedirects) {
            $r['redirects'] = $visited;
            $r['total_ms'] = $totalMs;
            return $r;
        }
        $url = resolve_location($url, $location);
    }
}

/**
 * たくさんのURLに、同時にアクセスする（curl_multi）。転送は追わない。
 * @param array<int|string, string> $urls キー => URL
 * @return array<int|string, array> キー => 結果
 */
function safe_fetch_many(array $urls, int $parallel = 10): array
{
    $results = [];
    foreach (array_chunk($urls, $parallel, true) as $group) {
        $mh = curl_multi_init();
        $jobs = [];
        foreach ($group as $key => $url) {
            try {
                $t = prepare_target($url);
            } catch (UnsafeUrlException $e) {
                $results[$key] = blocked_result($url, $e->getMessage());
                continue;
            }
            $s = new FetchState((int)config('http.max_bytes', 1048576));
            $ch = make_handle($t, $s);
            curl_multi_add_handle($mh, $ch);
            $jobs[spl_object_id($ch)] = ['key' => $key, 'ch' => $ch, 's' => $s, 't' => $t, 'errno' => 0];
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
            while ($msg = curl_multi_info_read($mh)) {
                $jobs[spl_object_id($msg['handle'])]['errno'] = (int)$msg['result'];
            }
        } while ($running && $status === CURLM_OK);

        foreach ($jobs as $job) {
            $results[$job['key']] = fetch_result($job['ch'], $job['s'], $job['t'], $job['errno']);
            curl_multi_remove_handle($mh, $job['ch']);
            curl_close($job['ch']);
        }
        curl_multi_close($mh);
    }
    return $results;
}

/**
 * SSL証明書の期限（UNIX時刻）を取る。取れなければ null。
 * 期限切れの証明書でも日付を読めるように、ここでは証明書の検証をしない（読むだけで、データは送らない）。
 * 証明書が正しいかどうかは、safe_fetch の方で確かめている。
 */
function fetch_cert_expiry(array $t): ?int
{
    if ($t['scheme'] !== 'https') {
        return null;
    }
    $ctx = stream_context_create(['ssl' => [
        'capture_peer_cert' => true,
        'verify_peer'       => false,
        'verify_peer_name'  => false,
        'peer_name'         => $t['host'],
        'SNI_enabled'       => true,
    ]]);
    $addr = str_contains($t['ip'], ':') ? '[' . $t['ip'] . ']' : $t['ip']; // 確かめたIPにつなぐ
    $fp = @stream_socket_client(
        "ssl://{$addr}:{$t['port']}",
        $errno,
        $errstr,
        (float)config('http.connect_timeout', 5),
        STREAM_CLIENT_CONNECT,
        $ctx
    );
    if ($fp === false) {
        return null;
    }
    $params = stream_context_get_params($fp);
    fclose($fp);
    $cert = $params['options']['ssl']['peer_certificate'] ?? null;
    if ($cert === null) {
        return null;
    }
    $info = openssl_x509_parse($cert);
    return isset($info['validTo_time_t']) ? (int)$info['validTo_time_t'] : null;
}
