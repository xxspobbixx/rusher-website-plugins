<?php
// Link-Vorschau (v7.3) — zeigt unter Wall-Beiträgen eine Vorschaukarte
// (Titel + Domain) für den ersten externen Link im Beitrag. Titel wird
// serverseitig geholt (Timeout 3 s, max. 200 KB); bei Fehler keine Karte,
// kein Absturz.
declare(strict_types=1);

/** Ersten externen Link im Text finden (oder ''). */
function linkPreviewFindUrl(string $text): string
{
    if (!preg_match_all('/https?:\/\/[^\s<>"\']+/i', $text, $m)) {
        return '';
    }
    $base = (string) ($_SERVER['HTTP_HOST'] ?? '');
    foreach ($m[0] as $u) {
        $host = (string) parse_url($u, PHP_URL_HOST);
        if ($host !== '' && $base !== '' && strcasecmp($host, $base) !== 0) {
            return $u;
        }
        if ($host !== '' && $base === '') {
            return $u;
        }
    }
    return '';
}

/** <title> einer URL holen (Timeout 3 s, Fehler = ''). */
function linkPreviewFetchTitle(string $url): string
{
    if (!function_exists('curl_init')) {
        return '';
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 3,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 2,
        CURLOPT_USERAGENT => 'Rusher-Website Link-Vorschau',
        CURLOPT_RANGE => '0-200000',
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($body === false || $body === '' || $code < 200 || $code >= 400) {
        return '';
    }
    if (!preg_match('/<title[^>]*>(.*?)<\/title>/is', (string) $body, $m)) {
        return '';
    }
    $title = trim(html_entity_decode(strip_tags((string) $m[1]), ENT_QUOTES, 'UTF-8'));
    $title = (string) preg_replace('/\s+/', ' ', $title);
    return mb_strlen($title) > 120 ? mb_substr($title, 0, 117) . '…' : $title;
}

/** Vorschaukarten-HTML für einen Beitragstext ('' = keine Karte). */
function linkPreviewHtml(string $text): string
{
    if (!isPluginActive('link-vorschau')) {
        return '';
    }
    $url = linkPreviewFindUrl($text);
    if ($url === '') {
        return '';
    }
    $title = linkPreviewFetchTitle($url);
    if ($title === '') {
        return '';
    }
    $host = (string) parse_url($url, PHP_URL_HOST);
    return '<div class="card link-preview"><a href="' . e($url) . '" target="_blank" rel="noopener">🔗 <strong>' . e($title) . '</strong><br><span class="muted small">' . e($host) . '</span></a></div>';
}
