<?php
// Frage des Tages — Admin-Seite: Fragen anlegen (Liste + Formular).
declare(strict_types=1);
$msg = '';
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aktion'] ?? '') === 'frage_anlegen') {
    csrf_check();
    $q = trim((string) ($_POST['frage'] ?? ''));
    if ($q === '' || mb_strlen($q) > 300) {
        $err = 'Bitte eine Frage (max. 300 Zeichen) angeben.';
    } else {
        $pdo->prepare('INSERT INTO {daily_questions} (question) VALUES (:q)')->execute([':q' => $q]);
        $msg = 'Frage angelegt.';
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aktion'] ?? '') === 'frage_loeschen') {
    csrf_check();
    $pdo->prepare('DELETE FROM {daily_answers} WHERE question_id = :id')->execute([':id' => (int) ($_POST['id'] ?? 0)]);
    $pdo->prepare('DELETE FROM {daily_questions} WHERE id = :id')->execute([':id' => (int) ($_POST['id'] ?? 0)]);
    $msg = 'Frage gelöscht.';
}
$questions = [];
try {
    $questions = $pdo->query('SELECT q.*, (SELECT COUNT(*) FROM {daily_answers} a WHERE a.question_id = q.id) AS antworten FROM {daily_questions} q ORDER BY q.id ASC')->fetchAll();
} catch (Throwable $ex) {
}
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Jeden Tag eine Frage — die Fragen rotieren nach Tag im Jahr.',
]);
?>
<?php if ($msg !== ''): ?><p class="alert"><?php echo e($msg); ?></p><?php endif; ?>
<?php if ($err !== ''): ?><p class="alert alert-error"><?php echo e($err); ?></p><?php endif; ?>
<div class="card">
  <h2>Neue Frage</h2>
  <form method="post" action="plugin.php?plugin=<?php echo e($pluginSlug); ?>" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="aktion" value="frage_anlegen">
    <label>Frage (max. 300 Zeichen)
      <input type="text" name="frage" required maxlength="300" placeholder="z. B. Welches Spiel spielst du gerade am liebsten?">
    </label>
    <button class="btn" type="submit">Frage anlegen</button>
  </form>
</div>
<div class="card">
  <h2>Fragen (<?php echo count($questions); ?>)</h2>
  <?php if ($questions === []): ?><p class="muted">Noch keine Fragen — mindestens 30 als Seed sind in der Migration enthalten.</p>
  <?php else: ?>
  <ul class="news-list">
    <?php foreach ($questions as $q): ?>
      <li><?php echo e((string) $q['question']); ?> <span class="muted small">(<?php echo (int) $q['antworten']; ?> Antworten gesamt)</span>
        <form method="post" action="plugin.php?plugin=<?php echo e($pluginSlug); ?>" class="inline-form" data-confirm="Frage wirklich löschen?">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
          <input type="hidden" name="aktion" value="frage_loeschen">
          <input type="hidden" name="id" value="<?php echo (int) $q['id']; ?>">
          <button class="link-danger" type="submit">Löschen</button>
        </form>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <p><a class="btn" href="../frage.php">Frage des Tages ansehen →</a></p>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
