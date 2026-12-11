<?php
// Saison-Effekte (v7.3) — Schneeflocken im Winter (Dezember–Februar) und
// Konfetti bei Erfolgen (Badge-Freischaltung, Level-Up). Reines JS/CSS,
// abschaltbar über die Plugin-Einstellungen.
declare(strict_types=1);

/** Ist gerade Winter (Dezember, Januar, Februar)? */
function saisonIsWinter(): bool
{
    return in_array((int) date('n'), [12, 1, 2], true);
}

/** Effekt-HTML für den Footer (Script + Canvas, '' wenn inaktiv/aus). */
function saisonEffectsHtml(): string
{
    if (!isPluginActive('saison-effekte')) {
        return '';
    }
    $snow = pluginSetting('saison-effekte', 'schnee', '1') === '1' && saisonIsWinter();
    $confetti = pluginSetting('saison-effekte', 'konfetti', '1') === '1';
    $showConfetti = false;
    if ($confetti && session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['konfetti'])) {
        $showConfetti = true;
        unset($_SESSION['konfetti']);
    }
    if (!$snow && !$showConfetti) {
        return '';
    }
    $html = '<script src="' . e(asset('assets/js/saison-effekte.js')) . '"></script>';
    $html .= '<script>window.R2510_SAISON = {schnee: ' . ($snow ? 'true' : 'false') . ', konfetti: ' . ($showConfetti ? 'true' : 'false') . '};</script>';
    return $html;
}
