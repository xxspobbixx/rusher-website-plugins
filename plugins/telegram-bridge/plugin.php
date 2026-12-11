<?php
// Telegram-Bridge (v7.3) — sendet neue Wall-Beiträge, Forum-Themen und
// Events an einen Telegram-Chat (Bot-API). Einstellungen in der Admin-Seite.
// Kein Senden ohne Bot-Token + Chat-ID oder wenn das Plugin inaktiv ist.
declare(strict_types=1);

/** Nachricht an den Telegram-Chat senden. */
function telegramBridgeSend(string $text): array
{
    $token = pluginSetting('telegram-bridge', 'bot_token');
    $chatId = pluginSetting('telegram-bridge', 'chat_id');
    if ($token === '' || $chatId === '') {
        return ['ok' => false, 'error' => 'Bot-Token oder Chat-ID fehlt.'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'cURL fehlt auf dem Server.'];
    }
    $url = 'https://api.telegram.org/bot' . $token . '/sendMessage';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['chat_id' => $chatId, 'text' => $text]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) {
        return ['ok' => false, 'error' => 'cURL-Fehler: ' . $err];
    }
    $data = json_decode((string) $body, true);
    if ($code < 200 || $code >= 300 || ($data['ok'] ?? false) !== true) {
        return ['ok' => false, 'error' => 'Telegram antwortete mit HTTP ' . $code . ' (' . (string) ($data['description'] ?? 'Fehler') . ').'];
    }
    return ['ok' => true, 'error' => ''];
}

/** Neuen Inhalt melden (nur wenn das Event in den Einstellungen an ist). */
function telegramBridgeNotify(string $type, string $title, string $url): void
{
    if (!isPluginActive('telegram-bridge')) {
        return;
    }
    $key = match ($type) {
        'wall' => 'send_wall',
        'forum' => 'send_forum',
        'event' => 'send_event',
        default => '',
    };
    if ($key === '' || pluginSetting('telegram-bridge', $key, '1') !== '1') {
        return;
    }
    $label = match ($type) {
        'wall' => 'Neuer Wall-Beitrag',
        'forum' => 'Neues Forum-Thema',
        'event' => 'Neues Event',
        default => 'Neu',
    };
    telegramBridgeSend('🔔 ' . $label . ': ' . $title . ' — ' . $url);
}
