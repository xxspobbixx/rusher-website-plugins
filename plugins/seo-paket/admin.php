<?php
// SEO-Paket — Admin-Seite: Meta-Beschreibung + Links zu robots/sitemap.
declare(strict_types=1);
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Meta-Tags, Open Graph, Canonical, robots.txt und XML-Sitemap.',
]);
?>
<div class="card">
  <h2>Einstellungen</h2>
  <?php echo pluginSettingsForm($pluginSlug, [
    ['key' => 'meta_description', 'label' => 'Meta-Beschreibung', 'type' => 'textarea', 'hint' => 'Standard: Beschreibung aus den Einstellungen.'],
  ]); ?>
</div>
<div class="card">
  <h2>Prüfen</h2>
  <p><a class="btn btn-small" href="../robots.php" target="_blank" rel="noopener">robots.txt ansehen ↗</a> <a class="btn btn-small" href="../sitemap.php" target="_blank" rel="noopener">Sitemap ansehen ↗</a></p>
  <p class="muted">Die Sitemap enthält die öffentlichen Seiten, veröffentlichte Artikel und Events. robots.txt und Sitemap laden nur, wenn das Plugin aktiv ist.</p>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
