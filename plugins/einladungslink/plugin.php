<?php
// Einladungslink mit Punkten (Plugin, v1.0.0) — jedes Mitglied hat
// einen persönlichen Einladungscode und -link
// (registrieren.php?ref=CODE). Registriert sich jemand über den
// Link, bekommen Werber und Eingeladener Punkte (Standard +50/+25).
//
// Verwaltung: Admin → Plugin Manager → „Einladungslink mit Punkten"
// → Einstellungen (Punkte, IP-Limit, an/aus + Übersicht).
// Mitgliederseite: index.php?einladung=1 (eigener Link mit
// Kopier-Button, Statistik, eingeladene Mitglieder). Ein
// hochgeladenes Plugin darf nur plugin.php enthalten (keine eigene
// Kern-Seite), deshalb läuft die Mitgliederseite als virtuelle
// Route über die Startseite; auf „Mein Profil" erscheint zusätzlich
// eine Hinweiskarte (Output-Buffer).
//
// Registrierungs-Hook ohne Kern-Änderung: ?ref=CODE wird in einem
// Cookie gespeichert (Standard 30 Tage). Nach einer erfolgreichen
// Registrierung (registrieren.php, POST) prüft eine
// Shutdown-Funktion, ob das neue Konto zum Code passt, und vergibt
// die Punkte genau einmal (UNIQUE auf invitee_id + ref_key in
// awardPoints()). Der Code (R7-XXXXXXXX) ist bewusst kein
// Benutzername, damit das Kern-Empfehlungsprogramm
// (?ref=benutzername, +25) nicht zusätzlich auslöst.
//
// Eigene Tabellen (idempotent bei erster Nutzung):
// plugin_einladung_codes, plugin_einladung_einladungen.
// Anti-Missbrauch: keine Selbst-Einladung, ein Code zählt einmal je
// neuem Konto, IP-Limit pro Tag (IP nur als SHA-256-Hash gespeichert).
// Standardmäßig deaktiviert (Plugin Manager).
declare(strict_types=1);

if (!function_exists('elSlug')) {
    function elSlug(): string
    {
        return 'einladungslink';
    }
}

if (!function_exists('elDefaults')) {
    function elDefaults(): array
    {
        return [
            'aktiv' => '1',
            'punkte_werber' => '50',
            'punkte_eingeladen' => '25',
            'ip_limit_tag' => '3',
            'cookie_tage' => '30',
            'profil_karte' => '1',
        ];
    }
}

if (!function_exists('elSetting')) {
    function elSetting(string $key): string
    {
        $default = elDefaults()[$key] ?? '';
        if (function_exists('pluginSetting')) {
            return pluginSetting(elSlug(), $key, $default);
        }
        return function_exists('setting') ? setting('plugin_' . elSlug() . '_' . $key, $default) : $default;
    }
}

if (!function_exists('elSetSetting')) {
    function elSetSetting(string $key, string $value): void
    {
        if (function_exists('pluginSetSetting')) {
            pluginSetSetting(elSlug(), $key, $value);
        } elseif (function_exists('setSetting')) {
            setSetting('plugin_' . elSlug() . '_' . $key, $value);
        }
    }
}

