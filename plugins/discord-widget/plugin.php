<?php
// Discord-Server-Widget (Plugin, v1.1.0) — zeigt auf der Startseite das
// offizielle Discord-Server-Widget: Online-Anzahl, online Mitglieder
// (Avatar, Name, Status-Punkt) und „Discord beitreten"-Button.
// Datenquelle: https://discord.com/api/guilds/<Server-ID>/widget.json
// (serverseitig geholt und für die eingestellte Cache-Zeit in den
// Einstellungen zwischengespeichert, damit die Startseite nie auf
// Discord wartet). Ist das Widget in Discord nicht aktiviert (403/404)
// oder keine Server-ID eingetragen, fällt das Plugin auf die öffentliche
// Einladungs-API zurück (GET /invites/<Code>?with_counts=true): Server-
// name, Mitglieder- und Online-Anzahl plus Beitreten-Button funktionieren
// dann auch ohne Widget-Aktivierung, nur die Liste der Online-Mitglieder
// mit Avataren gibt es nur über das aktivierte Widget. Dafür muss der
// Einladungs-Link in den Einstellungen eingetragen sein. Einrichtungs-
// und Fehlerhinweise sehen nur Panel-Admins, Gäste nie.
// Einstellungen: Admin → Plugin Manager → „Discord-Server-Widget" →
// Einstellungen. Standardmäßig deaktiviert (Plugin erst aktivieren).
//
// Für lokale Tests darf die API-Basis per Konstante in der config.php
// umgebogen werden (DISCORD_WIDGET_API_BASE, wie UPDATE_GITHUB_API_BASE
// beim Update-Manager) — im Produktivbetrieb NICHT setzen.
//
// Technik: Output-Buffer-Injektion wie beim Plugin
// „Ankündigungs-Banner & Laufschrift" (Widget nach <main>, nur auf der
// Startseite index.php, nie im Admin-/Install-Bereich). JSON-/AJAX-
// Antworten enthalten kein </html> und bleiben unverändert. Die
// Einstellungs-Seite läuft über admin/plugin.php?plugin=discord-widget
// (dort wird diese Datei ein zweites Mal eingebunden — alle Funktionen
// sind deshalb gegen Doppel-Definition abgesichert).
declare(strict_types=1);

if (!function_exists('dwSlug')) {
    function dwSlug(): string
    {
        return 'discord-widget';
    }
}

if (!function_exists('dwDefaults')) {
    /** Standard-Einstellungen (werden genutzt, solange nichts gespeichert ist). */
    function dwDefaults(): array
    {
        return [
            'guild_id' => '',
            'invite_url' => '',
            'widget_on' => '1',
            'cache_minutes' => '5',
            'guests' => '1',
        ];
    }
}

if (!function_exists('dwSetting')) {
    function dwSetting(string $key): string
    {
        $defaults = dwDefaults();
        $default = $defaults[$key] ?? '';
        if (function_exists('pluginSetting')) {
            return pluginSetting(dwSlug(), $key, $default);
        }
        if (function_exists('setting')) {
            return setting('plugin_' . dwSlug() . '_' . $key, $default);
        }
        return $default;
    }
}

if (!function_exists('dwSetSetting')) {
    function dwSetSetting(string $key, string $value): void
    {
        if (function_exists('pluginSetSetting')) {
            pluginSetSetting(dwSlug(), $key, $value);
        } elseif (function_exists('setSetting')) {
            setSetting('plugin_' . dwSlug() . '_' . $key, $value);
        }
    }
}

