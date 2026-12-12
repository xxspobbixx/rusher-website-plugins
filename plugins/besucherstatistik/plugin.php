<?php
// Besucherstatistik (Plugin, v1.0.0) — datenschutzfreundliche
// Seitenaufruf-Statistik. Auswertung: Admin → Plugin Manager →
// „Besucherstatistik". Optional ein öffentliches Widget auf der
// Startseite (Besucher heute + Aufrufe gesamt, standardmäßig aus).
//
// Datenschutz: KEINE IP-Adressen im Klartext, keine Tracking-Cookies.
// Besucher werden pro Tag über einen Hash aus IP + Browser-Kennung mit
// täglich rotierendem Salz gezählt (Hash-Tabelle nur für die
// Eindeutig-Zählung, am nächsten Tag nicht mehr zuordenbar).
// „Do Not Track" (und Global Privacy Control) werden respektiert,
// Bots, Admin-Bereich und AJAX-/JSON-Antworten werden nicht gezählt.
// Von der Herkunft (Referrer) wird nur die Domain gespeichert, von
// Seiten nur der normalisierte Pfad ohne Query-String.
//
// Technik: Zählung im Output-Buffer (nur echte HTML-Seiten), wenige
// schnelle Upserts pro Aufruf, Fehler werden geschluckt (nie fatal).
// admin/plugin.php bindet diese Datei ein zweites Mal ein — alle
// Funktionen sind gegen Doppel-Definition abgesichert.
declare(strict_types=1);

if (!function_exists('bstSlug')) {
    function bstSlug(): string
    {
        return 'besucherstatistik';
    }
}

if (!function_exists('bstDefaults')) {
    function bstDefaults(): array
    {
        return [
            'tracking_on' => '1',
            'widget_on' => '0',
            'retention_days' => '365',
        ];
    }
}

if (!function_exists('bstSetting')) {
    function bstSetting(string $key): string
    {
        $defaults = bstDefaults();
        $default = $defaults[$key] ?? '';
        if (function_exists('pluginSetting')) {
            return pluginSetting(bstSlug(), $key, $default);
        }
        if (function_exists('setting')) {
            return setting('plugin_' . bstSlug() . '_' . $key, $default);
        }
        return $default;
    }
}

if (!function_exists('bstSetSetting')) {
    function bstSetSetting(string $key, string $value): void
    {
        if (function_exists('pluginSetSetting')) {
            pluginSetSetting(bstSlug(), $key, $value);
        } elseif (function_exists('setSetting')) {
            setSetting('plugin_' . bstSlug() . '_' . $key, $value);
        }
    }
}

if (!function_exists('bstEsc')) {
    function bstEsc(string $value): string
    {
        return function_exists('e')
            ? e($value)
            : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('bstRetentionDays')) {
    function bstRetentionDays(): int
    {
        return max(7, min(3650, (int) bstSetting('retention_days')));
    }
}

if (!function_exists('bstEnsureTables')) {
    /** Eigene Tabellen idempotent anlegen (Präfix-sicher über {…}). */
    function bstEnsureTables(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $pdo = getPDO();
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS {plugin_bst_daily} ('
                . '`date` DATE NOT NULL PRIMARY KEY, '
                . 'views INT UNSIGNED NOT NULL DEFAULT 0, '
                . 'uniques INT UNSIGNED NOT NULL DEFAULT 0'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS {plugin_bst_pages} ('
                . '`date` DATE NOT NULL, '
                . 'path VARCHAR(190) NOT NULL, '
                . 'views INT UNSIGNED NOT NULL DEFAULT 0, '
                . 'PRIMARY KEY (`date`, path), '
                . 'INDEX idx_bst_pages_date (`date`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS {plugin_bst_referrers} ('
                . '`date` DATE NOT NULL, '
                . 'domain VARCHAR(190) NOT NULL, '
                . 'views INT UNSIGNED NOT NULL DEFAULT 0, '
                . 'PRIMARY KEY (`date`, domain), '
                . 'INDEX idx_bst_ref_date (`date`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            // Nur Hashes (täglich rotierendes Salz) für die
            // Eindeutig-Zählung — keine IPs, keine Browser-Kennungen.
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS {plugin_bst_uniques} ('
                . '`date` DATE NOT NULL, '
                . 'visitor_hash CHAR(64) NOT NULL, '
                . 'PRIMARY KEY (`date`, visitor_hash)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        } catch (Throwable $ex) {
            // Statistik darf die Seite nie brechen.
        }
    }
}

if (!function_exists('bstIsBot')) {
    function bstIsBot(string $ua): bool
    {
        if (trim($ua) === '') {
            return true;
        }
        return preg_match(
            '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|headless|'
            . 'curl|wget|python|go-http|java\/|libwww|httpclient|monitor|'
            . 'pingdom|uptimerobot|lighthouse|pagespeed|semrush|ahrefs|mj12|'
            . 'dotbot|petalbot|bytespider|gptbot|claudebot|ccbot/i',
            $ua
        ) === 1;
    }
}

if (!function_exists('bstNormalizedPath')) {
    /** Pfad ohne Query-String/Geheimnisse, z. B. /forum.php. */
    function bstNormalizedPath(): string
    {
        if (isset($_GET['partner-seiten'])) {
            return '/partner-seiten';
        }
        if (isset($_GET['wer-ist-online'])) {
            return '/wer-ist-online';
        }
        $file = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '')));
        if (preg_match('/^[a-z0-9._-]+\.php$/i', $file) !== 1) {
            return '/sonstige';
        }
        return '/' . strtolower($file);
    }
}

