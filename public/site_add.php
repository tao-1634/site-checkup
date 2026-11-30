<?php
// サイトの登録
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();
$userId = require_login();

const MAX_SITES_PER_USER = 10; // 1人が登録できる数（仮）

/** 改行などの制御文字が入っていないか（メールの件名などに使うので） */
function has_control_chars(string $s): bool
{
    return preg_match('/[\x00-\x1F\x7F]/u', $s) === 1;
}

$errors = [];
$name = $url = $keyword = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $name = post_str('name');
    $url = post_str('url');
    $keyword = post_str('keyword');

    if ($name === '' || mb_strlen($name) > 100 || has_control_chars($name)) {
        $errors[] = 'サイト名は1〜100文字で入れてください。';
    }
    if (mb_strlen($keyword) > 100 || has_control_chars($keyword)) {
        $errors[] = 'キーワードは100文字までにしてください。';
    }
    // 登録の時点でも SSRF 対策の確認をする（アクセスするときにも、もう一度確かめる）
    try {
        prepare_target($url);
    } catch (UnsafeUrlException $e) {
        $errors[] = 'URL：' . $e->getMessage();
    }

    $db = db();
    $st = $db->prepare('SELECT COUNT(*) FROM sites WHERE user_id = ?');
    $st->execute([$userId]);
    if ((int)$st->fetchColumn() >= MAX_SITES_PER_USER) {
        $errors[] = '登録できるサイトは' . MAX_SITES_PER_USER . '個までです。';
    }

    if ($errors === []) {
        $token = bin2hex(random_bytes(16)); // 32文字のランダムな文字列
        $st = $db->prepare(
            'INSERT INTO sites (user_id, name, url, keyword, verify_token, created_at) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$userId, $name, $url, $keyword === '' ? null : $keyword, $token, now()]);
        redirect('site_verify.php?id=' . (int)$db->lastInsertId());
    }
}

page_header('サイトを追加');
?>
<section class="card narrow">
  <h1>サイトを追加</h1>
  <?php foreach ($errors as $e): ?><p class="error"><?= h($e) ?></p><?php endforeach; ?>
  <form method="post">
    <?= csrf_field() ?>
    <label>サイト名<input name="name" value="<?= h($name) ?>" required maxlength="100" placeholder="例：学園祭の整理券"></label>
    <label>URL<input type="url" name="url" value="<?= h($url) ?>" required maxlength="2048" placeholder="https://example.com/"></label>
    <label>キーワード（なくてもよい）<input name="keyword" value="<?= h($keyword) ?>" maxlength="100" placeholder="例：整理券"></label>
    <p class="muted small">キーワードを入れると、ページにその言葉があるかも確かめます。画面が真っ白なのに「正常」と判定されるのを防げます。</p>
    <button>登録して、所有の確認へ進む</button>
  </form>
</section>
<?php
page_footer();