if (!function_exists('dwEsc')) {
    function dwEsc(string $value): string
    {
        return function_exists('e')
            ? e($value)
            : htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('dwIsLoggedIn')) {
    /** Mitglied oder Panel-Admin eingeloggt? (Gäste = false.) */
    function dwIsLoggedIn(): bool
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

if (!function_exists('dwValidGuildId')) {
    /** Discord-Server-ID (Snowflake): nur Ziffern, 17–20 Stellen. */
    function dwValidGuildId(string $id): string
    {
        $id = trim($id);
        return preg_match('/^\d{17,20}$/', $id) === 1 ? $id : '';
    }
}

if (!function_exists('dwValidInviteUrl')) {
    /**
     * Einladungs-Link prüfen: nur https-Links auf discord.gg,
     * discord.com/invite/… oder discordapp.com/invite/… (kein
     * javascript:, kein fremder Host). '' = ungültig/leer.
     */
    function dwValidInviteUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || mb_strlen($url) > 200) {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return '';
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        if ($host === 'discord.gg' && preg_match('#^/[A-Za-z0-9-]{2,32}$#', $path) === 1) {
            return $url;
        }
        if (($host === 'discord.com' || $host === 'discordapp.com')
            && preg_match('#^/invite/[A-Za-z0-9-]{2,32}$#', $path) === 1) {
            return $url;
        }
        return '';
    }
}

if (!function_exists('dwValidAvatarUrl')) {
    /** Avatar-URL aus dem Widget-JSON: nur https von Discords CDN. */
    function dwValidAvatarUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || mb_strlen($url) > 500) {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return '';
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== 'cdn.discordapp.com' && $host !== 'images-ext-1.discordapp.net'
            && $host !== 'images-ext-2.discordapp.net') {
            return '';
        }
        return $url;
    }
}

if (!function_exists('dwApiBase')) {
    /** API-Basis (Test-Override nur per Konstante in config.php). */
    function dwApiBase(): string
    {
        return defined('DISCORD_WIDGET_API_BASE')
            ? rtrim((string) DISCORD_WIDGET_API_BASE, '/')
            : 'https://discord.com/api';
    }
}

if (!function_exists('dwFetchWidget')) {
    /**
     * Widget-JSON von Discord holen.
     * Rückgabe: ['ok'=>bool, 'http'=>int, 'data'=>?array, 'error'=>string]
     * error: '' | 'disabled' (403/404) | 'unreachable' | 'invalid'
     */
    function dwFetchJson(string $url): array
    {
        $body = null;
        $http = 0;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 4,
                    CURLOPT_CONNECTTIMEOUT => 2,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_HTTPHEADER => ['Accept: application/json'],
                    CURLOPT_USERAGENT => 'Rusher-Website Discord-Widget',
                ]);
                $result = curl_exec($ch);
                $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                // Kein curl_close(): seit PHP 8.0 wirkungslos, seit 8.5 deprecated.
                $body = is_string($result) ? $result : null;
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 4,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                    'header' => "Accept: application/json\r\nUser-Agent: Rusher-Website Discord-Widget\r\n",
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $result = @file_get_contents($url, false, $context);
            $body = is_string($result) ? $result : null;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m) === 1) {
                    $http = (int) $m[1];
                }
            }
        }
        if ($http === 403 || $http === 404) {
            return ['ok' => false, 'http' => $http, 'data' => null, 'error' => 'disabled'];
        }
        if ($body === null || $http < 200 || $http >= 300) {
            return ['ok' => false, 'http' => $http, 'data' => null, 'error' => 'unreachable'];
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return ['ok' => false, 'http' => $http, 'data' => null, 'error' => 'invalid'];
        }
        return ['ok' => true, 'http' => $http, 'data' => $data, 'error' => ''];
    }
}

if (!function_exists('dwFetchWidget')) {
    function dwFetchWidget(string $guildId): array
    {
        return dwFetchJson(dwApiBase() . '/guilds/' . rawurlencode($guildId) . '/widget.json');
    }
}

if (!function_exists('dwInviteCode')) {
    /** Einladungs-Code aus dem gespeicherten Link ('' = keiner). */
    function dwInviteCode(): string
    {
        $url = dwValidInviteUrl(dwSetting('invite_url'));
        if ($url === '') {
            return '';
        }
        $path = (string) (parse_url($url)['path'] ?? '');
        $code = basename($path);
        return preg_match('/^[A-Za-z0-9-]{2,32}$/', $code) === 1 ? $code : '';
    }
}

if (!function_exists('dwFetchInvite')) {
    /** Öffentliche Einladungs-API: braucht kein aktiviertes Widget. */
    function dwFetchInvite(string $code): array
    {
        return dwFetchJson(dwApiBase() . '/invites/' . rawurlencode($code) . '?with_counts=true');
    }
}

