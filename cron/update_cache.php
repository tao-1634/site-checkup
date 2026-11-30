<?php
// サポート期限（endoflife.date）と WordPress のバージョンの一覧を取ってくる（1日1回）
// 例：15 3 * * * php /var/www/kenshin/cron/update_cache.php
// 失敗した日は、前の日のデータをそのまま使う（設計書 2章）
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
cli_only();
$lock = acquire_lock('update_cache');

$db = db('cron');
$failed = 0;
foreach (EOL_PRODUCTS as $product) {
    try {
        $n = update_eol_product($db, $product);
        echo now() . " endoflife.date {$product}：{$n} 件\n";
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, now() . ' ' . $e->getMessage() . "\n");
    }
    usleep(300000); // 相手のサーバーに負担をかけないよう、少し間をあける
}
try {
    $n = update_wp_versions($db);
    echo now() . " WordPress stable-check：{$n} 件\n";
} catch (Throwable $e) {
    $failed++;
    fwrite(STDERR, now() . ' ' . $e->getMessage() . "\n");
}
exit($failed > 0 ? 1 : 0);
