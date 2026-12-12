<?php
// Wer ist online (Plugin, v1.0.0) — Online-Liste + Startseiten-Widget.
// Detailseite: index.php?wer-ist-online=1 (nur eingeloggte Mitglieder
// bzw. Panel-Admin, Gäste werden serverseitig zum Login umgeleitet).
// Einstellungen: Admin → Plugin Manager → „Wer ist online".
//
// Datenschutz: Gespeichert wird nur ein Hash der Sitzung bzw. der
// Mitglieds-ID, der grobe Bereich (Startseite/Forum/Wall/…) und Zeiten —
// keine IP-Adressen, keine genauen URLs, kein Admin-Bereich. Versteckte
// Mitglieder (Unsichtbar-Schalter hier oder „Unsichtbar sein" im Profil)
// zählen in der Gesamtzahl mit, werden aber nicht namentlich gezeigt.
// Gäste bekommen im Widget nur die Anzahl, keine Namen/Avatare im HTML.
//
// Technik: Output-Buffer wie beim Ankündigungs-Plugin; die Detailseite
// ersetzt im Buffer den Inhalt zwischen Header und Footer, damit keine
// Kern-Dateien nötig sind. admin/plugin.php bindet diese Datei ein
// zweites Mal ein — alle Funktionen sind gegen Doppel-Definition
// abgesichert.
declare(strict_types=1);

if (!function_exists('wioSlug')) {
    function wioSlug(): string
    {
        return 'wer-ist-online';
    }
}

if (!function_exists('wioDefaults')) {
    function wioDefaults(): array
    {
        return [
            'widget_on' => '1',
            'idle_minutes' => '15',
            'widget_guests' => '1',
        ];
    }
}

if (!function_exists('wioSetting')) {
    function wioSetting(string $key): string
    {
        $defaults = wioDefaults();
        $default = $defaults[$key] ?? '';
        if (function_exists('pluginSetting')) {
            return pluginSetting(wioSlug(), $key, $default);
        }
        if (function_exists('setting')) {
            return setting('plugin_' . wioSlug() . '_' . $key, $default);
        }
        return $default;
    }
}

if (!function_exists('wioSetSetting')) {
    function wioSetSetting(string $key, string $value): void
    {
        if (function_exists('pluginSetSetting')) {
            pluginSetSetting(wioSlug(), $key, $value);
        } elseif (function_exists('setSetting')) {
            setSetting('plugin_' . wioSlug() . '_' . $key, $value);
        }
    }
}

