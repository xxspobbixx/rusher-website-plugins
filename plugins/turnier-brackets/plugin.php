<?php
// Turnier-Brackets (Plugin, v1.0.0) — Single-Elimination-Turniere für
// Mitglieder: Anmeldung, Bracket (Achtel-/Viertelfinale, Halbfinale,
// Finale), Ergebnis-Meldung durch die Spieler, Punkte für Platz 1–3
// und ein „Turnier-Sieger"-Badge für den Gewinner.
//
// Verwaltung: Admin → Plugin Manager → „Turnier-Brackets" →
// Einstellungen (Turniere anlegen, starten, Ergebnisse korrigieren,
// beenden + Punkte vergeben).
// Mitgliederseite: index.php?turnier=liste (Liste) bzw.
// index.php?turnier=<id> (Bracket). Ein hochgeladenes Plugin darf nur
// plugin.php enthalten (keine eigene Kern-Seite), deshalb läuft die
// Mitgliederseite als virtuelle Route über die Startseite und wird
// hier direkt gerendert. Auf der Startseite erscheint für
// eingeloggte Mitglieder zusätzlich eine Hinweiskarte (Output-Buffer).
//
// Eigene Tabellen (werden bei erster Nutzung idempotent angelegt):
// plugin_turnier_turniere, plugin_turnier_teilnehmer,
// plugin_turnier_spiele. Punkte laufen über awardPoints() der Seite
// (ref_key-Schutz = genau einmal), Badge über badges/member_badges.
// Standardmäßig deaktiviert (Plugin Manager).
declare(strict_types=1);

if (!function_exists('tbSlug')) {
    function tbSlug(): string
    {
        return 'turnier-brackets';
    }
}

if (!function_exists('tbDefaults')) {
    /** Standard-Einstellungen (solange nichts gespeichert ist). */
    function tbDefaults(): array
    {
        return [
            'punkte_platz1' => '100',
            'punkte_platz2' => '50',
            'punkte_platz3' => '25',
            'anmeldung_offen_default' => '1',
            'bracket_gaeste' => '0', // Bracket auch für Gäste sichtbar? Standard: nein.
            'auslosung' => 'anmeldung', // anmeldung = Reihenfolge der Anmeldung, zufall = mischen.
            'startseiten_karte' => '1',
        ];
    }
}

if (!function_exists('tbSetting')) {
    function tbSetting(string $key): string
    {
        $default = tbDefaults()[$key] ?? '';
        if (function_exists('pluginSetting')) {
            return pluginSetting(tbSlug(), $key, $default);
        }
        return function_exists('setting') ? setting('plugin_' . tbSlug() . '_' . $key, $default) : $default;
    }
}

if (!function_exists('tbSetSetting')) {
    function tbSetSetting(string $key, string $value): void
    {
        if (function_exists('pluginSetSetting')) {
            pluginSetSetting(tbSlug(), $key, $value);
        } elseif (function_exists('setSetting')) {
            setSetting('plugin_' . tbSlug() . '_' . $key, $value);
        }
    }
}

