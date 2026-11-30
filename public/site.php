<?php
// サイト詳細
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
if ($site['verified_at'] === null) {
    redirect('site_verify.php?id=' . $id);
}

$since = ago(24 * 3600);

// 24時間の稼働率と、平均の応答時間
$st = $db->prepare(
    "SELECT COUNT(*) AS total, SUM(result <> 'fail') AS up, AVG(CASE WHEN result <> 'fail' THEN response_ms END) AS avg_ms
       FROM checks WHERE site_id = ? AND checked_at >= ?"
);
$st->execute([$id, $since]);
$stat = $st->fetch();
$uptime = (int)$stat['total'] > 0 ? round((int)$stat['up'] / (int)$stat['total'] * 100, 1) : null;

// 応答時間の推移（24時間）
$st = $db->prepare('SELECT checked_at, response_ms, result FROM checks WHERE site_id = ? AND checked_at >= ? ORDER BY checked_at');
$st->execute([$id, $since]);
$points = $st->fetchAll();

// 異常の履歴（直近20件）
$st = $db->prepare("SELECT checked_at, status_code, response_ms, keyword_ok, result FROM checks WHERE site_id = ? AND result <> 'ok' ORDER BY checked_at DESC LIMIT 20");
$st->execute([$id]);
$incidents = $st->fetchAll();

// 最新の診断と、その前の診断
$st = $db->prepare('SELECT * FROM scans WHERE site_id = ? ORDER BY scanned_at DESC, id DESC LIMIT 2');
$st->execute([$id]);
$scans = $st->fetchAll();
$scan = $scans[0] ?? null;
$prev = $scans[1] ?? null;
$findings = [];
if ($scan !== null) {
    $st = $db->prepare("SELECT kind, level, message FROM findings WHERE scan_id = ? ORDER BY FIELD(level, 'high', 'mid', 'low', 'info'), id");
    $st->execute([$scan['id']]);
    $findings = $st->fetchAll();
}

$state = current_state($db, $id);
$certDays = ($scan !== null && $scan['cert_expires_at'] !== null)
    ? (int)floor((strtotime($scan['cert_expires_at']) - time()) / 86400) : null;

/** 応答時間の折れ線グラフ（SVG）を作る。外部のライブラリは使わない */
function response_chart(array $points): string
{
    $w = 600;
    $hgt = 120;
    $ms = array_map(static fn($p) => $p['response_ms'] === null ? null : (int)$p['response_ms'], $points);
    $valid = array_filter($ms, static fn($v) => $v !== null);
    if (count($valid) < 2) {
        return '<p class="muted">まだデータが足りません。</p>';
    }
    $max = max(max($valid), 1);
    $n = count($ms) - 1;
    $line = [];
    $fails = '';
    foreach ($ms as $i => $v) {
        $x = round($i / max($n, 1) * $w, 1);
        if ($v === null) {
            $fails .= '<line x1="' . $x . '" y1="0" x2="' . $x . '" y2="' . $hgt . '" class="fail-line"/>';
            continue;
        }
        $line[] = $x . ',' . round($hgt - $v / $max * ($hgt - 10), 1);
    }
    return '<svg viewBox="0 0 ' . $w . ' ' . $hgt . '" class="chart" role="img" aria-label="応答時間の推移">'
        . $fails . '<polyline points="' . implode(' ', $line) . '" class="rt-line"/></svg>'
        . '<p class="muted small">最大 ' . number_format($max) . ' ミリ秒／赤い線はつながらなかった時刻</p>';
}

page_header($site['name']);
?>
<h1><?= h($site['name']) ?></h1>
<p class="muted"><?= h($site['url']) ?></p>

<section class="card hero">
  <div>
    <p class="state"><?= h(state_label($state)) ?></p>
    <p class="bubble"><?= h(character_line($state, $scan['grade'] ?? null, $certDays)) ?></p>
  </div>
  <div class="grade big grade-<?= h($scan['grade'] ?? 'none') ?>"><?= h($scan['grade'] ?? '－') ?></div>
