<?php
// ログイン
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();

const LOGIN_MAX_FAILS  = 5;    // 失敗の上限（仮）
const LOGIN_WINDOW_SEC = 900;  // 15分（仮）

// メールアドレスが登録されていないときも、同じくらいの時間をかけて照合する
// （かかった時間の差から「このメールは登録されている」と分からないようにするため）
const DUMMY_HASH = '$2y$10$3LuhbUiFrtjNOYJuaSzlA.mRJpb4iwUpq3E6i8go87edlY/xqlZ3S';

if (current_user_id() !== null) {
    redirect('index.php');
}

$error = null;
$email = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $email = mb_strtolower(post_str('email'));
    $password = $_POST['password'] ?? '';
    $password = is_string($password) ? $password : '';
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $db = db();

    // 直近15分の失敗の回数を、メールごと・IPごとに数える
    $since = ago(LOGIN_WINDOW_SEC);
    $st = $db->prepare(
        'SELECT (SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at >= ?) AS by_email,
                (SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at >= ?) AS by_ip'
    );
    $st->execute([$email, $since, $ip, $since]);
    $count = $st->fetch();

    if ((int)$count['by_email'] >= LOGIN_MAX_FAILS || (int)$count['by_ip'] >= LOGIN_MAX_FAILS) {
        $error = 'ログインの失敗が続いたので、しばらく止めています。15分ほど待ってから試してください。';
    } else {
        $st = $db->prepare('SELECT id, password_hash FROM users WHERE email = ?');
        $st->execute([$email]);
        $user = $st->fetch();
        $hash = $user !== false ? (string)$user['password_hash'] : DUMMY_HASH;
        $ok = password_verify($password, $hash) && $user !== false;

        if ($ok) {
            // ハッシュの方式が古くなっていたら、新しい方式で保存し直す
            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                   ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            }
            $db->prepare('DELETE FROM login_attempts WHERE email = ?')->execute([$email]);
            login_as((int)$user['id']);
            redirect('index.php');
        }
        $db->prepare('INSERT INTO login_attempts (email, ip, attempted_at) VALUES (?, ?, ?)')
           ->execute([mb_substr($email, 0, 255), mb_substr($ip, 0, 45), now()]);
        // どちらが違うのかは教えない（メールアドレスが登録されているか分からないようにする）
        $error = 'メールアドレスかパスワードが違います。';
    }
}

page_header('ログイン');
?>
<section class="card narrow">
  <h1>ログイン</h1>
  <?php if ($error !== null): ?><p class="error"><?= h($error) ?></p><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <label>メールアドレス<input type="email" name="email" value="<?= h($email) ?>" required autocomplete="username"></label>
    <label>パスワード<input type="password" name="password" required autocomplete="current-password"></label>
    <button>ログイン</button>
  </form>
  <p><a href="forgot.php">パスワードを忘れたとき</a></p>
  <p>はじめての方は <a href="register.php">新規登録</a></p>
</section>
<?php
page_footer();
