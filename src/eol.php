<?php
// サポート期限（EOL）と WordPress のバージョン判定の部品
declare(strict_types=1);

/** endoflife.date から取ってくる製品（設計書 6章 eol_cache） */
const EOL_PRODUCTS = ['php', 'apache-http-server', 'mariadb', 'mysql', 'ubuntu', 'debian', 'almalinux'];

/** これより古いキャッシュは「データが古い可能性があります」と付ける（7日は仮） */
const EOL_STALE_SECONDS = 7 * 24 * 3600;

/** '8.3.6' → '8.3' のように、系列（メジャー.マイナー）を取り出す */
function version_cycle(string $version): ?string
{
    return preg_match('/^(\d+)\.(\d+)/', $version, $m) ? "{$m[1]}.{$m[2]}" : null;
}

/** eol_cache から、その系列のサポート情報を探す（なければ null） */
function eol_lookup(PDO $db, string $product, string $version): ?array
{
    $cycle = version_cycle($version);
    if ($cycle === null) {
        return null;
    }
    $st = $db->prepare('SELECT * FROM eol_cache WHERE product = ? AND cycle = ?');
    $st->execute([$product, $cycle]);
    $row = $st->fetch();
    return $row === false ? null : $row;
}

/** WordPress のバージョンの状態（latest / outdated / insecure）を探す。一覧になければ null */
function wp_lookup(PDO $db, string $version): ?array
{
    // x.y.0 は一覧に "7.1" の形で入っているので、末尾の .0 を外す
    if (preg_match('/^(\d+\.\d+)\.0$/', $version, $m)) {
        $version = $m[1];
    }
    $st = $db->prepare('SELECT status, fetched_at FROM wp_versions WHERE version = ?');
    $st->execute([$version]);
    $row = $st->fetch();
    return $row === false ? null : $row;
}

/**
 * endoflife.date の1製品分を取ってきて、eol_cache に入れる（cron用）。
 * @return int 入れた件数
 */
function update_eol_product(PDO $db, string $product): int
{
    $r = safe_fetch('https://endoflife.date/api/v1/products/' . rawurlencode($product), 3, 5 * 1048576);
    if (!$r['ok'] || $r['status'] !== 200) {
        throw new RuntimeException("{$product} を取得できませんでした（" . ($r['error'] ?? 'HTTP ' . $r['status']) . '）');
    }
    $json = json_decode($r['body'], true);
    $releases = $json['result']['releases'] ?? null;
    if (!is_array($releases)) {
        throw new RuntimeException("{$product} の返り値の形が想定と違います");
    }
    $label = isset($json['result']['labels']['eol']) ? mb_substr((string)$json['result']['labels']['eol'], 0, 100) : null;

    // MariaDB と MySQL の両方で動くように、ON DUPLICATE KEY UPDATE には値をもう一度渡す
    $st = $db->prepare(
        'INSERT INTO eol_cache (product, cycle, is_eol, eol_date, eol_label, latest_version, fetched_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE is_eol = ?, eol_date = ?, eol_label = ?, latest_version = ?, fetched_at = ?'
    );
    $count = 0;
    $now = now();
    foreach ($releases as $rel) {
        $cycle = isset($rel['name']) ? (string)$rel['name'] : '';
        if ($cycle === '' || strlen($cycle) > 20) {
            continue;
        }
        $isEol = !empty($rel['isEol']) ? 1 : 0;
        $eolDate = (isset($rel['eolFrom']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$rel['eolFrom'])) ? $rel['eolFrom'] : null;
        $latest = isset($rel['latest']['name']) ? mb_substr((string)$rel['latest']['name'], 0, 30) : null;
        $st->execute([$product, $cycle, $isEol, $eolDate, $label, $latest, $now, $isEol, $eolDate, $label, $latest, $now]);
        $count++;
    }
    return $count;
}

/**
 * WordPress 公式の stable-check を取ってきて、wp_versions をまるごと入れ替える（cron用）。
 * @return int 入れた件数
 */
function update_wp_versions(PDO $db): int
{
    $r = safe_fetch('https://api.wordpress.org/core/stable-check/1.0/', 3, 5 * 1048576);
    if (!$r['ok'] || $r['status'] !== 200) {
        throw new RuntimeException('WordPress の stable-check を取得できませんでした');
    }
    $json = json_decode($r['body'], true);
    if (!is_array($json) || $json === []) {
        throw new RuntimeException('stable-check の返り値の形が想定と違います');
    }
    $now = now();
    $db->beginTransaction();
    try {
        $db->exec('DELETE FROM wp_versions');
        $st = $db->prepare('INSERT INTO wp_versions (version, status, fetched_at) VALUES (?, ?, ?)');
        $count = 0;
        foreach ($json as $version => $status) {
            $version = (string)$version;
            if (!preg_match('/^\d+(\.\d+){0,3}$/', $version) || !in_array($status, ['latest', 'outdated', 'insecure'], true)) {
                continue;
            }
            $st->execute([$version, $status, $now]);
            $count++;
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack(); // 失敗したら前のデータのまま
        throw $e;
    }
    return $count;
}