if (!function_exists('tbEsc')) {
    function tbEsc(?string $value): string
    {
        return function_exists('e') ? e($value) : htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('tbEnsureTables')) {
    /** Eigene Tabellen idempotent anlegen (CREATE TABLE IF NOT EXISTS). */
    function tbEnsureTables(): bool
    {
        static $done = false;
        if ($done) {
            return true;
        }
        try {
            $pdo = getPDO();
            $pdo->exec('CREATE TABLE IF NOT EXISTS {plugin_turnier_turniere} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                titel VARCHAR(150) NOT NULL,
                spiel VARCHAR(100) NOT NULL DEFAULT \'\',
                beschreibung VARCHAR(1000) NOT NULL DEFAULT \'\',
                max_teilnehmer INT UNSIGNED NOT NULL DEFAULT 16,
                start_datum DATETIME NULL DEFAULT NULL,
                status ENUM(\'anmeldung\',\'laeuft\',\'beendet\') NOT NULL DEFAULT \'anmeldung\',
                anmeldung_offen TINYINT(1) NOT NULL DEFAULT 1,
                punkte_platz1 INT UNSIGNED NOT NULL DEFAULT 100,
                punkte_platz2 INT UNSIGNED NOT NULL DEFAULT 50,
                punkte_platz3 INT UNSIGNED NOT NULL DEFAULT 25,
                sieger_id INT UNSIGNED NULL DEFAULT NULL,
                punkte_vergeben TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                beendet_at DATETIME NULL DEFAULT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {plugin_turnier_teilnehmer} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                turnier_id INT UNSIGNED NOT NULL,
                member_id INT UNSIGNED NOT NULL,
                platz INT UNSIGNED NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_turnier_member (turnier_id, member_id),
                INDEX idx_turnier (turnier_id),
                INDEX idx_member (member_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {plugin_turnier_spiele} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                turnier_id INT UNSIGNED NOT NULL,
                runde INT UNSIGNED NOT NULL,
                position INT UNSIGNED NOT NULL,
                spieler1_id INT UNSIGNED NULL DEFAULT NULL,
                spieler2_id INT UNSIGNED NULL DEFAULT NULL,
                sieger_id INT UNSIGNED NULL DEFAULT NULL,
                status ENUM(\'offen\',\'fertig\',\'freilos\') NOT NULL DEFAULT \'offen\',
                gemeldet_von INT UNSIGNED NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_turnier_runde_pos (turnier_id, runde, position),
                INDEX idx_turnier (turnier_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $done = true;
            return true;
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('tbCurrentMember')) {
    /**
     * Eingeloggtes Mitglied oder null. Eigene Abfrage, weil Plugins
     * geladen werden, bevor currentMember() definiert ist.
     * Nur aktive Mitglieder; E-Mail wird nie ausgegeben.
     */
    function tbCurrentMember(): ?array
    {
        $id = (int) ($_SESSION['member_id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        try {
            $stmt = getPDO()->prepare("SELECT id, username, display_name, role, points FROM {members} WHERE id = :id AND status = 'active' LIMIT 1");
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            return $row === false ? null : $row;
        } catch (Throwable $ex) {
            return null;
        }
    }
}

if (!function_exists('tbIsPanelAdmin')) {
    function tbIsPanelAdmin(): bool
    {
        return !empty($_SESSION['admin_id']);
    }
}

if (!function_exists('tbNotify')) {
    /** Benachrichtigung über die Kern-Tabelle (Typ competition). */
    function tbNotify(int $memberId, ?int $actorId, int $turnierId, string $message): void
    {
        if ($memberId <= 0 || $actorId === $memberId) {
            return;
        }
        try {
            $stmt = getPDO()->prepare("SELECT status FROM {members} WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $memberId]);
            $row = $stmt->fetch();
            if ($row === false || ($row['status'] ?? '') !== 'active') {
                return;
            }
            if (function_exists('notifyTypeEnabled') && !notifyTypeEnabled($memberId, 'competition')) {
                return;
            }
            getPDO()->prepare('INSERT INTO {notifications} (member_id, type, actor_member_id, related_id, message, link) VALUES (:m, \'competition\', :a, :r, :msg, :l)')
                ->execute([
                    ':m' => $memberId,
                    ':a' => $actorId,
                    ':r' => $turnierId,
                    ':msg' => mb_substr($message, 0, 255),
                    ':l' => 'index.php?turnier=' . $turnierId,
                ]);
        } catch (Throwable $ex) {
            // Benachrichtigung darf nie eine Seite brechen.
        }
    }
}

if (!function_exists('tbRoundName')) {
    /** Rundenname nach Anzahl der Spiele in der Runde. */
    function tbRoundName(int $matchesInRound): string
    {
        return match ($matchesInRound) {
            1 => 'Finale',
            2 => 'Halbfinale',
            4 => 'Viertelfinale',
            8 => 'Achtelfinale',
            16 => 'Sechzehntelfinale',
            default => 'Runde (' . $matchesInRound . ' Spiele)',
        };
    }
}

if (!function_exists('tbStatusLabel')) {
    function tbStatusLabel(string $status): string
    {
        return match ($status) {
            'anmeldung' => 'Anmeldung offen',
            'laeuft' => 'Läuft',
            'beendet' => 'Beendet',
            default => $status,
        };
    }
}

if (!function_exists('tbGetTournament')) {
    function tbGetTournament(int $id): ?array
    {
        tbEnsureTables();
        try {
            $stmt = getPDO()->prepare('SELECT * FROM {plugin_turnier_turniere} WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            return $row === false ? null : $row;
        } catch (Throwable $ex) {
            return null;
        }
    }
}

if (!function_exists('tbParticipants')) {
    /** Teilnehmer in Anmelde-Reihenfolge (nur Name, nie E-Mail). */
    function tbParticipants(int $turnierId): array
    {
        tbEnsureTables();
        try {
            $stmt = getPDO()->prepare('SELECT t.member_id, t.platz, t.created_at, m.username, m.display_name, m.status AS member_status
                FROM {plugin_turnier_teilnehmer} t JOIN {members} m ON m.id = t.member_id
                WHERE t.turnier_id = :t ORDER BY t.created_at ASC, t.id ASC');
            $stmt->execute([':t' => $turnierId]);
            return $stmt->fetchAll();
        } catch (Throwable $ex) {
            return [];
        }
    }
}

if (!function_exists('tbMatches')) {
    function tbMatches(int $turnierId): array
    {
        tbEnsureTables();
        try {
            $stmt = getPDO()->prepare('SELECT * FROM {plugin_turnier_spiele} WHERE turnier_id = :t ORDER BY runde ASC, position ASC');
            $stmt->execute([':t' => $turnierId]);
            return $stmt->fetchAll();
        } catch (Throwable $ex) {
            return [];
        }
    }
}

if (!function_exists('tbMemberNames')) {
    /** member_id => Anzeigename für die Bracket-Anzeige. */
    function tbMemberNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        try {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = getPDO()->prepare("SELECT id, username, display_name FROM {members} WHERE id IN ($placeholders)");
            $stmt->execute($ids);
            $out = [];
            foreach ($stmt->fetchAll() as $row) {
                $out[(int) $row['id']] = (string) ($row['display_name'] !== '' ? $row['display_name'] : $row['username']);
            }
            return $out;
        } catch (Throwable $ex) {
            return [];
        }
    }
}

if (!function_exists('tbCreateTournament')) {
    /** Turnier anlegen (Admin). Gibt ['ok'=>bool,'id'=>int,'error'=>string]. */
    function tbCreateTournament(array $data): array
    {
        tbEnsureTables();
        $titel = trim((string) ($data['titel'] ?? ''));
        if ($titel === '' || mb_strlen($titel) > 150) {
            return ['ok' => false, 'error' => 'Bitte einen Titel (max. 150 Zeichen) angeben.'];
        }
        $max = max(2, min(256, (int) ($data['max_teilnehmer'] ?? 16)));
        $start = trim((string) ($data['start_datum'] ?? ''));
        $startDb = null;
        if ($start !== '') {
            $ts = strtotime($start);
            if ($ts === false) {
                return ['ok' => false, 'error' => 'Das Startdatum ist ungültig.'];
            }
            $startDb = date('Y-m-d H:i:s', $ts);
        }
        try {
            $pdo = getPDO();
            $pdo->prepare('INSERT INTO {plugin_turnier_turniere}
                (titel, spiel, beschreibung, max_teilnehmer, start_datum, anmeldung_offen, punkte_platz1, punkte_platz2, punkte_platz3)
                VALUES (:titel, :spiel, :beschr, :max, :start, :offen, :p1, :p2, :p3)')
                ->execute([
                    ':titel' => $titel,
                    ':spiel' => mb_substr(trim((string) ($data['spiel'] ?? '')), 0, 100),
                    ':beschr' => mb_substr(trim((string) ($data['beschreibung'] ?? '')), 0, 1000),
                    ':max' => $max,
                    ':start' => $startDb,
                    ':offen' => !empty($data['anmeldung_offen']) ? 1 : 0,
                    ':p1' => max(0, min(100000, (int) ($data['punkte_platz1'] ?? tbSetting('punkte_platz1')))),
                    ':p2' => max(0, min(100000, (int) ($data['punkte_platz2'] ?? tbSetting('punkte_platz2')))),
                    ':p3' => max(0, min(100000, (int) ($data['punkte_platz3'] ?? tbSetting('punkte_platz3')))),
                ]);
            return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
        } catch (Throwable $ex) {
            return ['ok' => false, 'error' => 'Turnier konnte nicht angelegt werden.'];
        }
    }
}

if (!function_exists('tbUpdateTournament')) {
    /** Turnier bearbeiten (Admin). Punkte nur vor dem Beenden änderbar. */
    function tbUpdateTournament(int $id, array $data): array
    {
        $t = tbGetTournament($id);
        if ($t === null) {
            return ['ok' => false, 'error' => 'Turnier nicht gefunden.'];
        }
        $titel = trim((string) ($data['titel'] ?? ''));
        if ($titel === '' || mb_strlen($titel) > 150) {
            return ['ok' => false, 'error' => 'Bitte einen Titel (max. 150 Zeichen) angeben.'];
        }
        $start = trim((string) ($data['start_datum'] ?? ''));
        $startDb = null;
        if ($start !== '') {
            $ts = strtotime($start);
            if ($ts === false) {
                return ['ok' => false, 'error' => 'Das Startdatum ist ungültig.'];
            }
            $startDb = date('Y-m-d H:i:s', $ts);
        }
        $punkteVergeben = (int) $t['punkte_vergeben'] === 1;
        try {
            getPDO()->prepare('UPDATE {plugin_turnier_turniere} SET
                titel = :titel, spiel = :spiel, beschreibung = :beschr,
                max_teilnehmer = :max, start_datum = :start, anmeldung_offen = :offen,
                punkte_platz1 = :p1, punkte_platz2 = :p2, punkte_platz3 = :p3
                WHERE id = :id')
                ->execute([
                    ':titel' => $titel,
                    ':spiel' => mb_substr(trim((string) ($data['spiel'] ?? '')), 0, 100),
                    ':beschr' => mb_substr(trim((string) ($data['beschreibung'] ?? '')), 0, 1000),
                    ':max' => max(2, min(256, (int) ($data['max_teilnehmer'] ?? 16))),
                    ':start' => $startDb,
                    ':offen' => !empty($data['anmeldung_offen']) ? 1 : 0,
                    ':p1' => $punkteVergeben ? (int) $t['punkte_platz1'] : max(0, min(100000, (int) ($data['punkte_platz1'] ?? $t['punkte_platz1']))),
                    ':p2' => $punkteVergeben ? (int) $t['punkte_platz2'] : max(0, min(100000, (int) ($data['punkte_platz2'] ?? $t['punkte_platz2']))),
                    ':p3' => $punkteVergeben ? (int) $t['punkte_platz3'] : max(0, min(100000, (int) ($data['punkte_platz3'] ?? $t['punkte_platz3']))),
                    ':id' => $id,
                ]);
            return ['ok' => true];
        } catch (Throwable $ex) {
            return ['ok' => false, 'error' => 'Turnier konnte nicht gespeichert werden.'];
        }
    }
}

if (!function_exists('tbDeleteTournament')) {
    function tbDeleteTournament(int $id): bool
    {
        tbEnsureTables();
        try {
            $pdo = getPDO();
            $pdo->prepare('DELETE FROM {plugin_turnier_spiele} WHERE turnier_id = :t')->execute([':t' => $id]);
            $pdo->prepare('DELETE FROM {plugin_turnier_teilnehmer} WHERE turnier_id = :t')->execute([':t' => $id]);
            $pdo->prepare('DELETE FROM {plugin_turnier_turniere} WHERE id = :t')->execute([':t' => $id]);
            return true;
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('tbSignup')) {
    /** Mitglied anmelden (nur vor Start, Anmeldung offen, Platz frei). */
    function tbSignup(int $turnierId, int $memberId): array
    {
        $t = tbGetTournament($turnierId);
        if ($t === null) {
            return ['ok' => false, 'error' => 'Turnier nicht gefunden.'];
        }
        if ($t['status'] !== 'anmeldung' || (int) $t['anmeldung_offen'] !== 1) {
            return ['ok' => false, 'error' => 'Die Anmeldung für dieses Turnier ist geschlossen.'];
        }
        $teilnehmer = tbParticipants($turnierId);
        foreach ($teilnehmer as $p) {
            if ((int) $p['member_id'] === $memberId) {
                return ['ok' => false, 'error' => 'Du bist schon angemeldet.'];
            }
        }
        if (count($teilnehmer) >= (int) $t['max_teilnehmer']) {
            return ['ok' => false, 'error' => 'Das Turnier ist voll.'];
        }
        try {
            getPDO()->prepare('INSERT IGNORE INTO {plugin_turnier_teilnehmer} (turnier_id, member_id) VALUES (:t, :m)')
                ->execute([':t' => $turnierId, ':m' => $memberId]);
            return ['ok' => true, 'msg' => 'Du bist angemeldet. Viel Erfolg!'];
        } catch (Throwable $ex) {
            return ['ok' => false, 'error' => 'Anmeldung fehlgeschlagen.'];
        }
    }
}

if (!function_exists('tbWithdraw')) {
    /** Abmelden (nur vor Start). */
    function tbWithdraw(int $turnierId, int $memberId): array
    {
        $t = tbGetTournament($turnierId);
        if ($t === null) {
            return ['ok' => false, 'error' => 'Turnier nicht gefunden.'];
        }
        if ($t['status'] !== 'anmeldung') {
            return ['ok' => false, 'error' => 'Das Turnier läuft schon — Abmelden ist nicht mehr möglich.'];
        }
        try {
            getPDO()->prepare('DELETE FROM {plugin_turnier_teilnehmer} WHERE turnier_id = :t AND member_id = :m')
                ->execute([':t' => $turnierId, ':m' => $memberId]);
            return ['ok' => true, 'msg' => 'Du hast dich abgemeldet.'];
        } catch (Throwable $ex) {
            return ['ok' => false, 'error' => 'Abmeldung fehlgeschlagen.'];
        }
    }
}

if (!function_exists('tbAdvanceWinner')) {
    /** Sieger in die nächste Runde eintragen (oder Turniersieger setzen). */
    function tbAdvanceWinner(array $match, int $winnerId): void
    {
        $turnierId = (int) $match['turnier_id'];
        $runde = (int) $match['runde'];
        $position = (int) $match['position'];
        $matchesInRound = 0;
        foreach (tbMatches($turnierId) as $m) {
            if ((int) $m['runde'] === $runde) {
                $matchesInRound++;
            }
        }
        if ($matchesInRound <= 1) {
            // Finale: Turniersieger merken (Punkte erst beim Beenden).
            getPDO()->prepare('UPDATE {plugin_turnier_turniere} SET sieger_id = :s WHERE id = :t')
                ->execute([':s' => $winnerId, ':t' => $turnierId]);
            return;
        }
        $nextPosition = (int) ceil($position / 2);
        $slot = $position % 2 === 1 ? 'spieler1_id' : 'spieler2_id';
        getPDO()->prepare("UPDATE {plugin_turnier_spiele} SET $slot = :s WHERE turnier_id = :t AND runde = :r AND position = :p")
            ->execute([':s' => $winnerId, ':t' => $turnierId, ':r' => $runde + 1, ':p' => $nextPosition]);
    }
}

if (!function_exists('tbStartTournament')) {
    /**
     * Bracket erzeugen: Single-Elimination, Freilose für die ersten
     * Plätze, wenn die Teilnehmerzahl keine Zweierpotenz ist.
     * Auslosung laut Einstellung (Anmelde-Reihenfolge oder Zufall).
     */
    function tbStartTournament(int $turnierId): array
    {
        $t = tbGetTournament($turnierId);
        if ($t === null) {
            return ['ok' => false, 'error' => 'Turnier nicht gefunden.'];
        }
        if ($t['status'] !== 'anmeldung') {
            return ['ok' => false, 'error' => 'Das Turnier wurde schon gestartet.'];
        }
        $teilnehmer = tbParticipants($turnierId);
        // Nur aktive Mitglieder spielen mit.
        $ids = [];
        foreach ($teilnehmer as $p) {
            if (($p['member_status'] ?? 'active') === 'active') {
                $ids[] = (int) $p['member_id'];
            }
        }
        $n = count($ids);
        if ($n < 2) {
            return ['ok' => false, 'error' => 'Mindestens 2 aktive Teilnehmer nötig (aktuell ' . $n . ').'];
        }
        if (tbSetting('auslosung') === 'zufall') {
            shuffle($ids);
        }
        $size = 2;
        while ($size < $n) {
            $size *= 2;
        }
        $rounds = (int) log($size, 2);
        $byes = $size - $n;
        try {
            $pdo = getPDO();
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM {plugin_turnier_spiele} WHERE turnier_id = :t')->execute([':t' => $turnierId]);
            // Alle Runden anlegen (spätere Runden erst leer).
            $insert = $pdo->prepare('INSERT INTO {plugin_turnier_spiele} (turnier_id, runde, position, spieler1_id, spieler2_id, sieger_id, status)
                VALUES (:t, :r, :p, :s1, :s2, :sieger, :status)');
            $matchesRound1 = intdiv($size, 2);
            // Erste Runde: die ersten $byes Spiele sind Freilose,
            // danach spielen die übrigen Teilnehmer paarweise.
            $rest = array_slice($ids, $byes);
            for ($pos = 1; $pos <= $matchesRound1; $pos++) {
                if ($pos <= $byes) {
                    $insert->execute([':t' => $turnierId, ':r' => 1, ':p' => $pos,
                        ':s1' => $ids[$pos - 1], ':s2' => null, ':sieger' => $ids[$pos - 1], ':status' => 'freilos']);
                } else {
                    $idx = ($pos - $byes - 1) * 2;
                    $insert->execute([':t' => $turnierId, ':r' => 1, ':p' => $pos,
                        ':s1' => $rest[$idx] ?? null, ':s2' => $rest[$idx + 1] ?? null, ':sieger' => null, ':status' => 'offen']);
                }
            }
            for ($r = 2; $r <= $rounds; $r++) {
                $count = intdiv($size, 2 ** $r);
                for ($pos = 1; $pos <= $count; $pos++) {
                    $insert->execute([':t' => $turnierId, ':r' => $r, ':p' => $pos,
                        ':s1' => null, ':s2' => null, ':sieger' => null, ':status' => 'offen']);
                }
            }
            $pdo->prepare("UPDATE {plugin_turnier_turniere} SET status = 'laeuft', anmeldung_offen = 0, sieger_id = NULL WHERE id = :t")
                ->execute([':t' => $turnierId]);
            $pdo->commit();
        } catch (Throwable $ex) {
            try {
                getPDO()->rollBack();
            } catch (Throwable $ignored) {
            }
            return ['ok' => false, 'error' => 'Bracket konnte nicht erzeugt werden.'];
        }
        // Freilos-Sieger in die nächste Runde übernehmen.
        foreach (tbMatches($turnierId) as $m) {
            if ($m['status'] === 'freilos' && (int) $m['sieger_id'] > 0) {
                tbAdvanceWinner($m, (int) $m['sieger_id']);
            }
        }
        foreach ($ids as $memberId) {
            tbNotify($memberId, null, $turnierId, 'Das Turnier „' . (string) $t['titel'] . '" hat begonnen — dein erstes Spiel wartet im Bracket.');
        }
        return ['ok' => true, 'msg' => 'Turnier gestartet: ' . $n . ' Teilnehmer, ' . $byes . ' Freilos(e), ' . $rounds . ' Runde(n).'];
    }
}

if (!function_exists('tbReportResult')) {
    /**
     * Ergebnis melden/korrigieren. Melden darf ein Spieler des Spiels
     * oder der Panel-Admin ($isAdmin). Korrektur nur, solange das
     * Folgespiel noch keinen Sieger hat und das Turnier nicht
     * beendet ist (Punkte dann schon vergeben).
     */
    function tbReportResult(int $matchId, int $winnerId, int $reporterId, bool $isAdmin): array
    {
        tbEnsureTables();
        try {
            $stmt = getPDO()->prepare('SELECT * FROM {plugin_turnier_spiele} WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $matchId]);
            $match = $stmt->fetch();
        } catch (Throwable $ex) {
            $match = false;
        }
        if ($match === false) {
            return ['ok' => false, 'error' => 'Spiel nicht gefunden.'];
        }
        $t = tbGetTournament((int) $match['turnier_id']);
        if ($t === null || $t['status'] === 'beendet') {
            return ['ok' => false, 'error' => 'Das Turnier ist beendet — Ergebnisse können nicht mehr geändert werden.'];
        }
        if ($match['status'] === 'freilos') {
            return ['ok' => false, 'error' => 'Ein Freilos hat kein Ergebnis.'];
        }
        $s1 = (int) ($match['spieler1_id'] ?? 0);
        $s2 = (int) ($match['spieler2_id'] ?? 0);
        if ($s1 <= 0 || $s2 <= 0) {
            return ['ok' => false, 'error' => 'Die Spieler dieses Spiels stehen noch nicht fest.'];
        }
        if ($winnerId !== $s1 && $winnerId !== $s2) {
            return ['ok' => false, 'error' => 'Der Sieger muss einer der beiden Spieler sein.'];
        }
        if (!$isAdmin && $reporterId !== $s1 && $reporterId !== $s2) {
            return ['ok' => false, 'error' => 'Nur die beiden Spieler (oder ein Admin) können das Ergebnis melden.'];
        }
        $oldWinner = (int) ($match['sieger_id'] ?? 0);
        if ($oldWinner === $winnerId) {
            return ['ok' => true, 'msg' => 'Ergebnis war schon so eingetragen.'];
        }
        if ($oldWinner > 0) {
            // Korrektur: Folgespiel darf noch keinen Sieger haben.
            $runde = (int) $match['runde'];
            $matchesInRound = 0;
            $next = null;
            foreach (tbMatches((int) $match['turnier_id']) as $m) {
                if ((int) $m['runde'] === $runde) {
                    $matchesInRound++;
                }
                if ((int) $m['runde'] === $runde + 1 && (int) $m['position'] === (int) ceil((int) $match['position'] / 2)) {
                    $next = $m;
                }
            }
            if ($matchesInRound > 1 && $next !== null && (int) ($next['sieger_id'] ?? 0) > 0) {
                return ['ok' => false, 'error' => 'Korrektur nicht möglich: Das Folgespiel hat schon ein Ergebnis. Bitte zuerst dort korrigieren bzw. einen Admin fragen.'];
            }
        }
        try {
            getPDO()->prepare("UPDATE {plugin_turnier_spiele} SET sieger_id = :s, status = 'fertig', gemeldet_von = :g WHERE id = :id")
                ->execute([':s' => $winnerId, ':g' => $reporterId > 0 ? $reporterId : null, ':id' => $matchId]);
        } catch (Throwable $ex) {
            return ['ok' => false, 'error' => 'Ergebnis konnte nicht gespeichert werden.'];
        }
        tbAdvanceWinner($match, $winnerId);
        $loserId = $winnerId === $s1 ? $s2 : $s1;
        tbNotify($loserId, $reporterId > 0 ? $reporterId : null, (int) $match['turnier_id'],
            'Ergebnis im Turnier „' . (string) $t['titel'] . '" eingetragen — schau ins Bracket.');
        return ['ok' => true, 'msg' => $oldWinner > 0 ? 'Ergebnis korrigiert.' : 'Ergebnis eingetragen — der Sieger ist eine Runde weiter.'];
    }
}

if (!function_exists('tbAwardBadge')) {
    /** „Turnier-Sieger"-Badge vergeben (einmalig, 0 Punkte). */
    function tbAwardBadge(int $memberId): void
    {
        try {
            $pdo = getPDO();
            $pdo->prepare("INSERT IGNORE INTO {badges} (slug, name, description, icon, points, rule_key, rule_value)
                VALUES ('turnier-sieger', 'Turnier-Sieger', 'Ein Turnier gewonnen (Plugin Turnier-Brackets).', '🏆', 0, '', 0)")
                ->execute();
            $stmt = $pdo->prepare("SELECT id FROM {badges} WHERE slug = 'turnier-sieger' LIMIT 1");
            $stmt->execute();
            $badgeId = (int) ($stmt->fetchColumn() ?: 0);
            if ($badgeId > 0) {
                $pdo->prepare('INSERT IGNORE INTO {member_badges} (member_id, badge_id) VALUES (:m, :b)')
                    ->execute([':m' => $memberId, ':b' => $badgeId]);
            }
        } catch (Throwable $ex) {
            // Badge-Tabellen fehlen (alte DB) → Badge entfällt, Punkte bleiben.
        }
    }
}

if (!function_exists('tbFinishTournament')) {
    /**
     * Turnier beenden (Admin): Platzierungen setzen, Punkte für
     * Platz 1/2/3 genau einmal vergeben (Flag + ref_key), Badge an
     * den Sieger. Platz 3 = beide Halbfinal-Verlierer.
     */
    function tbFinishTournament(int $turnierId): array
    {
        $t = tbGetTournament($turnierId);
        if ($t === null) {
            return ['ok' => false, 'error' => 'Turnier nicht gefunden.'];
        }
        if ($t['status'] === 'beendet' || (int) $t['punkte_vergeben'] === 1) {
            return ['ok' => false, 'error' => 'Das Turnier ist schon beendet und die Punkte sind vergeben.'];
        }
        $winnerId = (int) ($t['sieger_id'] ?? 0);
        if ($t['status'] !== 'laeuft' || $winnerId <= 0) {
            return ['ok' => false, 'error' => 'Das Finale hat noch keinen Sieger — erst alle Spiele austragen.'];
        }
        $matches = tbMatches($turnierId);
        $maxRound = 0;
        foreach ($matches as $m) {
            $maxRound = max($maxRound, (int) $m['runde']);
        }
        $placements = [$winnerId => 1];
        foreach ($matches as $m) {
            $s1 = (int) ($m['spieler1_id'] ?? 0);
            $s2 = (int) ($m['spieler2_id'] ?? 0);
            $sieger = (int) ($m['sieger_id'] ?? 0);
            if ($sieger <= 0 || $s1 <= 0 || $s2 <= 0) {
                continue;
            }
            $loser = $sieger === $s1 ? $s2 : $s1;
            if ((int) $m['runde'] === $maxRound) {
                $placements[$loser] = 2;
            } elseif ((int) $m['runde'] === $maxRound - 1 && !isset($placements[$loser])) {
                $placements[$loser] = 3;
            }
        }
        $pointsByPlace = [1 => (int) $t['punkte_platz1'], 2 => (int) $t['punkte_platz2'], 3 => (int) $t['punkte_platz3']];
        try {
            $pdo = getPDO();
            // Flag zuerst setzen (genau einmal), dann Punkte vergeben.
            $stmt = $pdo->prepare("UPDATE {plugin_turnier_turniere} SET status = 'beendet', punkte_vergeben = 1, beendet_at = NOW()
                WHERE id = :t AND punkte_vergeben = 0");
            $stmt->execute([':t' => $turnierId]);
            if ($stmt->rowCount() === 0) {
                return ['ok' => false, 'error' => 'Das Turnier ist schon beendet und die Punkte sind vergeben.'];
            }
            foreach ($placements as $memberId => $platz) {
                $pdo->prepare('UPDATE {plugin_turnier_teilnehmer} SET platz = :p WHERE turnier_id = :t AND member_id = :m')
                    ->execute([':p' => $platz, ':t' => $turnierId, ':m' => $memberId]);
                $punkte = $pointsByPlace[$platz] ?? 0;
                if ($punkte > 0 && function_exists('awardPoints')) {
                    awardPoints((int) $memberId, 'turnier_platz' . $platz, $punkte,
                        'turnier-' . $turnierId . '-platz' . $platz . '-' . (int) $memberId);
                }
                tbNotify((int) $memberId, null, $turnierId,
                    'Turnier „' . (string) $t['titel'] . '" beendet: Du hast Platz ' . $platz . ' erreicht'
                    . ($punkte > 0 ? ' (+' . $punkte . ' Punkte)' : '') . '.');
            }
        } catch (Throwable $ex) {
            return ['ok' => false, 'error' => 'Turnier konnte nicht beendet werden.'];
        }
        tbAwardBadge($winnerId);
        return ['ok' => true, 'msg' => 'Turnier beendet — Platzierungen und Punkte sind vergeben.'];
    }
}

if (!function_exists('tbCss')) {
    function tbCss(): string
    {
        return <<<'CSS'
<style>
.tb-wrap{max-width:1100px;margin:0 auto;padding:16px;box-sizing:border-box}
.tb-topbar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;margin-bottom:16px}
.tb-topbar nav{display:flex;flex-wrap:wrap;gap:8px}
.tb-bracket{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(260px,100%),1fr));gap:16px;align-items:start}
.tb-round{min-width:0}
.tb-match{border:1px solid rgba(127,127,127,.35);border-radius:12px;padding:10px 12px;margin-bottom:10px;overflow-wrap:anywhere}
.tb-player{display:flex;justify-content:space-between;gap:8px;padding:4px 0}
.tb-winner{font-weight:800}
.tb-list{list-style:none;padding:0;margin:0}
.tb-list li{padding:8px 0;border-bottom:1px solid rgba(127,127,127,.25);overflow-wrap:anywhere}
.tb-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px}
.tb-form label{display:block;margin:10px 0}
.tb-form input,.tb-form select,.tb-form textarea{max-width:100%;box-sizing:border-box}
img,table{max-width:100%}
</style>
CSS;
    }
}

if (!function_exists('tbBracketHtml')) {
    /** Bracket als Runden-Spalten (auf dem Handy gestapelt). */
    function tbBracketHtml(array $t, ?array $me): string
    {
        $matches = tbMatches((int) $t['id']);
        if ($matches === []) {
            return '<p class="muted">Das Bracket wird beim Start erzeugt.</p>';
        }
        $ids = [];
        foreach ($matches as $m) {
            $ids[] = (int) ($m['spieler1_id'] ?? 0);
            $ids[] = (int) ($m['spieler2_id'] ?? 0);
        }
        $names = tbMemberNames($ids);
        $rounds = [];
        foreach ($matches as $m) {
            $rounds[(int) $m['runde']][] = $m;
        }
        ksort($rounds);
        $csrf = function_exists('csrf_token') ? csrf_token() : '';
        $html = '<div class="tb-bracket">';
        foreach ($rounds as $roundMatches) {
            $html .= '<section class="tb-round"><h3>' . tbEsc(tbRoundName(count($roundMatches))) . '</h3>';
            foreach ($roundMatches as $m) {
                $s1 = (int) ($m['spieler1_id'] ?? 0);
                $s2 = (int) ($m['spieler2_id'] ?? 0);
                $sieger = (int) ($m['sieger_id'] ?? 0);
                $html .= '<div class="tb-match">';
                foreach ([$s1, $s2] as $sid) {
                    if ($m['status'] === 'freilos' && $sid === 0) {
                        $label = 'Freilos';
                    } elseif ($sid > 0) {
                        $label = $names[$sid] ?? ('Mitglied #' . $sid);
                    } else {
                        $label = 'Noch offen';
                    }
                    $html .= '<div class="tb-player' . ($sieger > 0 && $sieger === $sid ? ' tb-winner' : '') . '"><span>'
                        . tbEsc($label) . '</span>' . ($sieger > 0 && $sieger === $sid ? '<span aria-label="Sieger">🏆</span>' : '') . '</div>';
                }
                if ($m['status'] === 'freilos') {
                    $html .= '<p class="muted small">Freilos — eine Runde weiter.</p>';
                }
                // Ergebnis melden: nur die beiden Spieler, Turnier läuft.
                if ($me !== null && $t['status'] === 'laeuft' && $s1 > 0 && $s2 > 0
                    && ((int) $me['id'] === $s1 || (int) $me['id'] === $s2)) {
                    $html .= '<form method="post" action="index.php?turnier=' . (int) $t['id'] . '" class="tb-form">'
                        . '<input type="hidden" name="csrf_token" value="' . tbEsc($csrf) . '">'
                        . '<input type="hidden" name="tb_aktion" value="ergebnis">'
                        . '<input type="hidden" name="spiel_id" value="' . (int) $m['id'] . '">'
                        . '<label>Sieger melden<select name="sieger_id">'
                        . '<option value="' . $s1 . '"' . ($sieger === $s1 ? ' selected' : '') . '>' . tbEsc($names[$s1] ?? 'Spieler 1') . '</option>'
                        . '<option value="' . $s2 . '"' . ($sieger === $s2 ? ' selected' : '') . '>' . tbEsc($names[$s2] ?? 'Spieler 2') . '</option>'
                        . '</select></label>'
                        . '<button class="btn btn-small" type="submit">' . ($sieger > 0 ? 'Ergebnis korrigieren' : 'Ergebnis melden') . '</button></form>';
                }
                $html .= '</div>';
            }
            $html .= '</section>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('tbPage')) {
    /** Eigene Seite im Theme der Seite (ohne Kern-Header, s. Kopfkommentar). */
    function tbPage(string $title, string $body): void
    {
        $siteTitle = function_exists('setting') ? setting('site_title', 'rusher2510') : 'rusher2510';
        $cssUrl = function_exists('themeCssUrl') ? themeCssUrl('frontend') : 'assets/css/style.css';
        $themeClass = function_exists('themeClass') ? themeClass() : '';
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="de" class="' . tbEsc($themeClass) . '"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<meta name="robots" content="noindex">'
            . '<title>' . tbEsc($title) . ' – ' . tbEsc($siteTitle) . '</title>'
            . '<link rel="stylesheet" href="' . tbEsc($cssUrl) . '">'
            . tbCss()
            . '</head><body><div class="tb-wrap">'
            . '<div class="tb-topbar"><strong>' . tbEsc($siteTitle) . '</strong><nav>'
            . '<a class="btn btn-ghost btn-small" href="index.php">Start</a>'
            . '<a class="btn btn-ghost btn-small" href="index.php?turnier=liste">Turniere</a>'
            . '<a class="btn btn-ghost btn-small" href="mein-profil.php">Mein Profil</a>'
            . '</nav></div>'
            . $body
            . '<p class="muted small"><a href="index.php">← Zurück zur Startseite</a></p>'
            . '</div></body></html>';
        exit;
    }
}

if (!function_exists('tbFlash')) {
    function tbFlash(string $msg, bool $isError = false): void
    {
        $_SESSION['tb_flash'] = ['msg' => $msg, 'error' => $isError];
    }
}

if (!function_exists('tbRenderMemberPage')) {
    /** Mitgliederseite: Liste, Detail/Bracket, An-/Abmeldung, Ergebnis. */
    function tbRenderMemberPage(): void
    {
        tbEnsureTables();
        $me = tbCurrentMember();
        $guestsAllowed = tbSetting('bracket_gaeste') === '1';
        $detailId = (int) ($_GET['turnier'] ?? 0);

        // POST-Aktionen (immer nur eingeloggt, CSRF Pflicht).
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if ($me === null) {
                tbPage('Turniere', '<div class="card"><h1>🏆 Turniere</h1><p>Bitte <a href="login.php">einloggen</a>, um dich anzumelden oder Ergebnisse zu melden.</p></div>');
            }
            csrf_check();
            $aktion = (string) ($_POST['tb_aktion'] ?? '');
            $turnierId = (int) ($_POST['turnier_id'] ?? $detailId);
            $res = ['ok' => false, 'error' => 'Unbekannte Aktion.'];
            if ($aktion === 'anmelden') {
                $res = tbSignup($turnierId, (int) $me['id']);
            } elseif ($aktion === 'abmelden') {
                $res = tbWithdraw($turnierId, (int) $me['id']);
            } elseif ($aktion === 'ergebnis') {
                $res = tbReportResult((int) ($_POST['spiel_id'] ?? 0), (int) ($_POST['sieger_id'] ?? 0), (int) $me['id'], false);
            }
            tbFlash($res['ok'] ? (string) ($res['msg'] ?? 'Erledigt.') : (string) ($res['error'] ?? 'Fehler.'), !$res['ok']);
            header('Location: index.php?turnier=' . max(1, $turnierId));
            exit;
        }

        if ($me === null && !$guestsAllowed) {
            // Gäste sehen keine Mitgliederdaten (serverseitig).
            tbPage('Turniere', '<div class="card"><h1>🏆 Turniere</h1>'
                . '<p>Turniere sind nur für Mitglieder sichtbar. Bitte <a href="login.php">einloggen</a> oder <a href="registrieren.php">registrieren</a>.</p></div>');
        }

        $flash = '';
        if (!empty($_SESSION['tb_flash'])) {
            $f = $_SESSION['tb_flash'];
            unset($_SESSION['tb_flash']);
            $flash = '<p class="alert' . (!empty($f['error']) ? ' alert-error' : '') . '">' . tbEsc((string) $f['msg']) . '</p>';
        }
        $csrf = function_exists('csrf_token') ? csrf_token() : '';

        // Detail-Ansicht eines Turniers.
        if ($detailId > 0) {
            $t = tbGetTournament($detailId);
            if ($t === null) {
                tbPage('Turniere', $flash . '<div class="card"><h1>Turnier nicht gefunden</h1><p><a href="index.php?turnier=liste">← Alle Turniere</a></p></div>');
            }
            $teilnehmer = tbParticipants($detailId);
            $meineAnmeldung = false;
            foreach ($teilnehmer as $p) {
                if ($me !== null && (int) $p['member_id'] === (int) $me['id']) {
                    $meineAnmeldung = true;
                }
            }
            $body = $flash . '<div class="card"><p class="kicker">🏆 TURNIER · ' . tbEsc(tbStatusLabel((string) $t['status'])) . '</p>'
                . '<h1>' . tbEsc((string) $t['titel']) . '</h1>';
            if ((string) $t['spiel'] !== '') {
                $body .= '<p><strong>Spiel:</strong> ' . tbEsc((string) $t['spiel']) . '</p>';
            }
            if (!empty($t['start_datum'])) {
                $body .= '<p><strong>Start:</strong> ' . tbEsc(function_exists('formatDateTime') ? formatDateTime((string) $t['start_datum']) : (string) $t['start_datum']) . ' Uhr</p>';
            }
            if ((string) $t['beschreibung'] !== '') {
                $body .= '<p>' . nl2br(tbEsc((string) $t['beschreibung'])) . '</p>';
            }
            $body .= '<p class="muted">Teilnehmer: ' . count($teilnehmer) . ' / ' . (int) $t['max_teilnehmer']
                . ' · Punkte: Platz 1 +' . (int) $t['punkte_platz1'] . ', Platz 2 +' . (int) $t['punkte_platz2']
                . ', Platz 3 +' . (int) $t['punkte_platz3'] . '</p>';
            if ((int) ($t['sieger_id'] ?? 0) > 0) {
                $names = tbMemberNames([(int) $t['sieger_id']]);
                $body .= '<p><strong>🏆 Sieger: ' . tbEsc($names[(int) $t['sieger_id']] ?? '') . '</strong></p>';
            }
            if ($me !== null && $t['status'] === 'anmeldung') {
                if ($meineAnmeldung) {
                    $body .= '<form method="post" action="index.php?turnier=' . $detailId . '">'
                        . '<input type="hidden" name="csrf_token" value="' . tbEsc($csrf) . '">'
                        . '<input type="hidden" name="tb_aktion" value="abmelden">'
                        . '<input type="hidden" name="turnier_id" value="' . $detailId . '">'
                        . '<p>✅ Du bist angemeldet.</p><button class="btn btn-ghost" type="submit">Abmelden</button></form>';
                } elseif ((int) $t['anmeldung_offen'] === 1 && count($teilnehmer) < (int) $t['max_teilnehmer']) {
                    $body .= '<form method="post" action="index.php?turnier=' . $detailId . '">'
                        . '<input type="hidden" name="csrf_token" value="' . tbEsc($csrf) . '">'
                        . '<input type="hidden" name="tb_aktion" value="anmelden">'
                        . '<input type="hidden" name="turnier_id" value="' . $detailId . '">'
                        . '<button class="btn" type="submit">Jetzt anmelden</button></form>';
                } else {
                    $body .= '<p class="muted">Die Anmeldung ist geschlossen oder das Turnier ist voll.</p>';
                }
            } elseif ($me === null) {
                $body .= '<p><a href="login.php">Einloggen</a>, um dich anzumelden.</p>';
            }
            $body .= '</div>';
            $body .= '<div class="card"><h2>Teilnehmer (' . count($teilnehmer) . ')</h2>';
            if ($teilnehmer === []) {
                $body .= '<p class="muted">Noch niemand angemeldet.</p>';
            } else {
                $body .= '<ul class="tb-list">';
                foreach ($teilnehmer as $p) {
                    $body .= '<li>' . tbEsc((string) ($p['display_name'] !== '' ? $p['display_name'] : $p['username']))
                        . ((int) ($p['platz'] ?? 0) > 0 ? ' — <strong>Platz ' . (int) $p['platz'] . '</strong>' : '')
                        . '</li>';
                }
                $body .= '</ul>';
            }
            $body .= '</div>';
            if ($t['status'] !== 'anmeldung') {
                $body .= '<div class="card"><h2>Bracket</h2>' . tbBracketHtml($t, $me) . '</div>';
            }
            $body .= '<p><a class="btn btn-ghost" href="index.php?turnier=liste">← Alle Turniere</a></p>';
            tbPage((string) $t['titel'], $body);
        }

        // Liste: laufende + Anmeldung, darunter Archiv (beendet).
        try {
            $all = getPDO()->query('SELECT t.*, (SELECT COUNT(*) FROM {plugin_turnier_teilnehmer} p WHERE p.turnier_id = t.id) AS teilnehmer_anzahl
                FROM {plugin_turnier_turniere} t ORDER BY FIELD(t.status, \'laeuft\', \'anmeldung\', \'beendet\'), t.created_at DESC LIMIT 100')->fetchAll();
        } catch (Throwable $ex) {
            $all = [];
        }
        $body = $flash . '<div class="card"><p class="kicker">🏆 COMMUNITY</p><h1>Turniere</h1>'
            . '<p class="lead">Melde dich an, spiele im Single-Elimination-Bracket und sammle Punkte für Platz 1–3.</p></div>';
        $aktiv = array_filter($all, static fn(array $t): bool => $t['status'] !== 'beendet');
        $archiv = array_filter($all, static fn(array $t): bool => $t['status'] === 'beendet');
        $renderList = static function (array $list) use ($me): string {
            if ($list === []) {
                return '<p class="muted">Keine Turniere vorhanden.</p>';
            }
            $html = '<ul class="tb-list">';
            foreach ($list as $t) {
                $html .= '<li><a href="index.php?turnier=' . (int) $t['id'] . '"><strong>' . tbEsc((string) $t['titel']) . '</strong></a>'
                    . ' — ' . tbEsc(tbStatusLabel((string) $t['status']))
                    . ((string) $t['spiel'] !== '' ? ' · ' . tbEsc((string) $t['spiel']) : '')
                    . ' · ' . (int) $t['teilnehmer_anzahl'] . '/' . (int) $t['max_teilnehmer'] . ' Teilnehmer'
                    . (!empty($t['start_datum']) ? ' · Start: ' . tbEsc(function_exists('formatDateTime') ? formatDateTime((string) $t['start_datum']) : (string) $t['start_datum']) : '')
                    . '</li>';
            }
            return $html . '</ul>';
        };
        $body .= '<div class="card"><h2>Aktuelle Turniere</h2>' . $renderList($aktiv) . '</div>';
        $body .= '<div class="card"><h2>Archiv (beendete Turniere)</h2>' . $renderList($archiv) . '</div>';
        tbPage('Turniere', $body);
    }
}

if (!function_exists('tbTournamentFormHtml')) {
    /** Formular für Anlegen/Bearbeiten im Admin-Bereich. */
    function tbTournamentFormHtml(?array $t, string $csrf): string
    {
        $isNew = $t === null;
        $val = static fn(string $key, string $default = ''): string => tbEsc((string) ($t[$key] ?? $default));
        $startVal = '';
        if (!empty($t['start_datum'])) {
            $ts = strtotime((string) $t['start_datum']);
            $startVal = $ts === false ? '' : date('Y-m-d\TH:i', $ts);
        }
        $offen = $isNew ? tbSetting('anmeldung_offen_default') === '1' : (int) $t['anmeldung_offen'] === 1;
        $html = '<form method="post" action="" class="form-block">'
            . '<input type="hidden" name="csrf_token" value="' . tbEsc($csrf) . '">'
            . '<input type="hidden" name="tb_admin_aktion" value="' . ($isNew ? 'anlegen' : 'bearbeiten') . '">';
        if (!$isNew) {
            $html .= '<input type="hidden" name="turnier_id" value="' . (int) $t['id'] . '">';
        }
        $html .= '<label>Titel * <input type="text" name="titel" required maxlength="150" value="' . $val('titel') . '"></label>'
            . '<label>Spiel <input type="text" name="spiel" maxlength="100" value="' . $val('spiel') . '" placeholder="z. B. Rocket League"></label>'
            . '<label>Beschreibung <textarea name="beschreibung" rows="3" maxlength="1000">' . $val('beschreibung') . '</textarea></label>'
            . '<label>Max. Teilnehmer (2–256) <input type="number" name="max_teilnehmer" min="2" max="256" value="' . $val('max_teilnehmer', '16') . '"></label>'
            . '<label>Startdatum/-zeit (nur Anzeige) <input type="datetime-local" name="start_datum" value="' . tbEsc($startVal) . '"></label>'
            . '<label>Punkte Platz 1 <input type="number" name="punkte_platz1" min="0" max="100000" value="' . $val('punkte_platz1', tbSetting('punkte_platz1')) . '"></label>'
            . '<label>Punkte Platz 2 <input type="number" name="punkte_platz2" min="0" max="100000" value="' . $val('punkte_platz2', tbSetting('punkte_platz2')) . '"></label>'
            . '<label>Punkte Platz 3 <span class="muted small">(beide Halbfinal-Verlierer)</span> <input type="number" name="punkte_platz3" min="0" max="100000" value="' . $val('punkte_platz3', tbSetting('punkte_platz3')) . '"></label>'
            . '<label><input type="checkbox" name="anmeldung_offen" value="1"' . ($offen ? ' checked' : '') . '> Anmeldung offen</label>'
            . '<button class="btn" type="submit">' . ($isNew ? 'Turnier anlegen' : 'Änderungen speichern') . '</button></form>';
        return $html;
    }
}

if (!function_exists('tbRenderAdminPage')) {
    /** Admin-Seite (Plugin Manager → Einstellungen). Nur Panel-Admins. */
    function tbRenderAdminPage(): void
    {
        tbEnsureTables();
        $msg = '';
        $err = '';
        $csrf = function_exists('csrf_token') ? csrf_token() : '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tb_admin_aktion'])) {
            csrf_check();
            $aktion = (string) $_POST['tb_admin_aktion'];
            $turnierId = (int) ($_POST['turnier_id'] ?? 0);
            $res = ['ok' => false, 'error' => 'Unbekannte Aktion.'];
            if ($aktion === 'einstellungen') {
                $auslosung = (string) ($_POST['auslosung'] ?? 'anmeldung');
                tbSetSetting('punkte_platz1', (string) max(0, min(100000, (int) ($_POST['punkte_platz1'] ?? 100))));
                tbSetSetting('punkte_platz2', (string) max(0, min(100000, (int) ($_POST['punkte_platz2'] ?? 50))));
                tbSetSetting('punkte_platz3', (string) max(0, min(100000, (int) ($_POST['punkte_platz3'] ?? 25))));
                tbSetSetting('anmeldung_offen_default', isset($_POST['anmeldung_offen_default']) ? '1' : '0');
                tbSetSetting('bracket_gaeste', isset($_POST['bracket_gaeste']) ? '1' : '0');
                tbSetSetting('auslosung', in_array($auslosung, ['anmeldung', 'zufall'], true) ? $auslosung : 'anmeldung');
                tbSetSetting('startseiten_karte', isset($_POST['startseiten_karte']) ? '1' : '0');
                if (function_exists('auditLog')) {
                    auditLog('plugin_einstellungen', 'Plugin „Turnier-Brackets": Einstellungen gespeichert.');
                }
                $res = ['ok' => true, 'msg' => 'Einstellungen gespeichert.'];
            } elseif ($aktion === 'anlegen') {
                $res = tbCreateTournament($_POST + ['anmeldung_offen' => isset($_POST['anmeldung_offen'])]);
                if ($res['ok']) {
                    $res['msg'] = 'Turnier angelegt (Nr. ' . (int) $res['id'] . '). Mitglieder sehen es unter index.php?turnier=liste.';
                    if (function_exists('auditLog')) {
                        auditLog('plugin_turnier', 'Turnier angelegt: ' . (string) ($_POST['titel'] ?? ''));
                    }
                }
            } elseif ($aktion === 'bearbeiten') {
                $res = tbUpdateTournament($turnierId, $_POST + ['anmeldung_offen' => isset($_POST['anmeldung_offen'])]);
                $res['msg'] = 'Turnier gespeichert.';
            } elseif ($aktion === 'starten') {
                $res = tbStartTournament($turnierId);
                if ($res['ok'] && function_exists('auditLog')) {
                    auditLog('plugin_turnier', 'Turnier #' . $turnierId . ' gestartet.');
                }
            } elseif ($aktion === 'beenden') {
                $res = tbFinishTournament($turnierId);
                if ($res['ok'] && function_exists('auditLog')) {
                    auditLog('plugin_turnier', 'Turnier #' . $turnierId . ' beendet, Punkte vergeben.');
                }
            } elseif ($aktion === 'loeschen') {
                $res = tbDeleteTournament($turnierId)
                    ? ['ok' => true, 'msg' => 'Turnier gelöscht.']
                    : ['ok' => false, 'error' => 'Löschen fehlgeschlagen.'];
                if ($res['ok'] && function_exists('auditLog')) {
                    auditLog('plugin_turnier', 'Turnier #' . $turnierId . ' gelöscht.');
                }
            } elseif ($aktion === 'ergebnis') {
                $res = tbReportResult((int) ($_POST['spiel_id'] ?? 0), (int) ($_POST['sieger_id'] ?? 0), 0, true);
            }
            if ($res['ok']) {
                $msg = (string) ($res['msg'] ?? 'Erledigt.');
            } else {
                $err = (string) ($res['error'] ?? 'Fehler.');
            }
        }

        admin_page_start('Plugin: Turnier-Brackets', 'plugins', [
            'subtitle' => 'Turniere anlegen, starten, Ergebnisse eintragen/korrigieren und Punkte für Platz 1–3 vergeben. Mitgliederseite: index.php?turnier=liste',
        ]);
        if ($msg !== '') {
            echo '<p class="alert">' . tbEsc($msg) . '</p>';
        }
        if ($err !== '') {
            echo '<p class="alert alert-error">' . tbEsc($err) . '</p>';
        }
        $check = static fn(string $key): string => tbSetting($key) === '1' ? ' checked' : '';
        ?>
<div class="card">
  <h2>Einstellungen</h2>
  <form method="post" action="" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo tbEsc($csrf); ?>">
    <input type="hidden" name="tb_admin_aktion" value="einstellungen">
    <label>Standard-Punkte Platz 1 <input type="number" name="punkte_platz1" min="0" max="100000" value="<?php echo tbEsc(tbSetting('punkte_platz1')); ?>"></label>
    <label>Standard-Punkte Platz 2 <input type="number" name="punkte_platz2" min="0" max="100000" value="<?php echo tbEsc(tbSetting('punkte_platz2')); ?>"></label>
    <label>Standard-Punkte Platz 3 <input type="number" name="punkte_platz3" min="0" max="100000" value="<?php echo tbEsc(tbSetting('punkte_platz3')); ?>"></label>
    <label>Auslosung beim Start
      <select name="auslosung">
        <option value="anmeldung"<?php echo tbSetting('auslosung') === 'anmeldung' ? ' selected' : ''; ?>>Reihenfolge der Anmeldung (Freilose an die ersten)</option>
        <option value="zufall"<?php echo tbSetting('auslosung') === 'zufall' ? ' selected' : ''; ?>>Zufällig mischen</option>
      </select></label>
    <label><input type="checkbox" name="anmeldung_offen_default" value="1"<?php echo $check('anmeldung_offen_default'); ?>> Anmeldung bei neuen Turnieren standardmäßig offen</label>
    <label><input type="checkbox" name="bracket_gaeste" value="1"<?php echo $check('bracket_gaeste'); ?>> Turnierliste + Bracket auch für Gäste sichtbar <span class="muted small">(aus = nur Mitglieder, Standard. Anmelden geht immer nur eingeloggt.)</span></label>
    <label><input type="checkbox" name="startseiten_karte" value="1"<?php echo $check('startseiten_karte'); ?>> Hinweiskarte auf der Startseite (nur für eingeloggte Mitglieder)</label>
    <button class="btn" type="submit">Einstellungen speichern</button>
  </form>
</div>
<div class="card">
  <h2>Neues Turnier</h2>
  <?php echo tbTournamentFormHtml(null, $csrf); ?>
</div>
        <?php
        try {
            $all = getPDO()->query('SELECT t.*, (SELECT COUNT(*) FROM {plugin_turnier_teilnehmer} p WHERE p.turnier_id = t.id) AS teilnehmer_anzahl
                FROM {plugin_turnier_turniere} t ORDER BY t.created_at DESC LIMIT 100')->fetchAll();
        } catch (Throwable $ex) {
            $all = [];
        }
        echo '<div class="card"><h2>Turniere (' . count($all) . ')</h2>';
        if ($all === []) {
            echo '<p class="muted">Noch keine Turniere angelegt.</p>';
        }
        foreach ($all as $t) {
            $tid = (int) $t['id'];
            echo '<div class="card"><h3>' . tbEsc((string) $t['titel']) . ' — ' . tbEsc(tbStatusLabel((string) $t['status'])) . '</h3>';
            echo '<p class="muted small">'
                . ((string) $t['spiel'] !== '' ? tbEsc((string) $t['spiel']) . ' · ' : '')
                . (int) $t['teilnehmer_anzahl'] . '/' . (int) $t['max_teilnehmer'] . ' Teilnehmer'
                . (!empty($t['start_datum']) ? ' · Start: ' . tbEsc(function_exists('formatDateTime') ? formatDateTime((string) $t['start_datum']) : (string) $t['start_datum']) : '')
                . ' · Punkte ' . (int) $t['punkte_platz1'] . '/' . (int) $t['punkte_platz2'] . '/' . (int) $t['punkte_platz3']
                . ' · <a href="../index.php?turnier=' . $tid . '">Mitgliederseite ansehen</a></p>';
            $teilnehmer = tbParticipants($tid);
            if ($teilnehmer !== []) {
                echo '<p class="small">Teilnehmer: ';
                $names = [];
                foreach ($teilnehmer as $p) {
                    $names[] = (string) ($p['display_name'] !== '' ? $p['display_name'] : $p['username'])
                        . ((int) ($p['platz'] ?? 0) > 0 ? ' (Platz ' . (int) $p['platz'] . ')' : '');
                }
                echo tbEsc(implode(', ', $names)) . '</p>';
            }
            // Aktionen je Status.
            echo '<div class="tb-actions" style="display:flex;flex-wrap:wrap;gap:8px">';
            if ($t['status'] === 'anmeldung') {
                echo '<form method="post" action=""><input type="hidden" name="csrf_token" value="' . tbEsc($csrf) . '">'
                    . '<input type="hidden" name="tb_admin_aktion" value="starten"><input type="hidden" name="turnier_id" value="' . $tid . '">'
                    . '<button class="btn" type="submit">▶ Turnier starten (Bracket erzeugen)</button></form>';
            }
            if ($t['status'] === 'laeuft' && (int) ($t['sieger_id'] ?? 0) > 0) {
                echo '<form method="post" action=""><input type="hidden" name="csrf_token" value="' . tbEsc($csrf) . '">'
                    . '<input type="hidden" name="tb_admin_aktion" value="beenden"><input type="hidden" name="turnier_id" value="' . $tid . '">'
                    . '<button class="btn" type="submit">🏁 Beenden &amp; Punkte vergeben</button></form>';
            }
            echo '<form method="post" action="" onsubmit="return confirm(\'Turnier wirklich löschen?\')">'
                . '<input type="hidden" name="csrf_token" value="' . tbEsc($csrf) . '">'
                . '<input type="hidden" name="tb_admin_aktion" value="loeschen"><input type="hidden" name="turnier_id" value="' . $tid . '">'
                . '<button class="btn btn-ghost" type="submit">Löschen</button></form>';
            echo '</div>';
            // Bracket mit Admin-Ergebnis-Formularen.
            if ($t['status'] !== 'anmeldung') {
                $matches = tbMatches($tid);
                $ids = [];
                foreach ($matches as $m) {
                    $ids[] = (int) ($m['spieler1_id'] ?? 0);
                    $ids[] = (int) ($m['spieler2_id'] ?? 0);
                }
                $names = tbMemberNames($ids);
                $rounds = [];
                foreach ($matches as $m) {
                    $rounds[(int) $m['runde']][] = $m;
                }
                ksort($rounds);
                foreach ($rounds as $roundMatches) {
                    echo '<h4>' . tbEsc(tbRoundName(count($roundMatches))) . '</h4><ul class="news-list">';
                    foreach ($roundMatches as $m) {
                        $s1 = (int) ($m['spieler1_id'] ?? 0);
                        $s2 = (int) ($m['spieler2_id'] ?? 0);
                        $sieger = (int) ($m['sieger_id'] ?? 0);
                        echo '<li>' . tbEsc($s1 > 0 ? ($names[$s1] ?? '#' . $s1) : 'Offen')
                            . ' vs. ' . tbEsc($m['status'] === 'freilos' ? 'Freilos' : ($s2 > 0 ? ($names[$s2] ?? '#' . $s2) : 'Offen'))
                            . ($sieger > 0 ? ' — Sieger: <strong>' . tbEsc($names[$sieger] ?? '#' . $sieger) . '</strong>' : '');
                        if ($t['status'] === 'laeuft' && $m['status'] !== 'freilos' && $s1 > 0 && $s2 > 0) {
                            echo '<form method="post" action="" class="form-block">'
                                . '<input type="hidden" name="csrf_token" value="' . tbEsc($csrf) . '">'
                                . '<input type="hidden" name="tb_admin_aktion" value="ergebnis">'
                                . '<input type="hidden" name="spiel_id" value="' . (int) $m['id'] . '">'
                                . '<label>Sieger <select name="sieger_id">'
                                . '<option value="' . $s1 . '"' . ($sieger === $s1 ? ' selected' : '') . '>' . tbEsc($names[$s1] ?? 'Spieler 1') . '</option>'
                                . '<option value="' . $s2 . '"' . ($sieger === $s2 ? ' selected' : '') . '>' . tbEsc($names[$s2] ?? 'Spieler 2') . '</option>'
                                . '</select></label> <button class="btn btn-small" type="submit">' . ($sieger > 0 ? 'Korrigieren' : 'Eintragen') . '</button></form>';
                        }
                        echo '</li>';
                    }
                    echo '</ul>';
                }
            }
            echo '<details><summary>Bearbeiten</summary>' . tbTournamentFormHtml($t, $csrf) . '</details>';
            echo '</div>';
        }
        echo '</div>';
        echo '<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>';
        admin_page_end();
    }
}

if (!function_exists('tbInjectCard')) {
    /** Hinweiskarte auf der Startseite (nur eingeloggt, nur HTML). */
    function tbInjectCard(string $html): string
    {
        try {
            if (!str_contains($html, '</main>') || !str_contains($html, '</html>')) {
                return $html;
            }
            if (tbSetting('startseiten_karte') !== '1' || tbCurrentMember() === null) {
                return $html;
            }
            $card = '<div class="container"><div class="card"><h2>🏆 Turniere</h2>'
                . '<p>Community-Turniere mit Bracket und Punkten für Platz 1–3.</p>'
                . '<p><a class="btn" href="index.php?turnier=liste">Zu den Turnieren →</a></p></div></div>';
            return str_replace('</main>', $card . '</main>', $html);
        } catch (Throwable $ex) {
            return $html;
        }
    }
}

// --- Einstieg -------------------------------------------------------------
$tbScript = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$tbIsAdminPluginPage = str_ends_with($tbScript, '/admin/plugin.php')
    && (($GLOBALS['pluginSlug'] ?? '') === tbSlug())
    && function_exists('admin_page_start');
if ($tbIsAdminPluginPage) {
    if (empty($GLOBALS['tb_admin_rendered'])) {
        $GLOBALS['tb_admin_rendered'] = true;
        tbRenderAdminPage();
    }
    return;
}

// Mitgliederseite: virtuelle Route über die Startseite.
if (PHP_SAPI !== 'cli'
    && basename($tbScript) === 'index.php'
    && isset($_GET['turnier'])
    && empty($GLOBALS['tb_page_rendered'])) {
    $GLOBALS['tb_page_rendered'] = true;
    tbRenderMemberPage();
    return;
}

// Startseiten-Karte per Output-Buffer (JSON/AJAX bleibt unverändert,
// weil dort kein </main>/</html> vorkommt).
if (PHP_SAPI !== 'cli'
    && basename($tbScript) === 'index.php'
    && !str_contains($tbScript, '/admin/')
    && !str_contains($tbScript, '/install/')
    && empty($GLOBALS['tb_buffer_started'])) {
    $GLOBALS['tb_buffer_started'] = true;
    ob_start('tbInjectCard');
}
