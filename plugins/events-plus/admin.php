<?php
// Events-Plus — Admin-Seite: Erklärung + Erinnerungen manuell auslösen.
declare(strict_types=1);
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aktion'] ?? '') === 'erinnern') {
    csrf_check();
    eventsReminderCheck();
    $msg = 'Erinnerungen geprüft und (falls fällig) versendet.';
}
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Kalender-Export (.ics) für Events und Erinnerung 1 Tag vorher.',
]);
?>
<?php if ($msg !== ''): ?><p class="alert"><?php echo e($msg); ?></p><?php endif; ?>
<div class="card">
  <h2>So funktioniert es</h2>
  <ul class="news-list">
    <li><strong>.ics-Export:</strong> Auf events.php erscheint bei jedem Event ein Button „📅 In den Kalender (.ics)" — die Datei lädt event-ics.php?id=… und enthält Titel, Beschreibung, Ort und Zeit.</li>
    <li><strong>Erinnerung:</strong> 1 Tag vor einem Event bekommen alle angemeldeten Mitglieder eine Benachrichtigung („Morgen ist das Event …"). Die Prüfung läuft bei jedem Aufruf von events.php — einmalig pro Mitglied und Event.</li>
  </ul>
  <form method="post" action="plugin.php?plugin=<?php echo e($pluginSlug); ?>">
    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="aktion" value="erinnern">
    <button class="btn" type="submit">Erinnerungen jetzt prüfen</button>
  </form>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
