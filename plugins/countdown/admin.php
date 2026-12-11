<?php
// Countdown — Admin-Seite: Anzeige an/aus + Vorschau.
declare(strict_types=1);
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Countdown bis zum nächsten Event auf der Startseite.',
]);
?>
<div class="card">
  <h2>Einstellungen</h2>
  <?php echo pluginSettingsForm($pluginSlug, [
    ['key' => 'anzeigen', 'label' => 'Countdown auf der Startseite anzeigen', 'type' => 'checkbox', 'default' => '1'],
  ]); ?>
</div>
<div class="card">
  <h2>Vorschau</h2>
  <?php $ev = countdownNextEvent(); ?>
  <?php if ($ev === null): ?><p class="muted">Kein kommendes Event vorhanden (oder Anzeige ausgeschaltet) — dann ist kein Countdown sichtbar.</p>
  <?php else: ?><p>Nächstes Event: <strong><?php echo e((string) ($ev['title'] ?? '')); ?></strong> am <?php echo e(formatDate((string) ($ev['event_date'] ?? ''))); ?>.</p>
  <?php endif; ?>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
