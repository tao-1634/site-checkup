<?php
// 健康診断（cron で5分ごとに動かす）
// 前回の診断から1日たったサイトと、「今すぐ診断」が押されたサイトだけを診断する。
// 例：*/5 * * * * php /var/www/checkup/cron/scan.php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
cli_only();
$lock = acquire_lock('scan');

const SCAN_INTERVAL = 23 * 3600; // ほぼ1日。cron の時刻が少しずれても、毎日1回は診断されるように

$db = db('cron');
$sites = $db->query(
    'SELECT s.id, s.name, s.url, s.scan_requested_at, u.email, u.notify_change,
            (SELECT MAX(scanned_at) FROM scans WHERE site_id = s.id) AS last_scan,
            (SELECT grade FROM scans WHERE site_id = s.id ORDER BY scanned_at DESC, id DESC LIMIT 1) AS last_grade
       FROM sites s JOIN users u ON u.id = s.user_id
      WHERE s.verified_at IS NOT NULL'
)->fetchAll();

$done = 0;
foreach ($sites as $site) {
    $due = $site['last_scan'] === null
        || strtotime($site['last_scan']) < time() - SCAN_INTERVAL
        || $site['scan_requested_at'] !== null;
    if (!$due) {
        continue;
    }
    try {
        $result = diagnose_site($db, (string)$site['url']);
        save_scan($db, (int)$site['id'], $result);
        $done++;
    } catch (Throwable $e) {
        // 1つのサイトで失敗しても、ほかのサイトの診断は続ける
        fwrite(STDERR, now() . " サイト {$site['id']} の診断に失敗：" . $e->getMessage() . "\n");
        continue;
    } finally {
        $db->prepare('UPDATE sites SET scan_requested_at = NULL WHERE id = ?')->execute([(int)$site['id']]);
    }

    // 判定が下がったときだけ、メールで知らせる（'A' < 'B' なので、文字が大きくなったら下がった）
    if ($site['last_grade'] !== null && $result['grade'] > $site['last_grade'] && (int)$site['notify_change'] === 1) {
        $count = count(array_filter($result['findings'], static fn($f) => $f['level'] !== 'info'));
        send_mail(
            (string)$site['email'],
            "【{$site['name']}】健康診断の判定が {$site['last_grade']} → {$result['grade']} に下がりました",
            character_line('ok', $result['grade']) . "\n\n指摘：{$count} 件\nサイト：{$site['url']}\n直し方は、サイト詳細の画面で見られます。\n"
        );
    }
}
printf("%s 健康診断：%d サイト\n", now(), $done);
