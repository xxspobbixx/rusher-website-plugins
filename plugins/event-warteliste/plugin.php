<?php
// Event-Warteliste (v7.3) — Teilnehmerlimit pro Event mit Warteliste und
// automatischem Nachrücken, wenn jemand absagt (Status registered/waitlist
// in event_registrations). Das Limit legt der Admin in admin/events.php
// fest — nur wirksam, wenn das Plugin aktiv ist, sonst wie bisher ohne
// Warteliste (ausgebucht = keine Anmeldung).
declare(strict_types=1);

/** Anmeldung: 'registered' | 'waitlist' | 'full' | 'none'. */
function waitlistRegisterStatus(int $eventId, int $memberId): string
{
    if (!isPluginActive('event-warteliste')) {
        return 'none';
    }
    try {
        $pdo = getPDO();
        $stmt = $pdo->prepare('SELECT max_participants FROM {events} WHERE id = :e');
        $stmt->execute([':e' => $eventId]);
        $ev = $stmt->fetch();
        if ($ev === false) {
            return 'none';
        }
        $max = (int) ($ev['max_participants'] ?? 0);
        if ($max <= 0) {
            return 'registered';
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM {event_registrations} WHERE event_id = :e AND status = 'registered'");
        $stmt->execute([':e' => $eventId]);
        return (int) $stmt->fetchColumn() < $max ? 'registered' : 'waitlist';
    } catch (Throwable $ex) {
        return 'none';
    }
}

/** Nachrücken: nach einer Absage den ältesten Wartelisten-Eintrag
 * auf 'registered' setzen + Benachrichtigung. Gibt die nachgerückte
 * member_id zurück (0 = niemand). */
function waitlistPromote(int $eventId): int
{
    if (!isPluginActive('event-warteliste')) {
        return 0;
    }
    try {
        $pdo = getPDO();
        $stmt = $pdo->prepare("SELECT id, member_id FROM {event_registrations} WHERE event_id = :e AND status = 'waitlist' ORDER BY created_at ASC, id ASC LIMIT 1");
        $stmt->execute([':e' => $eventId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return 0;
        }
        $pdo->prepare("UPDATE {event_registrations} SET status = 'registered' WHERE id = :id")->execute([':id' => (int) $row['id']]);
        $stmt = $pdo->prepare('SELECT title FROM {events} WHERE id = :e');
        $stmt->execute([':e' => $eventId]);
        $ev = $stmt->fetch();
        $title = $ev !== false ? (string) $ev['title'] : 'Event';
        notifyMember((int) $row['member_id'], 'event_waitlist', null, $eventId, 'Gute Nachrichten: Beim Event „' . $title . '" ist ein Platz frei geworden — du bist jetzt angemeldet!', 'events.php');
        return (int) $row['member_id'];
    } catch (Throwable $ex) {
        return 0;
    }
}

/** Ist das Mitglied auf der Warteliste dieses Events? */
function isEventWaitlisted(int $eventId, int $memberId): bool
{
    try {
        $stmt = getPDO()->prepare("SELECT COUNT(*) FROM {event_registrations} WHERE event_id = :e AND member_id = :m AND status = 'waitlist'");
        $stmt->execute([':e' => $eventId, ':m' => $memberId]);
        return (int) $stmt->fetchColumn() > 0;
    } catch (Throwable $ex) {
        return false;
    }
}

/** Position auf der Warteliste (1 = nächster). */
function waitlistPosition(int $eventId, int $memberId): int
{
    try {
        $stmt = getPDO()->prepare("SELECT id, member_id FROM {event_registrations} WHERE event_id = :e AND status = 'waitlist' ORDER BY created_at ASC, id ASC");
        $stmt->execute([':e' => $eventId]);
        $pos = 0;
        foreach ($stmt->fetchAll() as $r) {
            $pos++;
            if ((int) $r['member_id'] === $memberId) {
                return $pos;
            }
        }
        return 0;
    } catch (Throwable $ex) {
        return 0;
    }
}
