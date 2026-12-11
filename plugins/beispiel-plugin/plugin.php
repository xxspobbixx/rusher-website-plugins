<?php
// Beispiel-Plugin (v6.8) — Einstieg, wird bei jedem Seitenaufruf geladen,
// wenn das Plugin aktiv ist. Definiert nur Funktionen, gibt nichts aus.
// Die Admin-Seite liegt in admin.php und wird über
// admin/plugin.php?plugin=beispiel-plugin geöffnet.
// Standardmäßig deaktiviert — bitte unter System → Plugin Manager aktivieren.
declare(strict_types=1);

/** Kurzer Info-Text des Beispiel-Plugins (nur ein Beispiel). */
function beispielPluginInfo(): string
{
    return 'Beispiel-Plugin — zeigt eine Info-Seite im Admin-Panel.';
}
