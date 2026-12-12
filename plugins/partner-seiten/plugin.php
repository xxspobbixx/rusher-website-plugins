<?php
// Partner-Seiten (Plugin, v1.0.0) — Partner mit Logo, Beschreibung und
// Kategorie. Partnerseite: index.php?partner-seiten=1 (öffentlich oder
// nur für Mitglieder, einstellbar), Klicks laufen über einen Zähler
// (index.php?partner-seiten=1&klick=<id> → Weiterleitung zum Partner).
// Pflege + Einstellungen: Admin → Plugin Manager → „Partner-Seiten".
// Optional eine Logo-Leiste auf der Startseite.
//
// Logos: Upload (JPG/PNG/GIF/WebP, max. 2 MB, Prüfung wie bei den
// Wall-Bildern, Zufalls-Dateiname, Ordner uploads/partner/ mit
// .htaccess gegen Skript-Ausführung) oder Logo-URL (nur http/https).
// Partner-URLs werden beim Speichern und beim Weiterleiten geprüft
// (nur http/https).
//
// Technik: Output-Buffer wie beim Ankündigungs-Plugin; die Partnerseite
// ersetzt im Buffer den Inhalt zwischen Header und Footer, damit keine
// Kern-Dateien nötig sind. admin/plugin.php bindet diese Datei ein
// zweites Mal ein — alle Funktionen sind gegen Doppel-Definition
// abgesichert.
declare(strict_types=1);

if (!function_exists('prtSlug')) {
    function prtSlug(): string
    {
        return 'partner-seiten';
    }
}

if (!function_exists('prtDefaults')) {
    function prtDefaults(): array
    {
        return [
            'widget_on' => '1',
            'page_visibility' => 'public', // public | members
            'widget_max' => '8',
        ];
    }
}

if (!function_exists('prtSetting')) {
    function prtSetting(string $key): string
    {
        $defaults = prtDefaults();
        $default = $defaults[$key] ?? '';
        if (function_exists('pluginSetting')) {
            return pluginSetting(prtSlug(), $key, $default);
        }
        if (function_exists('setting')) {
            return setting('plugin_' . prtSlug() . '_' . $key, $default);
        }
        return $default;
    }
}

if (!function_exists('prtSetSetting')) {
    function prtSetSetting(string $key, string $value): void
    {
        if (function_exists('pluginSetSetting')) {
            pluginSetSetting(prtSlug(), $key, $value);
        } elseif (function_exists('setSetting')) {
            setSetting('plugin_' . prtSlug() . '_' . $key, $value);
        }
    }
}

if (!function_exists('prtEsc')) {
    function prtEsc(string $value): string
    {
        return function_exists('e')
            ? e($value)
            : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('prtEnsureTable')) {
    /** Tabelle plugin_partner idempotent anlegen (Präfix-sicher). */
    function prtEnsureTable(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            getPDO()->exec(
                'CREATE TABLE IF NOT EXISTS {plugin_partner} ('
                . 'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, '
                . 'name VARCHAR(120) NOT NULL, '
                . 'url VARCHAR(500) NOT NULL, '
                . 'logo VARCHAR(500) NOT NULL DEFAULT \'\', '
                . 'description VARCHAR(500) NOT NULL DEFAULT \'\', '
                . 'category VARCHAR(60) NOT NULL DEFAULT \'\', '
                . 'sort_order INT NOT NULL DEFAULT 0, '
                . 'active TINYINT(1) NOT NULL DEFAULT 1, '
                . 'clicks INT UNSIGNED NOT NULL DEFAULT 0, '
                . 'created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, '
                . 'INDEX idx_partner_sort (active, sort_order, id)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        } catch (Throwable $ex) {
            // Tabelle darf die Seite nie brechen.
        }
    }
}

if (!function_exists('prtValidHttpUrl')) {
    /** Nur echte http/https-URLs (kein javascript:, kein //host). */
    function prtValidHttpUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || mb_strlen($url) > 500) {
            return '';
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return '';
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }
        return $url;
    }
}

if (!function_exists('prtLogoSrc')) {
    /** Anzeigbare Logo-Quelle (Upload-Pfad oder http/https-URL) oder ''. */
    function prtLogoSrc(string $logo): string
    {
        $logo = trim($logo);
        if ($logo === '') {
            return '';
        }
        if (str_starts_with($logo, 'uploads/partner/') && !str_contains($logo, '..')) {
            return $logo;
        }
        return prtValidHttpUrl($logo);
    }
}

