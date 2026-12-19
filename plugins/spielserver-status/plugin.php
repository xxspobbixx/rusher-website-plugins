<?php
// Spielserver-Status (Plugin, v1.1.0) — zeigt auf der Startseite, ob ein
// Spielserver online ist. Zwei Typen:
//  - Minecraft: Server List Ping direkt per PHP-Socket (Handshake +
//    Status-Request, kein externer Dienst, kein Query-Port nötig) mit
//    Spielerzahl, Spielernamen (Sample), Version und MOTD.
//  - Generischer TCP-Ping: Verbindungsaufbau zum Port, online/offline
//    plus Antwortzeit in ms (für andere Spiele/Dienste).
// Das Ergebnis wird für die eingestellte Cache-Zeit in den Einstellungen
// zwischengespeichert, damit die Startseite nie auf einen toten Server
// wartet (Socket-Timeout max. 1,5 s, Fehler = Offline-Anzeige, nie fatal).
// Einstellungen: Admin → Plugin Manager → „Spielserver-Status" →
// Einstellungen. Standardmäßig deaktiviert (Plugin erst aktivieren).
//
// Technik: Output-Buffer-Injektion wie beim Plugin
// „Ankündigungs-Banner & Laufschrift" (Widget nach <main>, nur auf der
// Startseite index.php, nie im Admin-/Install-Bereich). JSON-/AJAX-
// Antworten enthalten kein </html> und bleiben unverändert. Die
// Einstellungs-Seite läuft über admin/plugin.php?plugin=spielserver-status
// (dort wird diese Datei ein zweites Mal eingebunden — alle Funktionen
// sind deshalb gegen Doppel-Definition abgesichert).
declare(strict_types=1);

if (!function_exists('ssSlug')) {
    function ssSlug(): string
    {
        return 'spielserver-status';
    }
}

if (!function_exists('ssDefaults')) {
    /** Standard-Einstellungen (werden genutzt, solange nichts gespeichert ist). */
    function ssDefaults(): array
    {
        return [
            'server_name' => 'Unser Spielserver',
            'host' => '',
            'port' => '25565',
            'type' => 'minecraft',
            'widget_on' => '1',
            'cache_minutes' => '2',
            'guests' => '1',
        ];
    }
}

if (!function_exists('ssSetting')) {
    function ssSetting(string $key): string
    {
        $defaults = ssDefaults();
        $default = $defaults[$key] ?? '';
        if (function_exists('pluginSetting')) {
            return pluginSetting(ssSlug(), $key, $default);
        }
        if (function_exists('setting')) {
            return setting('plugin_' . ssSlug() . '_' . $key, $default);
        }
        return $default;
    }
}

if (!function_exists('ssSetSetting')) {
    function ssSetSetting(string $key, string $value): void
    {
        if (function_exists('pluginSetSetting')) {
            pluginSetSetting(ssSlug(), $key, $value);
        } elseif (function_exists('setSetting')) {
            setSetting('plugin_' . ssSlug() . '_' . $key, $value);
        }
    }
}

