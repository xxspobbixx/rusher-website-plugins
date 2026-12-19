# Rusher-Website Plugins

Offizielles Plugin-Repository für die [Rusher-Website](https://github.com/xxspobbixx/rusher-website)
(Gaming-, Coding- & Streaming-Community, live unter https://forum.rusher2510.de/).

Hier liegen **nur die Plugins** — kein Seiten-Code, keine Konfiguration, keine Zugangsdaten.
Jedes Plugin liegt in einem eigenen Ordner unter `plugins/<slug>/` mit `plugin.json`
(Name, Slug, Version, Beschreibung) und `plugin.php` als Einstieg.

## So funktionieren die Updates

Der **Plugin Manager** der Rusher-Website (Admin → Plugin Manager, ab v7.5) prüft dieses
Repository auf Plugin-Updates:

1. Er liest die Datei `plugins.json` in diesem Repository (Manifest mit Name, Version
   und Pfad je Plugin) über die GitHub-API — das Repository ist öffentlich, es wird
   **kein GitHub-Token** gebraucht.
2. Ist die Version eines Plugins hier höher als die installierte, zeigt der Plugin
   Manager ein Badge „Update auf vX verfügbar".
3. Per Klick auf „Aktualisieren" wird **jedes Plugin einzeln** aktualisiert — wie beim
   Update-Manager der Seite: erst Backup des aktuellen Plugin-Ordners, dann Download
   (Repo-ZIP über codeload.github.com), Entpacken, Prüfen von `plugin.json`
   (Slug + Version), Ersetzen der Dateien, Fertig-Meldung. Einstellungen und der
   Aktiv-Status des Plugins bleiben erhalten; schlägt etwas fehl, bleibt die alte
   Version unverändert.
4. Plugins aus diesem Repository, die noch nicht installiert sind, zeigt der Plugin
   Manager ebenfalls an und kann sie per Klick installieren.

## Neues Plugin / neue Version veröffentlichen

1. Plugin-Ordner unter `plugins/<slug>/` anlegen bzw. aktualisieren.
2. `version` in der `plugin.json` des Plugins erhöhen.
3. Dieselbe Version (und ggf. Name/Beschreibung) in `plugins.json` eintragen —
   Manifest und `plugin.json` müssen übereinstimmen.
4. Committen und pushen. Der Plugin Manager findet das Update bei der nächsten
   Prüfung (automatisch höchstens 1× pro Stunde, oder per Button
   „Nach Plugin-Updates suchen").

## Plugins in diesem Repository (32)

| Plugin | Slug | Version | Beschreibung |
| --- | --- | --- | --- |
| Adventskalender | `adventskalender` | 1.0.0 | 24 Türchen im Dezember mit Punkten, Badges und Streak-Bonus. |
| Ankündigungs-Banner & Laufschrift | `ankuendigung-laufschrift` | 1.0.0 | Ankündigungs-Banner unter dem Header plus Laufschrift (Ticker) oben auf jeder Seite – wie bei Primetime Network. Einstellungen im Plugin Manager. |
| Beispiel-Plugin | `beispiel-plugin` | 1.0 | Beispiel-Plugin für das Plugin-System (v6.8): zeigt nur eine Info-Seite im Admin-Panel. Standardmäßig deaktiviert. |
| Benachrichtigungs-Einstellungen | `benachrichtigungs-einstellungen` | 1.0.0 | Mitglieder schalten Benachrichtigungen pro Typ ein und aus. |
| Besucherstatistik | `besucherstatistik` | 1.0.0 | Datenschutzfreundliche Besucherstatistik: Aufrufe und Besucher pro Tag, Top-Seiten und Herkunfts-Domains — ohne IP-Adressen und ohne Tracking-Cookies. |
| Countdown | `countdown` | 1.0.0 | Countdown bis zum nächsten Event auf der Startseite. |
| Discord-Webhook | `discord-webhook` | 1.0.0 | Sendet neue Wall-Beiträge, Forum-Themen und Events an einen Discord-Webhook. |
| Discord-Server-Widget | `discord-widget` | 1.1.0 | Zeigt das Discord-Server-Widget auf der Startseite: Online-Anzahl, Mitglieder mit Avatar und Status sowie „Discord beitreten“-Button. Ohne aktiviertes Widget fällt es auf den Einladungs-Link zurück (Servername, Mitglieder- und Online-Anzahl). |
| Einladungslink mit Punkten | `einladungslink` | 1.0.0 | Persönlicher Einladungslink je Mitglied: Werber und Eingeladener bekommen Punkte bei der Registrierung. Mit Cookie (30 Tage), IP-Limit gegen Missbrauch und Übersicht im Plugin Manager. |
| E-Mail-Benachrichtigungen | `email-benachrichtigungen` | 1.0.0 | Mitglieder bekommen auf Wunsch E-Mails zu privaten Nachrichten, Freundschaftsanfragen, Events, Wall und Forum (Opt-in pro Typ, SMTP oder PHP mail()). Einstellungen im Plugin Manager. |
| Event-Warteliste | `event-warteliste` | 1.0.0 | Teilnehmerlimit mit Warteliste und automatischem Nachrücken. |
| Events-Plus | `events-plus` | 1.0.0 | Kalender-Export (.ics) für Events und Erinnerung 1 Tag vorher. |
| Fehler-Alarm | `fehler-alarm` | 1.0.0 | Protokolliert fatale PHP-Fehler und zeigt die letzten 50 im Admin. |
| Frage des Tages | `frage-des-tages` | 1.0.0 | Jeden Tag eine Frage — Antworten erst nach der eigenen Antwort sichtbar, +5 Punkte. |
| Freunde-Vorschläge | `freunde-vorschlaege` | 1.0.0 | Zeigt „Kennst du …?“ mit Mitgliedern, die gemeinsame Freunde oder Squads haben. |
| Gäste-Hilfe | `gaeste-hilfe` | 1.0.0 | Hilfe-Chat für Gäste mit FAQ-Stichwortsuche. |
| Hilfe-Chatbot | `hilfe-chatbot` | 1.1.0 | Ausführlicher Hilfe-Bot für die Shoutbox (alle Kanäle, auch Chat-Leiste) mit Moderation und AutoMod: Mitglieder-Befehle (!hilfe, !regeln, !punkte, !event, !report, !wuerfel, !witz), Moderation (!warn, !timeout, !ban, !del, !lock, !userinfo, !modlog, !clearchat, !mute, !slowmode, !pin, !umfrage), AutoMod (Wort-, Link-, Caps-, Spam- und Zalgo-Filter mit Verwarnungs-Eskalation), Timer-Nachrichten, eigene Befehle, FAQ-Auto-Antworten und Mod-Log. Einstellungen im Plugin Manager. |
| Link-Vorschau | `link-vorschau` | 1.0.0 | Zeigt unter Wall-Beiträgen eine Vorschaukarte für den ersten externen Link. |
| Partner-Seiten | `partner-seiten` | 1.0.0 | Partner-Seiten mit Logo, Beschreibung und Kategorien, Klickzähler und Logo-Leiste auf der Startseite. Pflege im Plugin Manager. |
| PWA / App installieren | `pwa-app` | 1.1.0 | Macht die Seite als App installierbar (PWA): Push-Benachrichtigungen, App-Verknüpfungen, Offline-Seiten, Startbildschirme und Update-Hinweis. Einstellungen im Plugin Manager. |
| Quiz-Editor | `quiz-editor` | 1.0.0 | Mitglieder erstellen eigene Quizze — erst nach Freigabe spielbar. |
| Saison-Effekte | `saison-effekte` | 1.0.0 | Schneeflocken im Winter und Konfetti bei Erfolgen. |
| SEO-Paket | `seo-paket` | 1.0.0 | Meta-Tags, Open Graph, Canonical, robots.txt und XML-Sitemap. |
| Spielserver-Status | `spielserver-status` | 1.1.0 | Zeigt den Status eines Spielservers auf der Startseite: Minecraft (Server List Ping mit Spielern, Version, MOTD) oder generischer TCP-Ping (online/offline + Antwortzeit). Mit Cache, ohne externen Dienst. |
| Telegram-Bridge | `telegram-bridge` | 1.0.0 | Sendet neue Wall-Beiträge, Forum-Themen und Events an einen Telegram-Chat. |
| Tickets | `tickets` | 1.0.0 | Support-Tickets für Mitglieder mit Antworten vom Team. |
| Turnier-Brackets | `turnier-brackets` | 1.0.0 | Single-Elimination-Turniere mit Anmeldung, Bracket-Ansicht, Ergebnis-Meldung und Punkten für Platz 1–3. Verwaltung im Plugin Manager, Turnierseite für Mitglieder. |
| Twitch-Status | `twitch-status` | 1.0.0 | Zeigt den Live-Status des Twitch-Kanals auf der Startseite und bei Streams. |
| Versionsverlauf | `versionsverlauf` | 1.0.0 | Sichert alte Stände von Artikeln und News und stellt sie wieder her. |
| Wer ist online | `wer-ist-online` | 1.0.0 | Online-Liste für Mitglieder (Avatar, grober Bereich, online seit), Widget auf der Startseite und Unsichtbar-Schalter. Gäste sehen nur die Anzahl. |
| Willkommens-Paket | `willkommens-paket` | 1.0.0 | Onboarding-Checkliste für neue Mitglieder mit +25 Punkten bei Abschluss. |
| Wochen-Statistik | `wochen-statistik` | 1.0.0 | Wöchentliche Auswertung: Top 5 der Woche, neue Mitglieder, aktivste Themen. |

## Links

- Rusher-Website (Haupt-Repository): https://github.com/xxspobbixx/rusher-website
- Live-Seite: https://forum.rusher2510.de/
