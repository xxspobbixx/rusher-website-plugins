<?php
// Gäste-Hilfe — Admin-Seite: Begrüßung + Standardantwort.
declare(strict_types=1);
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Hilfe-Chat für Gäste (hilfe.php) mit FAQ-Stichwortsuche.',
]);
?>
<div class="card">
  <h2>Einstellungen</h2>
  <?php echo pluginSettingsForm($pluginSlug, [
    ['key' => 'begruessung', 'label' => 'Begrüßung', 'type' => 'textarea', 'default' => 'Hallo! Ich bin die Hilfe der Rusher-Website. Frag mich einfach — ich suche die passende Antwort aus den FAQ.'],
    ['key' => 'standard_antwort', 'label' => 'Standardantwort (wenn nichts passt)', 'type' => 'textarea', 'default' => 'Dazu finde ich leider keine Antwort. Bitte registriere dich kostenlos — als Mitglied helfen dir das Team und die Community im Forum weiter.'],
  ]); ?>
  <p class="muted">Die Antworten kommen aus den FAQ (Admin → Inhalte → FAQ). Die Suche vergleicht Stichwörter (mind. 3 Zeichen) in Frage und Antwort.</p>
  <p><a class="btn" href="../hilfe.php">Gäste-Hilfe ansehen →</a></p>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
