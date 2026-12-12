<?php
// E-Mail-Benachrichtigungen (Plugin, v1.0.0) — Mitglieder bekommen auf
// Wunsch (Opt-in, standardmäßig AUS) E-Mails zu: neuen privaten
// Nachrichten, Freundschaftsanfragen, Event-Erinnerungen (24 h vorher),
// Wall-Kommentaren/-Reaktionen und Forum-Antworten.
// Einstellungen: Admin → Plugin Manager → „E-Mail-Benachrichtigungen" →
// Einstellungen (Absender, SMTP oder PHP mail(), Testmail, Rate-Limit).
// Mitglieder schalten die Typen in „Mein Profil" / „Benachrichtigungen"
// ein und aus. Standardmäßig deaktiviert (Plugin Manager).
//
// Technik (keine Kern-Dateien nötig, keine externen Bibliotheken):
// - Der Kern hat keinen Hook in notifyMember(), deshalb prüft das Plugin
//   bei Seitenaufrufen (gedrosselt, max. 1×/Minute) neue Einträge in der
//   notifications-Tabelle seit dem letzten Wasserzeichen und reiht
//   E-Mails für Mitglieder mit Opt-in in die eigene Queue ein
//   (Tabellen plugin_email_prefs + plugin_email_queue, werden
//   idempotent angelegt). Event-Erinnerungen kommen aus events +
//   event_registrations (Teilnehmer, Event innerhalb von 24 h).
// - Die Queue wird bei Seitenaufrufen gedrosselt abgearbeitet (wenige
//   Mails pro Aufruf, Rate-Limit pro Stunde) oder per Button im
//   Plugin Manager („Queue jetzt senden").
// - Versand: eigener SMTP-Client in PHP (stream_socket_client,
//   STARTTLS/SSL, AUTH LOGIN) oder PHP mail() als Fallback. Ist nichts
//   konfiguriert, bleiben Mails in der Queue und der Admin sieht einen
//   Hinweis — für Mitglieder gibt es keine Fehler.
// - Jede Mail enthält einen signierten Abmelde-Link (HMAC-Token), der
//   ohne Login funktioniert (nur diese Art oder alle abbestellen).
//   E-Mail-Adressen anderer Mitglieder stehen nie in einer Mail.
// - Test-Override: Ist die Konstante PLUGIN_EMAIL_LOG_FILE definiert
//   (z. B. in includes/config.php), werden Mails als JSON-Zeilen in
//   diese Datei geschrieben statt versendet (für Tests/Staging).
declare(strict_types=1);

if (!function_exists('emnSlug')) {
    function emnSlug(): string
    {
        return 'email-benachrichtigungen';
    }
}

if (!function_exists('emnTypes')) {
    /**
     * E-Mail-Typen (Opt-in) mit deutschen Namen und den zugehörigen
     * notifications-Typen des Kerns. event_reminder hat keinen
     * notifications-Typ — die Erinnerung erzeugt das Plugin selbst.
     */
    function emnTypes(): array
    {
        return [
            'private_message' => ['label' => 'Neue private Nachrichten', 'notify' => ['private_message']],
            'friend_request' => ['label' => 'Freundschaftsanfragen', 'notify' => ['friend_request', 'friend_accepted']],
            'event_reminder' => ['label' => 'Event-Erinnerungen (24 Stunden vorher)', 'notify' => []],
            'wall' => ['label' => 'Wall-Kommentare & Reaktionen', 'notify' => ['wall_comment', 'wall_like', 'comment_like', 'wall_repost']],
            'forum_reply' => ['label' => 'Forum-Antworten', 'notify' => ['forum_reply']],
        ];
    }
}

if (!function_exists('emnDefaults')) {
    function emnDefaults(): array
    {
        $siteTitle = 'rusher2510';
        if (function_exists('setting')) {
            $siteTitle = trim(setting('site_title', $siteTitle)) ?: $siteTitle;
        }
        return [
            'sender_name' => $siteTitle,
            'sender_email' => '',
            'admin_email' => '',
            'smtp_host' => '',
            'smtp_port' => '587',
            'smtp_encryption' => 'tls',
            'smtp_username' => '',
            'smtp_password' => '',
            'mail_fallback' => '0',
            'rate_limit' => '50',
            // Intern (keine Admin-Felder): Wasserzeichen + Drossel-Zeiten.
            'last_notification_id' => '',
            'last_scan' => '0',
            'last_send' => '0',
            'token_secret' => '',
        ];
    }
}

if (!function_exists('emnSetting')) {
    function emnSetting(string $key): string
    {
        $defaults = emnDefaults();
        $default = $defaults[$key] ?? '';
        if (function_exists('pluginSetting')) {
            return pluginSetting(emnSlug(), $key, $default);
        }
        if (function_exists('setting')) {
            return setting('plugin_' . emnSlug() . '_' . $key, $default);
        }
        return $default;
    }
}

if (!function_exists('emnSetSetting')) {
    function emnSetSetting(string $key, string $value): void
    {
        if (function_exists('pluginSetSetting')) {
            pluginSetSetting(emnSlug(), $key, $value);
        } elseif (function_exists('setSetting')) {
            setSetting('plugin_' . emnSlug() . '_' . $key, $value);
        }
    }
}

