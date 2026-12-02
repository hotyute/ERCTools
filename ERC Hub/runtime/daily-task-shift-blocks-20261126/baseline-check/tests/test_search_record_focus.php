<?php

declare(strict_types=1);

require __DIR__ . '/test_private_message_recipients.php';
require_once dirname(__DIR__) . '/src/HoursTrackerRepository.php';

$db = new MessageTestDatabase();
$messages = new ERCHub\MessageRepository($db, new ERCHub\NotificationRepository($db));
$actor = ['id' => 1, 'position' => 'ERC'];
$started = $messages->start(1, 2, 'Original search match', $actor);
$conversationId = (int) $started['conversation_id'];
$insert = $db->prepare('INSERT INTO hub_private_messages (conversation_id, sender_user_id, body) VALUES (?, 2, ?)');
for ($index = 0; $index < 300; ++$index) $insert->execute([$conversationId, 'Newer message ' . $index]);
$firstId = (int) $db->query('SELECT MIN(id) FROM hub_private_messages')->fetchColumn();
$normal = $messages->conversation($conversationId, 1);
messageCheck(count($normal['messages']) === 150 && !in_array($firstId, array_column($normal['messages'], 'id'), true), 'The regular recent-message window changed.');
$readMarkers = $db->query('SELECT * FROM hub_message_participants ORDER BY conversation_id,user_id')->fetchAll();
$focused = $messages->conversation($conversationId, 1, $firstId);
messageCheck(count($focused['messages']) <= 150 && in_array($firstId, array_column($focused['messages'], 'id'), true), 'An older search match did not load in the bounded shared renderer window.');
messageCheck($focused['last_message_id'] < $normal['last_message_id'], 'The focused window incorrectly claimed to contain the latest message.');
messageCheck($db->query('SELECT * FROM hub_message_participants ORDER BY conversation_id,user_id')->fetchAll() === $readMarkers, 'Reading historical search context updated read/clear markers.');
messageReject(fn () => $messages->conversation($conversationId, 3, $firstId), 'not available');
$db->prepare('UPDATE hub_message_participants SET cleared_through_message_id=? WHERE conversation_id=? AND user_id=1')->execute([$firstId, $conversationId]);
messageReject(fn () => $messages->conversation($conversationId, 1, $firstId), 'no longer available');
$db->prepare('UPDATE hub_message_participants SET cleared_through_message_id=NULL, deleted_through_message_id=? WHERE conversation_id=? AND user_id=1')->execute([$firstId + 10, $conversationId]);
messageReject(fn () => $messages->conversation($conversationId, 1, $firstId + 5), 'no longer available');
echo "Message search focus: bounded historical context, unchanged ordinary window, participant/clear/delete guards and no read-marker writes passed.\n";