if (!function_exists('dwIsPanelAdmin')) {
    function dwIsPanelAdmin(): bool
    {
        try {
            return function_exists('isPanelAdmin') && isPanelAdmin();
        } catch (Throwable $ex) {
            return false;
        }
    }
}

// ---------------------------------------------------------------------
// Cache (in den Site-Settings, Prefix plugin_discord-widget_)
// ---------------------------------------------------------------------

if (!function_exists('dwWidgetData')) {
    /**
     * Widget-Daten mit Cache (auch Fehler werden gecacht, damit die
     * Startseite nicht bei jedem Aufruf Discord anfragt).
     * $force = Cache ignorieren (Admin-Vorschau).
     * Rückgabe: ['configured'=>bool, 'ok'=>bool, 'error'=>string,
     *   'name'=>string, 'presence_count'=>?int, 'members'=>array,
     *   'instant_invite'=>string, 'checked_at'=>int]
     * members: [['username'=>…, 'avatar_url'=>…, 'status'=>…, 'game'=>…], …]
     */
    function dwWidgetData(bool $force = false): array
    {
        $guildId = dwValidGuildId(dwSetting('guild_id'));
        $inviteCode = dwInviteCode();
        $base = [
            'configured' => $guildId !== '' || $inviteCode !== '',
            'ok' => false, 'error' => '', 'name' => '',
            'presence_count' => null, 'member_count' => null, 'members' => [],
            'instant_invite' => '', 'checked_at' => 0, 'source' => '',
        ];
        if (!$base['configured']) {
            return $base;
        }
        $cacheMinutes = max(1, min(60, (int) dwSetting('cache_minutes')));
        $cacheKey = hash('sha256', $guildId . '|' . $inviteCode . '|' . dwApiBase());
        if (!$force) {
            $cached = json_decode(dwSetting('cache_json'), true);
            if (is_array($cached)
                && ($cached['_key'] ?? '') === $cacheKey
                && (int) ($cached['checked_at'] ?? 0) > 0
                && (time() - (int) $cached['checked_at']) < $cacheMinutes * 60) {
                unset($cached['_key']);
                return array_merge($base, $cached);
            }
        }
        $fetch = $guildId !== ''
            ? dwFetchWidget($guildId)
            : ['ok' => false, 'http' => 0, 'data' => null, 'error' => 'disabled'];
        $result = $base;
        $result['checked_at'] = time();
        if ((!$fetch['ok'] || !is_array($fetch['data'])) && $inviteCode !== '') {
            // Fallback ohne Widget-Aktivierung über die Einladungs-API.
            $inviteFetch = dwFetchInvite($inviteCode);
            if ($inviteFetch['ok'] && is_array($inviteFetch['data'])) {
                $data = $inviteFetch['data'];
                $guild = is_array($data['guild'] ?? null) ? $data['guild'] : [];
                $result['ok'] = true;
                $result['source'] = 'invite';
                $result['name'] = mb_substr(trim((string) ($guild['name'] ?? '')), 0, 100);
                $result['presence_count'] = isset($data['approximate_presence_count'])
                    ? max(0, (int) $data['approximate_presence_count']) : null;
                $result['member_count'] = isset($data['approximate_member_count'])
                    ? max(0, (int) $data['approximate_member_count']) : null;
                $result['instant_invite'] = dwValidInviteUrl(dwSetting('invite_url'));
                $fetch = ['ok' => true, 'http' => 200, 'data' => null, 'error' => ''];
            }
        }
        if (!$fetch['ok']) {
            $result['error'] = (string) $fetch['error'];
        } elseif (is_array($fetch['data'])) {
            $data = $fetch['data'];
            $result['ok'] = true;
            $result['source'] = 'widget';
            $result['name'] = mb_substr(trim((string) ($data['name'] ?? '')), 0, 100);
            $result['presence_count'] = isset($data['presence_count'])
                ? max(0, (int) $data['presence_count']) : null;
            $result['instant_invite'] = dwValidInviteUrl((string) ($data['instant_invite'] ?? ''));
            $members = [];
            if (isset($data['members']) && is_array($data['members'])) {
                foreach ($data['members'] as $member) {
                    if (!is_array($member)) {
                        continue;
                    }
                    $username = mb_substr(trim((string) ($member['username'] ?? '')), 0, 60);
                    if ($username === '') {
                        continue;
                    }
                    $status = (string) ($member['status'] ?? 'online');
                    if (!in_array($status, ['online', 'idle', 'dnd'], true)) {
                        $status = 'online';
                    }
                    $game = '';
                    if (isset($member['game']) && is_array($member['game'])) {
                        $game = mb_substr(trim((string) ($member['game']['name'] ?? '')), 0, 60);
                    }
                    $members[] = [
                        'username' => $username,
                        'avatar_url' => dwValidAvatarUrl((string) ($member['avatar_url'] ?? '')),
                        'status' => $status,
                        'game' => $game,
                    ];
                    if (count($members) >= 100) {
                        break;
                    }
                }
            }
            $result['members'] = $members;
            if ($result['presence_count'] === null) {
                $result['presence_count'] = count($members);
            }
        }
        try {
            $store = $result;
            $store['_key'] = $cacheKey;
            dwSetSetting('cache_json', (string) json_encode($store, JSON_UNESCAPED_UNICODE));
        } catch (Throwable $ex) {
            // Cache ist nur eine Optimierung — Fehler ignorieren.
        }
        return $result;
    }
}

