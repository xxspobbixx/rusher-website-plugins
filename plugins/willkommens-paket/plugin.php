<?php
// Willkommens-Paket (v7.3) — Onboarding-Checkliste für neue Mitglieder
// (Profilbild, Bio, erster Wall-Beitrag, erster Freund) mit +25 Punkten
// bei Abschluss. Zeigt den Fortschritt auf Wall/Startseite für neue
// Mitglieder (erste 7 Tage), danach ausgeblendet.
declare(strict_types=1);

/** Fortschritt eines Mitglieds: Schritte mit erledigt-Flag + Anteil. */
function welcomeProgress(array $member): array
{
    $id = (int) $member['id'];
    $steps = [
        'avatar' => ['label' => 'Profilbild setzen', 'done' => !empty($member['avatar_url'])],
        'bio' => ['label' => 'Bio schreiben', 'done' => trim((string) ($member['bio'] ?? '')) !== ''],
        'wall' => ['label' => 'Ersten Wall-Beitrag schreiben', 'done' => false],
        'freund' => ['label' => 'Ersten Freund hinzufügen', 'done' => false],
    ];
    try {
        $pdo = getPDO();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM {wall_posts} WHERE member_id = :m');
        $stmt->execute([':m' => $id]);
        $steps['wall']['done'] = (int) $stmt->fetchColumn() > 0;
        // v7.3-Fix: PDO (native Prepares) verbietet denselben benannten
        // Platzhalter zweimal — :m1/:m2 verwenden.
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM {friends} WHERE (requester_id = :m1 OR addressee_id = :m2) AND status = 'accepted'");
        $stmt->execute([':m1' => $id, ':m2' => $id]);
        $steps['freund']['done'] = (int) $stmt->fetchColumn() > 0;
    } catch (Throwable $ex) {
    }
    $done = count(array_filter(array_column($steps, 'done')));
    return ['steps' => $steps, 'done' => $done, 'total' => count($steps), 'complete' => $done === count($steps)];
}

/** Zeigen? Nur in den ersten 7 Tagen nach Registrierung und nur wenn aktiv. */
function welcomeShowFor(array $member): bool
{
    if (!isPluginActive('willkommens-paket')) {
        return false;
    }
    $created = strtotime((string) ($member['created_at'] ?? ''));
    if ($created === false || $created <= 0) {
        return false;
    }
    return (time() - $created) < 7 * 86400;
}

/** Abschluss prüfen + einmalig +25 Punkte vergeben. */
function welcomeCheckComplete(array $member): void
{
    $p = welcomeProgress($member);
    if (!$p['complete']) {
        return;
    }
    if (function_exists('v70Award')) {
        v70Award((int) $member['id'], 'willkommen', 25, 'willkommen-abschluss-' . (int) $member['id']);
    }
}

/** Fortschritts-HTML (Karte) für Wall/Startseite. */
function welcomeProgressHtml(array $member): string
{
    if (!welcomeShowFor($member)) {
        return '';
    }
    $p = welcomeProgress($member);
    $html = '<div class="card"><h2>👋 Willkommen! Dein Start: ' . $p['done'] . ' von ' . $p['total'] . '</h2><ul class="news-list">';
    foreach ($p['steps'] as $s) {
        $html .= '<li>' . ($s['done'] ? '✅' : '⬜') . ' ' . e($s['label']) . '</li>';
    }
    $html .= '</ul>';
    if ($p['complete']) {
        $html .= '<p><strong>Geschafft!</strong> +25 Punkte für deinen vollständigen Start. 🎉</p>';
    } else {
        $html .= '<p class="muted small">Schließe alle Schritte ab und erhalte +25 Punkte. (Nur in den ersten 7 Tagen sichtbar.)</p>';
    }
    $html .= '</div>';
    return $html;
}
