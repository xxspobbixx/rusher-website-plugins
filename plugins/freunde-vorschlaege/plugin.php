<?php
// Freunde-Vorschläge (v7.3) — zeigt auf freunde.php „Kennst du …?":
// Mitglieder mit gemeinsamen Freunden oder gleicher Squad, max. 5.
// Nur wenn das Plugin aktiv ist.
declare(strict_types=1);

/** Vorschläge für ein Mitglied (max. 5). */
function friendSuggestions(int $memberId): array
{
    if (!isPluginActive('freunde-vorschlaege')) {
        return [];
    }
    try {
        $pdo = getPDO();
        // Eigene Freunde (beidseitig).
        // v7.3-Fix: PDO (native Prepares) verbietet denselben benannten
        // Platzhalter zweimal — :m1/:m2 verwenden.
        $stmt = $pdo->prepare("SELECT CASE WHEN requester_id = :m1 THEN addressee_id ELSE requester_id END AS fid FROM {friends} WHERE (requester_id = :m2 OR addressee_id = :m3) AND status = 'accepted'");
        $stmt->execute([':m1' => $memberId, ':m2' => $memberId, ':m3' => $memberId]);
        $mine = array_map('intval', array_column($stmt->fetchAll(), 'fid'));
        if ($mine === []) {
            // Ohne Freunde: Vorschläge über gemeinsame Squads.
            $stmt = $pdo->prepare('SELECT DISTINCT sm2.member_id FROM {squad_memberships} sm1 JOIN {squad_memberships} sm2 ON sm2.squad_id = sm1.squad_id WHERE sm1.member_id = :m1 AND sm2.member_id != :m2 LIMIT 5');
            $stmt->execute([':m1' => $memberId, ':m2' => $memberId]);
            $ids = array_map('intval', array_column($stmt->fetchAll(), 'member_id'));
        } else {
            // Freunde der Freunde (gemeinsame Freunde zählen).
            $in = implode(',', array_fill(0, count($mine), '?'));
            // v7.3-Fix: 3x IN-Liste (CASE + 2x WHERE) + 2x !=-Platzhalter —
            // vorher nur 2x IN-Liste + 1x ID (PDO-Fehler, leere Vorschläge).
            $params = array_merge($mine, $mine, $mine, [$memberId, $memberId]);
            $sql = "SELECT CASE WHEN requester_id IN ({$in}) THEN addressee_id ELSE requester_id END AS fid, COUNT(*) AS c FROM {friends} WHERE status = 'accepted' AND (requester_id IN ({$in}) OR addressee_id IN ({$in})) AND requester_id != ? AND addressee_id != ? GROUP BY fid ORDER BY c DESC LIMIT 5";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            $ids = [];
            foreach ($rows as $r) {
                $fid = (int) $r['fid'];
                if ($fid !== $memberId && !in_array($fid, $mine, true)) {
                    $ids[] = $fid;
                }
            }
            // Falls zu wenige: mit Squad-Mitgliedern auffüllen.
            if (count($ids) < 5) {
                $stmt = $pdo->prepare('SELECT DISTINCT sm2.member_id FROM {squad_memberships} sm1 JOIN {squad_memberships} sm2 ON sm2.squad_id = sm1.squad_id WHERE sm1.member_id = :m1 AND sm2.member_id != :m2 LIMIT 5');
                $stmt->execute([':m1' => $memberId, ':m2' => $memberId]);
                foreach (array_map('intval', array_column($stmt->fetchAll(), 'member_id')) as $sid) {
                    if (!in_array($sid, $ids, true) && !in_array($sid, $mine, true)) {
                        $ids[] = $sid;
                    }
                }
            }
        }
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT id, display_name, username, avatar_url FROM {members} WHERE id IN ({$in}) AND status = 'active' ORDER BY FIELD(id, {$in})");
        $stmt->execute(array_merge($ids, $ids));
        return $stmt->fetchAll();
    } catch (Throwable $ex) {
        return [];
    }
}