if (!function_exists('wioEsc')) {
    function wioEsc(string $value): string
    {
        return function_exists('e')
            ? e($value)
            : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('wioIdleMinutes')) {
    function wioIdleMinutes(): int
    {
        return max(1, min(120, (int) wioSetting('idle_minutes')));
    }
}

if (!function_exists('wioEnsureTables')) {
    /** Eigene Tabellen idempotent anlegen (Präfix-sicher über {…}). */
    function wioEnsureTables(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $pdo = getPDO();
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS {plugin_wio_presence} ('
                . 'visitor_key VARCHAR(64) NOT NULL PRIMARY KEY, '
                . 'member_id INT UNSIGNED NULL DEFAULT NULL, '
                . 'area VARCHAR(40) NOT NULL DEFAULT \'\', '
                . 'first_seen DATETIME NOT NULL, '
                . 'last_seen DATETIME NOT NULL, '
                . 'INDEX idx_wio_last (last_seen), '
                . 'INDEX idx_wio_member (member_id)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS {plugin_wio_hidden} ('
                . 'member_id INT UNSIGNED NOT NULL PRIMARY KEY, '
                . 'created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        } catch (Throwable $ex) {
            // Tabelle darf die Seite nie brechen.
        }
    }
}

if (!function_exists('wioCurrentMember')) {
    /**
     * Eingeloggtes Mitglied (oder null). Bewusst eigene Prüfung über
     * Session + DB, weil dieses Plugin schon beim Laden von
     * includes/functions.php läuft — currentMember() aus
     * member_auth.php ist dann noch nicht definiert.
     */
    function wioCurrentMember(): ?array
    {
        $memberId = (int) ($_SESSION['member_id'] ?? 0);
        if ($memberId <= 0) {
            return null;
        }
        try {
            // Widerrufene Sitzung („Alle anderen abmelden") = ausgeloggt,
            // wie in currentMember()/sessionRecordStillValid().
            $recordId = (int) ($_SESSION['session_record_member'] ?? 0);
            if ($recordId > 0) {
                $stmt = getPDO()->prepare('SELECT COUNT(*) FROM {user_sessions} WHERE id = :id AND user_type = \'member\'');
                $stmt->execute([':id' => $recordId]);
                if ((int) $stmt->fetchColumn() === 0) {
                    return null;
                }
            }
            $stmt = getPDO()->prepare(
                'SELECT id, username, display_name, avatar_url, invisible_mode, last_activity '
                . 'FROM {members} WHERE id = :id AND status = \'active\' LIMIT 1'
            );
            $stmt->execute([':id' => $memberId]);
            $row = $stmt->fetch();
            return $row === false ? null : $row;
        } catch (Throwable $ex) {
            return null;
        }
    }
}

if (!function_exists('wioIsPanelAdmin')) {
    function wioIsPanelAdmin(): bool
    {
        return !empty($_SESSION['admin_id']);
    }
}

if (!function_exists('wioAreaForScript')) {
    /** Grober Bereich aus dem Dateinamen — nie die genaue URL. */
    function wioAreaForScript(string $script): string
    {
        $file = basename($script);
        return match (true) {
            $file === 'index.php' || $file === '' => 'Startseite',
            str_starts_with($file, 'forum') => 'Forum',
            in_array($file, ['wall.php', 'shoutbox.php', 'gaestebuch.php', 'stories.php'], true) => 'Wall',
            str_starts_with($file, 'nachrichten') || str_starts_with($file, 'chat') => 'Chat',
            in_array($file, ['profil.php', 'profil-bearbeiten.php', 'mein-profil.php', 'mitglieder.php', 'freunde.php', 'notifications.php'], true) => 'Profil',
            in_array($file, ['games.php', 'quiz.php', 'rad.php', 'pets.php', 'shop.php', 'badges.php', 'punkte.php', 'umfragen.php', 'wettbewerbe.php'], true) => 'Spiele',
            str_starts_with($file, 'squad') => 'Squads',
            str_starts_with($file, 'events') || $file === 'event-ics.php' => 'Events',
            in_array($file, ['login.php', 'registrieren.php', 'login-2fa.php'], true) => 'Anmeldung',
            default => 'Community',
        };
    }
}

if (!function_exists('wioTrack')) {
    /** Anwesenheit des aktuellen Besuchers festhalten (1 Upsert). */
    function wioTrack(string $area): void
    {
        try {
            wioEnsureTables();
            $member = wioCurrentMember();
            $pdo = getPDO();
            if ($member !== null) {
                $key = hash('sha256', 'member:' . (int) $member['id']);
                $memberId = (int) $member['id'];
                // Gast-Zeile derselben Sitzung entfernen, sonst zählt
                // der eingeloggte Besucher zusätzlich als Gast.
                $sid = session_id();
                if (is_string($sid) && $sid !== '') {
                    $pdo->prepare('DELETE FROM {plugin_wio_presence} WHERE visitor_key = :k AND member_id IS NULL')
                        ->execute([':k' => hash('sha256', 'guest:' . $sid)]);
                }
            } else {
                $sid = session_id();
                if (!is_string($sid) || $sid === '') {
                    return;
                }
                $key = hash('sha256', 'guest:' . $sid);
                $memberId = null;
            }
            $idle = wioIdleMinutes();
            $stmt = $pdo->prepare(
                'INSERT INTO {plugin_wio_presence} (visitor_key, member_id, area, first_seen, last_seen) '
                . 'VALUES (?, ?, ?, NOW(), NOW()) '
                . 'ON DUPLICATE KEY UPDATE member_id = VALUES(member_id), area = VALUES(area), '
                . 'first_seen = IF(last_seen < DATE_SUB(NOW(), INTERVAL ' . $idle . ' MINUTE), NOW(), first_seen), '
                . 'last_seen = NOW()'
            );
            $stmt->execute([$key, $memberId, $area]);
            // Gelegentlich alte Zeilen aufräumen (gedrosselt per Zufall).
            if (random_int(1, 50) === 1) {
                $pdo->exec('DELETE FROM {plugin_wio_presence} WHERE last_seen < DATE_SUB(NOW(), INTERVAL 1 DAY)');
            }
        } catch (Throwable $ex) {
            // Anwesenheit darf die Seite nie brechen.
        }
    }
}

if (!function_exists('wioOnlineData')) {
    /**
     * ['visible' => [...], 'total_members' => int, 'hidden' => int,
     *  'guests' => int] — versteckte Mitglieder nur gezählt.
     */
    function wioOnlineData(): array
    {
        $out = ['visible' => [], 'total_members' => 0, 'hidden' => 0, 'guests' => 0];
        try {
            wioEnsureTables();
            $idle = wioIdleMinutes();
            $pdo = getPDO();
            $stmt = $pdo->prepare(
                'SELECT m.id, m.username, m.display_name, m.avatar_url, m.invisible_mode, '
                . 'p.area, p.first_seen, p.last_seen, '
                . '(h.member_id IS NOT NULL) AS plugin_hidden '
                . 'FROM {plugin_wio_presence} p '
                . 'JOIN {members} m ON m.id = p.member_id '
                . 'LEFT JOIN {plugin_wio_hidden} h ON h.member_id = m.id '
                . 'WHERE m.status = \'active\' '
                . 'AND p.last_seen >= DATE_SUB(NOW(), INTERVAL ' . $idle . ' MINUTE) '
                . 'ORDER BY m.display_name ASC'
            );
            $stmt->execute();
            foreach ($stmt->fetchAll() as $row) {
                $out['total_members']++;
                if ((int) $row['invisible_mode'] === 1 || (int) $row['plugin_hidden'] === 1) {
                    $out['hidden']++;
                    continue;
                }
                $out['visible'][] = $row;
            }
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM {plugin_wio_presence} '
                . 'WHERE member_id IS NULL AND last_seen >= DATE_SUB(NOW(), INTERVAL ' . $idle . ' MINUTE)'
            );
            $stmt->execute();
            $out['guests'] = (int) $stmt->fetchColumn();
        } catch (Throwable $ex) {
        }
        return $out;
    }
}

