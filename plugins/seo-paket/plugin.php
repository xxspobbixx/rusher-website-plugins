<?php
// SEO-Paket (v7.3) — Meta-Tags + Open Graph + Canonical auf allen
// öffentlichen Seiten (Hook in includes/header.php), robots.txt
// (robots.php) und XML-Sitemap (sitemap.php) mit öffentlichen Seiten,
// Artikeln und Events. Nur aktiv, wenn das Plugin aktiv ist.
declare(strict_types=1);

/** Zusätzliche Meta-Tags für den <head> (aus header.php aufgerufen). */
function seoMetaTags(): string
{
    // v7.4: DEAKTIVIERT — die Core-Funktion seoHeadTags() in
    // includes/seo.php liefert seit v7.4 alle Meta-/OG-/Canonical-/
    // Robots-Tags. Würde das Plugin hier weiter Tags ausgeben, stünden
    // Canonical, Robots und Twitter-Card doppelt im <head>.
    return '';
    if (!isPluginActive('seo-paket')) {
        return '';
    }
    $site = setting('site_title', 'rusher2510');
    $desc = pluginSetting('seo-paket', 'meta_description', setting('site_description', 'Gaming · Coding · Streaming — Persönliche Seite von rusher2510.'));
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $canonical = $host !== '' ? $scheme . '://' . $host . strtok($uri, '?') : '';
    $out = '<meta name="robots" content="index, follow">' . "\n";
    $out .= '<meta property="og:site_name" content="' . e($site) . '">' . "\n";
    $out .= '<meta property="og:locale" content="de_DE">' . "\n";
    $out .= '<meta name="twitter:card" content="summary">' . "\n";
    if ($canonical !== '') {
        $out .= '<link rel="canonical" href="' . e($canonical) . '">' . "\n";
        $out .= '<meta property="og:url" content="' . e($canonical) . '">' . "\n";
    }
    if ($desc !== '') {
        $out .= '<meta name="twitter:description" content="' . e($desc) . '">' . "\n";
    }
    return $out;
}

/** Öffentliche Seiten für die Sitemap (URL => Änderungsdatum). */
function seoSitemapUrls(): array
{
    $urls = [
        'index.php' => date('Y-m-d'),
        'ueber-mich.php' => date('Y-m-d'),
        'projekte.php' => date('Y-m-d'),
        'artikel.php' => date('Y-m-d'),
        'news.php' => date('Y-m-d'),
        'streams.php' => date('Y-m-d'),
        'quiz.php' => date('Y-m-d'),
        'events.php' => date('Y-m-d'),
        'faq.php' => date('Y-m-d'),
        'forum.php' => date('Y-m-d'),
        'neu.php' => date('Y-m-d'),
    ];
    try {
        $pdo = getPDO();
        foreach ($pdo->query("SELECT slug, published_at FROM {articles} WHERE visible = 1 ORDER BY published_at DESC LIMIT 100")->fetchAll() as $r) {
            $urls['artikel-detail.php?slug=' . urlencode((string) $r['slug'])] = substr((string) $r['published_at'], 0, 10);
        }
        foreach ($pdo->query('SELECT id, created_at FROM {events} ORDER BY created_at DESC LIMIT 100')->fetchAll() as $r) {
            $urls['events.php'] = substr((string) $r['created_at'], 0, 10);
        }
    } catch (Throwable $ex) {
    }
    return $urls;
}