if (!function_exists('emnEsc')) {
    function emnEsc(string $value): string
    {
        return function_exists('e')
            ? e($value)
            : htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('emnBasePath')) {
    function emnBasePath(): string
    {
        $base = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
        return $base . '/';
    }
}

if (!function_exists('emnSiteUrl')) {
    /** Absolute Basis-URL der Seite (ohne Schrägstrich am Ende). */
    function emnSiteUrl(): string
    {
        if (function_exists('seoSiteUrl')) {
            $url = trim(seoSiteUrl());
            if ($url !== '') {
                return rtrim($url, '/');
            }
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
        return $scheme . '://' . ($host !== '' ? $host : 'localhost') . rtrim(emnBasePath(), '/');
    }
}

if (!function_exists('emnEnsureTables')) {
    /** Eigene Tabellen idempotent anlegen (plugin_email_prefs/-queue). */
    function emnEnsureTables(): bool
    {
        static $done = null;
        if ($done !== null) {
            return $done;
        }
        $done = false;
        if (!function_exists('getPDO')) {
            return $done;
        }
        try {
            $pdo = getPDO();
            $pdo->exec('CREATE TABLE IF NOT EXISTS {plugin_email_prefs} (
                member_id INT UNSIGNED NOT NULL,
                type VARCHAR(40) NOT NULL,
                enabled TINYINT(1) NOT NULL DEFAULT 0,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (member_id, type),
                INDEX idx_type_enabled (type, enabled)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {plugin_email_queue} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                member_id INT UNSIGNED NOT NULL,
                type VARCHAR(40) NOT NULL,
                dedupe_key VARCHAR(120) NOT NULL,
                recipient VARCHAR(255) NOT NULL,
                subject VARCHAR(255) NOT NULL,
                body_text TEXT NOT NULL,
                body_html TEXT NOT NULL,
                unsubscribe_url VARCHAR(500) NOT NULL DEFAULT \'\',
                status ENUM(\'pending\',\'sent\',\'failed\') NOT NULL DEFAULT \'pending\',
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                last_error VARCHAR(500) NOT NULL DEFAULT \'\',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                sent_at DATETIME NULL DEFAULT NULL,
                UNIQUE KEY uk_dedupe (dedupe_key),
                INDEX idx_status (status, id),
                INDEX idx_sent (sent_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $done = true;
        } catch (Throwable $ex) {
            $done = false;
        }
        return $done;
    }
}

if (!function_exists('emnPrefsOf')) {
    /** Opt-in-Einstellungen eines Mitglieds (Typ => bool, Standard AUS). */
    function emnPrefsOf(int $memberId): array
    {
        $prefs = [];
        foreach (emnTypes() as $type => $info) {
            $prefs[$type] = false;
        }
        if ($memberId <= 0 || !emnEnsureTables()) {
            return $prefs;
        }
        try {
            $stmt = getPDO()->prepare('SELECT type, enabled FROM {plugin_email_prefs} WHERE member_id = :m');
            $stmt->execute([':m' => $memberId]);
            foreach ($stmt->fetchAll() as $row) {
                if (array_key_exists((string) $row['type'], $prefs)) {
                    $prefs[(string) $row['type']] = (int) $row['enabled'] === 1;
                }
            }
        } catch (Throwable $ex) {
        }
        return $prefs;
    }
}

if (!function_exists('emnSetPref')) {
    function emnSetPref(int $memberId, string $type, bool $enabled): void
    {
        if ($memberId <= 0 || !array_key_exists($type, emnTypes()) || !emnEnsureTables()) {
            return;
        }
        try {
            getPDO()->prepare('INSERT INTO {plugin_email_prefs} (member_id, type, enabled) VALUES (:m, :t, :e) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)')
                ->execute([':m' => $memberId, ':t' => $type, ':e' => $enabled ? 1 : 0]);
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('emnTokenSecret')) {
    /**
     * Geheimnis für Abmelde-Tokens: wird beim ersten Bedarf zufällig
     * erzeugt und als Plugin-Einstellung gespeichert (nie angezeigt).
     */
    function emnTokenSecret(bool $create = true): string
    {
        $secret = emnSetting('token_secret');
        if ($secret === '' && $create) {
            try {
                $secret = bin2hex(random_bytes(32));
            } catch (Throwable $ex) {
                $secret = hash('sha256', uniqid('emn', true) . mt_rand());
            }
            emnSetSetting('token_secret', $secret);
        }
        return $secret;
    }
}

if (!function_exists('emnUnsubscribeToken')) {
    function emnUnsubscribeToken(int $memberId, string $type, bool $createSecret = true): string
    {
        $secret = emnTokenSecret($createSecret);
        if ($secret === '') {
            return '';
        }
        return hash_hmac('sha256', $memberId . '|' . $type, $secret);
    }
}

if (!function_exists('emnUnsubscribeUrl')) {
    function emnUnsubscribeUrl(int $memberId, string $type): string
    {
        return emnSiteUrl() . '/?email=abmelden&m=' . $memberId
            . '&t=' . urlencode($type)
            . '&token=' . emnUnsubscribeToken($memberId, $type);
    }
}

if (!function_exists('emnSubjectFor')) {
    function emnSubjectFor(string $type): string
    {
        $site = trim(emnSetting('sender_name')) ?: emnDefaults()['sender_name'];
        return match ($type) {
            'private_message' => 'Neue private Nachricht bei ' . $site,
            'friend_request' => 'Neue Freundschaftsanfrage bei ' . $site,
            'event_reminder' => 'Event-Erinnerung von ' . $site,
            'wall' => 'Neue Aktivität an deinem Wall-Beitrag bei ' . $site,
            'forum_reply' => 'Neue Forum-Antwort bei ' . $site,
            default => 'Benachrichtigung von ' . $site,
        };
    }
}

if (!function_exists('emnEnqueue')) {
    /**
     * Eine Mail in die Queue einreihen (dedupe_key verhindert Doppel).
     * $member braucht id, email, display_name. Keine fremden Adressen
     * im Inhalt — nur der Benachrichtigungs-Text des Kerns.
     */
    function emnEnqueue(array $member, string $type, string $dedupeKey, string $message, string $linkPath): bool
    {
        $memberId = (int) ($member['id'] ?? 0);
        $email = trim((string) ($member['email'] ?? ''));
        if ($memberId <= 0 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || !emnEnsureTables()) {
            return false;
        }
        // Link nur relativ zur Seite (kein fremdes Ziel aus der DB).
        $linkPath = trim($linkPath);
        if ($linkPath === '' || str_starts_with($linkPath, '//')
            || preg_match('#^[a-z][a-z0-9+.-]*:#i', $linkPath) === 1) {
            $linkPath = 'notifications.php';
        }
        $url = emnSiteUrl() . '/' . ltrim($linkPath, '/');
        $name = trim((string) ($member['display_name'] ?? '')) ?: 'Mitglied';
        $site = trim(emnSetting('sender_name')) ?: emnDefaults()['sender_name'];
        $label = emnTypes()[$type]['label'] ?? 'Benachrichtigungen';
        $unsub = emnUnsubscribeUrl($memberId, $type);
        $unsubAll = emnUnsubscribeUrl($memberId, 'alle');
        $prefsUrl = emnSiteUrl() . '/mein-profil.php';

        $text = 'Hallo ' . $name . ",\n\n"
            . $message . "\n\n"
            . 'Ansehen: ' . $url . "\n\n"
            . "--\n"
            . 'Du erhältst diese E-Mail, weil du bei ' . $site . ' E-Mail-Benachrichtigungen für „'
            . $label . '" eingeschaltet hast.' . "\n"
            . 'Einstellungen: ' . $prefsUrl . "\n"
            . 'Nur diese Art abbestellen: ' . $unsub . "\n"
            . 'Alle E-Mail-Benachrichtigungen abbestellen: ' . $unsubAll . "\n";
        $html = '<!DOCTYPE html><html lang="de"><body style="font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#111827;line-height:1.6">'
            . '<p>Hallo ' . emnEsc($name) . ',</p>'
            . '<p>' . emnEsc($message) . '</p>'
            . '<p><a href="' . emnEsc($url) . '" style="display:inline-block;background:#7C3AED;color:#fff;'
            . 'font-weight:700;padding:10px 20px;border-radius:999px;text-decoration:none">Ansehen</a></p>'
            . '<hr style="border:0;border-top:1px solid #e5e7eb">'
            . '<p style="font-size:13px;color:#6b7280">Du erhältst diese E-Mail, weil du bei ' . emnEsc($site)
            . ' E-Mail-Benachrichtigungen für „' . emnEsc($label) . '" eingeschaltet hast.<br>'
            . '<a href="' . emnEsc($prefsUrl) . '">Einstellungen</a> · '
            . '<a href="' . emnEsc($unsub) . '">Nur diese Art abbestellen</a> · '
            . '<a href="' . emnEsc($unsubAll) . '">Alle abbestellen</a></p>'
            . '</body></html>';

        try {
            $stmt = getPDO()->prepare('INSERT IGNORE INTO {plugin_email_queue}
                (member_id, type, dedupe_key, recipient, subject, body_text, body_html, unsubscribe_url)
                VALUES (:m, :t, :d, :r, :s, :bt, :bh, :u)');
            $stmt->execute([
                ':m' => $memberId,
                ':t' => $type,
                ':d' => mb_substr($dedupeKey, 0, 120),
                ':r' => $email,
                ':s' => mb_substr(emnSubjectFor($type), 0, 255),
                ':bt' => $text,
                ':bh' => $html,
                ':u' => $unsubAll,
            ]);
            return $stmt->rowCount() > 0;
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('emnScanNotifications')) {
    /**
     * Neue notifications seit dem Wasserzeichen prüfen und für
     * Mitglieder mit Opt-in Mails einreihen. Beim allerersten Lauf wird
     * nur das Wasserzeichen gesetzt (keine Mails für Altes).
     */
    function emnScanNotifications(): int
    {
        if (!emnEnsureTables()) {
            return 0;
        }
        $enqueued = 0;
        try {
            $pdo = getPDO();
            $watermark = emnSetting('last_notification_id');
            if ($watermark === '') {
                $max = $pdo->query('SELECT COALESCE(MAX(id), 0) FROM {notifications}')->fetchColumn();
                emnSetSetting('last_notification_id', (string) (int) $max);
                return 0;
            }
            $typeMap = [];
            foreach (emnTypes() as $type => $info) {
                foreach ($info['notify'] as $notifyType) {
                    $typeMap[$notifyType] = $type;
                }
            }
            $stmt = $pdo->prepare('SELECT n.id, n.member_id, n.type, n.message, n.link,
                    m.email, m.display_name
                FROM {notifications} n
                JOIN {members} m ON m.id = n.member_id AND m.status = \'active\'
                WHERE n.id > :wm ORDER BY n.id ASC LIMIT 200');
            $stmt->execute([':wm' => (int) $watermark]);
            $rows = $stmt->fetchAll();
            if ($rows === []) {
                return 0;
            }
            $prefsCache = [];
            $lastId = (int) $watermark;
            foreach ($rows as $row) {
                $lastId = max($lastId, (int) $row['id']);
                $type = $typeMap[(string) $row['type']] ?? null;
                if ($type === null) {
                    continue;
                }
                $memberId = (int) $row['member_id'];
                if (!isset($prefsCache[$memberId])) {
                    $prefsCache[$memberId] = emnPrefsOf($memberId);
                }
                if (empty($prefsCache[$memberId][$type])) {
                    continue; // Kein Opt-in → keine Mail (Standard).
                }
                if (emnEnqueue(
                    ['id' => $memberId, 'email' => (string) $row['email'], 'display_name' => (string) $row['display_name']],
                    $type,
                    'notification-' . (int) $row['id'],
                    trim((string) $row['message']) ?: 'Es gibt etwas Neues für dich.',
                    (string) $row['link']
                )) {
                    $enqueued++;
                }
            }
            emnSetSetting('last_notification_id', (string) $lastId);
            if (count($rows) >= 200) {
                emnSetSetting('last_scan', '0'); // Rückstand: gleich weiter prüfen.
            }
        } catch (Throwable $ex) {
        }
        return $enqueued;
    }
}

if (!function_exists('emnScanEventReminders')) {
    /** Event-Erinnerungen: Teilnehmer, Event startet in ≤ 24 h. */
    function emnScanEventReminders(): int
    {
        if (!emnEnsureTables()) {
            return 0;
        }
        $enqueued = 0;
        try {
            $stmt = getPDO()->prepare('SELECT e.id AS event_id, e.title, e.event_date, e.location,
                    m.id AS member_id, m.email, m.display_name
                FROM {events} e
                JOIN {event_registrations} r ON r.event_id = e.id AND r.status = \'registered\'
                JOIN {members} m ON m.id = r.member_id AND m.status = \'active\'
                JOIN {plugin_email_prefs} p ON p.member_id = m.id AND p.type = \'event_reminder\' AND p.enabled = 1
                WHERE e.visible = 1 AND e.event_date > NOW() AND e.event_date <= NOW() + INTERVAL 24 HOUR
                ORDER BY e.event_date ASC LIMIT 200');
            $stmt->execute();
            foreach ($stmt->fetchAll() as $row) {
                $when = date('d.m.Y \u\m H:i \U\h\r', strtotime((string) $row['event_date']) ?: time());
                $message = 'Erinnerung: Das Event „' . (string) $row['title'] . '" startet am ' . $when . '.';
                if (trim((string) $row['location']) !== '') {
                    $message .= ' Ort: ' . trim((string) $row['location']) . '.';
                }
                if (emnEnqueue(
                    ['id' => (int) $row['member_id'], 'email' => (string) $row['email'], 'display_name' => (string) $row['display_name']],
                    'event_reminder',
                    'event-' . (int) $row['event_id'] . '-member-' . (int) $row['member_id'],
                    $message,
                    'events.php'
                )) {
                    $enqueued++;
                }
            }
        } catch (Throwable $ex) {
        }
        return $enqueued;
    }
}

if (!function_exists('emnTransport')) {
    /**
     * Aktiver Versandweg: 'log' (Test-Override), 'smtp', 'mail' oder
     * '' (nicht konfiguriert → Queue wartet, Admin-Hinweis).
     */
    function emnTransport(): string
    {
        if (defined('PLUGIN_EMAIL_LOG_FILE') && (string) PLUGIN_EMAIL_LOG_FILE !== '') {
            return 'log';
        }
        $sender = trim(emnSetting('sender_email'));
        if (filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }
        if (trim(emnSetting('smtp_host')) !== '') {
            return 'smtp';
        }
        if (emnSetting('mail_fallback') === '1') {
            return 'mail';
        }
        return '';
    }
}

if (!function_exists('emnHeaderSafe')) {
    /** CRLF aus Header-Werten entfernen (Header-Injection verhindern). */
    function emnHeaderSafe(string $value): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $value));
    }
}

if (!function_exists('emnBuildMime')) {
    /** MIME-Nachricht (Text + HTML) inkl. Headern bauen. */
    function emnBuildMime(string $to, string $subject, string $text, string $html, string $unsubscribeUrl): array
    {
        $senderName = emnHeaderSafe(trim(emnSetting('sender_name')) ?: emnDefaults()['sender_name']);
        $senderEmail = trim(emnSetting('sender_email'));
        if (filter_var($senderEmail, FILTER_VALIDATE_EMAIL) === false) {
            $senderEmail = 'noreply@localhost';
        }
        $boundary = 'emn-' . bin2hex(random_bytes(12));
        $headers = [
            'From: ' . mb_encode_mimeheader($senderName, 'UTF-8') . ' <' . $senderEmail . '>',
            'To: <' . emnHeaderSafe($to) . '>',
            'Subject: ' . mb_encode_mimeheader(emnHeaderSafe($subject), 'UTF-8'),
            'Date: ' . date('r'),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];
        if ($unsubscribeUrl !== '') {
            $headers[] = 'List-Unsubscribe: <' . emnHeaderSafe($unsubscribeUrl) . '>';
            $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        }
        $body = '--' . $boundary . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode($text) . "\r\n"
            . '--' . $boundary . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode($html) . "\r\n"
            . '--' . $boundary . "--\r\n";
        return ['headers' => $headers, 'body' => $body, 'from' => $senderEmail];
    }
}

if (!function_exists('emnSmtpSend')) {
    /**
     * Eigener SMTP-Client (keine Bibliothek): EHLO, optional STARTTLS
     * oder SSL, AUTH LOGIN, MAIL FROM / RCPT TO / DATA.
     * Gibt [ok, Fehlertext] zurück — nie mit Passwort im Fehlertext.
     */
    function emnSmtpSend(string $to, array $mime): array
    {
        $host = trim(emnSetting('smtp_host'));
        $port = max(1, min(65535, (int) emnSetting('smtp_port')));
        $encryption = emnSetting('smtp_encryption');
        if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            $encryption = 'tls';
        }
        $username = trim(emnSetting('smtp_username'));
        $password = emnSetting('smtp_password');
        if ($host === '' || preg_match('/\s/', $host) === 1) {
            return [false, 'SMTP-Host ist nicht gültig konfiguriert.'];
        }
        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
        if ($fp === false) {
            return [false, 'SMTP-Verbindung zu ' . $host . ':' . $port . ' fehlgeschlagen.'];
        }
        stream_set_timeout($fp, 15);
        $read = static function () use ($fp): string {
            $data = '';
            while (($line = fgets($fp, 1024)) !== false) {
                $data .= $line;
                if (strlen($line) >= 4 && $line[3] === ' ') {
                    break; // Letzte Zeile einer mehrzeiligen Antwort.
                }
            }
            return $data;
        };
        $cmd = static function (string $command) use ($fp, $read): string {
            fwrite($fp, $command . "\r\n");
            return $read();
        };
        $code = static fn(string $response): int => (int) substr($response, 0, 3);
        $fail = static function (string $step) use ($fp): array {
            @fwrite($fp, "QUIT\r\n");
            fclose($fp);
            return [false, 'SMTP-Fehler bei: ' . $step . '. Bitte Zugangsdaten/Port/Verschlüsselung prüfen.'];
        };
        try {
            if ($code($read()) !== 220) {
                return $fail('Begrüßung');
            }
            $ehloHost = substr(strrchr($mime['from'], '@') ?: '@localhost', 1) ?: 'localhost';
            if ($code($cmd('EHLO ' . $ehloHost)) !== 250) {
                return $fail('EHLO');
            }
            if ($encryption === 'tls') {
                if ($code($cmd('STARTTLS')) !== 220) {
                    return $fail('STARTTLS');
                }
                if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    return $fail('TLS-Handshake');
                }
                if ($code($cmd('EHLO ' . $ehloHost)) !== 250) {
                    return $fail('EHLO nach STARTTLS');
                }
            }
            if ($username !== '') {
                if ($code($cmd('AUTH LOGIN')) !== 334) {
                    return $fail('AUTH LOGIN');
                }
                if ($code($cmd(base64_encode($username))) !== 334) {
                    return $fail('Benutzername');
                }
                if ($code($cmd(base64_encode($password))) !== 235) {
                    return $fail('Anmeldung (Benutzername/Passwort)');
                }
            }
            if ($code($cmd('MAIL FROM: <' . $mime['from'] . '>')) !== 250) {
                return $fail('MAIL FROM (Absenderadresse erlaubt?)');
            }
            if ($code($cmd('RCPT TO: <' . $to . '>')) !== 250) {
                return $fail('RCPT TO');
            }
            if ($code($cmd('DATA')) !== 354) {
                return $fail('DATA');
            }
            $message = implode("\r\n", $mime['headers']) . "\r\n\r\n" . $mime['body'];
            $message = preg_replace('/^\./m', '..', $message) ?? $message; // Dot-Stuffing.
            fwrite($fp, $message . "\r\n.\r\n");
            if ($code($read()) !== 250) {
                return $fail('Nachricht übergeben');
            }
            $cmd('QUIT');
            fclose($fp);
            return [true, ''];
        } catch (Throwable $ex) {
            if (is_resource($fp)) {
                fclose($fp);
            }
            return [false, 'SMTP-Fehler: Verbindung abgebrochen.'];
        }
    }
}

if (!function_exists('emnSendMail')) {
    /** Eine Mail über den aktiven Versandweg senden: [ok, Fehlertext]. */
    function emnSendMail(string $to, string $subject, string $text, string $html, string $unsubscribeUrl = ''): array
    {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return [false, 'Empfängeradresse ist ungültig.'];
        }
        $transport = emnTransport();
        if ($transport === 'log') {
            $line = json_encode([
                'to' => $to,
                'subject' => $subject,
                'text' => $text,
                'html' => $html,
                'unsubscribe_url' => $unsubscribeUrl,
                'time' => date('c'),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $ok = @file_put_contents((string) PLUGIN_EMAIL_LOG_FILE, $line . "\n", FILE_APPEND | LOCK_EX);
            return $ok === false
                ? [false, 'Log-Datei (PLUGIN_EMAIL_LOG_FILE) ist nicht beschreibbar.']
                : [true, ''];
        }
        if ($transport === '') {
            return [false, 'Kein Versand konfiguriert (SMTP oder PHP mail() im Plugin Manager einrichten).'];
        }
        $mime = emnBuildMime($to, $subject, $text, $html, $unsubscribeUrl);
        if ($transport === 'smtp') {
            return emnSmtpSend($to, $mime);
        }
        // PHP mail(): Header ohne To/Subject (macht mail() selbst).
        $headers = array_filter($mime['headers'], static fn(string $h): bool =>
            !str_starts_with($h, 'To:') && !str_starts_with($h, 'Subject:'));
        $ok = @mail($to, mb_encode_mimeheader(emnHeaderSafe($subject), 'UTF-8'), $mime['body'],
            implode("\r\n", $headers), '-f' . $mime['from']);
        return $ok ? [true, ''] : [false, 'PHP mail() hat die Nachricht nicht angenommen.'];
    }
}

if (!function_exists('emnProcessQueue')) {
    /**
     * Queue abarbeiten (Rate-Limit pro Stunde beachten).
     * Gibt ['sent'=>n, 'failed'=>n, 'pending'=>n, 'hint'=>Text] zurück.
     */
    function emnProcessQueue(int $batch = 5): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'pending' => 0, 'hint' => ''];
        if (!emnEnsureTables()) {
            $result['hint'] = 'Tabellen konnten nicht angelegt werden.';
            return $result;
        }
        try {
            $pdo = getPDO();
            $result['pending'] = (int) $pdo->query(
                'SELECT COUNT(*) FROM {plugin_email_queue} WHERE status = \'pending\''
            )->fetchColumn();
            if ($result['pending'] === 0) {
                return $result;
            }
            if (emnTransport() === '') {
                $result['hint'] = 'Kein Versand konfiguriert — die Mails bleiben in der Queue. '
                    . 'Bitte Absenderadresse und SMTP (oder PHP mail()) eintragen.';
                return $result;
            }
            $limit = max(1, min(10000, (int) emnSetting('rate_limit')));
            $sentLastHour = (int) $pdo->query(
                'SELECT COUNT(*) FROM {plugin_email_queue} WHERE sent_at >= NOW() - INTERVAL 1 HOUR'
            )->fetchColumn();
            $allowance = $limit - $sentLastHour;
            if ($allowance <= 0) {
                $result['hint'] = 'Rate-Limit erreicht (' . $limit . ' Mails/Stunde) — Rest wartet.';
                return $result;
            }
            $batch = max(1, min($batch, $allowance));
            $stmt = $pdo->prepare('SELECT * FROM {plugin_email_queue} WHERE status = \'pending\' ORDER BY id ASC LIMIT :lim');
            $stmt->bindValue(':lim', $batch, PDO::PARAM_INT);
            $stmt->execute();
            foreach ($stmt->fetchAll() as $row) {
                [$ok, $error] = emnSendMail(
                    (string) $row['recipient'],
                    (string) $row['subject'],
                    (string) $row['body_text'],
                    (string) $row['body_html'],
                    (string) $row['unsubscribe_url']
                );
                if ($ok) {
                    $pdo->prepare('UPDATE {plugin_email_queue} SET status = \'sent\', sent_at = NOW(), last_error = \'\' WHERE id = :id')
                        ->execute([':id' => (int) $row['id']]);
                    $result['sent']++;
                    $result['pending']--;
                } else {
                    $attempts = (int) $row['attempts'] + 1;
                    $pdo->prepare('UPDATE {plugin_email_queue} SET attempts = :a, last_error = :e, status = :s WHERE id = :id')
                        ->execute([
                            ':a' => $attempts,
                            ':e' => mb_substr($error, 0, 500),
                            ':s' => $attempts >= 3 ? 'failed' : 'pending',
                            ':id' => (int) $row['id'],
                        ]);
                    $result['failed']++;
                    if ($attempts >= 3) {
                        $result['pending']--;
                    }
                }
            }
        } catch (Throwable $ex) {
            $result['hint'] = 'Queue konnte nicht abgearbeitet werden.';
        }
        return $result;
    }
}

if (!function_exists('emnRunBackground')) {
    /**
     * Gedrosselter Hintergrund-Lauf bei Seitenaufrufen: neue
     * Benachrichtigungen + Event-Erinnerungen einreihen, Queue senden.
     */
    function emnRunBackground(): void
    {
        try {
            $now = time();
            if ($now - (int) emnSetting('last_scan') >= 60) {
                emnSetSetting('last_scan', (string) $now);
                emnScanNotifications();
                emnScanEventReminders();
            }
            if ($now - (int) emnSetting('last_send') >= 30) {
                emnSetSetting('last_send', (string) $now);
                emnProcessQueue(5);
            }
        } catch (Throwable $ex) {
            // Hintergrund darf die Seite nie brechen.
        }
    }
}

if (!function_exists('emnPrefsCardHtml')) {
    /** Opt-in-Karte für „Mein Profil" / „Benachrichtigungen". */
    function emnPrefsCardHtml(array $member, string $returnPage): string
    {
        $prefs = emnPrefsOf((int) $member['id']);
        $csrf = function_exists('csrf_token') ? csrf_token() : '';
        $saved = ($_GET['email_gespeichert'] ?? '') === '1';
        $html = '<section class="section"><div class="container narrow">'
            . '<details class="card" id="email-benachrichtigungen"' . ($saved ? ' open' : '') . '>'
            . '<summary><strong>✉️ E-Mail-Benachrichtigungen</strong> '
            . '<span class="muted small">(auf Wunsch per E-Mail, standardmäßig aus)</span></summary>'
            . '<p class="muted">Wähle aus, wofür du eine E-Mail an deine hinterlegte Adresse bekommen möchtest. '
            . 'Ohne Häkchen gibt es keine E-Mail — Benachrichtigungen siehst du weiterhin hier auf der Seite.</p>';
        if ($saved) {
            $html .= '<p class="alert">E-Mail-Einstellungen gespeichert.</p>';
        }
        $html .= '<form method="post" action="' . emnEsc(emnBasePath() . $returnPage . '?email=einstellungen') . '" class="form-block">'
            . '<input type="hidden" name="csrf_token" value="' . emnEsc($csrf) . '">'
            . '<input type="hidden" name="emn_return" value="' . emnEsc($returnPage) . '">';
        foreach (emnTypes() as $type => $info) {
            $html .= '<label class="check-line"><input type="checkbox" name="emn_typ[' . emnEsc($type) . ']" value="1"'
                . (!empty($prefs[$type]) ? ' checked' : '') . '> ' . emnEsc($info['label']) . '</label>';
        }
        $html .= '<button class="btn btn-small" type="submit">E-Mail-Einstellungen speichern</button>'
            . '</form></details></div></section>';
        return $html;
    }
}

if (!function_exists('emnInject')) {
    /**
     * Output-Buffer: Opt-in-Karte nur auf mein-profil.php /
     * notifications.php und nur für eingeloggte Mitglieder (serverseitig
     * geprüft), direkt vor dem Footer.
     */
    function emnInject(string $html): string
    {
        try {
            if (!str_contains($html, '</html>') || !str_contains($html, '<body')) {
                return $html; // JSON/AJAX unverändert lassen.
            }
            $script = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '')));
            if (!in_array($script, ['mein-profil.php', 'notifications.php'], true)) {
                return $html;
            }
            if (!function_exists('currentMember')) {
                return $html;
            }
            $member = currentMember();
            if ($member === null) {
                return $html; // Gäste sehen keine Mitglieder-Einstellungen.
            }
            $card = emnPrefsCardHtml($member, $script);
            if (str_contains($html, '<footer')) {
                return preg_replace_callback('/<footer/i', static fn(): string => $card . '<footer', $html, 1) ?? $html;
            }
            return $html;
        } catch (Throwable $ex) {
            return $html;
        }
    }
}

if (!function_exists('emnUnsubscribePage')) {
    /** Abmelde-Seite (ohne Login, nur mit gültigem Token). */
    function emnUnsubscribePage(string $title, string $bodyHtml, int $status = 200): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/html; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex');
        }
        $site = trim(emnSetting('sender_name')) ?: emnDefaults()['sender_name'];
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<meta name="robots" content="noindex">'
            . '<title>' . emnEsc($title) . ' – ' . emnEsc($site) . '</title>'
            . '<style>*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#0F172A;color:#fff;padding:24px}'
            . '.emn-box{max-width:440px;width:100%;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.14);'
            . 'border-radius:20px;padding:32px 28px}h1{font-size:24px;margin:0 0 12px}p{line-height:1.6;color:rgba(255,255,255,.88)}'
            . '.emn-btn{display:block;width:100%;margin:10px 0 0;background:#7C3AED;color:#fff;border:0;cursor:pointer;'
            . 'font-size:16px;font-weight:700;padding:12px 20px;border-radius:999px}'
            . '.emn-btn-ghost{background:rgba(255,255,255,.14)}a{color:#fff}</style></head><body>'
            . '<main class="emn-box"><h1>' . emnEsc($title) . '</h1>' . $bodyHtml
            . '<p><a href="' . emnEsc(emnBasePath()) . '">Zur Startseite</a></p>'
            . '</main></body></html>';
    }
}

if (!function_exists('emnHandleUnsubscribe')) {
    /**
     * Route /?email=abmelden&m=<id>&t=<typ|alle>&token=<hmac>.
     * GET zeigt eine Bestätigungs-Seite (Mail-Scanner können so nichts
     * versehentlich abbestellen), POST führt die Abmeldung aus.
     * Zusätzlich One-Click per List-Unsubscribe-Post (t=alle).
     */
    function emnHandleUnsubscribe(): bool
    {
        $memberId = (int) ($_GET['m'] ?? 0);
        $type = (string) ($_GET['t'] ?? '');
        $token = (string) ($_GET['token'] ?? '');
        $validType = $type === 'alle' || array_key_exists($type, emnTypes());
        $expected = ($memberId > 0 && $validType)
            ? emnUnsubscribeToken($memberId, $type, false)
            : '';
        if ($expected === '' || !hash_equals($expected, $token)) {
            emnUnsubscribePage(
                'Link ungültig',
                '<p>Dieser Abmelde-Link ist ungültig oder abgelaufen. '
                . 'Deine E-Mail-Einstellungen kannst du nach dem Einloggen in „Mein Profil" ändern.</p>',
                400
            );
            return true;
        }
        $label = $type === 'alle' ? 'alle E-Mail-Benachrichtigungen' : '„' . emnTypes()[$type]['label'] . '"';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            // One-Click (RFC 8058): Mail-Programm meldet direkt ab.
            $oneClick = isset($_POST['List-Unsubscribe']);
            $scope = $oneClick ? 'alle' : (string) ($_POST['emn_scope'] ?? '');
            if ($scope === 'alle' && $type !== 'alle') {
                // „Alle" braucht den Alle-Token aus der Mail — hier nur
                // mit eigenem Formular-Token prüfen (zweites Feld).
                $allToken = (string) ($_POST['emn_all_token'] ?? '');
                if (!hash_equals(emnUnsubscribeToken($memberId, 'alle', false), $allToken)) {
                    emnUnsubscribePage('Link ungültig', '<p>Dieser Abmelde-Link ist ungültig.</p>', 400);
                    return true;
                }
            }
            if ($scope === 'alle') {
                foreach (array_keys(emnTypes()) as $t) {
                    emnSetPref($memberId, $t, false);
                }
                $doneLabel = 'alle E-Mail-Benachrichtigungen';
            } elseif ($scope === 'typ' && $type !== 'alle') {
                emnSetPref($memberId, $type, false);
                $doneLabel = $label;
            } else {
                emnUnsubscribePage('Link ungültig', '<p>Dieser Abmelde-Link ist ungültig.</p>', 400);
                return true;
            }
            if ($oneClick) {
                if (!headers_sent()) {
                    header('Content-Type: text/plain; charset=utf-8');
                }
                echo 'Abgemeldet.';
                return true;
            }
            emnUnsubscribePage(
                'Abgemeldet',
                '<p>Du erhältst keine E-Mails mehr für ' . emnEsc($doneLabel) . '. '
                . 'Benachrichtigungen auf der Seite bleiben bestehen. '
                . 'Wieder einschalten kannst du sie jederzeit in „Mein Profil".</p>'
            );
            return true;
        }
        $action = emnBasePath() . '?email=abmelden&m=' . $memberId
            . '&t=' . urlencode($type) . '&token=' . urlencode($token);
        $body = '<p>Möchtest du ' . emnEsc($label) . ' per E-Mail abbestellen? '
            . 'Dafür ist kein Login nötig.</p>'
            . '<form method="post" action="' . emnEsc($action) . '">';
        if ($type !== 'alle') {
            $body .= '<button class="emn-btn" type="submit" name="emn_scope" value="typ">Nur diese Art abbestellen</button>'
                . '<input type="hidden" name="emn_all_token" value="' . emnEsc(emnUnsubscribeToken($memberId, 'alle', false)) . '">'
                . '<button class="emn-btn emn-btn-ghost" type="submit" name="emn_scope" value="alle">Alle E-Mail-Benachrichtigungen abbestellen</button>';
        } else {
            $body .= '<button class="emn-btn" type="submit" name="emn_scope" value="alle">Alle E-Mail-Benachrichtigungen abbestellen</button>';
        }
        $body .= '</form>';
        emnUnsubscribePage('E-Mails abbestellen', $body);
        return true;
    }
}

