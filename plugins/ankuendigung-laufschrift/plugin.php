<?php
// Ankündigungs-Banner & Laufschrift (Plugin, v1.0.0) — wie bei
// test.srv-src.de (Primetime Network): Laufschrift (Ticker) als
// Verlaufs-Balken ganz oben auf jeder Seite + Ankündigungs-Banner
// unter dem Header. Einstellungen: Admin → Plugin Manager →
// „Ankündigungs-Banner & Laufschrift" → Einstellungen.
// Hinweis: Die Seite hat zusätzlich ein Kern-Ankündigungs-Banner
// (Admin → Ankündigungen) und den Feature-Schalter „Ankündigungs-
// Leiste" (broadcast_ticker). Sind beide an, erscheinen beide —
// dann am besten die Kern-Variante ausschalten.
//
// Technik: Das Plugin hängt sich per Output-Buffer in die fertige
// Seite ein (Ticker direkt nach <body>, Banner nach </header>),
// deshalb sind keine Kern-Dateien nötig. Die Einstellungs-Seite
// läuft über admin/plugin.php?plugin=ankuendigung-laufschrift
// (dort wird diese Datei ein zweites Mal eingebunden — alle
// Funktionen sind deshalb gegen Doppel-Definition abgesichert).
declare(strict_types=1);

if (!function_exists('alSlug')) {
    function alSlug(): string
    {
        return 'ankuendigung-laufschrift';
    }
}

if (!function_exists('alDefaults')) {
    /** Standard-Einstellungen (werden genutzt, solange nichts gespeichert ist). */
    function alDefaults(): array
    {
        return [
            'ticker_on' => '1',
            'ticker_messages' => "🎉 Willkommen in der Community!\n📅 Community-Abend am 19.12. – jetzt anmelden!\n💬 Schreib was in die Shoutbox!",
            'ticker_speed' => 'normal',
            'ticker_guests' => '1',
            'banner_on' => '1',
            'banner_title' => 'Willkommen bei rusher2510!',
            'banner_text' => 'Gaming, Coding & Streaming – werde Mitglied und sei bei Wall, Forum, Squads und Events dabei.',
            'banner_link_text' => 'Mitglied werden',
            'banner_link_url' => 'registrieren.php',
            'banner_color' => 'gradient',
            'banner_guests' => '1',
            'banner_dismissible' => '1',
            'banner_dismiss_days' => '7',
        ];
    }
}

if (!function_exists('alSetting')) {
    function alSetting(string $key): string
    {
        $defaults = alDefaults();
        $default = $defaults[$key] ?? '';
        if (function_exists('pluginSetting')) {
            return pluginSetting(alSlug(), $key, $default);
        }
        if (function_exists('setting')) {
            return setting('plugin_' . alSlug() . '_' . $key, $default);
        }
        return $default;
    }
}

if (!function_exists('alSetSetting')) {
    function alSetSetting(string $key, string $value): void
    {
        if (function_exists('pluginSetSetting')) {
            pluginSetSetting(alSlug(), $key, $value);
        } elseif (function_exists('setSetting')) {
            setSetting('plugin_' . alSlug() . '_' . $key, $value);
        }
    }
}

if (!function_exists('alEsc')) {
    function alEsc(string $value): string
    {
        return function_exists('e')
            ? e($value)
            : htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('alIsLoggedIn')) {
    /** Mitglied oder Panel-Admin eingeloggt? (Gäste = false.) */
    function alIsLoggedIn(): bool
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

if (!function_exists('alValidLinkUrl')) {
    /** Nur http/https oder relative Links (kein javascript:, kein //host). */
    function alValidLinkUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }
        if (str_starts_with($url, '//') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1) {
            return '';
        }
        return $url;
    }
}

if (!function_exists('alBannerHash')) {
    /** Ändert sich Titel/Text/Link, erscheint das Banner wieder. */
    function alBannerHash(): string
    {
        return substr(hash('sha256', alSetting('banner_title') . '|' . alSetting('banner_text') . '|' . alSetting('banner_link_url')), 0, 16);
    }
}

