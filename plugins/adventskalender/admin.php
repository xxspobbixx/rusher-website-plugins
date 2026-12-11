<?php
// Adventskalender — Admin-Seite: Übersicht, wie viele Türchen geöffnet wurden.
declare(strict_types=1);
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => '24 Türchen im Dezember — Punkte, Streak-Bonus an Tag 7/14/24, Badge an Tag 24.',
]);
$stats = ['tueren' => 0, 'punkte' => 0, 'mitglieder' => 0];
try {
    $stats['tueren'] = (int) $pdo->query('SELECT COUNT(*) FROM {advent_opens} WHERE year = ' . (int) date('Y'))->fetchColumn();
    $stats['punkte'] = (int) $pdo->query('SELECT COALESCE(SUM(reward_points), 0) FROM {advent_opens} WHERE year = ' . (int) date('Y'))->fetchColumn();
    $stats['mitglieder'] = (int) $pdo->query('SELECT COUNT(DISTINCT member_id) FROM {advent_opens} WHERE year = ' . (int) date('Y'))->fetchColumn();
} catch (Throwable $ex) {
}
?>
<div class="card">
  <h2>Statistik <?php echo (int) date('Y'); ?></h2>
  <p><?php echo $stats['tueren']; ?> Türchen geöffnet · <?php echo $stats['punkte']; ?> Punkte verschenkt · <?php echo $stats['mitglieder']; ?> Mitglieder haben mitgemacht.</p>
  <p class="muted">Türchen 1–24, eins pro Tag ab dem jeweiligen Datum. Belohnung 5–50 Punkte (deterministisch je Mitglied und Tag), +25 Bonus an Tag 7, 14 und 24. Tag 24 schaltet zusätzlich das Badge „Adventskalender" frei. Außerhalb Dezember zeigt advent.php nur den Hinweis auf den Start am 1. Dezember.</p>
  <p><a class="btn" href="../advent.php">Adventskalender ansehen →</a></p>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