if (!function_exists('emnHandlePrefsSave')) {
    /** Route ?email=einstellungen (POST, nur eingeloggte Mitglieder). */
    function emnHandlePrefsSave(): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return false;
        }
        $member = function_exists('currentMember') ? currentMember() : null;
        if ($member === null) {
            if (!headers_sent()) {
                header('Location: ' . emnBasePath() . 'login.php');
            }
            return true;
        }
        if (function_exists('csrf_check')) {
            csrf_check();
        }
        $selected = is_array($_POST['emn_typ'] ?? null) ? $_POST['emn_typ'] : [];
        foreach (array_keys(emnTypes()) as $type) {
            emnSetPref((int) $member['id'], $type, isset($selected[$type]));
        }
        $return = (string) ($_POST['emn_return'] ?? 'mein-profil.php');
        if (!in_array($return, ['mein-profil.php', 'notifications.php'], true)) {
            $return = 'mein-profil.php';
        }
        if (!headers_sent()) {
            header('Location: ' . emnBasePath() . $return . '?email_gespeichert=1#email-benachrichtigungen');
        }
        return true;
    }
}

if (!function_exists('emnRenderAdminPage')) {
    /** Einstellungs-Seite (Admin → Plugin Manager → Einstellungen). */
    function emnRenderAdminPage(): void
    {
        emnEnsureTables();
        // Wasserzeichen beim ersten Admin-Besuch setzen (keine Alt-Mails).
        if (emnSetting('last_notification_id') === '') {
            emnScanNotifications();
        }
        $msg = '';
        $err = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (function_exists('csrf_check')) {
                csrf_check();
            }
            if (($_POST['emn_einstellungen'] ?? '') === '1') {
                $senderEmail = trim((string) ($_POST['sender_email'] ?? ''));
                $adminEmail = trim((string) ($_POST['admin_email'] ?? ''));
                $host = trim((string) ($_POST['smtp_host'] ?? ''));
                $port = (int) ($_POST['smtp_port'] ?? 587);
                $encryption = (string) ($_POST['smtp_encryption'] ?? 'tls');
                if ($senderEmail !== '' && filter_var($senderEmail, FILTER_VALIDATE_EMAIL) === false) {
                    $err = 'Die Absenderadresse ist keine gültige E-Mail-Adresse.';
                } elseif ($adminEmail !== '' && filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
                    $err = 'Die Admin-E-Mail ist keine gültige E-Mail-Adresse.';
                } elseif ($host !== '' && preg_match('/^[A-Za-z0-9.\-]+$/', $host) !== 1) {
                    $err = 'Der SMTP-Host ist ungültig (nur Hostname, z. B. mail.beispiel.de).';
                } elseif ($port < 1 || $port > 65535) {
                    $err = 'Der SMTP-Port ist ungültig (1–65535).';
                }
                if ($err === '') {
                    $values = [
                        'sender_name' => mb_substr(trim((string) ($_POST['sender_name'] ?? '')), 0, 80),
                        'sender_email' => $senderEmail,
                        'admin_email' => $adminEmail,
                        'smtp_host' => $host,
                        'smtp_port' => (string) $port,
                        'smtp_encryption' => in_array($encryption, ['tls', 'ssl', 'none'], true) ? $encryption : 'tls',
                        'smtp_username' => mb_substr(trim((string) ($_POST['smtp_username'] ?? '')), 0, 120),
                        'mail_fallback' => isset($_POST['mail_fallback']) ? '1' : '0',
                        'rate_limit' => (string) max(1, min(10000, (int) ($_POST['rate_limit'] ?? 50))),
                    ];
                    foreach ($values as $key => $value) {
                        emnSetSetting($key, $value);
                    }
                    // Passwort: leer lassen = behalten, nie anzeigen.
                    $password = (string) ($_POST['smtp_password'] ?? '');
                    if ($password !== '') {
                        emnSetSetting('smtp_password', $password);
                    }
                    if (function_exists('auditLog')) {
                        auditLog('plugin_einstellungen', 'Plugin „E-Mail-Benachrichtigungen": Einstellungen gespeichert.');
                    }
                    $msg = 'Einstellungen gespeichert.';
                }
            } elseif (($_POST['emn_testmail'] ?? '') === '1') {
                $to = trim(emnSetting('admin_email'));
                if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
                    $err = 'Bitte zuerst eine gültige Admin-E-Mail eintragen und speichern — dorthin geht die Testmail.';
                } else {
                    [$ok, $error] = emnSendMail(
                        $to,
                        'Testmail von ' . (trim(emnSetting('sender_name')) ?: emnDefaults()['sender_name']),
                        "Hallo,\n\ndas ist eine Testmail des Plugins „E-Mail-Benachrichtigungen\".\n"
                        . "Wenn du sie liest, funktioniert der Versand.\n",
                        '<p>Hallo,</p><p>das ist eine Testmail des Plugins „E-Mail-Benachrichtigungen". '
                        . 'Wenn du sie liest, funktioniert der Versand.</p>'
                    );
                    if (function_exists('auditLog')) {
                        auditLog('plugin_einstellungen', 'Plugin „E-Mail-Benachrichtigungen": Testmail ' . ($ok ? 'gesendet.' : 'fehlgeschlagen.'));
                    }
                    if ($ok) {
                        $msg = 'Testmail an ' . $to . ' gesendet.';
                    } else {
                        $err = 'Testmail fehlgeschlagen: ' . $error;
                    }
                }
            } elseif (($_POST['emn_queue'] ?? '') === '1') {
                emnScanNotifications();
                emnScanEventReminders();
                $r = emnProcessQueue(25);
                if (function_exists('auditLog')) {
                    auditLog('plugin_einstellungen', 'Plugin „E-Mail-Benachrichtigungen": Queue manuell gesendet ('
                        . $r['sent'] . ' gesendet, ' . $r['failed'] . ' fehlgeschlagen).');
                }
                $msg = 'Queue abgearbeitet: ' . $r['sent'] . ' gesendet, ' . $r['failed']
                    . ' fehlgeschlagen, ' . $r['pending'] . ' warten noch.';
                if ($r['hint'] !== '') {
                    $err = $r['hint'];
                }
            }
        }

        $check = static fn(string $key): string => emnSetting($key) === '1' ? ' checked' : '';
        $sel = static fn(string $value): string => emnSetting('smtp_encryption') === $value ? ' selected' : '';
        $csrf = function_exists('csrf_token') ? csrf_token() : '';
        $transport = emnTransport();
        $counts = ['pending' => 0, 'sent' => 0, 'failed' => 0];
        $optIns = 0;
        try {
            $pdo = getPDO();
            foreach ($pdo->query('SELECT status, COUNT(*) AS c FROM {plugin_email_queue} GROUP BY status')->fetchAll() as $row) {
                $counts[(string) $row['status']] = (int) $row['c'];
            }
            $optIns = (int) $pdo->query(
                'SELECT COUNT(DISTINCT member_id) FROM {plugin_email_prefs} WHERE enabled = 1'
            )->fetchColumn();
        } catch (Throwable $ex) {
        }
        $passwordSet = emnSetting('smtp_password') !== '';

        admin_page_start('Plugin: E-Mail-Benachrichtigungen', 'plugins', [
            'subtitle' => 'Mitglieder bekommen auf Wunsch (Opt-in) E-Mails zu Nachrichten, Freundschaftsanfragen, Events, Wall und Forum.',
        ]);
        if ($msg !== '') {
            echo '<p class="alert">' . emnEsc($msg) . '</p>';
        }
        if ($err !== '') {
            echo '<p class="alert alert-error">' . emnEsc($err) . '</p>';
        }
        ?>
