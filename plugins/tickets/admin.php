<?php
// Tickets — Admin-Seite: alle Tickets, antworten, Status setzen, schließen.
declare(strict_types=1);
$msg = '';
$err = '';
// Staff-Antwort: verknüpftes Mitglied des Panel-Admins (gleicher Benutzername);
// 0, wenn kein Mitgliedskonto verknüpft ist (Anzeige dann „Team").
$staffMemberId = 0;
$linkedStaff = getMemberByUsername((string) ($_SESSION['admin_user'] ?? ''), false);
if ($linkedStaff !== null) {
    $staffMemberId = (int) $linkedStaff['id'];
}
$viewId = (int) ($_GET['ticket'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aktion'] ?? '') === 'antwort') {
    csrf_check();
    $res = ticketReply((int) ($_POST['ticket_id'] ?? 0), $staffMemberId, (string) ($_POST['nachricht'] ?? ''), true);
    if ($res['ok']) {
        $msg = 'Antwort gesendet.';
    } else {
        $err = (string) $res['error'];
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aktion'] ?? '') === 'status') {
    csrf_check();
    ticketSetStatus((int) ($_POST['ticket_id'] ?? 0), (string) ($_POST['status'] ?? ''));
    $msg = 'Status geändert.';
}
$all = [];
$view = null;
$replies = [];
try {
    $all = $pdo->query('SELECT t.*, m.display_name, m.username FROM {support_tickets} t JOIN {members} m ON m.id = t.member_id ORDER BY t.created_at DESC LIMIT 100')->fetchAll();
    if ($viewId > 0) {
        $stmt = $pdo->prepare('SELECT t.*, m.display_name, m.username FROM {support_tickets} t JOIN {members} m ON m.id = t.member_id WHERE t.id = :t');
        $stmt->execute([':t' => $viewId]);
        $view = $stmt->fetch();
        if ($view !== false) {
            $stmt = $pdo->prepare("SELECT r.*, COALESCE(m.display_name, 'Team') AS display_name, COALESCE(m.username, '') AS username FROM {ticket_replies} r LEFT JOIN {members} m ON m.id = r.member_id WHERE r.ticket_id = :t ORDER BY r.created_at ASC");
            $stmt->execute([':t' => $viewId]);
            $replies = $stmt->fetchAll();
        }
    }
} catch (Throwable $ex) {
}
admin_page_start('Plugin: ' . $pluginMeta['name'], 'plugins', [
    'subtitle' => 'Support-Tickets — alle Tickets, antworten, Status setzen.',
]);
?>
<?php if ($msg !== ''): ?><p class="alert"><?php echo e($msg); ?></p><?php endif; ?>
<?php if ($err !== ''): ?><p class="alert alert-error"><?php echo e($err); ?></p><?php endif; ?>
<?php if ($view !== false && $view !== null): ?>
<div class="card">
  <h2><?php echo e((string) $view['subject']); ?> — <?php echo e(ticketStatusLabel((string) $view['status'])); ?></h2>
  <p class="muted small">Von <?php echo e((string) $view['display_name']); ?> (<?php echo e((string) $view['username']); ?>) · <?php echo e(ticketCategories()[(string) $view['category']] ?? (string) $view['category']); ?> · <?php echo e(formatDateTime((string) $view['created_at'])); ?></p>
  <?php foreach ($replies as $r): ?>
    <div class="card"><p><strong><?php echo e((string) $r['display_name']); ?></strong><?php echo ((int) $r['is_staff'] === 1) ? ' <span class="badge">Team</span>' : ''; ?> <span class="muted small"><?php echo e(formatDateTime((string) $r['created_at'])); ?></span></p><p><?php echo nl2br(e((string) $r['message'])); ?></p></div>
  <?php endforeach; ?>
  <?php if ($view['status'] !== 'geschlossen'): ?>
  <form method="post" action="plugin.php?plugin=<?php echo e($pluginSlug); ?>&ticket=<?php echo $viewId; ?>" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="aktion" value="antwort">
    <input type="hidden" name="ticket_id" value="<?php echo $viewId; ?>">
    <label>Antwort
      <textarea name="nachricht" required maxlength="5000" rows="4"></textarea>
    </label>
    <button class="btn" type="submit">Antwort senden</button>
  </form>
  <?php endif; ?>
  <form method="post" action="plugin.php?plugin=<?php echo e($pluginSlug); ?>&ticket=<?php echo $viewId; ?>" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="aktion" value="status">
    <input type="hidden" name="ticket_id" value="<?php echo $viewId; ?>">
    <label>Status
      <select name="status">
        <?php foreach (['offen' => 'Offen', 'in_arbeit' => 'In Arbeit', 'geschlossen' => 'Geschlossen'] as $k => $v): ?>
          <option value="<?php echo $k; ?>"<?php echo $view['status'] === $k ? ' selected' : ''; ?>><?php echo $v; ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button class="btn btn-ghost" type="submit">Status speichern</button>
  </form>
  <p><a class="btn btn-ghost" href="plugin.php?plugin=<?php echo e($pluginSlug); ?>">← Alle Tickets</a></p>
</div>
<?php else: ?>
<div class="card">
  <h2>Alle Tickets (<?php echo count($all); ?>)</h2>
  <?php if ($all === []): ?><p class="muted">Keine Tickets vorhanden.</p>
  <?php else: ?>
  <ul class="news-list">
    <?php foreach ($all as $t): ?>
      <li><a href="plugin.php?plugin=<?php echo e($pluginSlug); ?>&ticket=<?php echo (int) $t['id']; ?>"><?php echo e((string) $t['subject']); ?></a> — <?php echo e(ticketStatusLabel((string) $t['status'])); ?> · <?php echo e((string) $t['display_name']); ?> · <?php echo e(formatDateTime((string) $t['created_at'])); ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</div>
<?php endif; ?>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
<?php admin_page_end(); ?>
