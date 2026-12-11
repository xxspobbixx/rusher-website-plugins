<?php
// Willkommens-Paket — Admin-Seite: Übersicht neuer Mitglieder + Fortschritt.
declare(strict_types=1);
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Onboarding-Checkliste für neue Mitglieder (erste 7 Tage) mit +25 Punkten bei Abschluss.',
]);
$newMembers = [];
try {
    $newMembers = $pdo->query('SELECT * FROM {members} WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY created_at DESC LIMIT 20')->fetchAll();
} catch (Throwable $ex) {
}
?>
<div class="card">
  <h2>Neue Mitglieder (letzte 7 Tage, <?php echo count($newMembers); ?>)</h2>
  <?php if ($newMembers === []): ?><p class="muted">Keine neuen Mitglieder in den letzten 7 Tagen.</p>
  <?php else: ?>
  <ul class="news-list">
    <?php foreach ($newMembers as $m): ?>
      <?php $wp = welcomeProgress($m); ?>
      <li><a href="../profil.php?user=<?php echo urlencode((string) $m['username']); ?>"><?php echo e((string) $m['display_name']); ?></a> — <?php echo $wp['done']; ?> von <?php echo $wp['total']; ?> Schritten<?php echo $wp['complete'] ? ' ✅ abgeschlossen' : ''; ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <p class="muted">Schritte: Profilbild, Bio, erster Wall-Beitrag, erster Freund. Bei Abschluss einmalig +25 Punkte (ref_key-Schutz).</p>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
