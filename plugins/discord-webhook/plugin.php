<?php
// Discord-Webhook (v7.3) — sendet neue Wall-Beiträge, Forum-Themen und
// Events an einen Discord-Webhook. Einstellungen in der Admin-Seite
// (admin/plugin.php?plugin=discord-webhook). Kein Senden ohne URL oder
// wenn das Plugin inaktiv ist. Wird nur geladen, wenn aktiv.
declare(strict_types=1);

/** Webhook-Aufruf (Text). Gibt ['ok'=>bool,'error'=>string] zurück. */
function discordWebhookSend(string $text): array
{
    $url = pluginSetting('discord-webhook', 'webhook_url');
    if ($url === '') {
        return ['ok' => false, 'error' => 'Keine Webhook-URL eingetragen.'];
    }
    if (filter_var($url, FILTER_VALIDATE_URL) === false || !str_starts_with($url, 'https://discord.com/api/webhooks/')) {
        return ['ok' => false, 'error' => 'Die Webhook-URL ist ungültig (muss mit https://discord.com/api/webhooks/ beginnen).'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'cURL fehlt auf dem Server.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['content' => $text], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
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
    if ($code < 200 || $code >= 300) {
        return ['ok' => false, 'error' => 'Discord antwortete mit HTTP ' . $code . '.'];
    }
    return ['ok' => true, 'error' => ''];
}

/** Neuen Inhalt melden (nur wenn das Event in den Einstellungen an ist). */
function discordWebhookNotify(string $type, string $title, string $url): void
{
    if (!isPluginActive('discord-webhook')) {
        return;
    }
    $key = match ($type) {
        'wall' => 'send_wall',
        'forum' => 'send_forum',
        'event' => 'send_event',
        default => '',
    };
    if ($key === '' || pluginSetting('discord-webhook', $key, '1') !== '1') {
        return;
    }
    $label = match ($type) {
        'wall' => 'Neuer Wall-Beitrag',
        'forum' => 'Neues Forum-Thema',
        'event' => 'Neues Event',
        default => 'Neu',
    };
    discordWebhookSend('🔔 **' . $label . ':** ' . $title . ' — ' . $url);
}
