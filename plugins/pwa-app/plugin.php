<?php
// PWA / App installieren (Plugin, v1.0.0) — macht die Seite als App
// installierbar (Progressive Web App): Web-App-Manifest, Service Worker
// mit Offline-Seite und „App installieren"-Button (Android/Chrome) bzw.
// Hinweis für iOS Safari („Teilen → Zum Home-Bildschirm").
// Einstellungen: Admin → Plugin Manager → „PWA / App installieren" →
// Einstellungen. Standardmäßig deaktiviert (Plugin Manager).
//
// Technik (keine Kern-Dateien nötig):
// - Manifest, Service Worker und Offline-Seite liefert das Plugin über
//   Routen auf der Startseite aus: /?pwa=manifest, /?pwa=sw,
//   /?pwa=offline. plugin.php wird auf jeder Frontend-Seite geladen
//   (includes/functions.php → loadActivePlugins), deshalb kann das
//   Plugin diese Aufrufe abfangen, bevor die Seite ausgegeben wird.
// - Der Service Worker liegt damit im Wurzelverzeichnis der Seite
//   (Skript-Pfad „/"), sein Geltungsbereich (Scope) ist also die ganze
//   Seite — ohne dass eine sw.js im Root abgelegt werden muss. Liegt
//   die Seite in einem Unterordner, ist der Scope dieser Unterordner.
// - Manifest-Link + Meta-Tags + Install-Button werden per Output-Buffer
//   in die fertige HTML-Seite eingesetzt (nur Frontend, nie im Admin-
//   oder Install-Bereich; JSON-/AJAX-Antworten bleiben unverändert).
//
// Cache-Sicherheit (wichtig): Der Service Worker speichert NIEMALS
// HTML-Seiten — weder Admin-Seiten noch eingeloggte Seiten. HTML läuft
// immer „network-first" (frisch vom Server), nur statische Dateien
// (CSS/JS/Bilder/Schriften) und die Offline-Seite landen im Cache.
// So kann kein Mitglied fremde oder veraltete eingeloggte Inhalte sehen.
//
// Voraussetzung: HTTPS (außer localhost) — sonst registrieren Browser
// keinen Service Worker und zeigen keinen Install-Button.
declare(strict_types=1);

if (!function_exists('pwaSlug')) {
    function pwaSlug(): string
    {
        return 'pwa-app';
    }
}

if (!function_exists('pwaVersion')) {
    function pwaVersion(): string
    {
        return '1.0.0';
    }
}

if (!function_exists('pwaDefaults')) {
    /** Standard-Einstellungen (solange nichts gespeichert ist). */
    function pwaDefaults(): array
    {
        $siteTitle = 'rusher2510';
        if (function_exists('setting')) {
            $siteTitle = trim(setting('site_title', $siteTitle)) ?: $siteTitle;
        }
        return [
            'app_name' => $siteTitle,
            'short_name' => mb_substr($siteTitle, 0, 12),
            'theme_color' => '#7C3AED',
            'background_color' => '#0F172A',
            'install_button' => '1',
            'reshow_days' => '14',
        ];
    }
}

if (!function_exists('pwaSetting')) {
    function pwaSetting(string $key): string
    {
        $defaults = pwaDefaults();
        $default = $defaults[$key] ?? '';
        if (function_exists('pluginSetting')) {
            return pluginSetting(pwaSlug(), $key, $default);
        }
        if (function_exists('setting')) {
            return setting('plugin_' . pwaSlug() . '_' . $key, $default);
        }
        return $default;
    }
}

if (!function_exists('pwaSetSetting')) {
    function pwaSetSetting(string $key, string $value): void
    {
        if (function_exists('pluginSetSetting')) {
            pluginSetSetting(pwaSlug(), $key, $value);
        } elseif (function_exists('setSetting')) {
            setSetting('plugin_' . pwaSlug() . '_' . $key, $value);
        }
    }
}

