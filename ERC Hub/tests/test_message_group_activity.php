<?php
declare(strict_types=1);
define('ERC_MESSAGE_REPOSITORY_TEST_LIBRARY', true);
require __DIR__ . '/test_private_message_recipients.php';

$db = new MessageTestDatabase();
$db->exec("UPDATE users SET position = 'Administrator' WHERE id = 1");
$repo = new ERCHub\MessageRepository($db, new ERCHub\NotificationRepository($db));
$one = ['id'=>1, 'position'=>'ERC', 'display_name'=>'Untrusted actor display name'];
$two = ['id'=>2, 'position'=>'ERC'];
$three = ['id'=>3, 'position'=>'ERC'];
$events = static fn (int $id, int $user = 1): array => array_values(array_filter($repo->conversation($id, $user)['messages'], static fn (array $message): bool => $message['is_system']));
$count = static fn (int $id): int => (int) $db->query('SELECT COUNT(*) FROM hub_private_messages WHERE conversation_id=' . $id)->fetchColumn();
$group = $repo->startGroup(1, [2,3], 'Operations', 'Welcome everyone', $one)['conversation_id'];
$creation = $events($group)[0];
messageCheck($creation['system_event'] === 'group_created' && $creation['body'] === 'Sender created the group “Operations”.'
    && !$creation['is_mine'], 'Creation notice missing, editable-as-mine, or trusted the supplied display name.');
messageCheck($repo->summary(1)['unread_count'] === 0 && $repo->summary(2)['unread_count'] === 2, 'System notice read/unread ownership is incorrect.');
foreach ([
    fn () => $repo->editMessage($group, $creation['id'], 1, 'Rewrite history'),
    fn () => $repo->deleteMessage($group, $creation['id'], 1),
    fn () => $repo->setLike($group, $creation['id'], 2, true),
    fn () => $repo->reportMessage($group, $creation['id'], 2, 'Report a system notice'),
    fn () => $repo->reply($group, 2, 'Reply to notice', $creation['id'], $two),
    fn () => $repo->forward($group, $creation['id'], 1, [3], [], $one),
    fn () => $repo->applySelection($group, 'delete', ['messages'=>[['id'=>$creation['id'],'token'=>$creation['selection_token']]]], $one),
] as $index => $operation) {
    $before = messageCounts($db);
    messageReject($operation, $index === 0 ? 'System notices' : 'no longer available');
    messageCheck(messageCounts($db) === $before && !$db->inTransaction(), 'A system-notice action wrote partial data.');
}
$repo->updateGroup($group, 1, ['name'=>'Ops <new>', 'member_user_ids'=>[2,3]], $one);
$renamed = $events($group)[1];
messageCheck($renamed['system_event'] === 'group_renamed' && $renamed['body'] === 'Sender changed the group name from “Operations” to “Ops <new>”.', 'Rename did not preserve both names.');
$before = $count($group);
$repo->updateGroup($group, 1, ['name'=>'Ops <new>', 'member_user_ids'=>[2,3]], $one);
messageCheck($count($group) === $before, 'An unchanged save added a duplicate notice.');

$db->exec("INSERT INTO hub_observer_module_access VALUES (5,'messages')");
$repo->updateGroup($group, 1, ['name'=>'Ops <new>', 'member_user_ids'=>[2,3,5]], $one);
$joined = $repo->conversation($group, 5)['messages'];
messageCheck(count($joined) === 1 && $joined[0]['system_event'] === 'members_added'
    && $joined[0]['body'] === 'Sender added Observer to the group.', 'New members saw history or missed their addition notice.');
$repo->updateGroup($group, 1, ['name'=>'Ops <new>', 'member_user_ids'=>[2,5]], $one);
$removalEvents = $events($group);
messageCheck(end($removalEvents)['system_event'] === 'members_removed', 'Member removal was not recorded.');
messageReject(fn () => $repo->conversation($group, 3), 'not available');
$repo->updateGroup($group, 1, ['name'=>'Ops <new>', 'member_user_ids'=>[2,3,5]], $one);
messageCheck(count($repo->conversation($group, 3)['messages']) === 1, 'Rejoining restored pre-join history.');

// Clearing/deleting one's own copy is private and must never broadcast a deletion.
$before = $count($group);
$repo->clearConversation($group, 3);
messageCheck($count($group) === $before, 'Clearing a personal copy broadcast group activity.');
$repo->deleteConversation($group, 3);
messageCheck($count($group) === $before, 'Deleting a personal copy broadcast group activity.');
$repo->reply($group, 2, 'A new message after a personal deletion', null, $two);
messageCheck(count($repo->conversation($group, 3)['messages']) === 1, 'Personal deletion changed the normal future-message behaviour.');

