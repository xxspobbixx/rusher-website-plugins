<?php
// Quiz-Editor — Admin-Seite: Freigabe wartender Quizze + Übersicht.
declare(strict_types=1);
$msg = '';
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aktion'] ?? '') === 'freigabe') {
    csrf_check();
    if (memberQuizSetStatus((int) ($_POST['id'] ?? 0), (string) ($_POST['status'] ?? ''))) {
        $msg = 'Status geändert.';
    } else {
        $err = 'Ungültiger Status.';
    }
}
$waiting = [];
$all = [];
try {
    $waiting = $pdo->query("SELECT q.*, m.display_name FROM {member_quizzes} q JOIN {members} m ON m.id = q.member_id WHERE q.status = 'wartet' ORDER BY q.created_at ASC")->fetchAll();
    $all = $pdo->query("SELECT q.*, m.display_name FROM {member_quizzes} q JOIN {members} m ON m.id = q.member_id WHERE q.status != 'wartet' ORDER BY q.created_at DESC LIMIT 50")->fetchAll();
} catch (Throwable $ex) {
}
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Mitglieder-Quizze freigeben — neue Quizze sind erst nach Freigabe spielbar.',
]);
?>
<?php if ($msg !== ''): ?><p class="alert"><?php echo e($msg); ?></p><?php endif; ?>
<?php if ($err !== ''): ?><p class="alert alert-error"><?php echo e($err); ?></p><?php endif; ?>
<div class="card">
  <h2>Wartet auf Freigabe (<?php echo count($waiting); ?>)</h2>
  <?php if ($waiting === []): ?><p class="muted">Keine wartenden Quizze.</p>
  <?php else: ?>
  <ul class="news-list">
    <?php foreach ($waiting as $q): ?>
      <li><strong><?php echo e((string) $q['title']); ?></strong> von <?php echo e((string) $q['display_name']); ?> — <?php echo count(memberQuizQuestions((int) $q['id'])); ?> Fragen
        <form method="post" action="plugin.php?plugin=<?php echo e($pluginSlug); ?>" class="inline-form">
          <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
          <input type="hidden" name="aktion" value="freigabe">
          <input type="hidden" name="id" value="<?php echo (int) $q['id']; ?>">
          <button class="btn btn-small" type="submit" name="status" value="freigegeben">Freigeben</button>
          <button class="btn btn-small btn-danger" type="submit" name="status" value="abgelehnt">Ablehnen</button>
        </form>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</div>
<div class="card">
  <h2>Freigegeben / Abgelehnt (<?php echo count($all); ?>)</h2>
  <ul class="news-list">
    <?php foreach ($all as $q): ?>
      <li><?php echo e((string) $q['title']); ?> von <?php echo e((string) $q['display_name']); ?> — <?php echo e((string) $q['status']); ?> <a href="../quiz-erstellen.php?quiz=<?php echo (int) $q['id']; ?>">Ansehen ↗</a></li>
    <?php endforeach; ?>
  </ul>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
