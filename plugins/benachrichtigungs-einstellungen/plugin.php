<?php
// Benachrichtigungs-Einstellungen (v7.3) — Mitglieder schalten in
// mein-profil.php / benachrichtigungen.php Benachrichtigungen pro Typ ein
// und aus (Tabelle member_notify_prefs). Die Bell schickt dann nur die
// eingeschalteten Typen (Prüfung in notifyMember()).
declare(strict_types=1);

/** Benachrichtigungstypen mit deutschen Namen. */
function notifyTypes(): array
{
    return [
        'private_message' => 'Private Nachrichten',
        'friend_request' => 'Freundschaftsanfragen',
        'friend_accepted' => 'Freundschaft angenommen',
        'wall_comment' => 'Kommentare auf Wall-Beiträge',
        'wall_like' => 'Likes auf Wall-Beiträge',
        'wall_repost' => 'Reposts',
        'forum_reply' => 'Forum-Antworten',
        'giveaway_win' => 'Gewinnspiel-Gewinne',
        'event_reminder' => 'Event-Erinnerungen',
        'event_waitlist' => 'Event-Warteliste (Nachrücken)',
        'profile_answer' => 'Antworten auf Profilfragen',
        'feedback_status' => 'Feedback-Status',
    ];
}

/** Ist ein Typ für ein Mitglied eingeschaltet? Standard: alle an. */
function notifyTypeEnabled(int $memberId, string $type): bool
{
    if (!isPluginActive('benachrichtigungs-einstellungen')) {
        return true;
    }
    try {
        $stmt = getPDO()->prepare('SELECT enabled FROM {member_notify_prefs} WHERE member_id = :m AND type = :t');
        $stmt->execute([':m' => $memberId, ':t' => $type]);
        $row = $stmt->fetch();
        return $row === false || (int) $row['enabled'] === 1;
    } catch (Throwable $ex) {
        return true;
    }
}

/** Einstellung speichern (0/1). */
function notifyTypeSet(int $memberId, string $type, bool $enabled): void
{
    if (!array_key_exists($type, notifyTypes())) {
        return;
    }
    try {
        $pdo = getPDO();
        // v7.3-Fix: PDO (native Prepares) verbietet denselben benannten
        // Platzhalter zweimal — VALUES(enabled) statt erneutem :e.
        $pdo->prepare('INSERT INTO {member_notify_prefs} (member_id, type, enabled) VALUES (:m, :t, :e) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)')
            ->execute([':m' => $memberId, ':t' => $type, ':e' => $enabled ? 1 : 0]);
    } catch (Throwable $ex) {
    }
}

/** Alle Einstellungen eines Mitglieds (Typ => bool). */
function notifyPrefsOf(int $memberId): array
{
    $prefs = [];
    foreach (notifyTypes() as $type => $label) {
        $prefs[$type] = notifyTypeEnabled($memberId, $type);
    }
    return $prefs;
}
