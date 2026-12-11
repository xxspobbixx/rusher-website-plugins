<?php
// Telegram-Bridge — Admin-Seite: Bot-Token + Chat-ID (nur gesetzt/nicht
// gesetzt), Event-Auswahl, Test-Button.
declare(strict_types=1);
$testMsg = '';
$testErr = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aktion'] ?? '') === 'test') {
    csrf_check();
    $res = telegramBridgeSend('Test vom Rusher-Website — die Telegram-Bridge funktioniert. ✅');
    if ($res['ok']) {
        $testMsg = 'Test-Nachricht gesendet — bitte im Telegram-Chat prüfen.';
    } else {
        $testErr = 'Test fehlgeschlagen: ' . (string) ($res['error'] ?? 'Unbekannter Fehler.');
    }
}
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Sendet neue Wall-Beiträge, Forum-Themen und Events an einen Telegram-Chat.',
]);
?>
<?php if ($testMsg !== ''): ?><p class="alert"><?php echo e($testMsg); ?></p><?php endif; ?>
<?php if ($testErr !== ''): ?><p class="alert alert-error"><?php echo e($testErr); ?></p><?php endif; ?>
<div class="card">
  <h2>Einstellungen</h2>
  <p class="muted">Bot-Token vom @BotFather, Chat-ID z. B. über @userinfobot oder die Gruppen-ID (negativ bei Gruppen).</p>
  <?php echo pluginSettingsForm($pluginSlug, [
    ['key' => 'bot_token', 'label' => 'Bot-Token', 'type' => 'password', 'secret' => true],
    ['key' => 'chat_id', 'label' => 'Chat-ID', 'type' => 'text', 'hint' => 'Z. B. 123456789 oder -1001234567890 für Gruppen.'],
    ['key' => 'send_wall', 'label' => 'Wall-Beiträge senden', 'type' => 'checkbox', 'default' => '1'],
    ['key' => 'send_forum', 'label' => 'Forum-Themen senden', 'type' => 'checkbox', 'default' => '1'],
    ['key' => 'send_event', 'label' => 'Events senden', 'type' => 'checkbox', 'default' => '1'],
  ]); ?>
</div>
<div class="card">
  <h2>Test</h2>
  <p class="muted">Sendet „Test vom Rusher-Website" an den Telegram-Chat. Ohne Token/Chat-ID passiert nichts.</p>
  <form method="post" action="plugin.php?plugin=<?php echo e($pluginSlug); ?>">
    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="aktion" value="test">
    <button class="btn" type="submit">Test-Nachricht senden</button>
  </form>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