if (!function_exists('bstReferrerDomain')) {
    /** Nur die Domain der Herkunft, keine eigene Domain, kein Pfad. */
    function bstReferrerDomain(): string
    {
        $referrer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
        if ($referrer === '') {
            return '';
        }
        $host = strtolower((string) parse_url($referrer, PHP_URL_HOST));
        if ($host === '' || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return '';
        }
        $own = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $own = preg_replace('/:\d+$/', '', $own) ?? $own;
        if ($host === $own || $host === 'www.' . $own || 'www.' . $host === $own) {
            return '';
        }
        return substr(str_starts_with($host, 'www.') ? substr($host, 4) : $host, 0, 190);
    }
}

if (!function_exists('bstVisitorHash')) {
    /** Tages-Hash aus IP + Browser-Kennung, Salz rotiert täglich. */
    function bstVisitorHash(string $date, string $ip, string $ua): string
    {
        $secret = bstSetting('salt_secret');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(32));
            bstSetSetting('salt_secret', $secret);
        }
        $dailySalt = hash('sha256', $secret . '|' . $date);
        return hash('sha256', $dailySalt . '|' . $ip . '|' . $ua);
    }
}

if (!function_exists('bstTrackOnce')) {
    /** Die eigentlichen Upserts (wirft bei fehlenden Tabellen). */
    function bstTrackOnce(string $date, string $path, string $domain, string $hash): void
    {
        $pdo = getPDO();
        $stmt = $pdo->prepare('INSERT IGNORE INTO {plugin_bst_uniques} (`date`, visitor_hash) VALUES (:d, :h)');
        $stmt->execute([':d' => $date, ':h' => $hash]);
        $isNew = $stmt->rowCount() > 0 ? 1 : 0;
        $pdo->prepare(
            'INSERT INTO {plugin_bst_daily} (`date`, views, uniques) VALUES (:d, 1, :u) '
            . 'ON DUPLICATE KEY UPDATE views = views + 1, uniques = uniques + VALUES(uniques)'
        )->execute([':d' => $date, ':u' => $isNew]);
        $pdo->prepare(
            'INSERT INTO {plugin_bst_pages} (`date`, path, views) VALUES (:d, :p, 1) '
            . 'ON DUPLICATE KEY UPDATE views = views + 1'
        )->execute([':d' => $date, ':p' => $path]);
        if ($domain !== '') {
            $pdo->prepare(
                'INSERT INTO {plugin_bst_referrers} (`date`, domain, views) VALUES (:d, :r, 1) '
                . 'ON DUPLICATE KEY UPDATE views = views + 1'
            )->execute([':d' => $date, ':r' => $domain]);
        }
    }
}

