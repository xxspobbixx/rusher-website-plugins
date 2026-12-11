<?php
// Fehler-Alarm (v7.3) — protokolliert fatale PHP-Fehler (E_ERROR/E_PARSE)
// in der Tabelle error_log (nur Datei/Zeile/Meldung gekürzt, ohne
// Passwörter/Geheimnisse) und zeigt die letzten 50 in der Admin-Seite.
// Kein Mail-Versand (kein SMTP eingerichtet). Registriert sich beim Laden
// (nur wenn das Plugin aktiv ist — loadActivePlugins lädt nur aktive).
declare(strict_types=1);

/** Fehler in error_log schreiben (max. 500 Zeichen Meldung). */
function errorAlarmLog(string $type, string $message, string $file, int $line): void
{
    $message = mb_substr($message, 0, 500);
    $file = mb_substr($file, 0, 255);
    try {
        getPDO()->prepare('INSERT INTO {error_log} (type, message, file, line) VALUES (:t, :m, :f, :l)')
            ->execute([':t' => $type, ':m' => $message, ':f' => $file, ':l' => $line]);
    } catch (Throwable $ex) {
    }
}

/** Shutdown-Handler für fatale Fehler. */
function errorAlarmShutdown(): void
{
    $err = error_get_last();
    if ($err === null) {
        return;
    }
    if (!in_array((int) ($err['type'] ?? 0), [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }
    errorAlarmLog('fatal', (string) ($err['message'] ?? ''), (string) ($err['file'] ?? ''), (int) ($err['line'] ?? 0));
}

/** Error-Handler für schwere Fehler (E_ERROR/E_PARSE — die anderen
 * lässt PHP normal weiterlaufen). */
function errorAlarmHandler(int $errno, string $errstr, string $errfile, int $errline): bool
{
    if (in_array($errno, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        errorAlarmLog('error', $errstr, $errfile, $errline);
    }
    return false; // PHP soll den Fehler normal weiterbehandeln.
}

// Registrierung beim Laden des Plugins (nur aktive Plugins werden geladen).
register_shutdown_function('errorAlarmShutdown');
set_error_handler('errorAlarmHandler');
