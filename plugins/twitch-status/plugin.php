<?php
// Twitch-Status (v7.3) — zeigt den Live-Status des Twitch-Kanals
// (🔴 LIVE / Offline) auf Startseite und streams.php. Ohne Client-ID
// (und Client-Secret für das App-Token) nur Hinweis, kein Fehler.
// Nutzt die Twitch Helix-API (Client-Credentials-Flow), Timeout 5 s.
declare(strict_types=1);

/** Twitch-App-Token holen (Client-Credentials), null bei Fehler. */
function twitchStatusToken(): ?string
{
    $cid = pluginSetting('twitch-status', 'client_id');
    $secret = pluginSetting('twitch-status', 'client_secret');
    if ($cid === '' || $secret === '' || !function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init('https://id.twitch.tv/oauth2/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['client_id' => $cid, 'client_secret' => $secret, 'grant_type' => 'client_credentials']),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    $body = curl_exec($ch);
    curl_close($ch);
    if ($body === false) {
        return null;
    }
    $data = json_decode((string) $body, true);
    return is_string($data['access_token'] ?? null) ? (string) $data['access_token'] : null;
}

/** Ist der Kanal live? true/false, null = nicht eingerichtet/nicht prüfbar. */
function twitchStatusLive(): ?bool
{
    if (!isPluginActive('twitch-status')) {
        return null;
    }
    $channel = pluginSetting('twitch-status', 'channel', 'Rusher2510_');
    $token = twitchStatusToken();
    if ($token === null) {
        return null;
    }
    $cid = pluginSetting('twitch-status', 'client_id');
    $ch = curl_init('https://api.twitch.tv/helix/streams?user_login=' . urlencode($channel));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_HTTPHEADER => ['Client-Id: ' . $cid, 'Authorization: Bearer ' . $token],
    ]);
    $body = curl_exec($ch);
    curl_close($ch);
    if ($body === false) {
        return null;
    }
    $data = json_decode((string) $body, true);
    if (!is_array($data) || !isset($data['data'])) {
        return null;
    }
    return count($data['data']) > 0;
}

/** Badge-HTML für Startseite/streams.php ('' wenn nicht eingerichtet). */
function twitchStatusBadge(): string
{
    if (!isPluginActive('twitch-status')) {
        return '';
    }
    $channel = pluginSetting('twitch-status', 'channel', 'Rusher2510_');
    if (!pluginSettingSet('twitch-status', 'client_id')) {
        return '<p class="muted small">Twitch Live-Status nicht eingerichtet (Client-ID fehlt — im Plugin „Twitch-Status" eintragen). Kanal: <a href="https://www.twitch.tv/' . e($channel) . '" target="_blank" rel="noopener">twitch.tv/' . e($channel) . '</a></p>';
    }
    $live = twitchStatusLive();
    if ($live === true) {
        return '<p><a class="btn" href="https://www.twitch.tv/' . e($channel) . '" target="_blank" rel="noopener">🔴 LIVE auf Twitch — jetzt zuschauen</a></p>';
    }
    if ($live === false) {
        return '<p class="muted small">⚫ Gerade offline auf Twitch (<a href="https://www.twitch.tv/' . e($channel) . '" target="_blank" rel="noopener">twitch.tv/' . e($channel) . '</a>).</p>';
    }
    return '<p class="muted small">Twitch-Status gerade nicht prüfbar — <a href="https://www.twitch.tv/' . e($channel) . '" target="_blank" rel="noopener">twitch.tv/' . e($channel) . '</a></p>';
}
