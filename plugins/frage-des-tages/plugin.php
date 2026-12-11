<?php
// Frage des Tages (v7.3) — jeden Tag eine Frage (frage.php, nur Mitglieder).
// Antworten anderer erst nach der eigenen Antwort sichtbar, +5 Punkte
// pro Antwort (1x/Tag, ref_key-Schutz). Fragen rotieren aus der Tabelle
// daily_questions (Tag im Jahr modulo Anzahl).
declare(strict_types=1);

/** Fragen-Tabelle vorhanden? */
function dailyQuestionTableExists(): bool
{
    try {
        $stmt = getPDO()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t');
        $stmt->execute([':t' => 'daily_questions']);
        return (int) $stmt->fetchColumn() > 0;
    } catch (Throwable $ex) {
        return false;
    }
}

/** Die Frage von heute (oder null). */
function dailyQuestionToday(): ?array
{
    if (!dailyQuestionTableExists()) {
        return null;
    }
    $all = getPDO()->query('SELECT * FROM {daily_questions} ORDER BY id ASC')->fetchAll();
    if ($all === []) {
        return null;
    }
    $idx = ((int) date('z')) % count($all);
    return $all[$idx];
}

/** Hat das Mitglied heute schon geantwortet? */
function dailyQuestionAnswered(int $memberId, int $questionId): bool
{
    if (!dailyQuestionTableExists()) {
        return false;
    }
    $stmt = getPDO()->prepare('SELECT COUNT(*) FROM {daily_answers} WHERE member_id = :m AND question_id = :q AND DATE(created_at) = CURDATE()');
    $stmt->execute([':m' => $memberId, ':q' => $questionId]);
    return (int) $stmt->fetchColumn() > 0;
}

/** Antworten auf die heutige Frage (für die Anzeige nach eigener Antwort). */
function dailyQuestionAnswers(int $questionId): array
{
    if (!dailyQuestionTableExists()) {
        return [];
    }
    $stmt = getPDO()->prepare('SELECT a.*, m.display_name, m.username FROM {daily_answers} a JOIN {members} m ON m.id = a.member_id WHERE a.question_id = :q AND DATE(a.created_at) = CURDATE() ORDER BY a.created_at ASC, a.id ASC');
    $stmt->execute([':q' => $questionId]);
    return $stmt->fetchAll();
}

/** Antwort speichern (+5 Punkte, 1x/Tag). */
function dailyQuestionAnswer(int $memberId, int $questionId, string $answer): array
{
    if (!isPluginActive('frage-des-tages')) {
        return ['ok' => false, 'error' => 'Die Frage des Tages ist deaktiviert.'];
    }
    $answer = trim($answer);
    if ($answer === '' || mb_strlen($answer) > 500) {
        return ['ok' => false, 'error' => 'Bitte eine Antwort (max. 500 Zeichen) schreiben.'];
    }
    if (dailyQuestionAnswered($memberId, $questionId)) {
        return ['ok' => false, 'error' => 'Du hast heute schon geantwortet.'];
    }
    getPDO()->prepare('INSERT INTO {daily_answers} (question_id, member_id, answer) VALUES (:q, :m, :a)')
        ->execute([':q' => $questionId, ':m' => $memberId, ':a' => $answer]);
    if (function_exists('v70Award')) {
        v70Award($memberId, 'frage_tages', 5, 'frage-tages-' . date('Y-m-d') . '-' . $memberId);
    }
    return ['ok' => true, 'msg' => 'Danke für deine Antwort — +5 Punkte! Jetzt siehst du auch die Antworten der anderen.'];
}