<div class="card">
  <h2>Status</h2>
  <?php if ($transport === 'log'): ?>
  <p class="alert">🧪 Test-Modus: PLUGIN_EMAIL_LOG_FILE ist gesetzt — Mails werden in eine Datei geschrieben statt versendet.</p>
  <?php elseif ($transport === 'smtp'): ?>
  <p>Versandweg: <strong>SMTP</strong> (<?php echo emnEsc(emnSetting('smtp_host')); ?>:<?php echo emnEsc(emnSetting('smtp_port')); ?>)</p>
  <?php elseif ($transport === 'mail'): ?>
  <p>Versandweg: <strong>PHP mail()</strong> (Fallback). SMTP ist zuverlässiger und landet seltener im Spam.</p>
  <?php else: ?>
  <p class="alert alert-error">⚠️ Kein Versand konfiguriert: Bitte Absenderadresse eintragen und SMTP-Zugangsdaten hinterlegen (oder PHP mail() als Fallback einschalten). Bis dahin bleiben E-Mails in der Queue — Mitglieder bekommen keine Fehler, aber auch keine Mails.</p>
  <?php endif; ?>
  <p>Mitglieder mit Opt-in: <strong><?php echo $optIns; ?></strong> ·
  Queue: <strong><?php echo $counts['pending']; ?></strong> wartend,
  <?php echo $counts['sent']; ?> gesendet, <?php echo $counts['failed']; ?> fehlgeschlagen.</p>
  <form method="post" action="" class="inline-form">
    <input type="hidden" name="csrf_token" value="<?php echo emnEsc($csrf); ?>">
    <input type="hidden" name="emn_queue" value="1">
    <button class="btn btn-small" type="submit">Queue jetzt senden</button>
  </form>
  <form method="post" action="" class="inline-form">
    <input type="hidden" name="csrf_token" value="<?php echo emnEsc($csrf); ?>">
    <input type="hidden" name="emn_testmail" value="1">
    <button class="btn btn-small btn-ghost" type="submit">Testmail an Admin-E-Mail senden</button>
  </form>
