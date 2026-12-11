<?php
// Events-Plus (v7.3) — Kalender-Export (.ics) für einzelne Events
// (events.php Download-Button, event-ics.php) und Erinnerung per
// Benachrichtigung 1 Tag vor einem Event, an dem man teilnimmt
// (eventsReminderCheck() — z. B. bei jedem Event-Seitenaufruf).
declare(strict_types=1);

/** .ics-Inhalt für ein Event erzeugen. */
function eventsPlusIcs(array $event): string
{
    $start = date('Ymd\THis\Z', strtotime((string) ($event['event_date'] ?? 'now')));
    $end = date('Ymd\THis\Z', strtotime((string) ($event['event_date'] ?? 'now')) + 2 * 3600);
    $title = (string) ($event['title'] ?? 'Event');
    $desc = (string) ($event['description'] ?? '');
    $loc = (string) ($event['location'] ?? '');
    $esc = static function (string $s): string {
        return str_replace([',', ';', "\r", "\n"], ['\\,', '\\;', '', '\\n'], $s);
    };
    $lines = [
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Rusher-Website//Events//DE',
        'BEGIN:VEVENT',
        'UID:event-' . (int) $event['id'] . '@rusher-website',
        'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'DTSTART:' . $start,
        'DTEND:' . $end,
        'SUMMARY:' . $esc($title),
        'DESCRIPTION:' . $esc($desc),
        'LOCATION:' . $esc($loc),
        'END:VEVENT', 'END:VCALENDAR',
    ];
    return implode("\r\n", $lines) . "\r\n";
}

/** Event abrufen (oder null). */
function eventsPlusGet(int $eventId): ?array
{
    try {
        $stmt = getPDO()->prepare('SELECT * FROM {events} WHERE id = :id');
        $stmt->execute([':id' => $eventId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    } catch (Throwable $ex) {
        return null;
    }
}

/** Erinnerung: allen Angemeldeten 1 Tag vor dem Event eine
 * Benachrichtigung schicken (einmalig, ref_key-Schutz über den
 * notifications-Text). Nur wenn das Plugin aktiv ist. */
function eventsReminderCheck(): void
{
    if (!isPluginActive('events-plus')) {
        return;
    }
    try {
        $pdo = getPDO();
        $events = $pdo->query("SELECT * FROM {events} WHERE DATE(event_date) = DATE_ADD(CURDATE(), INTERVAL 1 DAY)")->fetchAll();
        foreach ($events as $ev) {
            $stmt = $pdo->prepare("SELECT member_id FROM {event_registrations} WHERE event_id = :e AND status = 'registered'");
            $stmt->execute([':e' => (int) $ev['id']]);
            foreach ($stmt->fetchAll() as $reg) {
                $mid = (int) $reg['member_id'];
                $text = 'Morgen ist das Event „' . (string) $ev['title'] . '" — wir sehen uns!';
                // v7.3: einmalig pro Mitglied/Event (Duplikat-Check) + Prefs-Prüfung.
                $chk = $pdo->prepare('SELECT COUNT(*) FROM {notifications} WHERE member_id = :m AND type = :t AND message = :msg AND DATE(created_at) = CURDATE()');
                $chk->execute([':m' => $mid, ':t' => 'event_reminder', ':msg' => $text]);
                if ((int) $chk->fetchColumn() === 0) {
                    notifyMember($mid, 'event_reminder', null, (int) $ev['id'], $text, 'events.php');
                }
            }
        }
    } catch (Throwable $ex) {
    }
}