</section>

<?php if ($scan !== null && $prev !== null && $scan['grade'] < $prev['grade']): ?>
  <p class="good">前回（<?= h($prev['grade']) ?>）より改善しました！</p>
<?php elseif ($scan !== null && $prev !== null && $scan['grade'] > $prev['grade']): ?>
  <p class="warn">前回（<?= h($prev['grade']) ?>）より下がりました。</p>
<?php endif; ?>

<section class="card">
  <h2>この24時間</h2>
  <p>稼働率：<strong><?= $uptime === null ? 'まだデータがありません' : h((string)$uptime) . '%' ?></strong>
    <?php if ($stat['avg_ms'] !== null): ?>／平均の応答時間：<strong><?= h(number_format((float)$stat['avg_ms'])) ?> ミリ秒</strong><?php endif; ?>
  </p>
  <?= response_chart($points) ?>
</section>

<section class="card">
  <h2>健康診断の結果</h2>
  <?php if ($scan === null): ?>
    <p>まだ診断していません。少し待つか、「今すぐ診断」を押してください。</p>
  <?php else: ?>
    <p class="muted small">診断した日時：<?= h($scan['scanned_at']) ?>
      <?php if ($scan['cert_expires_at'] !== null): ?>／証明書の期限：<?= h($scan['cert_expires_at']) ?><?php endif; ?></p>
    <?php if ($findings === []): ?>
      <p class="good">指摘はありません。この調子！</p>
    <?php endif; ?>
    <?php foreach ($findings as $f): $a = advice_for($f['kind']); ?>
      <details class="finding level-<?= h($f['level']) ?>">
        <summary><span class="badge"><?= h(level_label($f['level'])) ?></span> <?= h($a['title'] ?? $f['kind']) ?></summary>
        <p><strong>何が：</strong><?= h($f['message']) ?></p>
        <?php if ($a !== null): ?>
          <p><strong>なぜ危ない：</strong><?= h($a['why']) ?></p>
          <p><strong>どう直す：</strong></p>
          <ol><?php foreach ($a['steps'] as $step): ?><li><?= h($step) ?></li><?php endforeach; ?></ol>
          <?php if (isset($a['term'])): ?><p class="muted small">💡 <?= h($a['term']) ?></p><?php endif; ?>
        <?php endif; ?>
      </details>
    <?php endforeach; ?>
  <?php endif; ?>
  <form method="post" action="scan_request.php" class="inline">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>">
    <button <?= $site['scan_requested_at'] !== null ? 'disabled' : '' ?>><?= $site['scan_requested_at'] !== null ? '診断を待っています…' : '今すぐ診断' ?></button>
  </form>
</section>

<section class="card">
  <h2>異常の履歴（最近20件）</h2>
  <?php if ($incidents === []): ?>
    <p>異常はありません。</p>
  <?php else: ?>
    <table>
      <tr><th>時刻</th><th>判定</th><th>ステータス</th><th>応答時間</th><th>キーワード</th></tr>
      <?php foreach ($incidents as $c): ?>
        <tr>
          <td><?= h($c['checked_at']) ?></td>
          <td><?= h($c['result'] === 'fail' ? '🔴 失敗' : '🟡 遅い') ?></td>
          <td><?= h($c['status_code'] === null ? 'つながらない' : (string)$c['status_code']) ?></td>
          <td><?= h($c['response_ms'] === null ? '－' : number_format((int)$c['response_ms']) . ' ms') ?></td>
          <td><?= h($c['keyword_ok'] === null ? '－' : ((int)$c['keyword_ok'] === 1 ? 'あり' : 'なし')) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</section>

<section class="card danger-zone">
  <h2>このサイトを削除</h2>
  <p class="muted small">監視をやめて、これまでの結果もすべて消します。元に戻せません。</p>
  <form method="post" action="site_delete.php">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>">
    <label class="check"><input type="checkbox" name="confirm" value="1" required> 削除してよいです</label>
    <button class="danger">削除する</button>
  </form>
</section>
<?php
page_footer();