if (!function_exists('pwaEsc')) {
    function pwaEsc(string $value): string
    {
        return function_exists('e')
            ? e($value)
            : htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('pwaBasePath')) {
    /** Wurzel-Pfad der Seite mit Schrägstrich am Ende (z. B. „/" oder „/rusher/"). */
    function pwaBasePath(): string
    {
        $base = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
        return $base . '/';
    }
}

if (!function_exists('pwaColor')) {
    /** Nur gültige Hex-Farben (#RGB / #RRGGBB), sonst Standard Violett. */
    function pwaColor(string $key): string
    {
        $value = trim(pwaSetting($key));
        if (preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value) === 1) {
            return strtoupper($value);
        }
        return pwaDefaults()[$key] ?? '#7C3AED';
    }
}

if (!function_exists('pwaManifest')) {
    /** Web-App-Manifest als Array (wird als JSON ausgeliefert). */
    function pwaManifest(): array
    {
        $base = pwaBasePath();
        $name = trim(pwaSetting('app_name')) ?: pwaDefaults()['app_name'];
        $short = trim(pwaSetting('short_name')) ?: mb_substr($name, 0, 12);
        $description = '';
        if (function_exists('setting')) {
            $description = trim(setting('site_description', ''));
        }
        $manifest = [
            'name' => $name,
            'short_name' => $short,
            'lang' => 'de',
            'start_url' => $base,
            'scope' => $base,
            'display' => 'standalone',
            'orientation' => 'portrait-primary',
            'theme_color' => pwaColor('theme_color'),
            'background_color' => pwaColor('background_color'),
            'icons' => [
                ['src' => $base . 'assets/img/favicon.svg', 'sizes' => 'any', 'type' => 'image/svg+xml', 'purpose' => 'any'],
                ['src' => $base . 'plugins/pwa-app/assets/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $base . 'plugins/pwa-app/assets/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $base . 'plugins/pwa-app/assets/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ];
        if ($description !== '') {
            $manifest['description'] = mb_substr($description, 0, 200);
        }
        return $manifest;
    }
}

if (!function_exists('pwaServiceWorkerJs')) {
    /**
     * Service-Worker-Code. Cache-Name enthält Plugin-Version + einen
     * Hash der Einstellungen: Ändert der Admin Name/Farbe, bekommen
     * Besucher automatisch die neue Version (alte Caches werden beim
     * Aktivieren gelöscht).
     */
    function pwaServiceWorkerJs(): string
    {
        $base = pwaBasePath();
        $hash = substr(hash('sha256', json_encode(pwaManifest()) ?: ''), 0, 8);
        $cache = 'pwa-app-v' . pwaVersion() . '-' . $hash;
        $offline = $base . '?pwa=offline';
        $precache = [
            $offline,
            $base . 'assets/img/favicon.svg',
            $base . 'plugins/pwa-app/assets/icon-192.png',
            $base . 'plugins/pwa-app/assets/icon-512.png',
        ];
        $precacheJson = json_encode($precache, JSON_UNESCAPED_SLASHES) ?: '[]';
        $baseJson = json_encode($base, JSON_UNESCAPED_SLASHES) ?: '"/"';
        $offlineJson = json_encode($offline, JSON_UNESCAPED_SLASHES) ?: '"/"';
        $cacheJson = json_encode($cache) ?: '"pwa-app"';
        return <<<JS
// PWA / App installieren — Service Worker (Plugin v1.0.0)
// Cache-Sicherheit: HTML wird NIE gecacht (kein Admin, kein Login-HTML).
// HTML = network-first, nur statische Dateien + Offline-Seite im Cache.
'use strict';
var CACHE = {$cacheJson};
var BASE = {$baseJson};
var OFFLINE_URL = {$offlineJson};
var PRECACHE = {$precacheJson};
var STATIC_EXT = /\\.(?:css|js|png|jpe?g|webp|svg|gif|ico|woff2?|ttf)$/i;

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(CACHE).then(function (cache) {
      return Promise.all(PRECACHE.map(function (url) {
        return cache.add(new Request(url, { credentials: 'same-origin' })).catch(function () {});
      }));
    }).then(function () { return self.skipWaiting(); })
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(keys.map(function (key) {
        return key === CACHE ? null : caches.delete(key);
      }));
    }).then(function () { return self.clients.claim(); })
  );
});

