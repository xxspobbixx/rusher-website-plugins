<?php
// Gäste-Hilfe (v7.3) — kleiner Hilfe-Chat nur für Gäste (nicht eingeloggt)
// auf hilfe.php: zeigt FAQ-Antworten auf Stichwörter (einfache Suche in
// der FAQ-Tabelle), admin-konfigurierbare Begrüßung + Standardantwort.
declare(strict_types=1);

/** Beste FAQ-Antwort zu einer Frage (Stichwortsuche), oder null. */
function guestHelpFind(string $question): ?array
{
    $question = mb_strtolower(trim($question));
    if ($question === '') {
        return null;
    }
    $words = array_filter(preg_split('/[^a-zäöü0-9]+/u', $question), fn($w) => mb_strlen((string) $w) >= 3);
    if ($words === []) {
        return null;
    }
    try {
        $faqs = getPDO()->query('SELECT * FROM {faq} WHERE visible = 1 ORDER BY id ASC')->fetchAll();
    } catch (Throwable $ex) {
        return null;
    }
    $best = null;
    $bestScore = 0;
    foreach ($faqs as $f) {
        $hay = mb_strtolower((string) $f['question'] . ' ' . (string) $f['answer']);
        $score = 0;
        foreach ($words as $w) {
            if (mb_strpos($hay, (string) $w) !== false) {
                $score++;
            }
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $f;
        }
    }
    return $bestScore > 0 ? $best : null;
}

/** Standardantwort, wenn nichts passt. */
function guestHelpDefaultAnswer(): string
{
    $d = pluginSetting('gaeste-hilfe', 'standard_antwort', '');
    return $d !== '' ? $d : 'Dazu finde ich leider keine Antwort. Bitte registriere dich kostenlos — als Mitglied helfen dir das Team und die Community im Forum weiter.';
}
