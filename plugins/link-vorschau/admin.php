<?php
// Link-Vorschau — Admin-Seite: Testfeld (URL eingeben → Vorschau testen).
declare(strict_types=1);
$preview = '';
$testUrl = trim((string) ($_POST['test_url'] ?? ''));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $testUrl !== '') {
    csrf_check();
    $preview = linkPreviewHtml('Test: ' . $testUrl);
}
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Vorschaukarte (Titel + Domain) für den ersten externen Link unter Wall-Beiträgen.',
]);
?>
<div class="card">
  <h2>Vorschau testen</h2>
  <p class="muted">Titel wird serverseitig geholt (Timeout 3 s). Bei ungültigem Link oder Fehler gibt es keine Karte — und keinen Fehler.</p>
  <form method="post" action="plugin.php?plugin=<?php echo e($pluginSlug); ?>" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
    <label>URL testen
      <input type="url" name="test_url" required maxlength="500" value="<?php echo e($testUrl); ?>" placeholder="https://example.com/artikel">
    </label>
    <button class="btn" type="submit">Vorschau laden</button>
  </form>
  <?php if ($_SERVER['REQUEST_METHOD'] === 'POST'): ?>
    <?php if ($preview !== ''): ?><?php echo $preview; ?>
    <?php else: ?><p class="muted">Keine Vorschau möglich (ungültiger Link, kein Titel gefunden oder Seite nicht erreichbar).</p><?php endif; ?>
  <?php endif; ?>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
