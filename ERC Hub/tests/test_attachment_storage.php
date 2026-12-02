<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/NotificationRepository.php';
require dirname(__DIR__) . '/src/MessageRepository.php';
require dirname(__DIR__) . '/src/NoticeBoardRepository.php';

use ERCHub\AttachmentFile;
use ERCHub\AttachmentStorage;
use ERCHub\MessageRepository;
use ERCHub\NoticeBoardRepository;
use ERCHub\NotificationRepository;

function checkStorage(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db = class_exists(\Pdo\Sqlite::class) ? new \Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
if ($db instanceof \Pdo\Sqlite) {
    $db->createFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'));
} else {
    $db->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'));
}
$db->exec('CREATE TABLE hub_notice_posts (id INTEGER PRIMARY KEY, status TEXT, kind TEXT, body TEXT)');
$db->exec('CREATE TABLE hub_notice_replies (id INTEGER PRIMARY KEY, notice_id INTEGER, body TEXT)');
$db->exec('CREATE TABLE hub_notice_reads (notice_id INTEGER, user_id INTEGER)');
$db->exec('CREATE TABLE hub_notice_attachments (
    id INTEGER PRIMARY KEY, notice_id INTEGER, storage_name TEXT, original_name TEXT,
    mime_type TEXT, byte_size INTEGER, width INTEGER, height INTEGER, expires_at TEXT
)');
$db->exec('CREATE TABLE hub_private_messages (id INTEGER PRIMARY KEY, body TEXT)');
$db->exec('CREATE TABLE hub_private_message_images (
    id INTEGER PRIMARY KEY, message_id INTEGER, storage_name TEXT, byte_size INTEGER,
    expires_at TEXT, purged_at TEXT
)');
$db->exec('CREATE TABLE hub_site_edit_audit (
    action TEXT, target_key TEXT, previous_value TEXT, new_value TEXT, actor_user_id INTEGER, actor_username TEXT
)');
$db->exec("INSERT INTO hub_notice_posts VALUES (1, 'published', 'standard', 'Keep this notice'), (2, 'archived', 'standard', 'Keep archived text')");
$db->exec("INSERT INTO hub_notice_replies VALUES (1, 1, 'Keep this reply')");
$db->exec('INSERT INTO hub_notice_reads VALUES (1, 7)');
$db->exec("INSERT INTO hub_private_messages VALUES (1, 'Keep this message'), (2, 'Keep expired message')");
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erc-attachment-storage-test-' . bin2hex(random_bytes(8));
$noticePath = $root . DIRECTORY_SEPARATOR . 'notices';
$messagePath = $root . DIRECTORY_SEPARATOR . 'messages';
AttachmentFile::ensureDirectory($noticePath);
AttachmentFile::ensureDirectory($messagePath);
$names = array_map(static fn (string $char): string => str_repeat($char, 48) . '.bin', ['a', 'b', 'c', 'd', 'e', 'f']);
$outside = $root . DIRECTORY_SEPARATOR . 'outside.txt';
file_put_contents($outside, 'Do not delete outside the selected attachment store');
$future = gmdate('Y-m-d H:i:s', time() + 3600);
$past = gmdate('Y-m-d H:i:s', time() - 3600);
$noticeInsert = $db->prepare('INSERT INTO hub_notice_attachments VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?)');
foreach ([
    [1, 1, $names[0], 'Photo.png', 'image/png', 5, $future],
    [2, 2, $names[1], 'Archived.pdf', 'application/pdf', 7, $future],
    [3, 1, $names[2], 'Expired.mp3', 'audio/mpeg', 3, $past],
    [4, 1, '../outside.txt', 'Unsafe.txt', 'text/plain', 9, $future],
    [5, 1, $names[3], 'Missing.txt', 'text/plain', 10, $future],
    [6, 1, $names[4], 'Blocked.mp4', 'video/mp4', 13, $future],
] as $row) {
    $noticeInsert->execute($row);
}
foreach (array_slice($names, 0, 3) as $name) file_put_contents(AttachmentFile::path($noticePath, $name), 'notice');
// A directory cannot be unlinked as a file: exercise partial cleanup without changing permissions.
$blocked = AttachmentFile::path($noticePath, $names[4]);
mkdir($blocked);
$messageInsert = $db->prepare('INSERT INTO hub_private_message_images VALUES (?, ?, ?, ?, ?, ?)');
$messageInsert->execute([1, 1, $names[0], 7, $future, null]);
$messageInsert->execute([2, 2, $names[1], 5, $past, null]);
$messageInsert->execute([3, 2, $names[5], 900, $past, $past]);
foreach ([$names[0], $names[1], $names[5]] as $name) file_put_contents(AttachmentFile::path($messagePath, $name), 'private');
$notifications = new NotificationRepository($db);
$messages = new MessageRepository($db, $notifications, ['image_upload_path' => $messagePath]);
$notices = new NoticeBoardRepository($db, $notifications, 'Europe/London', $noticePath);
$admin = ['id' => 1, 'username' => 'admin', 'position' => 'Administrator'];

try {
    checkStorage($notices->attachmentStorageSummary() === ['attachment_count' => 6, 'byte_size' => 47], 'Notice storage did not include archived and expired stored files.');
    checkStorage($messages->imageStorageSummary() === ['image_count' => 2, 'byte_size' => 12], 'Private storage included already-purged metadata.');
    foreach ([['position' => 'ERC', 'can_manage_portal' => true], ['position' => 'Observer'], []] as $actor) {
        foreach ([$notices->purgeAllAttachments(...), $messages->purgeAllImages(...)] as $purge) {
            try {
                $purge($actor);
                throw new RuntimeException('A non-administrator deleted attachments.');
            } catch (InvalidArgumentException) {
            }
        }
    }
    checkStorage((int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() === 0, 'Denied deletion was audited as completed.');
    checkStorage(is_file(AttachmentFile::path($noticePath, $names[0])), 'Denied deletion removed a file.');
    try {
        new AttachmentStorage($db, $noticePath, 'notices; DELETE FROM hub_private_messages');
        throw new RuntimeException('An arbitrary SQL attachment store was accepted.');
    } catch (InvalidArgumentException) {
    }

    $result = $notices->purgeAllAttachments($admin);
    checkStorage($result === ['purged' => 5, 'bytes_released' => 34, 'remaining' => ['attachment_count' => 1, 'byte_size' => 13]], 'Partial cleanup did not report its actual remainder.');
    checkStorage($notices->attachmentStorageSummary() === $result['remaining'], 'Reloaded notice totals were incorrect.');
    checkStorage(is_file($outside), 'Cleanup escaped the selected storage directory.');
    foreach (array_slice($names, 0, 3) as $name) checkStorage(!is_file(AttachmentFile::path($noticePath, $name)), 'A stored notice file was not deleted.');
    checkStorage($messages->imageStorageSummary() === ['image_count' => 2, 'byte_size' => 12], 'Notice cleanup changed private attachments.');
    checkStorage(is_file(AttachmentFile::path($messagePath, $names[0])), 'Notice cleanup removed an identically named private file.');
    checkStorage($db->query('SELECT body FROM hub_notice_posts WHERE id = 1')->fetchColumn() === 'Keep this notice', 'Notice text was changed.');
    checkStorage($db->query('SELECT body FROM hub_notice_replies')->fetchColumn() === 'Keep this reply', 'Notice replies were changed.');
    checkStorage((int) $db->query('SELECT COUNT(*) FROM hub_notice_reads')->fetchColumn() === 1, 'Read receipts were removed.');
    $audit = $db->query('SELECT * FROM hub_site_edit_audit')->fetch();
    checkStorage($audit['action'] === 'notice_attachments_deleted' && $audit['target_key'] === 'notices.attachments', 'Notice cleanup was not audited.');
    checkStorage(json_decode($audit['previous_value'], true) === ['attachments' => 6, 'bytes' => 47], 'The notice audit omitted original counts.');
    checkStorage(json_decode($audit['new_value'], true) === $result && $audit['actor_username'] === 'admin', 'The cleanup audit omitted its outcome or actor.');
    rmdir($blocked);
    checkStorage($notices->purgeAllAttachments($admin)['remaining'] === ['attachment_count' => 0, 'byte_size' => 0], 'Retry did not clear the remaining notice attachment.');
    checkStorage($notices->purgeAllAttachments($admin)['purged'] === 0, 'Empty notice cleanup was not safe.');
    try {
        $notices->attachmentForViewer(1);
        throw new RuntimeException('A deleted notice attachment was still downloadable.');
    } catch (InvalidArgumentException) {
    }

    $result = $messages->purgeAllImages($admin);
    checkStorage($result === ['purged' => 2, 'bytes_released' => 12, 'remaining' => ['image_count' => 0, 'byte_size' => 0]], 'Private cleanup changed its result contract.');
    checkStorage((int) $db->query('SELECT COUNT(*) FROM hub_private_message_images WHERE purged_at IS NOT NULL')->fetchColumn() === 3, 'Private expired-file placeholders were lost.');
    checkStorage($db->query('SELECT body FROM hub_private_messages WHERE id = 1')->fetchColumn() === 'Keep this message', 'Private message text was removed.');
    checkStorage(!is_file(AttachmentFile::path($messagePath, $names[0])), 'Private cleanup did not remove its stored file.');
    checkStorage(is_file(AttachmentFile::path($messagePath, $names[5])), 'Cleanup changed a previously purged record outside its snapshot.');
    checkStorage((int) $db->query("SELECT COUNT(*) FROM hub_site_edit_audit WHERE action = 'private_message_images_deleted'")->fetchColumn() === 1, 'Private cleanup lost its existing audit action.');
    checkStorage($messages->purgeAllImages($admin)['purged'] === 0, 'Empty private cleanup was not safe.');
    echo "Shared attachment storage counts, administrator permissions, cleanup isolation, partial failures, audit and preserved text checks passed.\n";
} finally {
    // All targets are explicit names inside this test's unique temporary directory.
    foreach ([$noticePath, $messagePath] as $directory) {
        foreach ($names as $name) {
            $path = AttachmentFile::path($directory, $name);
            if (is_file($path)) unlink($path);
            elseif (is_dir($path)) rmdir($path);
        }
        rmdir($directory);
    }
    unlink($outside);
    rmdir($root);
}
