<?php
// 「今すぐ診断」
// Web画面は scan_requested_at に時刻を入れるだけ。実際の診断は cron が行う。
// （Web画面用のDBユーザーに、診断結果を書きこむ権限を持たせないため）
declare(strict_types=1);

const SCAN_REQUEST_INTERVAL = 600; // 前の診断から10分たつまでは受け付けない（仮。2026-12-07 に1時間から変更）
require __DIR__ . '/../src/bootstrap.php';
start_session();
$userId = require_login();
require_post();
csrf_check();
$db = db();

$id = ctype_digit(post_str('id')) ? (int)post_str('id') : 0;
$st = $db->prepare(
    'SELECT s.id, (SELECT MAX(scanned_at) FROM scans WHERE site_id = s.id) AS last_scan
       FROM sites s WHERE s.id = ? AND s.user_id = ? AND s.verified_at IS NOT NULL'
);
$st->execute([$id, $userId]);
$site = $st->fetch();
if ($site === false) {
    http_response_code(404);
    exit('サイトが見つかりません。');
}

if ($site['last_scan'] !== null && strtotime($site['last_scan']) > time() - SCAN_REQUEST_INTERVAL) {
    flash('「今すぐ診断」は10分に1回までです。');
} else {
    $db->prepare('UPDATE sites SET scan_requested_at = ? WHERE id = ? AND user_id = ? AND scan_requested_at IS NULL')
       ->execute([now(), $id, $userId]);
    flash('診断を受け付けました。5分以内に結果が出ます。');
}
redirect('site.php?id=' . $id);
