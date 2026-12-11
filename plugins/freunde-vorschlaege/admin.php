<?php
// Freunde-Vorschläge — Admin-Seite: Erklärung + Test.
declare(strict_types=1);
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => '„Kennst du …?“ auf freunde.php — Mitglieder mit gemeinsamen Freunden oder gleicher Squad (max. 5).',
]);
?>
<div class="card">
  <h2>So funktioniert es</h2>
  <p>Die Vorschläge erscheinen auf der Freunde-Seite unter der Überschrift „Kennst du …?".</p>
  <ul class="news-list">
    <li><strong>Mit Freunden:</strong> Freunde der Freunde (nach Anzahl gemeinsamer Freunde sortiert), aufgefüllt mit Mitgliedern aus den eigenen Squads.</li>
    <li><strong>Ohne Freunde:</strong> Mitglieder aus den eigenen Squads.</li>
    <li><strong>Nur aktive Mitglieder</strong> werden vorgeschlagen, nie man selbst und nie bereits bestehende Freunde.</li>
  </ul>
  <p class="muted">Das Plugin hat keine eigenen Einstellungen — es ist an oder aus.</p>
  <p><a class="btn" href="../freunde.php">Freunde-Seite ansehen →</a></p>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