if (!function_exists('alCss')) {
    function alCss(): string
    {
        return <<<'CSS'
<style>
.al-ticker{height:45px;overflow:hidden;background:linear-gradient(90deg,#7C3AED,#2563EB,#06B6D4);color:#fff;display:flex;align-items:center;position:relative;z-index:60}
.al-ticker-track{display:flex;white-space:nowrap;will-change:transform;animation:al-scroll var(--al-duration,35s) linear infinite}
.al-ticker:hover .al-ticker-track{animation-play-state:paused}
.al-ticker-content{padding-right:3rem;font-size:15px;font-weight:600;line-height:45px}
@keyframes al-scroll{from{transform:translateX(0)}to{transform:translateX(-50%)}}
.al-banner{margin:16px auto;max-width:1100px;width:calc(100% - 32px);box-sizing:border-box;border-radius:16px;padding:18px 52px 18px 20px;color:#fff;position:relative;box-shadow:0 4px 24px rgba(15,23,42,.12)}
.al-banner-gradient{background:linear-gradient(90deg,#7C3AED,#2563EB,#06B6D4)}
.al-banner-blue{background:#2563EB}
.al-banner-green{background:#16A34A}
.al-banner-orange{background:#EA580C}
.al-banner-red{background:#DC2626}
.al-banner-icon{font-size:22px;margin-right:8px;vertical-align:-3px}
.al-banner-title{font-size:19px;font-weight:800;display:inline}
.al-banner-text{margin:6px 0 0;font-size:15px;line-height:1.55}
.al-banner-btn{display:inline-block;margin-top:12px;background:#fff;color:#1E3A8A;font-weight:700;padding:9px 18px;border-radius:999px;text-decoration:none}
.al-banner-btn:hover{text-decoration:underline}
.al-banner-close{position:absolute;top:10px;right:12px;background:rgba(255,255,255,.18);border:0;color:#fff;width:32px;height:32px;border-radius:50%;font-size:17px;line-height:1;cursor:pointer}
.al-banner-close:hover{background:rgba(255,255,255,.35)}
@media (max-width:600px){.al-banner{padding:16px 48px 16px 16px}.al-banner-title{font-size:17px}}
@media (prefers-reduced-motion:reduce){.al-ticker{height:auto;min-height:45px}.al-ticker-track{animation:none;flex-wrap:wrap;white-space:normal}.al-ticker-content{line-height:1.5;padding:8px 16px}.al-ticker-content[aria-hidden="true"]{display:none}}
</style>
CSS;
    }
}

if (!function_exists('alTickerHtml')) {
    function alTickerHtml(): string
    {
        if (alSetting('ticker_on') !== '1') {
            return '';
        }
        if (alSetting('ticker_guests') !== '1' && !alIsLoggedIn()) {
            return '';
        }
        $messages = [];
        foreach (preg_split('/\r\n|\r|\n/', alSetting('ticker_messages')) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $messages[] = $line;
            }
        }
        if ($messages === []) {
            return '';
        }
        $text = implode(' • ', $messages) . ' • ';
        $durations = ['slow' => '60s', 'normal' => '35s', 'fast' => '18s'];
        $duration = $durations[alSetting('ticker_speed')] ?? '35s';
        $content = '<span class="al-ticker-content">' . alEsc($text) . '</span>';
        $dup = '<span class="al-ticker-content" aria-hidden="true">' . alEsc($text) . '</span>';
        return '<div class="al-ticker" role="marquee" aria-label="Ankündigungen" style="--al-duration:' . $duration . '">'
            . '<div class="al-ticker-track">' . $content . $dup . '</div></div>';
    }
}

if (!function_exists('alBannerHtml')) {
    function alBannerHtml(): string
    {
        if (alSetting('banner_on') !== '1') {
            return '';
        }
        if (alSetting('banner_guests') !== '1' && !alIsLoggedIn()) {
            return '';
        }
        $title = trim(alSetting('banner_title'));
        $text = trim(alSetting('banner_text'));
        if ($title === '' && $text === '') {
            return '';
        }
        $dismissible = alSetting('banner_dismissible') === '1';
        $hash = alBannerHash();
        if ($dismissible && ($_COOKIE['al_banner_dismissed'] ?? '') === $hash) {
            return '';
        }
        $colors = ['gradient', 'blue', 'green', 'orange', 'red'];
        $color = in_array(alSetting('banner_color'), $colors, true) ? alSetting('banner_color') : 'gradient';
        $linkText = trim(alSetting('banner_link_text'));
        $linkUrl = alValidLinkUrl(alSetting('banner_link_url'));
        $days = max(1, min(365, (int) alSetting('banner_dismiss_days')));

        $html = '<div class="al-banner al-banner-' . $color . '" role="region" aria-label="Ankündigung">';
        $html .= '<span class="al-banner-icon" aria-hidden="true">📣</span>';
        if ($title !== '') {
            $html .= '<span class="al-banner-title">' . alEsc($title) . '</span>';
        }
        if ($text !== '') {
            $html .= '<p class="al-banner-text">' . nl2br(alEsc($text)) . '</p>';
        }
        if ($linkText !== '' && $linkUrl !== '') {
            $external = preg_match('#^https?://#i', $linkUrl) === 1;
            $html .= '<a class="al-banner-btn" href="' . alEsc($linkUrl) . '"'
                . ($external ? ' target="_blank" rel="noopener"' : '') . '>' . alEsc($linkText) . '</a>';
        }
        if ($dismissible) {
            $html .= '<button type="button" class="al-banner-close" data-al-close data-al-hash="' . alEsc($hash)
                . '" data-al-days="' . $days . '" aria-label="Ankündigung schließen">×</button>';
            $html .= '<script>(function(){var b=document.querySelector("[data-al-close]");if(!b)return;'
                . 'b.addEventListener("click",function(){var d=parseInt(b.getAttribute("data-al-days"),10)||7;'
                . 'document.cookie="al_banner_dismissed="+b.getAttribute("data-al-hash")'
                . '";max-age="+(d*86400)+";path=/;SameSite=Lax";'
                . 'var p=b.closest(".al-banner");if(p)p.remove();});})();</script>';
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('alInject')) {
    /** Output-Buffer: Ticker nach <body>, Banner nach </header>. */
    function alInject(string $html): string
    {
        try {
            if (!str_contains($html, '</html>') || !str_contains($html, '<body')) {
                return $html;
            }
            $ticker = alTickerHtml();
            $banner = alBannerHtml();
            if ($ticker === '' && $banner === '') {
                return $html;
            }
            $css = alCss();
            if ($ticker !== '') {
                $html = preg_replace('/<body[^>]*>/i', '$0' . $css . $ticker, $html, 1) ?? $html;
                $css = '';
            }
            if ($banner !== '') {
                if (str_contains($html, '</header>')) {
                    $html = preg_replace('/<\/header>/i', '</header>' . $css . $banner, $html, 1) ?? $html;
                } else {
                    $html = preg_replace('/<body[^>]*>/i', '$0' . $css . $banner, $html, 1) ?? $html;
                }
            }
            return $html;
        } catch (Throwable $ex) {
            return $html;
        }
    }
}

if (!function_exists('alRenderAdminPage')) {
    /** Einstellungs-Seite (Admin → Plugin Manager → Einstellungen). */
    function alRenderAdminPage(): void
    {
        $msg = '';
        $err = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['al_einstellungen'] ?? '') === '1') {
            if (function_exists('csrf_check')) {
                csrf_check();
            }
            $colors = ['gradient', 'blue', 'green', 'orange', 'red'];
            $speeds = ['slow', 'normal', 'fast'];
            $linkUrl = alValidLinkUrl((string) ($_POST['banner_link_url'] ?? ''));
            if (trim((string) ($_POST['banner_link_url'] ?? '')) !== '' && $linkUrl === '') {
                $err = 'Der Banner-Link ist ungültig — erlaubt sind nur http/https-Links oder relative Links (z. B. registrieren.php). Er wurde nicht gespeichert.';
            }
            $values = [
                'ticker_on' => isset($_POST['ticker_on']) ? '1' : '0',
                'ticker_messages' => mb_substr(trim((string) ($_POST['ticker_messages'] ?? '')), 0, 2000),
                'ticker_speed' => in_array((string) ($_POST['ticker_speed'] ?? ''), $speeds, true) ? (string) $_POST['ticker_speed'] : 'normal',
                'ticker_guests' => isset($_POST['ticker_guests']) ? '1' : '0',
                'banner_on' => isset($_POST['banner_on']) ? '1' : '0',
                'banner_title' => mb_substr(trim((string) ($_POST['banner_title'] ?? '')), 0, 120),
                'banner_text' => mb_substr(trim((string) ($_POST['banner_text'] ?? '')), 0, 1000),
                'banner_link_text' => mb_substr(trim((string) ($_POST['banner_link_text'] ?? '')), 0, 60),
                'banner_link_url' => $linkUrl,
                'banner_color' => in_array((string) ($_POST['banner_color'] ?? ''), $colors, true) ? (string) $_POST['banner_color'] : 'gradient',
                'banner_guests' => isset($_POST['banner_guests']) ? '1' : '0',
                'banner_dismissible' => isset($_POST['banner_dismissible']) ? '1' : '0',
                'banner_dismiss_days' => (string) max(1, min(365, (int) ($_POST['banner_dismiss_days'] ?? 7))),
            ];
            foreach ($values as $key => $value) {
                alSetSetting($key, $value);
            }
            if (function_exists('auditLog')) {
                auditLog('plugin_einstellungen', 'Plugin „Ankündigungs-Banner & Laufschrift": Einstellungen gespeichert.');
            }
            $msg = 'Einstellungen gespeichert.';
        }

        $check = static fn(string $key): string => alSetting($key) === '1' ? ' checked' : '';
        $sel = static fn(string $key, string $value): string => alSetting($key) === $value ? ' selected' : '';
        $csrf = function_exists('csrf_token') ? csrf_token() : '';

        admin_page_start('Plugin: Ankündigungs-Banner & Laufschrift', 'plugins', [
            'subtitle' => 'Laufschrift oben auf jeder Seite und Ankündigungs-Banner unter dem Header – wie bei Primetime Network.',
        ]);
        if ($msg !== '') {
            echo '<p class="alert">' . alEsc($msg) . '</p>';
        }
        if ($err !== '') {
            echo '<p class="alert alert-error">' . alEsc($err) . '</p>';
        }
        ?>
<div class="card">
  <h2>⚠️ Hinweis zum Kern-Banner</h2>
  <p>Die Seite hat zusätzlich ein Kern-Ankündigungs-Banner (Admin → Ankündigungen) mit dem Feature-Schalter „Ankündigungs-Leiste". Sind Kern-Banner und dieses Plugin beide an, erscheinen beide. Am besten dann die Kern-Variante ausschalten.</p>
</div>
<form method="post" action="" class="form-block">
  <input type="hidden" name="csrf_token" value="<?php echo alEsc($csrf); ?>">
  <input type="hidden" name="al_einstellungen" value="1">
  <div class="card">
    <h2>Laufschrift (Ticker)</h2>
    <label><input type="checkbox" name="ticker_on" value="1"<?php echo $check('ticker_on'); ?>> Laufschrift anzeigen</label>
    <label>Nachrichten <span class="muted small">(eine pro Zeile, werden mit „ • " verbunden)</span>
      <textarea name="ticker_messages" rows="4"><?php echo alEsc(alSetting('ticker_messages')); ?></textarea></label>
    <label>Geschwindigkeit
      <select name="ticker_speed">
        <option value="slow"<?php echo $sel('ticker_speed', 'slow'); ?>>Langsam</option>
        <option value="normal"<?php echo $sel('ticker_speed', 'normal'); ?>>Normal</option>
        <option value="fast"<?php echo $sel('ticker_speed', 'fast'); ?>>Schnell</option>
      </select></label>
    <label><input type="checkbox" name="ticker_guests" value="1"<?php echo $check('ticker_guests'); ?>> Auch für Gäste sichtbar <span class="muted small">(aus = nur für eingeloggte Mitglieder)</span></label>
  </div>
  <div class="card">
    <h2>Ankündigungs-Banner</h2>
    <label><input type="checkbox" name="banner_on" value="1"<?php echo $check('banner_on'); ?>> Banner anzeigen</label>
    <label>Titel <input type="text" name="banner_title" maxlength="120" value="<?php echo alEsc(alSetting('banner_title')); ?>"></label>
    <label>Text <textarea name="banner_text" rows="3" maxlength="1000"><?php echo alEsc(alSetting('banner_text')); ?></textarea></label>
    <label>Button-Text <input type="text" name="banner_link_text" maxlength="60" value="<?php echo alEsc(alSetting('banner_link_text')); ?>"></label>
    <label>Button-Link <span class="muted small">(http/https oder relativ, z. B. registrieren.php)</span>
      <input type="text" name="banner_link_url" value="<?php echo alEsc(alSetting('banner_link_url')); ?>"></label>
    <label>Farbe
      <select name="banner_color">
        <option value="gradient"<?php echo $sel('banner_color', 'gradient'); ?>>Verlauf (Violett → Blau → Türkis)</option>
        <option value="blue"<?php echo $sel('banner_color', 'blue'); ?>>Blau</option>
        <option value="green"<?php echo $sel('banner_color', 'green'); ?>>Grün</option>
        <option value="orange"<?php echo $sel('banner_color', 'orange'); ?>>Orange</option>
        <option value="red"<?php echo $sel('banner_color', 'red'); ?>>Rot</option>
      </select></label>
    <label><input type="checkbox" name="banner_guests" value="1"<?php echo $check('banner_guests'); ?>> Auch für Gäste sichtbar <span class="muted small">(aus = nur für eingeloggte Mitglieder)</span></label>
    <label><input type="checkbox" name="banner_dismissible" value="1"<?php echo $check('banner_dismissible'); ?>> Besucher dürfen das Banner schließen</label>
    <label>Nach dem Schließen wieder anzeigen nach (Tage)
      <input type="number" name="banner_dismiss_days" min="1" max="365" value="<?php echo alEsc(alSetting('banner_dismiss_days')); ?>"></label>
  </div>
  <button class="btn" type="submit">Einstellungen speichern</button>
</form>
<div class="card">
  <h2>Vorschau</h2>
  <?php echo alCss(); ?>
  <?php echo alTickerHtml() !== '' ? alTickerHtml() : '<p class="muted">Laufschrift ist aus oder hat keine Nachrichten.</p>'; ?>
  <?php
    // Vorschau immer zeigen (auch wenn Cookie gesetzt ist): Cookie kurz ausblenden.
    $savedCookie = $_COOKIE['al_banner_dismissed'] ?? null;
    unset($_COOKIE['al_banner_dismissed']);
    $preview = alBannerHtml();
    if ($savedCookie !== null) {
        $_COOKIE['al_banner_dismissed'] = $savedCookie;
    }
    echo $preview !== '' ? $preview : '<p class="muted">Banner ist aus oder hat keinen Titel/Text.</p>';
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
$alScript = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$alIsAdminPluginPage = str_ends_with($alScript, '/admin/plugin.php')
    && (($GLOBALS['pluginSlug'] ?? '') === alSlug())
    && function_exists('admin_page_start');
if ($alIsAdminPluginPage) {
    if (empty($GLOBALS['al_admin_rendered'])) {
        $GLOBALS['al_admin_rendered'] = true;
        alRenderAdminPage();
    }
    return;
}

// Frontend: Output-Buffer registrieren (nicht im Admin-/Install-Bereich,
// nicht auf der CLI). AJAX-/JSON-Antworten enthalten kein </html> und
// werden vom Callback unverändert durchgelassen.
if (PHP_SAPI !== 'cli'
    && !str_contains($alScript, '/admin/')
    && !str_contains($alScript, '/install/')
    && empty($GLOBALS['al_buffer_started'])) {
    $GLOBALS['al_buffer_started'] = true;
    ob_start('alInject');
}
