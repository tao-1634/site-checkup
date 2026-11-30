<?php
// 通知の設定
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();
$userId = require_login();
$db = db();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $change = post_str('notify_change') === '1' ? 1 : 0;
    $weekly = post_str('notify_weekly') === '1' ? 1 : 0;
    $db->prepare('UPDATE users SET notify_change = ?, notify_weekly = ? WHERE id = ?')->execute([$change, $weekly, $userId]);
    flash('保存しました。');
    redirect('settings.php');
}

$st = $db->prepare('SELECT email, notify_change, notify_weekly FROM users WHERE id = ?');
$st->execute([$userId]);
$user = $st->fetch();

page_header('通知の設定');
?>
<section class="card narrow">
  <h1>通知の設定</h1>
  <p class="muted small">送り先：<?= h($user['email']) ?></p>
  <p>メールは送りすぎると読まれなくなるので、大事なときだけ送ります。</p>
  <form method="post">
    <?= csrf_field() ?>
    <label class="check"><input type="checkbox" name="notify_change" value="1" <?= (int)$user['notify_change'] === 1 ? 'checked' : '' ?>>
      状態が変わったとき（つながらなくなった・戻った、判定が下がった）</label>
    <label class="check"><input type="checkbox" name="notify_weekly" value="1" <?= (int)$user['notify_weekly'] === 1 ? 'checked' : '' ?>>
      週1回のまとめ</label>
    <button>保存</button>
  </form>
</section>
<?php
page_footer();