// The complete change, including membership and notifications, rolls back if logging fails.
$db->exec("CREATE TRIGGER reject_group_notice BEFORE INSERT ON hub_private_messages WHEN NEW.system_event IS NOT NULL BEGIN SELECT RAISE(ABORT,'Notice failure'); END");
foreach ([
    fn () => $repo->startGroup(1, [2,3], 'Must not exist', 'No partial group', $one),
    fn () => $repo->updateGroup($group, 1, ['name'=>'Must not persist', 'member_user_ids'=>[2,3]], $one),
    fn () => $repo->updateGroup($group, 1, ['action'=>'close'], $one),
    fn () => $repo->updateGroup($group, 1, ['action'=>'leave'], $one),
] as $operation) {
    $before = messageCounts($db);
    try { $operation(); throw new RuntimeException('Logging failure was ignored.'); }
    catch (PDOException $error) { messageCheck(str_contains($error->getMessage(), 'Notice failure'), $error->getMessage()); }
    messageCheck(messageCounts($db) === $before && !$db->inTransaction(), 'A logging failure left partial group data.');
    $state = $repo->conversation($group, 1)['conversation'];
    messageCheck($state['group_name'] === 'Ops <new>' && !$state['is_closed'] && count($state['members']) === 4, 'Failed operation changed the group.');
}
$db->exec('DROP TRIGGER reject_group_notice');
$repo->updateGroup($group, 1, ['action'=>'leave'], $one);
$remaining = $events($group, 2);
messageCheck(array_slice(array_column($remaining, 'system_event'), -2) === ['member_left', 'owner_changed'], 'Leaving/ownership-transfer notices missing.');
messageCheck(str_contains(end($remaining)['body'], 'Two became the group owner after Sender left'), 'Ownership transfer attribution is incorrect.');
messageReject(fn () => $repo->conversation($group, 1), 'not available');
messageReject(fn () => $repo->updateGroup($group, 3, ['action'=>'close'], $three), 'Only the group owner');
$repo->updateGroup($group, 2, ['action'=>'close'], $two);
$closed = $repo->conversation($group, 3);
messageCheck($closed['conversation']['is_closed'] && !$closed['conversation']['other_active'], 'Closed group is still writable.');
messageCheck(end($closed['messages'])['system_event'] === 'group_closed'
    && str_starts_with(end($closed['messages'])['body'], 'Two closed the group.'), 'Group closure is not visible to remaining members.');
$before = $count($group);
$repo->updateGroup($group, 2, ['action'=>'close'], $two);
messageCheck($count($group) === $before, 'Repeating a close duplicated its notice.');
messageReject(fn () => $repo->reply($group, 3, 'Cannot post', null, $three), 'closed');
messageReject(fn () => $repo->updateGroup($group, 2, ['name'=>'Cannot rename', 'member_user_ids'=>[3,5]], $two), 'closed');
$source = $repo->start(3, 2, 'Private source', $three);
$before = messageCounts($db);
messageReject(fn () => $repo->forward($source['conversation_id'], $source['message_id'], 3, [1], [$group], $three), 'closed');
messageCheck(messageCounts($db) === $before, 'Forwarding into a closed group partially delivered elsewhere.');
$repo->markRead($group, 3);
messageCheck($repo->summary(3)['unread_count'] === 0, 'A closure notice cannot be marked read.');

// Activity must not consume the user's ordinary-message rate allowance.
$db = new MessageTestDatabase();
$db->exec("UPDATE users SET position = 'Administrator' WHERE id = 1");
$repo = new ERCHub\MessageRepository($db, new ERCHub\NotificationRepository($db));
$group = $repo->startGroup(1, [2,3], 'Rate test', 'Initial message', $one)['conversation_id'];
for ($index = 0; $index < 46; $index++) $repo->updateGroup($group, 1, ['name'=>'Rate ' . $index, 'member_user_ids'=>[2,3]], $one);
$repo->reply($group, 1, 'Normal messages are not rate limited by notices', null, $one);
messageCheck(!$db->inTransaction(), 'Group activity left an open transaction.');
echo "Group activity: immutable attributed notices, privacy fences, no-op saves, personal deletion privacy, atomic failures, ownership transfer, owner-only idempotent closure, read-only history, forward guards and rate limits passed.\n";
