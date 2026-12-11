<?php
// Wochen-Statistik (v7.3) — wöchentliche Auswertung auf wochenstatistik.php
// (Mitglieder only): Top 5 der Woche (Punkte, Wall-Beiträge, Forum-Antworten),
// neue Mitglieder der Woche, aktivste Themen — berechnet aus den echten
// Daten der letzten 7 Tage.
declare(strict_types=1);

/** Alle Wochen-Daten (oder [] wenn Tabellen fehlen). */
// v7.3: weeklyStats() liegt als Kern-Funktion in includes/features.php (v7.2) —
// das Plugin nutzt sie direkt, keine eigene Definition (Namens-Kollision vermieden).

