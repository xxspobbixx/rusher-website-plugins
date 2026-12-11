<?php
// Quiz-Editor (v7.3) — Mitglieder erstellen eigene Quizze (3–10 Fragen,
// je 4 Antworten, 1 richtige), andere spielen sie. Neue Quizze erst nach
// Freigabe durch Mod/Admin sichtbar (Moderations-Queue, Typ quiz).
// Tabellen member_quizzes + member_quiz_questions.
declare(strict_types=1);

/** Tabellen vorhanden? */
function memberQuizTableExists(): bool
{
    try {
        $stmt = getPDO()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ("member_quizzes","member_quiz_questions")');
        $stmt->execute();
        return (int) $stmt->fetchColumn() === 2;
    } catch (Throwable $ex) {
        return false;
    }
}

/** Eigenes Quiz anlegen (Status wartet auf Freigabe). */
function memberQuizCreate(int $memberId, string $title, array $questions): array
{
    if (!isPluginActive('quiz-editor')) {
        return ['ok' => false, 'error' => 'Der Quiz-Editor ist deaktiviert.'];
    }
    $title = trim($title);
    if ($title === '' || mb_strlen($title) > 150) {
        return ['ok' => false, 'error' => 'Bitte einen Titel (max. 150 Zeichen) angeben.'];
    }
    if (count($questions) < 3 || count($questions) > 10) {
        return ['ok' => false, 'error' => 'Ein Quiz braucht 3 bis 10 Fragen.'];
    }
    foreach ($questions as $q) {
        if (trim((string) ($q['frage'] ?? '')) === '') {
            return ['ok' => false, 'error' => 'Jede Frage braucht einen Text.'];
        }
        $answers = array_values(array_filter(array_map('trim', (array) ($q['antworten'] ?? [])), fn($a) => $a !== ''));
        if (count($answers) !== 4) {
            return ['ok' => false, 'error' => 'Jede Frage braucht genau 4 Antworten.'];
        }
        $correct = (int) ($q['richtig'] ?? 0);
        if ($correct < 1 || $correct > 4) {
            return ['ok' => false, 'error' => 'Jede Frage braucht eine richtige Antwort (1–4).'];
        }
    }
    $pdo = getPDO();
    $pdo->prepare('INSERT INTO {member_quizzes} (member_id, title, status) VALUES (:m, :t, "wartet")')
        ->execute([':m' => $memberId, ':t' => $title]);
    $quizId = (int) $pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO {member_quiz_questions} (quiz_id, question, answer1, answer2, answer3, answer4, correct) VALUES (:q, :f, :a1, :a2, :a3, :a4, :c)');
    foreach ($questions as $q) {
        $a = array_values(array_map('trim', (array) $q['antworten']));
        $ins->execute([':q' => $quizId, ':f' => trim((string) $q['frage']), ':a1' => $a[0], ':a2' => $a[1], ':a3' => $a[2], ':a4' => $a[3], ':c' => (int) $q['richtig']]);
    }
    return ['ok' => true, 'id' => $quizId];
}

/** Quiz freigeben/ablehnen (Mod/Admin). */
function memberQuizSetStatus(int $quizId, string $status): bool
{
    if (!in_array($status, ['freigegeben', 'abgelehnt'], true)) {
        return false;
    }
    getPDO()->prepare('UPDATE {member_quizzes} SET status = :s WHERE id = :q')->execute([':s' => $status, ':q' => $quizId]);
    return true;
}

/** Freigegebene Quizze (Liste). */
function memberQuizListApproved(): array
{
    if (!memberQuizTableExists()) {
        return [];
    }
    $stmt = getPDO()->query("SELECT q.*, m.display_name FROM {member_quizzes} q JOIN {members} m ON m.id = q.member_id WHERE q.status = 'freigegeben' ORDER BY q.created_at DESC");
    return $stmt->fetchAll();
}

/** Fragen eines Quiz (ohne „richtig" für Spieler — nur für Auswertung). */
function memberQuizQuestions(int $quizId, bool $withCorrect = false): array
{
    $cols = $withCorrect ? '*' : 'id, quiz_id, question, answer1, answer2, answer3, answer4';
    $stmt = getPDO()->prepare("SELECT {$cols} FROM {member_quiz_questions} WHERE quiz_id = :q ORDER BY id ASC");
    $stmt->execute([':q' => $quizId]);
    return $stmt->fetchAll();
}

/** Quiz spielen: Antworten auswerten (richtige Anzahl), +2 Punkte pro richtige Antwort (max. 1x/Quiz und Mitglied — ref_key). */
function memberQuizPlay(int $memberId, int $quizId, array $answers): array
{
    if (!isPluginActive('quiz-editor')) {
        return ['ok' => false, 'error' => 'Der Quiz-Editor ist deaktiviert.'];
    }
    $stmt = getPDO()->prepare("SELECT * FROM {member_quizzes} WHERE id = :q AND status = 'freigegeben'");
    $stmt->execute([':q' => $quizId]);
    if ($stmt->fetch() === false) {
        return ['ok' => false, 'error' => 'Dieses Quiz ist nicht freigegeben.'];
    }
    $questions = memberQuizQuestions($quizId, true);
    $correct = 0;
    foreach ($questions as $q) {
        if ((int) ($answers[(int) $q['id']] ?? 0) === (int) $q['correct']) {
            $correct++;
        }
    }
    if ($correct > 0 && function_exists('v70Award')) {
        v70Award($memberId, 'quiz_mitglied', $correct * 2, 'quiz-mitglied-' . $quizId . '-' . $memberId);
    }
    return ['ok' => true, 'correct' => $correct, 'total' => count($questions), 'points' => $correct * 2];
}