</div>
<form method="post" action="" class="form-block">
  <input type="hidden" name="csrf_token" value="<?php echo emnEsc($csrf); ?>">
  <input type="hidden" name="emn_einstellungen" value="1">
  <div class="card">
    <h2>Absender</h2>
    <label>Absendername <input type="text" name="sender_name" maxlength="80" value="<?php echo emnEsc(emnSetting('sender_name')); ?>"></label>
    <label>Absenderadresse <span class="muted small">(z. B. noreply@deine-domain.de — muss zum SMTP-Konto passen)</span>
      <input type="email" name="sender_email" maxlength="255" value="<?php echo emnEsc(emnSetting('sender_email')); ?>"></label>
    <label>Admin-E-Mail <span class="muted small">(für die Testmail)</span>
      <input type="email" name="admin_email" maxlength="255" value="<?php echo emnEsc(emnSetting('admin_email')); ?>"></label>
  </div>
  <div class="card">
    <h2>SMTP</h2>
    <label>SMTP-Host <span class="muted small">(leer = kein SMTP, z. B. mail.deine-domain.de)</span>
      <input type="text" name="smtp_host" maxlength="255" value="<?php echo emnEsc(emnSetting('smtp_host')); ?>"></label>
    <label>SMTP-Port <span class="muted small">(587 = STARTTLS, 465 = SSL, 25 = unverschlüsselt)</span>
      <input type="number" name="smtp_port" min="1" max="65535" value="<?php echo emnEsc(emnSetting('smtp_port')); ?>"></label>
    <label>Verschlüsselung
      <select name="smtp_encryption">
        <option value="tls"<?php echo $sel('tls'); ?>>STARTTLS (Port 587, empfohlen)</option>
        <option value="ssl"<?php echo $sel('ssl'); ?>>SSL (Port 465)</option>
        <option value="none"<?php echo $sel('none'); ?>>Keine (Port 25, nicht empfohlen)</option>
      </select></label>
    <label>SMTP-Benutzername <input type="text" name="smtp_username" maxlength="120" autocomplete="off" value="<?php echo emnEsc(emnSetting('smtp_username')); ?>"></label>
    <label>SMTP-Passwort
      <span class="muted small">Status: <?php echo $passwordSet ? '✅ gesetzt' : '❌ nicht gesetzt'; ?> — leer lassen = behalten. Das Passwort wird nie angezeigt.</span>
      <input type="password" name="smtp_password" autocomplete="new-password" placeholder="Neu setzen …"></label>
    <label><input type="checkbox" name="mail_fallback" value="1"<?php echo $check('mail_fallback'); ?>> PHP mail() als Fallback <span class="muted small">(nur wenn kein SMTP-Host eingetragen ist; oft im Spam)</span></label>
    <label>Rate-Limit: max. Mails pro Stunde
      <input type="number" name="rate_limit" min="1" max="10000" value="<?php echo emnEsc(emnSetting('rate_limit')); ?>"></label>
  </div>
  <button class="btn" type="submit">Einstellungen speichern</button>
