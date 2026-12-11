<?php
// Versionsverlauf — Admin-Seite: Revisionen je Artikel/News + Wiederherstellen.
declare(strict_types=1);
$msg = '';
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aktion'] ?? '') === 'wiederherstellen') {
    csrf_check();
    if (revisionRestore((int) ($_POST['id'] ?? 0))) {
        $msg = 'Alter Stand wiederhergestellt (der vorherige Stand wurde als neue Revision gesichert).';
    } else {
        $err = 'Wiederherstellen fehlgeschlagen.';
    }
}
$kind = (string) ($_GET['art'] ?? 'artikel');
if (!in_array($kind, ['artikel', 'news'], true)) {
    $kind = 'artikel';
}
$items = [];
try {
    if ($kind === 'artikel') {
        $items = $pdo->query('SELECT id, title FROM {articles} ORDER BY title ASC LIMIT 100')->fetchAll();
    } else {
        $items = $pdo->query('SELECT id, title FROM {news} ORDER BY created_at DESC LIMIT 100')->fetchAll();
    }
} catch (Throwable $ex) {
}
$viewId = (int) ($_GET['id'] ?? 0);
$revisions = $viewId > 0 ? revisionList($kind, $viewId) : [];
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Alte Stände von Artikeln und News (letzte 10 pro Eintrag) — wiederherstellbar.',
]);
?>
<?php if ($msg !== ''): ?><p class="alert"><?php echo e($msg); ?></p><?php endif; ?>
<?php if ($err !== ''): ?><p class="alert alert-error"><?php echo e($err); ?></p><?php endif; ?>
<p><a class="btn btn-small<?php echo $kind === 'artikel' ? '' : ' btn-ghost'; ?>" href="plugin.php?plugin=<?php echo e($pluginSlug); ?>&art=artikel">Artikel</a> <a class="btn btn-small<?php echo $kind === 'news' ? '' : ' btn-ghost'; ?>" href="plugin.php?plugin=<?php echo e($pluginSlug); ?>&art=news">News</a></p>
<div class="card">
  <h2><?php echo $kind === 'artikel' ? 'Artikel' : 'News'; ?></h2>
  <ul class="news-list">
    <?php foreach ($items as $it): ?>
      <li><a href="plugin.php?plugin=<?php echo e($pluginSlug); ?>&art=<?php echo $kind; ?>&id=<?php echo (int) $it['id']; ?>"><?php echo e((string) $it['title']); ?></a> (<?php echo count(revisionList($kind, (int) $it['id'])); ?> Revisionen)</li>
    <?php endforeach; ?>
  </ul>
</div>
<?php if ($viewId > 0): ?>
<div class="card">
  <h2>Revisionen</h2>
  <?php if ($revisions === []): ?><p class="muted">Keine Revisionen für diesen Eintrag (Revisionen entstehen beim Speichern, wenn das Plugin aktiv ist).</p>
  <?php else: ?>
  <ul class="news-list">
    <?php foreach ($revisions as $r): ?>
      <li><strong><?php echo e(formatDateTime((string) $r['created_at'])); ?></strong> — <?php echo e((string) $r['title']); ?> (<?php echo mb_strlen((string) $r['content']); ?> Zeichen)
        <form method="post" action="plugin.php?plugin=<?php echo e($pluginSlug); ?>&art=<?php echo $kind; ?>&id=<?php echo $viewId; ?>" class="inline-form" data-confirm="Diesen alten Stand wiederherstellen? Der aktuelle Stand wird vorher als neue Revision gesichert.">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
          <input type="hidden" name="aktion" value="wiederherstellen">
          <input type="hidden" name="id" value="<?php echo (int) $r['id']; ?>">
          <button class="btn btn-small" type="submit">Wiederherstellen</button>
        </form>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</div>
<?php endif; ?>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
