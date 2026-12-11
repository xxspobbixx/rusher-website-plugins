<?php
// Benachrichtigungs-Einstellungen — Admin-Seite: Erklärung + Übersicht,
// wie viele Mitglieder einen Typ stummgeschaltet haben.
declare(strict_types=1);
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Mitglieder schalten Benachrichtigungen pro Typ ein und aus (in Mein Profil / Benachrichtigungen).',
]);
$rows = [];
try {
    $rows = $pdo->query("SELECT type, COUNT(*) AS c FROM {member_notify_prefs} WHERE enabled = 0 GROUP BY type ORDER BY c DESC")->fetchAll();
} catch (Throwable $ex) {
}
?>
<div class="card">
  <h2>Stummgeschaltete Typen</h2>
  <?php if ($rows === []): ?><p class="muted">Kein Mitglied hat einen Typ stummgeschaltet.</p>
  <?php else: ?>
  <ul class="news-list">
    <?php foreach ($rows as $r): ?>
      <li><?php echo e(notifyTypes()[(string) $r['type']] ?? (string) $r['type']); ?> — <?php echo (int) $r['c']; ?> Mitglied(er) stumm</li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <p class="muted">Standard: alle Typen sind eingeschaltet. Die Einstellung wirkt nur, wenn das Plugin aktiv ist — sonst bekommen alle alle Benachrichtigungen.</p>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
