<?php
declare(strict_types=1);

define('ERC_MESSAGE_REPOSITORY_TEST_LIBRARY', true);
require __DIR__ . '/test_private_message_recipients.php';

foreach ([true, false] as $allowEdit) foreach ([true, false] as $allowDelete) {
    $db = new MessageTestDatabase();
    $db->exec("UPDATE users SET position = 'Administrator' WHERE id = 1");
    $repo = new ERCHub\MessageRepository($db, new ERCHub\NotificationRepository($db), [
        'allow_edit' => $allowEdit, 'allow_delete' => $allowDelete,
    ]);
    $actor = ['id' => 1, 'position' => 'ERC'];
    $sent = $repo->start(1, 2, 'Original message', $actor);
    $id = $sent['conversation_id'];
    $messageId = $sent['message_id'];
    messageCheck($repo->overview(1)['action_settings'] === ['allow_delete' => $allowDelete, 'allow_edit' => $allowEdit], 'Client policy did not match enforced policy.');
    $before = $db->query('SELECT * FROM hub_private_messages')->fetchAll();
    $notificationsBefore = $db->query('SELECT * FROM hub_notifications')->fetchAll();
    if ($allowEdit) {
        messageCheck($repo->editMessage($id, $messageId, 1, 'Edited message')['changed'], 'Allowed edit was rejected.');
    } else {
        messageReject(fn () => $repo->editMessage($id, $messageId, 1, 'Forbidden edit'), 'editing has been turned off');
        messageCheck($db->query('SELECT * FROM hub_private_messages')->fetchAll() === $before, 'Rejected edit changed the message.');
        messageCheck($db->query('SELECT * FROM hub_notifications')->fetchAll() === $notificationsBefore, 'Rejected edit changed notifications.');
    }
    $second = $repo->reply($id, 1, 'Another message', null, $actor);
    $selection = array_map(static fn ($m) => ['id' => $m['id'], 'token' => $m['selection_token']], $repo->conversation($id, 1)['messages']);
    $before = $db->query('SELECT * FROM hub_private_messages')->fetchAll();
    if ($allowDelete) {
        $repo->deleteMessage($id, $messageId, 1);
        $repo->applySelection($id, 'delete', ['messages' => [$selection[1]]], $actor);
        messageCheck(count(array_filter($repo->conversation($id, 1)['messages'], static fn ($m) => $m['is_deleted'])) === 2, 'Allowed single/bulk deletion failed.');
    } else {
        messageReject(fn () => $repo->deleteMessage($id, $messageId, 1), 'deletion has been turned off');
        messageReject(fn () => $repo->applySelection($id, 'delete', ['messages' => $selection], $actor), 'deletion has been turned off');
        messageCheck($db->query('SELECT * FROM hub_private_messages')->fetchAll() === $before, 'Rejected deletion changed messages.');
        $forward = $repo->applySelection($id, 'forward', ['messages' => $selection, 'recipient_user_ids' => [3]], $actor);
        messageCheck($forward['message_count'] === 2, 'Deletion policy affected forwarding.');
    }
    // Private history controls and group management are separate from message deletion.
    $repo->clearConversation($id, 1);
    messageCheck($repo->conversation($id, 1)['messages'] === [], 'Clear chat was blocked by message policy.');
    $repo->deleteConversation($id, 1);
    messageCheck(count($repo->conversation($id, 2)['messages']) === 2, 'Private chat deletion affected another participant.');
    $group = $repo->startGroup(1, [2, 3], 'Policy group', 'A group message', $actor);
    $repo->updateGroup($group['conversation_id'], 1, ['action' => 'close'], $actor);
    messageCheck($repo->conversation($group['conversation_id'], 2)['conversation']['is_closed'], 'Message policy blocked owner group closure.');
    messageCheck(!$db->inTransaction(), 'Message policy left a transaction open.');
}
echo "Message action settings: independent policies, single/bulk enforcement, no rejected writes and separate chat/group controls passed.\n";
