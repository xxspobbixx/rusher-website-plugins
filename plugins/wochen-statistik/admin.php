<?php
// Wochen-Statistik — Admin-Seite: Vorschau der aktuellen Wochen-Auswertung.
declare(strict_types=1);
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Wöchentliche Auswertung aus den echten Daten der letzten 7 Tage.',
]);
$stats = weeklyStats();
?>
<div class="card">
  <h2>Diese Woche</h2>
  <p><strong>Top 5 Punkte:</strong> <?php echo $stats['top_points'] === [] ? '—' : implode(', ', array_map(fn($r) => e((string) $r['display_name']) . ' (' . (int) $r['pts'] . ')', $stats['top_points'])); ?></p>
  <p><strong>Top 5 Wall:</strong> <?php echo $stats['top_wall'] === [] ? '—' : implode(', ', array_map(fn($r) => e((string) $r['display_name']) . ' (' . (int) $r['c'] . ')', $stats['top_wall'])); ?></p>
  <p><strong>Top 5 Forum:</strong> <?php echo $stats['top_forum'] === [] ? '—' : implode(', ', array_map(fn($r) => e((string) $r['display_name']) . ' (' . (int) $r['c'] . ')', $stats['top_forum'])); ?></p>
  <p><strong>Neue Mitglieder:</strong> <?php echo count($stats['new_members']); ?> · <strong>Aktivste Themen:</strong> <?php echo count($stats['active_topics']); ?></p>
  <p><a class="btn" href="../wochenstatistik.php">Wochenstatistik ansehen →</a></p>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
