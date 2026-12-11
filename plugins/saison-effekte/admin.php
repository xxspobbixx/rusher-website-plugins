<?php
// Saison-Effekte — Admin-Seite: Schnee + Konfetti an/aus.
declare(strict_types=1);
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Schneeflocken im Winter (Dezember–Februar) und Konfetti bei Erfolgen.',
]);
?>
<div class="card">
  <h2>Einstellungen</h2>
  <?php echo pluginSettingsForm($pluginSlug, [
    ['key' => 'schnee', 'label' => 'Schneeflocken im Winter anzeigen', 'type' => 'checkbox', 'default' => '1'],
    ['key' => 'konfetti', 'label' => 'Konfetti bei Erfolgen (Badge, Level-Up)', 'type' => 'checkbox', 'default' => '1'],
  ]); ?>
  <p class="muted">Aktuell ist <?php echo saisonIsWinter() ? 'Winter — Schneeflocken sind aktiv (wenn eingeschaltet).' : 'kein Winter — Schneeflocken pausieren bis Dezember.'; ?> Konfetti erscheint, wenn ein Badge freigeschaltet oder ein Level erreicht wird.</p>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
