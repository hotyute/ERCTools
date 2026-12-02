<?php
declare(strict_types=1);

define('ERC_MESSAGE_REPOSITORY_TEST_LIBRARY', true);
require __DIR__ . '/test_private_message_recipients.php';

use ERCHub\MessageRepository;
use ERCHub\NotificationRepository;

$db = new MessageTestDatabase();
$db->exec("UPDATE users SET position = 'Administrator' WHERE id = 1");
$storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erc-group-forward-' . bin2hex(random_bytes(8));
ERCHub\AttachmentFile::ensureDirectory($storage);
$repo = new MessageRepository($db, new NotificationRepository($db), ['image_upload_path' => $storage]);
$actor = ['id' => 1, 'position' => 'ERC', 'display_name' => 'Sender'];
$two = ['id' => 2, 'position' => 'ERC', 'display_name' => 'Two'];
$three = ['id' => 3, 'position' => 'ERC', 'display_name' => 'Three'];
$observer = ['id' => 5, 'position' => 'Observer', 'observer_modules' => ['messages'], 'observer_message_actions' => []];
$humanMessages = static fn (array $messages): array => array_values(array_filter($messages, static fn (array $message): bool => !$message['is_system']));
try {
    foreach ([[2], [2,4], [2,999], [2,5], [2,'bad']] as $ids) {
        $before = messageCounts($db);
        messageReject(fn () => $repo->startGroup(1, $ids, 'Group', 'Hello', $actor), match (true) {
            $ids === [2] => 'at least two', in_array(5, $ids, true) => 'Observer', in_array('bad', $ids, true) => 'valid', default => 'active',
        });
        messageCheck($before === messageCounts($db), 'Invalid group partially created.');
    }
    messageReject(fn () => $repo->startGroup(1, [2,3], '', 'Hi', $actor), 'group name');
    messageReject(fn () => $repo->startGroup(5, [2,3], 'Read only', 'Hi', $observer), 'cannot start');
    $db->exec('INSERT INTO hub_message_blocks VALUES (2,3)');
    messageReject(fn () => $repo->startGroup(1, [2,3], 'No block bypass', 'Hi', $actor), 'not currently receiving');
    $db->exec('DELETE FROM hub_message_blocks');
    $created = $repo->startGroup(1, [2,3,2], 'Operations', 'First shared message', $actor);
    $group = $created['conversation_id'];
    messageCheck(messageCounts($db) === [1,2,2,0], 'Group did not create one shared message, creation notice and two notifications.');
    foreach ([1,2,3] as $user) {
        $data = $repo->conversation($group, $user);
        messageCheck($data['conversation']['is_group'] && count($data['conversation']['members']) === 3, 'Group metadata incomplete.');
        messageCheck(count($repo->overview($user)['conversations']) === 1, 'Group duplicated in inbox.');
        messageCheck(count($humanMessages($data['messages'])) === 1 && $data['messages'][0]['system_event'] === 'group_created', 'Shared message or creation notice missing.');
    }
    messageReject(fn () => $repo->conversation($group, 5), 'not available');
    $reply = $repo->reply($group, 2, 'Shared reply', $created['data']['last_message_id'], $two);
    messageCheck((int) $repo->summary(1)['unread_count'] === 1 && (int) $repo->summary(3)['unread_count'] === 3, 'Group unread counters incorrect.');
    $repo->setTyping($group, 2, true);
    messageCheck($repo->conversation($group, 3)['conversation']['other_typing'], 'Group typing did not reach another member.');
    $repo->markRead($group, 3);
    $repo->markRead($group, 1);
    messageCheck($repo->conversation($group, 2)['conversation']['other_last_read_message_id'] === $reply['message_id'], 'Seen by all did not use all members.');
    $repo->editMessage($group, $reply['message_id'], 2, 'Updated shared reply');
    messageCheck($humanMessages($repo->conversation($group, 3)['messages'])[1]['body'] === 'Updated shared reply', 'Group edit not shared.');
    messageReject(fn () => $repo->updateGroup($group, 2, ['name'=>'Hijack','member_user_ids'=>[1]], $two), 'Only the group owner');
    $db->exec("INSERT INTO hub_observer_module_access VALUES (5, 'messages')");
    $repo->updateGroup($group, 1, ['name'=>'Operations renamed','member_user_ids'=>[2,3,5]], $actor);
    $joined = $repo->conversation($group, 5);
    messageCheck($humanMessages($joined['messages']) === [] && count($repo->overview(5)['conversations']) === 1, 'A new member saw old messages or could not see the group.');
    messageReject(fn () => $repo->conversation($group, 5, $reply['message_id']), 'no longer available');
    messageReject(fn () => $repo->setLike($group, $reply['message_id'], 5, true), 'no longer available');
    messageReject(fn () => $repo->forward($group, $reply['message_id'], 5, [], [$group], $observer), 'cannot forward');
    messageReject(fn () => $repo->reply($group, 5, 'Read only', null, $observer), 'cannot send');
    messageReject(fn () => $repo->updateGroup($group, 5, ['name'=>'No', 'member_user_ids'=>[1]], $observer), 'cannot start');
    $repo->reply($group, 1, 'For the new member', null, $actor);
    messageCheck(count($humanMessages($repo->conversation($group, 5)['messages'])) === 1, 'New group member did not receive new messages.');
    messageReject(fn () => $repo->setBlock($group, 1, true), 'individual private chat');
    $direct = $repo->start(1, 2, 'Original private message', $actor);
    $directId = $direct['conversation_id']; $original = $direct['message_id'];
    $forward = $repo->forward($directId, $original, 1, [3], [$group], $actor);
    messageCheck(count($forward['conversation_ids']) === 2, 'Forward did not reach chosen direct and group conversations.');
    $groupMessages = $repo->conversation($group, 3)['messages'];
    $copy = $groupMessages[array_key_last($groupMessages)];
    messageCheck($copy['is_forwarded'] && $copy['body'] === 'Original private message' && !$copy['reply_to_message_id'], 'Forward copied wrong content or source reply context.');
    messageReject(fn () => $repo->conversation($directId, 3), 'not available');
    $repo->editMessage($directId, $original, 1, 'Edited source');
    messageCheck($repo->conversation($group, 3)['messages'][array_key_last($groupMessages)]['body'] === 'Original private message', 'Forward is not an independent snapshot.');
    $before = messageCounts($db);
    messageReject(fn () => $repo->forward($directId, $original, 1, [2,3], [], $actor), 'different conversation');
    messageCheck($before === messageCounts($db), 'Invalid forwarding partially delivered.');
    $db->exec('INSERT INTO hub_message_blocks VALUES (3,1)');
    messageReject(fn () => $repo->reply($group, 1, 'Cannot bypass a block', null, $actor), 'not currently receiving');
    messageReject(fn () => $repo->forward($directId, $original, 1, [], [$group], $actor), 'not currently receiving');
    $db->exec('DELETE FROM hub_message_blocks');

    // Seed a real private file; forwarding must make its own file without extending expiry.
    $filename = str_repeat('a',48) . '.bin';
    file_put_contents($storage . DIRECTORY_SEPARATOR . $filename, 'Private test attachment');
    $expires = gmdate('Y-m-d H:i:s', time()+3600);
    $db->prepare('INSERT INTO hub_private_message_images (message_id, storage_name, original_name, mime_type, byte_size, expires_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$original, $filename, 'briefing.txt', 'text/plain', 23, $expires]);
    $sourceImage = (int) $db->lastInsertId();
    $repo->forward($directId, $original, 1, [], [$group], $actor);
    $messages = $repo->conversation($group, 3)['messages']; $fileCopy = $messages[array_key_last($messages)];
    $copiedFile = $repo->imageForUser($fileCopy['image_id'], 3);
    messageCheck($fileCopy['image_available'] && $fileCopy['is_forwarded'] && $copiedFile['path'] !== $storage . DIRECTORY_SEPARATOR . $filename, 'File copy shares storage with source.');
    messageCheck(strtotime($fileCopy['image_expires_at']) === strtotime($expires . ' UTC'), 'Forward extended file expiry.');
    messageReject(fn () => $repo->imageForUser($sourceImage, 3), 'not available');
    messageReject(fn () => $repo->imageForUser($fileCopy['image_id'], 4), 'not available');
    $before = messageCounts($db);
    $filesBefore = glob($storage . DIRECTORY_SEPARATOR . '*');
    $db->exec("CREATE TRIGGER reject_forward BEFORE UPDATE OF is_forwarded ON hub_private_messages BEGIN SELECT RAISE(ABORT, 'Simulated forward failure'); END");
    try {
        $repo->forward($directId, $original, 1, [], [$group], $actor);
        throw new RuntimeException('A failed forward was accepted.');
    } catch (PDOException $expected) {
        messageCheck(str_contains($expected->getMessage(), 'Simulated forward failure'), $expected->getMessage());
    }
    $db->exec('DROP TRIGGER reject_forward');
    messageCheck(messageCounts($db) === $before && glob($storage . DIRECTORY_SEPARATOR . '*') === $filesBefore, 'A failed forward leaked messages/files.');
    $repo->deleteMessage($directId, $original, 1);
    messageCheck(is_file($copiedFile['path']) && $repo->imageForUser($fileCopy['image_id'], 3)['byte_size'] === 23, 'Deleting source destroyed forwarded file.');
    messageReject(fn () => $repo->forward($directId, $original, 1, [3], [], $actor), 'no longer available');
    $repo->updateGroup($group, 1, ['name'=>'Operations renamed','member_user_ids'=>[2,5]], $actor);
    messageReject(fn () => $repo->conversation($group, 3), 'not available');
    messageReject(fn () => $repo->imageForUser($fileCopy['image_id'], 3), 'not available');
    messageCheck(!in_array($group, array_column($repo->overview(3)['conversations'],'id'), true), 'Removed group remains in inbox.');
    $repo->updateGroup($group, 1, ['name'=>'Operations renamed','member_user_ids'=>[2,3,5]], $actor);
    messageReject(fn () => $repo->imageForUser($fileCopy['image_id'], 3), 'not available');
    messageCheck($humanMessages($repo->conversation($group, 3)['messages']) === [], 'Rejoined member regained old history.');
    $replyToOld = $repo->reply($group, 1, 'Reply to older content', $reply['message_id'], $actor);
    $rejoinedView = $humanMessages($repo->conversation($group, 3)['messages'])[0];
    messageCheck($rejoinedView['reply_body'] === '' && !$rejoinedView['reply_has_image'], 'Reply quotes leaked pre-join messages.');
    $repo->updateGroup($group, 5, ['action'=>'leave'], $observer);
    messageReject(fn () => $repo->conversation($group, 5), 'not available');
    $repo->updateGroup($group, 1, ['action'=>'leave'], $actor);
    messageCheck((int) $repo->conversation($group, 2)['conversation']['created_by_user_id'] === 2, 'Owner did not transfer when leaving.');
    messageCheck($repo->summary(1)['unread_count'] === 0, 'Left groups contribute unread messages.');
    $repo->updateGroup($group, 2, ['action'=>'leave'], $two);
    $last = $repo->conversation($group, 3);
    messageCheck(!$last['conversation']['other_active'], 'A sole remaining member can send into an empty group.');
    $repo->updateGroup($group, 3, ['action'=>'leave'], $three);
    messageCheck(!$db->inTransaction(), 'Group operation left a transaction open.');
    echo "Group creation/membership/privacy, permissions, blocks, receipts, forwarding text/files, independent retention and leave checks passed.\n";
} finally {
    foreach (glob($storage . DIRECTORY_SEPARATOR . '*') ?: [] as $file) unlink($file);
    rmdir($storage);
}