if (!function_exists('prtHandleLogoUpload')) {
    /**
     * Logo-Upload prüfen + speichern wie bei den Wall-Bildern:
     * JPG/PNG/GIF/WebP per getimagesize, max. 2 MB, Zufallsname,
     * uploads/partner/ (+ .htaccess gegen Skript-Ausführung).
     * Rückgabe ['ok'=>true,'path'=>'uploads/partner/…'] (path '' = keine
     * Datei gewählt) oder ['ok'=>false,'error'=>'…'].
     */
    function prtHandleLogoUpload(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['ok' => true, 'path' => ''];
        }
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => 'Der Logo-Upload ist fehlgeschlagen.'];
        }
        if ((int) ($file['size'] ?? 0) > 2 * 1024 * 1024) {
            return ['ok' => false, 'error' => 'Das Logo darf höchstens 2 MB groß sein.'];
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return ['ok' => false, 'error' => 'Der Logo-Upload ist fehlgeschlagen.'];
        }
        $info = @getimagesize($tmp);
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
        if ($info === false || !isset($allowed[$info['mime']])) {
            return ['ok' => false, 'error' => 'Nur Bilder als JPG, PNG, GIF oder WebP sind als Logo erlaubt.'];
        }
        $root = dirname(__DIR__, 2);
        $dir = $root . '/uploads/partner';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return ['ok' => false, 'error' => 'Der Upload-Ordner konnte nicht angelegt werden.'];
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents(
                $dir . '/.htaccess',
                "# Partner-Logos — keine Skripte ausführen, nur Bilder.\n"
                . "php_flag engine off\nOptions -ExecCGI -Indexes\n"
                . "<FilesMatch \"\\.(php[0-9]*|phtml|phar|cgi|pl|py|rb|sh|html?|js|shtml|exe|com|bat|htaccess)$\">\n"
                . "  Require all denied\n</FilesMatch>\n"
            );
        }
        $name = 'partner_' . bin2hex(random_bytes(8)) . '.' . $allowed[$info['mime']];
        if (!@move_uploaded_file($tmp, $dir . '/' . $name)) {
            return ['ok' => false, 'error' => 'Das Logo konnte nicht gespeichert werden.'];
        }
        return ['ok' => true, 'path' => 'uploads/partner/' . $name];
    }
}

