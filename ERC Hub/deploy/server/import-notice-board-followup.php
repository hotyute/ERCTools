#!/usr/bin/env php
<?php

declare(strict_types=1);

if ($argc !== 2 || !is_file($argv[1]) || is_link($argv[1])) {
    fwrite(STDERR, "Usage: import-notice-board-followup.php SERVER_CONFIG_JSON\n");
    exit(64);
}

$root = dirname(__DIR__, 2);
require $root . '/src/NoticeBoardRepository.php';
require $root . '/src/NotificationRepository.php';

$raw = file_get_contents($argv[1]);
if ($raw === false) {
    throw new RuntimeException('Could not read the database server configuration.');
}
$raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
$config = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
$parts = [];
foreach (explode(';', (string) ($config['databaseConnectionString'] ?? '')) as $part) {
    if (str_contains($part, '=')) {
        [$key, $value] = array_map('trim', explode('=', $part, 2));
        $parts[strtoupper($key)] = $value;
    }
}
if (empty($parts['SERVER']) || empty($parts['DATABASE']) || empty($parts['UID'])) {
    throw new RuntimeException('The database connection string is incomplete.');
}
$pdo = new PDO(
    sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $parts['SERVER'], $parts['PORT'] ?? '3306', $parts['DATABASE']
    ),
    $parts['UID'],
    $parts['PWD'] ?? '',
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00'",
    ]
);

$notices = new ERCHub\NoticeBoardRepository(
    $pdo,
    new ERCHub\NotificationRepository($pdo)
);
$notices->importLegacySource();

$marker = $pdo->query(
    "SELECT setting_value FROM hub_portal_settings
     WHERE setting_key = 'notice_board_2026_followup_20260927_v1' LIMIT 1"
)->fetchColumn();
if (!is_string($marker) || !str_starts_with($marker, 'complete:')) {
    throw new RuntimeException('The Notice Board follow-up import did not complete.');
}
fwrite(STDOUT, "Notice Board follow-up import: {$marker}\n");

$sourcePath = $root . '/database/imports/notice-board-2026-followup-20260927.json';
$followup = json_decode((string) file_get_contents($sourcePath), true, 512, JSON_THROW_ON_ERROR);
$correctionsByKey = [];
foreach ($followup['corrections'] as $correction) {
    $correctionsByKey[$correction['legacy_source_key']] = $correction;
}

// Two posts were re-saved in the rich-text editor after the original import.
// Their only plain-text change was an extra newline. Reconcile just these
// reviewed posts, and only when the live HTML has no styling to preserve.
$whitespaceRepairKey = 'notice_board_2026_followup_whitespace_repair_v1';
$pdo->beginTransaction();
try {
    $pdo->prepare(
        "INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value)
         VALUES (?, 'running')"
    )->execute([$whitespaceRepairKey]);
    $repairMarker = $pdo->prepare(
        'SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE'
    );
    $repairMarker->execute([$whitespaceRepairKey]);
    if (!str_starts_with((string) $repairMarker->fetchColumn(), 'complete:')) {
        $findRepairPost = $pdo->prepare(
            'SELECT id, title, body, body_html FROM hub_notice_posts
             WHERE legacy_source_key = ? LIMIT 1 FOR UPDATE'
        );
        $findRepairAuthor = $pdo->prepare(
            'SELECT id, linked_user_id FROM hub_notice_import_authors
             WHERE source_key = ? LIMIT 1'
        );
        $applyRepair = $pdo->prepare(
            'UPDATE hub_notice_posts
             SET title = ?, body = ?, body_html = NULL, author_user_id = ?,
                 legacy_author_id = ?, updated_at = updated_at
             WHERE id = ?'
        );
        $repaired = 0;
        $notRequired = 0;
        $skipped = 0;
        foreach ([
            'notice-board-2026:sep2026:79',
            'notice-board-2026:sep2026:95',
        ] as $sourceKey) {
            $correction = $correctionsByKey[$sourceKey] ?? null;
            if (!is_array($correction)) {
                throw new RuntimeException('A reviewed Notice Board correction is missing.');
            }
            $findRepairPost->execute([$sourceKey]);
            $post = $findRepairPost->fetch();
            if (!$post) {
                throw new RuntimeException('A reviewed Notice Board post is missing.');
            }
            if ((string) $post['body'] === (string) $correction['body']) {
                $notRequired++;
                continue;
            }
            $normalise = static fn (string $value): string => trim(
                (string) preg_replace('/\s+/u', ' ', $value)
            );
            $html = (string) ($post['body_html'] ?? '');
            $plainHtmlOnly = $html === ''
                || preg_match('/^(?:<p>|<\/p>|<br\s*\/?>|[^<])*$/s', $html) === 1;
            if ($normalise((string) $post['body']) !== $normalise((string) $correction['original_body'])
                || !$plainHtmlOnly) {
                $skipped++;
                continue;
            }
            $findRepairAuthor->execute([$correction['author_source_key']]);
            $author = $findRepairAuthor->fetch();
            if (!$author) {
                throw new RuntimeException('A reviewed Notice Board author is missing.');
            }
            $title = (string) $post['title'] === (string) $correction['original_title']
                ? (string) $correction['title'] : (string) $post['title'];
            $applyRepair->execute([
                $title,
                $correction['body'],
                $author['linked_user_id'],
                $author['id'],
                $post['id'],
            ]);
            $repaired++;
        }
        $pdo->prepare(
            'UPDATE hub_portal_settings SET setting_value = ? WHERE setting_key = ?'
        )->execute(["complete:{$repaired}:{$notRequired}:{$skipped}", $whitespaceRepairKey]);
    }
    $pdo->commit();
} catch (Throwable $throwable) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $throwable;
}

$repairMarker->execute([$whitespaceRepairKey]);
fwrite(STDOUT, 'Whitespace-only follow-up repair: ' . $repairMarker->fetchColumn() . "\n");

$findNotice = $pdo->prepare(
    'SELECT body FROM hub_notice_posts WHERE legacy_source_key = ? LIMIT 1'
);
$preservedEdits = [];
foreach ($followup['corrections'] as $correction) {
    $findNotice->execute([$correction['legacy_source_key']]);
    if ($findNotice->fetchColumn() !== $correction['body']) {
        $preservedEdits[] = $correction['legacy_source_key'];
    }
}
$upsReplyCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM hub_notice_replies
     WHERE legacy_source_key = 'notice-board-2026:followup:20260927:reply:aug-2026:370:1'"
)->fetchColumn();
fwrite(STDOUT, 'UPS example reply present: ' . ($upsReplyCount === 1 ? 'yes' : 'no') . "\n");
fwrite(STDOUT, 'Previously edited notices preserved: '
    . ($preservedEdits === [] ? 'none' : implode(', ', $preservedEdits)) . "\n");
foreach ($preservedEdits as $sourceKey) {
    $findNotice->execute([$sourceKey]);
    $body = (string) $findNotice->fetchColumn();
    $embeddedReplyText = false;
    foreach ($followup['replies'] as $reply) {
        if ($reply['notice_legacy_source_key'] === $sourceKey
            && str_contains($body, $reply['body'])) {
            $embeddedReplyText = true;
            break;
        }
    }
    fwrite(STDOUT, $sourceKey . ' still contains imported reply text: '
        . ($embeddedReplyText ? 'yes' : 'no') . "\n");
}
