<?php
// Hilfe-Chatbot (Plugin, v1.1.0) — ausführlicher Bot für die Shoutbox
// (alle Kanäle, auch die Kanal-Tabs der Chat-Leiste, weil beides dieselbe
// Tabelle `shoutbox` nutzt). Mitglieder-Befehle (!hilfe, !regeln, !punkte,
// !event, !wuerfel, !witz, !report, !umfrage abstimmen …), Moderations-
// Befehle (!clearchat, !del/!purge, !mute/!timeout, !warn/!warnungen/
// !unwarn, !ban/!unban (Chat-Sperre), !lock/!unlock, !userinfo, !modlog,
// !slowmode, !pin/!unpin, !ankuendigung, !umfrage), AutoMod (Wortfilter,
// Link-Filter inkl. Discord-Einladungen, Caps-, Spam-/Flood-, Mention-,
// Emoji- und Zalgo-Filter; Aktion je Filter: löschen / + Verwarnung /
// + Mute; gelöschte Nachrichten sind im Mod-Log wiederherstellbar),
// Eskalation (Verwarnungen → Auto-Mute → Chat-Sperre), Timer-Nachrichten,
// eigene Befehle, FAQ-Auto-Antworten, Willkommens-Nachricht, Cooldowns
// und Befehls-/Mod-Log. Einstellungen: Admin → Plugin Manager →
// „Hilfe-Chatbot" → Einstellungen.
//
// Technik (keine Kern-Dateien nötig):
// 1) Das Plugin wird von includes/functions.php bei jedem Request geladen
//    (loadActivePlugins). Beim Laden verarbeitet es neue, noch nicht
//    verarbeitete Shoutbox-Nachrichten (Marker: Einstellung last_id +
//    Claim-Tabelle hilfe_bot_processed, damit parallele Requests nichts
//    doppelt ausführen) und postet Bot-Antworten als eigenes, klar
//    markiertes Bot-Mitglied (🤖 Name [Bot]) in denselben Kanal.
//    Dadurch erscheint die Antwort beim Chat-Leisten-Polling (5 s) und
//    beim nächsten Seitenaufruf.
// 2) Zusätzlich läuft ein Output-Buffer: Er verarbeitet Nachrichten, die
//    während des Requests gepostet wurden (Shoutbox-Formular), und hängt
//    die Bot-Antwort direkt in die gerenderte Nachrichtenliste ein, zeigt
//    die angepinnte Nachricht über der Shoutbox und markiert Bot-Nachrichten
//    mit einem „BOT"-Badge. JSON-/AJAX-Antworten (kein </html>) bleiben
//    unverändert.
// 3) Mute/Slowmode: Das Plugin läuft VOR dem Core-Posting-Handler
//    (shoutbox.php / chat-api.php channel_send) und blockiert dort
//    stummgeschaltete Mitglieder bzw. zu schnelle Nachrichten. !mute nutzt
//    zusätzlich die vorhandene Chat-Sperre (members.chat_banned), damit die
//    Sperre auch ohne Plugin greift; die eigene Tabelle hilfe_bot_mutes
//    speichert Dauer/Grund und hebt die Sperre nach Ablauf wieder auf.
// Private 1-zu-1- und Gruppen-Chats werden bewusst NICHT bedient: Der Bot
// ist dort kein Teilnehmer und soll keine privaten Nachrichten lesen.
// !kick gibt es nicht (in der Shoutbox gibt es keine Anwesenheit, aus der
// man jemanden werfen könnte) — dafür !mute.
declare(strict_types=1);

if (!function_exists('hbSlug')) {
    function hbSlug(): string
    {
        return 'hilfe-chatbot';
    }
}

if (!function_exists('hbDefaults')) {
    /** Standard-Einstellungen (gelten, solange nichts gespeichert ist). */
    function hbDefaults(): array
    {
        return [
            'bot_on' => '1',
            'prefix' => '!',
            'bot_name' => 'Hilfe-Bot',
            'bot_emoji' => '🤖',
            'cooldown' => '5',
            'global_limit' => '30',
            'unknown_hint' => '1',
            'welcome_on' => '1',
            'welcome_text' => '👋 Willkommen in der Shoutbox, {user}! Schreib {prefix}hilfe, wenn du wissen willst, was ich kann.',
            'faq_on' => '1',
            'faq_cooldown' => '60',
            'rules_text' => 'Sei freundlich, kein Spam, keine Beleidigungen, keine Werbung ohne Erlaubnis.',
            'discord_url' => '',
            'twitch_url' => '',
            'youtube_url' => '',
            'server_text' => 'Unsere Spielserver findest du in der Community — frag einfach im Kanal „Gaming" nach den aktuellen Adressen.',
            'server_url' => '',
            'jokes' => "Warum können Geister so schlecht lügen? Weil man durch sie hindurchsieht.\n"
                . "Was macht ein Pirat am Computer? Er drückt die Enter-Taste.\n"
                . "Warum hat der Computer schlechte Laune? Er hat zu viele Windows offen.\n"
                . "Wie nennt man einen Bumerang, der nicht zurückkommt? Stock.\n"
                . "Was sagt ein großer Stift zum kleinen? Wachs-mal-Stift!\n"
                . "Warum gehen Ameisen nicht in die Kirche? Sie sind Insekten.\n"
                . "Was ist orange und geht über die Berge? Eine Wanderine.\n"
                . "Warum können Skelette nicht streiten? Sie haben kein Rückgrat.",
            'quotes' => "„Der beste Weg, die Zukunft vorherzusagen, ist, sie zu erfinden.“\n"
                . "„Zuerst ignorieren sie dich, dann lachen sie über dich, dann bekämpfen sie dich, dann gewinnst du.“\n"
                . "„Es ist nie zu spät, das zu werden, was man hätte sein können.“\n"
                . "„Wer kämpft, kann verlieren. Wer nicht kämpft, hat schon verloren.“\n"
                . "„Phantasie ist wichtiger als Wissen.“",
            'pin_text' => '',
            'pin_channel' => '',
            'pin_by' => '',
            'slowmode' => '0',
            'last_id' => '',
            'last_faq_at' => '0',
            'bot_member_id' => '0',
            'setup_done' => '',
            'faq_seeded' => '',
            // --- v1.1.0: Moderation + AutoMod ---
            'del_max' => '100',
            'locked_channels' => '',
            'warn_expire_days' => '30',
            'escalation_mute_at' => '3',
            'escalation_mute_minutes' => '60',
            'escalation_ban_at' => '5',
            'automod_on' => '1',
            'automod_notice' => '1',
            'automod_mute_minutes' => '10',
            'automod_exempt_mod' => '1',
            'automod_exempt_admin' => '1',
            'automod_exempt_channels' => '',
            'am_word_on' => '1',
            'am_word_action' => 'delete_warn',
            'am_word_mode' => 'whole',
            'am_word_blacklist' => '',
            'am_word_whitelist' => '',
            'am_link_on' => '1',
            'am_link_action' => 'delete',
            'am_link_min_age_days' => '1',
            'am_link_min_points' => '0',
            'am_link_whitelist' => "rusher2510.de\nyoutube.com\nyoutu.be\ntwitch.tv\ngithub.com",
            'am_discord_invite_on' => '1',
            'am_caps_on' => '1',
            'am_caps_action' => 'delete',
            'am_caps_percent' => '70',
            'am_caps_min_length' => '10',
            'am_spam_on' => '1',
            'am_spam_action' => 'delete_warn',
            'am_spam_count' => '5',
            'am_spam_seconds' => '10',
            'am_repeat_count' => '3',
            'am_mention_max' => '5',
            'am_emoji_max' => '10',
            'am_zalgo_on' => '1',
            'am_zalgo_action' => 'delete',
            'am_zalgo_max' => '10',
            'timer_on' => '0',
            'timer_interval_min' => '30',
            'timer_active_window_min' => '15',
            'timer_channel' => 'allgemein',
            'timer_messages' => '',
            'last_timer_at' => '0',
            'timer_index' => '0',
            'setup_v110' => '',
        ];
    }
}

if (!function_exists('hbSetting')) {
    function hbSetting(string $key): string
    {
        $defaults = hbDefaults();
        $default = $defaults[$key] ?? '';
        if (function_exists('pluginSetting')) {
            return pluginSetting(hbSlug(), $key, $default);
        }
        if (function_exists('setting')) {
            return setting('plugin_' . hbSlug() . '_' . $key, $default);
        }
        return $default;
    }
}

if (!function_exists('hbSetSetting')) {
    function hbSetSetting(string $key, string $value): void
    {
        if (function_exists('pluginSetSetting')) {
            pluginSetSetting(hbSlug(), $key, $value);
        } elseif (function_exists('setSetting')) {
            setSetting('plugin_' . hbSlug() . '_' . $key, $value);
        }
    }
}