self.addEventListener('fetch', function (event) {
  var request = event.request;
  if (request.method !== 'GET') return;
  var url;
  try { url = new URL(request.url); } catch (e) { return; }
  if (url.origin !== self.location.origin) return;
  // Admin- und Install-Bereich: nie anfassen, nie cachen.
  if (url.pathname.indexOf(BASE + 'admin/') === 0 || url.pathname.indexOf(BASE + 'install/') === 0) return;
  // Die Plugin-Routen selbst (Manifest/SW) nicht cachen.
  if (url.searchParams.get('pwa') === 'sw' || url.searchParams.get('pwa') === 'manifest') return;

  var isNavigation = request.mode === 'navigate';
  var accept = request.headers.get('accept') || '';
  var isHtml = isNavigation || accept.indexOf('text/html') !== -1
    || /\\.php$/i.test(url.pathname) || url.pathname === BASE;

  if (isHtml) {
    // Network-first: immer frisch vom Server (Login-Stand, Inhalte).
    // Nur wenn das Netz weg ist, gibt es die Offline-Seite.
    event.respondWith(
      fetch(request).catch(function () {
        if (isNavigation) {
          return caches.match(OFFLINE_URL).then(function (cached) {
            return cached || new Response('Du bist offline.', {
              status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' }
            });
          });
        }
        return new Response('', { status: 503 });
      })
    );
    return;
  }

  if (STATIC_EXT.test(url.pathname)) {
    // Statische Dateien: Cache zuerst, im Hintergrund aktualisieren.
    event.respondWith(
      caches.match(request).then(function (cached) {
        var network = fetch(request).then(function (response) {
          if (response && response.ok && response.type === 'basic') {
            var copy = response.clone();
            caches.open(CACHE).then(function (cache) { cache.put(request, copy); });
          }
          return response;
        }).catch(function () { return cached; });
        return cached || network;
      })
    );
    return;
  }
  // Alles andere (JSON/APIs/Downloads): unverändert ans Netz.
});
JS;
    }
}

if (!function_exists('pwaOfflineHtml')) {
    /** Offline-Fallback-Seite (deutsch, im Seiten-Design). */
    function pwaOfflineHtml(): string
    {
        $name = trim(pwaSetting('app_name')) ?: pwaDefaults()['app_name'];
        $theme = pwaColor('theme_color');
        $bg = pwaColor('background_color');
        $base = pwaBasePath();
        return '<!DOCTYPE html>' . "\n"
            . '<html lang="de"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<meta name="theme-color" content="' . pwaEsc($theme) . '">'
            . '<title>Offline – ' . pwaEsc($name) . '</title>'
            . '<style>'
            . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:' . pwaEsc($bg) . ';color:#fff;padding:24px}'
            . '.pwa-offline{max-width:420px;width:100%;text-align:center;background:rgba(255,255,255,.06);'
            . 'border:1px solid rgba(255,255,255,.14);border-radius:20px;padding:36px 28px}'
            . '.pwa-offline-logo{width:72px;height:72px;margin:0 auto 18px;border-radius:18px;display:flex;align-items:center;justify-content:center;'
            . 'background:linear-gradient(135deg,#7C3AED,#5865F2 55%,#2DD4BF);font-size:28px;font-weight:800}'
            . 'h1{font-size:26px;margin:0 0 10px}p{margin:0 0 22px;line-height:1.6;color:rgba(255,255,255,.85)}'
            . '.pwa-offline-btn{display:inline-block;background:' . pwaEsc($theme) . ';color:#fff;border:0;cursor:pointer;'
            . 'font-size:16px;font-weight:700;padding:12px 26px;border-radius:999px;text-decoration:none}'
            . '.pwa-offline-btn:hover{text-decoration:underline}'
            . '</style></head><body>'
            . '<main class="pwa-offline">'
            . '<div class="pwa-offline-logo" aria-hidden="true">&lt;/&gt;</div>'
            . '<h1>Du bist offline</h1>'
            . '<p>Gerade gibt es keine Internetverbindung, deshalb kann ' . pwaEsc($name)
            . ' nicht geladen werden. Sobald du wieder online bist, geht es hier weiter.</p>'
            . '<button type="button" class="pwa-offline-btn" onclick="window.location.reload()">Erneut versuchen</button>'
            . '<p style="margin:18px 0 0"><a href="' . pwaEsc($base) . '" style="color:#fff">Zur Startseite</a></p>'
            . '</main></body></html>';
    }
}

