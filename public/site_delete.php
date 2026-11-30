<?php
// サイトの削除。履歴（checks / scans / findings）は、外部キーの ON DELETE CASCADE で一緒に消える
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();
$userId = require_login();
require_post();
csrf_check();

$id = ctype_digit(post_str('id')) ? (int)post_str('id') : 0;
if (post_str('confirm') !== '1') {
    flash('削除するときは、チェックを入れてください。');
    redirect('site.php?id=' . $id);
}
$st = db()->prepare('DELETE FROM sites WHERE id = ? AND user_id = ?'); // 自分のサイトだけ消せる
$st->execute([$id, $userId]);
flash($st->rowCount() === 1 ? 'サイトを削除しました。' : 'サイトが見つかりませんでした。');
redirect('index.php');
