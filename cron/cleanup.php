<?php
// 古い死活監視の結果を消す（1日1回）。checks は5分ごとに増えるので、30日分だけ残す（日数は仮）
// 例：30 3 * * * php /var/www/kenshin/cron/cleanup.php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
cli_only();
$lock = acquire_lock('cleanup');

const KEEP_DAYS = 30;

$db = db('cron');
$total = 0;
// 一度にたくさん消すとテーブルが長く止まるので、少しずつ消す
do {
    $st = $db->prepare('DELETE FROM checks WHERE checked_at < ? LIMIT 5000');
    $st->execute([ago(KEEP_DAYS * 86400)]);
    $total += $st->rowCount();
} while ($st->rowCount() === 5000);
echo now() . " 古い checks を {$total} 件消しました\n";