if (!function_exists('pwaHandleRoute')) {
    /**
     * Routen /?pwa=manifest|sw|offline ausliefern. Gibt true zurück,
     * wenn die Anfrage beantwortet wurde (dann beendet der Aufrufer).
     */
    function pwaHandleRoute(): bool
    {
        $route = (string) ($_GET['pwa'] ?? '');
        if (!in_array($route, ['manifest', 'sw', 'offline'], true)) {
            return false;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return false;
        }
        if (!headers_sent()) {
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-cache');
        }
        if ($route === 'manifest') {
            if (!headers_sent()) {
                header('Content-Type: application/manifest+json; charset=utf-8');
            }
            echo json_encode(pwaManifest(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            return true;
        }
        if ($route === 'sw') {
            if (!headers_sent()) {
                header('Content-Type: application/javascript; charset=utf-8');
                // Erlaubt den vollen Seiten-Scope, auch wenn die Seite
                // in einem Unterordner liegt.
                header('Service-Worker-Allowed: ' . pwaBasePath());
            }
            echo pwaServiceWorkerJs();
            return true;
        }
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }
        echo pwaOfflineHtml();
        return true;
    }
}

if (!function_exists('pwaHeadTags')) {
    /** Manifest-Link + Meta-Tags für den <head>. */
    function pwaHeadTags(): string
    {
        $base = pwaBasePath();
        $short = trim(pwaSetting('short_name')) ?: pwaDefaults()['short_name'];
        return '<link rel="manifest" href="' . pwaEsc($base . '?pwa=manifest') . '">' . "\n"
            . '<meta name="theme-color" content="' . pwaEsc(pwaColor('theme_color')) . '">' . "\n"
            . '<meta name="mobile-web-app-capable" content="yes">' . "\n"
            . '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n"
            . '<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">' . "\n"
            . '<meta name="apple-mobile-web-app-title" content="' . pwaEsc($short) . '">' . "\n"
            . '<link rel="apple-touch-icon" href="' . pwaEsc($base . 'plugins/pwa-app/assets/apple-touch-icon.png') . '">' . "\n";
    }
}

if (!function_exists('pwaInstallHtml')) {
    /** Install-Banner (versteckt, wird per JS gezeigt) + Registrierungs-Skript. */
    function pwaInstallHtml(): string
    {
        $base = pwaBasePath();
        $name = trim(pwaSetting('app_name')) ?: pwaDefaults()['app_name'];
        $buttonOn = pwaSetting('install_button') === '1';
        $days = max(1, min(365, (int) pwaSetting('reshow_days')));
        $config = json_encode([
            'swUrl' => $base . '?pwa=sw',
            'scope' => $base,
            'button' => $buttonOn,
            'reshowDays' => $days,
        ], JSON_UNESCAPED_SLASHES) ?: '{}';

        $html = '';
        if ($buttonOn) {
            $html .= '<style>'
                . '.pwa-install{position:fixed;left:16px;right:16px;bottom:16px;z-index:90;max-width:520px;margin:0 auto;'
                . 'background:#111827;color:#fff;border:1px solid rgba(255,255,255,.16);border-radius:16px;'
                . 'padding:14px 48px 14px 16px;box-shadow:0 12px 40px rgba(0,0,0,.35);display:flex;gap:14px;align-items:center}'
                . '.pwa-install[hidden]{display:none}'
                . '.pwa-install img{width:48px;height:48px;border-radius:12px;flex:0 0 auto}'
                . '.pwa-install-text{flex:1 1 auto;min-width:0}'
                . '.pwa-install-title{font-weight:800;font-size:16px;line-height:1.3}'
                . '.pwa-install-sub{font-size:14px;line-height:1.45;color:rgba(255,255,255,.85);margin-top:2px}'
                . '.pwa-install-btn{background:' . pwaEsc(pwaColor('theme_color')) . ';color:#fff;border:0;cursor:pointer;'
                . 'font-weight:700;font-size:15px;padding:10px 18px;border-radius:999px;flex:0 0 auto}'
                . '.pwa-install-btn:hover{text-decoration:underline}'
                . '.pwa-install-close{position:absolute;top:8px;right:10px;background:rgba(255,255,255,.14);border:0;color:#fff;'
                . 'width:30px;height:30px;border-radius:50%;font-size:16px;line-height:1;cursor:pointer}'
                . '@media (max-width:480px){.pwa-install{flex-wrap:wrap}.pwa-install-btn{width:100%}}'
                . '</style>'
                . '<div class="pwa-install" id="pwaInstall" hidden role="region" aria-label="App installieren">'
                . '<img src="' . pwaEsc($base . 'plugins/pwa-app/assets/icon-192.png') . '" alt="" width="48" height="48">'
                . '<div class="pwa-install-text">'
                . '<div class="pwa-install-title">' . pwaEsc($name) . ' als App installieren</div>'
                . '<div class="pwa-install-sub" id="pwaInstallSub">Schneller Zugriff vom Home-Bildschirm – ohne App-Store.</div>'
                . '</div>'
                . '<button type="button" class="pwa-install-btn" id="pwaInstallBtn">App installieren</button>'
                . '<button type="button" class="pwa-install-close" id="pwaInstallClose" aria-label="Hinweis schließen">×</button>'
                . '</div>';
        }
        $html .= '<script>(function(){'
            . 'var cfg=' . $config . ';'
            . 'if("serviceWorker" in navigator){'
            . 'window.addEventListener("load",function(){'
            . 'navigator.serviceWorker.register(cfg.swUrl,{scope:cfg.scope,updateViaCache:"none"}).catch(function(){});'
            . '});}'
            . 'if(!cfg.button)return;'
            . 'var box=document.getElementById("pwaInstall");if(!box)return;'
            . 'var btn=document.getElementById("pwaInstallBtn");'
            . 'var sub=document.getElementById("pwaInstallSub");'
            . 'var close=document.getElementById("pwaInstallClose");'
            . 'var standalone=window.matchMedia("(display-mode: standalone)").matches||window.navigator.standalone===true;'
            . 'if(standalone)return;'
            . 'var KEY="pwa_install_dismissed";'
            . 'function dismissed(){try{var t=parseInt(localStorage.getItem(KEY)||"0",10);'
            . 'return t>0&&(Date.now()-t)<cfg.reshowDays*86400000;}catch(e){return false;}}'
            . 'function hide(){box.hidden=true;}'
            . 'function dismiss(){try{localStorage.setItem(KEY,String(Date.now()));}catch(e){}hide();}'
            . 'close.addEventListener("click",dismiss);'
            . 'window.addEventListener("appinstalled",function(){try{localStorage.removeItem(KEY);}catch(e){}hide();});'
            . 'var deferred=null;'
            . 'window.addEventListener("beforeinstallprompt",function(ev){'
            . 'ev.preventDefault();deferred=ev;'
            . 'if(!dismissed()){box.hidden=false;}});'
            . 'btn.addEventListener("click",function(){'
            . 'if(!deferred)return;deferred.prompt();'
            . 'deferred.userChoice.then(function(choice){'
            . 'if(choice&&choice.outcome==="accepted"){hide();}else{dismiss();}'
            . 'deferred=null;});});'
            // iOS Safari kennt kein beforeinstallprompt → Anleitung zeigen.
            . 'var ua=window.navigator.userAgent||"";'
            . 'var isIos=/iPhone|iPad|iPod/i.test(ua);'
            . 'var isSafari=/Safari/i.test(ua)&&!/CriOS|FxiOS|EdgiOS/i.test(ua);'
            . 'if(isIos&&isSafari&&!dismissed()){'
            . 'sub.textContent="Tippe unten auf „Teilen“ und dann auf „Zum Home-Bildschirm“, um die App zu installieren.";'
            . 'btn.hidden=true;box.hidden=false;}'
            . '})();</script>';
        return $html;
    }
}

if (!function_exists('pwaInject')) {
    /** Output-Buffer: Head-Tags vor </head>, Install-Banner vor </body>. */
    function pwaInject(string $html): string
    {
        try {
            if (!str_contains($html, '</html>') || !str_contains($html, '<body')) {
                return $html; // JSON/AJAX/Teilantworten unverändert lassen.
            }
            if (!str_contains($html, 'rel="manifest"') && str_contains($html, '</head>')) {
                $tags = pwaHeadTags();
                $html = preg_replace_callback('/<\/head>/i', static fn(): string => $tags . '</head>', $html, 1) ?? $html;
            }
            $install = pwaInstallHtml();
            if ($install !== '' && str_contains($html, '</body>')) {
                $html = preg_replace_callback('/<\/body>/i', static fn(): string => $install . '</body>', $html, 1) ?? $html;
            }
            return $html;
        } catch (Throwable $ex) {
            return $html;
        }
    }
}

if (!function_exists('pwaRenderAdminPage')) {
    /** Einstellungs-Seite (Admin → Plugin Manager → Einstellungen). */
    function pwaRenderAdminPage(): void
    {
        $msg = '';
        $err = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['pwa_einstellungen'] ?? '') === '1') {
            if (function_exists('csrf_check')) {
                csrf_check();
            }
            $theme = trim((string) ($_POST['theme_color'] ?? ''));
            $background = trim((string) ($_POST['background_color'] ?? ''));
            foreach (['Theme-Farbe' => $theme, 'Hintergrundfarbe' => $background] as $label => $value) {
                if (preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value) !== 1) {
                    $err = 'Die ' . $label . ' ist ungültig — bitte als Hex-Farbe angeben, z. B. #7C3AED. Sie wurde nicht gespeichert.';
                }
            }
            $values = [
                'app_name' => mb_substr(trim((string) ($_POST['app_name'] ?? '')), 0, 60),
                'short_name' => mb_substr(trim((string) ($_POST['short_name'] ?? '')), 0, 12),
                'install_button' => isset($_POST['install_button']) ? '1' : '0',
                'reshow_days' => (string) max(1, min(365, (int) ($_POST['reshow_days'] ?? 14))),
            ];
            if ($err === '') {
                $values['theme_color'] = strtoupper($theme);
                $values['background_color'] = strtoupper($background);
            }
            foreach ($values as $key => $value) {
                pwaSetSetting($key, $value);
            }
            if (function_exists('auditLog')) {
                auditLog('plugin_einstellungen', 'Plugin „PWA / App installieren": Einstellungen gespeichert.');
            }
            $msg = 'Einstellungen gespeichert.';
        }

        $check = static fn(string $key): string => pwaSetting($key) === '1' ? ' checked' : '';
        $csrf = function_exists('csrf_token') ? csrf_token() : '';
        $base = pwaBasePath();
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || in_array(strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')), ['localhost', '127.0.0.1'], true);

        admin_page_start('Plugin: PWA / App installieren', 'plugins', [
            'subtitle' => 'Seite als App installierbar machen: Manifest, Service Worker mit Offline-Seite und Install-Button.',
        ]);
        if ($msg !== '') {
            echo '<p class="alert">' . pwaEsc($msg) . '</p>';
        }
        if ($err !== '') {
            echo '<p class="alert alert-error">' . pwaEsc($err) . '</p>';
        }
        ?>
<div class="card">
  <h2>Status</h2>
  <p>Manifest: <code><?php echo pwaEsc($base . '?pwa=manifest'); ?></code><br>
  Service Worker: <code><?php echo pwaEsc($base . '?pwa=sw'); ?></code> (Geltungsbereich: <code><?php echo pwaEsc($base); ?></code>, also die ganze Seite)<br>
  Offline-Seite: <code><?php echo pwaEsc($base . '?pwa=offline'); ?></code></p>
  <?php if (!$isHttps): ?>
  <p class="alert alert-error">⚠️ Diese Seite läuft gerade nicht über HTTPS. Browser registrieren Service Worker und zeigen den Install-Button nur über HTTPS (Ausnahme: localhost). Bitte ein SSL-Zertifikat einrichten, sonst bleibt die App-Installation wirkungslos.</p>
  <?php endif; ?>
  <p class="muted">Cache-Sicherheit: Der Service Worker speichert keine HTML-Seiten (kein Admin-Bereich, keine eingeloggten Seiten) — nur statische Dateien und die Offline-Seite. HTML kommt immer frisch vom Server.</p>
  <p><img src="<?php echo pwaEsc($base . 'plugins/pwa-app/assets/icon-192.png'); ?>" alt="App-Icon" width="72" height="72" style="border-radius:16px"></p>
</div>
<form method="post" action="" class="form-block">
  <input type="hidden" name="csrf_token" value="<?php echo pwaEsc($csrf); ?>">
  <input type="hidden" name="pwa_einstellungen" value="1">
  <div class="card">
    <h2>App</h2>
    <label>App-Name <span class="muted small">(wird bei der Installation angezeigt)</span>
      <input type="text" name="app_name" maxlength="60" value="<?php echo pwaEsc(pwaSetting('app_name')); ?>"></label>
    <label>Kurzname <span class="muted small">(max. 12 Zeichen, unter dem Icon auf dem Home-Bildschirm)</span>
      <input type="text" name="short_name" maxlength="12" value="<?php echo pwaEsc(pwaSetting('short_name')); ?>"></label>
    <label>Theme-Farbe <span class="muted small">(Hex, z. B. #7C3AED = Primetime-Violett; färbt die Browser-Leiste der App)</span>
      <input type="text" name="theme_color" maxlength="7" value="<?php echo pwaEsc(pwaColor('theme_color')); ?>"></label>
    <label>Hintergrundfarbe <span class="muted small">(Hex, Startbildschirm der App)</span>
      <input type="text" name="background_color" maxlength="7" value="<?php echo pwaEsc(pwaColor('background_color')); ?>"></label>
  </div>
  <div class="card">
    <h2>Install-Button</h2>
    <label><input type="checkbox" name="install_button" value="1"<?php echo $check('install_button'); ?>> „App installieren"-Hinweis anzeigen <span class="muted small">(nur wenn das Gerät die Installation anbietet bzw. auf iOS Safari als Anleitung; nicht, wenn die App schon installiert ist)</span></label>
    <label>Nach dem Schließen wieder anzeigen nach (Tage)
      <input type="number" name="reshow_days" min="1" max="365" value="<?php echo pwaEsc(pwaSetting('reshow_days')); ?>"></label>
  </div>
  <button class="btn" type="submit">Einstellungen speichern</button>
</form>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
        <?php
        admin_page_end();
    }
}