if (!function_exists('ssEsc')) {
    function ssEsc(string $value): string
    {
        return function_exists('e')
            ? e($value)
            : htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('ssIsLoggedIn')) {
    /** Mitglied oder Panel-Admin eingeloggt? (Gäste = false.) */
    function ssIsLoggedIn(): bool
    {
        try {
            if (function_exists('isMemberLoggedIn') && isMemberLoggedIn()) {
                return true;
            }
            if (function_exists('isPanelAdmin') && isPanelAdmin()) {
                return true;
            }
        } catch (Throwable $ex) {
        }
        return false;
    }
}

if (!function_exists('ssIsPanelAdmin')) {
    function ssIsPanelAdmin(): bool
    {
        try {
            return function_exists('isPanelAdmin') && isPanelAdmin();
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('ssValidHost')) {
    /**
     * Host prüfen: Hostname, IPv4 oder IPv6 (ohne Schema/Pfad/Port).
     * Gibt den bereinigten Host zurück oder '' wenn ungültig.
     */
    function ssValidHost(string $host): string
    {
        $host = trim($host);
        // IPv6 in eckigen Klammern erlauben, Klammern entfernen.
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        if ($host === '' || mb_strlen($host) > 253) {
            return '';
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }
        // Hostname: Labels aus a-z0-9-, Punkte dazwischen, kein - am Rand.
        if (preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/i', $host) === 1) {
            return $host;
        }
        return '';
    }
}

if (!function_exists('ssConfig')) {
    /** Geprüfte Konfiguration aus den Einstellungen. */
    function ssConfig(): array
    {
        $type = ssSetting('type') === 'tcp' ? 'tcp' : 'minecraft';
        $port = (int) ssSetting('port');
        if ($port < 1 || $port > 65535) {
            $port = $type === 'minecraft' ? 25565 : 0;
        }
        return [
            'name' => mb_substr(trim(ssSetting('server_name')), 0, 80),
            'host' => ssValidHost(ssSetting('host')),
            'port' => $port,
            'type' => $type,
            'cache_minutes' => max(1, min(60, (int) ssSetting('cache_minutes'))),
        ];
    }
}

// ---------------------------------------------------------------------
// Minecraft Server List Ping (Protokoll ab 1.7, VarInt-Framing)
// ---------------------------------------------------------------------

if (!function_exists('ssMcVarInt')) {
    /** VarInt kodieren (Minecraft-Protokoll). */
    function ssMcVarInt(int $value): string
    {
        $out = '';
        $v = $value & 0xFFFFFFFF;
        do {
            $byte = $v & 0x7F;
            $v >>= 7;
            if ($v !== 0) {
                $byte |= 0x80;
            }
            $out .= chr($byte);
        } while ($v !== 0);
        return $out;
    }
}

if (!function_exists('ssMcReadVarInt')) {
    /**
     * VarInt aus dem Socket lesen. null bei Fehler/Timeout/zu lang.
     * @param resource $sock
     */
    function ssMcReadVarInt($sock): ?int
    {
        $result = 0;
        $shift = 0;
        for ($i = 0; $i < 5; $i++) {
            $byte = @fread($sock, 1);
            if ($byte === false || $byte === '') {
                return null;
            }
            $b = ord($byte);
            $result |= ($b & 0x7F) << $shift;
            if (($b & 0x80) === 0) {
                return $result;
            }
            $shift += 7;
        }
        return null;
    }
}

if (!function_exists('ssMcStripCodes')) {
    /** Minecraft-Farbcodes (§x, auch §#RRGGBB) und Steuerzeichen entfernen. */
    function ssMcStripCodes(string $text): string
    {
        $text = preg_replace('/§#[0-9a-fA-F]{6}/u', '', $text) ?? $text;
        $text = preg_replace('/§[0-9a-fk-orA-FK-OR]/u', '', $text) ?? $text;
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        return trim($text);
    }
}

if (!function_exists('ssMcMotdText')) {
    /** MOTD aus dem Status-JSON (String oder Chat-Komponente) als Klartext. */
    function ssMcMotdText($description): string
    {
        if (is_string($description)) {
            return ssMcStripCodes($description);
        }
        if (is_array($description)) {
            $text = '';
            if (isset($description['text']) && is_string($description['text'])) {
                $text .= $description['text'];
            }
            if (isset($description['extra']) && is_array($description['extra'])) {
                foreach ($description['extra'] as $part) {
                    $text .= ssMcMotdText($part);
                }
            }
            return ssMcStripCodes($text);
        }
        return '';
    }
}

if (!function_exists('ssMinecraftPing')) {
    /**
     * Minecraft-Status abfragen. Rückgabe immer ein Array:
     * ['online'=>bool, 'players_online'=>?int, 'players_max'=>?int,
     *  'players'=>string[], 'version'=>string, 'motd'=>string,
     *  'latency_ms'=>?int, 'error'=>string]
     */
    function ssMinecraftPing(string $host, int $port, float $timeout = 1.5): array
    {
        $fail = static fn(string $error): array => [
            'online' => false, 'players_online' => null, 'players_max' => null,
            'players' => [], 'version' => '', 'motd' => '',
            'latency_ms' => null, 'error' => $error,
        ];
        $start = microtime(true);
        $target = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? 'tcp://[' . $host . ']:' . $port
            : 'tcp://' . $host . ':' . $port;
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client($target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);
        if ($sock === false) {
            return $fail('connect');
        }
        try {
            stream_set_timeout($sock, 1, 500000); // 1,5 s Lese-Timeout
            // Handshake (Paket 0x00, Protokoll 47 = 1.8, Next-State 1 = Status)
            // + Status-Request (Paket 0x00 ohne Daten), beides in einem Rutsch.
            $handshake = ssMcVarInt(0) . ssMcVarInt(47)
                . ssMcVarInt(strlen($host)) . $host
                . pack('n', $port) . ssMcVarInt(1);
            $packet = ssMcVarInt(strlen($handshake)) . $handshake
                . ssMcVarInt(1) . ssMcVarInt(0);
            if (@fwrite($sock, $packet) === false) {
                return $fail('write');
            }
            $length = ssMcReadVarInt($sock);
            if ($length === null || $length < 1 || $length > 1048576) {
                return $fail('read');
            }
            $packetId = ssMcReadVarInt($sock);
            if ($packetId !== 0) {
                return $fail('packet');
            }
            $jsonLength = ssMcReadVarInt($sock);
            if ($jsonLength === null || $jsonLength < 2 || $jsonLength > 1048576) {
                return $fail('read');
            }
            $json = '';
            while (strlen($json) < $jsonLength) {
                $chunk = @fread($sock, min(8192, $jsonLength - strlen($json)));
                if ($chunk === false || $chunk === '') {
                    return $fail('read');
                }
                $json .= $chunk;
            }
            $data = json_decode($json, true);
            if (!is_array($data)) {
                return $fail('json');
            }
            $players = [];
            $sample = $data['players']['sample'] ?? null;
            if (is_array($sample)) {
                foreach ($sample as $entry) {
                    $name = is_array($entry) ? (string) ($entry['name'] ?? '') : '';
                    $name = ssMcStripCodes($name);
                    if ($name !== '' && count($players) < 50) {
                        $players[] = mb_substr($name, 0, 40);
                    }
                }
            }
            return [
                'online' => true,
                'players_online' => isset($data['players']['online']) ? max(0, (int) $data['players']['online']) : null,
                'players_max' => isset($data['players']['max']) ? max(0, (int) $data['players']['max']) : null,
                'players' => $players,
                'version' => mb_substr(ssMcStripCodes((string) ($data['version']['name'] ?? '')), 0, 60),
                'motd' => mb_substr(ssMcMotdText($data['description'] ?? ''), 0, 200),
                'latency_ms' => (int) round((microtime(true) - $start) * 1000),
                'error' => '',
            ];
        } catch (Throwable $ex) {
            return $fail('exception');
        } finally {
            @fclose($sock);
        }
    }
}

if (!function_exists('ssTcpPing')) {
    /** Generischer TCP-Check: online/offline + Verbindungszeit in ms. */
    function ssTcpPing(string $host, int $port, float $timeout = 1.5): array
    {
        $start = microtime(true);
        $target = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? 'tcp://[' . $host . ']:' . $port
            : 'tcp://' . $host . ':' . $port;
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client($target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);
        if ($sock === false) {
            return [
                'online' => false, 'players_online' => null, 'players_max' => null,
                'players' => [], 'version' => '', 'motd' => '',
                'latency_ms' => null, 'error' => 'connect',
            ];
        }
        @fclose($sock);
        return [
            'online' => true, 'players_online' => null, 'players_max' => null,
            'players' => [], 'version' => '', 'motd' => '',
            'latency_ms' => (int) round((microtime(true) - $start) * 1000),
            'error' => '',
        ];
    }
}

// ---------------------------------------------------------------------
// Cache (in den Site-Settings, Prefix plugin_spielserver-status_)
// ---------------------------------------------------------------------

if (!function_exists('ssStatus')) {
    /**
     * Server-Status mit Cache. $force = Cache ignorieren (Admin-Vorschau).
     * Rückgabe wie ssMinecraftPing()/ssTcpPing() plus 'checked_at' (Unix-Zeit)
     * und 'configured' (false = kein Host eingetragen).
     */
    function ssStatus(bool $force = false): array
    {
        $cfg = ssConfig();
        $base = [
            'online' => false, 'players_online' => null, 'players_max' => null,
            'players' => [], 'version' => '', 'motd' => '',
            'latency_ms' => null, 'error' => '', 'checked_at' => 0,
            'configured' => $cfg['host'] !== '' && $cfg['port'] > 0,
            'type' => $cfg['type'],
        ];
        if (!$base['configured']) {
            return $base;
        }
        $cacheKey = hash('sha256', $cfg['type'] . '|' . $cfg['host'] . '|' . $cfg['port']);
        if (!$force) {
            $cached = json_decode(ssSetting('cache_json'), true);
            if (is_array($cached)
                && ($cached['_key'] ?? '') === $cacheKey
                && (int) ($cached['checked_at'] ?? 0) > 0
                && (time() - (int) $cached['checked_at']) < $cfg['cache_minutes'] * 60) {
                unset($cached['_key']);
                return array_merge($base, $cached);
            }
        }
        $result = $cfg['type'] === 'minecraft'
            ? ssMinecraftPing($cfg['host'], $cfg['port'])
            : ssTcpPing($cfg['host'], $cfg['port']);
        $result['checked_at'] = time();
        $result['configured'] = true;
        $result['type'] = $cfg['type'];
        try {
            $store = $result;
            $store['_key'] = $cacheKey;
            ssSetSetting('cache_json', (string) json_encode($store, JSON_UNESCAPED_UNICODE));
        } catch (Throwable $ex) {
            // Cache ist nur eine Optimierung — Fehler ignorieren.
        }
        return $result;
    }
}

// ---------------------------------------------------------------------
// Widget (Startseite)
// ---------------------------------------------------------------------

if (!function_exists('ssCss')) {
    function ssCss(): string
    {
        return <<<'CSS'
<style>
.ss-widget{margin:16px auto;max-width:1100px;width:calc(100% - 32px);box-sizing:border-box;border-radius:16px;padding:18px 20px;background:var(--card-bg,#fff);color:inherit;border:1px solid rgba(127,127,127,.25);box-shadow:0 4px 24px rgba(15,23,42,.10);overflow-wrap:anywhere}
.ss-widget-head{display:flex;flex-wrap:wrap;align-items:center;gap:10px}
.ss-widget-title{font-size:19px;font-weight:800;margin:0}
.ss-badge{display:inline-block;padding:3px 12px;border-radius:999px;font-size:13px;font-weight:700;color:#fff;background:#6B7280}
.ss-badge-online{background:#16A34A}
.ss-badge-offline{background:#DC2626}
.ss-widget-meta{margin:8px 0 0;font-size:15px;line-height:1.55}
.ss-widget-players{margin:10px 0 0;padding:0;list-style:none;display:flex;flex-wrap:wrap;gap:6px}
.ss-widget-players li{background:rgba(127,127,127,.16);border-radius:999px;padding:3px 12px;font-size:14px}
.ss-widget-addr{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:14px;background:rgba(127,127,127,.16);border-radius:8px;padding:2px 8px;overflow-wrap:anywhere}
@media (max-width:600px){.ss-widget{padding:16px}.ss-widget-title{font-size:17px}}
</style>
CSS;
    }
}

if (!function_exists('ssWidgetHtml')) {
    /**
     * Widget-HTML ('' = aus / für Gäste versteckt). $forcePreview zeigt das
     * Widget auch in der Admin-Vorschau (dort ohne Gäste-Prüfung).
     * Spielernamen sind Mitglieder-Details: Ist „für Gäste sichtbar" aus,
     * wird das ganze Widget serverseitig weggelassen (nicht im HTML).
     */
    function ssWidgetHtml(bool $forcePreview = false): string
    {
        if (ssSetting('widget_on') !== '1') {
            return '';
        }
        if (!$forcePreview && ssSetting('guests') !== '1' && !ssIsLoggedIn()) {
            return '';
        }
        $cfg = ssConfig();
        $name = $cfg['name'] !== '' ? $cfg['name'] : 'Spielserver';
        $status = ssStatus($forcePreview);
        if (!$status['configured'] && !$forcePreview && !ssIsPanelAdmin()) {
            return ''; // Einrichtungs-Hinweis nur für Admins, nie für Gäste/Mitglieder.
        }
        $online = !empty($status['online']);

        $html = '<section class="ss-widget" aria-label="Spielserver-Status">';
        $html .= '<div class="ss-widget-head"><span aria-hidden="true">🎮</span>'
            . '<h2 class="ss-widget-title">' . ssEsc($name) . '</h2>';
        if (!$status['configured']) {
            $html .= '<span class="ss-badge">Nicht eingerichtet</span></div>';
            $html .= '<p class="ss-widget-meta">Es ist noch kein Server eingetragen. '
                . 'Admin → Plugin Manager → „Spielserver-Status" → Einstellungen: Host und Port eintragen.</p>';
            return $html . '</section>';
        }
        $html .= $online
            ? '<span class="ss-badge ss-badge-online">● Online</span></div>'
            : '<span class="ss-badge ss-badge-offline">● Offline</span></div>';

        $address = $cfg['host'] . ':' . $cfg['port'];
        if ($online) {
            $parts = [];
            if ($status['players_online'] !== null) {
                $parts[] = '👥 ' . (int) $status['players_online']
                    . ($status['players_max'] !== null ? ' / ' . (int) $status['players_max'] : '')
                    . ' Spieler online';
            }
            if ((string) $status['version'] !== '') {
                $parts[] = 'Version: ' . ssEsc((string) $status['version']);
            }
            if ($status['latency_ms'] !== null) {
                $parts[] = 'Antwortzeit: ' . (int) $status['latency_ms'] . ' ms';
            }
            $parts[] = 'Adresse: <span class="ss-widget-addr">' . ssEsc($address) . '</span>';
            $html .= '<p class="ss-widget-meta">' . implode(' · ', $parts) . '</p>';
            if ((string) $status['motd'] !== '') {
                $html .= '<p class="ss-widget-meta">' . nl2br(ssEsc((string) $status['motd'])) . '</p>';
            }
            if (is_array($status['players']) && $status['players'] !== []) {
                $html .= '<ul class="ss-widget-players" aria-label="Spieler online">';
                foreach ($status['players'] as $player) {
                    $html .= '<li>' . ssEsc((string) $player) . '</li>';
                }
                $html .= '</ul>';
            }
        } else {
            $html .= '<p class="ss-widget-meta">Der Server ist gerade nicht erreichbar. '
                . 'Adresse: <span class="ss-widget-addr">' . ssEsc($address) . '</span></p>';
        }
        return $html . '</section>';
    }
}

if (!function_exists('ssInject')) {
    /** Output-Buffer: Widget auf der Startseite nach <main> einfügen. */
    function ssInject(string $html): string
    {
        try {
            if (!str_contains($html, '</html>') || !str_contains($html, '<body')) {
                return $html;
            }
            $widget = ssWidgetHtml();
            if ($widget === '') {
                return $html;
            }
            $insert = ssCss() . $widget;
            if (preg_match('/<main[^>]*>/i', $html) === 1) {
                return preg_replace('/<main[^>]*>/i', '$0' . $insert, $html, 1) ?? $html;
            }
            if (str_contains($html, '</header>')) {
                return preg_replace('/<\/header>/i', '</header>' . $insert, $html, 1) ?? $html;
            }
            return preg_replace('/<body[^>]*>/i', '$0' . $insert, $html, 1) ?? $html;
        } catch (Throwable $ex) {
            return $html;
        }
    }
}

// ---------------------------------------------------------------------
// Einstellungs-Seite (Plugin Manager)
// ---------------------------------------------------------------------

if (!function_exists('ssRenderAdminPage')) {
    function ssRenderAdminPage(): void
    {
        $msg = '';
        $err = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ss_einstellungen'] ?? '') === '1') {
            if (function_exists('csrf_check')) {
                csrf_check();
            }
            $hostRaw = trim((string) ($_POST['host'] ?? ''));
            $host = ssValidHost($hostRaw);
            if ($hostRaw !== '' && $host === '') {
                $err = 'Der Host ist ungültig — bitte nur einen Hostnamen oder eine IP eintragen, ohne http:// und ohne Port (z. B. mc.example.de oder 203.0.113.10). Er wurde nicht gespeichert.';
            }
            $portRaw = trim((string) ($_POST['port'] ?? ''));
            $port = (int) $portRaw;
            if ($portRaw !== '' && ($port < 1 || $port > 65535)) {
                $err = trim($err . ' Der Port ist ungültig — erlaubt ist 1 bis 65535 (Minecraft-Standard: 25565).');
                $port = 25565;
            }
            $values = [
                'server_name' => mb_substr(trim((string) ($_POST['server_name'] ?? '')), 0, 80),
                'host' => $host,
                'port' => (string) ($port > 0 ? $port : 25565),
                'type' => ((string) ($_POST['type'] ?? '')) === 'tcp' ? 'tcp' : 'minecraft',
                'widget_on' => isset($_POST['widget_on']) ? '1' : '0',
                'cache_minutes' => (string) max(1, min(60, (int) ($_POST['cache_minutes'] ?? 2))),
                'guests' => isset($_POST['guests']) ? '1' : '0',
                'cache_json' => '', // Cache leeren, damit neue Werte sofort gelten.
            ];
            foreach ($values as $key => $value) {
                ssSetSetting($key, $value);
            }
            if (function_exists('auditLog')) {
                auditLog('plugin_einstellungen', 'Plugin „Spielserver-Status": Einstellungen gespeichert.');
            }
            $msg = 'Einstellungen gespeichert.';
        }

        $check = static fn(string $key): string => ssSetting($key) === '1' ? ' checked' : '';
        $sel = static fn(string $key, string $value): string => ssSetting($key) === $value ? ' selected' : '';
        $csrf = function_exists('csrf_token') ? csrf_token() : '';

        admin_page_start('Plugin: Spielserver-Status', 'plugins', [
            'subtitle' => 'Status eines Spielservers auf der Startseite — Minecraft per Server List Ping oder generischer TCP-Ping.',
        ]);
        if ($msg !== '') {
            echo '<p class="alert">' . ssEsc($msg) . '</p>';
        }
        if ($err !== '') {
            echo '<p class="alert alert-error">' . ssEsc($err) . '</p>';
        }
        ?>
<div class="card">
  <h2>Hinweise</h2>
  <p><strong>Minecraft:</strong> Es wird der normale Server-Port benutzt (Standard 25565) — der Query-Port (<code>enable-query</code>) ist <strong>nicht</strong> nötig. Spielerzahl, Version und MOTD kommen direkt vom Server; Spielernamen zeigt Minecraft nur, wenn der Server sie im Status mitliefert (Sample-Liste).</p>
  <p><strong>Generischer TCP-Ping:</strong> Für andere Spiele/Dienste — es wird nur geprüft, ob der Port antwortet (online/offline + Antwortzeit).</p>
  <p>Das Ergebnis wird zwischengespeichert (Cache), damit die Startseite nie auf einen toten Server wartet.</p>
</div>
<form method="post" action="" class="form-block">
  <input type="hidden" name="csrf_token" value="<?php echo ssEsc($csrf); ?>">
  <input type="hidden" name="ss_einstellungen" value="1">
  <div class="card">
    <h2>Einstellungen</h2>
    <label>Servername <input type="text" name="server_name" maxlength="80" value="<?php echo ssEsc(ssSetting('server_name')); ?>"></label>
    <label>Host <span class="muted small">(Hostname oder IP, ohne http:// und ohne Port, z. B. mc.example.de)</span>
      <input type="text" name="host" value="<?php echo ssEsc(ssSetting('host')); ?>" placeholder="mc.example.de"></label>
    <label>Port <span class="muted small">(Minecraft-Standard: 25565)</span>
      <input type="number" name="port" min="1" max="65535" value="<?php echo ssEsc(ssSetting('port')); ?>"></label>
    <label>Typ
      <select name="type">
        <option value="minecraft"<?php echo $sel('type', 'minecraft'); ?>>Minecraft (Spieler, Version, MOTD)</option>
        <option value="tcp"<?php echo $sel('type', 'tcp'); ?>>Generischer TCP-Ping (nur online/offline)</option>
      </select></label>
    <label><input type="checkbox" name="widget_on" value="1"<?php echo $check('widget_on'); ?>> Widget auf der Startseite anzeigen</label>
    <label>Cache (Minuten) <span class="muted small">(so lange wird der Status zwischengespeichert, 1–60)</span>
      <input type="number" name="cache_minutes" min="1" max="60" value="<?php echo ssEsc(ssSetting('cache_minutes')); ?>"></label>
    <label><input type="checkbox" name="guests" value="1"<?php echo $check('guests'); ?>> Auch für Gäste sichtbar <span class="muted small">(aus = nur für eingeloggte Mitglieder, auch nicht im HTML)</span></label>
  </div>
  <button class="btn" type="submit">Einstellungen speichern</button>
</form>
<div class="card">
  <h2>Vorschau <span class="muted small">(frisch geprüft, ohne Cache)</span></h2>
  <?php echo ssCss(); ?>
  <?php
    $preview = ssWidgetHtml(true);
    echo $preview !== '' ? $preview : '<p class="muted">Widget ist ausgeschaltet.</p>';
  ?>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
        <?php
        admin_page_end();
    }
}

// --- Einstieg -------------------------------------------------------------
// Admin-Kontext: admin/plugin.php bindet diese Datei ein zweites Mal ein
// ($pluginSlug ist dann gesetzt) → Einstellungs-Seite anzeigen.
$ssScript = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$ssIsAdminPluginPage = str_ends_with($ssScript, '/admin/plugin.php')
    && (($GLOBALS['pluginSlug'] ?? '') === ssSlug())
    && function_exists('admin_page_start');
if ($ssIsAdminPluginPage) {
    if (empty($GLOBALS['ss_admin_rendered'])) {
        $GLOBALS['ss_admin_rendered'] = true;
        ssRenderAdminPage();
    }
    return;
}

// Frontend: Output-Buffer nur auf der Startseite registrieren (nicht im
// Admin-/Install-Bereich, nicht auf der CLI). AJAX-/JSON-Antworten
// enthalten kein </html> und werden vom Callback unverändert gelassen.
if (PHP_SAPI !== 'cli'
    && basename($ssScript) === 'index.php'
    && !str_contains($ssScript, '/admin/')
    && !str_contains($ssScript, '/install/')
    && empty($GLOBALS['ss_buffer_started'])) {
    $GLOBALS['ss_buffer_started'] = true;
    ob_start('ssInject');
}
