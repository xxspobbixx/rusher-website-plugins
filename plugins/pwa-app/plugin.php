<?php
// PWA / App installieren (Plugin, v1.1.0) — macht die Seite als App
// installierbar (Progressive Web App) und bringt die App auf den
// neuesten Stand:
//   1. Push-Benachrichtigungen (Web Push, reines PHP: VAPID + RFC 8291
//      aes128gcm) für neue Nachrichten, Community-Benachrichtigungen,
//      Events, Stream-Starts und Admin-Ankündigungen.
//   2. App-Verknüpfungen (Manifest-Shortcuts: Wall, Forum, Events,
//      Nachrichten — langes Drücken aufs App-Symbol).
//   3. Offline-Funktion: zuletzt besuchte Seiten bleiben ohne Netz
//      lesbar (network-first mit Cache-Fallback, abschaltbar).
//   4. Eigene Start-/Ladebildschirme im Rusher-Design (Apple-Splash-
//      Bilder + Hintergrund-/Theme-Farbe).
//   5. Update-Hinweis in der App („Neue Version verfügbar – Jetzt
//      laden"), sobald ein neuer Service Worker bereitsteht.
// Einstellungen: Admin → Plugin Manager → „PWA / App installieren" →
// Einstellungen. Standardmäßig deaktiviert (Plugin Manager).
//
// Technik (keine Kern-Dateien nötig, keine externen Bibliotheken):
// - Manifest, Service Worker, Offline-Seite und Push-Endpunkte liefert
//   das Plugin über Routen auf der Startseite aus: /?pwa=manifest,
//   /?pwa=sw, /?pwa=offline, /?pwa=vapid-key (GET) sowie
//   /?pwa=subscribe, /?pwa=unsubscribe, /?pwa=prefs (POST, nur
//   eingeloggte Mitglieder, mit CSRF-Token + Origin-Prüfung).
//   plugin.php wird auf jeder Frontend-Seite geladen
//   (includes/functions.php → loadActivePlugins), deshalb kann das
//   Plugin diese Aufrufe abfangen, bevor die Seite ausgegeben wird.
// - Der Service Worker liegt damit im Wurzelverzeichnis der Seite
//   (Skript-Pfad „/"), sein Geltungsbereich (Scope) ist also die ganze
//   Seite — ohne dass eine sw.js im Root abgelegt werden muss. Liegt
//   die Seite in einem Unterordner, ist der Scope dieser Unterordner.
// - Manifest-Link, Meta-Tags, Splash-Links, Install-/Push-/Update-
//   Banner werden per Output-Buffer in die fertige HTML-Seite
//   eingesetzt (nur Frontend, nie im Admin- oder Install-Bereich;
//   JSON-/AJAX-Antworten bleiben unverändert).
// - Push-Auslöser: Der Kern hat keinen Hook in notifyMember(), deshalb
//   prüft das Plugin bei Seitenaufrufen (gedrosselt, max. 1×/Minute,
//   am Request-Ende) neue Einträge in der notifications-Tabelle seit
//   dem letzten Wasserzeichen, neue Events, Event-Erinnerungen
//   (Teilnehmer, ≤ 24 h vorher) und — wenn das Plugin „Twitch-Status"
//   aktiv und eingerichtet ist — den Übergang offline → live.
//   Zusätzlich kann der Admin in den Einstellungen jederzeit eine
//   Ankündigung an alle Abonnenten senden (inkl. „Stream gestartet"-
//   Schnell-Button). Versand über eine eigene Queue (Tabellen
//   pwa_push_subscriptions + pwa_push_queue, idempotent angelegt);
//   tote Endpunkte (404/410) werden automatisch gelöscht.
// - Test-Override: Ist die Konstante PLUGIN_PWA_PUSH_LOG_FILE definiert
//   (z. B. in includes/config.php), werden Push-Nachrichten als
//   JSON-Zeilen in diese Datei geschrieben statt versendet
//   (für Tests/Staging).
//
// Cache-Sicherheit: Der Service Worker speichert NIEMALS Admin- oder
// Install-Seiten und keine Login-/Passwort-Seiten. Besuchte
// Frontend-Seiten landen nur im Cache, wenn die Offline-Funktion in
// den Einstellungen an ist (Standard: an) — sie bleiben dann auf dem
// Gerät des Mitglieds und sind offline lesbar. HTML läuft immer
// „network-first" (frisch vom Server, Cache nur als Offline-Fallback).
//
// Voraussetzung: HTTPS (außer localhost) — sonst registrieren Browser
// keinen Service Worker, zeigen keinen Install-Button und erlauben
// kein Push. iOS: Push geht erst ab iOS 16.4 und nur, wenn die Seite
// über „Zum Home-Bildschirm" als App installiert wurde.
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
        return '1.1.0';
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
            // v1.1.0: Push / Offline / Splash / Update-Hinweis / Shortcuts
            'push_enabled' => '1',
            'push_banner' => '1',
            'stream_check' => '1',
            'offline_pages' => '1',
            'splash' => '1',
            'update_banner' => '1',
            'shortcuts' => '1',
            'vapid_subject' => '',
            // Intern (keine Admin-Felder): VAPID-Schlüssel, Wasserzeichen,
            // Drossel-Zeiten, letzter Fehler. Der private VAPID-Schlüssel
            // wird NIE an Nicht-Admins ausgegeben und auch im Admin-Bereich
            // nicht angezeigt (nur der öffentliche Schlüssel).
            'vapid_public' => '',
            'vapid_private' => '',
            'last_notification_id' => '',
            'last_event_id' => '',
            'last_scan' => '0',
            'last_stream_check' => '0',
            'stream_was_live' => '',
            'push_last_error' => '',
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

if (!function_exists('pwaSplashSizes')) {
    /**
     * Apple-Startbildschirme: [Breite, Höhe, CSS-Breite, CSS-Höhe, DPR].
     * Die PNGs liegen in assets/splash/splash-<B>x<H>.png (im ZIP
     * enthalten; beim Update über das Plugins-Repository können sie
     * fehlen — dann zeigt iOS einfach den Hintergrund, siehe README).
     */
    function pwaSplashSizes(): array
    {
        return [
            [1290, 2796, 430, 932, 3],   // iPhone 14/15 Pro Max
            [1179, 2556, 393, 852, 3],   // iPhone 14/15 Pro
            [1284, 2778, 428, 926, 3],   // iPhone 12/13/14 Pro Max
            [1170, 2532, 390, 844, 3],   // iPhone 12/13/14
            [1125, 2436, 375, 812, 3],   // iPhone X/XS/11 Pro
            [1242, 2688, 414, 896, 3],   // iPhone XS Max/11 Pro Max
            [828, 1792, 414, 896, 2],    // iPhone XR/11
            [750, 1334, 375, 667, 2],    // iPhone 6/7/8/SE
            [2048, 2732, 1024, 1366, 2], // iPad Pro 12,9"
            [1668, 2388, 834, 1194, 2],  // iPad Pro 11"
            [1536, 2048, 768, 1024, 2],  // iPad
        ];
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
        $icon192 = [['src' => $base . 'plugins/pwa-app/assets/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png']];
        $manifest = [
            'name' => $name,
            'short_name' => $short,
            'lang' => 'de',
            'id' => $base,
            'start_url' => $base,
            'scope' => $base,
            'display' => 'standalone',
            'orientation' => 'portrait-primary',
            'theme_color' => pwaColor('theme_color'),
            'background_color' => pwaColor('background_color'),
            'categories' => ['entertainment', 'social'],
            'icons' => [
                ['src' => $base . 'assets/img/favicon.svg', 'sizes' => 'any', 'type' => 'image/svg+xml', 'purpose' => 'any'],
                ['src' => $base . 'plugins/pwa-app/assets/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $base . 'plugins/pwa-app/assets/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $base . 'plugins/pwa-app/assets/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ];
        if (pwaSetting('shortcuts') === '1') {
            // App-Verknüpfungen: langes Drücken aufs App-Symbol
            // (Android/Chrome; iOS ignoriert Shortcuts bisher).
            $manifest['shortcuts'] = [
                ['name' => 'Wall', 'short_name' => 'Wall', 'description' => 'Beiträge der Community', 'url' => $base . 'wall.php', 'icons' => $icon192],
                ['name' => 'Forum', 'short_name' => 'Forum', 'description' => 'Diskussionen im Forum', 'url' => $base . 'forum.php', 'icons' => $icon192],
                ['name' => 'Events', 'short_name' => 'Events', 'description' => 'Kommende Events und Community-Abende', 'url' => $base . 'events.php', 'icons' => $icon192],
                ['name' => 'Nachrichten', 'short_name' => 'Nachrichten', 'description' => 'Private Nachrichten und Chats', 'url' => $base . 'nachrichten.php', 'icons' => $icon192],
            ];
        }
        if ($description !== '') {
            $manifest['description'] = mb_substr($description, 0, 200);
        }
        return $manifest;
    }
}

if (!function_exists('pwaHeadTags')) {
    /** Manifest-Link + Meta-Tags + Apple-Startbildschirme für den <head>. */
    function pwaHeadTags(): string
    {
        $base = pwaBasePath();
        $short = trim(pwaSetting('short_name')) ?: pwaDefaults()['short_name'];
        $html = '<link rel="manifest" href="' . pwaEsc($base . '?pwa=manifest') . '">' . "\n"
            . '<meta name="theme-color" content="' . pwaEsc(pwaColor('theme_color')) . '">' . "\n"
            . '<meta name="mobile-web-app-capable" content="yes">' . "\n"
            . '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n"
            . '<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">' . "\n"
            . '<meta name="apple-mobile-web-app-title" content="' . pwaEsc($short) . '">' . "\n"
            . '<link rel="apple-touch-icon" href="' . pwaEsc($base . 'plugins/pwa-app/assets/apple-touch-icon.png') . '">' . "\n";
        if (pwaSetting('splash') === '1') {
            foreach (pwaSplashSizes() as [$w, $h, $cssW, $cssH, $dpr]) {
                $html .= '<link rel="apple-touch-startup-image" media="(device-width: ' . $cssW . 'px) and (device-height: '
                    . $cssH . 'px) and (-webkit-device-pixel-ratio: ' . $dpr . ') and (orientation: portrait)" href="'
                    . pwaEsc($base . 'plugins/pwa-app/assets/splash/splash-' . $w . 'x' . $h . '.png') . '">' . "\n";
            }
        }
        return $html;
    }
}

if (!function_exists('pwaServiceWorkerJs')) {
    /**
     * Service-Worker-Code. Cache-Name enthält Plugin-Version, Seiten-
     * Version und einen Hash der Einstellungen: Ändert der Admin
     * Name/Farbe oder gibt es ein Update, bekommen Besucher automatisch
     * die neue Version (alte Caches werden beim Aktivieren gelöscht,
     * die Seite zeigt dann den Update-Hinweis).
     */
    function pwaServiceWorkerJs(): string
    {
        $base = pwaBasePath();
        $siteVersion = function_exists('setting') ? setting('site_version', '') : '';
        $hash = substr(hash('sha256', json_encode(pwaManifest()) ?: ''
            . pwaSetting('offline_pages') . pwaSetting('update_banner')
            . pwaSetting('push_enabled') . $siteVersion), 0, 8);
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
        $offlinePages = pwaSetting('offline_pages') === '1' ? 'true' : 'false';
        $autoSkip = pwaSetting('update_banner') === '1' ? 'false' : 'true';
        $version = pwaVersion();
        return <<<JS
// PWA / App installieren — Service Worker (Plugin v{$version})
// HTML = network-first (immer frisch vom Server). Besuchte Seiten
// landen nur im Cache, wenn die Offline-Funktion an ist — Admin-,
// Install- und Login-Seiten werden NIEMALS gecacht. Statische Dateien
// laufen stale-while-revalidate. Push: showNotification +
// notificationclick. Update: wartet auf SKIP_WAITING von der Seite
// (Update-Hinweis), außer der Hinweis ist in den Einstellungen aus.
'use strict';
var CACHE = {$cacheJson};
var PAGES_CACHE = CACHE + '-pages';
var BASE = {$baseJson};
var OFFLINE_URL = {$offlineJson};
var PRECACHE = {$precacheJson};
var OFFLINE_PAGES = {$offlinePages};
var AUTO_SKIP_WAITING = {$autoSkip};
var MAX_PAGES = 50;
var STATIC_EXT = /\\.(?:css|js|png|jpe?g|webp|svg|gif|ico|woff2?|ttf)$/i;
var NEVER_CACHE = /(?:^|\\/)(?:login|logout|login-2fa|registrieren|passwort-vergessen|passwort-zuruecksetzen|zwei-faktor|email-bestaetigen|daten-export|chat-api)\\.php$/i;

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(CACHE).then(function (cache) {
      return Promise.all(PRECACHE.map(function (url) {
        return cache.add(new Request(url, { credentials: 'same-origin' })).catch(function () {});
      }));
    }).then(function () {
      // Mit Update-Hinweis: neuer Worker wartet, bis das Mitglied auf
      // „Jetzt laden" tippt (oder alle Tabs geschlossen sind). Ohne
      // Hinweis sofort übernehmen. Die Erstinstallation aktiviert der
      // Browser ohnehin sofort.
      if (AUTO_SKIP_WAITING) return self.skipWaiting();
    })
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(keys.map(function (key) {
        return (key === CACHE || key === PAGES_CACHE) ? null : caches.delete(key);
      }));
    }).then(function () { return self.clients.claim(); })
  );
});

