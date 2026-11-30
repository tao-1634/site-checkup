<?php
// サイト一覧
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();
$userId = require_login();
$db = db();

// 自分のサイトだけを取る（必ず user_id で絞る）
$st = $db->prepare(
    'SELECT s.id, s.name, s.url, s.verified_at,
            (SELECT MAX(checked_at) FROM checks c WHERE c.site_id = s.id) AS last_checked,
            (SELECT grade FROM scans sc WHERE sc.site_id = s.id ORDER BY sc.scanned_at DESC, sc.id DESC LIMIT 1) AS grade,
            (SELECT cert_expires_at FROM scans sc WHERE sc.site_id = s.id ORDER BY sc.scanned_at DESC, sc.id DESC LIMIT 1) AS cert_expires_at
       FROM sites s
      WHERE s.user_id = ?
      ORDER BY s.created_at'
);
$st->execute([$userId]);
$sites = $st->fetchAll();

// 監視の監視：確認ずみのサイトがあるのに、最後のチェックが15分より古ければ知らせる
$latest = null;
$hasVerified = false;
foreach ($sites as $s) {
    if ($s['verified_at'] !== null) {
        $hasVerified = true;
        if ($s['last_checked'] !== null && ($latest === null || $s['last_checked'] > $latest)) {
            $latest = $s['last_checked'];
        }
    }
}
$monitorStopped = $hasVerified && ($latest === null || strtotime($latest) < time() - 15 * 60);

page_header('サイト一覧');
?>
<h1>サイト一覧</h1>
<?php if ($monitorStopped): ?>
  <p class="warn">監視が止まっているかもしれません（最後のチェック：<?= h($latest ?? 'まだありません') ?>）。</p>
<?php endif; ?>

<?php if ($sites === []): ?>
  <section class="card">
    <p>まだサイトが登録されていません。</p>
    <p><a class="button" href="site_add.php">サイトを追加する</a></p>
  </section>
<?php endif; ?>

<div class="grid">
<?php foreach ($sites as $s):
    $state = $s['verified_at'] === null ? 'unknown' : current_state($db, (int)$s['id']);
    $certDays = $s['cert_expires_at'] !== null ? (int)floor((strtotime($s['cert_expires_at']) - time()) / 86400) : null;
?>
  <a class="card site" href="<?= $s['verified_at'] === null ? 'site_verify.php' : 'site.php' ?>?id=<?= (int)$s['id'] ?>">
    <div class="site-head">
      <strong><?= h($s['name']) ?></strong>
      <span class="grade grade-<?= h($s['grade'] ?? 'none') ?>"><?= h($s['grade'] ?? '－') ?></span>
    </div>
    <div class="muted small"><?= h($s['url']) ?></div>
    <?php if ($s['verified_at'] === null): ?>
      <p class="warn small">所有の確認がまだです。確認が終わるまで、チェックは始まりません。</p>
    <?php else: ?>
      <p><?= h(state_label($state)) ?></p>
      <p class="bubble"><?= h(character_line($state, $s['grade'], $certDays)) ?></p>
      <p class="muted small">最終チェック：<?= h($s['last_checked'] ?? 'まだ') ?></p>
    <?php endif; ?>
  </a>
<?php endforeach; ?>
</div>
<?php
page_footer();
