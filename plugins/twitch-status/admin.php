<?php
// Twitch-Status — Admin-Seite: Kanalname + Client-ID + Client-Secret.
declare(strict_types=1);
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Zeigt den Live-Status des Twitch-Kanals auf Startseite und streams.php.',
]);
?>
<div class="card">
  <h2>Einstellungen</h2>
  <p class="muted">Client-ID und Client-Secret gibt es im Twitch Developer-Portal (dev.twitch.tv → Applications → Register). Ohne diese Angaben zeigt die Seite nur den Hinweis „Live-Status nicht eingerichtet" — kein Fehler.</p>
  <?php echo pluginSettingsForm($pluginSlug, [
    ['key' => 'channel', 'label' => 'Twitch-Kanal', 'type' => 'text', 'default' => 'Rusher2510_', 'hint' => 'Ohne https://, nur der Kanalname.'],
    ['key' => 'client_id', 'label' => 'Client-ID', 'type' => 'text'],
    ['key' => 'client_secret', 'label' => 'Client-Secret', 'type' => 'password', 'secret' => true],
  ]); ?>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
