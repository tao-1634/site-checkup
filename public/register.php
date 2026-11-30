<?php
// 新規登録
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();

if (current_user_id() !== null) {
    redirect('index.php');
}

$errors = [];
$email = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $email = mb_strtolower(post_str('email'));
    $password = $_POST['password'] ?? '';
    $password = is_string($password) ? $password : '';
    $password2 = $_POST['password2'] ?? '';

    if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'メールアドレスの形が正しくありません。';
    }
    if (mb_strlen($password) < 10) {
        $errors[] = 'パスワードは10文字以上にしてください。';
    }
    if (strlen($password) > 72) {
        // password_hash（bcrypt）は72バイトより後ろを無視するため
        $errors[] = 'パスワードが長すぎます（半角72文字まで）。';
    }
    if ($password !== $password2) {
        $errors[] = '確認用のパスワードが一致しません。';
    }

    if ($errors === []) {
        try {
            $st = db()->prepare('INSERT INTO users (email, password_hash, created_at) VALUES (?, ?, ?)');
            $st->execute([$email, password_hash($password, PASSWORD_DEFAULT), now()]);
            login_as((int)db()->lastInsertId());
            flash('登録しました。さっそく、見守るサイトを追加しましょう。');
            redirect('site_add.php');
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') { // 23000 = 同じメールアドレスがすでにある
                throw $e;
            }
            $errors[] = 'このメールアドレスは、すでに登録されています。';
        }
    }
}

page_header('新規登録');
?>
<section class="card narrow">
  <h1>新規登録</h1>
  <?php foreach ($errors as $e): ?><p class="error"><?= h($e) ?></p><?php endforeach; ?>
  <form method="post">
    <?= csrf_field() ?>
    <label>メールアドレス<input type="email" name="email" value="<?= h($email) ?>" required autocomplete="username"></label>
    <label>パスワード（10文字以上）<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
    <label>パスワード（確認）<input type="password" name="password2" required minlength="10" autocomplete="new-password"></label>
    <button>登録する</button>
  </form>
  <p>登録ずみの方は <a href="login.php">ログイン</a></p>
</section>
<?php
page_footer();
