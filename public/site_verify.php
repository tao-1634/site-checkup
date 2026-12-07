<?php
// 所有の確認（設計書 5章）
// サイトの持ち主しか置けない場所に合言葉を置いてもらい、それを取りに行って確かめる。
// 他人のサイトを勝手に調べさせないための仕組み。
// 置き方は2つから選べる（2026-12-07 に meta タグを追加）：
//   ① /.well-known/ にファイルを置く
//   ② トップページの <head> に meta タグを貼る（WordPress なら管理画面だけでできる）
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
$metaTag = '<meta name="site-checkup-verification" content="' . $site['verify_token'] . '">';

/** HTML の中に、name="site-checkup-verification" で content が合言葉の meta タグがあるか */
function has_verify_meta(string $html, string $token): bool
{
    // <meta ...> を1つずつ取り出して、name と content を調べる（属性の順番や " と ' のちがいは気にしない）
    if (preg_match_all('/<meta\s[^>]*>/i', $html, $tags) === false) {
        return false;
    }
    foreach ($tags[0] as $tag) {
        if (preg_match('/\bname\s*=\s*["\']?site-checkup-verification(["\'\s>\/]|$)/i', $tag) !== 1) {
            continue;
        }
        if (preg_match('/\bcontent\s*=\s*["\']?([0-9a-f]+)/i', $tag, $m) === 1 && hash_equals($token, strtolower($m[1]))) {
            return true;
        }
    }
    return false;
}

/** 転送されたあとの最後のホストが、登録したホストと同じか（別のサイトの合言葉では所有の証明にならない） */
function same_host(array $r, string $host): bool
{
    $finalHost = $r['target']['host'] ?? null;
    return $finalHost !== null && $finalHost === strtolower(trim($host, '[]'));
}

$error = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if ($site['verify_tried_at'] !== null && strtotime($site['verify_tried_at']) > time() - 60) {
        $error = '確認は1分に1回までです。少し待ってから押してください。';
    } else {
        $db->prepare('UPDATE sites SET verify_tried_at = ? WHERE id = ? AND user_id = ?')->execute([now(), $id, $userId]);
        // ① ファイル
        $r = safe_fetch($fileUrl, null, 4096);
        $fileOk = $r['ok'] && $r['status'] === 200 && same_host($r, $p['host'])
            && hash_equals($site['verify_token'], trim($r['body']));
        if (!$r['ok']) {
            $fileError = 'ファイルを取りに行けませんでした（' . $r['error'] . '）';
        } elseif ($r['status'] !== 200) {
            $fileError = "ファイルが見つかりませんでした（HTTP {$r['status']}）";
        } elseif (!same_host($r, $p['host'])) {
            $fileError = 'ファイルは別のサイトに転送されました';
        } else {
            $fileError = 'ファイルはありましたが、中身が違います';
        }

        // ② ファイルでだめなら、トップページの meta タグ
        $metaOk = false;
        if (!$fileOk) {
            $top = safe_fetch($origin . '/');
            $metaOk = $top['ok'] && $top['status'] === 200 && same_host($top, $p['host'])
                && has_verify_meta((string)$top['body'], (string)$site['verify_token']);
        }

        if ($fileOk || $metaOk) {
            $db->prepare('UPDATE sites SET verified_at = ? WHERE id = ? AND user_id = ?')->execute([now(), $id, $userId]);
            flash('所有を確認できました！5分以内に最初のチェックが始まります。');
            redirect('site.php?id=' . $id);
        }
        $error = 'まだ確認できませんでした。' . $fileError . '。トップページにも meta タグが見つかりませんでした。';
    }
}

page_header('所有の確認');
?>
<section class="card">
  <h1>所有の確認：<?= h($site['name']) ?></h1>
  <p>このサイトの持ち主であることを確かめます。確認が終わるまで、チェックは始まりません。</p>
  <?php if ($error !== null): ?><p class="error"><?= h($error) ?></p><?php endif; ?>
  <p>次の <b>AかBのどちらか1つ</b> をしてから、「確認する」を押してください。</p>

  <h2>A. トップページに meta タグを貼る（かんたん）</h2>
  <ol class="steps">
    <li>次の1行をコピーする：<br><code><?= h($metaTag) ?></code></li>
    <li>トップページ（<code><?= h($origin) ?>/</code>）の <code>&lt;head&gt;</code> の中に貼る</li>
  </ol>
  <p class="muted small">WordPress なら、「ヘッダーにコードを追加する」プラグインや、テーマの設定にある「head に入れるコード」の欄に貼ります。</p>

  <h2>B. ファイルを置く</h2>
  <ol class="steps">
    <li>次の名前のファイルを作る：<code><?= h($fileName) ?></code></li>
    <li>ファイルの中身には、次の文字列だけを書く：<code><?= h($site['verify_token']) ?></code></li>
    <li>サイトの <code>/.well-known/</code> フォルダに置いて、次のURLで開けるようにする：<br><code><?= h($fileUrl) ?></code></li>
  </ol>
  <p class="muted small">FTP やサーバーの管理画面のファイルマネージャーで、サイトのフォルダの中に <code>.well-known</code> フォルダを作って置きます。</p>

  <form method="post">
    <?= csrf_field() ?>
    <button>確認する</button>
  </form>
  <p class="muted small">確認が終わったら、meta タグやファイルは消してもかまいません。</p>
</section>
<?php
page_footer();