if (!function_exists('bstCleanup')) {
    /** Alte Zeilen löschen — höchstens einmal pro Tag. */
    function bstCleanup(string $today): void
    {
        if (bstSetting('last_cleanup') === $today) {
            return;
        }
        bstSetSetting('last_cleanup', $today);
        $days = bstRetentionDays();
        try {
            $pdo = getPDO();
            foreach (['plugin_bst_daily', 'plugin_bst_pages', 'plugin_bst_referrers', 'plugin_bst_uniques'] as $table) {
                $pdo->exec(
                    'DELETE FROM {' . $table . '} WHERE `date` < DATE_SUB(CURDATE(), INTERVAL ' . $days . ' DAY)'
                );
            }
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('bstTrack')) {
    /** Einen Seitenaufruf zählen (alle Prüfungen + Fehler schlucken). */
    function bstTrack(): void
    {
        try {
            if (bstSetting('tracking_on') !== '1') {
                return;
            }
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
                return;
            }
            // Do Not Track / Global Privacy Control respektieren.
            if (($_SERVER['HTTP_DNT'] ?? '') === '1' || ($_SERVER['HTTP_SEC_GPC'] ?? '') === '1') {
                return;
            }
            // AJAX-Antworten nicht zählen.
            if (strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
                return;
            }
            $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
            if (bstIsBot($ua)) {
                return;
            }
            $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                $ip = '';
            }
            $date = date('Y-m-d');
            $path = bstNormalizedPath();
            $domain = bstReferrerDomain();
            $hash = bstVisitorHash($date, $ip, $ua);
            try {
                bstTrackOnce($date, $path, $domain, $hash);
            } catch (Throwable $ex) {
                // Tabellen fehlen noch → anlegen und einmal wiederholen.
                bstEnsureTables();
                bstTrackOnce($date, $path, $domain, $hash);
            }
            bstCleanup($date);
        } catch (Throwable $ex) {
            // Statistik darf die Seite nie brechen.
        }
    }
}

if (!function_exists('bstDailyRows')) {
    /** Tageswerte der letzten $days Tage (älteste zuerst, Lücken = 0). */
    function bstDailyRows(int $days): array
    {
        $days = max(1, min(90, $days));
        $byDate = [];
        try {
            bstEnsureTables();
            $stmt = getPDO()->prepare(
                'SELECT `date`, views, uniques FROM {plugin_bst_daily} '
                . 'WHERE `date` >= DATE_SUB(CURDATE(), INTERVAL ' . ($days - 1) . ' DAY)'
            );
            $stmt->execute();
            foreach ($stmt->fetchAll() as $row) {
                $byDate[(string) $row['date']] = [
                    'views' => (int) $row['views'],
                    'uniques' => (int) $row['uniques'],
                ];
            }
        } catch (Throwable $ex) {
        }
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = date('Y-m-d', strtotime('-' . $i . ' days'));
            $out[] = [
                'date' => $date,
                'views' => $byDate[$date]['views'] ?? 0,
                'uniques' => $byDate[$date]['uniques'] ?? 0,
            ];
        }
        return $out;
    }
}

if (!function_exists('bstTotals')) {
    function bstTotals(): array
    {
        $out = ['today_views' => 0, 'today_uniques' => 0, 'views_7' => 0, 'uniques_7' => 0,
                'views_30' => 0, 'uniques_30' => 0, 'views_total' => 0, 'uniques_total' => 0];
        try {
            bstEnsureTables();
            $row = getPDO()->query(
                'SELECT '
                . 'COALESCE(SUM(CASE WHEN `date` = CURDATE() THEN views ELSE 0 END), 0) AS today_views, '
                . 'COALESCE(SUM(CASE WHEN `date` = CURDATE() THEN uniques ELSE 0 END), 0) AS today_uniques, '
                . 'COALESCE(SUM(CASE WHEN `date` >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) THEN views ELSE 0 END), 0) AS views_7, '
                . 'COALESCE(SUM(CASE WHEN `date` >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) THEN uniques ELSE 0 END), 0) AS uniques_7, '
                . 'COALESCE(SUM(CASE WHEN `date` >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) THEN views ELSE 0 END), 0) AS views_30, '
                . 'COALESCE(SUM(CASE WHEN `date` >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) THEN uniques ELSE 0 END), 0) AS uniques_30, '
                . 'COALESCE(SUM(views), 0) AS views_total, '
                . 'COALESCE(SUM(uniques), 0) AS uniques_total '
                . 'FROM {plugin_bst_daily}'
            )->fetch();
            if (is_array($row)) {
                foreach ($out as $key => $value) {
                    $out[$key] = (int) ($row[$key] ?? 0);
                }
            }
        } catch (Throwable $ex) {
        }
        return $out;
    }
}