if (!function_exists('prtDeleteLogoFile')) {
    /** Hochgeladene Logo-Datei löschen (nur aus uploads/partner/). */
    function prtDeleteLogoFile(string $logo): void
    {
        if (!str_starts_with($logo, 'uploads/partner/') || str_contains($logo, '..')) {
            return;
        }
        $file = dirname(__DIR__, 2) . '/' . $logo;
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

if (!function_exists('prtPartners')) {
    /** Partner laden (nur aktive oder alle), sortiert. */
    function prtPartners(bool $onlyActive, string $category = ''): array
    {
        try {
            prtEnsureTable();
            $sql = 'SELECT * FROM {plugin_partner} WHERE 1 = 1';
            $params = [];
            if ($onlyActive) {
                $sql .= ' AND active = 1';
            }
            if ($category !== '') {
                $sql .= ' AND category = :c';
                $params[':c'] = $category;
            }
            $sql .= ' ORDER BY sort_order ASC, id ASC';
            $stmt = getPDO()->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll();
        } catch (Throwable $ex) {
            return [];
        }
    }
}

if (!function_exists('prtCategories')) {
    /** Kategorien aktiver Partner (für den Filter). */
    function prtCategories(): array
    {
        try {
            prtEnsureTable();
            $stmt = getPDO()->query(
                'SELECT DISTINCT category FROM {plugin_partner} '
                . 'WHERE active = 1 AND category <> \'\' ORDER BY category ASC'
            );
            return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $ex) {
            return [];
        }
    }
}

if (!function_exists('prtCurrentMemberId')) {
    /**
     * ID des eingeloggten Mitglieds oder 0. Eigene Prüfung über
     * Session + DB, weil das Plugin schon beim Laden von
     * includes/functions.php läuft (currentMember() gibt es dann
     * noch nicht).
     */
    function prtCurrentMemberId(): int
    {
        $memberId = (int) ($_SESSION['member_id'] ?? 0);
        if ($memberId <= 0) {
            return 0;
        }
        try {
            $recordId = (int) ($_SESSION['session_record_member'] ?? 0);
            if ($recordId > 0) {
                $stmt = getPDO()->prepare('SELECT COUNT(*) FROM {user_sessions} WHERE id = :id AND user_type = \'member\'');
                $stmt->execute([':id' => $recordId]);
                if ((int) $stmt->fetchColumn() === 0) {
                    return 0;
                }
            }
            $stmt = getPDO()->prepare('SELECT COUNT(*) FROM {members} WHERE id = :id AND status = \'active\'');
            $stmt->execute([':id' => $memberId]);
            return (int) $stmt->fetchColumn() > 0 ? $memberId : 0;
        } catch (Throwable $ex) {
            return 0;
        }
    }
}

if (!function_exists('prtCanViewPage')) {
    function prtCanViewPage(): bool
    {
        if (prtSetting('page_visibility') !== 'members') {
            return true;
        }
        return prtCurrentMemberId() > 0 || !empty($_SESSION['admin_id']);
    }
}

if (!function_exists('prtClickUrl')) {
    function prtClickUrl(int $id): string
    {
        return 'index.php?partner-seiten=1&klick=' . $id;
    }
}

if (!function_exists('prtCss')) {
    function prtCss(): string
    {
        return <<<'CSS'
<style>
.prt-widget,.prt-page{box-sizing:border-box;max-width:1100px;margin:16px auto;width:calc(100% - 32px)}
.prt-card{background:var(--card,#fff);color:var(--text,inherit);border:1px solid var(--line,rgba(100,116,139,.35));border-radius:16px;padding:18px 20px;box-shadow:0 4px 24px rgba(15,23,42,.06)}
.prt-card h2{margin:0 0 8px;font-size:19px}
.prt-strip{display:flex;flex-wrap:wrap;gap:14px;align-items:center;margin-top:10px}
.prt-strip a{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:6px 10px;border:1px solid var(--line,rgba(100,116,139,.35));border-radius:12px;text-decoration:none;color:inherit;font-weight:700;max-width:100%;box-sizing:border-box}
.prt-strip img{max-height:44px;max-width:160px;width:auto;height:auto;object-fit:contain}
.prt-filter{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0}
.prt-filter a{padding:6px 14px;border:1px solid var(--line,rgba(100,116,139,.35));border-radius:999px;text-decoration:none;color:inherit}
.prt-filter a.prt-active{background:var(--accent,#2563EB);color:#fff;border-color:transparent}
.prt-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px;margin:16px 0;padding:0;list-style:none}
.prt-partner{background:var(--card,#fff);border:1px solid var(--line,rgba(100,116,139,.35));border-radius:14px;padding:16px;box-sizing:border-box;min-width:0;display:flex;flex-direction:column;gap:8px}
.prt-partner-logo{display:flex;align-items:center;min-height:56px}
.prt-partner-logo img{max-height:56px;max-width:100%;width:auto;height:auto;object-fit:contain}
.prt-partner-name{font-weight:800;font-size:17px;overflow-wrap:anywhere}
.prt-partner-cat{font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--muted,inherit)}
.prt-partner-desc{color:var(--muted,inherit);line-height:1.55;overflow-wrap:anywhere;flex:1}
.prt-partner-link{font-weight:700}
@media (max-width:480px){.prt-widget,.prt-page{width:calc(100% - 20px)}.prt-card{padding:14px}.prt-grid{grid-template-columns:1fr}.prt-strip img{max-width:120px}}
</style>
CSS;
    }
}

if (!function_exists('prtWidgetHtml')) {
    /** Logo-Leiste auf der Startseite. */
    function prtWidgetHtml(): string
    {
        if (prtSetting('widget_on') !== '1') {
            return '';
        }
        if (!prtCanViewPage()) {
            return '';
        }
        $max = max(1, min(50, (int) prtSetting('widget_max')));
        $partners = array_slice(prtPartners(true), 0, $max);
        if ($partners === []) {
            return '';
        }
        $html = prtCss()
            . '<section class="prt-widget" aria-label="Partner-Seiten"><div class="prt-card">'
            . '<h2>🤝 Partner-Seiten</h2><div class="prt-strip">';
        foreach ($partners as $partner) {
            $logo = prtLogoSrc((string) $partner['logo']);
            $html .= '<a href="' . prtEsc(prtClickUrl((int) $partner['id'])) . '" target="_blank" '
                . 'rel="noopener sponsored" title="' . prtEsc((string) $partner['name']) . '">';
            $html .= $logo !== ''
                ? '<img src="' . prtEsc($logo) . '" alt="' . prtEsc((string) $partner['name']) . '" loading="lazy">'
                : prtEsc((string) $partner['name']);
            $html .= '</a>';
        }
        $html .= '</div><p style="margin:12px 0 0"><a href="index.php?partner-seiten=1">Alle Partner ansehen →</a></p>'
            . '</div></section>';
        return $html;
    }
}

if (!function_exists('prtPageHtml')) {
    /** Partnerseite mit Kategorie-Filter und Karten. */
    function prtPageHtml(): string
    {
        $categories = prtCategories();
        $selected = trim((string) ($_GET['kategorie'] ?? ''));
        if ($selected !== '' && !in_array($selected, $categories, true)) {
            $selected = '';
        }
        $partners = prtPartners(true, $selected);
        $html = prtCss()
            . '<section class="prt-page" aria-label="Partner-Seiten"><div class="prt-card">'
            . '<h2>🤝 Partner-Seiten</h2>'
            . '<p style="margin:0;color:var(--muted,inherit)">Seiten und Communities, mit denen wir '
            . 'zusammenarbeiten oder die wir empfehlen.</p>';
        if ($categories !== []) {
            $html .= '<nav class="prt-filter" aria-label="Kategorien">'
                . '<a href="index.php?partner-seiten=1"' . ($selected === '' ? ' class="prt-active"' : '') . '>Alle</a>';
            foreach ($categories as $category) {
                $html .= '<a href="index.php?partner-seiten=1&amp;kategorie=' . prtEsc(urlencode($category)) . '"'
                    . ($selected === $category ? ' class="prt-active"' : '') . '>'
                    . prtEsc($category) . '</a>';
            }
            $html .= '</nav>';
        }
        $html .= '</div>';
        if ($partners === []) {
            $html .= '<div class="prt-card" style="margin-top:12px"><p style="margin:0">'
                . ($selected !== ''
                    ? 'In dieser Kategorie gibt es noch keine Partner.'
                    : 'Es sind noch keine Partner eingetragen.')
                . '</p></div>';
        } else {
            $html .= '<ul class="prt-grid">';
            foreach ($partners as $partner) {
                $logo = prtLogoSrc((string) $partner['logo']);
                $html .= '<li class="prt-partner">';
                if ($logo !== '') {
                    $html .= '<div class="prt-partner-logo"><img src="' . prtEsc($logo)
                        . '" alt="Logo von ' . prtEsc((string) $partner['name']) . '" loading="lazy"></div>';
                }
                if (trim((string) $partner['category']) !== '') {
                    $html .= '<div class="prt-partner-cat">' . prtEsc((string) $partner['category']) . '</div>';
                }
                $html .= '<div class="prt-partner-name">' . prtEsc((string) $partner['name']) . '</div>';
                if (trim((string) $partner['description']) !== '') {
                    $html .= '<p class="prt-partner-desc">' . nl2br(prtEsc((string) $partner['description'])) . '</p>';
                }
                $html .= '<a class="prt-partner-link" href="' . prtEsc(prtClickUrl((int) $partner['id'])) . '" '
                    . 'target="_blank" rel="noopener sponsored">Seite besuchen ↗</a></li>';
            }
            $html .= '</ul>';
        }
        $html .= '</section>';
        return $html;
    }
}

if (!function_exists('prtInject')) {
    /** Output-Buffer: Partnerseite einbauen bzw. Startseiten-Widget. */
    function prtInject(string $html): string
    {
        try {
            if (!str_contains($html, '</html>') || !str_contains($html, '<body')) {
                return $html; // AJAX/JSON unverändert durchlassen.
            }
            if (isset($_GET['partner-seiten'])) {
                if (!prtCanViewPage()) {
                    return $html; // Gäste wurden schon vorher umgeleitet.
                }
                $headerEnd = strpos($html, '</header>');
                $footerStart = strpos($html, '<footer');
                if ($headerEnd === false || $footerStart === false || $footerStart <= $headerEnd) {
                    return $html;
                }
                $head = substr($html, 0, $headerEnd + strlen('</header>'));
                $head = preg_replace('/<title>.*?<\/title>/s', '<title>Partner-Seiten</title>', $head, 1) ?? $head;
                return $head . '<main>' . prtPageHtml() . '</main>' . substr($html, $footerStart);
            }
            $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
            if (basename($script) === 'index.php') {
                $widget = prtWidgetHtml();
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

if (!function_exists('prtRenderAdminPage')) {
    /** Pflege + Einstellungen (Admin → Plugin Manager). */
    function prtRenderAdminPage(): void
    {
        prtEnsureTable();
        $msg = '';
        $err = '';
        $editId = max(0, (int) ($_GET['bearbeiten'] ?? 0));

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (function_exists('csrf_check')) {
                csrf_check();
            }
            $action = (string) ($_POST['prt_aktion'] ?? '');
            try {
                if ($action === 'einstellungen') {
                    prtSetSetting('widget_on', isset($_POST['widget_on']) ? '1' : '0');
                    prtSetSetting(
                        'page_visibility',
                        (($_POST['page_visibility'] ?? '') === 'members') ? 'members' : 'public'
                    );
                    prtSetSetting('widget_max', (string) max(1, min(50, (int) ($_POST['widget_max'] ?? 8))));
                    if (function_exists('auditLog')) {
                        auditLog('plugin_einstellungen', 'Plugin „Partner-Seiten": Einstellungen gespeichert.');
                    }
                    $msg = 'Einstellungen gespeichert.';
                } elseif ($action === 'speichern') {
                    $id = max(0, (int) ($_POST['id'] ?? 0));
                    $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 120);
                    $url = prtValidHttpUrl((string) ($_POST['url'] ?? ''));
                    $description = mb_substr(trim((string) ($_POST['description'] ?? '')), 0, 500);
                    $category = mb_substr(trim((string) ($_POST['category'] ?? '')), 0, 60);
                    $sortOrder = max(-9999, min(9999, (int) ($_POST['sort_order'] ?? 0)));
                    $active = isset($_POST['active']) ? 1 : 0;
                    $logoUrlRaw = trim((string) ($_POST['logo_url'] ?? ''));
                    $logoUrl = $logoUrlRaw === '' ? '' : prtValidHttpUrl($logoUrlRaw);
                    if ($name === '') {
                        $err = 'Bitte einen Namen für den Partner angeben.';
                    } elseif ($url === '') {
                        $err = 'Die Partner-URL ist ungültig — erlaubt sind nur http/https-URLs.';
                    } elseif ($logoUrlRaw !== '' && $logoUrl === '') {
                        $err = 'Die Logo-URL ist ungültig — erlaubt sind nur http/https-URLs.';
                    } else {
                        $existing = null;
                        if ($id > 0) {
                            $stmt = getPDO()->prepare('SELECT * FROM {plugin_partner} WHERE id = :id');
                            $stmt->execute([':id' => $id]);
                            $existing = $stmt->fetch() ?: null;
                            if ($existing === null) {
                                $err = 'Partner nicht gefunden.';
                            }
                        }
                        if ($err === '') {
                            $logo = $existing !== null ? (string) $existing['logo'] : '';
                            if (isset($_FILES['logo_datei']) && is_array($_FILES['logo_datei'])) {
                                $upload = prtHandleLogoUpload($_FILES['logo_datei']);
                                if (!$upload['ok']) {
                                    $err = (string) $upload['error'];
                                } elseif ($upload['path'] !== '') {
                                    prtDeleteLogoFile($logo);
                                    $logo = (string) $upload['path'];
                                }
                            }
                            if ($err === '' && $logoUrl !== '') {
                                prtDeleteLogoFile($logo);
                                $logo = $logoUrl;
                            }
                            if ($err === '' && isset($_POST['logo_entfernen'])) {
                                prtDeleteLogoFile($logo);
                                $logo = '';
                            }
                        }
                        if ($err === '') {
                            if ($id > 0) {
                                getPDO()->prepare(
                                    'UPDATE {plugin_partner} SET name = :n, url = :u, logo = :l, '
                                    . 'description = :d, category = :c, sort_order = :s, active = :a WHERE id = :id'
                                )->execute([
                                    ':n' => $name, ':u' => $url, ':l' => $logo, ':d' => $description,
                                    ':c' => $category, ':s' => $sortOrder, ':a' => $active, ':id' => $id,
                                ]);
                                $msg = 'Partner „' . $name . '" gespeichert.';
                            } else {
                                getPDO()->prepare(
                                    'INSERT INTO {plugin_partner} (name, url, logo, description, category, sort_order, active) '
                                    . 'VALUES (:n, :u, :l, :d, :c, :s, :a)'
                                )->execute([
                                    ':n' => $name, ':u' => $url, ':l' => $logo, ':d' => $description,
                                    ':c' => $category, ':s' => $sortOrder, ':a' => $active,
                                ]);
                                $msg = 'Partner „' . $name . '" angelegt.';
                            }
                            if (function_exists('auditLog')) {
                                auditLog('plugin_einstellungen', 'Plugin „Partner-Seiten": Partner „' . $name . '" gespeichert.');
                            }
                            $editId = 0;
                        }
                    }
                } elseif ($action === 'loeschen') {
                    $id = max(0, (int) ($_POST['id'] ?? 0));
                    $stmt = getPDO()->prepare('SELECT name, logo FROM {plugin_partner} WHERE id = :id');
                    $stmt->execute([':id' => $id]);
                    $row = $stmt->fetch();
                    if ($row !== false) {
                        prtDeleteLogoFile((string) $row['logo']);
                        getPDO()->prepare('DELETE FROM {plugin_partner} WHERE id = :id')->execute([':id' => $id]);
                        if (function_exists('auditLog')) {
                            auditLog('plugin_einstellungen', 'Plugin „Partner-Seiten": Partner „' . (string) $row['name'] . '" gelöscht.');
                        }
                        $msg = 'Partner „' . (string) $row['name'] . '" gelöscht.';
                    }
                } elseif ($action === 'verschieben') {
                    $id = max(0, (int) ($_POST['id'] ?? 0));
                    $direction = (($_POST['richtung'] ?? '') === 'hoch') ? -1 : 1;
                    $partners = prtPartners(false);
                    $index = null;
                    foreach ($partners as $i => $partner) {
                        if ((int) $partner['id'] === $id) {
                            $index = $i;
                            break;
                        }
                    }
                    if ($index !== null) {
                        $swap = $index + $direction;
                        if ($swap >= 0 && $swap < count($partners)) {
                            // Reihenfolge als 10, 20, 30 … neu vergeben,
                            // dann die beiden Einträge tauschen.
                            $order = array_map(static fn(array $p): int => (int) $p['id'], $partners);
                            [$order[$index], $order[$swap]] = [$order[$swap], $order[$index]];
                            foreach ($order as $pos => $partnerId) {
                                getPDO()->prepare('UPDATE {plugin_partner} SET sort_order = :s WHERE id = :id')
                                    ->execute([':s' => ($pos + 1) * 10, ':id' => $partnerId]);
                            }
                            $msg = 'Reihenfolge gespeichert.';
                        }
                    }
                }
            } catch (Throwable $ex) {
                $err = 'Speichern fehlgeschlagen. Bitte Eingaben prüfen und erneut versuchen.';
            }
        }

        $partners = prtPartners(false);
        $edit = null;
        if ($editId > 0) {
            foreach ($partners as $partner) {
                if ((int) $partner['id'] === $editId) {
                    $edit = $partner;
                    break;
                }
            }
        }
        $check = static fn(string $key): string => prtSetting($key) === '1' ? ' checked' : '';
        $csrf = function_exists('csrf_token') ? csrf_token() : '';

        admin_page_start('Plugin: Partner-Seiten', 'plugins', [
            'subtitle' => 'Partner mit Logo, Beschreibung und Kategorie. Partnerseite: index.php?partner-seiten=1',
        ]);
        if ($msg !== '') {
            echo '<p class="alert">' . prtEsc($msg) . '</p>';
        }
        if ($err !== '') {
            echo '<p class="alert alert-error">' . prtEsc($err) . '</p>';
        }
        ?>
<div class="card">
  <h2>Partner (<?php echo count($partners); ?>)</h2>
  <?php if ($partners === []): ?><p class="muted">Noch keine Partner angelegt — unten den ersten anlegen.</p>
  <?php else: ?>
  <div class="table-wrap"><table class="admin-table">
    <thead><tr><th>Logo</th><th>Name</th><th>Kategorie</th><th>Sortierung</th><th>Klicks</th><th>Status</th><th>Aktionen</th></tr></thead>
    <tbody>
    <?php foreach ($partners as $partner): $logo = prtLogoSrc((string) $partner['logo']); ?>
      <tr>
        <td><?php if ($logo !== ''): ?><img src="<?php echo prtEsc(str_starts_with($logo, 'uploads/') ? '../' . $logo : $logo); ?>" alt="" style="max-height:36px;max-width:90px;object-fit:contain"><?php else: ?>—<?php endif; ?></td>
        <td><strong><?php echo prtEsc((string) $partner['name']); ?></strong><br>
            <span class="muted small"><?php echo prtEsc((string) $partner['url']); ?></span></td>
        <td><?php echo prtEsc((string) $partner['category'] !== '' ? (string) $partner['category'] : '—'); ?></td>
        <td><?php echo (int) $partner['sort_order']; ?></td>
        <td><?php echo (int) $partner['clicks']; ?></td>
        <td><?php echo (int) $partner['active'] === 1 ? '✅ aktiv' : '⏸ inaktiv'; ?></td>
        <td>
          <a class="btn btn-small btn-ghost" href="plugin.php?plugin=partner-seiten&amp;bearbeiten=<?php echo (int) $partner['id']; ?>">Bearbeiten</a>
          <form method="post" action="" style="display:inline">
            <input type="hidden" name="csrf_token" value="<?php echo prtEsc($csrf); ?>">
            <input type="hidden" name="prt_aktion" value="verschieben">
            <input type="hidden" name="id" value="<?php echo (int) $partner['id']; ?>">
            <button class="btn btn-small btn-ghost" type="submit" name="richtung" value="hoch" aria-label="Nach oben">↑</button>
            <button class="btn btn-small btn-ghost" type="submit" name="richtung" value="runter" aria-label="Nach unten">↓</button>
          </form>
          <form method="post" action="" style="display:inline" onsubmit="return confirm('Partner wirklich löschen?')">
            <input type="hidden" name="csrf_token" value="<?php echo prtEsc($csrf); ?>">
            <input type="hidden" name="prt_aktion" value="loeschen">
            <input type="hidden" name="id" value="<?php echo (int) $partner['id']; ?>">
            <button class="btn btn-small btn-ghost" type="submit">Löschen</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<form method="post" action="" class="form-block" enctype="multipart/form-data">
  <input type="hidden" name="csrf_token" value="<?php echo prtEsc($csrf); ?>">
  <input type="hidden" name="prt_aktion" value="speichern">
  <input type="hidden" name="id" value="<?php echo $edit !== null ? (int) $edit['id'] : 0; ?>">
  <div class="card">
    <h2><?php echo $edit !== null ? 'Partner bearbeiten' : 'Neuen Partner anlegen'; ?></h2>
    <label>Name <input type="text" name="name" maxlength="120" required
      value="<?php echo prtEsc($edit !== null ? (string) $edit['name'] : ''); ?>"></label>
    <label>URL <span class="muted small">(nur http/https)</span>
      <input type="url" name="url" maxlength="500" required placeholder="https://…"
      value="<?php echo prtEsc($edit !== null ? (string) $edit['url'] : ''); ?>"></label>
    <label>Beschreibung <textarea name="description" rows="3" maxlength="500"><?php echo prtEsc($edit !== null ? (string) $edit['description'] : ''); ?></textarea></label>
    <label>Kategorie <span class="muted small">(optional, z. B. Community, Streaming, Tools — erscheint als Filter)</span>
      <input type="text" name="category" maxlength="60"
      value="<?php echo prtEsc($edit !== null ? (string) $edit['category'] : ''); ?>"></label>
    <label>Logo hochladen <span class="muted small">(JPG, PNG, GIF oder WebP, max. 2 MB)</span>
      <input type="file" name="logo_datei" accept="image/jpeg,image/png,image/gif,image/webp"></label>
    <label>oder Logo-URL <span class="muted small">(nur http/https; leer lassen = bisheriges Logo behalten)</span>
      <input type="url" name="logo_url" maxlength="500" placeholder="https://…/logo.png"></label>
    <?php if ($edit !== null && prtLogoSrc((string) $edit['logo']) !== ''): ?>
    <p class="muted small">Aktuelles Logo: <code><?php echo prtEsc((string) $edit['logo']); ?></code></p>
    <label><input type="checkbox" name="logo_entfernen" value="1"> Logo entfernen</label>
    <?php endif; ?>
    <label>Sortierung <span class="muted small">(kleinere Zahl = weiter vorne; ↑/↓ in der Liste geht auch)</span>
      <input type="number" name="sort_order" min="-9999" max="9999"
      value="<?php echo $edit !== null ? (int) $edit['sort_order'] : 0; ?>"></label>
    <label><input type="checkbox" name="active" value="1"<?php echo ($edit === null || (int) $edit['active'] === 1) ? ' checked' : ''; ?>>
      Aktiv <span class="muted small">(auf Partnerseite und in der Logo-Leiste sichtbar)</span></label>
  </div>
  <button class="btn" type="submit"><?php echo $edit !== null ? 'Partner speichern' : 'Partner anlegen'; ?></button>
  <?php if ($edit !== null): ?><a class="btn btn-ghost" href="plugin.php?plugin=partner-seiten">Abbrechen</a><?php endif; ?>
</form>
<form method="post" action="" class="form-block">
  <input type="hidden" name="csrf_token" value="<?php echo prtEsc($csrf); ?>">
  <input type="hidden" name="prt_aktion" value="einstellungen">
  <div class="card">
    <h2>Einstellungen</h2>
    <label><input type="checkbox" name="widget_on" value="1"<?php echo $check('widget_on'); ?>>
      Logo-Leiste auf der Startseite anzeigen</label>
    <label>Partnerseite sichtbar für
      <select name="page_visibility">
        <option value="public"<?php echo prtSetting('page_visibility') !== 'members' ? ' selected' : ''; ?>>Alle (öffentlich)</option>
        <option value="members"<?php echo prtSetting('page_visibility') === 'members' ? ' selected' : ''; ?>>Nur eingeloggte Mitglieder</option>
      </select></label>
    <label>Max. Logos in der Startseiten-Leiste
      <input type="number" name="widget_max" min="1" max="50" value="<?php echo prtEsc(prtSetting('widget_max')); ?>"></label>
  </div>
  <button class="btn" type="submit">Einstellungen speichern</button>
</form>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
        <?php
        admin_page_end();
    }
}

// --- Einstieg -------------------------------------------------------------
$prtScript = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$prtIsAdminPluginPage = str_ends_with($prtScript, '/admin/plugin.php')
    && (($GLOBALS['pluginSlug'] ?? '') === prtSlug())
    && function_exists('admin_page_start');
if ($prtIsAdminPluginPage) {
    if (empty($GLOBALS['prt_admin_rendered'])) {
        $GLOBALS['prt_admin_rendered'] = true;
        prtRenderAdminPage();
    }
    return;
}

if (PHP_SAPI !== 'cli'
    && !str_contains($prtScript, '/admin/')
    && !str_contains($prtScript, '/install/')) {
    if (isset($_GET['partner-seiten'])) {
        // Klickzähler: zählen, dann zum Partner weiterleiten.
        if (isset($_GET['klick'])) {
            $prtId = max(0, (int) $_GET['klick']);
            $prtTarget = '';
            try {
                prtEnsureTable();
                $stmt = getPDO()->prepare('SELECT url FROM {plugin_partner} WHERE id = :id AND active = 1');
                $stmt->execute([':id' => $prtId]);
                $prtTarget = prtValidHttpUrl((string) ($stmt->fetchColumn() ?: ''));
                if ($prtTarget !== '') {
                    getPDO()->prepare('UPDATE {plugin_partner} SET clicks = clicks + 1 WHERE id = :id')
                        ->execute([':id' => $prtId]);
                }
            } catch (Throwable $ex) {
                $prtTarget = '';
            }
            if ($prtTarget !== '') {
                header('Location: ' . $prtTarget, true, 302);
                exit;
            }
            header('Location: index.php?partner-seiten=1');
            exit;
        }
        if (!prtCanViewPage()) {
            header('Location: login.php?next=' . urlencode('index.php?partner-seiten=1'));
            exit;
        }
    }
    if (empty($GLOBALS['prt_buffer_started'])) {
        $GLOBALS['prt_buffer_started'] = true;
        ob_start('prtInject');
    }
}
