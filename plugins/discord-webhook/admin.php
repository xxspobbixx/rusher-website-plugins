<?php
// Discord-Webhook — Admin-Seite: Webhook-URL (nur gesetzt/nicht gesetzt),
// Event-Auswahl, Test-Button. $pdo, $pluginMeta, $pluginSlug stehen zur
// Verfügung (admin/plugin.php). Nur für Panel-Admins.
declare(strict_types=1);
$testMsg = '';
$testErr = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aktion'] ?? '') === 'test') {
    csrf_check();
    $res = discordWebhookSend('Test vom Rusher-Website — der Discord-Webhook funktioniert. ✅');
    if ($res['ok']) {
        $testMsg = 'Test-Nachricht gesendet — bitte im Discord-Kanal prüfen.';
    } else {
        $testErr = 'Test fehlgeschlagen: ' . (string) ($res['error'] ?? 'Unbekannter Fehler.');
    }
}
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Sendet neue Wall-Beiträge, Forum-Themen und Events an einen Discord-Webhook.',
]);
?>
<?php if ($testMsg !== ''): ?><p class="alert"><?php echo e($testMsg); ?></p><?php endif; ?>
<?php if ($testErr !== ''): ?><p class="alert alert-error"><?php echo e($testErr); ?></p><?php endif; ?>
<div class="card">
  <h2>Einstellungen</h2>
  <?php echo pluginSettingsForm($pluginSlug, [
    ['key' => 'webhook_url', 'label' => 'Discord-Webhook-URL', 'type' => 'password', 'secret' => true, 'hint' => 'Aus dem Discord-Kanal: Kanal-Einstellungen → Integrationen → Webhooks → Webhook-URL kopieren.'],
    ['key' => 'send_wall', 'label' => 'Wall-Beiträge senden', 'type' => 'checkbox', 'default' => '1'],
    ['key' => 'send_forum', 'label' => 'Forum-Themen senden', 'type' => 'checkbox', 'default' => '1'],
    ['key' => 'send_event', 'label' => 'Events senden', 'type' => 'checkbox', 'default' => '1'],
  ]); ?>
</div>
<div class="card">
  <h2>Test</h2>
  <p class="muted">Sendet „Test vom Rusher-Website" an den Webhook. Ohne eingetragene URL passiert nichts.</p>
  <form method="post" action="plugin.php?plugin=<?php echo e($pluginSlug); ?>">
    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="aktion" value="test">
    <button class="btn" type="submit">Test-Nachricht senden</button>
  </form>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
