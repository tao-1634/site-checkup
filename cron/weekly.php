<?php
// 週1回のまとめメール
// 例：0 9 * * 1 php /var/www/kenshin/cron/weekly.php   （毎週月曜の9時）
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
cli_only();
$lock = acquire_lock('weekly');

$db = db('cron');
$users = $db->query('SELECT id, email FROM users WHERE notify_weekly = 1')->fetchAll();
$since = ago(7 * 86400);

$sitesSt = $db->prepare(
    "SELECT s.id, s.name, s.url,
            (SELECT grade FROM scans WHERE site_id = s.id ORDER BY scanned_at DESC, id DESC LIMIT 1) AS grade,
            (SELECT COUNT(*) FROM checks WHERE site_id = s.id AND checked_at >= ?) AS total,
            (SELECT SUM(result <> 'fail') FROM checks WHERE site_id = s.id AND checked_at >= ?) AS up
       FROM sites s WHERE s.user_id = ? AND s.verified_at IS NOT NULL ORDER BY s.created_at"
);
$sent = 0;
foreach ($users as $u) {
    $sitesSt->execute([$since, $since, (int)$u['id']]);
    $sites = $sitesSt->fetchAll();
    if ($sites === []) {
        continue;
    }
    $lines = [];
    foreach ($sites as $s) {
        $uptime = (int)$s['total'] > 0 ? round((int)$s['up'] / (int)$s['total'] * 100, 1) . '%' : 'データなし';
        $lines[] = "■ {$s['name']}（{$s['url']}）\n   判定：" . ($s['grade'] ?? 'まだ') . "／この7日間の稼働率：{$uptime}";
    }
    send_mail((string)$u['email'], '【サイトの健康診断】今週のまとめ', implode("\n", $lines) . "\n\nくわしい結果と直し方は、サイト一覧の画面で見られます。\n");
    $sent++;
}
echo now() . " 週のまとめ：{$sent} 通\n";
