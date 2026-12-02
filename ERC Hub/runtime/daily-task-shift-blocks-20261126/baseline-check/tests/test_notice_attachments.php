<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/NoticeAttachmentRepository.php';

use ERCHub\AttachmentFile;
use ERCHub\NoticeAttachmentRepository;

$db = class_exists(\Pdo\Sqlite::class) ? new \Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($db instanceof \Pdo\Sqlite) {
    $db->createFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'));
} else {
    $db->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'));
}
$db->exec('CREATE TABLE hub_notice_posts (id INTEGER PRIMARY KEY, status TEXT, kind TEXT)');
$db->exec('CREATE TABLE hub_notice_attachments (id INTEGER PRIMARY KEY, notice_id INTEGER, storage_name TEXT, original_name TEXT, mime_type TEXT, byte_size INTEGER, width INTEGER, height INTEGER, expires_at TEXT)');
$db->exec("INSERT INTO hub_notice_posts VALUES (1, 'published', 'standard'), (2, 'archived', 'standard')");
$name = str_repeat('a', 48) . '.bin';
$storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erc-notice-test-' . bin2hex(random_bytes(6));
AttachmentFile::ensureDirectory($storage);
$path = AttachmentFile::path($storage, $name);
if ($path === null) throw new RuntimeException('A valid storage filename was rejected.');
file_put_contents($path, 'sample');
$expiredName = str_repeat('c', 48) . '.bin';
$expiredPath = AttachmentFile::path($storage, $expiredName);
if ($expiredPath === null) throw new RuntimeException('An expired storage filename was rejected.');
file_put_contents($expiredPath, 'old');
try {
    $insert = $db->prepare('INSERT INTO hub_notice_attachments VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([7, 1, $name, 'Briefing.mp3', 'audio/mpeg', 6, 0, 0, gmdate('Y-m-d H:i:s', time() + 3600)]);
    $insert->execute([8, 2, str_repeat('b', 48) . '.bin', 'Archived.pdf', 'application/octet-stream', 6, 0, 0, gmdate('Y-m-d H:i:s', time() + 3600)]);
    $insert->execute([10, 1, $name, 'Briefing.mp4', 'video/mp4', 6, 0, 0, gmdate('Y-m-d H:i:s', time() + 3600)]);
    $insert->execute([9, 1, $expiredName, 'Old.pdf', 'application/octet-stream', 3, 0, 0, gmdate('Y-m-d H:i:s', time() - 3600)]);
    $repo = new NoticeAttachmentRepository($db, $storage);
    $metadata = $repo->forNotice(1);
    if (count($metadata) !== 2 || $metadata[0]['kind'] !== 'audio'
        || $metadata[0]['url'] !== '/api/notices/attachments/7' || $metadata[1]['kind'] !== 'video') {
        throw new RuntimeException('Notice attachment metadata did not include embedded audio and video.');
    }
    if ($repo->fileForViewer(7)['path'] !== $path) {
        throw new RuntimeException('A published attachment could not be read.');
    }
    try {
        $repo->fileForViewer(8);
        throw new RuntimeException('An archived attachment was exposed.');
    } catch (InvalidArgumentException) {
        // Archived notices must not expose old files through their URLs.
    }
    try {
        $repo->fileForViewer(9);
        throw new RuntimeException('An expired attachment was exposed.');
    } catch (InvalidArgumentException) {
    }
    if ($repo->purgeExpired() !== 1 || is_file($expiredPath)) {
        throw new RuntimeException('Expired notice files were not permanently removed.');
    }
    $disabled = new NoticeAttachmentRepository($db, $storage, false);
    try {
        $disabled->prepare(['name' => ['new.pdf']], 0, 0);
        throw new RuntimeException('An attachment was accepted while uploads were disabled.');
    } catch (InvalidArgumentException) {
    }
    if ($repo->removal(1, [7])['count'] !== 1 || AttachmentFile::path($storage, '../secret') !== null) {
        throw new RuntimeException('Attachment removal or path safety failed.');
    }
    echo "Notice attachment storage checks passed.\n";
} finally {
    unlink($path);
    if (is_file($expiredPath)) unlink($expiredPath);
    rmdir($storage);
}