</form>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
        <?php
        admin_page_end();
    }
}

// --- Einstieg -------------------------------------------------------------
// Admin-Kontext: admin/plugin.php bindet diese Datei ein zweites Mal ein
// ($pluginSlug ist dann gesetzt) → Einstellungs-Seite anzeigen.
$emnScript = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$emnIsAdminPluginPage = str_ends_with($emnScript, '/admin/plugin.php')
    && (($GLOBALS['pluginSlug'] ?? '') === emnSlug())
    && function_exists('admin_page_start');
if ($emnIsAdminPluginPage) {
    if (empty($GLOBALS['emn_admin_rendered'])) {
        $GLOBALS['emn_admin_rendered'] = true;
        emnRenderAdminPage();
    }
    return;
}

if (PHP_SAPI !== 'cli'
    && !str_contains($emnScript, '/admin/')
    && !str_contains($emnScript, '/install/')) {
    // Routen: Abmelde-Link (ohne Login) + Opt-in-Formular (mit Login).
    $emnRoute = (string) ($_GET['email'] ?? '');
    if ($emnRoute === 'abmelden' && emnHandleUnsubscribe()) {
        exit;
    }
    if ($emnRoute === 'einstellungen' && emnHandlePrefsSave()) {
        exit;
    }
    // Opt-in-Karte per Output-Buffer (nur mein-profil/notifications,
    // nur eingeloggt) + gedrosselter Hintergrund-Lauf am Request-Ende.
    if (empty($GLOBALS['emn_buffer_started'])) {
        $GLOBALS['emn_buffer_started'] = true;
        ob_start('emnInject');
        register_shutdown_function(static function (): void {
            // Antwort zuerst an den Browser schicken, dann arbeiten.
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            emnRunBackground();
        });
    }
}