if (!function_exists('hbEsc')) {
    function hbEsc(string $value): string
    {
        return function_exists('e')
            ? e($value)
            : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('hbPrefix')) {
    /** Befehls-Präfix (1–3 Zeichen, Standard „!"). */
    function hbPrefix(): string
    {
        $p = trim(hbSetting('prefix'));
        if ($p === '' || mb_strlen($p) > 3 || preg_match('/[\s<>\"\']/', $p) === 1) {
            return '!';
        }
        return $p;
    }
}

if (!function_exists('hbUrl')) {
    /** Interne Seiten-URL (relativ zur Seiten-Wurzel, mit BASE_URL). */
    function hbUrl(string $path): string
    {
        $base = defined('BASE_URL') ? (string) BASE_URL : '';
        return rtrim($base, '/') . '/' . ltrim($path, '/');
    }
}

if (!function_exists('hbCommands')) {
    /**
     * Alle eingebauten Befehle: name => [Rolle, Kurzbeschreibung].
     * Rolle: member = alle Mitglieder, mod = Moderator/Admin.
     * Aliase stehen in hbAliases().
     */
    function hbCommands(): array
    {
        return [
            'hilfe' => ['member', 'Befehlsliste anzeigen'],
            'regeln' => ['member', 'Regeln + Link'],
            'discord' => ['member', 'Discord-Link'],
            'twitch' => ['member', 'Twitch-Link'],
            'youtube' => ['member', 'YouTube-Link'],
            'stream' => ['member', 'Nächster Stream / nächstes Event'],
            'event' => ['member', 'Nächstes Event + Teilnehmer'],
            'punkte' => ['member', 'Eigene Punkte + Level'],
            'rang' => ['member', 'Eigener Rang in der Punkte-Rangliste'],
            'online' => ['member', 'Wer ist online?'],
            'mitgliedseit' => ['member', 'Seit wann bist du Mitglied?'],
            'wuerfel' => ['member', 'Würfeln, z. B. !wuerfel 20 oder !wuerfel 2w6'],
            'muenze' => ['member', 'Münze werfen (Kopf/Zahl)'],
            '8ball' => ['member', 'Magische 8-Kugel: !8ball <Frage>'],
            'witz' => ['member', 'Zufälliger Witz'],
            'zitat' => ['member', 'Zufälliges Zitat'],
            'server' => ['member', 'Spielserver-Info'],
            'shop' => ['member', 'Punkte-Shop + eigene Punkte'],
            'vote' => ['member', 'Bei laufender Umfrage abstimmen: !vote ja/nein'],
            'report' => ['member', 'Mitglied an die Moderation melden: !report <Name> [Grund]'],
            'clearchat' => ['mod', 'Shoutbox leeren (optional: Anzahl)'],
            'del' => ['mod', 'Letzte Nachrichten löschen: !del <Anzahl> oder !del <Name> <Anzahl>'],
            'purge' => ['mod', 'Wie !del: !purge <Anzahl> oder !purge <Name> <Anzahl>'],
            'mute' => ['mod', 'Mitglied stummschalten: !mute <Name> <Minuten> [Grund]'],
            'unmute' => ['mod', 'Stummschaltung aufheben: !unmute <Name>'],
            'timeout' => ['mod', 'Wie !mute: !timeout <Name> <Minuten> [Grund]'],
            'untimeout' => ['mod', 'Timeout aufheben: !untimeout <Name>'],
            'warn' => ['mod', 'Verwarnung: !warn <Name> [Grund]'],
            'warnungen' => ['member', 'Eigene Verwarnungen (Mods: !warnungen <Name>)'],
            'unwarn' => ['mod', 'Letzte Verwarnung entfernen: !unwarn <Name>'],
            'ban' => ['mod', 'Chat-Sperre: !ban <Name> [Grund]'],
            'unban' => ['mod', 'Chat-Sperre aufheben: !unban <Name>'],
            'lock' => ['mod', 'Kanal sperren (nur Team darf schreiben)'],
            'unlock' => ['mod', 'Kanal wieder öffnen'],
            'userinfo' => ['mod', 'Mitglied-Info: !userinfo <Name>'],
            'modlog' => ['mod', 'Letzte Moderations-Aktionen: !modlog [Anzahl]'],
            'slowmode' => ['mod', 'Slowmode: !slowmode <Sekunden> oder !slowmode aus'],
            'pin' => ['mod', 'Nachricht über der Shoutbox anpinnen: !pin <Text>'],
            'unpin' => ['mod', 'Angepinnte Nachricht entfernen'],
            'ankuendigung' => ['mod', 'Ankündigung als Bot posten: !ankuendigung <Text>'],
            'umfrage' => ['mod', 'Umfrage starten/beenden: !umfrage <Frage> / !umfrage ende'],
            'kick' => ['mod', 'Nicht verfügbar (dafür !mute) — erklärt der Bot'],
        ];
    }
}

if (!function_exists('hbAliases')) {
    function hbAliases(): array
    {
        return [
            'help' => 'hilfe', 'befehle' => 'hilfe', 'commands' => 'hilfe',
            'rules' => 'regeln', 'punkte' => 'punkte', 'points' => 'punkte',
            'rank' => 'rang', 'dice' => 'wuerfel', 'roll' => 'wuerfel',
            'coin' => 'muenze', 'coinflip' => 'muenze', 'joke' => 'witz',
            'quote' => 'zitat', 'clear' => 'clearchat',
            'announce' => 'ankuendigung', 'poll' => 'umfrage',
            'abstimmen' => 'vote', 'ja' => 'vote', 'nein' => 'vote',
            'melden' => 'report', 'warnung' => 'warn', 'warnings' => 'warnungen',
            'chatban' => 'ban', 'sperren' => 'lock', 'entsperren' => 'unlock',
            'whois' => 'userinfo', 'loeschen' => 'del', 'löschen' => 'del',
        ];
    }
}

if (!function_exists('hbCmdEnabled')) {
    function hbCmdEnabled(string $name): bool
    {
        return hbSetting('cmd_' . $name) !== '0';
    }
}

if (!function_exists('hbRoleRank')) {
    function hbRoleRank(string $role): int
    {
        return ['member' => 1, 'mod' => 2, 'admin' => 3][$role] ?? 1;
    }
}

if (!function_exists('hbMemberRole')) {
    /**
     * Rolle eines Mitglieds für Bot-Befehle: admin / mod / member.
     * Berücksichtigt members.role, Gruppen-Slug (member_groups) und einen
     * verknüpften Panel-Admin (users mit gleichem Benutzernamen) — eigene
     * SQL-Abfragen, weil permissions.php beim Laden des Plugins noch nicht
     * eingebunden sein muss.
     */
    function hbMemberRole(array $member): string
    {
        $role = (string) ($member['role'] ?? 'member');
        if ($role === 'admin') {
            return 'admin';
        }
        try {
            $pdo = getPDO();
            $gid = (int) ($member['group_id'] ?? 0);
            if ($gid > 0) {
                $stmt = $pdo->prepare('SELECT slug FROM {member_groups} WHERE id = :g LIMIT 1');
                $stmt->execute([':g' => $gid]);
                $slug = (string) ($stmt->fetchColumn() ?: '');
                if ($slug === 'admin') {
                    return 'admin';
                }
                if ($slug === 'moderator') {
                    return 'mod';
                }
                // Eigene Gruppen mit Moderations-Recht zählen als Mod.
                $stmt = $pdo->prepare("SELECT allowed FROM {group_permissions} WHERE group_id = :g AND permission_key IN ('moderate.chat', 'shoutbox_delete_other') LIMIT 2");
                $stmt->execute([':g' => $gid]);
                foreach ($stmt->fetchAll() as $row) {
                    if ((int) $row['allowed'] === 1) {
                        return 'mod';
                    }
                }
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM {users} WHERE username = :u');
            $stmt->execute([':u' => (string) ($member['username'] ?? '')]);
            if ((int) $stmt->fetchColumn() > 0) {
                return 'admin';
            }
        } catch (Throwable $ex) {
        }
        return $role === 'moderator' ? 'mod' : 'member';
    }
}

if (!function_exists('hbAudit')) {
    /** Eintrag ins vorhandene Admin-Audit-Log (falls Tabelle da ist). */
    function hbAudit(string $action, string $details): void
    {
        try {
            getPDO()->prepare('INSERT INTO {admin_audit_log} (admin_id, admin_username, action, details, ip) VALUES (:aid, :auser, :act, :det, :ip)')
                ->execute([
                    ':aid' => (int) ($_SESSION['admin_id'] ?? 0),
                    ':auser' => mb_substr((string) ($_SESSION['admin_user'] ?? 'Hilfe-Chatbot'), 0, 100),
                    ':act' => mb_substr($action, 0, 100),
                    ':det' => mb_substr($details, 0, 500),
                    ':ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                ]);
        } catch (Throwable $ex) {
            // Audit darf nie etwas brechen.
        }
    }
}

if (!function_exists('hbLog')) {
    /** Befehls-Log (wer, was, wo, Erfolg/Abgelehnt). */
    function hbLog(int $memberId, string $username, string $command, string $channel, bool $success, string $details = ''): void
    {
        try {
            getPDO()->prepare('INSERT INTO {hilfe_bot_log} (member_id, username, command, channel, success, details) VALUES (:m, :u, :c, :ch, :s, :d)')
                ->execute([
                    ':m' => $memberId,
                    ':u' => mb_substr($username, 0, 100),
                    ':c' => mb_substr($command, 0, 100),
                    ':ch' => mb_substr($channel, 0, 20),
                    ':s' => $success ? 1 : 0,
                    ':d' => mb_substr($details, 0, 500),
                ]);
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('hbModLog')) {
    /** Mod-Log-Eintrag (Moderations-Aktionen + AutoMod-Treffer). */
    function hbModLog(string $type, string $actor, int $targetId, string $targetUsername, string $channel, string $details, string $excerpt = '', int $shoutboxId = 0): void
    {
        try {
            getPDO()->prepare('INSERT INTO {hilfe_bot_modlog} (type, actor, target_member_id, target_username, channel, details, message_excerpt, shoutbox_id) VALUES (:t, :a, :tid, :tu, :c, :d, :e, :sid)')
                ->execute([
                    ':t' => mb_substr($type, 0, 30),
                    ':a' => mb_substr($actor, 0, 100),
                    ':tid' => $targetId,
                    ':tu' => mb_substr($targetUsername, 0, 100),
                    ':c' => mb_substr($channel, 0, 20),
                    ':d' => mb_substr($details, 0, 500),
                    ':e' => mb_substr($excerpt, 0, 255),
                    ':sid' => $shoutboxId,
                ]);
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('hbSoftDeleteMessage')) {
    /**
     * Shoutbox-Nachricht „soft" löschen: Original in hilfe_bot_deleted
     * sichern (für Wiederherstellung im Mod-Log), dann aus der Shoutbox
     * entfernen. $msg braucht id, member_id, message, channel.
     */
    function hbSoftDeleteMessage(array $msg, string $by, string $reason): bool
    {
        try {
            $pdo = getPDO();
            $pdo->prepare('INSERT IGNORE INTO {hilfe_bot_deleted} (shoutbox_id, member_id, message, channel, original_created_at, deleted_by, reason) VALUES (:id, :m, :msg, :c, :orig, :by, :r)')
                ->execute([
                    ':id' => (int) $msg['id'],
                    ':m' => (int) $msg['member_id'],
                    ':msg' => mb_substr((string) $msg['message'], 0, 200),
                    ':c' => mb_substr((string) ($msg['channel'] ?? 'allgemein'), 0, 20),
                    ':orig' => (string) ($msg['created_at'] ?? '') !== '' ? (string) $msg['created_at'] : null,
                    ':by' => mb_substr($by, 0, 100),
                    ':r' => mb_substr($reason, 0, 255),
                ]);
            $stmt = $pdo->prepare('DELETE FROM {shoutbox} WHERE id = :id');
            $stmt->execute([':id' => (int) $msg['id']]);
            return $stmt->rowCount() > 0;
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('hbRestoreDeleted')) {
    /** Soft-gelöschte Nachricht wiederherstellen (Original-ID wenn frei). */
    function hbRestoreDeleted(int $shoutboxId): bool
    {
        try {
            $pdo = getPDO();
            $stmt = $pdo->prepare('SELECT * FROM {hilfe_bot_deleted} WHERE shoutbox_id = :id LIMIT 1');
            $stmt->execute([':id' => $shoutboxId]);
            $row = $stmt->fetch();
            if ($row === false) {
                return false;
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM {shoutbox} WHERE id = :id');
            $stmt->execute([':id' => $shoutboxId]);
            if ((int) $stmt->fetchColumn() === 0) {
                $pdo->prepare('INSERT INTO {shoutbox} (id, member_id, message, channel, created_at) VALUES (:id, :m, :msg, :c, :orig)')
                    ->execute([
                        ':id' => $shoutboxId,
                        ':m' => (int) $row['member_id'],
                        ':msg' => (string) $row['message'],
                        ':c' => (string) $row['channel'],
                        ':orig' => (string) ($row['original_created_at'] ?? '') !== '' ? (string) $row['original_created_at'] : date('Y-m-d H:i:s'),
                    ]);
            } else {
                $pdo->prepare('INSERT INTO {shoutbox} (member_id, message, channel) VALUES (:m, :msg, :c)')
                    ->execute([':m' => (int) $row['member_id'], ':msg' => (string) $row['message'], ':c' => (string) $row['channel']]);
            }
            $pdo->prepare('DELETE FROM {hilfe_bot_deleted} WHERE shoutbox_id = :id')->execute([':id' => $shoutboxId]);
            $pdo->prepare('UPDATE {hilfe_bot_modlog} SET restored = 1 WHERE shoutbox_id = :id')->execute([':id' => $shoutboxId]);
            // Wiederhergestellte Nachricht nicht erneut vom Bot verarbeiten.
            $pdo->prepare('INSERT IGNORE INTO {hilfe_bot_processed} (shoutbox_id) VALUES (:id)')->execute([':id' => $shoutboxId]);
            return true;
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('hbNotifyMember')) {
    /**
     * System-Nachricht an ein Mitglied (Benachrichtigungs-Glocke).
     * Typ „private_message", weil die notifications-ENUM keinen
     * allgemeinen System-Typ hat; der Text erklärt den Anlass.
     */
    function hbNotifyMember(int $memberId, string $message): void
    {
        try {
            if (function_exists('notifyMember')) {
                notifyMember($memberId, 'private_message', hbEnsureBotMember(), null, mb_substr($message, 0, 255), hbUrl('shoutbox.php'));
                return;
            }
            getPDO()->prepare("INSERT INTO {notifications} (member_id, type, actor_member_id, related_id, message, link) VALUES (:m, 'private_message', :a, NULL, :msg, :l)")
                ->execute([':m' => $memberId, ':a' => hbEnsureBotMember(), ':msg' => mb_substr($message, 0, 255), ':l' => hbUrl('shoutbox.php')]);
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('hbTargetGuard')) {
    /** Schutz: Bot und Team können nicht Ziel von Mod-Aktionen sein. */
    function hbTargetGuard(array $target, string $role): ?string
    {
        if ((int) $target['id'] === hbEnsureBotMember()) {
            return 'Mich kannst du nicht moderieren. 😉';
        }
        $targetRole = hbMemberRole($target);
        if ($targetRole === 'admin' || ($targetRole === 'mod' && $role !== 'admin')) {
            return (string) $target['display_name'] . ' kann nicht moderiert werden (Team).';
        }
        return null;
    }
}

if (!function_exists('hbApplyMute')) {
    /** Stummschaltung setzen (Bot-Tabelle + vorhandene Chat-Sperre). */
    function hbApplyMute(array $target, int $minutes, string $by, string $reason): void
    {
        $minutes = max(1, min(10080, $minutes));
        $pdo = getPDO();
        $pdo->prepare('INSERT INTO {hilfe_bot_mutes} (member_id, muted_until, muted_by, reason) VALUES (:m, DATE_ADD(NOW(), INTERVAL :min MINUTE), :by, :r) ON DUPLICATE KEY UPDATE muted_until = VALUES(muted_until), muted_by = VALUES(muted_by), reason = VALUES(reason)')
            ->execute([':m' => (int) $target['id'], ':min' => $minutes, ':by' => mb_substr($by, 0, 100), ':r' => mb_substr($reason, 0, 255)]);
        try {
            $pdo->prepare('UPDATE {members} SET chat_banned = 1 WHERE id = :id')->execute([':id' => (int) $target['id']]);
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('hbLiftMute')) {
    /** Bot-Stummschaltung aufheben. true = es gab eine. */
    function hbLiftMute(int $memberId): bool
    {
        try {
            $pdo = getPDO();
            $stmt = $pdo->prepare('DELETE FROM {hilfe_bot_mutes} WHERE member_id = :m');
            $stmt->execute([':m' => $memberId]);
            if ($stmt->rowCount() === 0) {
                return false;
            }
            // Chat-Sperre nur lösen, wenn keine Bot-Chat-Sperre besteht.
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM {hilfe_bot_chatbans} WHERE member_id = :m');
            $stmt->execute([':m' => $memberId]);
            if ((int) $stmt->fetchColumn() === 0) {
                try {
                    $pdo->prepare('UPDATE {members} SET chat_banned = 0 WHERE id = :id')->execute([':id' => $memberId]);
                } catch (Throwable $ex) {
                }
            }
            return true;
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('hbApplyChatBan')) {
    /** Chat-Sperre setzen (vorhandenes members.chat_banned + Bot-Register). */
    function hbApplyChatBan(array $target, string $by, string $reason): void
    {
        $pdo = getPDO();
        $pdo->prepare('INSERT INTO {hilfe_bot_chatbans} (member_id, banned_by, reason) VALUES (:m, :by, :r) ON DUPLICATE KEY UPDATE banned_by = VALUES(banned_by), reason = VALUES(reason)')
            ->execute([':m' => (int) $target['id'], ':by' => mb_substr($by, 0, 100), ':r' => mb_substr($reason, 0, 255)]);
        try {
            $pdo->prepare('UPDATE {members} SET chat_banned = 1 WHERE id = :id')->execute([':id' => (int) $target['id']]);
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('hbActiveWarningCount')) {
    /** Aktive (nicht abgelaufene) Verwarnungen eines Mitglieds. */
    function hbActiveWarningCount(int $memberId): int
    {
        try {
            $stmt = getPDO()->prepare('SELECT COUNT(*) FROM {hilfe_bot_warnings} WHERE member_id = :m AND active = 1 AND (expires_at IS NULL OR expires_at > NOW())');
            $stmt->execute([':m' => $memberId]);
            return (int) $stmt->fetchColumn();
        } catch (Throwable $ex) {
            return 0;
        }
    }
}

if (!function_exists('hbAddWarning')) {
    /**
     * Verwarnung eintragen + Mitglied benachrichtigen + Eskalation
     * (Auto-Mute / Chat-Sperre) prüfen. Rückgabe: [Anzahl aktiv,
     * Eskalations-Text oder ''].
     */
    function hbAddWarning(array $target, string $by, string $reason, string $source, string $channel): array
    {
        $pdo = getPDO();
        $expireDays = max(0, min(3650, (int) hbSetting('warn_expire_days')));
        $pdo->prepare('INSERT INTO {hilfe_bot_warnings} (member_id, warned_by, reason, source, active, expires_at) VALUES (:m, :by, :r, :s, 1, ' . ($expireDays > 0 ? 'DATE_ADD(NOW(), INTERVAL ' . $expireDays . ' DAY)' : 'NULL') . ')')
            ->execute([':m' => (int) $target['id'], ':by' => mb_substr($by, 0, 100), ':r' => mb_substr($reason, 0, 255), ':s' => mb_substr($source, 0, 20)]);
        $count = hbActiveWarningCount((int) $target['id']);
        hbNotifyMember((int) $target['id'], '⚠️ Du hast eine Verwarnung erhalten' . ($reason !== '' ? ' (Grund: ' . $reason . ')' : '') . '. Aktive Verwarnungen: ' . $count . '. Bitte halte dich an die Regeln.');
        $escalation = '';
        $banAt = (int) hbSetting('escalation_ban_at');
        $muteAt = (int) hbSetting('escalation_mute_at');
        if ($banAt > 0 && $count >= $banAt) {
            hbApplyChatBan($target, 'AutoMod/Eskalation', $count . ' aktive Verwarnungen');
            $escalation = '🚫 Eskalation: ' . (string) $target['display_name'] . ' hat ' . $count . ' aktive Verwarnungen und erhält eine Chat-Sperre.';
            hbModLog('eskalation_ban', $by, (int) $target['id'], (string) $target['username'], $channel, $count . ' aktive Verwarnungen → Chat-Sperre');
            hbAudit('hilfe_bot_eskalation', (string) $target['username'] . ' erhält per Eskalation eine Chat-Sperre (' . $count . ' Verwarnungen).');
            hbNotifyMember((int) $target['id'], '🚫 Du hast eine Chat-Sperre erhalten (' . $count . ' aktive Verwarnungen). Wende dich bei Fragen an die Moderation.');
        } elseif ($muteAt > 0 && $count >= $muteAt) {
            $minutes = max(1, min(10080, (int) hbSetting('escalation_mute_minutes')));
            hbApplyMute($target, $minutes, 'AutoMod/Eskalation', $count . ' aktive Verwarnungen');
            $escalation = '🔇 Eskalation: ' . (string) $target['display_name'] . ' hat ' . $count . ' aktive Verwarnungen und wird ' . $minutes . ' Minuten stummgeschaltet.';
            hbModLog('eskalation_mute', $by, (int) $target['id'], (string) $target['username'], $channel, $count . ' aktive Verwarnungen → Mute ' . $minutes . ' Min.');
            hbAudit('hilfe_bot_eskalation', (string) $target['username'] . ' wird per Eskalation ' . $minutes . ' Minuten stummgeschaltet (' . $count . ' Verwarnungen).');
        }
        return [$count, $escalation];
    }
}

if (!function_exists('hbLockedChannels')) {
    /** Gesperrte Kanäle (!lock) als Liste. */
    function hbLockedChannels(): array
    {
        $out = [];
        foreach (explode(',', hbSetting('locked_channels')) as $channel) {
            $channel = trim($channel);
            if ($channel !== '') {
                $out[] = $channel;
            }
        }
        return $out;
    }
}

if (!function_exists('hbAmExempt')) {
    /** Ist das Mitglied / der Kanal von AutoMod ausgenommen? */
    function hbAmExempt(string $role, string $channel): bool
    {
        if ($role === 'admin' && hbSetting('automod_exempt_admin') === '1') {
            return true;
        }
        if ($role === 'mod' && hbSetting('automod_exempt_mod') === '1') {
            return true;
        }
        foreach (preg_split('/[\s,]+/', hbSetting('automod_exempt_channels')) ?: [] as $exempt) {
            if (trim($exempt) !== '' && trim($exempt) === $channel) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('hbAmNormalize')) {
    /** Text für den Wortfilter normalisieren (klein, Leetspeak, Umlaute). */
    function hbAmNormalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = strtr($text, [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
            '0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's',
            '7' => 't', '@' => 'a', '$' => 's', '€' => 'e',
        ]);
        return $text;
    }
}

if (!function_exists('hbAmWordHit')) {
    /** Wortfilter-Treffer (Blacklist mit * als Platzhalter) oder null. */
    function hbAmWordHit(string $text): ?string
    {
        $blacklist = [];
        foreach (preg_split('/\r\n|\r|\n/', hbSetting('am_word_blacklist')) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $blacklist[] = $line;
            }
        }
        if ($blacklist === []) {
            return null;
        }
        $normalized = hbAmNormalize($text);
        // Whitelist-Phrasen vorher entfernen (sie lösen nie aus).
        foreach (preg_split('/\r\n|\r|\n/', hbSetting('am_word_whitelist')) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $normalized = str_replace(hbAmNormalize($line), ' ', $normalized);
            }
        }
        $wholeWord = hbSetting('am_word_mode') !== 'substring';
        foreach ($blacklist as $entry) {
            $pattern = '';
            foreach (explode('*', hbAmNormalize($entry)) as $i => $part) {
                $pattern .= ($i > 0 ? '.*' : '') . preg_quote($part, '/');
            }
            $regex = $wholeWord
                ? '/(?<![a-z0-9])' . $pattern . '(?![a-z0-9])/u'
                : '/' . $pattern . '/u';
            if (preg_match($regex, $normalized) === 1) {
                return $entry;
            }
        }
        return null;
    }
}

if (!function_exists('hbAmLinkHit')) {
    /**
     * Link-Filter-Treffer als Detail-Text oder null. Discord-
     * Einladungslinks sind separat blockierbar (auch für Alt-Accounts),
     * normale Links nur unterhalb von Kontoalter/Punkte-Schwelle und
     * nicht auf der Domain-Whitelist.
     */
    function hbAmLinkHit(string $text, array $member): ?string
    {
        if (hbSetting('am_discord_invite_on') === '1'
            && preg_match('#(discord\.gg/|discord(?:app)?\.com/invite/)#i', $text) === 1) {
            return 'Discord-Einladungslink';
        }
        $minAge = max(0, (int) hbSetting('am_link_min_age_days'));
        $minPoints = max(0, (int) hbSetting('am_link_min_points'));
        $ageDays = 0;
        $created = strtotime((string) ($member['created_at'] ?? ''));
        if ($created !== false) {
            $ageDays = max(0, (int) floor((time() - $created) / 86400));
        }
        $restricted = ($minAge > 0 && $ageDays < $minAge)
            || ($minPoints > 0 && (int) ($member['points'] ?? 0) < $minPoints);
        if (!$restricted) {
            return null;
        }
        if (preg_match_all('#(?:https?://|www\.)[^\s<]+|(?<![\w@.-])[a-z0-9-]+(?:\.[a-z0-9-]+)+\.(?:de|com|net|org|io|gg|tv|me|info|xyz|top|site|online|club|live|stream|eu|at|ch)(?:/[^\s<]*)?#i', $text, $matches) < 1) {
            return null;
        }
        $whitelist = [];
        foreach (preg_split('/[\s,]+/', hbSetting('am_link_whitelist')) ?: [] as $domain) {
            $domain = mb_strtolower(trim($domain));
            if ($domain !== '') {
                $whitelist[] = $domain;
            }
        }
        foreach ($matches[0] as $link) {
            $host = mb_strtolower((string) preg_replace('#^(?:https?://|www\.)#i', '', $link));
            $host = explode('/', $host)[0];
            $host = explode('?', $host)[0];
            $allowed = false;
            foreach ($whitelist as $domain) {
                if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed) {
                return 'Link von neuem Konto: ' . mb_substr($link, 0, 100);
            }
        }
        return null;
    }
}

if (!function_exists('hbAutoModCheck')) {
    /**
     * Alle AutoMod-Filter gegen eine Nachricht prüfen.
     * Rückgabe: ['filter'=>…, 'label'=>…, 'action'=>…, 'detail'=>…] oder null.
     */
    function hbAutoModCheck(array $msg, array $member, string $role): ?array
    {
        $text = trim((string) ($msg['message'] ?? ''));
        $channel = (string) ($msg['channel'] ?? 'allgemein');
        if ($text === '' || hbAmExempt($role, $channel)) {
            return null;
        }
        $action = static function (string $key): string {
            $value = hbSetting($key);
            return in_array($value, ['delete', 'delete_warn', 'delete_mute'], true) ? $value : 'delete';
        };
        // Wortfilter
        if (hbSetting('am_word_on') === '1') {
            $hit = hbAmWordHit($text);
            if ($hit !== null) {
                return ['filter' => 'wortfilter', 'label' => 'Wortfilter', 'action' => $action('am_word_action'), 'detail' => 'Gesperrtes Wort: ' . $hit];
            }
        }
        // Link-Filter (inkl. Discord-Einladungen)
        if (hbSetting('am_link_on') === '1' || hbSetting('am_discord_invite_on') === '1') {
            $hit = hbAmLinkHit($text, $member);
            if ($hit !== null) {
                return ['filter' => 'linkfilter', 'label' => 'Link-Filter', 'action' => $action('am_link_action'), 'detail' => $hit];
            }
        }
        // Caps-Filter
        if (hbSetting('am_caps_on') === '1') {
            $letters = preg_replace('/[^\p{L}]/u', '', $text) ?? '';
            $length = mb_strlen($letters);
            if ($length >= max(1, (int) hbSetting('am_caps_min_length'))) {
                $upper = mb_strlen(preg_replace('/[^\p{Lu}]/u', '', $text) ?? '');
                $percent = $length > 0 ? (int) round($upper * 100 / $length) : 0;
                if ($percent > max(1, min(100, (int) hbSetting('am_caps_percent')))) {
                    return ['filter' => 'caps', 'label' => 'Caps-Filter', 'action' => $action('am_caps_action'), 'detail' => $percent . '% Großbuchstaben'];
                }
            }
        }
        // Zalgo / Unicode-Spam (kombinierende Zeichen)
        if (hbSetting('am_zalgo_on') === '1') {
            $marks = preg_match_all('/\p{Mn}/u', $text);
            if ($marks !== false && $marks > max(0, (int) hbSetting('am_zalgo_max'))) {
                return ['filter' => 'zalgo', 'label' => 'Zalgo-Filter', 'action' => $action('am_zalgo_action'), 'detail' => $marks . ' kombinierende Zeichen'];
            }
        }
        // Spam: Mentions / Emojis / Flood / Wiederholung
        if (hbSetting('am_spam_on') === '1') {
            $mentions = preg_match_all('/@[\p{L}0-9_-]+/u', $text);
            if ($mentions !== false && $mentions > max(0, (int) hbSetting('am_mention_max'))) {
                return ['filter' => 'mention_spam', 'label' => 'Mention-Spam', 'action' => $action('am_spam_action'), 'detail' => $mentions . ' Erwähnungen'];
            }
            $emojis = preg_match_all('/\p{Extended_Pictographic}/u', $text);
            if ($emojis !== false && $emojis > max(0, (int) hbSetting('am_emoji_max'))) {
                return ['filter' => 'emoji_spam', 'label' => 'Emoji-Spam', 'action' => $action('am_spam_action'), 'detail' => $emojis . ' Emojis'];
            }
            try {
                $pdo = getPDO();
                $seconds = max(1, min(3600, (int) hbSetting('am_spam_seconds')));
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM {shoutbox} WHERE member_id = :m AND created_at >= DATE_SUB(NOW(), INTERVAL :s SECOND)');
                $stmt->bindValue(':m', (int) $member['id'], PDO::PARAM_INT);
                $stmt->bindValue(':s', $seconds, PDO::PARAM_INT);
                $stmt->execute();
                if ((int) $stmt->fetchColumn() > max(1, (int) hbSetting('am_spam_count'))) {
                    return ['filter' => 'flood', 'label' => 'Flood-Filter', 'action' => $action('am_spam_action'), 'detail' => 'Mehr als ' . (int) hbSetting('am_spam_count') . ' Nachrichten in ' . $seconds . ' Sekunden'];
                }
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM {shoutbox} WHERE member_id = :m AND message = :msg AND created_at >= DATE_SUB(NOW(), INTERVAL 120 SECOND)');
                $stmt->execute([':m' => (int) $member['id'], ':msg' => (string) $msg['message']]);
                $repeatCount = (int) $stmt->fetchColumn();
                if ($repeatCount >= max(2, (int) hbSetting('am_repeat_count'))) {
                    return ['filter' => 'wiederholung', 'label' => 'Wiederholungs-Filter', 'action' => $action('am_spam_action'), 'detail' => 'Gleiche Nachricht ' . $repeatCount . '× in 2 Minuten'];
                }
            } catch (Throwable $ex) {
            }
        }
        return null;
    }
}

if (!function_exists('hbAutoModEnforce')) {
    /**
     * AutoMod auf eine neue Nachricht anwenden: soft-löschen, Aktion
     * ausführen, Mod-Log + Audit, optional öffentlicher Hinweis.
     * true = Nachricht wurde behandelt (keine weitere Verarbeitung).
     */
    function hbAutoModEnforce(array $msg, array $member, string $role): bool
    {
        if (hbSetting('automod_on') !== '1') {
            return false;
        }
        $hit = hbAutoModCheck($msg, $member, $role);
        if ($hit === null) {
            return false;
        }
        $channel = (string) ($msg['channel'] ?? 'allgemein');
        $username = (string) ($member['username'] ?? '');
        $display = (string) ($member['display_name'] ?? $username);
        hbSoftDeleteMessage($msg, 'AutoMod', $hit['label'] . ': ' . $hit['detail']);
        $actionText = 'Nachricht gelöscht';
        $escalation = '';
        if ($hit['action'] === 'delete_warn') {
            [, $escalation] = hbAddWarning($member, 'AutoMod', $hit['label'] . ' (' . $hit['detail'] . ')', 'automod', $channel);
            $actionText = 'Nachricht gelöscht + Verwarnung';
        } elseif ($hit['action'] === 'delete_mute') {
            $minutes = max(1, min(10080, (int) hbSetting('automod_mute_minutes')));
            hbApplyMute($member, $minutes, 'AutoMod', $hit['label'] . ' (' . $hit['detail'] . ')');
            $actionText = 'Nachricht gelöscht + Mute ' . $minutes . ' Min.';
            hbNotifyMember((int) $member['id'], '🔇 Du wurdest vom AutoMod für ' . $minutes . ' Minuten stummgeschaltet (' . $hit['label'] . ').');
        }
        hbModLog('automod_' . $hit['filter'], 'AutoMod', (int) $member['id'], $username, $channel, $hit['detail'] . ' → ' . $actionText, (string) $msg['message'], (int) $msg['id']);
        hbAudit('hilfe_bot_automod', 'AutoMod (' . $hit['label'] . ') hat eine Nachricht von ' . $username . ' im Kanal „' . $channel . '" behandelt: ' . $hit['detail'] . ' → ' . $actionText . '.');
        hbLog((int) $member['id'], $username, 'automod:' . $hit['filter'], $channel, true, $hit['detail']);
        if (hbSetting('automod_notice') === '1' && !hbGlobalLimitReached()) {
            hbSay($channel, '🛡️ AutoMod: Eine Nachricht von ' . $display . ' wurde entfernt (' . $hit['label'] . ').' . ($hit['action'] === 'delete_warn' ? ' Dafür gab es eine Verwarnung.' : ''));
            if ($escalation !== '') {
                hbSay($channel, $escalation);
            }
        }
        return true;
    }
}

if (!function_exists('hbTimerCheck')) {
    /**
     * Timer-Nachrichten: alle X Minuten rotierend posten, aber nur wenn
     * der Chat in den letzten Y Minuten aktiv war (kein Spam im leeren
     * Chat). Läuft bei Seitenaufrufen (kein Cron nötig).
     */
    function hbTimerCheck(): void
    {
        if (hbSetting('timer_on') !== '1' || hbSetting('bot_on') !== '1') {
            return;
        }
        $messages = [];
        foreach (preg_split('/\r\n|\r|\n/', hbSetting('timer_messages')) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $messages[] = $line;
            }
        }
        if ($messages === []) {
            return;
        }
        $interval = max(1, min(1440, (int) hbSetting('timer_interval_min'))) * 60;
        if (time() - (int) hbSetting('last_timer_at') < $interval) {
            return;
        }
        try {
            $window = max(1, min(1440, (int) hbSetting('timer_active_window_min')));
            $stmt = getPDO()->prepare('SELECT COUNT(*) FROM {shoutbox} WHERE member_id != :bot AND created_at >= DATE_SUB(NOW(), INTERVAL :w MINUTE)');
            $stmt->bindValue(':bot', hbEnsureBotMember(), PDO::PARAM_INT);
            $stmt->bindValue(':w', $window, PDO::PARAM_INT);
            $stmt->execute();
            if ((int) $stmt->fetchColumn() === 0) {
                return;
            }
        } catch (Throwable $ex) {
            return;
        }
        $index = (int) hbSetting('timer_index') % count($messages);
        $channel = trim(hbSetting('timer_channel')) ?: 'allgemein';
        if (preg_match('/^[a-z-]+$/', $channel) !== 1) {
            $channel = 'allgemein';
        }
        hbSetSetting('last_timer_at', (string) time());
        hbSetSetting('timer_index', (string) (($index + 1) % count($messages)));
        hbSay($channel, '⏰ ' . $messages[$index]);
        hbLog(0, 'Timer', 'timer', $channel, true, mb_substr($messages[$index], 0, 100));
    }
}

if (!function_exists('hbBotDisplayName')) {
    function hbBotDisplayName(): string
    {
        $name = trim(hbSetting('bot_name')) ?: 'Hilfe-Bot';
        $emoji = trim(hbSetting('bot_emoji')) ?: '🤖';
        return mb_substr($emoji . ' ' . $name . ' [Bot]', 0, 50);
    }
}

if (!function_exists('hbEnsureBotMember')) {
    /**
     * Bot-Mitglied anlegen/finden. Erkennungsmerkmal ist die Bio; ist der
     * Wunsch-Benutzername von einem echten Mitglied belegt, wird ein
     * freier Name mit Zahl gesucht. Das Konto hat ein Zufalls-Passwort
     * (niemand kann sich einloggen), privates Profil und ist unsichtbar.
     */
    function hbEnsureBotMember(): int
    {
        $pdo = getPDO();
        $stored = (int) hbSetting('bot_member_id');
        if ($stored > 0) {
            $stmt = $pdo->prepare("SELECT id FROM {members} WHERE id = :id AND bio LIKE 'Hilfe-Chatbot%' LIMIT 1");
            $stmt->execute([':id' => $stored]);
            if ($stmt->fetch() !== false) {
                return $stored;
            }
        }
        $stmt = $pdo->prepare("SELECT id FROM {members} WHERE bio LIKE 'Hilfe-Chatbot%' ORDER BY id ASC LIMIT 1");
        $stmt->execute();
        $found = $stmt->fetchColumn();
        if ($found !== false) {
            hbSetSetting('bot_member_id', (string) (int) $found);
            return (int) $found;
        }
        $base = 'hilfe-bot';
        $username = $base;
        for ($i = 2; $i < 50; $i++) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM {members} WHERE username = :u OR email = :e');
            $stmt->execute([':u' => $username, ':e' => $username . '@localhost']);
            if ((int) $stmt->fetchColumn() === 0) {
                break;
            }
            $username = $base . $i;
        }
        $pdo->prepare("INSERT INTO {members} (username, email, password_hash, display_name, bio, role, status, is_public, profile_visibility, invisible_mode) VALUES (:u, :e, :p, :d, :b, 'member', 'active', 0, 'private', 1)")
            ->execute([
                ':u' => $username,
                ':e' => $username . '@localhost',
                ':p' => password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT),
                ':d' => hbBotDisplayName(),
                ':b' => 'Hilfe-Chatbot — automatisches Bot-Konto des Plugins „Hilfe-Chatbot". Kein echter Nutzer, Login nicht möglich.',
            ]);
        $id = (int) $pdo->lastInsertId();
        hbSetSetting('bot_member_id', (string) $id);
        return $id;
    }
}

if (!function_exists('hbSyncBotName')) {
    /** Anzeigename des Bot-Kontos an die Einstellungen angleichen. */
    function hbSyncBotName(): void
    {
        try {
            $id = hbEnsureBotMember();
            getPDO()->prepare('UPDATE {members} SET display_name = :d WHERE id = :id')
                ->execute([':d' => hbBotDisplayName(), ':id' => $id]);
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('hbSetup')) {
    /**
     * Tabellen anlegen (einmalig, per Setting gemerkt), FAQ-Standards
     * säen, Verarbeitungs-Marker auf die neueste Nachricht setzen (kein
     * Nacharbeiten der Historie) und Bestandsschreiber als „schon
     * begrüßt" markieren.
     */
    function hbSetup(): bool
    {
        if (hbSetting('setup_done') === '1' && hbSetting('setup_v110') === '1') {
            return true;
        }
        try {
            $pdo = getPDO();
            // --- v1.1.0: Moderation + AutoMod Tabellen ---
            if (hbSetting('setup_v110') !== '1') {
                $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_warnings} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, member_id INT UNSIGNED NOT NULL, warned_by VARCHAR(100) NOT NULL DEFAULT \'\', reason VARCHAR(255) NOT NULL DEFAULT \'\', source VARCHAR(20) NOT NULL DEFAULT \'mod\', active TINYINT(1) NOT NULL DEFAULT 1, expires_at DATETIME NULL DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_member_active (member_id, active, expires_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
                $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_modlog} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, type VARCHAR(30) NOT NULL DEFAULT \'\', actor VARCHAR(100) NOT NULL DEFAULT \'\', target_member_id INT UNSIGNED NOT NULL DEFAULT 0, target_username VARCHAR(100) NOT NULL DEFAULT \'\', channel VARCHAR(20) NOT NULL DEFAULT \'allgemein\', details VARCHAR(500) NOT NULL DEFAULT \'\', message_excerpt VARCHAR(255) NOT NULL DEFAULT \'\', shoutbox_id INT UNSIGNED NOT NULL DEFAULT 0, restored TINYINT(1) NOT NULL DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_type (type, created_at), INDEX idx_target (target_member_id, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
                $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_deleted} (shoutbox_id INT UNSIGNED NOT NULL PRIMARY KEY, member_id INT UNSIGNED NOT NULL, message VARCHAR(200) NOT NULL DEFAULT \'\', channel VARCHAR(20) NOT NULL DEFAULT \'allgemein\', original_created_at TIMESTAMP NULL DEFAULT NULL, deleted_by VARCHAR(100) NOT NULL DEFAULT \'\', reason VARCHAR(255) NOT NULL DEFAULT \'\', deleted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
                $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_chatbans} (member_id INT UNSIGNED NOT NULL PRIMARY KEY, banned_by VARCHAR(100) NOT NULL DEFAULT \'\', reason VARCHAR(255) NOT NULL DEFAULT \'\', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
                hbSetSetting('setup_v110', '1');
                if (hbSetting('setup_done') === '1') {
                    return true;
                }
            }
            $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_processed} (shoutbox_id INT UNSIGNED NOT NULL PRIMARY KEY, processed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_log} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, member_id INT UNSIGNED NOT NULL DEFAULT 0, username VARCHAR(100) NOT NULL DEFAULT \'\', command VARCHAR(100) NOT NULL DEFAULT \'\', channel VARCHAR(20) NOT NULL DEFAULT \'allgemein\', success TINYINT(1) NOT NULL DEFAULT 1, details VARCHAR(500) NOT NULL DEFAULT \'\', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_member_cmd (member_id, command, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_mutes} (member_id INT UNSIGNED NOT NULL PRIMARY KEY, muted_until DATETIME NOT NULL, muted_by VARCHAR(100) NOT NULL DEFAULT \'\', reason VARCHAR(255) NOT NULL DEFAULT \'\', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_custom} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL UNIQUE, answer TEXT NOT NULL, role ENUM(\'member\',\'mod\',\'admin\') NOT NULL DEFAULT \'member\', enabled TINYINT(1) NOT NULL DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_faq} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, keywords VARCHAR(255) NOT NULL, answer TEXT NOT NULL, enabled TINYINT(1) NOT NULL DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_welcomed} (member_id INT UNSIGNED NOT NULL PRIMARY KEY, welcomed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_polls} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, channel VARCHAR(20) NOT NULL DEFAULT \'allgemein\', question VARCHAR(255) NOT NULL, created_by INT UNSIGNED NOT NULL DEFAULT 0, status ENUM(\'open\',\'closed\') NOT NULL DEFAULT \'open\', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, ended_at DATETIME NULL DEFAULT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $pdo->exec('CREATE TABLE IF NOT EXISTS {hilfe_bot_poll_votes} (poll_id INT UNSIGNED NOT NULL, member_id INT UNSIGNED NOT NULL, vote ENUM(\'ja\',\'nein\') NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (poll_id, member_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            if (hbSetting('last_id') === '') {
                $max = $pdo->query('SELECT COALESCE(MAX(id), 0) FROM {shoutbox}')->fetchColumn();
                hbSetSetting('last_id', (string) (int) $max);
            }
            // Wer schon in der Shoutbox geschrieben hat, wird nicht nachträglich begrüßt.
            $pdo->exec('INSERT IGNORE INTO {hilfe_bot_welcomed} (member_id) SELECT DISTINCT member_id FROM {shoutbox}');
            if (hbSetting('faq_seeded') !== '1') {
                $faq = [
                    ['wie registriere, registrieren, konto erstellen', 'Registrieren geht hier: {prefix}hilfe zeigt alle Befehle — ein Konto erstellst du über „Registrieren" oben auf der Seite (registrieren.php).'],
                    ['passwort vergessen, passwort zurücksetzen', 'Passwort vergessen? Über „Passwort vergessen" auf der Login-Seite (passwort-vergessen.php) bekommst du einen Link zum Zurücksetzen.'],
                    ['discord', 'Unseren Discord findest du mit {prefix}discord.'],
                    ['wie bekomme ich punkte, punkte verdienen', 'Punkte gibt es z. B. für Shoutbox-Nachrichten, Wall-Beiträge und Kommentare. Deinen Stand zeigt {prefix}punkte.'],
                    ['regeln', 'Die Regeln stehen auf regeln.php — Kurzfassung mit {prefix}regeln.'],
                ];
                $ins = $pdo->prepare('INSERT INTO {hilfe_bot_faq} (keywords, answer, enabled) VALUES (:k, :a, 1)');
                foreach ($faq as [$kw, $ans]) {
                    $ins->execute([':k' => $kw, ':a' => $ans]);
                }
                hbSetSetting('faq_seeded', '1');
            }
            hbEnsureBotMember();
            hbSetSetting('setup_done', '1');
            return true;
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('hbChunks')) {
    /** Text in Stücke ≤ 195 Zeichen teilen (Shoutbox-Limit: 200). */
    function hbChunks(string $text, int $max = 195): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        if ($text === '') {
            return [];
        }
        if (mb_strlen($text) <= $max) {
            return [$text];
        }
        $chunks = [];
        $current = '';
        foreach (explode(' ', $text) as $word) {
            while (mb_strlen($word) > $max) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                $chunks[] = mb_substr($word, 0, $max);
                $word = mb_substr($word, $max);
            }
            if ($current === '') {
                $current = $word;
            } elseif (mb_strlen($current) + 1 + mb_strlen($word) <= $max) {
                $current .= ' ' . $word;
            } else {
                $chunks[] = $current;
                $current = $word;
            }
        }
        if ($current !== '') {
            $chunks[] = $current;
        }
        return array_slice($chunks, 0, 10);
    }
}

if (!function_exists('hbSay')) {
    /**
     * Bot-Nachricht(en) in einen Kanal posten. Lange Antworten werden in
     * mehrere Shoutbox-Nachrichten (max. 200 Zeichen) aufgeteilt.
     * Nachrichten aus der Buffer-Phase merkt sich der Buffer, um sie in
     * die schon gerenderte Liste einzuhängen.
     */
    function hbSay(string $channel, string $text): int
    {
        $chunks = hbChunks($text);
        if ($chunks === []) {
            return 0;
        }
        try {
            $botId = hbEnsureBotMember();
            $pdo = getPDO();
            $stmt = $pdo->prepare('INSERT INTO {shoutbox} (member_id, message, channel) VALUES (:m, :msg, :c)');
            foreach ($chunks as $chunk) {
                $stmt->execute([':m' => $botId, ':msg' => $chunk, ':c' => $channel]);
                if (!empty($GLOBALS['hb_in_buffer'])) {
                    $GLOBALS['hb_buffer_msgs'][] = ['channel' => $channel, 'text' => $chunk];
                }
            }
            // Marker (last_id) hier bewusst NICHT vorrücken: Fremde
            // Nachrichten mit kleinerer ID würden sonst übersprungen.
            // hbProcess überspringt Bot-Nachrichten über die Absender-ID.
            return count($chunks);
        } catch (Throwable $ex) {
            return 0;
        }
    }
}

if (!function_exists('hbSocialUrl')) {
    /** Social-Link: Plugin-Einstellung, sonst Seiten-Einstellung, sonst Standard. */
    function hbSocialUrl(string $which): string
    {
        $own = trim(hbSetting($which . '_url'));
        if ($own !== '') {
            return $own;
        }
        $defaults = [
            'discord' => 'https://discord.gg/fq32Umpqvn',
            'twitch' => 'https://twitch.tv/rusher2510_',
            'youtube' => 'https://m.youtube.com/channel/UCbnfWCsOZWsyabSiM5sQOsw',
        ];
        if (function_exists('setting')) {
            return setting($which . '_url', $defaults[$which] ?? '');
        }
        return $defaults[$which] ?? '';
    }
}

if (!function_exists('hbNextEvent')) {
    /** Nächstes sichtbares Event (optional nur Streams). */
    function hbNextEvent(bool $streamOnly = false): ?array
    {
        try {
            $sql = 'SELECT * FROM {events} WHERE visible = 1 AND event_date >= NOW()';
            if ($streamOnly) {
                $sql .= " AND (type LIKE '%stream%' OR title LIKE '%stream%')";
            }
            $sql .= ' ORDER BY event_date ASC LIMIT 1';
            $row = getPDO()->query($sql)->fetch();
            return $row === false ? null : $row;
        } catch (Throwable $ex) {
            return null;
        }
    }
}

if (!function_exists('hbEventText')) {
    function hbEventText(array $event, bool $withParticipants): string
    {
        $when = date('d.m.Y \u\m H:i', strtotime((string) $event['event_date'])) . ' Uhr';
        $text = '📅 ' . (string) $event['title'] . ' — ' . $when;
        if (trim((string) ($event['location'] ?? '')) !== '') {
            $text .= ' (' . trim((string) $event['location']) . ')';
        }
        if ($withParticipants) {
            try {
                $stmt = getPDO()->prepare("SELECT COUNT(*) FROM {event_registrations} WHERE event_id = :e AND status = 'registered'");
                $stmt->execute([':e' => (int) $event['id']]);
                $text .= ' · ' . (int) $stmt->fetchColumn() . ' Teilnehmer angemeldet';
            } catch (Throwable $ex) {
            }
        }
        return $text . ' · Alle Events: ' . hbUrl('events.php');
    }
}

if (!function_exists('hbFindMember')) {
    /** Mitglied per Benutzer- oder Anzeigename finden (ohne @, ohne E-Mail). */
    function hbFindMember(string $name): ?array
    {
        $name = ltrim(trim($name), '@');
        if ($name === '') {
            return null;
        }
        try {
            $stmt = getPDO()->prepare('SELECT * FROM {members} WHERE username = :u LIMIT 1');
            $stmt->execute([':u' => $name]);
            $row = $stmt->fetch();
            if ($row !== false) {
                return $row;
            }
            $stmt = getPDO()->prepare('SELECT * FROM {members} WHERE display_name = :d LIMIT 1');
            $stmt->execute([':d' => $name]);
            $row = $stmt->fetch();
            return $row === false ? null : $row;
        } catch (Throwable $ex) {
            return null;
        }
    }
}

if (!function_exists('hbPlaceholders')) {
    function hbPlaceholders(string $text, array $member): string
    {
        return str_replace(
            ['{user}', '{punkte}', '{prefix}', '{bot}'],
            [
                (string) ($member['display_name'] ?? $member['username'] ?? ''),
                (string) (int) ($member['points'] ?? 0),
                hbPrefix(),
                trim(hbSetting('bot_name')) ?: 'Hilfe-Bot',
            ],
            $text
        );
    }
}

if (!function_exists('hbHelpText')) {
    /** Befehlsliste, gefiltert nach Rolle des Aufrufers + eigene Befehle. */
    function hbHelpText(string $role): string
    {
        $p = hbPrefix();
        $member = [];
        $mod = [];
        foreach (hbCommands() as $name => [$need, $desc]) {
            if (!hbCmdEnabled($name)) {
                continue;
            }
            if ($need === 'mod' && hbRoleRank($role) < 2) {
                continue;
            }
            $entry = $p . $name . ' (' . $desc . ')';
            if ($need === 'mod') {
                $mod[] = $entry;
            } else {
                $member[] = $entry;
            }
        }
        try {
            $rows = getPDO()->query('SELECT name, role FROM {hilfe_bot_custom} WHERE enabled = 1 ORDER BY name ASC')->fetchAll();
            foreach ($rows as $row) {
                if (hbRoleRank($role) >= hbRoleRank((string) $row['role'])) {
                    $member[] = $p . (string) $row['name'] . ' (eigener Befehl)';
                }
            }
        } catch (Throwable $ex) {
        }
        $text = trim(hbSetting('bot_emoji')) . ' Befehle für dich: ' . implode(' · ', $member);
        if ($mod !== []) {
            $text .= ' · 🛡️ Moderation: ' . implode(' · ', $mod);
        }
        return $text;
    }
}

if (!function_exists('hbRandomLine')) {
    function hbRandomLine(string $settingKey, string $fallback): string
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', hbSetting($settingKey)) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        return $lines === [] ? $fallback : $lines[random_int(0, count($lines) - 1)];
    }
}

if (!function_exists('hbRunMemberCommand')) {
    /**
     * Mitglieder-Befehl ausführen. Rückgabe: [Antworttext, Erfolg].
     * $args = Rest der Nachricht hinter dem Befehl.
     */
    function hbRunMemberCommand(string $cmd, string $args, array $member, string $role, string $channel): array
    {
        $p = hbPrefix();
        $name = (string) ($member['display_name'] ?? $member['username'] ?? '');
        switch ($cmd) {
            case 'hilfe':
                return [hbHelpText($role), true];
            case 'regeln':
                return ['📜 Regeln: ' . trim(hbSetting('rules_text')) . ' Alle Regeln: ' . hbUrl('regeln.php'), true];
            case 'discord':
                return ['💬 Discord: ' . hbSocialUrl('discord'), true];
            case 'twitch':
                return ['🟣 Twitch: ' . hbSocialUrl('twitch'), true];
            case 'youtube':
                return ['🔴 YouTube: ' . hbSocialUrl('youtube'), true];
            case 'stream':
                $event = hbNextEvent(true) ?? hbNextEvent(false);
                if ($event !== null) {
                    return ['🎥 Nächster Stream/Termin: ' . hbEventText($event, false) . ' · Streams: ' . hbUrl('streams.php'), true];
                }
                return ['🎥 Aktuell ist kein Stream geplant. Alle Streams: ' . hbUrl('streams.php') . ' · Twitch: ' . hbSocialUrl('twitch'), true];
            case 'event':
                $event = hbNextEvent(false);
                if ($event !== null) {
                    return [hbEventText($event, true), true];
                }
                return ['📅 Aktuell ist kein Event geplant. Alle Events: ' . hbUrl('events.php'), true];
            case 'punkte':
                $points = (int) ($member['points'] ?? 0);
                $level = function_exists('memberLevel') ? memberLevel($points) : 1;
                $levelName = function_exists('levelName') ? levelName($level) : '';
                $text = '⭐ ' . $name . ', du hast ' . $points . ' Punkte (Level ' . $level . ($levelName !== '' ? ' · ' . $levelName : '') . ').';
                if (function_exists('levelProgress')) {
                    $prog = levelProgress($points);
                    if (($prog['next_at'] ?? null) !== null) {
                        $text .= ' Noch ' . (int) $prog['points_to_next'] . ' Punkte bis Level ' . ($level + 1) . '.';
                    }
                }
                return [$text, true];
            case 'rang':
                try {
                    $pdo = getPDO();
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {members} WHERE status = 'active' AND points > :pts AND id != :bot");
                    $stmt->execute([':pts' => (int) ($member['points'] ?? 0), ':bot' => hbEnsureBotMember()]);
                    $rank = (int) $stmt->fetchColumn() + 1;
                    $total = (int) $pdo->query("SELECT COUNT(*) FROM {members} WHERE status = 'active'")->fetchColumn();
                    return ['🏆 ' . $name . ', du bist Rang ' . $rank . ' von ' . $total . ' in der Punkte-Rangliste (' . (int) ($member['points'] ?? 0) . ' Punkte).', true];
                } catch (Throwable $ex) {
                    return ['🏆 Rangliste gerade nicht verfügbar.', false];
                }
            case 'online':
                try {
                    $stmt = getPDO()->prepare("SELECT display_name FROM {members} WHERE status = 'active' AND invisible_mode = 0 AND last_activity >= DATE_SUB(NOW(), INTERVAL 5 MINUTE) AND id != :bot ORDER BY last_activity DESC LIMIT 11");
                    $stmt->execute([':bot' => hbEnsureBotMember()]);
                    $names = array_column($stmt->fetchAll(), 'display_name');
                    if ($names === []) {
                        return ['🟢 Gerade ist niemand sonst online (letzte 5 Minuten).', true];
                    }
                    $more = count($names) > 10 ? ' und weitere' : '';
                    return ['🟢 Online (' . count($names) . (count($names) > 10 ? '+' : '') . '): ' . implode(', ', array_slice($names, 0, 10)) . $more, true];
                } catch (Throwable $ex) {
                    return ['🟢 Online-Liste gerade nicht verfügbar.', false];
                }
            case 'mitgliedseit':
                $created = strtotime((string) ($member['created_at'] ?? ''));
                if ($created === false) {
                    return ['📆 Dein Beitrittsdatum ist nicht gespeichert.', false];
                }
                $days = max(0, (int) floor((time() - $created) / 86400));
                return ['📆 ' . $name . ', du bist seit dem ' . date('d.m.Y', $created) . ' Mitglied (' . $days . ' Tage).', true];
            case 'wuerfel':
                $arg = trim($args);
                if (preg_match('/^(\d+)\s*[wWdD]\s*(\d+)$/', $arg, $m) === 1) {
                    $count = max(1, min(20, (int) $m[1]));
                    $sides = max(2, min(1000, (int) $m[2]));
                    $rolls = [];
                    for ($i = 0; $i < $count; $i++) {
                        $rolls[] = random_int(1, $sides);
                    }
                    return ['🎲 ' . $name . ' würfelt ' . $count . 'w' . $sides . ': ' . implode(' + ', $rolls) . ' = ' . array_sum($rolls), true];
                }
                $sides = $arg === '' ? 6 : max(2, min(1000, (int) $arg));
                return ['🎲 ' . $name . ' würfelt (1–' . $sides . '): ' . random_int(1, $sides), true];
            case 'muenze':
                return ['🪙 ' . $name . ' wirft eine Münze: ' . (random_int(0, 1) === 1 ? 'Kopf' : 'Zahl') . '!', true];
            case '8ball':
                if (trim($args) === '') {
                    return ['🎱 Stelle mir eine Ja/Nein-Frage: ' . $p . '8ball <Frage>', false];
                }
                $answers = [
                    'Ja, ganz sicher.', 'Es ist entschieden: Ja.', 'Ohne Zweifel: Ja.',
                    'Ja, auf jeden Fall.', 'Du kannst dich darauf verlassen.',
                    'Wie ich es sehe: Ja.', 'Höchstwahrscheinlich ja.', 'Die Zeichen stehen gut.',
                    'Ja.', 'Antwort unklar, frag später noch einmal.',
                    'Frag später noch einmal.', 'Besser, ich sage es dir jetzt nicht.',
                    'Kann ich jetzt nicht vorhersagen.', 'Konzentriere dich und frag noch einmal.',
                    'Verlass dich nicht darauf.', 'Meine Antwort: Nein.',
                    'Meine Quellen sagen: Nein.', 'Die Aussichten sind nicht gut.',
                    'Sehr zweifelhaft.', 'Auf keinen Fall.',
                ];
                return ['🎱 ' . $answers[random_int(0, count($answers) - 1)], true];
            case 'witz':
                return ['😂 ' . hbRandomLine('jokes', 'Mir fällt gerade kein Witz ein.'), true];
            case 'zitat':
                return ['💬 ' . hbRandomLine('quotes', 'Mir fällt gerade kein Zitat ein.'), true];
            case 'server':
                $text = '🖥️ ' . trim(hbSetting('server_text'));
                $url = trim(hbSetting('server_url'));
                if ($url === '' && function_exists('isPluginActive')
                    && (isPluginActive('spielserver-status') || isPluginActive('server-status'))) {
                    $url = hbUrl('spielserver.php');
                }
                if ($url !== '') {
                    $text .= ' Status: ' . $url;
                }
                return [$text, true];
            case 'shop':
                return ['🛒 Punkte-Shop: ' . hbUrl('shop.php') . ' — du hast ' . (int) ($member['points'] ?? 0) . ' Punkte.', true];
            case 'vote':
                $vote = mb_strtolower(trim($args));
                if (!in_array($vote, ['ja', 'nein'], true)) {
                    return ['🗳️ Abstimmen mit ' . $p . 'vote ja oder ' . $p . 'vote nein.', false];
                }
                try {
                    $pdo = getPDO();
                    $stmt = $pdo->prepare("SELECT * FROM {hilfe_bot_polls} WHERE channel = :c AND status = 'open' ORDER BY id DESC LIMIT 1");
                    $stmt->execute([':c' => $channel]);
                    $poll = $stmt->fetch();
                    if ($poll === false) {
                        return ['🗳️ Hier läuft gerade keine Umfrage.', false];
                    }
                    $pdo->prepare('INSERT INTO {hilfe_bot_poll_votes} (poll_id, member_id, vote) VALUES (:p, :m, :v) ON DUPLICATE KEY UPDATE vote = VALUES(vote)')
                        ->execute([':p' => (int) $poll['id'], ':m' => (int) $member['id'], ':v' => $vote]);
                    $stmt = $pdo->prepare('SELECT vote, COUNT(*) AS c FROM {hilfe_bot_poll_votes} WHERE poll_id = :p GROUP BY vote');
                    $stmt->execute([':p' => (int) $poll['id']]);
                    $counts = ['ja' => 0, 'nein' => 0];
                    foreach ($stmt->fetchAll() as $row) {
                        $counts[(string) $row['vote']] = (int) $row['c'];
                    }
                    return ['🗳️ ' . $name . ' stimmt mit „' . $vote . '" ab. Zwischenstand: Ja ' . $counts['ja'] . ' · Nein ' . $counts['nein'], true];
                } catch (Throwable $ex) {
                    return ['🗳️ Umfrage gerade nicht verfügbar.', false];
                }
            case 'report':
                if (preg_match('/^(\S+)\s*(.*)$/s', trim($args), $m) !== 1) {
                    return ['🚨 Nutzung: ' . $p . 'report <Benutzername> [Grund] — meldet das Mitglied an die Moderation.', false];
                }
                $target = hbFindMember($m[1]);
                if ($target === null) {
                    return ['🚨 Mitglied „' . $m[1] . '" nicht gefunden.', false];
                }
                if ((int) $target['id'] === (int) $member['id']) {
                    return ['🚨 Dich selbst kannst du nicht melden.', false];
                }
                if ((int) $target['id'] === hbEnsureBotMember()) {
                    return ['🚨 Mich brauchst du nicht zu melden — schreib lieber einem Admin. 😉', false];
                }
                $reason = mb_substr(trim($m[2]), 0, 400);
                try {
                    // Vorhandene Moderations-Queue (admin/moderation.php).
                    try {
                        getPDO()->prepare("INSERT INTO {reports} (reporter_id, target_type, target_kind, target_id, reason, status) VALUES (:r, 'profil', 'shoutbox', :id, :reason, 'open')")
                            ->execute([':r' => (int) $member['id'], ':id' => (int) $target['id'], ':reason' => 'Shoutbox-Meldung per ' . $p . 'report im Kanal „' . $channel . '"' . ($reason !== '' ? ': ' . $reason : '')]);
                    } catch (Throwable $ex) {
                        getPDO()->prepare("INSERT INTO {reports} (reporter_id, target_type, target_id, reason, status) VALUES (:r, 'profil', :id, :reason, 'open')")
                            ->execute([':r' => (int) $member['id'], ':id' => (int) $target['id'], ':reason' => 'Shoutbox-Meldung per ' . $p . 'report im Kanal „' . $channel . '"' . ($reason !== '' ? ': ' . $reason : '')]);
                    }
                    hbModLog('report', (string) ($member['username'] ?? ''), (int) $target['id'], (string) $target['username'], $channel, 'Meldung an die Moderation' . ($reason !== '' ? ': ' . $reason : ''));
                    return ['🚨 Danke, ' . $name . '! Deine Meldung zu ' . (string) $target['display_name'] . ' wurde an die Moderation weitergegeben.', true];
                } catch (Throwable $ex) {
                    return ['🚨 Meldung konnte nicht gespeichert werden.', false];
                }
            case 'warnungen':
                $targetName = trim($args);
                if ($targetName === '') {
                    $target = $member;
                } else {
                    if (hbRoleRank($role) < 2) {
                        return ['⚠️ Fremde Verwarnungen sehen nur Moderatoren/Admins. Deine eigenen: ' . $p . 'warnungen', false];
                    }
                    $target = hbFindMember($targetName);
                    if ($target === null) {
                        return ['⚠️ Mitglied „' . $targetName . '" nicht gefunden.', false];
                    }
                }
                try {
                    $stmt = getPDO()->prepare('SELECT * FROM {hilfe_bot_warnings} WHERE member_id = :m AND active = 1 AND (expires_at IS NULL OR expires_at > NOW()) ORDER BY created_at DESC LIMIT 10');
                    $stmt->execute([':m' => (int) $target['id']]);
                    $rows = $stmt->fetchAll();
                    $count = hbActiveWarningCount((int) $target['id']);
                    if ($rows === []) {
                        return ['✅ ' . (string) $target['display_name'] . ' hat keine aktiven Verwarnungen.', true];
                    }
                    $parts = [];
                    foreach ($rows as $row) {
                        $parts[] = date('d.m.Y', strtotime((string) $row['created_at']))
                            . ' von ' . (string) $row['warned_by']
                            . (trim((string) $row['reason']) !== '' ? ' (' . trim((string) $row['reason']) . ')' : '');
                    }
                    return ['⚠️ ' . (string) $target['display_name'] . ' hat ' . $count . ' aktive Verwarnung(en): ' . implode(' · ', $parts), true];
                } catch (Throwable $ex) {
                    return ['⚠️ Verwarnungen gerade nicht verfügbar.', false];
                }
        }
        return ['', false];
    }
}

if (!function_exists('hbRunModCommand')) {
    /**
     * Moderations-Befehl ausführen (Rolle wurde vorher serverseitig
     * geprüft). Rückgabe: [Antworttext, Erfolg, Log-Details].
     */
    function hbRunModCommand(string $cmd, string $args, array $member, string $role, string $channel): array
    {
        $p = hbPrefix();
        $who = (string) ($member['username'] ?? '');
        $pdo = getPDO();
        switch ($cmd) {
            case 'clearchat':
                $count = trim($args) === '' ? 0 : max(1, min(500, (int) $args));
                try {
                    $sql = 'SELECT id, member_id, message, channel, created_at FROM {shoutbox} WHERE channel = :c ORDER BY id DESC' . ($count > 0 ? ' LIMIT ' . $count : ' LIMIT 500');
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute([':c' => $channel]);
                    $deleted = 0;
                    foreach ($stmt->fetchAll() as $row) {
                        if (hbSoftDeleteMessage($row, $who, $p . 'clearchat')) {
                            $deleted++;
                        }
                    }
                    $GLOBALS['hb_cleared_channel'] = $channel;
                    hbModLog('clearchat', $who, 0, '', $channel, $deleted . ' Nachrichten gelöscht');
                    hbAudit('hilfe_bot_clearchat', $who . ' hat per ' . $p . 'clearchat ' . $deleted . ' Shoutbox-Nachrichten im Kanal „' . $channel . '" gelöscht.');
                    return ['🧹 Chat geleert: ' . $deleted . ' Nachrichten gelöscht (von ' . (string) ($member['display_name'] ?? $who) . ').', true, $deleted . ' gelöscht, Kanal ' . $channel];
                } catch (Throwable $ex) {
                    return ['🧹 Chat konnte nicht geleert werden.', false, 'Fehler'];
                }
            case 'del':
            case 'purge':
                $maxDel = max(1, min(500, (int) hbSetting('del_max')));
                $target = null;
                $count = 0;
                if (preg_match('/^(\S+)\s+(\d+)$/', trim($args), $m) === 1 && !is_numeric($m[1])) {
                    $target = hbFindMember($m[1]);
                    if ($target === null) {
                        return ['🧹 Mitglied „' . $m[1] . '" nicht gefunden. Nutzung: ' . $p . $cmd . ' <Anzahl> oder ' . $p . $cmd . ' <Name> <Anzahl>', false, 'Nicht gefunden'];
                    }
                    $count = (int) $m[2];
                } elseif (preg_match('/^(\d+)$/', trim($args), $m) === 1) {
                    $count = (int) $m[1];
                } else {
                    return ['🧹 Nutzung: ' . $p . $cmd . ' <Anzahl> oder ' . $p . $cmd . ' <Name> <Anzahl> (max. ' . $maxDel . ')', false, 'Syntax'];
                }
                $count = max(1, min($maxDel, $count));
                try {
                    $sql = 'SELECT id, member_id, message, channel, created_at FROM {shoutbox} WHERE channel = :c'
                        . ($target !== null ? ' AND member_id = :m' : '')
                        . ' ORDER BY id DESC LIMIT ' . $count;
                    $stmt = $pdo->prepare($sql);
                    $params = [':c' => $channel];
                    if ($target !== null) {
                        $params[':m'] = (int) $target['id'];
                    }
                    $stmt->execute($params);
                    $deleted = 0;
                    foreach ($stmt->fetchAll() as $row) {
                        if ((int) $row['member_id'] === hbEnsureBotMember()) {
                            continue;
                        }
                        if (hbSoftDeleteMessage($row, $who, $p . $cmd)) {
                            $deleted++;
                        }
                    }
                    hbModLog($cmd, $who, $target !== null ? (int) $target['id'] : 0, $target !== null ? (string) $target['username'] : '', $channel, $deleted . ' Nachrichten gelöscht' . ($target !== null ? ' von ' . $target['username'] : ''));
                    hbAudit('hilfe_bot_' . $cmd, $who . ' hat per ' . $p . $cmd . ' ' . $deleted . ' Nachrichten im Kanal „' . $channel . '" gelöscht' . ($target !== null ? ' (nur ' . $target['username'] . ')' : '') . '.');
                    return ['🧹 ' . $deleted . ' Nachricht(en) gelöscht' . ($target !== null ? ' von ' . (string) $target['display_name'] : '') . '.', true, $deleted . ' gelöscht'];
                } catch (Throwable $ex) {
                    return ['🧹 Löschen fehlgeschlagen.', false, 'Fehler'];
                }
            case 'mute':
            case 'timeout':
                if (preg_match('/^(\S+)\s+(\d+)\s*(.*)$/s', trim($args), $m) !== 1) {
                    return ['🔇 Nutzung: ' . $p . $cmd . ' <Benutzername> <Minuten> [Grund]', false, 'Syntax'];
                }
                $target = hbFindMember($m[1]);
                if ($target === null) {
                    return ['🔇 Mitglied „' . $m[1] . '" nicht gefunden.', false, 'Nicht gefunden: ' . $m[1]];
                }
                $guard = hbTargetGuard($target, $role);
                if ($guard !== null) {
                    return ['🔇 ' . $guard, false, 'Team/Bot-Ziel ' . $target['username']];
                }
                $minutes = max(1, min(10080, (int) $m[2]));
                $reason = mb_substr(trim($m[3]), 0, 255);
                try {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM {hilfe_bot_mutes} WHERE member_id = :m AND muted_until > NOW()');
                    $stmt->execute([':m' => (int) $target['id']]);
                    $alreadyMuted = (int) $stmt->fetchColumn() > 0;
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM {hilfe_bot_chatbans} WHERE member_id = :m');
                    $stmt->execute([':m' => (int) $target['id']]);
                    $botBanned = (int) $stmt->fetchColumn() > 0;
                    if (!$alreadyMuted && !$botBanned && (int) ($target['chat_banned'] ?? 0) === 1) {
                        return ['🔇 ' . (string) $target['display_name'] . ' hat bereits eine Chat-Sperre (nicht vom Bot) — die hebe ich nicht auf.', false, 'Bereits chat-gebannt'];
                    }
                    hbApplyMute($target, $minutes, $who, $reason);
                    hbModLog($cmd, $who, (int) $target['id'], (string) $target['username'], $channel, $minutes . ' Minuten' . ($reason !== '' ? ' · Grund: ' . $reason : ''));
                    hbAudit('hilfe_bot_mute', $who . ' hat ' . $target['username'] . ' für ' . $minutes . ' Minuten stummgeschaltet' . ($reason !== '' ? ' (Grund: ' . $reason . ')' : '') . '.');
                    hbNotifyMember((int) $target['id'], '🔇 Du wurdest für ' . $minutes . ' Minuten stummgeschaltet' . ($reason !== '' ? ' (Grund: ' . $reason . ')' : '') . '.');
                    return ['🔇 ' . (string) $target['display_name'] . ' wurde für ' . $minutes . ' Minuten stummgeschaltet' . ($reason !== '' ? ' (Grund: ' . $reason . ')' : '') . '.', true, $target['username'] . ' ' . $minutes . ' Min.'];
                } catch (Throwable $ex) {
                    return ['🔇 Stummschalten fehlgeschlagen.', false, 'Fehler'];
                }
            case 'unmute':
            case 'untimeout':
                $target = hbFindMember(trim($args));
                if ($target === null) {
                    return ['🔊 Nutzung: ' . $p . $cmd . ' <Benutzername> — Mitglied nicht gefunden.', false, 'Nicht gefunden'];
                }
                try {
                    if (!hbLiftMute((int) $target['id'])) {
                        return ['🔊 ' . (string) $target['display_name'] . ' ist vom Bot nicht stummgeschaltet.', false, 'Kein Mute'];
                    }
                    hbModLog($cmd, $who, (int) $target['id'], (string) $target['username'], $channel, 'Stummschaltung aufgehoben');
                    hbAudit('hilfe_bot_unmute', $who . ' hat die Stummschaltung von ' . $target['username'] . ' aufgehoben.');
                    return ['🔊 ' . (string) $target['display_name'] . ' darf wieder schreiben.', true, (string) $target['username']];
                } catch (Throwable $ex) {
                    return ['🔊 Aufheben fehlgeschlagen.', false, 'Fehler'];
                }
            case 'warn':
                if (preg_match('/^(\S+)\s*(.*)$/s', trim($args), $m) !== 1) {
                    return ['⚠️ Nutzung: ' . $p . 'warn <Benutzername> [Grund]', false, 'Syntax'];
                }
                $target = hbFindMember($m[1]);
                if ($target === null) {
                    return ['⚠️ Mitglied „' . $m[1] . '" nicht gefunden.', false, 'Nicht gefunden: ' . $m[1]];
                }
                $guard = hbTargetGuard($target, $role);
                if ($guard !== null) {
                    return ['⚠️ ' . $guard, false, 'Team/Bot-Ziel ' . $target['username']];
                }
                $reason = mb_substr(trim($m[2]), 0, 255);
                try {
                    [$count, $escalation] = hbAddWarning($target, $who, $reason, 'mod', $channel);
                    hbModLog('warn', $who, (int) $target['id'], (string) $target['username'], $channel, ($reason !== '' ? 'Grund: ' . $reason . ' · ' : '') . 'Aktive Verwarnungen: ' . $count);
                    hbAudit('hilfe_bot_warn', $who . ' hat ' . $target['username'] . ' verwarnt' . ($reason !== '' ? ' (Grund: ' . $reason . ')' : '') . ' — aktive Verwarnungen: ' . $count . '.');
                    $answer = '⚠️ ' . (string) $target['display_name'] . ' wurde verwarnt' . ($reason !== '' ? ' (Grund: ' . $reason . ')' : '') . '. Aktive Verwarnungen: ' . $count . '.';
                    if ($escalation !== '') {
                        $answer .= ' ' . $escalation;
                    }
                    return [$answer, true, $target['username'] . ' Warnung #' . $count];
                } catch (Throwable $ex) {
                    return ['⚠️ Verwarnung fehlgeschlagen.', false, 'Fehler'];
                }
            case 'unwarn':
                $target = hbFindMember(trim($args));
                if ($target === null) {
                    return ['✅ Nutzung: ' . $p . 'unwarn <Benutzername> — Mitglied nicht gefunden.', false, 'Nicht gefunden'];
                }
                try {
                    $stmt = $pdo->prepare('SELECT id FROM {hilfe_bot_warnings} WHERE member_id = :m AND active = 1 AND (expires_at IS NULL OR expires_at > NOW()) ORDER BY created_at DESC LIMIT 1');
                    $stmt->execute([':m' => (int) $target['id']]);
                    $warningId = $stmt->fetchColumn();
                    if ($warningId === false) {
                        return ['✅ ' . (string) $target['display_name'] . ' hat keine aktive Verwarnung.', false, 'Keine Verwarnung'];
                    }
                    $pdo->prepare('UPDATE {hilfe_bot_warnings} SET active = 0 WHERE id = :id')->execute([':id' => (int) $warningId]);
                    $count = hbActiveWarningCount((int) $target['id']);
                    hbModLog('unwarn', $who, (int) $target['id'], (string) $target['username'], $channel, 'Letzte Verwarnung entfernt · Aktiv: ' . $count);
                    hbAudit('hilfe_bot_unwarn', $who . ' hat die letzte Verwarnung von ' . $target['username'] . ' entfernt (aktiv: ' . $count . ').');
                    return ['✅ Letzte Verwarnung von ' . (string) $target['display_name'] . ' entfernt. Aktive Verwarnungen: ' . $count . '.', true, (string) $target['username']];
                } catch (Throwable $ex) {
                    return ['✅ Entfernen fehlgeschlagen.', false, 'Fehler'];
                }
            case 'ban':
                if (preg_match('/^(\S+)\s*(.*)$/s', trim($args), $m) !== 1) {
                    return ['🚫 Nutzung: ' . $p . 'ban <Benutzername> [Grund] (Chat-Sperre, kein Account-Bann)', false, 'Syntax'];
                }
                $target = hbFindMember($m[1]);
                if ($target === null) {
                    return ['🚫 Mitglied „' . $m[1] . '" nicht gefunden.', false, 'Nicht gefunden: ' . $m[1]];
                }
                $guard = hbTargetGuard($target, $role);
                if ($guard !== null) {
                    return ['🚫 ' . $guard, false, 'Team/Bot-Ziel ' . $target['username']];
                }
                $reason = mb_substr(trim($m[2]), 0, 255);
                try {
                    hbApplyChatBan($target, $who, $reason);
                    hbModLog('ban', $who, (int) $target['id'], (string) $target['username'], $channel, 'Chat-Sperre' . ($reason !== '' ? ' · Grund: ' . $reason : ''));
                    hbAudit('hilfe_bot_ban', $who . ' hat ' . $target['username'] . ' eine Chat-Sperre gegeben' . ($reason !== '' ? ' (Grund: ' . $reason . ')' : '') . '.');
                    hbNotifyMember((int) $target['id'], '🚫 Du hast eine Chat-Sperre erhalten' . ($reason !== '' ? ' (Grund: ' . $reason . ')' : '') . '. Wende dich bei Fragen an die Moderation.');
                    return ['🚫 ' . (string) $target['display_name'] . ' hat jetzt eine Chat-Sperre' . ($reason !== '' ? ' (Grund: ' . $reason . ')' : '') . '. Aufheben mit ' . $p . 'unban ' . (string) $target['username'] . '.', true, (string) $target['username']];
                } catch (Throwable $ex) {
                    return ['🚫 Chat-Sperre fehlgeschlagen.', false, 'Fehler'];
                }
            case 'unban':
                $target = hbFindMember(trim($args));
                if ($target === null) {
                    return ['✅ Nutzung: ' . $p . 'unban <Benutzername> — Mitglied nicht gefunden.', false, 'Nicht gefunden'];
                }
                try {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM {hilfe_bot_chatbans} WHERE member_id = :m');
                    $stmt->execute([':m' => (int) $target['id']]);
                    $botBan = (int) $stmt->fetchColumn() > 0;
                    if (!$botBan && $role !== 'admin') {
                        return ['✅ ' . (string) $target['display_name'] . ' hat keine Bot-Chat-Sperre. Sperren aus dem Admin-Panel kann nur ein Admin aufheben.', false, 'Keine Bot-Sperre'];
                    }
                    if (!$botBan && (int) ($target['chat_banned'] ?? 0) === 0) {
                        return ['✅ ' . (string) $target['display_name'] . ' hat keine Chat-Sperre.', false, 'Keine Sperre'];
                    }
                    $pdo->prepare('DELETE FROM {hilfe_bot_chatbans} WHERE member_id = :m')->execute([':m' => (int) $target['id']]);
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM {hilfe_bot_mutes} WHERE member_id = :m AND muted_until > NOW()');
                    $stmt->execute([':m' => (int) $target['id']]);
                    $stillMuted = (int) $stmt->fetchColumn() > 0;
                    if (!$stillMuted) {
                        try {
                            $pdo->prepare('UPDATE {members} SET chat_banned = 0 WHERE id = :id')->execute([':id' => (int) $target['id']]);
                        } catch (Throwable $ex) {
                        }
                    }
                    hbModLog('unban', $who, (int) $target['id'], (string) $target['username'], $channel, 'Chat-Sperre aufgehoben');
                    hbAudit('hilfe_bot_unban', $who . ' hat die Chat-Sperre von ' . $target['username'] . ' aufgehoben.');
                    return ['✅ Chat-Sperre von ' . (string) $target['display_name'] . ' aufgehoben.' . ($stillMuted ? ' Die Stummschaltung läuft aber noch — aufheben mit ' . $p . 'unmute ' . (string) $target['username'] . '.' : ''), true, (string) $target['username']];
                } catch (Throwable $ex) {
                    return ['✅ Aufheben fehlgeschlagen.', false, 'Fehler'];
                }
            case 'lock':
            case 'unlock':
                $locked = hbLockedChannels();
                if ($cmd === 'lock') {
                    if (in_array($channel, $locked, true)) {
                        return ['🔒 Der Kanal „' . $channel . '" ist schon gesperrt. Öffnen mit ' . $p . 'unlock.', false, 'Schon gesperrt'];
                    }
                    $locked[] = $channel;
                    hbSetSetting('locked_channels', implode(',', $locked));
                    hbModLog('lock', $who, 0, '', $channel, 'Kanal gesperrt');
                    hbAudit('hilfe_bot_lock', $who . ' hat den Kanal „' . $channel . '" gesperrt.');
                    return ['🔒 Der Kanal wurde von ' . (string) ($member['display_name'] ?? $who) . ' gesperrt — nur das Team darf jetzt schreiben. Öffnen mit ' . $p . 'unlock.', true, 'Kanal ' . $channel];
                }
                if (!in_array($channel, $locked, true)) {
                    return ['🔓 Der Kanal „' . $channel . '" ist nicht gesperrt.', false, 'Nicht gesperrt'];
                }
                $locked = array_values(array_diff($locked, [$channel]));
                hbSetSetting('locked_channels', implode(',', $locked));
                hbModLog('unlock', $who, 0, '', $channel, 'Kanal geöffnet');
                hbAudit('hilfe_bot_unlock', $who . ' hat den Kanal „' . $channel . '" geöffnet.');
                return ['🔓 Der Kanal ist wieder offen — alle dürfen schreiben.', true, 'Kanal ' . $channel];
            case 'userinfo':
                $target = hbFindMember(trim($args));
                if ($target === null) {
                    return ['👤 Nutzung: ' . $p . 'userinfo <Benutzername> — Mitglied nicht gefunden.', false, 'Nicht gefunden'];
                }
                try {
                    $points = (int) ($target['points'] ?? 0);
                    $level = function_exists('memberLevel') ? memberLevel($points) : 1;
                    $created = strtotime((string) ($target['created_at'] ?? ''));
                    $mute = hbActiveMute((int) $target['id']);
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM {hilfe_bot_chatbans} WHERE member_id = :m');
                    $stmt->execute([':m' => (int) $target['id']]);
                    $botBan = (int) $stmt->fetchColumn() > 0;
                    $last = strtotime((string) ($target['last_activity'] ?? ''));
                    $text = '👤 ' . (string) $target['display_name'] . ' (@' . (string) $target['username'] . ', ' . hbMemberRole($target) . ')'
                        . ' · Mitglied seit ' . ($created !== false ? date('d.m.Y', $created) : '?')
                        . ' · ' . $points . ' Punkte (Level ' . $level . ')'
                        . ' · Verwarnungen aktiv: ' . hbActiveWarningCount((int) $target['id'])
                        . ' · Mute: ' . ($mute !== null ? 'bis ' . date('d.m.Y H:i', strtotime((string) $mute['muted_until'])) . ' Uhr' : 'nein')
                        . ' · Chat-Sperre: ' . (((int) ($target['chat_banned'] ?? 0) === 1) ? 'ja' . ($botBan ? ' (Bot)' : ' (Admin-Panel)') : 'nein')
                        . ' · Zuletzt aktiv: ' . ($last !== false ? date('d.m.Y H:i', $last) . ' Uhr' : 'unbekannt');
                    return [$text, true, (string) $target['username']];
                } catch (Throwable $ex) {
                    return ['👤 Info gerade nicht verfügbar.', false, 'Fehler'];
                }
            case 'modlog':
                $count = trim($args) === '' ? 5 : max(1, min(20, (int) $args));
                try {
                    $stmt = $pdo->prepare('SELECT * FROM {hilfe_bot_modlog} ORDER BY id DESC LIMIT :n');
                    $stmt->bindValue(':n', $count, PDO::PARAM_INT);
                    $stmt->execute();
                    $rows = $stmt->fetchAll();
                    if ($rows === []) {
                        return ['🛡️ Mod-Log ist leer.', true, 'leer'];
                    }
                    $parts = [];
                    foreach ($rows as $row) {
                        $parts[] = date('d.m. H:i', strtotime((string) $row['created_at']))
                            . ' ' . (string) $row['type']
                            . ' von ' . (string) $row['actor']
                            . ((string) $row['target_username'] !== '' ? ' → ' . (string) $row['target_username'] : '')
                            . ((string) $row['details'] !== '' ? ' (' . (string) $row['details'] . ')' : '');
                    }
                    return ['🛡️ Mod-Log (letzte ' . count($rows) . '): ' . implode(' · ', $parts), true, count($rows) . ' Einträge'];
                } catch (Throwable $ex) {
                    return ['🛡️ Mod-Log gerade nicht verfügbar.', false, 'Fehler'];
                }
            case 'slowmode':
                $arg = mb_strtolower(trim($args));
                if (in_array($arg, ['aus', 'off', '0'], true)) {
                    hbSetSetting('slowmode', '0');
                    hbAudit('hilfe_bot_slowmode', $who . ' hat den Slowmode ausgeschaltet.');
                    return ['🐌 Slowmode ist aus.', true, 'aus'];
                }
                $seconds = max(0, min(3600, (int) $arg));
                if ($seconds <= 0) {
                    return ['🐌 Nutzung: ' . $p . 'slowmode <Sekunden> oder ' . $p . 'slowmode aus', false, 'Syntax'];
                }
                hbSetSetting('slowmode', (string) $seconds);
                hbAudit('hilfe_bot_slowmode', $who . ' hat den Slowmode auf ' . $seconds . ' Sekunden gesetzt.');
                return ['🐌 Slowmode aktiv: Mitglieder können nur alle ' . $seconds . ' Sekunden schreiben (Team ausgenommen).', true, $seconds . 's'];
            case 'pin':
                $text = trim($args);
                if ($text === '') {
                    return ['📌 Nutzung: ' . $p . 'pin <Text>', false, 'Syntax'];
                }
                hbSetSetting('pin_text', mb_substr($text, 0, 500));
                hbSetSetting('pin_channel', $channel);
                hbSetSetting('pin_by', (string) ($member['display_name'] ?? $who));
                hbAudit('hilfe_bot_pin', $who . ' hat im Kanal „' . $channel . '" angepinnt: ' . mb_substr($text, 0, 200));
                return ['📌 Angepinnt: ' . $text, true, mb_substr($text, 0, 100)];
            case 'unpin':
                hbSetSetting('pin_text', '');
                hbSetSetting('pin_channel', '');
                hbSetSetting('pin_by', '');
                hbAudit('hilfe_bot_unpin', $who . ' hat die angepinnte Nachricht entfernt.');
                return ['📌 Angepinnte Nachricht entfernt.', true, ''];
            case 'ankuendigung':
                $text = trim($args);
                if ($text === '') {
                    return ['📣 Nutzung: ' . $p . 'ankuendigung <Text>', false, 'Syntax'];
                }
                hbAudit('hilfe_bot_ankuendigung', $who . ' hat eine Ankündigung gepostet: ' . mb_substr($text, 0, 200));
                return ['📣 ANKÜNDIGUNG: ' . $text, true, mb_substr($text, 0, 100)];
            case 'umfrage':
                $arg = trim($args);
                if (mb_strtolower($arg) === 'ende') {
                    try {
                        $stmt = $pdo->prepare("SELECT * FROM {hilfe_bot_polls} WHERE channel = :c AND status = 'open' ORDER BY id DESC LIMIT 1");
                        $stmt->execute([':c' => $channel]);
                        $poll = $stmt->fetch();
                        if ($poll === false) {
                            return ['🗳️ Hier läuft keine Umfrage.', false, 'Keine Umfrage'];
                        }
                        $pdo->prepare("UPDATE {hilfe_bot_polls} SET status = 'closed', ended_at = NOW() WHERE id = :id")
                            ->execute([':id' => (int) $poll['id']]);
                        $stmt = $pdo->prepare('SELECT vote, COUNT(*) AS c FROM {hilfe_bot_poll_votes} WHERE poll_id = :p GROUP BY vote');
                        $stmt->execute([':p' => (int) $poll['id']]);
                        $counts = ['ja' => 0, 'nein' => 0];
                        foreach ($stmt->fetchAll() as $row) {
                            $counts[(string) $row['vote']] = (int) $row['c'];
                        }
                        $total = $counts['ja'] + $counts['nein'];
                        $jaPct = $total > 0 ? (int) round($counts['ja'] * 100 / $total) : 0;
                        hbAudit('hilfe_bot_umfrage', $who . ' hat die Umfrage beendet: ' . $poll['question'] . ' (Ja ' . $counts['ja'] . ', Nein ' . $counts['nein'] . ').');
                        return ['🗳️ Umfrage beendet: „' . (string) $poll['question'] . '" — Ja: ' . $counts['ja'] . ' (' . $jaPct . '%) · Nein: ' . $counts['nein'] . ' (' . (100 - $jaPct) . '%) · Stimmen: ' . $total, true, 'Ja ' . $counts['ja'] . ' Nein ' . $counts['nein']];
                    } catch (Throwable $ex) {
                        return ['🗳️ Umfrage konnte nicht beendet werden.', false, 'Fehler'];
                    }
                }
                if ($arg === '') {
                    return ['🗳️ Nutzung: ' . $p . 'umfrage <Frage> — abstimmen mit ' . $p . 'vote ja/nein, beenden mit ' . $p . 'umfrage ende', false, 'Syntax'];
                }
                try {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {hilfe_bot_polls} WHERE channel = :c AND status = 'open'");
                    $stmt->execute([':c' => $channel]);
                    if ((int) $stmt->fetchColumn() > 0) {
                        return ['🗳️ Hier läuft schon eine Umfrage — erst mit ' . $p . 'umfrage ende beenden.', false, 'Läuft schon'];
                    }
                    $pdo->prepare('INSERT INTO {hilfe_bot_polls} (channel, question, created_by) VALUES (:c, :q, :by)')
                        ->execute([':c' => $channel, ':q' => mb_substr($arg, 0, 255), ':by' => (int) $member['id']]);
                    hbAudit('hilfe_bot_umfrage', $who . ' hat eine Umfrage gestartet: ' . mb_substr($arg, 0, 200));
                    return ['🗳️ UMFRAGE: ' . $arg . ' — Abstimmen mit ' . $p . 'vote ja oder ' . $p . 'vote nein!', true, mb_substr($arg, 0, 100)];
                } catch (Throwable $ex) {
                    return ['🗳️ Umfrage konnte nicht gestartet werden.', false, 'Fehler'];
                }
            case 'kick':
                return ['🚪 ' . $p . 'kick gibt es in der Shoutbox nicht — hier gibt es keine Anwesenheit, aus der man jemanden werfen könnte. Nimm stattdessen ' . $p . 'mute <Name> <Minuten>.', false, 'Nicht verfügbar'];
        }
        return ['', false, ''];
    }
}

if (!function_exists('hbExpireMutes')) {
    /** Abgelaufene Stummschaltungen aufheben (inkl. Chat-Sperre). */
    function hbExpireMutes(): void
    {
        try {
            $pdo = getPDO();
            $rows = $pdo->query('SELECT member_id FROM {hilfe_bot_mutes} WHERE muted_until <= NOW()')->fetchAll();
            foreach ($rows as $row) {
                $pdo->prepare('DELETE FROM {hilfe_bot_mutes} WHERE member_id = :m')->execute([':m' => (int) $row['member_id']]);
                try {
                    $pdo->prepare('UPDATE {members} SET chat_banned = 0 WHERE id = :id')->execute([':id' => (int) $row['member_id']]);
                } catch (Throwable $ex) {
                }
            }
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('hbActiveMute')) {
    /** Aktive Bot-Stummschaltung eines Mitglieds (oder null). */
    function hbActiveMute(int $memberId): ?array
    {
        try {
            $stmt = getPDO()->prepare('SELECT * FROM {hilfe_bot_mutes} WHERE member_id = :m AND muted_until > NOW() LIMIT 1');
            $stmt->execute([':m' => $memberId]);
            $row = $stmt->fetch();
            return $row === false ? null : $row;
        } catch (Throwable $ex) {
            return null;
        }
    }
}

if (!function_exists('hbGlobalLimitReached')) {
    /** Globales Bot-Limit: max. X Bot-Nachrichten pro Minute. */
    function hbGlobalLimitReached(): bool
    {
        $limit = max(1, min(300, (int) hbSetting('global_limit')));
        try {
            $stmt = getPDO()->prepare('SELECT COUNT(*) FROM {shoutbox} WHERE member_id = :bot AND created_at >= DATE_SUB(NOW(), INTERVAL 60 SECOND)');
            $stmt->execute([':bot' => hbEnsureBotMember()]);
            return (int) $stmt->fetchColumn() >= $limit;
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('hbExecute')) {
    /**
     * Eine Shoutbox-Nachricht auswerten: Befehl, FAQ oder Willkommen.
     * Rollenprüfung + Cooldown + Log passieren hier serverseitig.
     */
    function hbExecute(array $msg, array $member): void
    {
        $channel = (string) ($msg['channel'] ?? 'allgemein');
        $text = trim((string) ($msg['message'] ?? ''));
        $memberId = (int) $member['id'];
        $username = (string) ($member['username'] ?? '');
        $role = hbMemberRole($member);
        $prefix = hbPrefix();

        // AutoMod zuerst: Treffer = Nachricht soft-löschen + Aktion,
        // keine Befehls-/FAQ-/Willkommens-Verarbeitung mehr.
        if (hbAutoModEnforce($msg, $member, $role)) {
            return;
        }

        // Willkommen bei der ersten Shoutbox-Nachricht (einmalig).
        $isFirst = false;
        try {
            $stmt = getPDO()->prepare('INSERT IGNORE INTO {hilfe_bot_welcomed} (member_id) VALUES (:m)');
            $stmt->execute([':m' => $memberId]);
            $isFirst = $stmt->rowCount() > 0;
        } catch (Throwable $ex) {
        }

        if (!str_starts_with($text, $prefix)) {
            // FAQ-Auto-Antwort (kein Befehl), mit globalem Cooldown.
            if (hbSetting('faq_on') === '1' && !hbGlobalLimitReached()
                && time() - (int) hbSetting('last_faq_at') >= max(0, (int) hbSetting('faq_cooldown'))) {
                try {
                    $rows = getPDO()->query('SELECT * FROM {hilfe_bot_faq} WHERE enabled = 1 ORDER BY id ASC')->fetchAll();
                    foreach ($rows as $row) {
                        foreach (explode(',', (string) $row['keywords']) as $kw) {
                            $kw = trim($kw);
                            if ($kw !== '' && mb_stripos($text, $kw) !== false) {
                                hbSetSetting('last_faq_at', (string) time());
                                hbSay($channel, hbPlaceholders((string) $row['answer'], $member));
                                hbLog($memberId, $username, 'faq:' . mb_substr($kw, 0, 50), $channel, true, 'Auto-Antwort');
                                break 2;
                            }
                        }
                    }
                } catch (Throwable $ex) {
                }
            }
            if ($isFirst && hbSetting('welcome_on') === '1' && !hbGlobalLimitReached()) {
                hbSay($channel, hbPlaceholders(hbSetting('welcome_text'), $member));
                hbLog($memberId, $username, 'willkommen', $channel, true, 'Erste Nachricht');
            }
            return;
        }

        $rest = trim(substr($text, strlen($prefix)));
        if ($rest === '' || preg_match('/^([a-zA-Z0-9äöüÄÖÜß_-]+)\s*(.*)$/s', $rest, $m) !== 1) {
            return;
        }
        $rawName = mb_strtolower($m[1]);
        $args = trim($m[2] ?? '');
        $aliases = hbAliases();
        $cmd = $aliases[$rawName] ?? $rawName;
        if (($rawName === 'ja' || $rawName === 'nein') && $args === '') {
            $args = $rawName;
        }

        $commands = hbCommands();
        $isBuiltin = isset($commands[$cmd]);
        $custom = null;
        if (!$isBuiltin) {
            try {
                $stmt = getPDO()->prepare('SELECT * FROM {hilfe_bot_custom} WHERE name = :n AND enabled = 1 LIMIT 1');
                $stmt->execute([':n' => $cmd]);
                $row = $stmt->fetch();
                $custom = $row === false ? null : $row;
            } catch (Throwable $ex) {
            }
        }
        if (!$isBuiltin && $custom === null) {
            if (hbSetting('unknown_hint') === '1' && !hbGlobalLimitReached()) {
                hbSay($channel, '🤔 Den Befehl ' . $prefix . $rawName . ' kenne ich nicht. Alle Befehle: ' . $prefix . 'hilfe');
            }
            hbLog($memberId, $username, $prefix . $rawName, $channel, false, 'Unbekannter Befehl');
            return;
        }
        if ($isBuiltin && !hbCmdEnabled($cmd)) {
            hbLog($memberId, $username, $prefix . $cmd, $channel, false, 'Befehl deaktiviert');
            return;
        }

        $needRole = $isBuiltin ? $commands[$cmd][0] : (string) $custom['role'];
        if (hbRoleRank($role) < hbRoleRank($needRole)) {
            if (!hbGlobalLimitReached()) {
                hbSay($channel, '⛔ ' . (string) ($member['display_name'] ?? $username) . ', ' . $prefix . $cmd . ' dürfen nur ' . ($needRole === 'admin' ? 'Admins' : 'Moderatoren/Admins') . ' nutzen.');
            }
            hbLog($memberId, $username, $prefix . $cmd, $channel, false, 'Abgelehnt: Rolle ' . $role . ' < ' . $needRole);
            return;
        }

        // Cooldown pro Mitglied + Befehl (Team ausgenommen).
        $cooldown = max(0, min(3600, (int) hbSetting('cooldown')));
        if ($cooldown > 0 && $role === 'member') {
            try {
                $stmt = getPDO()->prepare('SELECT COUNT(*) FROM {hilfe_bot_log} WHERE member_id = :m AND command = :c AND success = 1 AND created_at >= DATE_SUB(NOW(), INTERVAL :s SECOND)');
                $stmt->bindValue(':m', $memberId, PDO::PARAM_INT);
                $stmt->bindValue(':c', $prefix . $cmd);
                $stmt->bindValue(':s', $cooldown, PDO::PARAM_INT);
                $stmt->execute();
                if ((int) $stmt->fetchColumn() > 0) {
                    hbLog($memberId, $username, $prefix . $cmd, $channel, false, 'Cooldown');
                    return;
                }
            } catch (Throwable $ex) {
            }
        }
        if (hbGlobalLimitReached()) {
            hbLog($memberId, $username, $prefix . $cmd, $channel, false, 'Globales Bot-Limit');
            return;
        }

        if ($custom !== null) {
            $answer = hbPlaceholders((string) $custom['answer'], $member);
            if ($args !== '') {
                $answer = str_replace('{args}', $args, $answer);
            }
            hbSay($channel, $answer);
            hbLog($memberId, $username, $prefix . $cmd, $channel, true, 'Eigener Befehl');
            return;
        }
        if ($needRole === 'mod') {
            [$answer, $ok, $details] = hbRunModCommand($cmd, $args, $member, $role, $channel);
        } else {
            [$answer, $ok] = hbRunMemberCommand($cmd, $args, $member, $role, $channel);
            $details = '';
        }
        if ($answer !== '') {
            hbSay($channel, $answer);
        }
        hbLog($memberId, $username, $prefix . $cmd, $channel, $ok, $details);

        if ($isFirst && hbSetting('welcome_on') === '1') {
            hbSay($channel, hbPlaceholders(hbSetting('welcome_text'), $member));
        }
    }
}

if (!function_exists('hbProcess')) {
    /**
     * Neue Shoutbox-Nachrichten verarbeiten (Claim-Tabelle gegen
     * Doppel-Ausführung bei parallelen Requests).
     */
    function hbProcess(): void
    {
        if (hbSetting('bot_on') !== '1' || !hbSetup()) {
            return;
        }
        try {
            hbExpireMutes();
            $pdo = getPDO();
            $lastId = (int) hbSetting('last_id');
            $botId = hbEnsureBotMember();
            $stmt = $pdo->prepare('SELECT s.id, s.member_id, s.message, s.channel, s.created_at FROM {shoutbox} s WHERE s.id > :last AND s.member_id != :bot ORDER BY s.id ASC LIMIT 30');
            $stmt->execute([':last' => $lastId, ':bot' => $botId]);
            $rows = $stmt->fetchAll();
            $maxSeen = $lastId;
            foreach ($rows as $row) {
                $maxSeen = max($maxSeen, (int) $row['id']);
                $claim = $pdo->prepare('INSERT IGNORE INTO {hilfe_bot_processed} (shoutbox_id) VALUES (:id)');
                $claim->execute([':id' => (int) $row['id']]);
                if ($claim->rowCount() === 0) {
                    continue; // Ein anderer Request war schneller.
                }
                $mStmt = $pdo->prepare("SELECT * FROM {members} WHERE id = :id AND status = 'active' LIMIT 1");
                $mStmt->execute([':id' => (int) $row['member_id']]);
                $member = $mStmt->fetch();
                if ($member === false || (int) ($member['shadow_banned'] ?? 0) === 1) {
                    continue;
                }
                hbExecute($row, $member);
            }
            if ($maxSeen > $lastId) {
                hbSetSetting('last_id', (string) $maxSeen);
            }
            hbTimerCheck();
        } catch (Throwable $ex) {
            // Der Bot darf nie eine Seite brechen.
        }
    }
}

if (!function_exists('hbEnforcePosting')) {
    /**
     * Mute/Slowmode VOR dem Core-Posting prüfen. Läuft beim Laden des
     * Plugins, also bevor shoutbox.php bzw. chat-api.php die Nachricht
     * speichern. Blockiert mit JSON-Fehler (Chat-Leiste) bzw. Redirect
     * mit Hinweis (Shoutbox-Formular). Kein Zustandswechsel vor der
     * CSRF-Prüfung des Kerns — nur die eigene Nachricht wird verhindert.
     */
    function hbEnforcePosting(): void
    {
        if (hbSetting('bot_on') !== '1' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return;
        }
        $script = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '')));
        $isShoutboxForm = $script === 'shoutbox.php' && (($_POST['action'] ?? 'posten') === 'posten');
        $isChannelSend = $script === 'chat-api.php' && (($_POST['action'] ?? '') === 'channel_send');
        if (!$isShoutboxForm && !$isChannelSend) {
            return;
        }
        $memberId = (int) ($_SESSION['member_id'] ?? 0);
        if ($memberId <= 0 || !hbSetup()) {
            return;
        }
        try {
            hbExpireMutes();
            $stmt = getPDO()->prepare("SELECT * FROM {members} WHERE id = :id AND status = 'active' LIMIT 1");
            $stmt->execute([':id' => $memberId]);
            $member = $stmt->fetch();
            if ($member === false) {
                return;
            }
            $block = '';
            $wait = 0;
            // Kanal-Sperre (!lock): nur Team darf schreiben.
            $postChannel = $isChannelSend
                ? (string) ($_POST['channel'] ?? 'allgemein')
                : (string) ($_POST['kanal'] ?? 'allgemein');
            if (preg_match('/^[a-z-]+$/', $postChannel) !== 1) {
                $postChannel = 'allgemein';
            }
            if (in_array($postChannel, hbLockedChannels(), true) && hbMemberRole($member) === 'member') {
                $block = '🔒 Dieser Kanal ist gerade gesperrt — nur das Team darf schreiben.';
            }
            $mute = hbActiveMute($memberId);
            if ($block !== '') {
                // Sperre hat Vorrang, Mute/Slowmode unten überspringen.
            } elseif ($mute !== null) {
                $wait = max(1, (int) ceil((strtotime((string) $mute['muted_until']) - time()) / 60));
                $block = '🔇 Du bist noch ' . $wait . ' Minuten stummgeschaltet' . (trim((string) $mute['reason']) !== '' ? ' (Grund: ' . trim((string) $mute['reason']) . ')' : '') . '.';
            } else {
                $slow = max(0, (int) hbSetting('slowmode'));
                if ($slow > 0 && hbMemberRole($member) === 'member') {
                    $stmt = getPDO()->prepare('SELECT created_at FROM {shoutbox} WHERE member_id = :m ORDER BY id DESC LIMIT 1');
                    $stmt->execute([':m' => $memberId]);
                    $last = $stmt->fetchColumn();
                    if ($last !== false) {
                        $elapsed = time() - strtotime((string) $last);
                        if ($elapsed < $slow) {
                            $wait = $slow - $elapsed;
                            $block = '🐌 Slowmode: Bitte noch ' . $wait . ' Sekunden warten.';
                        }
                    }
                }
            }
            if ($block === '') {
                return;
            }
            if ($isChannelSend) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => $block], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $channel = (string) ($_POST['kanal'] ?? 'allgemein');
            if (preg_match('/^[a-z-]+$/', $channel) !== 1) {
                $channel = 'allgemein';
            }
            header('Location: shoutbox.php?kanal=' . urlencode($channel) . '&hb_notice=' . urlencode($block));
            exit;
        } catch (Throwable $ex) {
        }
    }
}

if (!function_exists('hbInject')) {
    /**
     * Output-Buffer: Nachrichten aus diesem Request verarbeiten, Bot-
     * Antworten in die Shoutbox-Liste einhängen, Pin-Karte + Hinweis
     * anzeigen, Bot-Nachrichten mit BOT-Badge markieren.
     * JSON-/AJAX-Antworten (kein </html>) bleiben unverändert.
     */
    function hbInject(string $html): string
    {
        try {
            $GLOBALS['hb_in_buffer'] = true;
            $GLOBALS['hb_buffer_msgs'] = [];
            hbProcess();
            $GLOBALS['hb_in_buffer'] = false;
            if (!str_contains($html, '</html>') || !str_contains($html, '<body')) {
                return $html;
            }
            $script = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '')));
            $css = '<style>'
                . '.hb-pin{margin:0 0 14px;padding:12px 16px;border-radius:14px;background:linear-gradient(90deg,#7C3AED,#2563EB);color:#fff;font-weight:600;box-shadow:0 4px 18px rgba(15,23,42,.15);word-wrap:break-word}'
                . '.hb-pin small{display:block;font-weight:400;opacity:.85;margin-top:4px}'
                . '.hb-bot-badge{display:inline-block;background:#5865F2;color:#fff;font-size:10px;font-weight:800;letter-spacing:.06em;padding:1px 6px;border-radius:999px;vertical-align:2px;margin-left:4px}'
                . '.hb-bot-item{background:rgba(88,101,242,.08);border-radius:12px}'
                . '</style>';
            $botUser = '';
            try {
                $stmt = getPDO()->prepare('SELECT username FROM {members} WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => hbEnsureBotMember()]);
                $botUser = (string) ($stmt->fetchColumn() ?: '');
            } catch (Throwable $ex) {
            }
            $js = '';
            if ($botUser !== '') {
                $js = '<script>(function(){var u=' . json_encode($botUser) . ';'
                    . 'document.querySelectorAll(\'a[href*="user=\'+u+\'"]\').forEach(function(a){'
                    . 'if(a.dataset.hbBot)return;a.dataset.hbBot="1";'
                    . 'var b=document.createElement("span");b.className="hb-bot-badge";b.textContent="BOT";'
                    . 'a.parentNode.insertBefore(b,a.nextSibling);'
                    . 'var li=a.closest(".shout-item");if(li)li.classList.add("hb-bot-item");});})();</script>';
            }
            $html = preg_replace('/<\/body>/i', $css . $js . '</body>', $html, 1) ?? $html;

            if ($script !== 'shoutbox.php') {
                return $html;
            }
            $channel = (string) ($_GET['kanal'] ?? 'allgemein');

            // Hinweis nach Mute-/Slowmode-Blockade.
            $notice = trim((string) ($_GET['hb_notice'] ?? ''));
            if ($notice !== '' && str_contains($html, '<div class="shoutbox-card">')) {
                $html = str_replace(
                    '<div class="shoutbox-card">',
                    '<p class="alert alert-error">' . hbEsc(mb_substr($notice, 0, 300)) . '</p><div class="shoutbox-card">',
                    $html
                );
            }
            // Angepinnte Nachricht über der Shoutbox.
            $pin = trim(hbSetting('pin_text'));
            $pinChannel = trim(hbSetting('pin_channel'));
            if ($pin !== '' && ($pinChannel === '' || $pinChannel === $channel)
                && str_contains($html, '<div class="shoutbox-card">')) {
                $pinHtml = '<div class="hb-pin" role="note">📌 ' . hbEsc($pin)
                    . (trim(hbSetting('pin_by')) !== '' ? '<small>Angepinnt von ' . hbEsc(trim(hbSetting('pin_by'))) . '</small>' : '')
                    . '</div>';
                $html = str_replace('<div class="shoutbox-card">', $pinHtml . '<div class="shoutbox-card">', $html);
            }
            // Bot-Antworten aus diesem Request in die Liste einhängen.
            $msgs = array_values(array_filter(
                $GLOBALS['hb_buffer_msgs'] ?? [],
                static fn(array $m): bool => $m['channel'] === $channel
            ));
            if ($msgs !== []) {
                $items = '';
                foreach ($msgs as $m) {
                    $items .= '<li class="shout-item hb-bot-item"><span class="msg-avatar" aria-hidden="true">'
                        . hbEsc(trim(hbSetting('bot_emoji')) ?: '🤖') . '</span><div class="shout-item-main">'
                        . '<strong>' . hbEsc(hbBotDisplayName()) . '</strong><span class="hb-bot-badge">BOT</span> '
                        . '<span class="muted small">gerade eben</span><p>' . hbEsc($m['text']) . '</p></div></li>';
                }
                $cleared = ($GLOBALS['hb_cleared_channel'] ?? '') === $channel;
                if (preg_match('/<ul class="shout-list">.*?<\/ul>/s', $html) === 1) {
                    if ($cleared) {
                        $html = preg_replace('/<ul class="shout-list">.*?<\/ul>/s', '<ul class="shout-list">' . $items . '</ul>', $html, 1) ?? $html;
                    } else {
                        $html = preg_replace('/(<ul class="shout-list">.*?)<\/ul>/s', '$1' . $items . '</ul>', $html, 1) ?? $html;
                    }
                } elseif (str_contains($html, 'Noch keine Nachrichten')) {
                    $html = preg_replace('/<p class="muted">Noch keine Nachrichten[^<]*<\/p>/', '<ul class="shout-list">' . $items . '</ul>', $html, 1) ?? $html;
                }
            }
            return $html;
        } catch (Throwable $ex) {
            $GLOBALS['hb_in_buffer'] = false;
            return $html;
        }
    }
}

if (!function_exists('hbRenderAdminPage')) {
    /** Einstellungs-Seite (Admin → Plugin Manager → Einstellungen). */
    function hbRenderAdminPage(): void
    {
        hbSetup();
        $msg = '';
        $err = '';
        $pdo = getPDO();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (function_exists('csrf_check')) {
                csrf_check();
            }
            $action = (string) ($_POST['hb_action'] ?? '');
            try {
                if ($action === 'save') {
                    $prefix = trim((string) ($_POST['prefix'] ?? '!'));
                    if ($prefix === '' || mb_strlen($prefix) > 3 || preg_match('/[\s<>\"\']/', $prefix) === 1) {
                        $err = 'Das Präfix darf 1–3 Zeichen lang sein (ohne Leerzeichen). Es wurde nicht geändert.';
                        $prefix = hbPrefix();
                    }
                    $urls = [];
                    foreach (['discord_url', 'twitch_url', 'youtube_url', 'server_url'] as $key) {
                        $url = trim((string) ($_POST[$key] ?? ''));
                        if ($url !== '' && preg_match('#^https?://#i', $url) !== 1 && !str_starts_with($url, '/')) {
                            $err = 'Links müssen mit http:// oder https:// beginnen (oder leer sein). Ungültiger Link wurde nicht gespeichert.';
                            $url = hbSetting($key);
                        }
                        $urls[$key] = mb_substr($url, 0, 500);
                    }
                    $values = [
                        'bot_on' => isset($_POST['bot_on']) ? '1' : '0',
                        'prefix' => $prefix,
                        'bot_name' => mb_substr(trim((string) ($_POST['bot_name'] ?? 'Hilfe-Bot')) ?: 'Hilfe-Bot', 0, 30),
                        'bot_emoji' => mb_substr(trim((string) ($_POST['bot_emoji'] ?? '🤖')) ?: '🤖', 0, 8),
                        'cooldown' => (string) max(0, min(3600, (int) ($_POST['cooldown'] ?? 5))),
                        'global_limit' => (string) max(1, min(300, (int) ($_POST['global_limit'] ?? 30))),
                        'unknown_hint' => isset($_POST['unknown_hint']) ? '1' : '0',
                        'welcome_on' => isset($_POST['welcome_on']) ? '1' : '0',
                        'welcome_text' => mb_substr(trim((string) ($_POST['welcome_text'] ?? '')), 0, 500),
                        'faq_on' => isset($_POST['faq_on']) ? '1' : '0',
                        'faq_cooldown' => (string) max(0, min(86400, (int) ($_POST['faq_cooldown'] ?? 60))),
                        'rules_text' => mb_substr(trim((string) ($_POST['rules_text'] ?? '')), 0, 500),
                        'server_text' => mb_substr(trim((string) ($_POST['server_text'] ?? '')), 0, 500),
                        'jokes' => mb_substr(trim((string) ($_POST['jokes'] ?? '')), 0, 8000),
                        'quotes' => mb_substr(trim((string) ($_POST['quotes'] ?? '')), 0, 8000),
                        // v1.1.0 Moderation + AutoMod
                        'del_max' => (string) max(1, min(500, (int) ($_POST['del_max'] ?? 100))),
                        'warn_expire_days' => (string) max(0, min(3650, (int) ($_POST['warn_expire_days'] ?? 30))),
                        'escalation_mute_at' => (string) max(0, min(100, (int) ($_POST['escalation_mute_at'] ?? 3))),
                        'escalation_mute_minutes' => (string) max(1, min(10080, (int) ($_POST['escalation_mute_minutes'] ?? 60))),
                        'escalation_ban_at' => (string) max(0, min(100, (int) ($_POST['escalation_ban_at'] ?? 5))),
                        'automod_on' => isset($_POST['automod_on']) ? '1' : '0',
                        'automod_notice' => isset($_POST['automod_notice']) ? '1' : '0',
                        'automod_mute_minutes' => (string) max(1, min(10080, (int) ($_POST['automod_mute_minutes'] ?? 10))),
                        'automod_exempt_mod' => isset($_POST['automod_exempt_mod']) ? '1' : '0',
                        'automod_exempt_admin' => isset($_POST['automod_exempt_admin']) ? '1' : '0',
                        'automod_exempt_channels' => mb_substr(trim((string) ($_POST['automod_exempt_channels'] ?? '')), 0, 500),
                        'am_word_on' => isset($_POST['am_word_on']) ? '1' : '0',
                        'am_word_action' => in_array((string) ($_POST['am_word_action'] ?? ''), ['delete', 'delete_warn', 'delete_mute'], true) ? (string) $_POST['am_word_action'] : 'delete_warn',
                        'am_word_mode' => (string) ($_POST['am_word_mode'] ?? '') === 'substring' ? 'substring' : 'whole',
                        'am_word_blacklist' => mb_substr(trim((string) ($_POST['am_word_blacklist'] ?? '')), 0, 20000),
                        'am_word_whitelist' => mb_substr(trim((string) ($_POST['am_word_whitelist'] ?? '')), 0, 5000),
                        'am_link_on' => isset($_POST['am_link_on']) ? '1' : '0',
                        'am_link_action' => in_array((string) ($_POST['am_link_action'] ?? ''), ['delete', 'delete_warn', 'delete_mute'], true) ? (string) $_POST['am_link_action'] : 'delete',
                        'am_link_min_age_days' => (string) max(0, min(3650, (int) ($_POST['am_link_min_age_days'] ?? 1))),
                        'am_link_min_points' => (string) max(0, min(1000000, (int) ($_POST['am_link_min_points'] ?? 0))),
                        'am_link_whitelist' => mb_substr(trim((string) ($_POST['am_link_whitelist'] ?? '')), 0, 5000),
                        'am_discord_invite_on' => isset($_POST['am_discord_invite_on']) ? '1' : '0',
                        'am_caps_on' => isset($_POST['am_caps_on']) ? '1' : '0',
                        'am_caps_action' => in_array((string) ($_POST['am_caps_action'] ?? ''), ['delete', 'delete_warn', 'delete_mute'], true) ? (string) $_POST['am_caps_action'] : 'delete',
                        'am_caps_percent' => (string) max(1, min(100, (int) ($_POST['am_caps_percent'] ?? 70))),
                        'am_caps_min_length' => (string) max(1, min(200, (int) ($_POST['am_caps_min_length'] ?? 10))),
                        'am_spam_on' => isset($_POST['am_spam_on']) ? '1' : '0',
                        'am_spam_action' => in_array((string) ($_POST['am_spam_action'] ?? ''), ['delete', 'delete_warn', 'delete_mute'], true) ? (string) $_POST['am_spam_action'] : 'delete_warn',
                        'am_spam_count' => (string) max(1, min(100, (int) ($_POST['am_spam_count'] ?? 5))),
                        'am_spam_seconds' => (string) max(1, min(3600, (int) ($_POST['am_spam_seconds'] ?? 10))),
                        'am_repeat_count' => (string) max(2, min(50, (int) ($_POST['am_repeat_count'] ?? 3))),
                        'am_mention_max' => (string) max(0, min(100, (int) ($_POST['am_mention_max'] ?? 5))),
                        'am_emoji_max' => (string) max(0, min(200, (int) ($_POST['am_emoji_max'] ?? 10))),
                        'am_zalgo_on' => isset($_POST['am_zalgo_on']) ? '1' : '0',
                        'am_zalgo_action' => in_array((string) ($_POST['am_zalgo_action'] ?? ''), ['delete', 'delete_warn', 'delete_mute'], true) ? (string) $_POST['am_zalgo_action'] : 'delete',
                        'am_zalgo_max' => (string) max(0, min(500, (int) ($_POST['am_zalgo_max'] ?? 10))),
                        'timer_on' => isset($_POST['timer_on']) ? '1' : '0',
                        'timer_interval_min' => (string) max(1, min(1440, (int) ($_POST['timer_interval_min'] ?? 30))),
                        'timer_active_window_min' => (string) max(1, min(1440, (int) ($_POST['timer_active_window_min'] ?? 15))),
                        'timer_channel' => preg_match('/^[a-z-]+$/', trim((string) ($_POST['timer_channel'] ?? 'allgemein'))) === 1 ? trim((string) $_POST['timer_channel']) : 'allgemein',
                        'timer_messages' => mb_substr(trim((string) ($_POST['timer_messages'] ?? '')), 0, 8000),
                    ] + $urls;
                    foreach ($values as $key => $value) {
                        hbSetSetting($key, $value);
                    }
                    foreach (array_keys(hbCommands()) as $cmd) {
                        hbSetSetting('cmd_' . $cmd, isset($_POST['cmd_' . $cmd]) ? '1' : '0');
                    }
                    hbSyncBotName();
                    hbAudit('plugin_einstellungen', 'Plugin „Hilfe-Chatbot": Einstellungen gespeichert.');
                    $msg = 'Einstellungen gespeichert.';
                } elseif ($action === 'custom_save') {
                    $id = (int) ($_POST['id'] ?? 0);
                    $name = mb_strtolower(trim((string) ($_POST['name'] ?? '')));
                    $name = ltrim($name, hbPrefix());
                    $answer = mb_substr(trim((string) ($_POST['answer'] ?? '')), 0, 1000);
                    $role = in_array((string) ($_POST['role'] ?? ''), ['member', 'mod', 'admin'], true) ? (string) $_POST['role'] : 'member';
                    $enabled = isset($_POST['enabled']) ? 1 : 0;
                    if (preg_match('/^[a-z0-9_-]{2,50}$/', $name) !== 1) {
                        $err = 'Befehlsname: nur Kleinbuchstaben, Zahlen, - und _ (2–50 Zeichen), ohne Präfix.';
                    } elseif (isset(hbCommands()[$name]) || isset(hbAliases()[$name])) {
                        $err = '„' . $name . '" ist schon ein eingebauter Befehl und kann nicht überschrieben werden.';
                    } elseif ($answer === '') {
                        $err = 'Bitte eine Antwort eintragen.';
                    } elseif ($id > 0) {
                        $pdo->prepare('UPDATE {hilfe_bot_custom} SET name = :n, answer = :a, role = :r, enabled = :e WHERE id = :id')
                            ->execute([':n' => $name, ':a' => $answer, ':r' => $role, ':e' => $enabled, ':id' => $id]);
                        $msg = 'Eigener Befehl ' . hbPrefix() . $name . ' gespeichert.';
                    } else {
                        $pdo->prepare('INSERT INTO {hilfe_bot_custom} (name, answer, role, enabled) VALUES (:n, :a, :r, :e) ON DUPLICATE KEY UPDATE answer = VALUES(answer), role = VALUES(role), enabled = VALUES(enabled)')
                            ->execute([':n' => $name, ':a' => $answer, ':r' => $role, ':e' => $enabled]);
                        $msg = 'Eigener Befehl ' . hbPrefix() . $name . ' angelegt.';
                    }
                    if ($msg !== '') {
                        hbAudit('hilfe_bot_custom', 'Eigener Bot-Befehl ' . hbPrefix() . $name . ' gespeichert (Rolle: ' . $role . ').');
                    }
                } elseif ($action === 'custom_delete') {
                    $pdo->prepare('DELETE FROM {hilfe_bot_custom} WHERE id = :id')->execute([':id' => (int) ($_POST['id'] ?? 0)]);
                    $msg = 'Eigener Befehl gelöscht.';
                } elseif ($action === 'faq_save') {
                    $id = (int) ($_POST['id'] ?? 0);
                    $keywords = mb_substr(trim((string) ($_POST['keywords'] ?? '')), 0, 255);
                    $answer = mb_substr(trim((string) ($_POST['answer'] ?? '')), 0, 1000);
                    $enabled = isset($_POST['enabled']) ? 1 : 0;
                    if ($keywords === '' || $answer === '') {
                        $err = 'Bitte Stichwörter und Antwort eintragen.';
                    } elseif ($id > 0) {
                        $pdo->prepare('UPDATE {hilfe_bot_faq} SET keywords = :k, answer = :a, enabled = :e WHERE id = :id')
                            ->execute([':k' => $keywords, ':a' => $answer, ':e' => $enabled, ':id' => $id]);
                        $msg = 'FAQ-Auto-Antwort gespeichert.';
                    } else {
                        $pdo->prepare('INSERT INTO {hilfe_bot_faq} (keywords, answer, enabled) VALUES (:k, :a, :e)')
                            ->execute([':k' => $keywords, ':a' => $answer, ':e' => $enabled]);
                        $msg = 'FAQ-Auto-Antwort angelegt.';
                    }
                } elseif ($action === 'faq_delete') {
                    $pdo->prepare('DELETE FROM {hilfe_bot_faq} WHERE id = :id')->execute([':id' => (int) ($_POST['id'] ?? 0)]);
                    $msg = 'FAQ-Auto-Antwort gelöscht.';
                } elseif ($action === 'unmute') {
                    $memberId = (int) ($_POST['member_id'] ?? 0);
                    $pdo->prepare('DELETE FROM {hilfe_bot_mutes} WHERE member_id = :m')->execute([':m' => $memberId]);
                    try {
                        $pdo->prepare('UPDATE {members} SET chat_banned = 0 WHERE id = :id')->execute([':id' => $memberId]);
                    } catch (Throwable $ex) {
                    }
                    hbAudit('hilfe_bot_unmute', 'Stummschaltung über die Plugin-Einstellungen aufgehoben (Mitglied #' . $memberId . ').');
                    $msg = 'Stummschaltung aufgehoben.';
                } elseif ($action === 'unpin') {
                    hbSetSetting('pin_text', '');
                    hbSetSetting('pin_channel', '');
                    hbSetSetting('pin_by', '');
                    $msg = 'Angepinnte Nachricht entfernt.';
                } elseif ($action === 'restore') {
                    $shoutboxId = (int) ($_POST['shoutbox_id'] ?? 0);
                    if (hbRestoreDeleted($shoutboxId)) {
                        hbAudit('hilfe_bot_restore', 'Gelöschte Shoutbox-Nachricht #' . $shoutboxId . ' über das Mod-Log wiederhergestellt.');
                        $msg = 'Nachricht #' . $shoutboxId . ' wiederhergestellt.';
                    } else {
                        $err = 'Nachricht konnte nicht wiederhergestellt werden (nicht mehr vorhanden?).';
                    }
                } elseif ($action === 'unban') {
                    $memberId = (int) ($_POST['member_id'] ?? 0);
                    $pdo->prepare('DELETE FROM {hilfe_bot_chatbans} WHERE member_id = :m')->execute([':m' => $memberId]);
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM {hilfe_bot_mutes} WHERE member_id = :m AND muted_until > NOW()');
                    $stmt->execute([':m' => $memberId]);
                    if ((int) $stmt->fetchColumn() === 0) {
                        try {
                            $pdo->prepare('UPDATE {members} SET chat_banned = 0 WHERE id = :id')->execute([':id' => $memberId]);
                        } catch (Throwable $ex) {
                        }
                    }
                    hbAudit('hilfe_bot_unban', 'Chat-Sperre über die Plugin-Einstellungen aufgehoben (Mitglied #' . $memberId . ').');
                    $msg = 'Chat-Sperre aufgehoben.';
                } elseif ($action === 'unlock') {
                    $channel = trim((string) ($_POST['channel'] ?? ''));
                    $locked = array_values(array_diff(hbLockedChannels(), [$channel]));
                    hbSetSetting('locked_channels', implode(',', $locked));
                    hbAudit('hilfe_bot_unlock', 'Kanal „' . $channel . '" über die Plugin-Einstellungen geöffnet.');
                    $msg = 'Kanal „' . $channel . '" geöffnet.';
                }
            } catch (Throwable $ex) {
                $err = 'Speichern fehlgeschlagen: ' . $ex->getMessage();
            }
        }

        $check = static fn(string $key): string => hbSetting($key) === '1' ? ' checked' : '';
        $csrf = function_exists('csrf_token') ? csrf_token() : '';
        $botId = 0;
        $botUser = '';
        try {
            $botId = hbEnsureBotMember();
            $stmt = $pdo->prepare('SELECT username FROM {members} WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $botId]);
            $botUser = (string) ($stmt->fetchColumn() ?: '');
        } catch (Throwable $ex) {
        }
        $customRows = [];
        $faqRows = [];
        $logRows = [];
        $muteRows = [];
        $modlogRows = [];
        $chatbanRows = [];
        $modlogFilterType = trim((string) ($_GET['modlog_type'] ?? ''));
        $modlogFilterUser = trim((string) ($_GET['modlog_user'] ?? ''));
        try {
            $customRows = $pdo->query('SELECT * FROM {hilfe_bot_custom} ORDER BY name ASC')->fetchAll();
            $faqRows = $pdo->query('SELECT * FROM {hilfe_bot_faq} ORDER BY id ASC')->fetchAll();
            $logRows = $pdo->query('SELECT * FROM {hilfe_bot_log} ORDER BY id DESC LIMIT 50')->fetchAll();
            $muteRows = $pdo->query('SELECT mu.*, m.username, m.display_name FROM {hilfe_bot_mutes} mu JOIN {members} m ON m.id = mu.member_id WHERE mu.muted_until > NOW() ORDER BY mu.muted_until ASC')->fetchAll();
            $chatbanRows = $pdo->query('SELECT b.*, m.username, m.display_name FROM {hilfe_bot_chatbans} b JOIN {members} m ON m.id = b.member_id ORDER BY b.created_at DESC')->fetchAll();
            $modlogSql = 'SELECT * FROM {hilfe_bot_modlog} WHERE 1 = 1';
            $modlogParams = [];
            if ($modlogFilterType !== '') {
                $modlogSql .= ' AND type LIKE :t';
                $modlogParams[':t'] = $modlogFilterType . '%';
            }
            if ($modlogFilterUser !== '') {
                $modlogSql .= ' AND (target_username LIKE :u OR actor LIKE :u)';
                $modlogParams[':u'] = '%' . $modlogFilterUser . '%';
            }
            $modlogSql .= ' ORDER BY id DESC LIMIT 100';
            $stmt = $pdo->prepare($modlogSql);
            $stmt->execute($modlogParams);
            $modlogRows = $stmt->fetchAll();
        } catch (Throwable $ex) {
        }
        $roleLabel = ['member' => 'Mitglied', 'mod' => 'Moderator/Admin', 'admin' => 'Admin'];

        admin_page_start('Plugin: Hilfe-Chatbot', 'plugins', [
            'subtitle' => 'Bot für die Shoutbox (alle Kanäle, auch Chat-Leiste) mit Mitglieder- und Moderations-Befehlen.',
        ]);
        if ($msg !== '') {
            echo '<p class="alert">' . hbEsc($msg) . '</p>';
        }
        if ($err !== '') {
            echo '<p class="alert alert-error">' . hbEsc($err) . '</p>';
        }
        ?>
<div class="card">
  <h2>Status</h2>
  <p>Bot-Konto: <strong><?php echo hbEsc(hbBotDisplayName()); ?></strong>
     (Benutzername <code><?php echo hbEsc($botUser); ?></code>, Mitglied #<?php echo $botId; ?>, kein Login möglich) ·
     Präfix: <code><?php echo hbEsc(hbPrefix()); ?></code> ·
     Slowmode: <?php echo (int) hbSetting('slowmode') > 0 ? (int) hbSetting('slowmode') . ' Sekunden' : 'aus'; ?> ·
     Angepinnt: <?php echo trim(hbSetting('pin_text')) !== '' ? hbEsc(trim(hbSetting('pin_text'))) : 'nichts'; ?> ·
     AutoMod: <?php echo hbSetting('automod_on') === '1' ? 'an' : 'aus'; ?> ·
     Gesperrte Kanäle: <?php echo hbLockedChannels() === [] ? 'keine' : hbEsc(implode(', ', hbLockedChannels())); ?></p>
  <p class="muted small">Der Bot arbeitet in der Shoutbox und ihren Kanälen (auch in der Chat-Leiste). Private und Gruppen-Chats liest er nicht. Antworten erscheinen beim nächsten Chat-Polling (wenige Sekunden) bzw. sofort nach dem Absenden im Shoutbox-Formular. Lange Antworten teilt er in mehrere Nachrichten (Shoutbox-Limit 200 Zeichen).</p>
</div>
<form method="post" action="" class="form-block">
  <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
  <input type="hidden" name="hb_action" value="save">
  <div class="card">
    <h2>Allgemein</h2>
    <label><input type="checkbox" name="bot_on" value="1"<?php echo $check('bot_on'); ?>> Bot eingeschaltet</label>
    <label>Befehls-Präfix <span class="muted small">(Standard !, 1–3 Zeichen)</span>
      <input type="text" name="prefix" maxlength="3" value="<?php echo hbEsc(hbSetting('prefix')); ?>"></label>
    <label>Bot-Name <input type="text" name="bot_name" maxlength="30" value="<?php echo hbEsc(hbSetting('bot_name')); ?>"></label>
    <label>Bot-Emoji <input type="text" name="bot_emoji" maxlength="8" value="<?php echo hbEsc(hbSetting('bot_emoji')); ?>"></label>
    <label>Cooldown pro Mitglied + Befehl (Sekunden) <span class="muted small">(Team ausgenommen)</span>
      <input type="number" name="cooldown" min="0" max="3600" value="<?php echo hbEsc(hbSetting('cooldown')); ?>"></label>
    <label>Globales Limit (Bot-Nachrichten pro Minute)
      <input type="number" name="global_limit" min="1" max="300" value="<?php echo hbEsc(hbSetting('global_limit')); ?>"></label>
    <label><input type="checkbox" name="unknown_hint" value="1"<?php echo $check('unknown_hint'); ?>> Bei unbekanntem Befehl Hinweis auf <?php echo hbEsc(hbPrefix()); ?>hilfe geben</label>
    <label>Regeln-Kurztext <span class="muted small">(für <?php echo hbEsc(hbPrefix()); ?>regeln)</span>
      <textarea name="rules_text" rows="2"><?php echo hbEsc(hbSetting('rules_text')); ?></textarea></label>
    <label>Discord-Link <span class="muted small">(leer = Seiten-Einstellung)</span>
      <input type="text" name="discord_url" value="<?php echo hbEsc(hbSetting('discord_url')); ?>" placeholder="<?php echo hbEsc(hbSocialUrl('discord')); ?>"></label>
    <label>Twitch-Link <span class="muted small">(leer = Seiten-Einstellung)</span>
      <input type="text" name="twitch_url" value="<?php echo hbEsc(hbSetting('twitch_url')); ?>" placeholder="<?php echo hbEsc(hbSocialUrl('twitch')); ?>"></label>
    <label>YouTube-Link <span class="muted small">(leer = Seiten-Einstellung)</span>
      <input type="text" name="youtube_url" value="<?php echo hbEsc(hbSetting('youtube_url')); ?>" placeholder="<?php echo hbEsc(hbSocialUrl('youtube')); ?>"></label>
    <label>Spielserver-Text <span class="muted small">(für <?php echo hbEsc(hbPrefix()); ?>server)</span>
      <textarea name="server_text" rows="2"><?php echo hbEsc(hbSetting('server_text')); ?></textarea></label>
    <label>Spielserver-Status-Link <span class="muted small">(leer = Text bzw. Spielserver-Status-Plugin, falls aktiv)</span>
      <input type="text" name="server_url" value="<?php echo hbEsc(hbSetting('server_url')); ?>"></label>
  </div>
  <div class="card">
    <h2>Willkommen &amp; FAQ-Auto-Antworten</h2>
    <label><input type="checkbox" name="welcome_on" value="1"<?php echo $check('welcome_on'); ?>> Willkommens-Nachricht bei der ersten Shoutbox-Nachricht</label>
    <label>Willkommens-Text <span class="muted small">(Platzhalter {user}, {punkte}, {prefix}, {bot})</span>
      <textarea name="welcome_text" rows="2"><?php echo hbEsc(hbSetting('welcome_text')); ?></textarea></label>
    <label><input type="checkbox" name="faq_on" value="1"<?php echo $check('faq_on'); ?>> FAQ-Auto-Antworten eingeschaltet</label>
    <label>FAQ-Cooldown global (Sekunden, max. 1 Auto-Antwort in dieser Zeit)
      <input type="number" name="faq_cooldown" min="0" max="86400" value="<?php echo hbEsc(hbSetting('faq_cooldown')); ?>"></label>
  </div>
  <div class="card">
    <h2>Witze &amp; Zitate</h2>
    <label>Witze <span class="muted small">(einer pro Zeile, für <?php echo hbEsc(hbPrefix()); ?>witz)</span>
      <textarea name="jokes" rows="6"><?php echo hbEsc(hbSetting('jokes')); ?></textarea></label>
    <label>Zitate <span class="muted small">(eines pro Zeile, für <?php echo hbEsc(hbPrefix()); ?>zitat)</span>
      <textarea name="quotes" rows="5"><?php echo hbEsc(hbSetting('quotes')); ?></textarea></label>
  </div>
  <div class="card">
    <h2>🛡️ AutoMod</h2>
    <p class="muted small">AutoMod prüft jede neue Shoutbox-Nachricht (alle Kanäle). Treffer werden gelöscht (im Mod-Log unten wiederherstellbar), optional mit Verwarnung oder Mute. Aktion je Filter einstellbar.</p>
    <label><input type="checkbox" name="automod_on" value="1"<?php echo $check('automod_on'); ?>> AutoMod eingeschaltet</label>
    <label><input type="checkbox" name="automod_notice" value="1"<?php echo $check('automod_notice'); ?>> Öffentlicher Hinweis im Kanal, wenn AutoMod eine Nachricht entfernt</label>
    <label>Mute-Dauer bei Aktion „löschen + Mute" (Minuten)
      <input type="number" name="automod_mute_minutes" min="1" max="10080" value="<?php echo hbEsc(hbSetting('automod_mute_minutes')); ?>"></label>
    <label><input type="checkbox" name="automod_exempt_mod" value="1"<?php echo $check('automod_exempt_mod'); ?>> Moderatoren von AutoMod ausnehmen</label>
    <label><input type="checkbox" name="automod_exempt_admin" value="1"<?php echo $check('automod_exempt_admin'); ?>> Admins von AutoMod ausnehmen</label>
    <label>Ausgenommene Kanäle <span class="muted small">(kommagetrennt, z. B. team,intern)</span>
      <input type="text" name="automod_exempt_channels" value="<?php echo hbEsc(hbSetting('automod_exempt_channels')); ?>"></label>
    <?php
    $amActionSelect = static function (string $key) use ($check): void {
        $current = hbSetting($key);
        $options = ['delete' => 'Nur löschen', 'delete_warn' => 'Löschen + Verwarnung', 'delete_mute' => 'Löschen + Mute'];
        echo '<select name="' . hbEsc($key) . '">';
        foreach ($options as $value => $label) {
            echo '<option value="' . hbEsc($value) . '"' . ($current === $value ? ' selected' : '') . '>' . hbEsc($label) . '</option>';
        }
        echo '</select>';
    };
    ?>
    <h3>Wortfilter</h3>
    <label><input type="checkbox" name="am_word_on" value="1"<?php echo $check('am_word_on'); ?>> Wortfilter aktiv</label>
    <label>Aktion <?php $amActionSelect('am_word_action'); ?></label>
    <label>Modus
      <select name="am_word_mode">
        <option value="whole"<?php echo hbSetting('am_word_mode') !== 'substring' ? ' selected' : ''; ?>>Ganzes Wort</option>
        <option value="substring"<?php echo hbSetting('am_word_mode') === 'substring' ? ' selected' : ''; ?>>Teilwort (auch in anderen Wörtern)</option>
      </select></label>
    <label>Gesperrte Wörter/Phrasen <span class="muted small">(eines pro Zeile, * = Platzhalter, z. B. spam* oder *casino*; Leetspeak wie 5p4m wird erkannt)</span>
      <textarea name="am_word_blacklist" rows="6" placeholder="beispielwort&#10;*werbung*"><?php echo hbEsc(hbSetting('am_word_blacklist')); ?></textarea></label>
    <label>Whitelist <span class="muted small">(eines pro Zeile — diese Phrasen lösen nie aus)</span>
      <textarea name="am_word_whitelist" rows="3"><?php echo hbEsc(hbSetting('am_word_whitelist')); ?></textarea></label>
    <h3>Link-Filter</h3>
    <label><input type="checkbox" name="am_link_on" value="1"<?php echo $check('am_link_on'); ?>> Link-Filter aktiv <span class="muted small">(Links nur für neue Konten sperren)</span></label>
    <label>Aktion <?php $amActionSelect('am_link_action'); ?></label>
    <label><input type="checkbox" name="am_discord_invite_on" value="1"<?php echo $check('am_discord_invite_on'); ?>> Discord-Einladungslinks (discord.gg/…) immer sperren <span class="muted small">(auch für alte Konten)</span></label>
    <label>Mindest-Kontoalter für Links (Tage, 0 = aus)
      <input type="number" name="am_link_min_age_days" min="0" max="3650" value="<?php echo hbEsc(hbSetting('am_link_min_age_days')); ?>"></label>
    <label>Mindest-Punkte für Links (0 = aus)
      <input type="number" name="am_link_min_points" min="0" value="<?php echo hbEsc(hbSetting('am_link_min_points')); ?>"></label>
    <label>Domain-Whitelist <span class="muted small">(eine pro Zeile, Subdomains zählen mit)</span>
      <textarea name="am_link_whitelist" rows="4"><?php echo hbEsc(hbSetting('am_link_whitelist')); ?></textarea></label>
    <h3>Caps-Filter</h3>
    <label><input type="checkbox" name="am_caps_on" value="1"<?php echo $check('am_caps_on'); ?>> Caps-Filter aktiv</label>
    <label>Aktion <?php $amActionSelect('am_caps_action'); ?></label>
    <label>Max. Großbuchstaben-Anteil (%)
      <input type="number" name="am_caps_percent" min="1" max="100" value="<?php echo hbEsc(hbSetting('am_caps_percent')); ?>"></label>
    <label>Mindestlänge (Buchstaben)
      <input type="number" name="am_caps_min_length" min="1" max="200" value="<?php echo hbEsc(hbSetting('am_caps_min_length')); ?>"></label>
    <h3>Spam-/Flood-Filter</h3>
    <label><input type="checkbox" name="am_spam_on" value="1"<?php echo $check('am_spam_on'); ?>> Spam-Filter aktiv <span class="muted small">(Flood, Wiederholung, Mentions, Emojis)</span></label>
    <label>Aktion <?php $amActionSelect('am_spam_action'); ?></label>
    <label>Max. Nachrichten in … <input type="number" name="am_spam_count" min="1" max="100" value="<?php echo hbEsc(hbSetting('am_spam_count')); ?>"></label>
    <label>… Sekunden <input type="number" name="am_spam_seconds" min="1" max="3600" value="<?php echo hbEsc(hbSetting('am_spam_seconds')); ?>"></label>
    <label>Gleiche Nachricht max. … mal in 2 Minuten <input type="number" name="am_repeat_count" min="2" max="50" value="<?php echo hbEsc(hbSetting('am_repeat_count')); ?>"></label>
    <label>Max. Erwähnungen (@Name) pro Nachricht <input type="number" name="am_mention_max" min="0" max="100" value="<?php echo hbEsc(hbSetting('am_mention_max')); ?>"></label>
    <label>Max. Emojis pro Nachricht <input type="number" name="am_emoji_max" min="0" max="200" value="<?php echo hbEsc(hbSetting('am_emoji_max')); ?>"></label>
    <h3>Zalgo-/Unicode-Spam</h3>
    <label><input type="checkbox" name="am_zalgo_on" value="1"<?php echo $check('am_zalgo_on'); ?>> Zalgo-Filter aktiv</label>
    <label>Aktion <?php $amActionSelect('am_zalgo_action'); ?></label>
    <label>Max. kombinierende Zeichen <input type="number" name="am_zalgo_max" min="0" max="500" value="<?php echo hbEsc(hbSetting('am_zalgo_max')); ?>"></label>
  </div>
  <div class="card">
    <h2>⚖️ Moderation &amp; Eskalation</h2>
    <label>Max. Nachrichten bei <?php echo hbEsc(hbPrefix()); ?>del / <?php echo hbEsc(hbPrefix()); ?>purge
      <input type="number" name="del_max" min="1" max="500" value="<?php echo hbEsc(hbSetting('del_max')); ?>"></label>
    <label>Verwarnungen laufen ab nach (Tagen, 0 = nie)
      <input type="number" name="warn_expire_days" min="0" max="3650" value="<?php echo hbEsc(hbSetting('warn_expire_days')); ?>"></label>
    <label>Auto-Mute ab … aktiven Verwarnungen (0 = aus)
      <input type="number" name="escalation_mute_at" min="0" max="100" value="<?php echo hbEsc(hbSetting('escalation_mute_at')); ?>"></label>
    <label>Auto-Mute-Dauer (Minuten)
      <input type="number" name="escalation_mute_minutes" min="1" max="10080" value="<?php echo hbEsc(hbSetting('escalation_mute_minutes')); ?>"></label>
    <label>Chat-Sperre ab … aktiven Verwarnungen (0 = aus)
      <input type="number" name="escalation_ban_at" min="0" max="100" value="<?php echo hbEsc(hbSetting('escalation_ban_at')); ?>"></label>
    <p class="muted small">Verwarnte Mitglieder bekommen eine Benachrichtigung. Account-/IP-Sperren macht der Bot nie — die bleiben im Admin-Panel.</p>
  </div>
  <div class="card">
    <h2>⏰ Timer-Nachrichten</h2>
    <label><input type="checkbox" name="timer_on" value="1"<?php echo $check('timer_on'); ?>> Timer-Nachrichten eingeschaltet</label>
    <label>Intervall (Minuten) <input type="number" name="timer_interval_min" min="1" max="1440" value="<?php echo hbEsc(hbSetting('timer_interval_min')); ?>"></label>
    <label>Nur posten, wenn Chat aktiv war in den letzten (Minuten) <input type="number" name="timer_active_window_min" min="1" max="1440" value="<?php echo hbEsc(hbSetting('timer_active_window_min')); ?>"></label>
    <label>Kanal <input type="text" name="timer_channel" value="<?php echo hbEsc(hbSetting('timer_channel')); ?>"></label>
    <label>Nachrichten <span class="muted small">(eine pro Zeile, rotierend)</span>
      <textarea name="timer_messages" rows="4" placeholder="Denk an die Regeln: <?php echo hbEsc(hbPrefix()); ?>regeln"><?php echo hbEsc(hbSetting('timer_messages')); ?></textarea></label>
  </div>
  <div class="card">
    <h2>Befehle ein-/ausschalten</h2>
    <?php foreach (hbCommands() as $cmd => [$need, $desc]): ?>
    <label><input type="checkbox" name="cmd_<?php echo hbEsc($cmd); ?>" value="1"<?php echo hbCmdEnabled($cmd) ? ' checked' : ''; ?>>
      <code><?php echo hbEsc(hbPrefix() . $cmd); ?></code> — <?php echo hbEsc($desc); ?>
      <span class="muted small">(<?php echo hbEsc($roleLabel[$need] ?? $need); ?>)</span></label>
    <?php endforeach; ?>
  </div>
  <button class="btn" type="submit">Einstellungen speichern</button>
</form>

<div class="card">
  <h2>Eigene Befehle</h2>
  <p class="muted small">Platzhalter in der Antwort: {user}, {punkte}, {prefix}, {bot}, {args} (Text hinter dem Befehl). Eingebaute Befehle können nicht überschrieben werden.</p>
  <?php foreach ($customRows as $row): ?>
  <form method="post" action="" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
    <input type="hidden" name="hb_action" value="custom_save">
    <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
    <label>Befehl <input type="text" name="name" value="<?php echo hbEsc((string) $row['name']); ?>"></label>
    <label>Antwort <textarea name="answer" rows="2"><?php echo hbEsc((string) $row['answer']); ?></textarea></label>
    <label>Mindest-Rolle
      <select name="role">
        <?php foreach ($roleLabel as $value => $label): ?>
        <option value="<?php echo hbEsc($value); ?>"<?php echo (string) $row['role'] === $value ? ' selected' : ''; ?>><?php echo hbEsc($label); ?></option>
        <?php endforeach; ?>
      </select></label>
    <label><input type="checkbox" name="enabled" value="1"<?php echo (int) $row['enabled'] === 1 ? ' checked' : ''; ?>> Aktiv</label>
    <button class="btn btn-small" type="submit">Speichern</button>
  </form>
  <form method="post" action="" class="inline-form">
    <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
    <input type="hidden" name="hb_action" value="custom_delete">
    <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
    <button class="link-danger" type="submit">Befehl <?php echo hbEsc(hbPrefix() . (string) $row['name']); ?> löschen</button>
  </form>
  <hr>
  <?php endforeach; ?>
  <form method="post" action="" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
    <input type="hidden" name="hb_action" value="custom_save">
    <input type="hidden" name="id" value="0">
    <label>Neuer Befehl <span class="muted small">(ohne Präfix, z. B. ts3)</span> <input type="text" name="name" placeholder="ts3"></label>
    <label>Antwort <textarea name="answer" rows="2" placeholder="Hallo {user}! …"></textarea></label>
    <label>Mindest-Rolle
      <select name="role">
        <?php foreach ($roleLabel as $value => $label): ?>
        <option value="<?php echo hbEsc($value); ?>"><?php echo hbEsc($label); ?></option>
        <?php endforeach; ?>
      </select></label>
    <label><input type="checkbox" name="enabled" value="1" checked> Aktiv</label>
    <button class="btn btn-small" type="submit">Befehl anlegen</button>
  </form>
</div>

<div class="card">
  <h2>FAQ-Auto-Antworten</h2>
  <p class="muted small">Enthält eine Shoutbox-Nachricht (kein Befehl) eines der Stichwörter (kommagetrennt), antwortet der Bot automatisch. Platzhalter wie oben.</p>
  <?php foreach ($faqRows as $row): ?>
  <form method="post" action="" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
    <input type="hidden" name="hb_action" value="faq_save">
    <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
    <label>Stichwörter <input type="text" name="keywords" value="<?php echo hbEsc((string) $row['keywords']); ?>"></label>
    <label>Antwort <textarea name="answer" rows="2"><?php echo hbEsc((string) $row['answer']); ?></textarea></label>
    <label><input type="checkbox" name="enabled" value="1"<?php echo (int) $row['enabled'] === 1 ? ' checked' : ''; ?>> Aktiv</label>
    <button class="btn btn-small" type="submit">Speichern</button>
  </form>
  <form method="post" action="" class="inline-form">
    <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
    <input type="hidden" name="hb_action" value="faq_delete">
    <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
    <button class="link-danger" type="submit">Diese FAQ löschen</button>
  </form>
  <hr>
  <?php endforeach; ?>
  <form method="post" action="" class="form-block">
    <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
    <input type="hidden" name="hb_action" value="faq_save">
    <input type="hidden" name="id" value="0">
    <label>Neue Stichwörter <input type="text" name="keywords" placeholder="teamspeak, ts3"></label>
    <label>Antwort <textarea name="answer" rows="2"></textarea></label>
    <label><input type="checkbox" name="enabled" value="1" checked> Aktiv</label>
    <button class="btn btn-small" type="submit">FAQ anlegen</button>
  </form>
</div>

<div class="card">
  <h2>Aktive Stummschaltungen</h2>
  <?php if ($muteRows === []): ?>
  <p class="muted">Niemand ist stummgeschaltet.</p>
  <?php else: ?>
  <ul>
    <?php foreach ($muteRows as $row): ?>
    <li><strong><?php echo hbEsc((string) $row['display_name']); ?></strong> (<?php echo hbEsc((string) $row['username']); ?>)
      bis <?php echo hbEsc(date('d.m.Y H:i', strtotime((string) $row['muted_until']))); ?> Uhr
      <?php echo trim((string) $row['reason']) !== '' ? '· Grund: ' . hbEsc(trim((string) $row['reason'])) : ''; ?>
      · von <?php echo hbEsc((string) $row['muted_by']); ?>
      <form method="post" action="" class="inline-form">
        <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
        <input type="hidden" name="hb_action" value="unmute">
        <input type="hidden" name="member_id" value="<?php echo (int) $row['member_id']; ?>">
        <button class="btn btn-small btn-ghost" type="submit">Aufheben</button>
      </form>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if (trim(hbSetting('pin_text')) !== ''): ?>
  <form method="post" action="" class="inline-form">
    <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
    <input type="hidden" name="hb_action" value="unpin">
    <button class="btn btn-small btn-ghost" type="submit">Angepinnte Nachricht entfernen</button>
  </form>
  <?php endif; ?>
</div>

<div class="card">
  <h2>🚫 Aktive Chat-Sperren (Bot)</h2>
  <?php if ($chatbanRows === []): ?>
  <p class="muted">Niemand hat eine Bot-Chat-Sperre.</p>
  <?php else: ?>
  <ul>
    <?php foreach ($chatbanRows as $row): ?>
    <li><strong><?php echo hbEsc((string) $row['display_name']); ?></strong> (<?php echo hbEsc((string) $row['username']); ?>)
      seit <?php echo hbEsc(date('d.m.Y H:i', strtotime((string) $row['created_at']))); ?> Uhr
      <?php echo trim((string) $row['reason']) !== '' ? '· Grund: ' . hbEsc(trim((string) $row['reason'])) : ''; ?>
      · von <?php echo hbEsc((string) $row['banned_by']); ?>
      <form method="post" action="" class="inline-form">
        <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
        <input type="hidden" name="hb_action" value="unban">
        <input type="hidden" name="member_id" value="<?php echo (int) $row['member_id']; ?>">
        <button class="btn btn-small btn-ghost" type="submit">Sperre aufheben</button>
      </form>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php $lockedNow = hbLockedChannels(); ?>
  <p>Gesperrte Kanäle (<?php echo hbEsc(hbPrefix()); ?>lock):
    <?php if ($lockedNow === []): ?>keine<?php else: foreach ($lockedNow as $lockedChannel): ?>
    <strong><?php echo hbEsc($lockedChannel); ?></strong>
    <form method="post" action="" class="inline-form">
      <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
      <input type="hidden" name="hb_action" value="unlock">
      <input type="hidden" name="channel" value="<?php echo hbEsc($lockedChannel); ?>">
      <button class="btn btn-small btn-ghost" type="submit">Öffnen</button>
    </form>
    <?php endforeach; endif; ?>
  </p>
</div>

<div class="card">
  <h2>🛡️ Mod-Log (Moderation + AutoMod)</h2>
  <form method="get" action="" class="form-block">
    <input type="hidden" name="plugin" value="hilfe-chatbot">
    <label>Typ-Filter <span class="muted small">(z. B. automod, warn, ban, mute, report — leer = alle)</span>
      <input type="text" name="modlog_type" value="<?php echo hbEsc($modlogFilterType); ?>"></label>
    <label>Benutzer-Filter <span class="muted small">(Ziel oder Akteur)</span>
      <input type="text" name="modlog_user" value="<?php echo hbEsc($modlogFilterUser); ?>"></label>
    <button class="btn btn-small" type="submit">Filtern</button>
    <a class="btn btn-small btn-ghost" href="plugin.php?plugin=hilfe-chatbot">Filter zurücksetzen</a>
  </form>
  <?php if ($modlogRows === []): ?>
  <p class="muted">Keine Einträge.</p>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table>
    <thead><tr><th>Zeit</th><th>Typ</th><th>Akteur</th><th>Ziel</th><th>Kanal</th><th>Details</th><th>Nachricht</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($modlogRows as $row): ?>
      <tr>
        <td><?php echo hbEsc(date('d.m.Y H:i:s', strtotime((string) $row['created_at']))); ?></td>
        <td><code><?php echo hbEsc((string) $row['type']); ?></code></td>
        <td><?php echo hbEsc((string) $row['actor']); ?></td>
        <td><?php echo hbEsc((string) $row['target_username']); ?></td>
        <td><?php echo hbEsc((string) $row['channel']); ?></td>
        <td><?php echo hbEsc((string) $row['details']); ?></td>
        <td><?php echo hbEsc((string) $row['message_excerpt']); ?></td>
        <td>
          <?php if ((int) $row['shoutbox_id'] > 0 && (int) $row['restored'] === 0): ?>
          <form method="post" action="" class="inline-form">
            <input type="hidden" name="csrf_token" value="<?php echo hbEsc($csrf); ?>">
            <input type="hidden" name="hb_action" value="restore">
            <input type="hidden" name="shoutbox_id" value="<?php echo (int) $row['shoutbox_id']; ?>">
            <button class="btn btn-small btn-ghost" type="submit" title="Falsch positiv? Nachricht wiederherstellen">Wiederherstellen</button>
          </form>
          <?php elseif ((int) $row['restored'] === 1): ?>
          <span class="muted small">wiederhergestellt</span>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<div class="card">
  <h2>Befehls-Log (letzte 50)</h2>
  <?php if ($logRows === []): ?>
  <p class="muted">Noch keine Befehle.</p>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table>
    <thead><tr><th>Zeit</th><th>Mitglied</th><th>Befehl</th><th>Kanal</th><th>Ergebnis</th><th>Details</th></tr></thead>
    <tbody>
    <?php foreach ($logRows as $row): ?>
      <tr>
        <td><?php echo hbEsc(date('d.m.Y H:i:s', strtotime((string) $row['created_at']))); ?></td>
        <td><?php echo hbEsc((string) $row['username']); ?></td>
        <td><code><?php echo hbEsc((string) $row['command']); ?></code></td>
        <td><?php echo hbEsc((string) $row['channel']); ?></td>
        <td><?php echo (int) $row['success'] === 1 ? '✅ OK' : '⛔ Abgelehnt'; ?></td>
        <td><?php echo hbEsc((string) $row['details']); ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
        <?php
        admin_page_end();
    }
}

// --- Einstieg -------------------------------------------------------------
// Admin-Kontext: admin/plugin.php bindet diese Datei ein zweites Mal ein
// ($pluginSlug ist dann gesetzt) → Einstellungs-Seite anzeigen.
$hbScript = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$hbIsAdminPluginPage = str_ends_with($hbScript, '/admin/plugin.php')
    && (($GLOBALS['pluginSlug'] ?? '') === hbSlug())
    && function_exists('admin_page_start');
if ($hbIsAdminPluginPage) {
    if (empty($GLOBALS['hb_admin_rendered'])) {
        $GLOBALS['hb_admin_rendered'] = true;
        hbRenderAdminPage();
    }
    return;
}

if (PHP_SAPI !== 'cli' && !str_contains($hbScript, '/install/')) {
    // Neue Nachrichten verarbeiten (auch im Admin-Bereich, damit der Bot
    // antwortet, während nur ein Admin online ist) und Mute/Slowmode vor
    // dem Core-Posting durchsetzen.
    hbEnforcePosting();
    hbProcess();
    // Output-Buffer nur im Frontend (nicht Admin/Installer). AJAX-/JSON-
    // Antworten enthalten kein </html> und bleiben unverändert.
    if (!str_contains($hbScript, '/admin/') && empty($GLOBALS['hb_buffer_started'])) {
        $GLOBALS['hb_buffer_started'] = true;
        ob_start('hbInject');
    }
}
