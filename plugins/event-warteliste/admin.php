<?php
// Event-Warteliste — Admin-Seite: Übersicht Wartelisten + Limit-Hinweis.
declare(strict_types=1);
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Teilnehmerlimit mit Warteliste und automatischem Nachrücken.',
]);
$rows = [];
try {
    $rows = $pdo->query("SELECT e.id, e.title, e.max_participants, COUNT(CASE WHEN r.status = 'registered' THEN 1 END) AS reg, COUNT(CASE WHEN r.status = 'waitlist' THEN 1 END) AS wait FROM {events} e LEFT JOIN {event_registrations} r ON r.event_id = e.id GROUP BY e.id ORDER BY e.event_date DESC LIMIT 20")->fetchAll();
} catch (Throwable $ex) {
}
?>
<div class="card">
  <h2>Wartelisten (letzte 20 Events)</h2>
  <?php if ($rows === []): ?><p class="muted">Keine Events vorhanden.</p>
  <?php else: ?>
  <ul class="news-list">
    <?php foreach ($rows as $r): ?>
      <li><strong><?php echo e((string) $r['title']); ?></strong> — <?php echo (int) $r['reg']; ?> angemeldet<?php echo ((int) $r['max_participants'] > 0) ? ' / max. ' . (int) $r['max_participants'] : ''; ?> · <?php echo (int) $r['wait']; ?> auf der Warteliste</li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <p class="muted">Das Limit stellst du in Admin → Inhalte → Events beim Event ein (Feld „Max. Teilnehmer"). Sagt ein angemeldetes Mitglied ab, rückt automatisch der älteste Wartelisten-Eintrag nach und bekommt eine Benachrichtigung. Ohne das Plugin gilt wie bisher: ausgebucht = keine Anmeldung.</p>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
