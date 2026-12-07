<?php
// 死活監視（5分ごと）の部品
declare(strict_types=1);

/**
 * 1回分のアクセス結果から、判定（ok / slow / fail）を出す。
 * @return array{0:string, 1:?int} [判定, キーワードがあったか（指定なしなら null）]
 */
function judge_check(array $r, ?string $keyword, int $slowMs): array
{
    // つながらない、または 200〜399 以外なら失敗
    if (!$r['ok'] || $r['status'] < 200 || $r['status'] > 399) {
        return ['fail', null];
    }
    $keywordOk = null;
    if ($keyword !== null && $keyword !== '') {
        // 画面が真っ白でも 200 を返すことがあるので、キーワードがあるかも見る
        $keywordOk = str_contains($r['body'], $keyword) ? 1 : 0;
        if ($keywordOk === 0) {
            return ['fail', 0];
        }
    }
    $ms = $r['total_ms'] ?? $r['time_ms'];
    return [$ms >= $slowMs ? 'slow' : 'ok', $keywordOk];
}

/**
 * サイトの今の状態を出す。
 *  'fail'    … 2回続けて失敗（異常）
 *  'watch'   … 1回だけ失敗（様子見。監視する側のネットワークの問題かもしれないので、まだ異常にしない）
 *  'slow'    … 最新が遅い
 *  'ok'      … 正常
 *  'unknown' … まだ結果がない
 */
function current_state(PDO $db, int $siteId): string
{
    $st = $db->prepare('SELECT result FROM checks WHERE site_id = ? ORDER BY checked_at DESC, id DESC LIMIT 2');
    $st->execute([$siteId]);
    $rows = $st->fetchAll(PDO::FETCH_COLUMN);
    if ($rows === []) {
        return 'unknown';
    }
    if ($rows[0] === 'fail') {
        return (isset($rows[1]) && $rows[1] === 'fail') ? 'fail' : 'watch';
    }
    return $rows[0];
}

/**
 * 登録済み（所有確認ずみ）のサイトをまとめて監視して、結果を checks に入れる。
 * 状態が変わったら、メールで知らせる。
 */
function run_uptime_checks(PDO $db, array $sites): void
{
    if ($sites === []) {
        return;
    }
    $slowMs = (int)config('slow_ms', 3000);
    $urls = [];
    foreach ($sites as $site) {
        $urls[(int)$site['id']] = (string)$site['url'];
    }
    // まず全部のサイトに同時にアクセスする
    $results = safe_fetch_many($urls);

    $insert = $db->prepare(
        'INSERT INTO checks (site_id, checked_at, status_code, response_ms, keyword_ok, result) VALUES (?, ?, ?, ?, ?, ?)'
    );
    foreach ($sites as $site) {
        $id = (int)$site['id'];
        $r = $results[$id];
        // 転送（http→https など）されたサイトだけ、転送先を追ってもう一度アクセスする
        if ($r['ok'] && $r['status'] >= 300 && $r['status'] < 400 && header_value($r, 'location') !== null) {
            $next = resolve_location((string)$site['url'], (string)header_value($r, 'location'));
            $followed = safe_fetch($next, (int)config('http.max_redirects', 3) - 1);
            $followed['total_ms'] = $r['time_ms'] + ($followed['total_ms'] ?? $followed['time_ms']);
            $r = $followed;
        }
        $keyword = $site['keyword'] !== null ? (string)$site['keyword'] : null;
        [$result, $keywordOk] = judge_check($r, $keyword, $slowMs);
        $insert->execute([
            $id,
            now(),
            $r['status'] > 0 ? $r['status'] : null,
            $r['ok'] ? ($r['total_ms'] ?? $r['time_ms']) : null,
            $keywordOk,
            $result,
        ]);
        notify_if_state_changed($db, $site);
    }
}

/**
 * 状態が、前にメールで知らせた状態と変わっていたら知らせる。
 * 「様子見（1回だけ失敗）」のときは、まだ知らせない。
 */
function notify_if_state_changed(PDO $db, array $site): void
{
    $state = current_state($db, (int)$site['id']);
    if ($state === 'watch' || $state === 'unknown') {
        return;
    }
    $before = $site['notified_state'];
    if ($before === $state) {
        return;
    }
    $update = $db->prepare('UPDATE sites SET notified_state = ? WHERE id = ?');
    $update->execute([$state, (int)$site['id']]);

    // はじめての結果が「正常」なら、わざわざ知らせない
    if ($before === null && $state === 'ok') {
        return;
    }
    if ((int)$site['notify_change'] !== 1) {
        return;
    }
    $labels = ['ok' => '正常に戻りました', 'slow' => '表示が遅くなっています', 'fail' => 'つながらなくなっています'];
    $subject = "【{$site['name']}】" . $labels[$state];
    // セリフは画面と同じになるように、最新の診断の判定（A〜E）を渡す。まだ診断していなければ null
    $st = $db->prepare('SELECT grade FROM scans WHERE site_id = ? ORDER BY scanned_at DESC LIMIT 1');
    $st->execute([(int)$site['id']]);
    $grade = $st->fetchColumn();
    $body = character_line($state, $grade === false ? null : (string)$grade) . "\n\n"
        . "サイト：{$site['name']}\n"
        . "URL：{$site['url']}\n"
        . '時刻：' . now() . "\n";
    send_mail((string)$site['email'], $subject, $body);
}
