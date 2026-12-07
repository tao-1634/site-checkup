<?php
// パスワードの再設定：メールのリンクから開いて、新しいパスワードを決める
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();

/** トークンが使えるなら、その受付（id, user_id, email）を返す。使えなければ null */
function find_reset(string $token): ?array
{
    if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
        return null;
    }
    $st = db()->prepare(
        'SELECT r.id, r.user_id, u.email FROM password_resets r JOIN users u ON u.id = r.user_id
          WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > ?'
    );
    $st->execute([hash('sha256', $token), now()]);
    $row = $st->fetch();
    return $row === false ? null : $row;
}

// メールのリンク（?token=...）で来たら、トークンをセッションに移して、URLから消した画面に移る。
// URLに残ると、ブラウザの履歴や、ほかのサイトへ移ったときの Referer に残るため
$fromUrl = $_GET['token'] ?? null;
if (is_string($fromUrl)) {
    session_regenerate_id(true);
    $_SESSION['reset_token'] = $fromUrl;
    redirect('reset.php');
}

$token = is_string($_SESSION['reset_token'] ?? null) ? $_SESSION['reset_token'] : '';
$reset = find_reset($token);
$errors = [];

if ($reset !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $password = $_POST['password'] ?? '';
    $password = is_string($password) ? $password : '';
    $password2 = $_POST['password2'] ?? '';

    // 新規登録と同じルール
    if (mb_strlen($password) < 10) {
        $errors[] = 'パスワードは10文字以上にしてください。';
    }
    if (strlen($password) > 72) {
        $errors[] = 'パスワードが長すぎます（半角72文字まで）。';
    }
    if ($password !== $password2) {
        $errors[] = '確認用のパスワードが一致しません。';
    }

    if ($errors === []) {
        $db = db();
        $db->beginTransaction();
        // 「まだ使っていない」ときだけ使用済みにする。同時に2回送られても、片方しか通らない
        $st = $db->prepare('UPDATE password_resets SET used_at = ? WHERE id = ? AND used_at IS NULL');
        $st->execute([now(), $reset['id']]);
        if ($st->rowCount() === 1) {
            $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
               ->execute([password_hash($password, PASSWORD_DEFAULT), $reset['user_id']]);
            // ほかの受付も無効にし、ログイン失敗の記録も消す
            $db->prepare('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL')->execute([now(), $reset['user_id']]);
            $db->prepare('DELETE FROM login_attempts WHERE email = ?')->execute([$reset['email']]);
            $db->commit();

            unset($_SESSION['reset_token']);
            // 本人が変えたのではない場合に気づけるように、知らせる
            send_mail(
                (string)$reset['email'],
                '【サイトの健康診断】パスワードを変更しました',
                "パスワードを変更しました（" . now() . "）。\n\n心当たりがなければ、すぐにパスワードの再設定をしてください。\n"
            );
            session_regenerate_id(true);
            flash('パスワードを変更しました。新しいパスワードでログインしてください。');
            redirect('login.php');
        }
        $db->rollBack();
        $reset = null;
    }
}

page_header('新しいパスワード');
?>
<section class="card narrow">
  <h1>新しいパスワード</h1>
  <?php if ($reset === null): ?>
    <p class="error">このリンクは使えません。期限（30分）が切れたか、すでに使われています。</p>
    <p><a href="forgot.php">もう一度メールを送る</a></p>
  <?php else: ?>
    <?php foreach ($errors as $e): ?><p class="error"><?= h($e) ?></p><?php endforeach; ?>
    <form method="post">
      <?= csrf_field() ?>
      <label>新しいパスワード（10文字以上）<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
      <label>新しいパスワード（確認）<input type="password" name="password2" required minlength="10" autocomplete="new-password"></label>
      <button>変更する</button>
    </form>
  <?php endif; ?>
</section>
<?php
page_footer();