if (!function_exists('elEsc')) {
    function elEsc(?string $value): string
    {
        return function_exists('e') ? e($value) : htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('elEnsureTables')) {
    /** Eigene Tabellen idempotent anlegen. */
    function elEnsureTables(): bool
    {
        static $done = false;
        if ($done) {
            return true;
        }
        try {
            $pdo = getPDO();
            $pdo->exec('CREATE TABLE IF NOT EXISTS {plugin_einladung_codes} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                member_id INT UNSIGNED NOT NULL UNIQUE,
                code VARCHAR(20) NOT NULL UNIQUE,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {plugin_einladung_einladungen} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                werber_id INT UNSIGNED NOT NULL,
                eingeladen_id INT UNSIGNED NOT NULL UNIQUE,
                code VARCHAR(20) NOT NULL DEFAULT \'\',
                status ENUM(\'gutgeschrieben\',\'abgelehnt_ip\',\'abgelehnt_selbst\',\'abgelehnt_inaktiv\') NOT NULL DEFAULT \'gutgeschrieben\',
                punkte_werber INT UNSIGNED NOT NULL DEFAULT 0,
                punkte_eingeladen INT UNSIGNED NOT NULL DEFAULT 0,
                ip_hash CHAR(64) NOT NULL DEFAULT \'\',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_werber (werber_id),
                INDEX idx_ip_tag (ip_hash, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $done = true;
            return true;
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('elCurrentMember')) {
    /** Eingeloggtes Mitglied oder null (eigene Abfrage, s. Kopfkommentar). */
    function elCurrentMember(): ?array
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

if (!function_exists('elNormalizeCode')) {
    /** Code normalisieren: nur R7- + 8 Zeichen, sonst ''. */
    function elNormalizeCode(string $code): string
    {
        $code = strtoupper(trim($code));
        return preg_match('/^R7-[A-Z0-9]{8}$/', $code) === 1 ? $code : '';
    }
}

if (!function_exists('elGenerateCode')) {
    /** Neuen eindeutigen Code erzeugen (kein vorhandener Benutzername). */
    function elGenerateCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        for ($try = 0; $try < 20; $try++) {
            $suffix = '';
            for ($i = 0; $i < 8; $i++) {
                $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = 'R7-' . $suffix;
            try {
                $pdo = getPDO();
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM {plugin_einladung_codes} WHERE code = :c');
                $stmt->execute([':c' => $code]);
                if ((int) $stmt->fetchColumn() > 0) {
                    continue;
                }
                // Kern-Empfehlungsprogramm nutzt ?ref=benutzername —
                // der Code darf kein Benutzername sein (kein Doppel-Bonus).
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM {members} WHERE LOWER(username) = LOWER(:c)');
                $stmt->execute([':c' => $code]);
                if ((int) $stmt->fetchColumn() > 0) {
                    continue;
                }
            } catch (Throwable $ex) {
                // Prüfung fehlgeschlagen → Code trotzdem nutzen (UNIQUE schützt).
            }
            return $code;
        }
        return 'R7-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    }
}

if (!function_exists('elCodeForMember')) {
    /** Code eines Mitglieds holen oder anlegen. */
    function elCodeForMember(int $memberId): string
    {
        elEnsureTables();
        try {
            $pdo = getPDO();
            $stmt = $pdo->prepare('SELECT code FROM {plugin_einladung_codes} WHERE member_id = :m LIMIT 1');
            $stmt->execute([':m' => $memberId]);
            $code = (string) ($stmt->fetchColumn() ?: '');
            if ($code !== '') {
                return $code;
            }
            for ($try = 0; $try < 5; $try++) {
                $code = elGenerateCode();
                try {
                    $pdo->prepare('INSERT INTO {plugin_einladung_codes} (member_id, code) VALUES (:m, :c)')
                        ->execute([':m' => $memberId, ':c' => $code]);
                    return $code;
                } catch (Throwable $ex) {
                    // Kollision (Code oder Mitglied) → vorhandenen Code lesen.
                    $stmt = $pdo->prepare('SELECT code FROM {plugin_einladung_codes} WHERE member_id = :m LIMIT 1');
                    $stmt->execute([':m' => $memberId]);
                    $existing = (string) ($stmt->fetchColumn() ?: '');
                    if ($existing !== '') {
                        return $existing;
                    }
                }
            }
        } catch (Throwable $ex) {
        }
        return '';
    }
}

if (!function_exists('elInviteLink')) {
    /**
     * Einladungslink aus der Site-URL (Setting site_url, Admin → SEO)
     * oder aus dem aktuellen Request — keine fest verdrahtete Domain.
     */
    function elInviteLink(string $code): string
    {
        $base = '';
        if (function_exists('setting')) {
            $configured = trim(setting('site_url', ''));
            if ($configured !== '' && preg_match('#^https?://[^\s]+$#i', $configured) === 1) {
                $base = rtrim($configured, '/');
            }
        }
        if ($base === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
            if ($host !== '' && preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host) === 1) {
                $path = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
                $base = $scheme . '://' . $host . $path;
            }
        }
        return $base . '/registrieren.php?ref=' . urlencode($code);
    }
}

if (!function_exists('elInviterByCode')) {
    /** Werber zu einem Code (nur aktive Mitglieder) oder null. */
    function elInviterByCode(string $code): ?array
    {
        $code = elNormalizeCode($code);
        if ($code === '') {
            return null;
        }
        elEnsureTables();
        try {
            $stmt = getPDO()->prepare('SELECT m.id, m.username, m.display_name, m.status
                FROM {plugin_einladung_codes} c JOIN {members} m ON m.id = c.member_id
                WHERE c.code = :c LIMIT 1');
            $stmt->execute([':c' => $code]);
            $row = $stmt->fetch();
            return $row === false ? null : $row;
        } catch (Throwable $ex) {
            return null;
        }
    }
}

if (!function_exists('elVisitorIp')) {
    function elVisitorIp(): string
    {
        $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
    }
}

if (!function_exists('elNotify')) {
    function elNotify(int $memberId, ?int $actorId, string $message): void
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
            getPDO()->prepare('INSERT INTO {notifications} (member_id, type, actor_member_id, related_id, message, link) VALUES (:m, \'competition\', :a, NULL, :msg, :l)')
                ->execute([
                    ':m' => $memberId,
                    ':a' => $actorId,
                    ':msg' => mb_substr($message, 0, 255),
                    ':l' => 'index.php?einladung=1',
                ]);
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('elProcessRegistration')) {
    /**
     * Nach erfolgreicher Registrierung: Einladung gutschreiben.
     * Wird als Shutdown-Funktion des Registrierungs-POSTs aufgerufen;
     * prüft, dass das eingeloggte Konto das gerade angelegte ist.
     * Genau einmal je neuem Konto (UNIQUE eingeladen_id + ref_key).
     */
    function elProcessRegistration(string $code, string $expectedUsername): void
    {
        try {
            if (elSetting('aktiv') !== '1') {
                return;
            }
            $code = elNormalizeCode($code);
            if ($code === '') {
                return;
            }
            $newMemberId = (int) ($_SESSION['member_id'] ?? 0);
            if ($newMemberId <= 0) {
                return;
            }
            elEnsureTables();
            $pdo = getPDO();
            // Das Konto muss das gerade registrierte sein (Name + frisch).
            $stmt = $pdo->prepare('SELECT id, username, status, created_at FROM {members} WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $newMemberId]);
            $newMember = $stmt->fetch();
            if ($newMember === false
                || strcasecmp((string) $newMember['username'], $expectedUsername) !== 0
                || ($newMember['status'] ?? '') !== 'active') {
                return;
            }
            $createdTs = strtotime((string) $newMember['created_at']);
            if ($createdTs === false || time() - $createdTs > 600) {
                return; // Kein frisches Konto → kein Bonus (z. B. normaler Login).
            }
            // Schon verarbeitet? (Auch abgelehnte zählen als verarbeitet.)
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM {plugin_einladung_einladungen} WHERE eingeladen_id = :e');
            $stmt->execute([':e' => $newMemberId]);
            if ((int) $stmt->fetchColumn() > 0) {
                return;
            }
            $inviter = elInviterByCode($code);
            if ($inviter === null) {
                return; // Unbekannter Code → nichts gutschreiben.
            }
            $inviterId = (int) $inviter['id'];
            $ipHash = hash('sha256', elVisitorIp());
            $status = 'gutgeschrieben';
            if ($inviterId === $newMemberId) {
                $status = 'abgelehnt_selbst';
            } elseif (($inviter['status'] ?? '') !== 'active') {
                $status = 'abgelehnt_inaktiv';
            } else {
                $limit = max(0, (int) elSetting('ip_limit_tag'));
                if ($limit > 0 && elVisitorIp() !== '') {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {plugin_einladung_einladungen}
                        WHERE ip_hash = :h AND status = 'gutgeschrieben' AND DATE(created_at) = CURDATE()");
                    $stmt->execute([':h' => $ipHash]);
                    if ((int) $stmt->fetchColumn() >= $limit) {
                        $status = 'abgelehnt_ip';
                    }
                }
            }
            $punkteWerber = $status === 'gutgeschrieben' ? max(0, min(100000, (int) elSetting('punkte_werber'))) : 0;
            $punkteEingeladen = $status === 'gutgeschrieben' ? max(0, min(100000, (int) elSetting('punkte_eingeladen'))) : 0;
            // Eintrag zuerst (UNIQUE schützt vor Doppel-Gutschrift).
            $pdo->prepare('INSERT INTO {plugin_einladung_einladungen}
                (werber_id, eingeladen_id, code, status, punkte_werber, punkte_eingeladen, ip_hash)
                VALUES (:w, :e, :c, :s, :pw, :pe, :h)')
                ->execute([
                    ':w' => $inviterId,
                    ':e' => $newMemberId,
                    ':c' => $code,
                    ':s' => $status,
                    ':pw' => $punkteWerber,
                    ':pe' => $punkteEingeladen,
                    ':h' => $ipHash,
                ]);
            if ($status !== 'gutgeschrieben') {
                return;
            }
            // Kern-Empfehlungsprogramm nicht doppelt: referred_by nur
            // setzen, wenn leer (Anzeige/Statistik der Seite).
            try {
                $cols = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = \'referred_by\'');
                $cols->execute([':t' => (defined('DB_PREFIX') ? (string) DB_PREFIX : '') . 'members']);
                if ((int) $cols->fetchColumn() > 0) {
                    $pdo->prepare('UPDATE {members} SET referred_by = :r WHERE id = :id AND (referred_by IS NULL OR referred_by = 0)')
                        ->execute([':r' => $inviterId, ':id' => $newMemberId]);
                }
            } catch (Throwable $ex) {
            }
            if (function_exists('awardPoints')) {
                if ($punkteWerber > 0) {
                    awardPoints($inviterId, 'einladung', $punkteWerber, 'einladung-werber-' . $newMemberId);
                }
                if ($punkteEingeladen > 0) {
                    awardPoints($newMemberId, 'einladung_bonus', $punkteEingeladen, 'einladung-eingeladen-' . $newMemberId);
                }
            }
            elNotify($inviterId, $newMemberId,
                'Deine Einladung hat geklappt: ' . (string) $newMember['username'] . ' ist jetzt Mitglied'
                . ($punkteWerber > 0 ? ' (+' . $punkteWerber . ' Punkte für dich)' : '') . '.');
            // Cookie verbraucht.
            if (!headers_sent()) {
                setcookie('einladung_ref', '', time() - 3600, '/', '', !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', true);
            }
            unset($_COOKIE['einladung_ref'], $_SESSION['einladung_ref']);
        } catch (Throwable $ex) {
            // Einladungs-Bonus darf die Registrierung nie brechen.
        }
    }
}

if (!function_exists('elCss')) {
    function elCss(): string
    {
        return <<<'CSS'
<style>
.el-wrap{max-width:900px;margin:0 auto;padding:16px;box-sizing:border-box}
.el-topbar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;margin-bottom:16px}
.el-topbar nav{display:flex;flex-wrap:wrap;gap:8px}
.el-linkrow{display:flex;flex-wrap:wrap;gap:8px}
.el-linkrow input{flex:1 1 260px;min-width:0;box-sizing:border-box}
.el-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(180px,100%),1fr));gap:12px}
.el-stat{border:1px solid rgba(127,127,127,.35);border-radius:12px;padding:12px}
.el-stat strong{font-size:26px;display:block}
.el-list{list-style:none;padding:0;margin:0}
.el-list li{padding:8px 0;border-bottom:1px solid rgba(127,127,127,.25);overflow-wrap:anywhere}
img,table{max-width:100%}
</style>
CSS;
    }
}

if (!function_exists('elPage')) {
    function elPage(string $title, string $body): void
    {
        $siteTitle = function_exists('setting') ? setting('site_title', 'rusher2510') : 'rusher2510';
        $cssUrl = function_exists('themeCssUrl') ? themeCssUrl('frontend') : 'assets/css/style.css';
        $themeClass = function_exists('themeClass') ? themeClass() : '';
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="de" class="' . elEsc($themeClass) . '"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<meta name="robots" content="noindex">'
            . '<title>' . elEsc($title) . ' – ' . elEsc($siteTitle) . '</title>'
            . '<link rel="stylesheet" href="' . elEsc($cssUrl) . '">'
            . elCss()
            . '</head><body><div class="el-wrap">'
            . '<div class="el-topbar"><strong>' . elEsc($siteTitle) . '</strong><nav>'
            . '<a class="btn btn-ghost btn-small" href="index.php">Start</a>'
            . '<a class="btn btn-ghost btn-small" href="mein-profil.php">Mein Profil</a>'
            . '</nav></div>'
            . $body
            . '<p class="muted small"><a href="index.php">← Zurück zur Startseite</a></p>'
            . '</div></body></html>';
        exit;
    }
}

if (!function_exists('elRenderMemberPage')) {
    /** Mitgliederseite: eigener Link, Statistik, Eingeladene. Nur eingeloggt. */
    function elRenderMemberPage(): void
    {
        $me = elCurrentMember();
        if ($me === null) {
            elPage('Einladungslink', '<div class="card"><h1>🔗 Einladungslink</h1>'
                . '<p>Dein persönlicher Einladungslink ist nur für Mitglieder sichtbar. Bitte <a href="login.php">einloggen</a> oder <a href="registrieren.php">registrieren</a>.</p></div>');
        }
        elEnsureTables();
        $code = elCodeForMember((int) $me['id']);
        $link = $code !== '' ? elInviteLink($code) : '';
        $punkteWerber = max(0, (int) elSetting('punkte_werber'));
        $punkteEingeladen = max(0, (int) elSetting('punkte_eingeladen'));
        $invited = [];
        $credited = 0;
        $pointsEarned = 0;
        try {
            $stmt = getPDO()->prepare("SELECT e.created_at, e.status, e.punkte_werber, m.username, m.display_name
                FROM {plugin_einladung_einladungen} e JOIN {members} m ON m.id = e.eingeladen_id
                WHERE e.werber_id = :w ORDER BY e.created_at DESC LIMIT 100");
            $stmt->execute([':w' => (int) $me['id']]);
            $invited = $stmt->fetchAll();
            foreach ($invited as $row) {
                if ($row['status'] === 'gutgeschrieben') {
                    $credited++;
                    $pointsEarned += (int) $row['punkte_werber'];
                }
            }
        } catch (Throwable $ex) {
        }
        $body = '<div class="card"><p class="kicker">🔗 MITGLIEDER WERBEN</p><h1>Dein Einladungslink</h1>';
        if (elSetting('aktiv') !== '1') {
            $body .= '<p class="alert alert-error">Das Einladungsprogramm ist gerade pausiert — neue Registrierungen über deinen Link bringen aktuell keine Punkte.</p>';
        }
        $body .= '<p>Teile deinen persönlichen Link: Registriert sich jemand darüber, bekommst du <strong>+'
            . $punkteWerber . ' Punkte</strong> und dein Gast <strong>+' . $punkteEingeladen . ' Punkte</strong> als Willkommens-Bonus.</p>';
        if ($link !== '') {
            $body .= '<div class="el-linkrow"><input type="text" id="el-link" readonly value="' . elEsc($link) . '" aria-label="Dein Einladungslink">'
                . '<button class="btn" type="button" id="el-copy">Link kopieren</button></div>'
                . '<p class="muted small" id="el-copy-msg" role="status"></p>'
                . '<p class="muted small">Dein Code: <strong>' . elEsc($code) . '</strong> · Der Link wird '
                . max(1, (int) elSetting('cookie_tage')) . ' Tage im Browser deines Gastes gespeichert.</p>'
                . '<script>(function(){var b=document.getElementById("el-copy"),i=document.getElementById("el-link"),m=document.getElementById("el-copy-msg");'
                . 'if(!b||!i)return;b.addEventListener("click",function(){function done(){m.textContent="Link kopiert!";}'
                . 'if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(i.value).then(done,function(){i.select();document.execCommand("copy");done();});}'
                . 'else{i.select();document.execCommand("copy");done();}});})();</script>';
        } else {
            $body .= '<p class="alert alert-error">Dein Code konnte nicht erzeugt werden — bitte später erneut versuchen.</p>';
        }
        $body .= '</div>';
        $body .= '<div class="card"><h2>Deine Statistik</h2><div class="el-stats">'
            . '<div class="el-stat"><strong>' . $credited . '</strong>erfolgreich eingeladen</div>'
            . '<div class="el-stat"><strong>' . $pointsEarned . '</strong>Punkte durch Einladungen</div>'
            . '</div></div>';
        $body .= '<div class="card"><h2>Von dir eingeladen</h2>';
        if ($invited === []) {
            $body .= '<p class="muted">Noch niemand — teile deinen Link mit Freunden!</p>';
        } else {
            $body .= '<ul class="el-list">';
            foreach ($invited as $row) {
                $name = (string) ($row['display_name'] !== '' ? $row['display_name'] : $row['username']);
                $body .= '<li><strong>' . elEsc($name) . '</strong> (@' . elEsc((string) $row['username']) . ') · '
                    . elEsc(function_exists('formatDate') ? formatDate((string) $row['created_at']) : (string) $row['created_at'])
                    . ($row['status'] === 'gutgeschrieben'
                        ? ' · +' . (int) $row['punkte_werber'] . ' Punkte'
                        : ' · <span class="muted">keine Punkte (Limit/Schutz)</span>')
                    . '</li>';
            }
            $body .= '</ul>';
        }
        $body .= '</div>';
        elPage('Einladungslink', $body);
    }
}

if (!function_exists('elRenderAdminPage')) {
    /** Admin-Seite: Einstellungen + Übersicht. Nur Panel-Admins. */
    function elRenderAdminPage(): void
    {
        elEnsureTables();
        $msg = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['el_admin_aktion'] ?? '') === 'einstellungen') {
            csrf_check();
            elSetSetting('aktiv', isset($_POST['aktiv']) ? '1' : '0');
            elSetSetting('punkte_werber', (string) max(0, min(100000, (int) ($_POST['punkte_werber'] ?? 50))));
            elSetSetting('punkte_eingeladen', (string) max(0, min(100000, (int) ($_POST['punkte_eingeladen'] ?? 25))));
            elSetSetting('ip_limit_tag', (string) max(0, min(1000, (int) ($_POST['ip_limit_tag'] ?? 3))));
            elSetSetting('cookie_tage', (string) max(1, min(365, (int) ($_POST['cookie_tage'] ?? 30))));
            elSetSetting('profil_karte', isset($_POST['profil_karte']) ? '1' : '0');
            if (function_exists('auditLog')) {
                auditLog('plugin_einstellungen', 'Plugin „Einladungslink mit Punkten": Einstellungen gespeichert.');
            }
            $msg = 'Einstellungen gespeichert.';
        }
        $csrf = function_exists('csrf_token') ? csrf_token() : '';
        $check = static fn(string $key): string => elSetting($key) === '1' ? ' checked' : '';

        $total = 0;
        $credited = 0;
        $top = [];
        $recent = [];
        try {
            $pdo = getPDO();
            $total = (int) $pdo->query('SELECT COUNT(*) FROM {plugin_einladung_einladungen}')->fetchColumn();
            $credited = (int) $pdo->query("SELECT COUNT(*) FROM {plugin_einladung_einladungen} WHERE status = 'gutgeschrieben'")->fetchColumn();
            $top = $pdo->query("SELECT m.username, m.display_name, COUNT(*) AS anzahl, COALESCE(SUM(e.punkte_werber),0) AS punkte
                FROM {plugin_einladung_einladungen} e JOIN {members} m ON m.id = e.werber_id
                WHERE e.status = 'gutgeschrieben'
                GROUP BY e.werber_id, m.username, m.display_name ORDER BY anzahl DESC, punkte DESC LIMIT 10")->fetchAll();
            $recent = $pdo->query('SELECT e.created_at, e.status, e.punkte_werber, e.punkte_eingeladen,
                    w.username AS werber, n.username AS eingeladen
                FROM {plugin_einladung_einladungen} e
                JOIN {members} w ON w.id = e.werber_id
                JOIN {members} n ON n.id = e.eingeladen_id
                ORDER BY e.created_at DESC LIMIT 20')->fetchAll();
        } catch (Throwable $ex) {
        }
        $statusLabel = static fn(string $s): string => match ($s) {
            'gutgeschrieben' => 'gutgeschrieben',
            'abgelehnt_ip' => 'abgelehnt (IP-Limit)',
            'abgelehnt_selbst' => 'abgelehnt (Selbst-Einladung)',
            'abgelehnt_inaktiv' => 'abgelehnt (Werber inaktiv)',
            default => $s,
        };

        admin_page_start('Plugin: Einladungslink mit Punkten', 'plugins', [
            'subtitle' => 'Persönlicher Einladungslink je Mitglied (index.php?einladung=1) — Punkte für Werber und Eingeladenen bei der Registrierung.',
        ]);
        if ($msg !== '') {
            echo '<p class="alert">' . elEsc($msg) . '</p>';
        }
        ?>
<div class="card">
  <h2>Einstellungen</h2>
  <form method="post" action="" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo elEsc($csrf); ?>">
    <input type="hidden" name="el_admin_aktion" value="einstellungen">
    <label><input type="checkbox" name="aktiv" value="1"<?php echo $check('aktiv'); ?>> Einladungsprogramm aktiv <span class="muted small">(aus = keine Punkte für neue Registrierungen)</span></label>
    <label>Punkte für den Werber <input type="number" name="punkte_werber" min="0" max="100000" value="<?php echo elEsc(elSetting('punkte_werber')); ?>"></label>
    <label>Punkte für den Eingeladenen <input type="number" name="punkte_eingeladen" min="0" max="100000" value="<?php echo elEsc(elSetting('punkte_eingeladen')); ?>"></label>
    <label>IP-Limit: max. gutgeschriebene Einladungen je IP und Tag <span class="muted small">(0 = kein Limit; IP wird nur als Hash gespeichert)</span>
      <input type="number" name="ip_limit_tag" min="0" max="1000" value="<?php echo elEsc(elSetting('ip_limit_tag')); ?>"></label>
    <label>Cookie-Dauer (Tage) <input type="number" name="cookie_tage" min="1" max="365" value="<?php echo elEsc(elSetting('cookie_tage')); ?>"></label>
    <label><input type="checkbox" name="profil_karte" value="1"<?php echo $check('profil_karte'); ?>> Hinweiskarte auf „Mein Profil" anzeigen</label>
    <button class="btn" type="submit">Einstellungen speichern</button>
  </form>
  <p class="muted small">Hinweis: Das Kern-Empfehlungsprogramm (?ref=benutzername, +25 Punkte, Feature-Schalter „Empfehlungsprogramm") läuft unabhängig weiter. Die Plugin-Codes (R7-…) lösen es nicht aus, es gibt also keinen Doppel-Bonus für denselben Link.</p>
</div>
<div class="card">
  <h2>Übersicht</h2>
  <p>Einladungen gesamt: <strong><?php echo $total; ?></strong> · davon gutgeschrieben: <strong><?php echo $credited; ?></strong></p>
  <h3>Top-Werber</h3>
  <?php if ($top === []): ?><p class="muted">Noch keine gutgeschriebenen Einladungen.</p>
  <?php else: ?><ul class="news-list">
    <?php foreach ($top as $row): ?>
      <li><strong><?php echo elEsc((string) ($row['display_name'] !== '' ? $row['display_name'] : $row['username'])); ?></strong>
        (@<?php echo elEsc((string) $row['username']); ?>) — <?php echo (int) $row['anzahl']; ?> Einladung(en), <?php echo (int) $row['punkte']; ?> Punkte</li>
    <?php endforeach; ?></ul>
  <?php endif; ?>
  <h3>Letzte Einladungen</h3>
  <?php if ($recent === []): ?><p class="muted">Noch keine Einladungen.</p>
  <?php else: ?><ul class="news-list">
    <?php foreach ($recent as $row): ?>
      <li>@<?php echo elEsc((string) $row['werber']); ?> → @<?php echo elEsc((string) $row['eingeladen']); ?>
        · <?php echo elEsc(function_exists('formatDateTime') ? formatDateTime((string) $row['created_at']) : (string) $row['created_at']); ?>
        · <?php echo elEsc($statusLabel((string) $row['status'])); ?>
        <?php if ($row['status'] === 'gutgeschrieben'): ?>(+<?php echo (int) $row['punkte_werber']; ?>/+<?php echo (int) $row['punkte_eingeladen']; ?> Punkte)<?php endif; ?></li>
    <?php endforeach; ?></ul>
  <?php endif; ?>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
        <?php
        admin_page_end();
    }
}

if (!function_exists('elInjectCard')) {
    /** Hinweiskarte auf „Mein Profil" (nur eingeloggt, nur HTML). */
    function elInjectCard(string $html): string
    {
        try {
            if (!str_contains($html, '</main>') || !str_contains($html, '</html>')) {
                return $html;
            }
            if (elSetting('profil_karte') !== '1' || elCurrentMember() === null) {
                return $html;
            }
            $card = '<div class="container"><div class="card"><h2>🔗 Freunde einladen, Punkte sammeln</h2>'
                . '<p>Mit deinem persönlichen Einladungslink bekommt ihr beide Punkte: du +'
                . max(0, (int) elSetting('punkte_werber')) . ', dein Gast +'
                . max(0, (int) elSetting('punkte_eingeladen')) . '.</p>'
                . '<p><a class="btn" href="index.php?einladung=1">Mein Einladungslink →</a></p></div></div>';
            return str_replace('</main>', $card . '</main>', $html);
        } catch (Throwable $ex) {
            return $html;
        }
    }
}

// --- Einstieg -------------------------------------------------------------
$elScript = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$elIsAdminPluginPage = str_ends_with($elScript, '/admin/plugin.php')
    && (($GLOBALS['pluginSlug'] ?? '') === elSlug())
    && function_exists('admin_page_start');
if ($elIsAdminPluginPage) {
    if (empty($GLOBALS['el_admin_rendered'])) {
        $GLOBALS['el_admin_rendered'] = true;
        elRenderAdminPage();
    }
    return;
}

if (PHP_SAPI !== 'cli' && !str_contains($elScript, '/admin/') && !str_contains($elScript, '/install/')) {
    // ?ref=CODE merken (Cookie + Session), auf jeder Frontend-Seite.
    $elRef = elNormalizeCode((string) ($_GET['ref'] ?? ''));
    if ($elRef !== '' && elSetting('aktiv') === '1') {
        $_SESSION['einladung_ref'] = $elRef;
        if (!headers_sent()) {
            $elDays = max(1, min(365, (int) elSetting('cookie_tage')));
            setcookie('einladung_ref', $elRef, [
                'expires' => time() + $elDays * 86400,
                'path' => '/',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }
    // Registrierungs-Hook: nach erfolgreichem POST gutschreiben.
    if (basename($elScript) === 'registrieren.php'
        && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
        && empty($GLOBALS['el_reg_hook'])) {
        $GLOBALS['el_reg_hook'] = true;
        $elCode = elNormalizeCode((string) ($_POST['ref'] ?? ''));
        if ($elCode === '') {
            $elCode = elNormalizeCode((string) ($_COOKIE['einladung_ref'] ?? $_SESSION['einladung_ref'] ?? ''));
        }
        $elUsername = trim((string) ($_POST['username'] ?? ''));
        if ($elCode !== '' && $elUsername !== '') {
            register_shutdown_function(static function () use ($elCode, $elUsername): void {
                elProcessRegistration($elCode, $elUsername);
            });
        }
    }
    // Mitgliederseite: virtuelle Route über die Startseite.
    if (basename($elScript) === 'index.php'
        && isset($_GET['einladung'])
        && empty($GLOBALS['el_page_rendered'])) {
        $GLOBALS['el_page_rendered'] = true;
        elRenderMemberPage();
        return;
    }
    // Hinweiskarte auf „Mein Profil" per Output-Buffer.
    if (basename($elScript) === 'mein-profil.php' && empty($GLOBALS['el_buffer_started'])) {
        $GLOBALS['el_buffer_started'] = true;
        ob_start('elInjectCard');
    }
}