self.addEventListener('message', function (event) {
  if (event.data && event.data.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});

function trimPagesCache() {
  return caches.open(PAGES_CACHE).then(function (cache) {
    return cache.keys().then(function (keys) {
      if (keys.length <= MAX_PAGES) return null;
      return Promise.all(keys.slice(0, keys.length - MAX_PAGES).map(function (req) {
        return cache.delete(req);
      }));
    });
  }).catch(function () {});
}

self.addEventListener('fetch', function (event) {
  var request = event.request;
  if (request.method !== 'GET') return;
  var url;
  try { url = new URL(request.url); } catch (e) { return; }
  if (url.origin !== self.location.origin) return;
  // Admin- und Install-Bereich: nie anfassen, nie cachen.
  if (url.pathname.indexOf(BASE + 'admin/') === 0 || url.pathname.indexOf(BASE + 'install/') === 0) return;
  // Die Plugin-Routen selbst (Manifest/SW/Push) nicht cachen.
  if (url.searchParams.has('pwa')) return;

  var isNavigation = request.mode === 'navigate';
  var accept = request.headers.get('accept') || '';
  var isHtml = isNavigation || accept.indexOf('text/html') !== -1
    || /\\.php$/i.test(url.pathname) || url.pathname === BASE;

  if (isHtml) {
    var cacheable = OFFLINE_PAGES && isNavigation && !NEVER_CACHE.test(url.pathname);
    event.respondWith(
      fetch(request).then(function (response) {
        if (cacheable && response && response.ok && response.type === 'basic') {
          var copy = response.clone();
          caches.open(PAGES_CACHE).then(function (cache) {
            return cache.put(request, copy);
          }).then(trimPagesCache).catch(function () {});
        }
        return response;
      }).catch(function () {
        if (isNavigation) {
          // Offline: zuletzt besuchte Version dieser Seite, sonst
          // die Offline-Seite im Rusher-Design.
          return caches.match(request, { ignoreSearch: false }).then(function (cached) {
            if (cached) return cached;
            return caches.match(OFFLINE_URL);
          }).then(function (cached) {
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

// --- Push-Benachrichtigungen -------------------------------------------
self.addEventListener('push', function (event) {
  var data = {};
  try { data = event.data ? event.data.json() : {}; } catch (e) {
    try { data = { title: 'Benachrichtigung', body: event.data ? event.data.text() : '' }; } catch (e2) {}
  }
  var title = data.title || 'rusher2510';
  var options = {
    body: data.body || '',
    icon: data.icon || (BASE + 'plugins/pwa-app/assets/icon-192.png'),
    badge: data.badge || (BASE + 'plugins/pwa-app/assets/icon-192.png'),
    tag: data.tag || 'rusher2510',
    data: { url: data.url || BASE }
  };
  event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var target = (event.notification.data && event.notification.data.url) || BASE;
  var targetUrl;
  try { targetUrl = new URL(target, self.location.origin).href; } catch (e) { targetUrl = BASE; }
  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
      for (var i = 0; i < list.length; i++) {
        var client = list[i];
        if (client.url === targetUrl && 'focus' in client) return client.focus();
      }
      for (var j = 0; j < list.length; j++) {
        if ('navigate' in list[j] && 'focus' in list[j]) {
          return list[j].navigate(targetUrl).then(function (c) { return c ? c.focus() : null; });
        }
      }
      return clients.openWindow(targetUrl);
    })
  );
});

// Browser hat das Abo erneuert (z. B. Schlüsselwechsel): Seite bitten,
// sich neu anzumelden — das Opt-in-Banner erscheint dann wieder.
self.addEventListener('pushsubscriptionchange', function (event) {
  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
      list.forEach(function (client) {
        client.postMessage({ type: 'PWA_PUSH_SUBSCRIPTION_CHANGED' });
      });
    })
  );
});
JS;
    }
}

if (!function_exists('pwaOfflineHtml')) {
    /** Offline-Fallback-Seite (deutsch, im Rusher-Design). */
    function pwaOfflineHtml(): string
    {
        $name = trim(pwaSetting('app_name')) ?: pwaDefaults()['app_name'];
        $theme = pwaColor('theme_color');
        $bg = pwaColor('background_color');
        $base = pwaBasePath();
        $offlinePages = pwaSetting('offline_pages') === '1';
        $hint = $offlinePages
            ? 'Seiten, die du schon besucht hast, kannst du trotzdem weiterlesen — einfach über die Zurück-Taste oder deine App-Verknüpfungen öffnen.'
            : 'Sobald du wieder online bist, geht es hier weiter.';
        return '<!DOCTYPE html>' . "\n"
            . '<html lang="de"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<meta name="theme-color" content="' . pwaEsc($theme) . '">'
            . '<title>Offline – ' . pwaEsc($name) . '</title>'
            . '<style>'
            . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:'
            . 'radial-gradient(120% 90% at 50% 0%,rgba(124,58,237,.45),transparent 60%),'
            . 'radial-gradient(120% 90% at 50% 110%,rgba(45,212,191,.30),transparent 60%),' . pwaEsc($bg) . ';color:#fff;padding:24px}'
            . '.pwa-offline{max-width:420px;width:100%;text-align:center;background:rgba(255,255,255,.06);'
            . 'border:1px solid rgba(255,255,255,.14);border-radius:20px;padding:36px 28px}'
            . '.pwa-offline-logo{width:72px;height:72px;margin:0 auto 18px;border-radius:18px;display:flex;align-items:center;justify-content:center;'
            . 'background:linear-gradient(135deg,#7C3AED,#2563EB 55%,#2DD4BF);font-size:28px;font-weight:800}'
            . 'h1{font-size:26px;margin:0 0 10px}p{margin:0 0 22px;line-height:1.6;color:rgba(255,255,255,.85)}'
            . '.pwa-offline-btn{display:inline-block;background:' . pwaEsc($theme) . ';color:#fff;border:0;cursor:pointer;'
            . 'font-size:16px;font-weight:700;padding:12px 26px;border-radius:999px;text-decoration:none}'
            . '.pwa-offline-btn:hover{text-decoration:underline}'
            . '</style></head><body>'
            . '<main class="pwa-offline">'
            . '<div class="pwa-offline-logo" aria-hidden="true">&lt;/&gt;</div>'
            . '<h1>Du bist offline</h1>'
            . '<p>Gerade gibt es keine Internetverbindung, deshalb kann ' . pwaEsc($name)
            . ' nicht geladen werden. ' . pwaEsc($hint) . '</p>'
            . '<button type="button" class="pwa-offline-btn" onclick="window.location.reload()">Erneut versuchen</button>'
            . '<p style="margin:18px 0 0"><a href="' . pwaEsc($base) . '" style="color:#fff">Zur Startseite</a></p>'
            . '</main></body></html>';
    }
}

if (!function_exists('pwaPushCategories')) {
    /** Push-Kategorien (pro Abo ein-/ausschaltbar) mit deutschen Namen. */
    function pwaPushCategories(): array
    {
        return [
            'messages' => 'Neue Nachrichten',
            'community' => 'Community (Freunde, Wall, Forum)',
            'events' => 'Events (neu + Erinnerung)',
            'stream' => 'Stream-Starts & Ankündigungen',
        ];
    }
}

if (!function_exists('pwaB64UrlEncode')) {
    function pwaB64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

if (!function_exists('pwaB64UrlDecode')) {
    function pwaB64UrlDecode(string $data): ?string
    {
        $data = trim($data);
        if ($data === '' || preg_match('/^[A-Za-z0-9\-_]+={0,2}$/', $data) !== 1) {
            return null;
        }
        $padded = strtr($data, '-_', '+/');
        $rest = strlen($padded) % 4;
        if ($rest > 0) {
            $padded .= str_repeat('=', 4 - $rest);
        }
        $decoded = base64_decode($padded, true);
        return $decoded === false ? null : $decoded;
    }
}

if (!function_exists('pwaEcPublicPoint')) {
    /** Unkomprimierter EC-Punkt (0x04 || X || Y, 65 Bytes) eines Schlüssels. */
    function pwaEcPublicPoint(OpenSSLAsymmetricKey $key): ?string
    {
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y'])) {
            return null;
        }
        $x = str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        return "\x04" . $x . $y;
    }
}

if (!function_exists('pwaEcKeyFromPoint')) {
    /** Öffentlichen EC-Schlüssel aus einem unkomprimierten Punkt bauen. */
    function pwaEcKeyFromPoint(string $point): ?OpenSSLAsymmetricKey
    {
        if (strlen($point) !== 65 || $point[0] !== "\x04") {
            return null;
        }
        // SubjectPublicKeyInfo-Präfix für id-ecPublicKey + prime256v1.
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        return $key === false ? null : $key;
    }
}

if (!function_exists('pwaGenerateVapidKeys')) {
    /**
     * Neues VAPID-Schlüsselpaar erzeugen und speichern. Gibt den
     * öffentlichen Schlüssel (base64url) zurück oder null bei Fehler.
     * ACHTUNG: Neue Schlüssel machen alle bestehenden Abos ungültig —
     * Mitglieder müssen Push danach neu aktivieren.
     */
    function pwaGenerateVapidKeys(): ?string
    {
        if (!function_exists('openssl_pkey_new')) {
            return null;
        }
        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if ($key === false) {
            return null;
        }
        $privatePem = '';
        if (!openssl_pkey_export($key, $privatePem)) {
            return null;
        }
        $point = pwaEcPublicPoint($key);
        if ($point === null) {
            return null;
        }
        $public = pwaB64UrlEncode($point);
        pwaSetSetting('vapid_private', $privatePem);
        pwaSetSetting('vapid_public', $public);
        if (trim(pwaSetting('vapid_subject')) === '') {
            $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
            if ($host !== '' && preg_match('/^[a-z0-9.\-]+(?::\d+)?$/', $host) === 1) {
                pwaSetSetting('vapid_subject', 'https://' . $host);
            }
        }
        return $public;
    }
}

if (!function_exists('pwaVapidReady')) {
    function pwaVapidReady(): bool
    {
        return pwaSetting('push_enabled') === '1'
            && trim(pwaSetting('vapid_public')) !== ''
            && trim(pwaSetting('vapid_private')) !== '';
    }
}

if (!function_exists('pwaDerToRawSignature')) {
    /** ECDSA-Signatur von DER (OpenSSL) in Rohform r||s (JOSE) wandeln. */
    function pwaDerToRawSignature(string $der): ?string
    {
        $len = strlen($der);
        if ($len < 8 || ord($der[0]) !== 0x30) {
            return null;
        }
        $offset = 2;
        if (ord($der[1]) & 0x80) {
            $offset += ord($der[1]) & 0x7f;
        }
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            if ($offset + 2 > $len || ord($der[$offset]) !== 0x02) {
                return null;
            }
            $partLen = ord($der[$offset + 1]);
            $offset += 2;
            if ($offset + $partLen > $len) {
                return null;
            }
            $part = ltrim(substr($der, $offset, $partLen), "\0");
            $offset += $partLen;
            if (strlen($part) > 32) {
                return null;
            }
            $parts[] = str_pad($part, 32, "\0", STR_PAD_LEFT);
        }
        return $parts[0] . $parts[1];
    }
}

if (!function_exists('pwaVapidJwt')) {
    /** VAPID-JWT (ES256) für den Push-Dienst des Endpunkts signieren. */
    function pwaVapidJwt(string $endpoint): ?string
    {
        $parts = parse_url($endpoint);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $aud = $parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $subject = trim(pwaSetting('vapid_subject'));
        if ($subject === '') {
            $subject = $aud;
        }
        $header = pwaB64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']) ?: '');
        $payload = pwaB64UrlEncode(json_encode([
            'aud' => $aud,
            'exp' => time() + 12 * 3600,
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES) ?: '');
        $signingInput = $header . '.' . $payload;
        $private = openssl_pkey_get_private(pwaSetting('vapid_private'));
        if ($private === false) {
            return null;
        }
        $signature = '';
        if (!openssl_sign($signingInput, $signature, $private, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        $raw = pwaDerToRawSignature($signature);
        return $raw === null ? null : $signingInput . '.' . pwaB64UrlEncode($raw);
    }
}

if (!function_exists('pwaHkdf')) {
    /** HKDF-SHA256 (RFC 5869) mit Extract + Expand. */
    function pwaHkdf(string $ikm, string $salt, string $info, int $length): string
    {
        if ($salt === '') {
            $salt = str_repeat("\0", 32);
        }
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $okm = '';
        $block = '';
        for ($i = 1; strlen($okm) < $length; $i++) {
            $block = hash_hmac('sha256', $block . $info . chr($i), $prk, true);
            $okm .= $block;
        }
        return substr($okm, 0, $length);
    }
}

if (!function_exists('pwaEncryptPushPayload')) {
    /**
     * Push-Nutzlast nach RFC 8291 (aes128gcm, RFC 8188) verschlüsseln.
     * $uaPublic = p256dh des Abos (65 Bytes), $authSecret = auth (16 B).
     * Rückgabe: kompletter HTTP-Body oder null bei Fehler.
     */
    function pwaEncryptPushPayload(string $payload, string $uaPublic, string $authSecret): ?string
    {
        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04" || strlen($authSecret) < 16) {
            return null;
        }
        $uaKey = pwaEcKeyFromPoint($uaPublic);
        if ($uaKey === null) {
            return null;
        }
        $asKey = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if ($asKey === false) {
            return null;
        }
        $asPublic = pwaEcPublicPoint($asKey);
        $shared = openssl_pkey_derive($uaKey, $asKey, 32);
        if ($asPublic === null || $shared === false || strlen($shared) !== 32) {
            return null;
        }
        // RFC 8291 §3.3: IKM aus ECDH-Geheimnis + auth-Secret ableiten.
        $keyInfo = "WebPush: info\x00" . $uaPublic . $asPublic;
        $ikm = pwaHkdf($shared, $authSecret, $keyInfo, 32);
        // RFC 8188: CEK + Nonce aus IKM + Salt.
        $salt = random_bytes(16);
        $cek = pwaHkdf($ikm, $salt, "Content-Encoding: aes128gcm\x00", 16);
        $nonce = pwaHkdf($ikm, $salt, "Content-Encoding: nonce\x00", 12);
        // Ein Datensatz: Nutzlast + Padding-Trennzeichen 0x02 (letzter).
        $tag = '';
        $cipher = openssl_encrypt(
            $payload . "\x02",
            'aes-128-gcm',
            $cek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            16
        );
        if ($cipher === false) {
            return null;
        }
        // Header: Salt (16) || Record-Size (4, BE) || KeyID-Länge (1) || KeyID.
        return $salt . pack('N', 4096) . chr(strlen($asPublic)) . $asPublic . $cipher . $tag;
    }
}

if (!function_exists('pwaPushEndpointValid')) {
    /**
     * Nur echte Push-Dienste der Browser-Hersteller zulassen (verhindert
     * SSRF über gefälschte Endpunkte): Google FCM, Mozilla, Microsoft
     * WNS und Apple.
     */
    function pwaPushEndpointValid(string $endpoint): bool
    {
        if (strlen($endpoint) > 1000) {
            return false;
        }
        $parts = parse_url($endpoint);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return false;
        }
        $host = strtolower((string) $parts['host']);
        if (in_array($host, ['fcm.googleapis.com', 'web.push.apple.com'], true)) {
            return true;
        }
        foreach (['.push.services.mozilla.com', '.notify.windows.com'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('pwaEnsurePushTables')) {
    /** Push-Tabellen idempotent anlegen (nur wenn Push genutzt wird). */
    function pwaEnsurePushTables(): bool
    {
        static $done = null;
        if ($done !== null) {
            return $done;
        }
        $done = false;
        if (!function_exists('getPDO')) {
            return $done;
        }
        try {
            $pdo = getPDO();
            $pdo->exec('CREATE TABLE IF NOT EXISTS {pwa_push_subscriptions} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                endpoint_hash CHAR(64) NOT NULL,
                endpoint VARCHAR(1000) NOT NULL,
                p256dh VARCHAR(200) NOT NULL,
                auth VARCHAR(100) NOT NULL,
                member_id INT UNSIGNED NULL DEFAULT NULL,
                cat_messages TINYINT(1) NOT NULL DEFAULT 1,
                cat_community TINYINT(1) NOT NULL DEFAULT 1,
                cat_events TINYINT(1) NOT NULL DEFAULT 1,
                cat_stream TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                last_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_endpoint (endpoint_hash),
                INDEX idx_member (member_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {pwa_push_queue} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                subscription_id INT UNSIGNED NOT NULL,
                dedupe_key VARCHAR(160) NOT NULL,
                category VARCHAR(30) NOT NULL DEFAULT \'community\',
                title VARCHAR(200) NOT NULL,
                body VARCHAR(500) NOT NULL DEFAULT \'\',
                url VARCHAR(500) NOT NULL DEFAULT \'\',
                status ENUM(\'pending\',\'sent\',\'failed\') NOT NULL DEFAULT \'pending\',
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                last_error VARCHAR(500) NOT NULL DEFAULT \'\',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                sent_at DATETIME NULL DEFAULT NULL,
                UNIQUE KEY uq_dedupe (dedupe_key),
                INDEX idx_status (status, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $done = true;
        } catch (Throwable $ex) {
            $done = false;
        }
        return $done;
    }
}

if (!function_exists('pwaPushPayloadJson')) {
    function pwaPushPayloadJson(string $title, string $body, string $url, string $category): string
    {
        $base = pwaBasePath();
        return json_encode([
            'title' => mb_substr($title, 0, 120),
            'body' => mb_substr($body, 0, 300),
            'url' => $url !== '' ? $url : $base,
            'icon' => $base . 'plugins/pwa-app/assets/icon-192.png',
            'badge' => $base . 'plugins/pwa-app/assets/icon-192.png',
            'tag' => 'rusher2510-' . preg_replace('/[^a-z]/', '', $category),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
    }
}

if (!function_exists('pwaSendPush')) {
    /**
     * Eine Push-Nachricht an ein Abo senden.
     * Rückgabe: ['ok' => bool, 'gone' => bool, 'error' => string]
     * gone = Endpunkt tot (404/410) → Abo löschen.
     */
    function pwaSendPush(array $subscription, string $title, string $body, string $url, string $category): array
    {
        $endpoint = (string) ($subscription['endpoint'] ?? '');
        if (!pwaPushEndpointValid($endpoint)) {
            return ['ok' => false, 'gone' => true, 'error' => 'Ungültiger Endpunkt.'];
        }
        $payload = pwaPushPayloadJson($title, $body, $url, $category);
        if (defined('PLUGIN_PWA_PUSH_LOG_FILE') && (string) PLUGIN_PWA_PUSH_LOG_FILE !== '') {
            @file_put_contents((string) PLUGIN_PWA_PUSH_LOG_FILE, json_encode([
                'endpoint' => $endpoint,
                'payload' => json_decode($payload, true),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
            return ['ok' => true, 'gone' => false, 'error' => ''];
        }
        $uaPublic = pwaB64UrlDecode((string) ($subscription['p256dh'] ?? ''));
        $auth = pwaB64UrlDecode((string) ($subscription['auth'] ?? ''));
        if ($uaPublic === null || $auth === null) {
            return ['ok' => false, 'gone' => true, 'error' => 'Abo-Schlüssel ungültig.'];
        }
        $encrypted = pwaEncryptPushPayload($payload, $uaPublic, $auth);
        $jwt = pwaVapidJwt($endpoint);
        if ($encrypted === null || $jwt === null) {
            return ['ok' => false, 'gone' => false, 'error' => 'Verschlüsselung/VAPID fehlgeschlagen.'];
        }
        $headers = [
            'Authorization: vapid t=' . $jwt . ', k=' . trim(pwaSetting('vapid_public')),
            'Content-Encoding: aes128gcm',
            'Content-Type: application/octet-stream',
            'TTL: 86400',
            'Urgency: normal',
        ];
        $status = 0;
        $error = '';
        if (function_exists('curl_init')) {
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $encrypted,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_CONNECTTIMEOUT => 5,
            ]);
            curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if (curl_errno($ch) !== 0) {
                $error = 'cURL: ' . curl_error($ch);
            }
            curl_close($ch);
        } else {
            $context = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $encrypted,
                'timeout' => 10,
                'ignore_errors' => true,
            ]]);
            $result = @file_get_contents($endpoint, false, $context);
            foreach (($http_response_header ?? []) as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m) === 1) {
                    $status = (int) $m[1];
                }
            }
            if ($result === false && $status === 0) {
                $error = 'HTTP-Anfrage fehlgeschlagen.';
            }
        }
        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'gone' => false, 'error' => ''];
        }
        if ($status === 404 || $status === 410) {
            return ['ok' => false, 'gone' => true, 'error' => 'Endpunkt abgelaufen (HTTP ' . $status . ').'];
        }
        return ['ok' => false, 'gone' => false,
            'error' => $error !== '' ? $error : 'Push-Dienst antwortete mit HTTP ' . $status . '.'];
    }
}

if (!function_exists('pwaEnqueuePush')) {
    /** Nachricht für ein Abo einreihen (dedupe_key verhindert Doppel). */
    function pwaEnqueuePush(int $subscriptionId, string $dedupeKey, string $category, string $title, string $body, string $url): bool
    {
        if (!pwaEnsurePushTables()) {
            return false;
        }
        try {
            $stmt = getPDO()->prepare('INSERT IGNORE INTO {pwa_push_queue}
                (subscription_id, dedupe_key, category, title, body, url)
                VALUES (:s, :d, :c, :t, :b, :u)');
            $stmt->execute([
                ':s' => $subscriptionId,
                ':d' => mb_substr($dedupeKey . '-sub-' . $subscriptionId, 0, 160),
                ':c' => $category,
                ':t' => mb_substr($title, 0, 200),
                ':b' => mb_substr($body, 0, 500),
                ':u' => mb_substr($url, 0, 500),
            ]);
            return $stmt->rowCount() > 0;
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('pwaEnqueueForMember')) {
    /** Nachricht an alle Abos eines Mitglieds (Kategorie muss an sein). */
    function pwaEnqueueForMember(int $memberId, string $dedupeKey, string $category, string $title, string $body, string $url): int
    {
        if (!pwaEnsurePushTables() || !isset(pwaPushCategories()[$category])) {
            return 0;
        }
        $count = 0;
        try {
            $stmt = getPDO()->prepare('SELECT id FROM {pwa_push_subscriptions}
                WHERE member_id = :m AND cat_' . $category . ' = 1');
            $stmt->execute([':m' => $memberId]);
            foreach ($stmt->fetchAll() as $row) {
                if (pwaEnqueuePush((int) $row['id'], $dedupeKey, $category, $title, $body, $url)) {
                    $count++;
                }
            }
        } catch (Throwable $ex) {
        }
        return $count;
    }
}

if (!function_exists('pwaEnqueueBroadcast')) {
    /** Nachricht an alle Abos mit aktiver Kategorie (Ankündigung). */
    function pwaEnqueueBroadcast(string $dedupeKey, string $category, string $title, string $body, string $url): int
    {
        if (!pwaEnsurePushTables() || !isset(pwaPushCategories()[$category])) {
            return 0;
        }
        $count = 0;
        try {
            $stmt = getPDO()->prepare('SELECT id FROM {pwa_push_subscriptions}
                WHERE cat_' . $category . ' = 1');
            $stmt->execute();
            foreach ($stmt->fetchAll() as $row) {
                if (pwaEnqueuePush((int) $row['id'], $dedupeKey, $category, $title, $body, $url)) {
                    $count++;
                }
            }
        } catch (Throwable $ex) {
        }
        return $count;
    }
}

if (!function_exists('pwaProcessPushQueue')) {
    /**
     * Queue abarbeiten (max. $limit Nachrichten). Tote Abos werden
     * gelöscht, Fehler bis 3 Versuche erneut probiert.
     * Rückgabe: ['sent' => n, 'failed' => n, 'gone' => n]
     */
    function pwaProcessPushQueue(int $limit = 20): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'gone' => 0];
        if (!pwaVapidReady() || !pwaEnsurePushTables()) {
            return $result;
        }
        try {
            $pdo = getPDO();
            $stmt = $pdo->prepare('SELECT q.*, s.endpoint, s.p256dh, s.auth
                FROM {pwa_push_queue} q
                JOIN {pwa_push_subscriptions} s ON s.id = q.subscription_id
                WHERE q.status = \'pending\' AND q.attempts < 3
                ORDER BY q.id ASC LIMIT ' . max(1, min(200, $limit)));
            $stmt->execute();
            foreach ($stmt->fetchAll() as $row) {
                $send = pwaSendPush($row, (string) $row['title'], (string) $row['body'],
                    (string) $row['url'], (string) $row['category']);
                if ($send['ok']) {
                    $pdo->prepare('UPDATE {pwa_push_queue} SET status = \'sent\', sent_at = NOW(),
                        attempts = attempts + 1, last_error = \'\' WHERE id = :id')
                        ->execute([':id' => (int) $row['id']]);
                    $result['sent']++;
                } elseif ($send['gone']) {
                    $pdo->prepare('DELETE FROM {pwa_push_subscriptions} WHERE id = :id')
                        ->execute([':id' => (int) $row['subscription_id']]);
                    $pdo->prepare('DELETE FROM {pwa_push_queue} WHERE subscription_id = :id')
                        ->execute([':id' => (int) $row['subscription_id']]);
                    $result['gone']++;
                } else {
                    $attempts = (int) $row['attempts'] + 1;
                    $pdo->prepare('UPDATE {pwa_push_queue} SET attempts = :a,
                        status = :st, last_error = :e WHERE id = :id')
                        ->execute([
                            ':a' => $attempts,
                            ':st' => $attempts >= 3 ? 'failed' : 'pending',
                            ':e' => mb_substr($send['error'], 0, 500),
                            ':id' => (int) $row['id'],
                        ]);
                    pwaSetSetting('push_last_error', date('d.m.Y H:i') . ' – ' . $send['error']);
                    $result['failed']++;
                }
            }
            // Alte erledigte Einträge aufräumen (30 Tage).
            $pdo->exec('DELETE FROM {pwa_push_queue}
                WHERE status IN (\'sent\', \'failed\') AND created_at < NOW() - INTERVAL 30 DAY');
        } catch (Throwable $ex) {
        }
        return $result;
    }
}

if (!function_exists('pwaNotificationCategory')) {
    /** notifications-Typ des Kerns → Push-Kategorie + Titel. */
    function pwaNotificationCategory(string $type): array
    {
        return match ($type) {
            'private_message' => ['messages', 'Neue Nachricht'],
            'group_message' => ['messages', 'Neue Gruppen-Nachricht'],
            'friend_request' => ['community', 'Freundschaftsanfrage'],
            'friend_accepted' => ['community', 'Freundschaftsanfrage angenommen'],
            'wall_comment', 'wall_like', 'wall_repost', 'comment_like' => ['community', 'Neues auf der Wall'],
            'forum_reply' => ['community', 'Neue Forum-Antwort'],
            'giveaway_win' => ['events', 'Gewinnspiel gewonnen'],
            default => ['community', 'Benachrichtigung'],
        };
    }
}

if (!function_exists('pwaSafePushUrl')) {
    /** Nur interne, relative Links in Push-Nachrichten übernehmen. */
    function pwaSafePushUrl(string $link): string
    {
        $base = pwaBasePath();
        $link = trim($link);
        if ($link === '') {
            return $base . 'notifications.php';
        }
        if (preg_match('#^https?://#i', $link) === 1) {
            // Externe Ziele nur Twitch/YouTube/Discord (Stream-Ankündigung).
            $host = strtolower((string) parse_url($link, PHP_URL_HOST));
            if (in_array($host, ['twitch.tv', 'www.twitch.tv', 'youtube.com', 'www.youtube.com', 'discord.gg'], true)) {
                return $link;
            }
            return $base . 'notifications.php';
        }
        $link = ltrim($link, '/');
        if (str_contains($link, '..') || preg_match('/^[a-z0-9\-]+\.php(?:\?[^\s]*)?$/i', $link) !== 1) {
            return $base . 'notifications.php';
        }
        return $base . $link;
    }
}

if (!function_exists('pwaScanNotifications')) {
    /**
     * Neue notifications seit dem Wasserzeichen → Push an die Abos des
     * Mitglieds. Beim allerersten Lauf wird nur das Wasserzeichen
     * gesetzt (kein Push für Altes).
     */
    function pwaScanNotifications(): int
    {
        if (!pwaEnsurePushTables()) {
            return 0;
        }
        $enqueued = 0;
        try {
            $pdo = getPDO();
            $watermark = pwaSetting('last_notification_id');
            if ($watermark === '') {
                $max = $pdo->query('SELECT COALESCE(MAX(id), 0) FROM {notifications}')->fetchColumn();
                pwaSetSetting('last_notification_id', (string) (int) $max);
                return 0;
            }
            $stmt = $pdo->prepare('SELECT n.id, n.member_id, n.type, n.message, n.link
                FROM {notifications} n
                JOIN {members} m ON m.id = n.member_id AND m.status = \'active\'
                WHERE n.id > :wm ORDER BY n.id ASC LIMIT 200');
            $stmt->execute([':wm' => (int) $watermark]);
            $rows = $stmt->fetchAll();
            if ($rows === []) {
                return 0;
            }
            $lastId = (int) $watermark;
            foreach ($rows as $row) {
                $lastId = max($lastId, (int) $row['id']);
                [$category, $title] = pwaNotificationCategory((string) $row['type']);
                $enqueued += pwaEnqueueForMember(
                    (int) $row['member_id'],
                    'notification-' . (int) $row['id'],
                    $category,
                    $title,
                    trim((string) $row['message']) ?: 'Es gibt etwas Neues für dich.',
                    pwaSafePushUrl((string) $row['link'])
                );
            }
            pwaSetSetting('last_notification_id', (string) $lastId);
            if (count($rows) >= 200) {
                pwaSetSetting('last_scan', '0'); // Rückstand: gleich weiter prüfen.
            }
        } catch (Throwable $ex) {
        }
        return $enqueued;
    }
}

if (!function_exists('pwaScanEvents')) {
    /** Neue Events → Ankündigung an alle mit Event-Kategorie. */
    function pwaScanEvents(): int
    {
        if (!pwaEnsurePushTables()) {
            return 0;
        }
        $enqueued = 0;
        try {
            $pdo = getPDO();
            $watermark = pwaSetting('last_event_id');
            if ($watermark === '') {
                $max = $pdo->query('SELECT COALESCE(MAX(id), 0) FROM {events}')->fetchColumn();
                pwaSetSetting('last_event_id', (string) (int) $max);
                return 0;
            }
            $stmt = $pdo->prepare('SELECT id, title, event_date, location FROM {events}
                WHERE id > :wm AND visible = 1 AND event_date > NOW()
                ORDER BY id ASC LIMIT 20');
            $stmt->execute([':wm' => (int) $watermark]);
            $lastId = (int) $watermark;
            foreach ($stmt->fetchAll() as $row) {
                $lastId = max($lastId, (int) $row['id']);
                $when = date('d.m.Y \u\m H:i \U\h\r', strtotime((string) $row['event_date']) ?: time());
                $body = '„' . (string) $row['title'] . '" am ' . $when . '.';
                if (trim((string) $row['location']) !== '') {
                    $body .= ' Ort: ' . trim((string) $row['location']) . '.';
                }
                $enqueued += pwaEnqueueBroadcast(
                    'event-new-' . (int) $row['id'],
                    'events',
                    'Neues Event',
                    $body,
                    pwaBasePath() . 'events.php'
                );
            }
            // Wasserzeichen auch über unsichtbare/vergangene Events ziehen.
            $max = $pdo->query('SELECT COALESCE(MAX(id), 0) FROM {events}')->fetchColumn();
            pwaSetSetting('last_event_id', (string) max($lastId, (int) $max));
        } catch (Throwable $ex) {
        }
        return $enqueued;
    }
}

if (!function_exists('pwaScanEventReminders')) {
    /** Event-Erinnerungen: angemeldete Teilnehmer, Event in ≤ 24 h. */
    function pwaScanEventReminders(): int
    {
        if (!pwaEnsurePushTables()) {
            return 0;
        }
        $enqueued = 0;
        try {
            $stmt = getPDO()->prepare('SELECT e.id AS event_id, e.title, e.event_date, e.location,
                    r.member_id
                FROM {events} e
                JOIN {event_registrations} r ON r.event_id = e.id AND r.status = \'registered\'
                JOIN {members} m ON m.id = r.member_id AND m.status = \'active\'
                WHERE e.visible = 1 AND e.event_date > NOW() AND e.event_date <= NOW() + INTERVAL 24 HOUR
                ORDER BY e.event_date ASC LIMIT 200');
            $stmt->execute();
            foreach ($stmt->fetchAll() as $row) {
                $when = date('d.m.Y \u\m H:i \U\h\r', strtotime((string) $row['event_date']) ?: time());
                $body = 'Erinnerung: „' . (string) $row['title'] . '" startet am ' . $when . '.';
                if (trim((string) $row['location']) !== '') {
                    $body .= ' Ort: ' . trim((string) $row['location']) . '.';
                }
                $enqueued += pwaEnqueueForMember(
                    (int) $row['member_id'],
                    'event-reminder-' . (int) $row['event_id'] . '-member-' . (int) $row['member_id'],
                    'events',
                    'Event-Erinnerung',
                    $body,
                    pwaBasePath() . 'events.php'
                );
            }
        } catch (Throwable $ex) {
        }
        return $enqueued;
    }
}

if (!function_exists('pwaScanStream')) {
    /**
     * Stream-Start erkennen: nur wenn das Plugin „Twitch-Status" aktiv
     * und eingerichtet ist (twitchStatusLive()). Übergang offline →
     * live löst genau eine Ankündigung aus. Ohne Einrichtung passiert
     * nichts — dann bleibt der „Stream gestartet"-Button in den
     * Einstellungen (ehrlich im Admin-Text vermerkt).
     */
    function pwaScanStream(): int
    {
        if (pwaSetting('stream_check') !== '1' || !function_exists('twitchStatusLive')) {
            return 0;
        }
        $now = time();
        if ($now - (int) pwaSetting('last_stream_check') < 300) {
            return 0;
        }
        pwaSetSetting('last_stream_check', (string) $now);
        try {
            $live = twitchStatusLive();
        } catch (Throwable $ex) {
            return 0;
        }
        if ($live === null) {
            return 0; // Nicht eingerichtet/nicht prüfbar.
        }
        $was = pwaSetting('stream_was_live');
        pwaSetSetting('stream_was_live', $live ? '1' : '0');
        if (!$live || $was === '1' || $was === '') {
            // $was === '' = erster Check: nur Zustand merken, kein Push
            // für einen Stream, der schon vor der Einrichtung lief.
            return 0;
        }
        $channel = '';
        if (function_exists('pluginSetting')) {
            $channel = trim(pluginSetting('twitch-status', 'channel', ''));
        }
        $url = $channel !== '' && preg_match('/^[A-Za-z0-9_]+$/', $channel) === 1
            ? 'https://www.twitch.tv/' . $channel
            : pwaBasePath() . 'streams.php';
        return pwaEnqueueBroadcast(
            'stream-live-' . date('YmdHi'),
            'stream',
            '🔴 Stream gestartet',
            'Der Stream ist jetzt live auf Twitch — komm dazu!',
            $url
        );
    }
}

if (!function_exists('pwaRunBackground')) {
    /**
     * Gedrosselter Hintergrund-Lauf am Request-Ende: Auslöser prüfen
     * (max. 1×/Minute) und Queue abarbeiten. Läuft nur, wenn Push an
     * ist, Schlüssel da sind und es überhaupt Abos gibt.
     */
    function pwaRunBackground(): void
    {
        try {
            if (!pwaVapidReady() || !pwaEnsurePushTables()) {
                return;
            }
            $now = time();
            if ($now - (int) pwaSetting('last_scan') < 60) {
                return;
            }
            pwaSetSetting('last_scan', (string) $now);
            $subs = (int) getPDO()->query('SELECT COUNT(*) FROM {pwa_push_subscriptions}')->fetchColumn();
            if ($subs === 0) {
                // Wasserzeichen trotzdem setzen, damit später kein
                // Rückstand an alten Benachrichtigungen gepusht wird.
                pwaScanNotifications();
                pwaScanEvents();
                return;
            }
            pwaScanNotifications();
            pwaScanEvents();
            pwaScanEventReminders();
            pwaScanStream();
            pwaProcessPushQueue(20);
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('pwaJsonResponse')) {
    function pwaJsonResponse(array $data, int $status = 200): bool
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
        }
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return true;
    }
}

if (!function_exists('pwaPushRequestGuard')) {
    /**
     * Schutz für die Push-POST-Routen: nur eingeloggte Mitglieder,
     * Origin/Referer muss zur Seite gehören, CSRF-Token im Header.
     * Gibt das Mitglied zurück oder null (Antwort wurde gesendet).
     */
    function pwaPushRequestGuard(): ?array
    {
        $member = function_exists('currentMember') ? currentMember() : null;
        if ($member === null) {
            pwaJsonResponse(['ok' => false, 'error' => 'Bitte zuerst einloggen.'], 401);
            return null;
        }
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $header) {
            $value = (string) ($_SERVER[$header] ?? '');
            if ($value !== '') {
                $originHost = strtolower((string) parse_url($value, PHP_URL_HOST));
                $originPort = parse_url($value, PHP_URL_PORT);
                $expected = $originPort ? $originHost . ':' . $originPort : $originHost;
                if ($expected !== $host) {
                    pwaJsonResponse(['ok' => false, 'error' => 'Ungültige Herkunft.'], 403);
                    return null;
                }
                break;
            }
        }
        $sent = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $expected = (string) ($_SESSION['csrf_token'] ?? '');
        if ($expected === '' || !hash_equals($expected, $sent)) {
            pwaJsonResponse(['ok' => false, 'error' => 'Ungültiges CSRF-Token.'], 403);
            return null;
        }
        return $member;
    }
}

if (!function_exists('pwaSanitizeCategories')) {
    /** Kategorie-Wünsche aus dem Request → [cat => 0/1] mit Standard an. */
    function pwaSanitizeCategories(mixed $input): array
    {
        $result = [];
        foreach (array_keys(pwaPushCategories()) as $cat) {
            $result[$cat] = 1;
            if (is_array($input) && array_key_exists($cat, $input)) {
                $result[$cat] = $input[$cat] ? 1 : 0;
            }
        }
        return $result;
    }
}

if (!function_exists('pwaHandlePushRoute')) {
    /** POST-Routen subscribe/unsubscribe/prefs + GET vapid-key. */
    function pwaHandlePushRoute(string $route): bool
    {
        if ($route === 'vapid-key') {
            if (!pwaVapidReady()) {
                return pwaJsonResponse(['ok' => false, 'error' => 'Push ist nicht eingerichtet.'], 503);
            }
            // Nur der öffentliche Schlüssel — der private bleibt geheim.
            return pwaJsonResponse(['ok' => true, 'publicKey' => trim(pwaSetting('vapid_public'))]);
        }
        if (!in_array($route, ['subscribe', 'unsubscribe', 'prefs'], true)) {
            return false;
        }
        if (!pwaVapidReady()) {
            return pwaJsonResponse(['ok' => false, 'error' => 'Push ist nicht eingerichtet.'], 503);
        }
        $member = pwaPushRequestGuard();
        if ($member === null) {
            return true;
        }
        $raw = file_get_contents('php://input');
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return pwaJsonResponse(['ok' => false, 'error' => 'Ungültige Daten.'], 400);
        }
        $endpoint = trim((string) ($data['endpoint'] ?? ''));
        if (!pwaPushEndpointValid($endpoint)) {
            return pwaJsonResponse(['ok' => false, 'error' => 'Ungültiger Push-Endpunkt.'], 400);
        }
        if (!pwaEnsurePushTables()) {
            return pwaJsonResponse(['ok' => false, 'error' => 'Datenbank nicht verfügbar.'], 503);
        }
        $hash = hash('sha256', $endpoint);
        try {
            $pdo = getPDO();
            if ($route === 'unsubscribe') {
                // Nur das eigene Abo löschen.
                $pdo->prepare('DELETE FROM {pwa_push_subscriptions}
                    WHERE endpoint_hash = :h AND member_id = :m')
                    ->execute([':h' => $hash, ':m' => (int) $member['id']]);
                return pwaJsonResponse(['ok' => true]);
            }
            if ($route === 'prefs') {
                $cats = pwaSanitizeCategories($data['categories'] ?? null);
                $stmt = $pdo->prepare('UPDATE {pwa_push_subscriptions} SET
                    cat_messages = :messages, cat_community = :community,
                    cat_events = :events, cat_stream = :stream
                    WHERE endpoint_hash = :h AND member_id = :m');
                $stmt->execute([
                    ':messages' => $cats['messages'],
                    ':community' => $cats['community'],
                    ':events' => $cats['events'],
                    ':stream' => $cats['stream'],
                    ':h' => $hash,
                    ':m' => (int) $member['id'],
                ]);
                return pwaJsonResponse(['ok' => true, 'categories' => $cats]);
            }
            // subscribe: Schlüssel prüfen, dann Upsert (Gerät gehört
            // danach zu diesem Mitglied — wichtig bei Gerätewechsel).
            $keys = is_array($data['keys'] ?? null) ? $data['keys'] : [];
            $p256dh = trim((string) ($keys['p256dh'] ?? ''));
            $auth = trim((string) ($keys['auth'] ?? ''));
            $p256dhRaw = pwaB64UrlDecode($p256dh);
            $authRaw = pwaB64UrlDecode($auth);
            if ($p256dhRaw === null || strlen($p256dhRaw) !== 65 || $p256dhRaw[0] !== "\x04"
                || $authRaw === null || strlen($authRaw) < 16 || strlen($authRaw) > 64) {
                return pwaJsonResponse(['ok' => false, 'error' => 'Ungültige Abo-Schlüssel.'], 400);
            }
            $cats = pwaSanitizeCategories($data['categories'] ?? null);
            $stmt = $pdo->prepare('INSERT INTO {pwa_push_subscriptions}
                (endpoint_hash, endpoint, p256dh, auth, member_id,
                 cat_messages, cat_community, cat_events, cat_stream)
                VALUES (:h, :e, :p, :a, :m, :messages, :community, :events, :stream)
                ON DUPLICATE KEY UPDATE endpoint = VALUES(endpoint),
                    p256dh = VALUES(p256dh), auth = VALUES(auth),
                    member_id = VALUES(member_id),
                    cat_messages = VALUES(cat_messages),
                    cat_community = VALUES(cat_community),
                    cat_events = VALUES(cat_events),
                    cat_stream = VALUES(cat_stream),
                    last_seen = CURRENT_TIMESTAMP');
            $stmt->execute([
                ':h' => $hash,
                ':e' => $endpoint,
                ':p' => $p256dh,
                ':a' => $auth,
                ':m' => (int) $member['id'],
                ':messages' => $cats['messages'],
                ':community' => $cats['community'],
                ':events' => $cats['events'],
                ':stream' => $cats['stream'],
            ]);
            return pwaJsonResponse(['ok' => true, 'categories' => $cats]);
        } catch (Throwable $ex) {
            return pwaJsonResponse(['ok' => false, 'error' => 'Speichern fehlgeschlagen.'], 500);
        }
    }
}

if (!function_exists('pwaHandleRoute')) {
    /**
     * Routen /?pwa=manifest|sw|offline|vapid-key (GET) und
     * /?pwa=subscribe|unsubscribe|prefs (POST) ausliefern. Gibt true
     * zurück, wenn die Anfrage beantwortet wurde.
     */
    function pwaHandleRoute(): bool
    {
        $route = (string) ($_GET['pwa'] ?? '');
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (in_array($route, ['subscribe', 'unsubscribe', 'prefs'], true)) {
            if ($method !== 'POST') {
                return pwaJsonResponse(['ok' => false, 'error' => 'Nur POST erlaubt.'], 405);
            }
            return pwaHandlePushRoute($route);
        }
        if (!in_array($route, ['manifest', 'sw', 'offline', 'vapid-key'], true)) {
            return false;
        }
        if ($method !== 'GET') {
            return false;
        }
        if ($route === 'vapid-key') {
            return pwaHandlePushRoute($route);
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

if (!function_exists('pwaFrontendHtml')) {
    /**
     * Banner (App installieren / Push aktivieren / Neue Version) +
     * Registrierungs-Skript fürs Frontend. Push-Banner und -Karte nur
     * für eingeloggte Mitglieder (serverseitig geprüft).
     */
    function pwaFrontendHtml(): string
    {
        $base = pwaBasePath();
        $name = trim(pwaSetting('app_name')) ?: pwaDefaults()['app_name'];
        $buttonOn = pwaSetting('install_button') === '1';
        $days = max(1, min(365, (int) pwaSetting('reshow_days')));
        $member = null;
        try {
            $member = function_exists('currentMember') ? currentMember() : null;
        } catch (Throwable $ex) {
            $member = null;
        }
        $pushReady = $member !== null && pwaVapidReady();
        $script = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '')));
        $showPushCard = $pushReady && in_array($script, ['mein-profil.php', 'notifications.php'], true);
        $config = json_encode([
            'swUrl' => $base . '?pwa=sw',
            'scope' => $base,
            'base' => $base,
            'button' => $buttonOn,
            'reshowDays' => $days,
            'updateBanner' => pwaSetting('update_banner') === '1',
            'push' => $pushReady ? [
                'publicKey' => trim(pwaSetting('vapid_public')),
                'csrf' => function_exists('csrf_token') ? csrf_token() : '',
                'banner' => pwaSetting('push_banner') === '1',
                'card' => $showPushCard,
            ] : null,
        ], JSON_UNESCAPED_SLASHES) ?: '{}';

        $html = '<style>'
            . '.pwa-banner{position:fixed;left:16px;right:16px;bottom:16px;z-index:90;max-width:520px;margin:0 auto;'
            . 'background:#111827;color:#fff;border:1px solid rgba(255,255,255,.16);border-radius:16px;'
            . 'padding:14px 48px 14px 16px;box-shadow:0 12px 40px rgba(0,0,0,.35);display:flex;gap:14px;align-items:center}'
            . '.pwa-banner[hidden]{display:none}'
            . '.pwa-banner img{width:48px;height:48px;border-radius:12px;flex:0 0 auto}'
            . '.pwa-banner-text{flex:1 1 auto;min-width:0}'
            . '.pwa-banner-title{font-weight:800;font-size:16px;line-height:1.3}'
            . '.pwa-banner-sub{font-size:14px;line-height:1.45;color:rgba(255,255,255,.85);margin-top:2px}'
            . '.pwa-banner-btn{background:' . pwaEsc(pwaColor('theme_color')) . ';color:#fff;border:0;cursor:pointer;'
            . 'font-weight:700;font-size:15px;padding:10px 18px;border-radius:999px;flex:0 0 auto}'
            . '.pwa-banner-btn:hover{text-decoration:underline}'
            . '.pwa-banner-close{position:absolute;top:8px;right:10px;background:rgba(255,255,255,.14);border:0;color:#fff;'
            . 'width:30px;height:30px;border-radius:50%;font-size:16px;line-height:1;cursor:pointer}'
            . '.pwa-push-card{border:1px solid rgba(124,58,237,.35);border-radius:16px;padding:18px;margin:18px 0}'
            . '.pwa-push-card label{display:block;margin:8px 0}'
            . '@media (max-width:480px){.pwa-banner{flex-wrap:wrap}.pwa-banner-btn{width:100%}}'
            . '</style>';

        if ($buttonOn) {
            $html .= '<div class="pwa-banner" id="pwaInstall" hidden role="region" aria-label="App installieren">'
                . '<img src="' . pwaEsc($base . 'plugins/pwa-app/assets/icon-192.png') . '" alt="" width="48" height="48">'
                . '<div class="pwa-banner-text">'
                . '<div class="pwa-banner-title">' . pwaEsc($name) . ' als App installieren</div>'
                . '<div class="pwa-banner-sub" id="pwaInstallSub">Schneller Zugriff vom Home-Bildschirm – ohne App-Store.</div>'
                . '</div>'
                . '<button type="button" class="pwa-banner-btn" id="pwaInstallBtn">App installieren</button>'
                . '<button type="button" class="pwa-banner-close" id="pwaInstallClose" aria-label="Hinweis schließen">×</button>'
                . '</div>';
        }
        if ($pushReady && pwaSetting('push_banner') === '1') {
            $html .= '<div class="pwa-banner" id="pwaPush" hidden role="region" aria-label="Push-Benachrichtigungen aktivieren" style="bottom:110px">'
                . '<img src="' . pwaEsc($base . 'plugins/pwa-app/assets/icon-192.png') . '" alt="" width="48" height="48">'
                . '<div class="pwa-banner-text">'
                . '<div class="pwa-banner-title">Push-Benachrichtigungen aktivieren?</div>'
                . '<div class="pwa-banner-sub">Neue Nachrichten, Events und Stream-Starts direkt aufs Gerät. Jederzeit in „Mein Profil" abschaltbar.</div>'
                . '</div>'
                . '<button type="button" class="pwa-banner-btn" id="pwaPushBtn">Aktivieren</button>'
                . '<button type="button" class="pwa-banner-close" id="pwaPushClose" aria-label="Hinweis schließen">×</button>'
                . '</div>';
        }
        if (pwaSetting('update_banner') === '1') {
            $html .= '<div class="pwa-banner" id="pwaUpdate" hidden role="alert" style="bottom:110px">'
                . '<div class="pwa-banner-text">'
                . '<div class="pwa-banner-title">Neue Version verfügbar</div>'
                . '<div class="pwa-banner-sub">Es gibt ein Update der Seite/App. Jetzt laden, um die neueste Version zu nutzen.</div>'
                . '</div>'
                . '<button type="button" class="pwa-banner-btn" id="pwaUpdateBtn">Jetzt laden</button>'
                . '<button type="button" class="pwa-banner-close" id="pwaUpdateClose" aria-label="Hinweis schließen">×</button>'
                . '</div>';
        }
        if ($showPushCard) {
            $html .= '<section class="pwa-push-card" id="pwaPushCard">'
                . '<h2>🔔 Push-Benachrichtigungen</h2>'
                . '<p id="pwaPushStatus">Status wird geprüft …</p>'
                . '<div id="pwaPushCats" hidden>';
            foreach (pwaPushCategories() as $cat => $label) {
                $html .= '<label><input type="checkbox" class="pwa-push-cat" value="' . pwaEsc($cat) . '" checked> '
                    . pwaEsc($label) . '</label>';
            }
            $html .= '</div>'
                . '<p><button type="button" class="btn" id="pwaPushToggle">Push aktivieren</button></p>'
                . '<p class="muted small">Push funktioniert auf Android/Chrome und Desktop-Browsern. '
                . 'Auf dem iPhone/iPad geht es erst ab iOS 16.4 und nur in der installierten App '
                . '(Teilen → Zum Home-Bildschirm). Die Nachrichten sind Ende-zu-Ende verschlüsselt; '
                . 'der Push-Dienst des Browser-Herstellers (z. B. Google/Mozilla/Apple) stellt sie nur zu.</p>'
                . '</section>';
        }

        $html .= '<script>(function(){'
            . 'var cfg=' . $config . ';'
            . 'var regPromise=null;'
            // --- Service Worker + Update-Hinweis ---
            . 'if("serviceWorker" in navigator){'
            . 'var refreshing=false;'
            . 'navigator.serviceWorker.addEventListener("controllerchange",function(){'
            . 'if(refreshing)return;refreshing=true;window.location.reload();});'
            . 'regPromise=navigator.serviceWorker.register(cfg.swUrl,{scope:cfg.scope,updateViaCache:"none"}).then(function(reg){'
            . 'function showUpdate(worker){'
            . 'if(!cfg.updateBanner){if(worker)worker.postMessage({type:"SKIP_WAITING"});return;}'
            . 'var box=document.getElementById("pwaUpdate");if(!box)return;box.hidden=false;'
            . 'var btn=document.getElementById("pwaUpdateBtn");'
            . 'var close=document.getElementById("pwaUpdateClose");'
            . 'if(btn)btn.onclick=function(){box.hidden=true;'
            . 'var target=reg.waiting||worker;'
            . 'if(target)target.postMessage({type:"SKIP_WAITING"});else window.location.reload();};'
            . 'if(close)close.onclick=function(){box.hidden=true;};}'
            . 'if(reg.waiting&&navigator.serviceWorker.controller)showUpdate(reg.waiting);'
            . 'reg.addEventListener("updatefound",function(){'
            . 'var worker=reg.installing;if(!worker)return;'
            . 'worker.addEventListener("statechange",function(){'
            // Nur bei echtem Update (es gibt schon einen Controller),
            // nicht bei der Erstinstallation.
            . 'if(worker.state==="installed"&&navigator.serviceWorker.controller)showUpdate(worker);'
            . '});});'
            . 'setInterval(function(){reg.update().catch(function(){});},3600000);'
            . 'document.addEventListener("visibilitychange",function(){'
            . 'if(document.visibilityState==="visible")reg.update().catch(function(){});});'
            . 'return reg;}).catch(function(){return null;});'
            . '}'
            // --- Install-Banner ---
            . 'if(cfg.button){'
            . 'var box=document.getElementById("pwaInstall");'
            . 'if(box){'
            . 'var btn=document.getElementById("pwaInstallBtn");'
            . 'var sub=document.getElementById("pwaInstallSub");'
            . 'var close=document.getElementById("pwaInstallClose");'
            . 'var standalone=window.matchMedia("(display-mode: standalone)").matches||window.navigator.standalone===true;'
            . 'if(!standalone){'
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
            . '}}}'
            // --- Push: Aktivieren, Kategorien, Status-Karte ---
            . 'if(cfg.push&&"serviceWorker" in navigator&&"PushManager" in window&&"Notification" in window){'
            . 'function urlB64ToUint8(base64){'
            . 'var pad="=".repeat((4-base64.length%4)%4);'
            . 'var b64=(base64+pad).replace(/-/g,"+").replace(/_/g,"/");'
            . 'var raw=window.atob(b64);var out=new Uint8Array(raw.length);'
            . 'for(var i=0;i<raw.length;i++)out[i]=raw.charCodeAt(i);return out;}'
            . 'function postJson(route,data){'
            . 'return fetch(cfg.base+"?pwa="+route,{method:"POST",credentials:"same-origin",'
            . 'headers:{"Content-Type":"application/json","X-CSRF-Token":cfg.push.csrf},'
            . 'body:JSON.stringify(data)}).then(function(r){return r.json();});}'
            . 'function categoriesFromCard(){'
            . 'var cats={messages:true,community:true,events:true,stream:true};'
            . 'document.querySelectorAll(".pwa-push-cat").forEach(function(el){cats[el.value]=el.checked;});'
            . 'try{var saved=JSON.parse(localStorage.getItem("pwa_push_cats")||"null");'
            . 'if(saved&&!document.querySelector(".pwa-push-cat"))cats=saved;}catch(e){}'
            . 'return cats;}'
            . 'function saveCats(cats){try{localStorage.setItem("pwa_push_cats",JSON.stringify(cats));}catch(e){}}'
            . 'function subscribe(){'
            . 'return regPromise.then(function(reg){'
            . 'if(!reg)throw new Error("Kein Service Worker.");'
            . 'return Notification.requestPermission().then(function(perm){'
            . 'if(perm!=="granted")throw new Error("Benachrichtigungen wurden nicht erlaubt.");'
            . 'return reg.pushManager.getSubscription().then(function(existing){'
            . 'if(existing)return existing;'
            . 'return reg.pushManager.subscribe({userVisibleOnly:true,'
            . 'applicationServerKey:urlB64ToUint8(cfg.push.publicKey)});'
            . '});});}).then(function(sub){'
            . 'var cats=categoriesFromCard();saveCats(cats);'
            . 'var json=sub.toJSON();'
            . 'return postJson("subscribe",{endpoint:sub.endpoint,keys:json.keys,categories:cats})'
            . '.then(function(res){if(!res.ok)throw new Error(res.error||"Speichern fehlgeschlagen.");return sub;});'
            . '});}'
            . 'function unsubscribe(){'
            . 'return regPromise.then(function(reg){'
            . 'return reg?reg.pushManager.getSubscription():null;'
            . '}).then(function(sub){'
            . 'if(!sub)return null;'
            . 'return postJson("unsubscribe",{endpoint:sub.endpoint})'
            . '.then(function(){return sub.unsubscribe();});'
            . '});}'
            . 'var pushBox=document.getElementById("pwaPush");'
            . 'var statusEl=document.getElementById("pwaPushStatus");'
            . 'var toggleBtn=document.getElementById("pwaPushToggle");'
            . 'var catsEl=document.getElementById("pwaPushCats");'
            . 'function refreshCard(sub){'
            . 'if(!statusEl)return;'
            . 'if(Notification.permission==="denied"){'
            . 'statusEl.textContent="Benachrichtigungen sind im Browser blockiert. Bitte in den Browser-/App-Einstellungen für diese Seite erlauben.";'
            . 'if(toggleBtn)toggleBtn.hidden=true;return;}'
            . 'if(sub){statusEl.textContent="✅ Push ist auf diesem Gerät aktiv.";'
            . 'if(toggleBtn)toggleBtn.textContent="Push auf diesem Gerät deaktivieren";'
            . 'if(catsEl)catsEl.hidden=false;'
            . 'try{var saved=JSON.parse(localStorage.getItem("pwa_push_cats")||"null");'
            . 'if(saved)document.querySelectorAll(".pwa-push-cat").forEach(function(el){'
            . 'if(el.value in saved)el.checked=!!saved[el.value];});}catch(e){}'
            . '}else{statusEl.textContent="Push ist auf diesem Gerät noch nicht aktiv.";'
            . 'if(toggleBtn)toggleBtn.textContent="Push aktivieren";'
            . 'if(catsEl)catsEl.hidden=false;}}'
            . 'regPromise.then(function(reg){'
            . 'return reg?reg.pushManager.getSubscription():null;'
            . '}).then(function(sub){'
            . 'refreshCard(sub);'
            . 'if(sub){'
            // Abo 1×/Tag mit Server abgleichen (Mitglied/Kategorien).
            . 'var last=0;try{last=parseInt(localStorage.getItem("pwa_push_sync")||"0",10);}catch(e){}'
            . 'if(Date.now()-last>86400000){'
            . 'var json=sub.toJSON();'
            . 'postJson("subscribe",{endpoint:sub.endpoint,keys:json.keys,categories:categoriesFromCard()})'
            . '.then(function(){try{localStorage.setItem("pwa_push_sync",String(Date.now()));}catch(e){}})'
            . '.catch(function(){});}'
            . '}else if(pushBox&&cfg.push.banner&&Notification.permission==="default"){'
            . 'var dismissedAt=0;try{dismissedAt=parseInt(localStorage.getItem("pwa_push_dismissed")||"0",10);}catch(e){}'
            . 'if(!(dismissedAt>0&&(Date.now()-dismissedAt)<30*86400000))pushBox.hidden=false;'
            . '}'
            . '}).catch(function(){refreshCard(null);});'
            . 'if(pushBox){'
            . 'var pushBtn=document.getElementById("pwaPushBtn");'
            . 'var pushClose=document.getElementById("pwaPushClose");'
            . 'if(pushClose)pushClose.addEventListener("click",function(){'
            . 'try{localStorage.setItem("pwa_push_dismissed",String(Date.now()));}catch(e){}'
            . 'pushBox.hidden=true;});'
            . 'if(pushBtn)pushBtn.addEventListener("click",function(){'
            . 'pushBtn.disabled=true;'
            . 'subscribe().then(function(sub){pushBox.hidden=true;refreshCard(sub);})'
            . '.catch(function(err){pushBtn.disabled=false;'
            . 'alert(err&&err.message?err.message:"Push konnte nicht aktiviert werden.");});'
            . '});}'
            . 'if(toggleBtn)toggleBtn.addEventListener("click",function(){'
            . 'toggleBtn.disabled=true;'
            . 'regPromise.then(function(reg){return reg?reg.pushManager.getSubscription():null;})'
            . '.then(function(sub){return sub?unsubscribe().then(function(){return null;}):subscribe();})'
            . '.then(function(sub){toggleBtn.disabled=false;refreshCard(sub);if(pushBox)pushBox.hidden=true;})'
            . '.catch(function(err){toggleBtn.disabled=false;'
            . 'alert(err&&err.message?err.message:"Push konnte nicht geändert werden.");});'
            . '});'
            . 'document.querySelectorAll(".pwa-push-cat").forEach(function(el){'
            . 'el.addEventListener("change",function(){'
            . 'var cats=categoriesFromCard();saveCats(cats);'
            . 'regPromise.then(function(reg){return reg?reg.pushManager.getSubscription():null;})'
            . '.then(function(sub){if(sub)postJson("prefs",{endpoint:sub.endpoint,categories:cats}).catch(function(){});});'
            . '});});'
            . 'navigator.serviceWorker.addEventListener("message",function(ev){'
            . 'if(ev.data&&ev.data.type==="PWA_PUSH_SUBSCRIPTION_CHANGED"){'
            . 'try{localStorage.removeItem("pwa_push_dismissed");}catch(e){}'
            . 'if(pushBox)pushBox.hidden=false;}});'
            . '}'
            . '})();</script>';
        return $html;
    }
}

if (!function_exists('pwaInject')) {
    /** Output-Buffer: Head-Tags vor </head>, Banner/Skript vor </body>. */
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
            $frontend = pwaFrontendHtml();
            if ($frontend !== '' && str_contains($html, '</body>')) {
                $html = preg_replace_callback('/<\/body>/i', static fn(): string => $frontend . '</body>', $html, 1) ?? $html;
            }
            return $html;
        } catch (Throwable $ex) {
            return $html;
        }
    }
}

if (!function_exists('pwaDatenschutzText')) {
    /** Fertiger Datenschutz-Absatz zum Einfügen (nicht automatisch). */
    function pwaDatenschutzText(): string
    {
        return "Push-Benachrichtigungen (optional): Wenn du als Mitglied Push-Benachrichtigungen "
            . "aktivierst, speichert diese Website die dafür nötige technische Adresse deines Geräts "
            . "(Push-Endpunkt) samt Verschlüsselungs-Schlüsseln und deine gewählten Kategorien "
            . "(z. B. Nachrichten, Events, Stream-Starts). Die Benachrichtigungen werden "
            . "Ende-zu-Ende verschlüsselt über den Push-Dienst deines Browser-Herstellers "
            . "(z. B. Google Firebase Cloud Messaging, Mozilla Push Service, Microsoft WNS oder "
            . "Apple Push Notification Service) zugestellt; diese Dienste können den Inhalt nicht "
            . "lesen, erhalten aber technisch bedingt deine IP-Adresse und den Zeitpunkt der "
            . "Zustellung. Rechtsgrundlage ist deine Einwilligung (Art. 6 Abs. 1 lit. a DSGVO), "
            . "die du jederzeit widerrufen kannst, indem du Push in deinem Profil oder in den "
            . "Browser-Einstellungen deaktivierst — das Abo wird dann gelöscht. Außerdem speichert "
            . "die App besuchte Seiten lokal auf deinem Gerät (Offline-Funktion), damit sie ohne "
            . "Internetverbindung lesbar bleiben; diese Daten verlassen dein Gerät nicht und "
            . "können über die Browser-Einstellungen („Website-Daten löschen\") entfernt werden.";
    }
}

if (!function_exists('pwaPushStats')) {
    /** Abo-Zahlen für die Einstellungs-Seite (0, wenn keine Tabellen). */
    function pwaPushStats(): array
    {
        $stats = ['total' => 0, 'members' => 0, 'pending' => 0];
        foreach (array_keys(pwaPushCategories()) as $cat) {
            $stats[$cat] = 0;
        }
        if (!pwaEnsurePushTables()) {
            return $stats;
        }
        try {
            $row = getPDO()->query('SELECT COUNT(*) AS total,
                COUNT(DISTINCT member_id) AS members,
                COALESCE(SUM(cat_messages), 0) AS messages,
                COALESCE(SUM(cat_community), 0) AS community,
                COALESCE(SUM(cat_events), 0) AS events,
                COALESCE(SUM(cat_stream), 0) AS stream
                FROM {pwa_push_subscriptions}')->fetch();
            if (is_array($row)) {
                foreach ($stats as $key => $value) {
                    if (isset($row[$key])) {
                        $stats[$key] = (int) $row[$key];
                    }
                }
            }
            $stats['pending'] = (int) getPDO()->query(
                'SELECT COUNT(*) FROM {pwa_push_queue} WHERE status = \'pending\''
            )->fetchColumn();
        } catch (Throwable $ex) {
        }
        return $stats;
    }
}

if (!function_exists('pwaRenderAdminPage')) {
    /** Einstellungs-Seite (Admin → Plugin Manager → Einstellungen). */
    function pwaRenderAdminPage(): void
    {
        $msg = '';
        $err = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (function_exists('csrf_check')) {
                csrf_check();
            }
            $action = (string) ($_POST['pwa_action'] ?? '');
            if ($action === 'einstellungen') {
                $theme = trim((string) ($_POST['theme_color'] ?? ''));
                $background = trim((string) ($_POST['background_color'] ?? ''));
                foreach (['Theme-Farbe' => $theme, 'Hintergrundfarbe' => $background] as $label => $value) {
                    if (preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value) !== 1) {
                        $err = 'Die ' . $label . ' ist ungültig — bitte als Hex-Farbe angeben, z. B. #7C3AED. Sie wurde nicht gespeichert.';
                    }
                }
                $subject = trim((string) ($_POST['vapid_subject'] ?? ''));
                if ($subject !== '' && preg_match('#^(mailto:[^\s@]+@[^\s@]+|https://[^\s]+)$#', $subject) !== 1) {
                    $err = 'Der VAPID-Kontakt muss eine mailto:-Adresse oder eine https://-URL sein. Er wurde nicht gespeichert.';
                    $subject = pwaSetting('vapid_subject');
                }
                $values = [
                    'app_name' => mb_substr(trim((string) ($_POST['app_name'] ?? '')), 0, 60),
                    'short_name' => mb_substr(trim((string) ($_POST['short_name'] ?? '')), 0, 12),
                    'install_button' => isset($_POST['install_button']) ? '1' : '0',
                    'reshow_days' => (string) max(1, min(365, (int) ($_POST['reshow_days'] ?? 14))),
                    'push_enabled' => isset($_POST['push_enabled']) ? '1' : '0',
                    'push_banner' => isset($_POST['push_banner']) ? '1' : '0',
                    'stream_check' => isset($_POST['stream_check']) ? '1' : '0',
                    'offline_pages' => isset($_POST['offline_pages']) ? '1' : '0',
                    'splash' => isset($_POST['splash']) ? '1' : '0',
                    'update_banner' => isset($_POST['update_banner']) ? '1' : '0',
                    'shortcuts' => isset($_POST['shortcuts']) ? '1' : '0',
                    'vapid_subject' => mb_substr($subject, 0, 200),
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
            } elseif ($action === 'vapid_generieren') {
                $hadKeys = trim(pwaSetting('vapid_public')) !== '';
                if ($hadKeys && ($_POST['vapid_bestaetigt'] ?? '') !== '1') {
                    $err = 'Bitte das Häkchen setzen: Neue Schlüssel machen alle bestehenden Push-Abos ungültig.';
                } elseif (pwaGenerateVapidKeys() === null) {
                    $err = 'Schlüssel konnten nicht erzeugt werden (OpenSSL/ECDSA auf dem Server prüfen).';
                } else {
                    if ($hadKeys) {
                        // Alte Abos gehören zum alten Schlüssel → löschen,
                        // Mitglieder aktivieren Push einfach neu.
                        if (pwaEnsurePushTables()) {
                            try {
                                getPDO()->exec('DELETE FROM {pwa_push_queue}');
                                getPDO()->exec('DELETE FROM {pwa_push_subscriptions}');
                            } catch (Throwable $ex) {
                            }
                        }
                        $msg = 'Neue VAPID-Schlüssel erzeugt. Alle alten Abos wurden gelöscht — Mitglieder müssen Push neu aktivieren.';
                    } else {
                        $msg = 'VAPID-Schlüssel erzeugt. Push ist jetzt einsatzbereit — am besten gleich mit dem Test-Push prüfen.';
                    }
                    if (function_exists('auditLog')) {
                        auditLog('plugin_einstellungen', 'Plugin „PWA / App installieren": VAPID-Schlüssel erzeugt.');
                    }
                }
            } elseif ($action === 'test_push') {
                if (!pwaVapidReady()) {
                    $err = 'Push ist noch nicht eingerichtet (zuerst VAPID-Schlüssel erzeugen und Push einschalten).';
                } else {
                    $member = function_exists('currentMember') ? currentMember() : null;
                    if ($member === null) {
                        $err = 'Für den Test-Push bitte zusätzlich als Mitglied eingeloggt sein und Push auf diesem Gerät aktiviert haben (Mein Profil → Push-Benachrichtigungen). Alternativ unten eine Ankündigung an alle Abonnenten senden.';
                    } else {
                        $count = pwaEnqueueForMember((int) $member['id'], 'test-' . time(), 'stream',
                            '🔔 Test-Push', 'Es funktioniert! Push-Benachrichtigungen sind aktiv.',
                            pwaBasePath());
                        if ($count === 0) {
                            $err = 'Kein Abo für dein Mitgliedskonto gefunden — bitte zuerst Push auf diesem Gerät aktivieren (Mein Profil) und die Kategorie „Stream-Starts & Ankündigungen" eingeschaltet lassen.';
                        } else {
                            $sent = pwaProcessPushQueue(20);
                            $msg = 'Test-Push eingereiht für ' . $count . ' Gerät(e), gesendet: ' . $sent['sent'] . '.';
                        }
                    }
                }
            } elseif ($action === 'ankuendigung' || $action === 'stream_start') {
                if (!pwaVapidReady()) {
                    $err = 'Push ist noch nicht eingerichtet (zuerst VAPID-Schlüssel erzeugen und Push einschalten).';
                } else {
                    if ($action === 'stream_start') {
                        $channel = function_exists('pluginSetting')
                            ? trim(pluginSetting('twitch-status', 'channel', '')) : '';
                        $title = '🔴 Stream gestartet';
                        $body = 'Der Stream ist jetzt live auf Twitch — komm dazu!';
                        $url = $channel !== '' && preg_match('/^[A-Za-z0-9_]+$/', $channel) === 1
                            ? 'https://www.twitch.tv/' . $channel
                            : pwaBasePath() . 'streams.php';
                        $category = 'stream';
                    } else {
                        $title = mb_substr(trim((string) ($_POST['push_title'] ?? '')), 0, 120);
                        $body = mb_substr(trim((string) ($_POST['push_body'] ?? '')), 0, 300);
                        $url = pwaSafePushUrl(trim((string) ($_POST['push_url'] ?? '')));
                        $category = (string) ($_POST['push_category'] ?? 'stream');
                        if (!isset(pwaPushCategories()[$category])) {
                            $category = 'stream';
                        }
                    }
                    if ($title === '') {
                        $err = 'Bitte einen Titel für die Ankündigung angeben.';
                    } else {
                        $count = pwaEnqueueBroadcast('broadcast-' . time() . '-' . bin2hex(random_bytes(4)),
                            $category, $title, $body, $url);
                        $sent = pwaProcessPushQueue(50);
                        $msg = 'Ankündigung eingereiht für ' . $count . ' Gerät(e), sofort gesendet: '
                            . $sent['sent'] . ($sent['failed'] > 0 ? ', Fehler: ' . $sent['failed'] . ' (wird erneut versucht)' : '') . '.';
                        if (function_exists('auditLog')) {
                            auditLog('plugin_einstellungen', 'Plugin „PWA / App installieren": Push-Ankündigung gesendet („' . $title . '").');
                        }
                    }
                }
            } elseif ($action === 'queue_senden') {
                $sent = pwaProcessPushQueue(100);
                $msg = 'Queue abgearbeitet: ' . $sent['sent'] . ' gesendet, '
                    . $sent['failed'] . ' Fehler, ' . $sent['gone'] . ' tote Abos entfernt.';
            }
        }

        $check = static fn(string $key): string => pwaSetting($key) === '1' ? ' checked' : '';
        $csrf = function_exists('csrf_token') ? csrf_token() : '';
        $base = pwaBasePath();
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || in_array(strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')), ['localhost', '127.0.0.1'], true);
        $vapidPublic = trim(pwaSetting('vapid_public'));
        $stats = pwaPushStats();
        $twitchReady = function_exists('twitchStatusLive');

        admin_page_start('Plugin: PWA / App installieren', 'plugins', [
            'subtitle' => 'Seite als App installierbar machen: Push-Benachrichtigungen, App-Verknüpfungen, Offline-Seiten, Startbildschirme und Update-Hinweis.',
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
  Offline-Seite: <code><?php echo pwaEsc($base . '?pwa=offline'); ?></code><br>
  Push: <?php echo pwaVapidReady() ? '✅ aktiv und eingerichtet' : '❌ noch nicht einsatzbereit (Push einschalten + VAPID-Schlüssel erzeugen)'; ?><br>
  Push-Abos: <?php echo (int) $stats['total']; ?> Gerät(e) von <?php echo (int) $stats['members']; ?> Mitglied(ern)
  (Nachrichten: <?php echo (int) $stats['messages']; ?>, Community: <?php echo (int) $stats['community']; ?>,
  Events: <?php echo (int) $stats['events']; ?>, Stream/Ankündigungen: <?php echo (int) $stats['stream']; ?>),
  wartende Nachrichten: <?php echo (int) $stats['pending']; ?></p>
  <?php if (!$isHttps): ?>
  <p class="alert alert-error">⚠️ Diese Seite läuft gerade nicht über HTTPS. Browser registrieren Service Worker, zeigen den Install-Button und erlauben Push nur über HTTPS (Ausnahme: localhost). Bitte ein SSL-Zertifikat einrichten, sonst bleibt die App wirkungslos.</p>
  <?php endif; ?>
  <?php if (trim(pwaSetting('push_last_error')) !== ''): ?>
  <p class="muted small">Letzter Push-Fehler: <?php echo pwaEsc(pwaSetting('push_last_error')); ?></p>
  <?php endif; ?>
  <p class="muted">So läuft Push: Neue Nachrichten, Community-Benachrichtigungen (Freunde, Wall, Forum), neue Events und Event-Erinnerungen (angemeldete Teilnehmer, 24 h vorher) werden automatisch gepusht — geprüft bei Seitenaufrufen, spätestens nach einer Minute. Stream-Starts werden automatisch erkannt, wenn das Plugin „Twitch-Status" aktiv und mit Client-ID/Secret eingerichtet ist<?php echo $twitchReady ? ' (ist es gerade ✅)' : ' (ist es gerade nicht — dann den „Stream gestartet"-Button unten nutzen)'; ?>. Nur eingeloggte Mitglieder können Push aktivieren, Gäste nie. iOS: Push erst ab iOS 16.4 und nur in der installierten App (Zum Home-Bildschirm).</p>
  <p><img src="<?php echo pwaEsc($base . 'plugins/pwa-app/assets/icon-192.png'); ?>" alt="App-Icon" width="72" height="72" style="border-radius:16px"></p>
</div>

<div class="card">
  <h2>Push einrichten (VAPID-Schlüssel)</h2>
  <?php if ($vapidPublic === ''): ?>
  <p>Noch keine Schlüssel vorhanden. <strong>Einmalig</strong> erzeugen — danach können Mitglieder Push aktivieren. Der private Schlüssel bleibt geheim auf dem Server und wird nirgends angezeigt.</p>
  <?php else: ?>
  <p>✅ Schlüssel vorhanden. Öffentlicher Schlüssel (darf jeder sehen):</p>
  <p><textarea readonly rows="2" style="width:100%" onclick="this.select()"><?php echo pwaEsc($vapidPublic); ?></textarea></p>
  <p class="muted small">Neue Schlüssel nur im Notfall erzeugen: Alle bestehenden Abos werden dabei gelöscht und Mitglieder müssen Push neu aktivieren.</p>
  <?php endif; ?>
  <form method="post" action="" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo pwaEsc($csrf); ?>">
    <input type="hidden" name="pwa_action" value="vapid_generieren">
    <?php if ($vapidPublic !== ''): ?>
    <label><input type="checkbox" name="vapid_bestaetigt" value="1"> Ja, neue Schlüssel erzeugen und alle Abos löschen</label>
    <?php endif; ?>
    <button class="btn" type="submit"><?php echo $vapidPublic === '' ? 'VAPID-Schlüssel erzeugen' : 'Neue VAPID-Schlüssel erzeugen'; ?></button>
  </form>
  <form method="post" action="" class="form-block" style="margin-top:12px">
    <input type="hidden" name="csrf_token" value="<?php echo pwaEsc($csrf); ?>">
    <input type="hidden" name="pwa_action" value="test_push">
    <button class="btn btn-ghost" type="submit">Test-Push an mein Gerät senden</button>
    <span class="muted small">(dafür als Mitglied eingeloggt sein und Push aktiviert haben)</span>
  </form>
</div>

<div class="card">
  <h2>Ankündigung an alle Abonnenten</h2>
  <form method="post" action="" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo pwaEsc($csrf); ?>">
    <input type="hidden" name="pwa_action" value="ankuendigung">
    <label>Titel <input type="text" name="push_title" maxlength="120" placeholder="z. B. Community-Abend heute 20 Uhr!"></label>
    <label>Text <input type="text" name="push_body" maxlength="300" placeholder="Kurzer Text der Benachrichtigung"></label>
    <label>Link beim Antippen <span class="muted small">(interne Seite wie events.php oder Twitch-/YouTube-/Discord-Link; leer = Benachrichtigungen)</span>
      <input type="text" name="push_url" maxlength="500" placeholder="events.php"></label>
    <label>Kategorie
      <select name="push_category">
        <?php foreach (pwaPushCategories() as $cat => $label): ?>
        <option value="<?php echo pwaEsc($cat); ?>"<?php echo $cat === 'stream' ? ' selected' : ''; ?>><?php echo pwaEsc($label); ?></option>
        <?php endforeach; ?>
      </select></label>
    <button class="btn" type="submit">Ankündigung senden</button>
  </form>
  <form method="post" action="" class="form-block" style="margin-top:12px">
    <input type="hidden" name="csrf_token" value="<?php echo pwaEsc($csrf); ?>">
    <input type="hidden" name="pwa_action" value="stream_start">
    <button class="btn btn-ghost" type="submit">🔴 „Stream gestartet" an alle senden</button>
    <span class="muted small">(manuell, falls Twitch-Status nicht eingerichtet ist)</span>
  </form>
  <form method="post" action="" class="form-block" style="margin-top:12px">
    <input type="hidden" name="csrf_token" value="<?php echo pwaEsc($csrf); ?>">
    <input type="hidden" name="pwa_action" value="queue_senden">
    <button class="btn btn-ghost" type="submit">Wartende Push-Nachrichten jetzt senden</button>
  </form>
</div>

<form method="post" action="" class="form-block">
  <input type="hidden" name="csrf_token" value="<?php echo pwaEsc($csrf); ?>">
  <input type="hidden" name="pwa_action" value="einstellungen">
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
    <label><input type="checkbox" name="shortcuts" value="1"<?php echo $check('shortcuts'); ?>> App-Verknüpfungen anzeigen <span class="muted small">(Wall, Forum, Events, Nachrichten bei langem Drücken aufs App-Symbol; Android/Chrome)</span></label>
    <label><input type="checkbox" name="splash" value="1"<?php echo $check('splash'); ?>> Startbildschirme im Rusher-Design <span class="muted small">(Apple-Geräte; Bilder liegen im Plugin unter assets/splash/)</span></label>
    <label><input type="checkbox" name="update_banner" value="1"<?php echo $check('update_banner'); ?>> Update-Hinweis in der App <span class="muted small">(„Neue Version verfügbar – Jetzt laden"; aus = Updates übernehmen sofort und still)</span></label>
  </div>
  <div class="card">
    <h2>Offline-Funktion</h2>
    <label><input type="checkbox" name="offline_pages" value="1"<?php echo $check('offline_pages'); ?>> Zuletzt besuchte Seiten offline lesbar machen</label>
    <p class="muted small">Besuchte Frontend-Seiten werden auf dem Gerät gespeichert und ohne Netz angezeigt (immer frisch vom Server, sobald Netz da ist). Admin-, Install- und Login-Seiten werden nie gespeichert. Achtung: Gespeicherte Seiten bleiben auf dem Gerät des Mitglieds — auf geteilten Geräten besser ausschalten. Mitglieder können die Daten über die Browser-Einstellungen löschen.</p>
  </div>
  <div class="card">
    <h2>Push-Benachrichtigungen</h2>
    <label><input type="checkbox" name="push_enabled" value="1"<?php echo $check('push_enabled'); ?>> Push-Benachrichtigungen einschalten <span class="muted small">(nur für eingeloggte Mitglieder, pro Kategorie abschaltbar in „Mein Profil")</span></label>
    <label><input type="checkbox" name="push_banner" value="1"<?php echo $check('push_banner'); ?>> „Push aktivieren"-Hinweis für Mitglieder anzeigen</label>
    <label><input type="checkbox" name="stream_check" value="1"<?php echo $check('stream_check'); ?>> Stream-Starts automatisch erkennen <span class="muted small">(braucht das Plugin „Twitch-Status" mit Client-ID/Secret; sonst „Stream gestartet"-Button oben)</span></label>
    <label>VAPID-Kontakt <span class="muted small">(mailto:-Adresse oder https://-URL, steht im Push-Token für den Push-Dienst; leer = Seiten-Adresse)</span>
      <input type="text" name="vapid_subject" maxlength="200" value="<?php echo pwaEsc(pwaSetting('vapid_subject')); ?>" placeholder="mailto:deine@mail.de"></label>
  </div>
  <div class="card">
    <h2>Install-Button</h2>
    <label><input type="checkbox" name="install_button" value="1"<?php echo $check('install_button'); ?>> „App installieren"-Hinweis anzeigen <span class="muted small">(nur wenn das Gerät die Installation anbietet bzw. auf iOS Safari als Anleitung; nicht, wenn die App schon installiert ist)</span></label>
    <label>Nach dem Schließen wieder anzeigen nach (Tage)
      <input type="number" name="reshow_days" min="1" max="365" value="<?php echo pwaEsc(pwaSetting('reshow_days')); ?>"></label>
  </div>
  <button class="btn" type="submit">Einstellungen speichern</button>
</form>

<div class="card">
  <h2>Datenschutz-Absatz (fertig zum Einfügen)</h2>
  <p class="muted small">Bitte in die Datenschutzerklärung übernehmen (Admin → System → Einstellungen → „Datenschutz: Freier Text"), sobald Push aktiv ist. Das Plugin ändert die Datenschutzerklärung nicht automatisch.</p>
  <textarea readonly rows="8" style="width:100%" onclick="this.select()"><?php echo pwaEsc(pwaDatenschutzText()); ?></textarea>
</div>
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

// Frontend-Routen (Manifest/Service Worker/Offline/Push) — nicht im
// Admin-/Install-Bereich, nicht auf der CLI. Die Routen laufen über die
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
// Push-Hintergrundlauf am Request-Ende (gedrosselt, Antwort zuerst).
if (PHP_SAPI !== 'cli'
    && !str_contains($pwaScript, '/admin/')
    && !str_contains($pwaScript, '/install/')
    && empty($GLOBALS['pwa_buffer_started'])) {
    $GLOBALS['pwa_buffer_started'] = true;
    ob_start('pwaInject');
    register_shutdown_function(static function (): void {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        pwaRunBackground();
    });
}