// ---------------------------------------------------------------------
// Widget (Startseite)
// ---------------------------------------------------------------------

if (!function_exists('dwCss')) {
    function dwCss(): string
    {
        return <<<'CSS'
<style>
.dw-widget{margin:16px auto;max-width:1100px;width:calc(100% - 32px);box-sizing:border-box;border-radius:16px;padding:18px 20px;background:var(--card-bg,#fff);color:inherit;border:1px solid rgba(127,127,127,.25);box-shadow:0 4px 24px rgba(15,23,42,.10);overflow-wrap:anywhere}
.dw-widget-head{display:flex;flex-wrap:wrap;align-items:center;gap:10px}
.dw-widget-title{font-size:19px;font-weight:800;margin:0}
.dw-badge{display:inline-block;padding:3px 12px;border-radius:999px;font-size:13px;font-weight:700;color:#fff;background:#5865F2}
.dw-widget-meta{margin:8px 0 0;font-size:15px;line-height:1.55}
.dw-members{margin:12px 0 0;padding:0;list-style:none;display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:8px}
.dw-member{display:flex;align-items:center;gap:9px;background:rgba(127,127,127,.12);border-radius:12px;padding:7px 10px;min-width:0}
.dw-avatar{position:relative;flex:0 0 auto;width:34px;height:34px}
.dw-avatar img{width:34px;height:34px;border-radius:50%;display:block;object-fit:cover}
.dw-avatar-fallback{width:34px;height:34px;border-radius:50%;background:#5865F2;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:800}
.dw-dot{position:absolute;right:-1px;bottom:-1px;width:11px;height:11px;border-radius:50%;border:2px solid rgba(127,127,127,.35);background:#23A55A}
.dw-dot-idle{background:#F0B232}
.dw-dot-dnd{background:#F23F43}
.dw-member-name{font-weight:700;font-size:14px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.dw-member-game{font-size:12px;opacity:.75;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.dw-join{display:inline-block;margin-top:14px;background:#5865F2;color:#fff;font-weight:700;padding:10px 20px;border-radius:999px;text-decoration:none}
.dw-join:hover{text-decoration:underline}
@media (max-width:600px){.dw-widget{padding:16px}.dw-widget-title{font-size:17px}.dw-members{grid-template-columns:1fr 1fr}}
@media (max-width:380px){.dw-members{grid-template-columns:1fr}}
</style>
CSS;
    }
}

if (!function_exists('dwWidgetHtml')) {
    /**
     * Widget-HTML ('' = aus / für Gäste versteckt). $forcePreview zeigt das
     * Widget auch in der Admin-Vorschau (dort ohne Gäste-Prüfung, frisch
     * geholt). Ist „für Gäste sichtbar" aus, wird das ganze Widget
     * serverseitig weggelassen (Mitglieder-Details nicht im Gast-HTML).
     */
    function dwWidgetHtml(bool $forcePreview = false): string
    {
        if (dwSetting('widget_on') !== '1') {
            return '';
        }
        if (!$forcePreview && dwSetting('guests') !== '1' && !dwIsLoggedIn()) {
            return '';
        }
        $data = dwWidgetData($forcePreview);
        if (!$data['ok'] && !$forcePreview && !dwIsPanelAdmin()) {
            return ''; // Einrichtungs-/Fehlerhinweise nur für Admins.
        }
        $invite = dwValidInviteUrl(dwSetting('invite_url'));
        if ($invite === '' && $data['instant_invite'] !== '') {
            $invite = (string) $data['instant_invite'];
        }

        $html = '<section class="dw-widget" aria-label="Discord-Server">';
        $title = $data['name'] !== '' ? (string) $data['name'] : 'Discord';
        $html .= '<div class="dw-widget-head"><span aria-hidden="true">💬</span>'
            . '<h2 class="dw-widget-title">' . dwEsc($title) . '</h2>';
        if ($data['ok'] && $data['presence_count'] !== null) {
            $html .= '<span class="dw-badge">' . (int) $data['presence_count'] . ' online</span>';
        }
        $html .= '</div>';

        if (!$data['configured']) {
            $html .= '<p class="dw-widget-meta">Es ist noch keine Discord-Server-ID und kein Einladungs-Link eingetragen. '
                . 'Admin → Plugin Manager → „Discord-Server-Widget" → Einstellungen: Server-ID oder Einladungs-Link '
                . 'eintragen (mit Einladungs-Link geht es auch ohne aktiviertes Widget).</p>';
        } elseif (!$data['ok']) {
            if ($data['error'] === 'disabled') {
                $html .= '<p class="dw-widget-meta">Das Discord-Widget ist für diesen Server nicht aktiviert '
                    . 'oder die Server-ID stimmt nicht, und über den Einladungs-Link kamen auch keine Daten. '
                    . 'Bitte in Discord das Widget aktivieren (Servereinstellungen → Widget → '
                    . '„Server-Widget aktivieren", nur am PC/Web) oder einen gültigen Einladungs-Link '
                    . 'in den Plugin-Einstellungen eintragen.</p>';
            } else {
                $html .= '<p class="dw-widget-meta">Discord ist gerade nicht erreichbar — '
                    . 'bitte später noch einmal versuchen. Falls es dauerhaft so bleibt: '
                    . 'Widget in den Discord-Servereinstellungen aktivieren (Servereinstellungen → Widget) '
                    . 'und prüfen, ob der Webserver discord.com erreichen kann.</p>';
            }
        } else {
            $members = is_array($data['members']) ? $data['members'] : [];
            if ($members === [] && ($data['source'] ?? '') === 'invite') {
                $parts = [];
                if (($data['member_count'] ?? null) !== null) {
                    $parts[] = (int) $data['member_count'] . ' Mitglieder';
                }
                if (($data['presence_count'] ?? null) !== null) {
                    $parts[] = (int) $data['presence_count'] . ' online';
                }
                $html .= '<p class="dw-widget-meta">'
                    . ($parts !== [] ? dwEsc(implode(' · ', $parts)) . ' — ' : '')
                    . 'komm auf unseren Discord-Server!</p>';
            } elseif ($members === []) {
                $html .= '<p class="dw-widget-meta">Gerade ist niemand online — sei der Erste auf dem Server!</p>';
            } else {
                $statusLabels = ['online' => 'online', 'idle' => 'abwesend', 'dnd' => 'bitte nicht stören'];
                $shown = array_slice($members, 0, 24);
                $html .= '<ul class="dw-members" aria-label="Mitglieder online">';
                foreach ($shown as $member) {
                    $username = (string) ($member['username'] ?? '');
                    $status = (string) ($member['status'] ?? 'online');
                    $html .= '<li class="dw-member"><span class="dw-avatar">';
                    if ((string) ($member['avatar_url'] ?? '') !== '') {
                        $html .= '<img src="' . dwEsc((string) $member['avatar_url']) . '" alt="" width="34" height="34" loading="lazy" referrerpolicy="no-referrer">';
                    } else {
                        $initial = mb_strtoupper(mb_substr($username, 0, 1));
                        $html .= '<span class="dw-avatar-fallback" aria-hidden="true">' . dwEsc($initial) . '</span>';
                    }
                    $html .= '<span class="dw-dot dw-dot-' . dwEsc($status) . '" title="'
                        . dwEsc($statusLabels[$status] ?? 'online') . '"></span></span>';
                    $html .= '<span style="min-width:0"><span class="dw-member-name">' . dwEsc($username) . '</span>';
                    if ((string) ($member['game'] ?? '') !== '') {
                        $html .= '<br><span class="dw-member-game">🎮 ' . dwEsc((string) $member['game']) . '</span>';
                    }
                    $html .= '</span></li>';
                }
                $html .= '</ul>';
                $rest = count($members) - count($shown);
                if ($rest > 0) {
                    $html .= '<p class="dw-widget-meta">… und ' . $rest . ' weitere online.</p>';
                }
            }
        }
        if ($invite !== '') {
            $html .= '<a class="dw-join" href="' . dwEsc($invite) . '" target="_blank" rel="noopener">Discord beitreten</a>';
        }
        return $html . '</section>';
    }
}

if (!function_exists('dwInject')) {
    /** Output-Buffer: Widget auf der Startseite nach <main> einfügen. */
    function dwInject(string $html): string
    {
        try {
            if (!str_contains($html, '</html>') || !str_contains($html, '<body')) {
                return $html;
            }
            $widget = dwWidgetHtml();
            if ($widget === '') {
                return $html;
            }
            $insert = dwCss() . $widget;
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

if (!function_exists('dwRenderAdminPage')) {
    function dwRenderAdminPage(): void
    {
        $msg = '';
        $err = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['dw_einstellungen'] ?? '') === '1') {
            if (function_exists('csrf_check')) {
                csrf_check();
            }
            $guildRaw = trim((string) ($_POST['guild_id'] ?? ''));
            $guildId = dwValidGuildId($guildRaw);
            if ($guildRaw !== '' && $guildId === '') {
                $err = 'Die Server-ID ist ungültig — sie besteht nur aus Ziffern (17–20 Stellen). In Discord: Servereinstellungen → Widget, dort steht die Server-ID. Sie wurde nicht gespeichert.';
            }
            $inviteRaw = trim((string) ($_POST['invite_url'] ?? ''));
            $invite = dwValidInviteUrl($inviteRaw);
            if ($inviteRaw !== '' && $invite === '') {
                $err = trim($err . ' Der Einladungs-Link ist ungültig — erlaubt sind nur https://discord.gg/… oder https://discord.com/invite/… Er wurde nicht gespeichert.');
            }
            $values = [
                'guild_id' => $guildId,
                'invite_url' => $invite,
                'widget_on' => isset($_POST['widget_on']) ? '1' : '0',
                'cache_minutes' => (string) max(1, min(60, (int) ($_POST['cache_minutes'] ?? 5))),
                'guests' => isset($_POST['guests']) ? '1' : '0',
                'cache_json' => '', // Cache leeren, damit neue Werte sofort gelten.
            ];
            foreach ($values as $key => $value) {
                dwSetSetting($key, $value);
            }
            if (function_exists('auditLog')) {
                auditLog('plugin_einstellungen', 'Plugin „Discord-Server-Widget": Einstellungen gespeichert.');
            }
            $msg = 'Einstellungen gespeichert.';
        }

        $check = static fn(string $key): string => dwSetting($key) === '1' ? ' checked' : '';
        $csrf = function_exists('csrf_token') ? csrf_token() : '';

        admin_page_start('Plugin: Discord-Server-Widget', 'plugins', [
            'subtitle' => 'Discord-Server-Widget auf der Startseite — Online-Mitglieder und Beitreten-Button.',
        ]);
        if ($msg !== '') {
            echo '<p class="alert">' . dwEsc($msg) . '</p>';
        }
        if ($err !== '') {
            echo '<p class="alert alert-error">' . dwEsc($err) . '</p>';
        }
        ?>
<div class="card">
  <h2>Widget aktivieren — oder Einladungs-Link nutzen</h2>
  <p>Für die Liste der Online-Mitglieder mit Avataren muss das Widget in Discord aktiviert sein: <strong>Servereinstellungen → Widget → „Server-Widget aktivieren"</strong> (nur am PC oder in der Weboberfläche, nicht in der Handy-App). Dort steht auch die Server-ID.</p>
  <p>Geht das Aktivieren nicht, reicht der <strong>Einladungs-Link</strong> unten: Dann zeigt das Plugin Servername, Mitglieder- und Online-Anzahl und den Beitreten-Button über die öffentliche Einladungs-API, ganz ohne Widget-Aktivierung. Einrichtungs- und Fehlerhinweise sehen nur Admins, Gäste nie.</p>
  <p>Außerdem muss der Webserver <code>discord.com</code> erreichen können (ausgehende HTTPS-Verbindung). Die Daten werden zwischengespeichert (Cache), damit die Startseite nie auf Discord wartet.</p>
</div>
<form method="post" action="" class="form-block">
  <input type="hidden" name="csrf_token" value="<?php echo dwEsc($csrf); ?>">
  <input type="hidden" name="dw_einstellungen" value="1">
  <div class="card">
    <h2>Einstellungen</h2>
    <label>Discord-Server-ID <span class="muted small">(nur Ziffern, aus Servereinstellungen → Widget)</span>
      <input type="text" name="guild_id" inputmode="numeric" value="<?php echo dwEsc(dwSetting('guild_id')); ?>" placeholder="123456789012345678"></label>
    <label>Einladungs-Link <span class="muted small">(https://discord.gg/… — damit funktioniert das Plugin auch ohne aktiviertes Widget; leer = Einladung aus dem Widget benutzen, falls vorhanden)</span>
      <input type="text" name="invite_url" value="<?php echo dwEsc(dwSetting('invite_url')); ?>" placeholder="https://discord.gg/…"></label>
    <label><input type="checkbox" name="widget_on" value="1"<?php echo $check('widget_on'); ?>> Widget auf der Startseite anzeigen</label>
    <label>Cache (Minuten) <span class="muted small">(so lange werden die Discord-Daten zwischengespeichert, 1–60)</span>
      <input type="number" name="cache_minutes" min="1" max="60" value="<?php echo dwEsc(dwSetting('cache_minutes')); ?>"></label>
    <label><input type="checkbox" name="guests" value="1"<?php echo $check('guests'); ?>> Auch für Gäste sichtbar <span class="muted small">(aus = nur für eingeloggte Mitglieder, auch nicht im HTML)</span></label>
  </div>
  <button class="btn" type="submit">Einstellungen speichern</button>
</form>
<div class="card">
  <h2>Vorschau <span class="muted small">(frisch von Discord geholt, ohne Cache)</span></h2>
  <?php echo dwCss(); ?>
  <?php
    $preview = dwWidgetHtml(true);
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
$dwScript = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$dwIsAdminPluginPage = str_ends_with($dwScript, '/admin/plugin.php')
    && (($GLOBALS['pluginSlug'] ?? '') === dwSlug())
    && function_exists('admin_page_start');
if ($dwIsAdminPluginPage) {
    if (empty($GLOBALS['dw_admin_rendered'])) {
        $GLOBALS['dw_admin_rendered'] = true;
        dwRenderAdminPage();
    }
    return;
}

// Frontend: Output-Buffer nur auf der Startseite registrieren (nicht im
// Admin-/Install-Bereich, nicht auf der CLI). AJAX-/JSON-Antworten
// enthalten kein </html> und werden vom Callback unverändert gelassen.
if (PHP_SAPI !== 'cli'
    && basename($dwScript) === 'index.php'
    && !str_contains($dwScript, '/admin/')
    && !str_contains($dwScript, '/install/')
    && empty($GLOBALS['dw_buffer_started'])) {
    $GLOBALS['dw_buffer_started'] = true;
    ob_start('dwInject');
}