if (!function_exists('bstTopList')) {
    /** Top-Seiten bzw. Top-Domains der letzten 30 Tage. */
    function bstTopList(string $kind, int $limit = 15): array
    {
        $table = $kind === 'referrers' ? 'plugin_bst_referrers' : 'plugin_bst_pages';
        $column = $kind === 'referrers' ? 'domain' : 'path';
        try {
            bstEnsureTables();
            $stmt = getPDO()->prepare(
                'SELECT ' . $column . ' AS label, SUM(views) AS views FROM {' . $table . '} '
                . 'WHERE `date` >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) '
                . 'GROUP BY ' . $column . ' ORDER BY views DESC, label ASC LIMIT :lim'
            );
            $stmt->bindValue(':lim', max(1, min(50, $limit)), PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll();
        } catch (Throwable $ex) {
            return [];
        }
    }
}

if (!function_exists('bstChartSvg')) {
    /** Gruppiertes Balkendiagramm (Aufrufe + Besucher) als SVG. */
    function bstChartSvg(array $rows): string
    {
        $max = 1;
        foreach ($rows as $row) {
            $max = max($max, (int) $row['views'], (int) $row['uniques']);
        }
        $count = max(1, count($rows));
        $width = 720;
        $height = 250;
        $padLeft = 8;
        $padBottom = 28;
        $padTop = 18;
        $chartH = $height - $padBottom - $padTop;
        $slot = ($width - $padLeft * 2) / $count;
        $barW = max(2.0, min(18.0, $slot * 0.34));
        $labelEvery = $count > 14 ? 5 : ($count > 7 ? 2 : 1);
        $svg = '<svg viewBox="0 0 ' . $width . ' ' . $height . '" width="100%" height="auto" '
            . 'role="img" aria-label="Balkendiagramm: Aufrufe und Besucher pro Tag" '
            . 'style="max-width:100%;height:auto;display:block">';
        // Grundlinie
        $baseY = $padTop + $chartH;
        $svg .= '<line x1="' . $padLeft . '" y1="' . $baseY . '" x2="' . ($width - $padLeft)
            . '" y2="' . $baseY . '" stroke="currentColor" stroke-opacity="0.35" stroke-width="1"/>';
        foreach ($rows as $i => $row) {
            $x = $padLeft + $i * $slot + $slot / 2;
            $viewsH = $chartH * ((int) $row['views'] / $max);
            $uniquesH = $chartH * ((int) $row['uniques'] / $max);
            $dateLabel = date('d.m.Y', strtotime((string) $row['date']));
            $svg .= '<rect x="' . round($x - $barW - 1, 1) . '" y="' . round($baseY - $viewsH, 1)
                . '" width="' . round($barW, 1) . '" height="' . round($viewsH, 1)
                . '" rx="2" fill="#2563EB"><title>' . bstEsc($dateLabel) . ': '
                . (int) $row['views'] . ' Aufrufe</title></rect>';
            $svg .= '<rect x="' . round($x + 1, 1) . '" y="' . round($baseY - $uniquesH, 1)
                . '" width="' . round($barW, 1) . '" height="' . round($uniquesH, 1)
                . '" rx="2" fill="#16A34A"><title>' . bstEsc($dateLabel) . ': '
                . (int) $row['uniques'] . ' Besucher</title></rect>';
            if ($i % $labelEvery === 0 || $i === $count - 1) {
                $svg .= '<text x="' . round($x, 1) . '" y="' . ($height - 8)
                    . '" font-size="10" fill="currentColor" text-anchor="middle">'
                    . bstEsc(date('d.m.', strtotime((string) $row['date']))) . '</text>';
            }
        }
        $svg .= '<text x="' . $padLeft . '" y="12" font-size="11" fill="currentColor">'
            . 'Max. ' . $max . ' pro Tag</text></svg>';
        return $svg;
    }
}

if (!function_exists('bstCss')) {
    function bstCss(): string
    {
        return <<<'CSS'
<style>
.bst-widget{box-sizing:border-box;max-width:1100px;margin:16px auto;width:calc(100% - 32px)}
.bst-card{background:var(--card,#fff);color:var(--text,inherit);border:1px solid var(--line,rgba(100,116,139,.35));border-radius:16px;padding:18px 20px;box-shadow:0 4px 24px rgba(15,23,42,.06)}
.bst-card h2{margin:0 0 8px;font-size:19px}
.bst-summary{margin:0;color:var(--muted,inherit)}
@media (max-width:480px){.bst-widget{width:calc(100% - 20px)}.bst-card{padding:14px}}
</style>
CSS;
    }
}

if (!function_exists('bstWidgetHtml')) {
    /** Öffentliches Startseiten-Widget (standardmäßig aus). */
    function bstWidgetHtml(): string
    {
        if (bstSetting('widget_on') !== '1') {
            return '';
        }
        $totals = bstTotals();
        return bstCss()
            . '<section class="bst-widget" aria-label="Besucherstatistik"><div class="bst-card">'
            . '<h2>📊 Besucherstatistik</h2>'
            . '<p class="bst-summary"><strong>' . (int) $totals['today_uniques'] . '</strong> '
            . ((int) $totals['today_uniques'] === 1 ? 'Besucher' : 'Besucher') . ' heute · '
            . '<strong>' . number_format((int) $totals['views_total'], 0, ',', '.') . '</strong> Aufrufe gesamt</p>'
            . '</div></section>';
    }
}

if (!function_exists('bstInject')) {
    /** Output-Buffer: zählen + ggf. Widget auf der Startseite. */
    function bstInject(string $html): string
    {
        try {
            if (!str_contains($html, '</html>') || !str_contains($html, '<body')) {
                return $html; // AJAX/JSON unverändert und ungezählt.
            }
            bstTrack();
            $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
            if (basename($script) === 'index.php' && !isset($_GET['partner-seiten']) && !isset($_GET['wer-ist-online'])) {
                $widget = bstWidgetHtml();
                if ($widget !== '') {
                    $pos = strrpos($html, '</main>');
                    if ($pos !== false) {
                        return substr($html, 0, $pos) . $widget . substr($html, $pos);
                    }
                }
            }
            return $html;
        } catch (Throwable $ex) {
            return $html;
        }
    }
}

if (!function_exists('bstRenderAdminPage')) {
    /** Dashboard + Einstellungen (Admin → Plugin Manager). */
    function bstRenderAdminPage(): void
    {
        $msg = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['bst_einstellungen'] ?? '') === '1') {
            if (function_exists('csrf_check')) {
                csrf_check();
            }
            bstSetSetting('tracking_on', isset($_POST['tracking_on']) ? '1' : '0');
            bstSetSetting('widget_on', isset($_POST['widget_on']) ? '1' : '0');
            bstSetSetting('retention_days', (string) max(7, min(3650, (int) ($_POST['retention_days'] ?? 365))));
            if (function_exists('auditLog')) {
                auditLog('plugin_einstellungen', 'Plugin „Besucherstatistik": Einstellungen gespeichert.');
            }
            $msg = 'Einstellungen gespeichert.';
        }
        bstEnsureTables();
        $days = ((string) ($_GET['zeitraum'] ?? '7')) === '30' ? 30 : 7;
        $rows = bstDailyRows($days);
        $totals = bstTotals();
        $topPages = bstTopList('pages');
        $topReferrers = bstTopList('referrers');
        $check = static fn(string $key): string => bstSetting($key) === '1' ? ' checked' : '';
        $csrf = function_exists('csrf_token') ? csrf_token() : '';
        $fmt = static fn(int $n): string => number_format($n, 0, ',', '.');

        admin_page_start('Plugin: Besucherstatistik', 'plugins', [
            'subtitle' => 'Aufrufe und Besucher ohne IP-Adressen und ohne Tracking-Cookies. „Do Not Track" wird respektiert, Bots werden nicht gezählt.',
        ]);
        if ($msg !== '') {
            echo '<p class="alert">' . bstEsc($msg) . '</p>';
        }
        ?>
<div class="card">
  <h2>Übersicht</h2>
  <p>Heute: <strong><?php echo $fmt((int) $totals['today_views']); ?> Aufrufe</strong> ·
     <strong><?php echo $fmt((int) $totals['today_uniques']); ?> Besucher</strong><br>
     Letzte 7 Tage: <?php echo $fmt((int) $totals['views_7']); ?> Aufrufe ·
     <?php echo $fmt((int) $totals['uniques_7']); ?> Besucher<br>
     Letzte 30 Tage: <?php echo $fmt((int) $totals['views_30']); ?> Aufrufe ·
     <?php echo $fmt((int) $totals['uniques_30']); ?> Besucher<br>
     Gesamt: <?php echo $fmt((int) $totals['views_total']); ?> Aufrufe ·
     <?php echo $fmt((int) $totals['uniques_total']); ?> Besucher
     <span class="muted small">(Besucher gesamt = Summe der Tages-Besucher)</span></p>
  <?php if (bstSetting('tracking_on') !== '1'): ?>
  <p class="alert alert-warn">Die Zählung ist gerade <strong>aus</strong> — es werden keine neuen Aufrufe erfasst.</p>
  <?php endif; ?>
</div>
<div class="card">
  <h2>Letzte <?php echo $days; ?> Tage</h2>
  <p>
    <a class="btn<?php echo $days === 7 ? '' : ' btn-ghost'; ?>" href="plugin.php?plugin=besucherstatistik&amp;zeitraum=7">7 Tage</a>
    <a class="btn<?php echo $days === 30 ? '' : ' btn-ghost'; ?>" href="plugin.php?plugin=besucherstatistik&amp;zeitraum=30">30 Tage</a>
  </p>
  <p class="muted small"><span style="color:#2563EB">■</span> Aufrufe &nbsp;
     <span style="color:#16A34A">■</span> Besucher (eindeutig pro Tag)</p>
  <?php echo bstChartSvg($rows); ?>
  <div class="table-wrap"><table class="admin-table">
    <thead><tr><th>Datum</th><th>Aufrufe</th><th>Besucher</th></tr></thead>
    <tbody>
    <?php foreach (array_reverse($rows) as $row): ?>
      <tr><td><?php echo bstEsc(date('d.m.Y', strtotime((string) $row['date']))); ?></td>
          <td><?php echo $fmt((int) $row['views']); ?></td>
          <td><?php echo $fmt((int) $row['uniques']); ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<div class="card">
  <h2>Top-Seiten <span class="muted small">(letzte 30 Tage)</span></h2>
  <?php if ($topPages === []): ?><p class="muted">Noch keine Daten.</p>
  <?php else: ?>
  <div class="table-wrap"><table class="admin-table">
    <thead><tr><th>Seite</th><th>Aufrufe</th></tr></thead>
    <tbody>
    <?php foreach ($topPages as $row): ?>
      <tr><td><code><?php echo bstEsc((string) $row['label']); ?></code></td>
          <td><?php echo $fmt((int) $row['views']); ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<div class="card">
  <h2>Herkunft <span class="muted small">(Domains, letzte 30 Tage)</span></h2>
  <?php if ($topReferrers === []): ?><p class="muted">Noch keine externen Herkünfte erfasst.</p>
  <?php else: ?>
  <div class="table-wrap"><table class="admin-table">
    <thead><tr><th>Domain</th><th>Aufrufe</th></tr></thead>
    <tbody>
    <?php foreach ($topReferrers as $row): ?>
      <tr><td><?php echo bstEsc((string) $row['label']); ?></td>
          <td><?php echo $fmt((int) $row['views']); ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<form method="post" action="" class="form-block">
  <input type="hidden" name="csrf_token" value="<?php echo bstEsc($csrf); ?>">
  <input type="hidden" name="bst_einstellungen" value="1">
  <div class="card">
    <h2>Einstellungen</h2>
    <label><input type="checkbox" name="tracking_on" value="1"<?php echo $check('tracking_on'); ?>>
      Zählung aktiv <span class="muted small">(Admin-Bereich, Bots, AJAX und „Do Not Track" werden nie gezählt)</span></label>
    <label><input type="checkbox" name="widget_on" value="1"<?php echo $check('widget_on'); ?>>
      Öffentliches Widget auf der Startseite <span class="muted small">(Besucher heute + Aufrufe gesamt)</span></label>
    <label>Daten aufbewahren (Tage)
      <input type="number" name="retention_days" min="7" max="3650" value="<?php echo bstEsc(bstSetting('retention_days')); ?>"></label>
    <p class="muted small">Ältere Zeilen werden automatisch gelöscht (höchstens einmal pro Tag
       beim nächsten Seitenaufruf). Es werden keine IP-Adressen gespeichert — Besucher werden
       über einen Hash mit täglich rotierendem Salz gezählt.</p>
  </div>
  <button class="btn" type="submit">Einstellungen speichern</button>
</form>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
        <?php
        admin_page_end();
    }
}

// --- Einstieg -------------------------------------------------------------
$bstScript = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$bstIsAdminPluginPage = str_ends_with($bstScript, '/admin/plugin.php')
    && (($GLOBALS['pluginSlug'] ?? '') === bstSlug())
    && function_exists('admin_page_start');
if ($bstIsAdminPluginPage) {
    if (empty($GLOBALS['bst_admin_rendered'])) {
        $GLOBALS['bst_admin_rendered'] = true;
        bstRenderAdminPage();
    }
    return;
}

if (PHP_SAPI !== 'cli'
    && !str_contains($bstScript, '/admin/')
    && !str_contains($bstScript, '/install/')
    && empty($GLOBALS['bst_buffer_started'])) {
    $GLOBALS['bst_buffer_started'] = true;
    ob_start('bstInject');
}