if (!function_exists('wioIsHidden')) {
    function wioIsHidden(int $memberId): bool
    {
        try {
            wioEnsureTables();
            $stmt = getPDO()->prepare('SELECT COUNT(*) FROM {plugin_wio_hidden} WHERE member_id = :id');
            $stmt->execute([':id' => $memberId]);
            return (int) $stmt->fetchColumn() > 0;
        } catch (Throwable $ex) {
            return false;
        }
    }
}

if (!function_exists('wioAvatarHtml')) {
    function wioAvatarHtml(array $member, int $size = 40): string
    {
        $name = (string) ($member['display_name'] ?? $member['username'] ?? '');
        $url = trim((string) ($member['avatar_url'] ?? ''));
        $valid = $url !== ''
            && (preg_match('#^https?://#i', $url) === 1
                || (str_starts_with($url, 'uploads/') && !str_contains($url, '..')));
        if ($valid) {
            return '<img class="wio-avatar" src="' . wioEsc($url) . '" alt="Avatar von '
                . wioEsc($name) . '" width="' . $size . '" height="' . $size . '" loading="lazy">';
        }
        $initials = '?';
        if (function_exists('memberInitials')) {
            $initials = memberInitials($member);
        } elseif ($name !== '') {
            $initials = mb_strtoupper(mb_substr($name, 0, 2, 'UTF-8'), 'UTF-8');
        }
        return '<span class="wio-avatar wio-avatar-initials" aria-hidden="true" style="width:'
            . $size . 'px;height:' . $size . 'px">' . wioEsc($initials) . '</span>';
    }
}

