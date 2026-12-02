<?php
declare(strict_types=1);

// One specifically authorised cleanup, not a public group-deletion endpoint.
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) exit(77);
require '/var/www/erc/src/Database.php';
require '/var/www/erc/src/AttachmentFile.php';
require '/var/www/erc/src/LiveUpdateRepository.php';
$config = require '/etc/erc-hub/config.php';
$db = (new ERCHub\Database($config['database']))->pdo();
$query = $db->prepare("SELECT c.id, c.group_name, c.created_by_user_id, u.username, u.display_name,
    (SELECT COUNT(*) FROM hub_private_messages m WHERE m.conversation_id = c.id) AS messages,
    (SELECT COUNT(*) FROM hub_message_participants p WHERE p.conversation_id = c.id) AS participants,
    (SELECT COUNT(*) FROM hub_private_message_images i JOIN hub_private_messages m ON m.id = i.message_id WHERE m.conversation_id = c.id) AS attachments
    FROM hub_message_conversations c JOIN users u ON u.id = c.created_by_user_id
    WHERE LOWER(TRIM(c.group_name)) = 'upstairs admin'");
$query->execute();
$matches = $query->fetchAll();
if (($argv[1] ?? '') === '--inspect') {
    echo json_encode($matches, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    exit;
}
if (($argv[1] ?? '') !== '--delete' || count($argv) !== 5 || count($matches) !== 1) exit(64);
$expectedId = filter_var($argv[2], FILTER_VALIDATE_INT);
$expectedOwner = filter_var($argv[3], FILTER_VALIDATE_INT);
$backup = realpath($argv[4]);
if (!$expectedId || !$expectedOwner || !$backup || is_link($argv[4])
    || !str_starts_with($backup, '/var/backups/erc-hub/patches/upstairs-admin-removal-')
    || fileowner($backup) !== 0 || (fileperms($backup) & 0077) !== 0) throw new RuntimeException('Choose the protected cleanup backup directory.');
$matched = $matches[0];
if ((int) $matched['id'] !== $expectedId || (int) $matched['created_by_user_id'] !== $expectedOwner
    || !str_contains(strtolower($matched['username'] . ' ' . $matched['display_name']), 'marlon')) throw new RuntimeException('The group identity changed. Nothing deleted.');
$actor = $db->query("SELECT id, username FROM users WHERE username = 'sam011' AND position = 'Administrator' AND active = 1")->fetch();
if (!$actor) throw new RuntimeException('The authorising administrator could not be verified.');
$tables = [
    'hub_message_conversations' => 'id',
    'hub_message_participants' => 'conversation_id',
    'hub_private_messages' => 'conversation_id',
    'hub_message_presence' => 'conversation_id',
    'hub_private_message_reports' => 'conversation_id',
];
$rows = [];
$paths = [];
$db->beginTransaction();
try {
    $locked = $db->prepare('SELECT id, group_name, created_by_user_id FROM hub_message_conversations WHERE id = ? FOR UPDATE');
    $locked->execute([$expectedId]);
    $group = $locked->fetch();
    if (!$group || $group['group_name'] !== $matched['group_name'] || (int) $group['created_by_user_id'] !== $expectedOwner) throw new RuntimeException('The group changed. Nothing deleted.');
    foreach ($tables as $table => $column) {
        $read = $db->prepare("SELECT * FROM $table WHERE $column = ?");
        $read->execute([$expectedId]);
        $rows[$table] = $read->fetchAll();
    }
    foreach (['hub_private_message_images', 'hub_private_message_likes'] as $table) {
        $read = $db->prepare("SELECT i.* FROM $table i JOIN hub_private_messages m ON m.id = i.message_id WHERE m.conversation_id = ?");
        $read->execute([$expectedId]);
        $rows[$table] = $read->fetchAll();
    }
    $read = $db->prepare("SELECT * FROM hub_notifications WHERE type = 'private_message' AND link_url = ?");
    $read->execute(['/messages?conversation=' . $expectedId]);
    $rows['hub_notifications'] = $read->fetchAll();
    $storage = rtrim((string) ($config['messages']['image_upload_path'] ?? '/var/tmp/erc-hub-message-images'), '/');
    foreach ($rows['hub_private_message_images'] as $image) {
        $path = ERCHub\AttachmentFile::path($storage, (string) $image['storage_name']);
        if ($path === null) throw new RuntimeException('An attachment path could not be validated.');
        if (!is_file($path)) continue;
        $resolvedStorage = realpath($storage);
        $resolved = realpath($path);
        if (is_link($path) || !$resolvedStorage || !$resolved || dirname($resolved) !== $resolvedStorage) throw new RuntimeException('Unsafe attachment target.');
        $copy = $backup . '/attachment-' . (int) $image['id'] . '.bin';
        if (file_exists($copy) || !copy($resolved, $copy) || !chmod($copy, 0600) || hash_file('sha256', $resolved) !== hash_file('sha256', $copy)) throw new RuntimeException('Attachment backup verification failed.');
        $paths[] = $resolved;
    }
    $snapshot = json_encode(['group' => $matched, 'tables' => $rows], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    if (file_exists($backup . '/group.json') || file_put_contents($backup . '/group.json', $snapshot, LOCK_EX) !== strlen($snapshot)
        || !chmod($backup . '/group.json', 0600)) throw new RuntimeException('Group backup failed.');
    $db->prepare("DELETE FROM hub_notifications WHERE type = 'private_message' AND link_url = ?")
        ->execute(['/messages?conversation=' . $expectedId]);
    // The installed foreign keys remove only this group's messages, participants,
    // presence, attachment records, likes and reports, including private snapshots.
    $delete = $db->prepare('DELETE FROM hub_message_conversations WHERE id = ? AND group_name = ? AND created_by_user_id = ?');
    $delete->execute([$expectedId, $group['group_name'], $expectedOwner]);
    if ($delete->rowCount() !== 1) throw new RuntimeException('No unique group was removed.');
    foreach ($tables as $table => $column) {
        $read = $db->prepare("SELECT COUNT(*) FROM $table WHERE $column = ?");
        $read->execute([$expectedId]);
        if ((int) $read->fetchColumn() !== 0) throw new RuntimeException('Group cleanup was incomplete. Transaction cancelled.');
    }
    $messageIds = array_column($rows['hub_private_messages'], 'id');
    if ($messageIds !== []) foreach (['hub_private_message_images', 'hub_private_message_likes'] as $table) {
        $read = $db->prepare("SELECT COUNT(*) FROM $table WHERE message_id IN (" . implode(',', array_fill(0, count($messageIds), '?')) . ')');
        $read->execute($messageIds);
        if ((int) $read->fetchColumn() !== 0) throw new RuntimeException('Dependent message cleanup failed. Transaction cancelled.');
    }
    $db->prepare('INSERT INTO hub_site_edit_audit (action, target_key, previous_value, new_value, actor_user_id, actor_username) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute(['private_message_group_deleted', 'private-message-group:' . $expectedId, json_encode($matched, JSON_THROW_ON_ERROR), 'permanently_deleted', (int) $actor['id'], $actor['username']]);
    $db->commit();
} catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    throw $error;
}
foreach ($paths as $path) if (is_file($path) && !unlink($path)) throw new RuntimeException('Group deleted; an orphaned attachment needs cleanup: ' . basename($path));
$live = new ERCHub\LiveUpdateRepository($db);
foreach (array_unique(array_merge(array_column($rows['hub_message_participants'], 'user_id'), array_column($rows['hub_notifications'], 'user_id'))) as $userId) {
    $live->touch($live->messageChannel((int) $userId));
    $live->touch($live->notificationChannel((int) $userId));
}
echo json_encode(['deleted_group' => $group['group_name'], 'id' => $expectedId, 'message_count' => count($rows['hub_private_messages']), 'attachment_files_removed' => count($paths), 'backup' => $backup], JSON_THROW_ON_ERROR), "\n";
