<?php
// Countdown (v7.3) — Countdown bis zum nächsten Event auf der Startseite
// (Tage/Stunden/Minuten/Sekunden, JS). Ohne kommendes Event kein Countdown.
// Anzeige über die Plugin-Einstellung schaltbar.
declare(strict_types=1);

/** Nächstes kommendes Event (oder null). */
function countdownNextEvent(): ?array
{
    if (!isPluginActive('countdown')) {
        return null;
    }
    if (pluginSetting('countdown', 'anzeigen', '1') !== '1') {
        return null;
    }
    try {
        $stmt = getPDO()->prepare('SELECT * FROM {events} WHERE event_date >= CURDATE() ORDER BY event_date ASC, id ASC LIMIT 1');
        $stmt->execute();
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    } catch (Throwable $ex) {
        return null;
    }
}

/** Countdown-HTML für die Startseite ('' = kein Event/ausgeschaltet). */
function countdownHtml(): string
{
    $ev = countdownNextEvent();
    if ($ev === null) {
        return '';
    }
    $date = (string) ($ev['event_date'] ?? '');
    if ($date === '') {
        return '';
    }
    // v7.3-Fix: event_date ist ein DATETIME ('2026-12-19 19:00:00') — kein
    // ' 00:00:00' anhängen (strtotime() gäbe sonst false und date() würde
    // in PHP 8 einen TypeError werfen -> Startseite bricht ab).
    $ts = strtotime($date);
    if ($ts === false) {
        return '';
    }
    $iso = date('c', $ts);
    return '<div class="card" data-countdown="' . e($iso) . '"><h2>⏳ Countdown: ' . e((string) ($ev['title'] ?? 'Event')) . '</h2>'
        . '<p class="countdown-text" data-countdown-text>Noch …</p>'
        . '<p class="muted small">' . e(formatDate($date)) . ' · <a href="events.php">Zu den Events →</a></p></div>';
}
