<?php
// Adventskalender (v7.3) — 24 Türchen im Dezember (advent.php, nur
// Mitglieder): pro Tag ein Türchen, öffnet Punkte (5–50), Streak-Bonus
// an Tag 7/14/24, Tag 24 zusätzlich ein Badge. Außerhalb Dezember Hinweis.
// Belohnung je Mitglied+Tag deterministisch (kein Zufall beim Neuladen).
declare(strict_types=1);

/** Tabelle advent_opens vorhanden? */
function adventTableExists(): bool
{
    try {
        $stmt = getPDO()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t');
        $stmt->execute([':t' => 'advent_opens']);
        return (int) $stmt->fetchColumn() > 0;
    } catch (Throwable $ex) {
        return false;
    }
}

/** Belohnung für ein Türchen (5–50 Punkte, Tag 7/14/24: +25 Bonus). */
function adventRewardFor(int $memberId, int $day): int
{
    $year = (int) date('Y');
    $hash = crc32($memberId . '-' . $year . '-' . $day);
    $points = 5 + ($hash % 46);
    if (in_array($day, [7, 14, 24], true)) {
        $points += 25;
    }
    return $points;
}

/** Türchen öffnen (nur im Dezember, nur am/ab dem Tag, 1x pro Tag). */
function adventOpenDoor(int $memberId, int $day): array
{
    if (!isPluginActive('adventskalender')) {
        return ['ok' => false, 'error' => 'Der Adventskalender ist deaktiviert.'];
    }
    if ((int) date('n') !== 12) {
        return ['ok' => false, 'error' => 'Der Adventskalender startet am 1. Dezember.'];
    }
    if ($day < 1 || $day > 24) {
        return ['ok' => false, 'error' => 'Es gibt nur 24 Türchen.'];
    }
    if ($day > (int) date('j')) {
        return ['ok' => false, 'error' => 'Dieses Türchen darf erst am ' . $day . '. Dezember geöffnet werden.'];
    }
    if (!adventTableExists()) {
        return ['ok' => false, 'error' => 'Die Advents-Tabelle fehlt (Migration v7.3 noch nicht ausgeführt).'];
    }
    $pdo = getPDO();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM {advent_opens} WHERE member_id = :m AND day = :d AND year = :y');
    $stmt->execute([':m' => $memberId, ':d' => $day, ':y' => (int) date('Y')]);
    if ((int) $stmt->fetchColumn() > 0) {
        return ['ok' => false, 'error' => 'Dieses Türchen hast du schon geöffnet.'];
    }
    $points = adventRewardFor($memberId, $day);
    $pdo->prepare('INSERT INTO {advent_opens} (member_id, day, year, reward_points) VALUES (:m, :d, :y, :p)')
        ->execute([':m' => $memberId, ':d' => $day, ':y' => (int) date('Y'), ':p' => $points]);
    if (function_exists('v70Award')) {
        v70Award($memberId, 'advent', $points, 'advent-' . date('Y') . '-' . $day . '-' . $memberId);
    }
    $extra = '';
    if ($day === 24 && function_exists('v70TableExists') && v70TableExists('badges') && v70TableExists('member_badges')) {
        $b = $pdo->prepare("SELECT id FROM {badges} WHERE slug = 'advent-2026' LIMIT 1");
        $b->execute();
        $badge = $b->fetch();
        if ($badge !== false) {
            $pdo->prepare('INSERT IGNORE INTO {member_badges} (member_id, badge_id) VALUES (:m, :b)')
                ->execute([':m' => $memberId, ':b' => (int) $badge['id']]);
            $extra = ' Dazu gab es das Badge „Adventskalender"! 🎄';
        }
    }
    return ['ok' => true, 'msg' => 'Türchen ' . $day . ' geöffnet: +' . $points . ' Punkte!' . $extra];
}

/** Bereits geöffnete Türchen dieses Mitglieds (dieses Jahr). */
function adventOpenedDoors(int $memberId): array
{
    if (!adventTableExists()) {
        return [];
    }
    $stmt = getPDO()->prepare('SELECT day FROM {advent_opens} WHERE member_id = :m AND year = :y');
    $stmt->execute([':m' => $memberId, ':y' => (int) date('Y')]);
    return array_map('intval', array_column($stmt->fetchAll(), 'day'));
}
