<?php
// Tickets (v7.3) — Support-Tickets für Mitglieder (tickets.php): erstellen
// (Betreff, Kategorie, Nachricht), eigene Tickets einsehen, Antworten vom
// Team, Status Offen/In Arbeit/Geschlossen. Tabellen support_tickets +
// ticket_replies. Admin-Seite admin/plugin.php?plugin=tickets.
declare(strict_types=1);

/** Tabellen vorhanden? */
function ticketsTableExists(): bool
{
    try {
        $stmt = getPDO()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ("support_tickets","ticket_replies")');
        $stmt->execute();
        return (int) $stmt->fetchColumn() === 2;
    } catch (Throwable $ex) {
        return false;
    }
}

/** Ticket anlegen (Mitglied). */
function ticketCreate(int $memberId, string $subject, string $category, string $message): array
{
    if (!isPluginActive('tickets')) {
        return ['ok' => false, 'error' => 'Tickets sind deaktiviert.'];
    }
    $subject = trim($subject);
    $message = trim($message);
    if ($subject === '' || mb_strlen($subject) > 150) {
        return ['ok' => false, 'error' => 'Bitte einen Betreff (max. 150 Zeichen) angeben.'];
    }
    if ($message === '' || mb_strlen($message) > 5000) {
        return ['ok' => false, 'error' => 'Bitte eine Nachricht (max. 5000 Zeichen) schreiben.'];
    }
    $allowed = ['allgemein', 'account', 'technik', 'sonstiges'];
    if (!in_array($category, $allowed, true)) {
        $category = 'allgemein';
    }
    $pdo = getPDO();
    $pdo->prepare('INSERT INTO {support_tickets} (member_id, subject, category, status) VALUES (:m, :s, :c, "offen")')
        ->execute([':m' => $memberId, ':s' => $subject, ':c' => $category]);
    $ticketId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO {ticket_replies} (ticket_id, member_id, message) VALUES (:t, :m, :msg)')
        ->execute([':t' => $ticketId, ':m' => $memberId, ':msg' => $message]);
    return ['ok' => true, 'id' => $ticketId];
}

/** Antwort auf ein Ticket (Mitglied = Autor, oder Panel-Admin/Mod). */
function ticketReply(int $ticketId, int $memberId, string $message, bool $isStaff = false): array
{
    $message = trim($message);
    if ($message === '' || mb_strlen($message) > 5000) {
        return ['ok' => false, 'error' => 'Bitte eine Nachricht (max. 5000 Zeichen) schreiben.'];
    }
    $pdo = getPDO();
    $stmt = $pdo->prepare('SELECT * FROM {support_tickets} WHERE id = :t');
    $stmt->execute([':t' => $ticketId]);
    $t = $stmt->fetch();
    if ($t === false) {
        return ['ok' => false, 'error' => 'Ticket nicht gefunden.'];
    }
    if (!$isStaff && (int) $t['member_id'] !== $memberId) {
        return ['ok' => false, 'error' => 'Dieses Ticket gehört dir nicht.'];
    }
    if ($t['status'] === 'geschlossen') {
        return ['ok' => false, 'error' => 'Das Ticket ist geschlossen.'];
    }
    $pdo->prepare('INSERT INTO {ticket_replies} (ticket_id, member_id, message, is_staff) VALUES (:t, :m, :msg, :s)')
        ->execute([':t' => $ticketId, ':m' => $memberId, ':msg' => $message, ':s' => $isStaff ? 1 : 0]);
    if ($isStaff && $t['status'] === 'offen') {
        $pdo->prepare("UPDATE {support_tickets} SET status = 'in_arbeit' WHERE id = :t")->execute([':t' => $ticketId]);
    }
    return ['ok' => true];
}

/** Status setzen (nur Staff). */
function ticketSetStatus(int $ticketId, string $status): bool
{
    $allowed = ['offen', 'in_arbeit', 'geschlossen'];
    if (!in_array($status, $allowed, true)) {
        return false;
    }
    getPDO()->prepare('UPDATE {support_tickets} SET status = :s WHERE id = :t')
        ->execute([':s' => $status, ':t' => $ticketId]);
    return true;
}

/** Deutsche Status-Bezeichnung. */
function ticketStatusLabel(string $status): string
{
    return match ($status) {
        'offen' => 'Offen',
        'in_arbeit' => 'In Arbeit',
        'geschlossen' => 'Geschlossen',
        default => $status,
    };
}

/** Ticket-Kategorien (deutsch). */
function ticketCategories(): array
{
    return ['allgemein' => 'Allgemein', 'account' => 'Account', 'technik' => 'Technik', 'sonstiges' => 'Sonstiges'];
}
