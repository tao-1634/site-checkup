<?php
// 5分ごとの死活監視（cron で動かす）
// 例：*/5 * * * * php /var/www/kenshin/cron/check.php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
cli_only();
$lock = acquire_lock('check'); // 前の回が終わっていなければ何もしない

$db = db('cron');
$sites = $db->query(
    'SELECT s.id, s.name, s.url, s.keyword, s.notified_state, u.email, u.notify_change
       FROM sites s JOIN users u ON u.id = s.user_id
      WHERE s.verified_at IS NOT NULL'
)->fetchAll();

$start = microtime(true);
run_uptime_checks($db, $sites);
printf("%s 死活監視：%d サイト（%.1f 秒）\n", now(), count($sites), microtime(true) - $start);