// --- Einstieg -------------------------------------------------------------
// Admin-Kontext: admin/plugin.php bindet diese Datei ein zweites Mal ein
// ($pluginSlug ist dann gesetzt) → Einstellungs-Seite anzeigen.
$pwaScript = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$pwaIsAdminPluginPage = str_ends_with($pwaScript, '/admin/plugin.php')
    && (($GLOBALS['pluginSlug'] ?? '') === pwaSlug())
    && function_exists('admin_page_start');
if ($pwaIsAdminPluginPage) {
    if (empty($GLOBALS['pwa_admin_rendered'])) {
        $GLOBALS['pwa_admin_rendered'] = true;
        pwaRenderAdminPage();
    }
    return;
}

// Frontend-Routen (Manifest/Service Worker/Offline) — nicht im Admin-/
// Install-Bereich, nicht auf der CLI. Die Routen laufen über die
// Startseite (/?pwa=...), damit der Service Worker den vollen
// Seiten-Scope bekommt.
if (PHP_SAPI !== 'cli'
    && !str_contains($pwaScript, '/admin/')
    && !str_contains($pwaScript, '/install/')
    && isset($_GET['pwa'])
    && pwaHandleRoute()) {
    exit;
}

// Frontend: Output-Buffer registrieren. AJAX-/JSON-Antworten enthalten
// kein </html> und werden vom Callback unverändert durchgelassen.
if (PHP_SAPI !== 'cli'
    && !str_contains($pwaScript, '/admin/')
    && !str_contains($pwaScript, '/install/')
    && empty($GLOBALS['pwa_buffer_started'])) {
    $GLOBALS['pwa_buffer_started'] = true;
    ob_start('pwaInject');
}
