<?php
// パスワードを忘れたとき：再設定のメールを送る
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();

const RESET_TTL_SEC      = 1800;  // リンクの有効期限：30分（仮）
const RESET_MAX_PER_USER = 3;     // 1時間に、同じ人へ送る上限（仮）
const RESET_MAX_PER_IP   = 10;    // 1時間に、同じIPから受け付ける上限（仮）

if (current_user_id() !== null) {
    redirect('index.php');
}

$sent = false;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $email = mb_strtolower(post_str('email'));
    $ip = mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $db = db();

    $st = $db->prepare('SELECT id, email FROM users WHERE email = ?');
    $st->execute([$email]);
    $user = $st->fetch();

    if ($user !== false) {
        $since = ago(3600);
        $st = $db->prepare(
            'SELECT (SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at >= ?) AS by_user,
                    (SELECT COUNT(*) FROM password_resets WHERE requested_ip = ? AND created_at >= ?) AS by_ip'
        );
        $st->execute([$user['id'], $since, $ip, $since]);
        $count = $st->fetch();

        // 上限を超えたら、送らずに黙って終わる（画面の表示は同じにする）
        if ((int)$count['by_user'] < RESET_MAX_PER_USER && (int)$count['by_ip'] < RESET_MAX_PER_IP) {
            // 古い受付を消し、まだ使っていない受付は無効にする（最後に送ったリンクだけ使えるようにする）
            $db->prepare('DELETE FROM password_resets WHERE user_id = ? AND created_at < ?')->execute([$user['id'], ago(86400)]);
            $db->prepare('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL')->execute([now(), $user['id']]);

            // トークン：推測できない32バイトの乱数。DBにはハッシュだけを保存する
            $token = bin2hex(random_bytes(32));
            $db->prepare('INSERT INTO password_resets (user_id, token_hash, requested_ip, created_at, expires_at) VALUES (?, ?, ?, ?, ?)')
               ->execute([$user['id'], hash('sha256', $token), $ip, now(), date('Y-m-d H:i:s', time() + RESET_TTL_SEC)]);

            // リンクのURLは設定の base_url から作る（Host ヘッダーは使わない）
            $url = rtrim((string)config('base_url', ''), '/') . '/reset.php?token=' . $token;
            send_mail(
                (string)$user['email'],
                '【サイトの健康診断】パスワードの再設定',
                "パスワードの再設定の受付をしました。\n\n"
                . "下のリンクを開いて、新しいパスワードを決めてください。\n{$url}\n\n"
                . "このリンクは30分で使えなくなります。使えるのは1回だけです。\n"
                . "心当たりがなければ、このメールは消してください。パスワードは変わりません。\n"
            );
        }
    }
    // 登録されているかどうかに関係なく、同じ表示にする（どのメールアドレスが登録されているか分からないようにする）
    $sent = true;
}

page_header('パスワードの再設定');
?>
<section class="card narrow">
  <h1>パスワードの再設定</h1>
  <?php if ($sent): ?>
    <p>入力したメールアドレスが登録されていれば、再設定のメールを送りました。30分以内にリンクを開いてください。</p>
    <p class="muted small">届かないときは、迷惑メールのフォルダも見てください。</p>
  <?php else: ?>
    <p>登録したメールアドレスに、新しいパスワードを決めるためのリンクを送ります。</p>
    <form method="post">
      <?= csrf_field() ?>
      <label>メールアドレス<input type="email" name="email" required autocomplete="username"></label>
      <button>メールを送る</button>
    </form>
  <?php endif; ?>
  <p><a href="login.php">ログインに戻る</a></p>
</section>
<?php
page_footer();
