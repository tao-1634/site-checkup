<?php
// 健康診断（1日1回）の部品
declare(strict_types=1);

/** 指摘の重さごとに引く点（仮）。'info' は引かない */
const GRADE_PENALTY = ['high' => 30, 'mid' => 15, 'low' => 5, 'info' => 0];

/** OSの名前（Server ヘッダーなどにこれが出ていたら、OSのパッケージとみなす） */
const OS_NAMES = ['Ubuntu', 'Debian', 'AlmaLinux', 'Red Hat', 'Rocky', 'CentOS'];

/** 証明書のエラーを表す cURL の番号 */
const CURL_TLS_ERRORS = [35, 51, 53, 58, 60, 77, 80, 83, 90, 91];

/** 指摘の一覧から A〜E 判定を出す（点の付け方は仮） */
function calc_grade(array $findings): string
{
    $score = 100;
    foreach ($findings as $f) {
        $score -= GRADE_PENALTY[$f['level']] ?? 0;
    }
    return match (true) {
        $score >= 90 => 'A',
        $score >= 75 => 'B',
        $score >= 60 => 'C',
        $score >= 40 => 'D',
        default      => 'E',
    };
}

/** HTML から <meta name="generator" content="..."> を取り出す */
function find_generator(string $html): ?string
{
    if (preg_match('~<meta\s[^>]*name=["\']generator["\'][^>]*content=["\']([^"\']{1,200})["\']~i', $html, $m)
        || preg_match('~<meta\s[^>]*content=["\']([^"\']{1,200})["\'][^>]*name=["\']generator["\']~i', $html, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }
    return null;
}

/** キャッシュが古ければ、ひとこと付ける */
function stale_note(string $fetchedAt): string
{
    return strtotime($fetchedAt) < time() - EOL_STALE_SECONDS ? '（サポート期限のデータが古い可能性があります）' : '';
}

/**
 * サイトを診断する。外から見える情報を読むだけで、攻撃のような検査はしない。
 * @return array{cert_expires_at:?string, server:?string, powered_by:?string, generator:?string, findings:array, grade:string}
 */
function diagnose_site(PDO $db, string $url): array
{
    $findings = [];
    $add = static function (string $kind, string $level, string $message) use (&$findings): void {
        $findings[] = ['kind' => $kind, 'level' => $level, 'message' => mb_substr($message, 0, 500)];
    };
    $out = ['cert_expires_at' => null, 'server' => null, 'powered_by' => null, 'generator' => null];

    $r = safe_fetch($url);

    // ---- つながらなかったとき ----
    if (!$r['ok'] || $r['status'] >= 400) {
        if (!empty($r['blocked'])) {
            $add('unreachable', 'high', 'このURLにはアクセスできません：' . $r['error']);
        } elseif (in_array($r['errno'], CURL_TLS_ERRORS, true)) {
            $add('cert_invalid', 'high', '証明書の確認でエラーになりました（' . $r['error'] . '）');
            if ($r['target'] !== null) {
                add_cert_expiry_finding($add, $out, $r['target']);
            }
        } elseif ($r['ok']) {
            $add('unreachable', 'high', "サイトがエラー（HTTP {$r['status']}）を返しました。");
        } else {
            $add('unreachable', 'high', 'サイトにつながりませんでした（' . $r['error'] . '）');
        }
        return $out + ['findings' => $findings, 'grade' => calc_grade($findings)];
    }

    $finalUrl = end($r['redirects']) ?: $url;
    $t = $r['target'];
    $server = header_value($r, 'server');
    $poweredBy = header_value($r, 'x-powered-by');
    $generator = find_generator($r['body']);
    $out['server'] = $server !== null ? mb_substr($server, 0, 255) : null;
    $out['powered_by'] = $poweredBy !== null ? mb_substr($poweredBy, 0, 255) : null;
    $out['generator'] = $generator !== null ? mb_substr($generator, 0, 255) : null;

    // ---- HTTPS ----
    if ($t['scheme'] !== 'https') {
        $add('no_https', 'high', '最後にたどり着いたURL（' . $finalUrl . '）が http:// でした。');
    } else {
        add_cert_expiry_finding($add, $out, $t);

        // http:// で来た人が https:// に転送されるか（転送は追わずに、1回目の応答だけ見る）
        $httpUrl = 'http://' . (str_contains($t['host'], ':') ? '[' . $t['host'] . ']' : $t['host']) . '/';
        $h = safe_fetch($httpUrl, 0);
        if ($h['ok']) {
            $loc = header_value($h, 'location');
            $toHttps = $h['status'] >= 300 && $h['status'] < 400 && $loc !== null && stripos($loc, 'https://') === 0;
            if (!$toHttps) {
                $add('no_https_redirect', 'mid', "{$httpUrl} を開いても、https:// に転送されませんでした（HTTP {$h['status']}）。");
            }
        }
        if (header_value($r, 'strict-transport-security') === null) {
            $add('missing_hsts', 'mid', 'Strict-Transport-Security ヘッダーがありません。');
        }
    }

    // ---- セキュリティ関係のヘッダー ----
    if (strtolower((string)header_value($r, 'x-content-type-options')) !== 'nosniff') {
        $add('missing_nosniff', 'low', 'X-Content-Type-Options: nosniff がありません。');
    }
    $csp = header_value($r, 'content-security-policy');
    if ($csp === null) {
        $add('missing_csp', 'low', 'Content-Security-Policy ヘッダーがありません。');
    }
    if (header_value($r, 'x-frame-options') === null && ($csp === null || stripos($csp, 'frame-ancestors') === false)) {
        $add('missing_frame', 'low', 'X-Frame-Options も、CSP の frame-ancestors もありません。');
    }

    // ---- 見えているバージョン ----
    $exposed = [];
    if ($server !== null && preg_match('/\d+\.\d+/', $server)) {
        $exposed[] = "Server: {$server}";
    }
    if ($poweredBy !== null) {
        $exposed[] = "X-Powered-By: {$poweredBy}";
    }
    if ($exposed !== []) {
        $add('version_exposed', 'low', '外から見えています → ' . implode(' / ', $exposed));
    }

    // ---- サポート期限（EOL）。OSのパッケージなら、ソフト公式の期限では判定しない ----
    $osName = null;
    foreach (OS_NAMES as $name) {
        if (stripos(($server ?? '') . ' ' . ($poweredBy ?? ''), $name) !== false) {
            $osName = $name;
            break;
        }
    }
    if ($osName !== null) {
        $add('os_package', 'info', "Server などに「{$osName}」と出ています。OSのパッケージなら、番号が古く見えても修正が入っていることがあります。OS側のサポート期限を確認してください。");
    } else {
        $software = [];
        if ($poweredBy !== null && preg_match('~PHP/(\d+\.\d+(?:\.\d+)?)~i', $poweredBy, $m)) {
            $software[] = ['php', 'PHP', $m[1]];
        }
        if ($server !== null && preg_match('~Apache/(\d+\.\d+(?:\.\d+)?)~i', $server, $m)) {
            $software[] = ['apache-http-server', 'Apache', $m[1]];
        }
        foreach ($software as [$product, $label, $version]) {
            $row = eol_lookup($db, $product, $version);
            if ($row === null || (int)$row['is_eol'] !== 1) {
                continue;
            }
            $when = $row['eol_date'] !== null ? "{$row['eol_date']} に" : '';
            $kindOf = $row['eol_label'] !== null ? "（{$row['eol_label']}）" : '';
            $add('eol', 'mid', "{$label} {$version} は、公式のサポート{$kindOf}が{$when}終わったバージョンに見えます。OSのパッケージなら、OS側のサポートを確認してください。出典：endoflife.date（{$row['fetched_at']} に取得）" . stale_note($row['fetched_at']));
        }
    }

    // ---- WordPress ----
    if ($generator !== null && preg_match('/WordPress\s+(\d+(?:\.\d+){1,3})/i', $generator, $m)) {
        $row = wp_lookup($db, $m[1]);
        if ($row === null) {
            $add('wp_unknown', 'info', "WordPress {$m[1]} は、公式の一覧にありませんでした。");
        } elseif ($row['status'] === 'insecure') {
            $add('wp_insecure', 'high', "WordPress {$m[1]} は、公式の判定で「安全でない（insecure）」バージョンです。出典：WordPress.org（{$row['fetched_at']} に取得）" . stale_note($row['fetched_at']));
        } elseif ($row['status'] === 'outdated') {
            $add('wp_outdated', 'mid', "WordPress {$m[1]} より新しい系列があります。出典：WordPress.org（{$row['fetched_at']} に取得）");
        }
    }

    return $out + ['findings' => $findings, 'grade' => calc_grade($findings)];
}

/** 証明書の期限を調べて、近ければ指摘を足す */
function add_cert_expiry_finding(callable $add, array &$out, array $t): void
{
    $expires = fetch_cert_expiry($t);
    if ($expires === null) {
        return;
    }
    $out['cert_expires_at'] = date('Y-m-d H:i:s', $expires);
    $days = (int)floor(($expires - time()) / 86400);
    $date = date('Y-m-d', $expires);
    if ($days < 0) {
        $add('cert_expiry', 'high', "SSL証明書の期限が切れています（{$date}）。");
    } elseif ($days <= 7) {
        $add('cert_expiry', 'high', "SSL証明書の期限まで、あと{$days}日です（{$date}）。");
    } elseif ($days <= 14) {
        $add('cert_expiry', 'mid', "SSL証明書の期限まで、あと{$days}日です（{$date}）。");
    }
}

/** 診断の結果を scans と findings に保存する。scan の id を返す */
function save_scan(PDO $db, int $siteId, array $d): int
{
    $db->beginTransaction();
    try {
        $st = $db->prepare(
            'INSERT INTO scans (site_id, scanned_at, cert_expires_at, server_header, powered_by, generator, grade)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$siteId, now(), $d['cert_expires_at'], $d['server'], $d['powered_by'], $d['generator'], $d['grade']]);
        $scanId = (int)$db->lastInsertId();
        $fs = $db->prepare('INSERT INTO findings (scan_id, kind, level, message) VALUES (?, ?, ?, ?)');
        foreach ($d['findings'] as $f) {
            $fs->execute([$scanId, $f['kind'], $f['level'], $f['message']]);
        }
        $db->commit();
        return $scanId;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
