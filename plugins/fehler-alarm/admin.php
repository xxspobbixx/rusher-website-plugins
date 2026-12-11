<?php
// Fehler-Alarm — Admin-Seite: letzte 50 Fehler + löschen.
declare(strict_types=1);
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aktion'] ?? '') === 'leeren') {
    csrf_check();
    try {
        $pdo->exec('DELETE FROM {error_log}');
        $msg = 'Fehler-Protokoll geleert.';
    } catch (Throwable $ex) {
        $msg = 'Fehler-Protokoll konnte nicht geleert werden.';
    }
}
$rows = [];
try {
    $rows = $pdo->query('SELECT * FROM {error_log} ORDER BY created_at DESC, id DESC LIMIT 50')->fetchAll();
} catch (Throwable $ex) {
}
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Fatale PHP-Fehler (E_ERROR/E_PARSE) — nur Datei/Zeile/Meldung, keine Geheimnisse.',
]);
?>
<?php if ($msg !== ''): ?><p class="alert"><?php echo e($msg); ?></p><?php endif; ?>
<div class="card">
  <h2>Letzte Fehler (<?php echo count($rows); ?>)</h2>
  <?php if ($rows === []): ?><p class="muted">Keine Fehler protokolliert. 🎉</p>
  <?php else: ?>
  <ul class="news-list">
    <?php foreach ($rows as $r): ?>
      <li><strong><?php echo e((string) $r['type']); ?></strong> — <?php echo e((string) $r['message']); ?><br><span class="muted small"><?php echo e((string) $r['file']); ?>:<?php echo (int) $r['line']; ?> · <?php echo e(formatDateTime((string) $r['created_at'])); ?></span></li>
    <?php endforeach; ?>
  </ul>
  <form method="post" action="plugin.php?plugin=<?php echo e($pluginSlug); ?>" data-confirm="Fehler-Protokoll wirklich leeren?">
    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="aktion" value="leeren">
    <button class="btn btn-danger" type="submit">Protokoll leeren</button>
  </form>
  <?php endif; ?>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
