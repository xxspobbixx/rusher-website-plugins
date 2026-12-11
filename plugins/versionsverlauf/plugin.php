<?php
// Versionsverlauf (v7.3) — sichert vor jedem Speichern den alten Stand
// von Artikeln und News (letzte 10 pro Eintrag, Tabelle content_revisions)
// und erlaubt Wiederherstellung über admin/plugin.php?plugin=versionsverlauf.
declare(strict_types=1);

/** Alten Stand sichern (vor dem Speichern aufrufen). */
function revisionSave(string $kind, int $itemId, string $title, string $content, int $byMemberId = 0): void
{
    if (!isPluginActive('versionsverlauf')) {
        return;
    }
    if (!in_array($kind, ['artikel', 'news'], true)) {
        return;
    }
    try {
        $pdo = getPDO();
        $pdo->prepare('INSERT INTO {content_revisions} (kind, item_id, title, content, created_by) VALUES (:k, :i, :t, :c, :b)')
            ->execute([':k' => $kind, ':i' => $itemId, ':t' => $title, ':c' => $content, ':b' => $byMemberId]);
        // Nur die letzten 10 pro Eintrag behalten.
        $pdo->prepare('DELETE FROM {content_revisions} WHERE kind = :k AND item_id = :i AND id NOT IN (SELECT id FROM (SELECT id FROM {content_revisions} WHERE kind = :k2 AND item_id = :i2 ORDER BY created_at DESC, id DESC LIMIT 10) t)')
            ->execute([':k' => $kind, ':i' => $itemId, ':k2' => $kind, ':i2' => $itemId]);
    } catch (Throwable $ex) {
    }
}

/** Revisionen eines Eintrags (neueste zuerst). */
function revisionList(string $kind, int $itemId): array
{
    try {
        $stmt = getPDO()->prepare('SELECT * FROM {content_revisions} WHERE kind = :k AND item_id = :i ORDER BY created_at DESC, id DESC');
        $stmt->execute([':k' => $kind, ':i' => $itemId]);
        return $stmt->fetchAll();
    } catch (Throwable $ex) {
        return [];
    }
}

/** Einen alten Stand wiederherstellen (gibt true zurück). */
function revisionRestore(int $revisionId): bool
{
    try {
        $pdo = getPDO();
        $stmt = $pdo->prepare('SELECT * FROM {content_revisions} WHERE id = :id');
        $stmt->execute([':id' => $revisionId]);
        $rev = $stmt->fetch();
        if ($rev === false) {
            return false;
        }
        // Aktuellen Stand vorher sichern, damit das Zurückholen reversibel ist.
        if ($rev['kind'] === 'artikel') {
            $cur = $pdo->prepare('SELECT title, content FROM {articles} WHERE id = :i');
            $cur->execute([':i' => (int) $rev['item_id']]);
            $row = $cur->fetch();
            if ($row !== false) {
                revisionSave('artikel', (int) $rev['item_id'], (string) $row['title'], (string) $row['content']);
            }
            $pdo->prepare('UPDATE {articles} SET title = :t, content = :c WHERE id = :i')
                ->execute([':t' => (string) $rev['title'], ':c' => (string) $rev['content'], ':i' => (int) $rev['item_id']]);
        } else {
            $cur = $pdo->prepare('SELECT title, content FROM {news_posts} WHERE id = :i');
            $cur->execute([':i' => (int) $rev['item_id']]);
            $row = $cur->fetch();
            if ($row !== false) {
                revisionSave('news', (int) $rev['item_id'], (string) $row['title'], (string) $row['content']);
            }
            $pdo->prepare('UPDATE {news_posts} SET title = :t, content = :c WHERE id = :i')
                ->execute([':t' => (string) $rev['title'], ':c' => (string) $rev['content'], ':i' => (int) $rev['item_id']]);
        }
        return true;
    } catch (Throwable $ex) {
        return false;
    }
}
