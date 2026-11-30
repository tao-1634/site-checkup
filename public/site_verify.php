<?php
// 所有の確認（設計書 5章）
// サイトの持ち主しか置けない場所にファイルを置いてもらい、それを取りに行って確かめる。
// 他人のサイトを勝手に調べさせないための仕組み。
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();
$userId = require_login();
$db = db();

$id = get_int('id');
$st = $db->prepare('SELECT * FROM sites WHERE id = ? AND user_id = ?'); // 自分のサイトだけ
$st->execute([$id, $userId]);
$site = $st->fetch();
if ($site === false) {
    http_response_code(404);
    exit('サイトが見つかりません。');
}
if ($site['verified_at'] !== null) {
    redirect('site.php?id=' . $id);
}

$p = parse_url($site['url']);
$origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
$fileName = 'site-checkup-' . $site['verify_token'] . '.txt';
$fileUrl = $origin . '/.well-known/' . $fileName;

$error = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if ($site['verify_tried_at'] !== null && strtotime($site['verify_tried_at']) > time() - 60) {
        $error = '確認は1分に1回までです。少し待ってから押してください。';
    } else {
        $db->prepare('UPDATE sites SET verify_tried_at = ? WHERE id = ? AND user_id = ?')->execute([now(), $id, $userId]);
        $r = safe_fetch($fileUrl, null, 4096);
        // 転送された場合、最後のホストが元と同じかを確かめる（別のサイトのファイルでは所有の証明にならない）
        $finalHost = $r['target']['host'] ?? null;
        $sameHost = $finalHost !== null && $finalHost === strtolower(trim($p['host'], '[]'));

        if (!$r['ok']) {
            $error = 'ファイルを取りに行けませんでした（' . $r['error'] . '）。';
        } elseif ($r['status'] !== 200) {
            $error = "ファイルが見つかりませんでした（HTTP {$r['status']}）。置き場所とファイル名を確かめてください。";
        } elseif (!$sameHost) {
            $error = '別のサイトに転送されたので、確認できませんでした。';
        } elseif (!hash_equals($site['verify_token'], trim($r['body']))) {
            $error = 'ファイルはありましたが、中身が違います。下の文字列だけを書いてください。';
        } else {
            $db->prepare('UPDATE sites SET verified_at = ? WHERE id = ? AND user_id = ?')->execute([now(), $id, $userId]);
            flash('所有を確認できました！5分以内に最初のチェックが始まります。');
            redirect('site.php?id=' . $id);
        }
    }
}

page_header('所有の確認');
?>
<section class="card">
  <h1>所有の確認：<?= h($site['name']) ?></h1>
  <p>このサイトの持ち主であることを確かめます。確認が終わるまで、チェックは始まりません。</p>
  <?php if ($error !== null): ?><p class="error"><?= h($error) ?></p><?php endif; ?>
  <ol class="steps">
    <li>次の名前のファイルを作る：<code><?= h($fileName) ?></code></li>
    <li>ファイルの中身には、次の文字列だけを書く：<code><?= h($site['verify_token']) ?></code></li>
    <li>サイトの <code>/.well-known/</code> フォルダに置いて、次のURLで開けるようにする：<br><code><?= h($fileUrl) ?></code></li>
    <li>下の「確認する」を押す</li>
  </ol>
  <form method="post">
    <?= csrf_field() ?>
    <button>確認する</button>
  </form>
  <p class="muted small">WordPress なら、FTP やサーバーの管理画面のファイルマネージャーで、WordPress を入れたフォルダの中に <code>.well-known</code> フォルダを作って置きます。確認が終わったら、ファイルは消してもかまいません。</p>
</section>
<?php
page_footer();