if (!function_exists('wioCss')) {
    function wioCss(): string
    {
        return <<<'CSS'
<style>
.wio-widget,.wio-page{box-sizing:border-box;max-width:1100px;margin:16px auto;width:calc(100% - 32px)}
.wio-card{background:var(--card,#fff);color:var(--text,inherit);border:1px solid var(--line,rgba(100,116,139,.35));border-radius:16px;padding:18px 20px;box-shadow:0 4px 24px rgba(15,23,42,.06)}
.wio-card h2{margin:0 0 8px;font-size:19px}
.wio-summary{margin:0;color:var(--muted,inherit)}
.wio-avatars{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0 4px;padding:0;list-style:none}
.wio-avatars li{display:flex;align-items:center;gap:6px}
.wio-avatar{border-radius:50%;object-fit:cover;flex:0 0 auto}
.wio-avatar-initials{display:inline-flex;align-items:center;justify-content:center;background:var(--accent,#2563EB);color:#fff;font-weight:700;font-size:13px}
.wio-dot{display:inline-block;width:9px;height:9px;border-radius:50%;background:#22C55E;margin-right:6px;vertical-align:1px}
.wio-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px;margin:16px 0;padding:0;list-style:none}
.wio-person{display:flex;gap:12px;align-items:flex-start;background:var(--card,#fff);border:1px solid var(--line,rgba(100,116,139,.35));border-radius:14px;padding:14px;box-sizing:border-box;min-width:0}
.wio-person-main{min-width:0}
.wio-person-name{font-weight:700;overflow-wrap:anywhere}
.wio-person-meta{color:var(--muted,inherit);font-size:13px;line-height:1.5;overflow-wrap:anywhere}
.wio-toggle{margin:16px 0}
.wio-toggle label{display:flex;gap:8px;align-items:flex-start;cursor:pointer}
@media (max-width:480px){.wio-widget,.wio-page{width:calc(100% - 20px)}.wio-card{padding:14px}.wio-list{grid-template-columns:1fr}}
</style>
CSS;
    }
}

if (!function_exists('wioSummaryText')) {
    function wioSummaryText(array $data): string
    {
        $members = (int) $data['total_members'];
        $guests = (int) $data['guests'];
        $text = $members . ' ' . ($members === 1 ? 'Mitglied' : 'Mitglieder') . ' online';
        $text .= ' · ' . $guests . ' ' . ($guests === 1 ? 'Gast' : 'Gäste');
        return $text;
    }
}

if (!function_exists('wioWidgetHtml')) {
    /** Startseiten-Widget. Gäste: nur Anzahl (keine Namen/Avatare). */
    function wioWidgetHtml(): string
    {
        if (wioSetting('widget_on') !== '1') {
            return '';
        }
        $member = wioCurrentMember();
        $loggedIn = $member !== null || wioIsPanelAdmin();
        if (!$loggedIn && wioSetting('widget_guests') !== '1') {
            return '';
        }
        $data = wioOnlineData();
        $html = wioCss()
            . '<section class="wio-widget" aria-label="Wer ist online"><div class="wio-card">'
            . '<h2><span class="wio-dot" aria-hidden="true"></span>Wer ist online</h2>'
            . '<p class="wio-summary">' . wioEsc(wioSummaryText($data))
            . ' <span class="muted small">(letzte ' . wioIdleMinutes() . ' Minuten)</span></p>';
        if ($loggedIn) {
            if ($data['visible'] !== []) {
                $html .= '<ul class="wio-avatars">';
                foreach (array_slice($data['visible'], 0, 12) as $row) {
                    $html .= '<li>' . wioAvatarHtml($row, 32)
                        . '<a href="profil.php?user=' . wioEsc(urlencode((string) $row['username'])) . '">'
                        . wioEsc((string) $row['display_name']) . '</a></li>';
                }
                $html .= '</ul>';
            }
            if ((int) $data['hidden'] > 0) {
                $html .= '<p class="wio-summary small">+ ' . (int) $data['hidden']
                    . ' versteckt' . ((int) $data['hidden'] === 1 ? 'es Mitglied' : 'e Mitglieder') . '</p>';
            }
            $html .= '<p style="margin:10px 0 0"><a href="index.php?wer-ist-online=1">Alle ansehen →</a></p>';
        } else {
            $html .= '<p style="margin:10px 0 0"><a href="login.php">Einloggen</a>, um zu sehen, wer da ist.</p>';
        }
        $html .= '</div></section>';
        return $html;
    }
}

if (!function_exists('wioDetailHtml')) {
    /** Detailseite — wird nur für Mitglieder/Panel-Admin aufgerufen. */
    function wioDetailHtml(?array $member): string
    {
        $data = wioOnlineData();
        $html = wioCss()
            . '<section class="wio-page" aria-label="Wer ist online"><div class="wio-card">'
            . '<h2><span class="wio-dot" aria-hidden="true"></span>Wer ist online</h2>'
            . '<p class="wio-summary">' . wioEsc(wioSummaryText($data))
            . ' <span class="muted small">(aktiv in den letzten ' . wioIdleMinutes() . ' Minuten)</span></p>';
        if ((int) $data['hidden'] > 0) {
            $html .= '<p class="wio-summary small">' . (int) $data['hidden'] . ' davon '
                . ((int) $data['hidden'] === 1 ? 'ist' : 'sind') . ' versteckt und '
                . ((int) $data['hidden'] === 1 ? 'wird' : 'werden') . ' nicht namentlich gezeigt.</p>';
        }
        if (($_GET['gespeichert'] ?? '') === '1') {
            $html .= '<p class="alert" style="margin-top:12px">Einstellung gespeichert.</p>';
        }
        if ($member !== null) {
            $hidden = wioIsHidden((int) $member['id']) || (int) ($member['invisible_mode'] ?? 0) === 1;
            $csrf = function_exists('csrf_token') ? csrf_token() : '';
            $html .= '<form class="wio-toggle" method="post" action="index.php?wer-ist-online=1">'
                . '<input type="hidden" name="csrf_token" value="' . wioEsc($csrf) . '">'
                . '<input type="hidden" name="wio_aktion" value="umschalten">'
                . '<label><input type="checkbox" name="wio_versteckt" value="1"'
                . ($hidden ? ' checked' : '')
                . ' onchange="this.form.submit()"> <span><strong>Mich nicht als online anzeigen</strong><br>'
                . '<span class="muted small">Du zählst dann in der Gesamtzahl mit, erscheinst aber nicht '
                . 'namentlich in der Liste oder im Widget.</span></span></label>'
                . '<noscript><button class="btn btn-small" type="submit">Speichern</button></noscript></form>';
        }
        $html .= '</div>';
        if ($data['visible'] === []) {
            $html .= '<div class="wio-card" style="margin-top:12px"><p class="wio-summary">'
                . 'Gerade ist kein Mitglied sichtbar online.</p></div>';
        } else {
            $html .= '<ul class="wio-list">';
            foreach ($data['visible'] as $row) {
                $since = strtotime((string) $row['first_seen']);
                $last = strtotime((string) $row['last_seen']);
                $minutes = $last === false ? 0 : max(0, (int) floor((time() - $last) / 60));
                $lastText = $minutes <= 0 ? 'gerade eben aktiv' : 'zuletzt aktiv vor ' . $minutes . ' Min.';
                $sinceText = $since === false ? '' : 'online seit ' . date('H:i', $since) . ' Uhr';
                $html .= '<li class="wio-person">' . wioAvatarHtml($row, 44)
                    . '<div class="wio-person-main">'
                    . '<div class="wio-person-name"><span class="wio-dot" aria-hidden="true"></span>'
                    . '<a href="profil.php?user=' . wioEsc(urlencode((string) $row['username'])) . '">'
                    . wioEsc((string) $row['display_name']) . '</a></div>'
                    . '<div class="wio-person-meta">@' . wioEsc((string) $row['username'])
                    . ' · ' . wioEsc((string) $row['area']) . '<br>'
                    . wioEsc($sinceText) . ($sinceText !== '' ? ' · ' : '') . wioEsc($lastText)
                    . '</div></div></li>';
            }
            $html .= '</ul>';
        }
        $html .= '<p class="wio-summary">' . (int) $data['guests'] . ' '
            . ((int) $data['guests'] === 1 ? 'Gast ist' : 'Gäste sind')
            . ' gerade auf der Seite (ohne Namen).</p></section>';
        return $html;
    }
}

if (!function_exists('wioInject')) {
    /** Output-Buffer: Anwesenheit tracken, Widget/Detailseite einbauen. */
    function wioInject(string $html): string
    {
        try {
            if (!str_contains($html, '</html>') || !str_contains($html, '<body')) {
                return $html; // AJAX/JSON unverändert durchlassen.
            }
            $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
            $isDetail = isset($_GET['wer-ist-online']);
            wioTrack($isDetail ? 'Community' : wioAreaForScript($script));

            if ($isDetail) {
                $member = wioCurrentMember();
                if ($member === null && !wioIsPanelAdmin()) {
                    return $html; // Gäste wurden schon vorher umgeleitet.
                }
                $headerEnd = strpos($html, '</header>');
                $footerStart = strpos($html, '<footer');
                if ($headerEnd === false || $footerStart === false || $footerStart <= $headerEnd) {
                    return $html;
                }
                $head = substr($html, 0, $headerEnd + strlen('</header>'));
                $head = preg_replace('/<title>.*?<\/title>/s', '<title>Wer ist online</title>', $head, 1) ?? $head;
                return $head . '<main>' . wioDetailHtml($member) . '</main>' . substr($html, $footerStart);
            }

            if (basename($script) === 'index.php') {
                $widget = wioWidgetHtml();
                if ($widget !== '') {
                    $pos = strrpos($html, '</main>');
                    if ($pos !== false) {
                        return substr($html, 0, $pos) . $widget . substr($html, $pos);
                    }
                }
            }
            return $html;
        } catch (Throwable $ex) {
            return $html;
        }
    }
}

if (!function_exists('wioRenderAdminPage')) {
    /** Einstellungs-Seite (Admin → Plugin Manager → Einstellungen). */
    function wioRenderAdminPage(): void
    {
        $msg = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['wio_einstellungen'] ?? '') === '1') {
            if (function_exists('csrf_check')) {
                csrf_check();
            }
            wioSetSetting('widget_on', isset($_POST['widget_on']) ? '1' : '0');
            wioSetSetting('idle_minutes', (string) max(1, min(120, (int) ($_POST['idle_minutes'] ?? 15))));
            wioSetSetting('widget_guests', isset($_POST['widget_guests']) ? '1' : '0');
            if (function_exists('auditLog')) {
                auditLog('plugin_einstellungen', 'Plugin „Wer ist online": Einstellungen gespeichert.');
            }
            $msg = 'Einstellungen gespeichert.';
        }
        wioEnsureTables();
        $data = wioOnlineData();
        $check = static fn(string $key): string => wioSetting($key) === '1' ? ' checked' : '';
        $csrf = function_exists('csrf_token') ? csrf_token() : '';

        admin_page_start('Plugin: Wer ist online', 'plugins', [
            'subtitle' => 'Online-Liste für Mitglieder und Widget auf der Startseite. Gäste sehen nur die Anzahl.',
        ]);
        if ($msg !== '') {
            echo '<p class="alert">' . wioEsc($msg) . '</p>';
        }
        ?>
<div class="card">
  <h2>Gerade online</h2>
  <p><strong><?php echo wioEsc(wioSummaryText($data)); ?></strong>
     <span class="muted small">(aktiv in den letzten <?php echo wioIdleMinutes(); ?> Minuten,
     <?php echo (int) $data['hidden']; ?> versteckt)</span></p>
  <p class="muted small">Detailseite für Mitglieder: <code>index.php?wer-ist-online=1</code>.
     Versteckte Mitglieder zählen mit, werden aber nicht namentlich gezeigt.
     Es werden keine IP-Adressen und keine genauen URLs gespeichert — nur ein
     Sitzungs-Hash, der grobe Bereich und Zeiten.</p>
</div>
<form method="post" action="" class="form-block">
  <input type="hidden" name="csrf_token" value="<?php echo wioEsc($csrf); ?>">
  <input type="hidden" name="wio_einstellungen" value="1">
  <div class="card">
    <h2>Einstellungen</h2>
    <label><input type="checkbox" name="widget_on" value="1"<?php echo $check('widget_on'); ?>>
      Widget auf der Startseite anzeigen</label>
    <label>Als „online" gilt, wer aktiv war in den letzten (Minuten)
      <input type="number" name="idle_minutes" min="1" max="120" value="<?php echo wioEsc(wioSetting('idle_minutes')); ?>"></label>
    <label><input type="checkbox" name="widget_guests" value="1"<?php echo $check('widget_guests'); ?>>
      Widget auch für Gäste anzeigen <span class="muted small">(Gäste sehen immer nur die Anzahl, nie Namen oder Avatare)</span></label>
  </div>
  <button class="btn" type="submit">Einstellungen speichern</button>
</form>
<p><a class="btn btn-ghost" href="plugins.php">← Zurück zum Plugin Manager</a></p>
        <?php
        admin_page_end();
    }
}

// --- Einstieg -------------------------------------------------------------
$wioScript = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$wioIsAdminPluginPage = str_ends_with($wioScript, '/admin/plugin.php')
    && (($GLOBALS['pluginSlug'] ?? '') === wioSlug())
    && function_exists('admin_page_start');
if ($wioIsAdminPluginPage) {
    if (empty($GLOBALS['wio_admin_rendered'])) {
        $GLOBALS['wio_admin_rendered'] = true;
        wioRenderAdminPage();
    }
    return;
}

if (PHP_SAPI !== 'cli'
    && !str_contains($wioScript, '/admin/')
    && !str_contains($wioScript, '/install/')) {
    // Detailseite: Gäste serverseitig zum Login, Mitglieder dürfen rein.
    if (isset($_GET['wer-ist-online'])) {
        $wioMember = wioCurrentMember();
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['wio_aktion'] ?? '') === 'umschalten') {
            if ($wioMember === null) {
                header('Location: login.php');
                exit;
            }
            if (function_exists('csrf_check')) {
                csrf_check();
            }
            try {
                wioEnsureTables();
                if (isset($_POST['wio_versteckt'])) {
                    getPDO()->prepare('INSERT IGNORE INTO {plugin_wio_hidden} (member_id) VALUES (:id)')
                        ->execute([':id' => (int) $wioMember['id']]);
                } else {
                    getPDO()->prepare('DELETE FROM {plugin_wio_hidden} WHERE member_id = :id')
                        ->execute([':id' => (int) $wioMember['id']]);
                }
            } catch (Throwable $ex) {
            }
            header('Location: index.php?wer-ist-online=1&gespeichert=1');
            exit;
        }
        if ($wioMember === null && !wioIsPanelAdmin()) {
            header('Location: login.php?next=' . urlencode('index.php?wer-ist-online=1'));
            exit;
        }
    }
    if (empty($GLOBALS['wio_buffer_started'])) {
        $GLOBALS['wio_buffer_started'] = true;
        ob_start('wioInject');
    }
}
