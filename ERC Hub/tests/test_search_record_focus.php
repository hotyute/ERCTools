<?php

declare(strict_types=1);

require __DIR__ . '/test_private_message_recipients.php';
require_once dirname(__DIR__) . '/src/HoursTrackerRepository.php';

$db = new MessageTestDatabase();
$notifications = new ERCHub\NotificationRepository($db);
$messages = new ERCHub\MessageRepository($db, $notifications);
$actor = ['id' => 1, 'position' => 'ERC'];
$original = "Original\nsearch match";
$started = $messages->start(1, 2, $original, $actor);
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

$chatLink = '/messages?conversation=' . $conversationId;
$messageLink = $chatLink . '&message=' . $firstId;
$sentAt = '2026-07-14 09:30:00';
$notifiedAt = '2026-07-14 09:30:02';
$alert = $notifications->listForUser(2)[0];
$alertId = $alert['id'];
messageCheck($alert['link_url'] === $messageLink, 'A new alert did not keep its explicit message link.');
$db->prepare('UPDATE hub_private_messages SET created_at = ? WHERE id = ?')->execute([$sentAt, $firstId]);
$db->prepare('UPDATE hub_notifications SET link_url = ?, created_at = ? WHERE id = ?')->execute([$chatLink, $notifiedAt, $alertId]);
$notifications->markRead(2, [$alertId]);
$legacy = $notifications->summaryForUser(2)['items'][0];
messageCheck($legacy['is_read'] && $legacy['link_url'] === $chatLink . '&notification=' . $alertId, 'A read conversation-only alert did not gain a link that identifies the alert.');

$insertNearAlert = $db->prepare('INSERT INTO hub_private_messages (conversation_id, sender_user_id, body, created_at) VALUES (?, ?, ?, ?)');
$insertNearAlert->execute([$conversationId, 2, $original, $sentAt]);
$insertNearAlert->execute([$conversationId, 1, $original, '2026-07-14 09:30:10']);
$insertNearAlert->execute([$conversationId, 1, $original, '2026-07-14 09:29:50']);
$snapshot = $db->query('SELECT * FROM hub_notifications WHERE id = ' . $alertId)->fetch();
messageCheck($messages->legacyNotificationDestination(2, $conversationId, $alertId) === $messageLink, 'The legacy link failed to recover the original message by sender, time and preview.');
messageCheck(in_array($firstId, array_column($messages->conversation($conversationId, 2, $firstId)['messages'], 'id'), true), 'The recovered message could not load in the history view.');
messageCheck($messages->legacyNotificationDestination(1, $conversationId, $alertId) === $chatLink, 'Another participant could resolve an alert they do not own.');
messageCheck($messages->legacyNotificationDestination(2, $conversationId + 1, $alertId) === '/messages?conversation=' . ($conversationId + 1), 'The alert could be used with a different conversation.');
messageCheck($db->query('SELECT * FROM hub_notifications WHERE id = ' . $alertId)->fetch() === $snapshot, 'Resolving a link rewrote a stored notification.');

$insertNearAlert->execute([$conversationId, 1, $original, $sentAt]);
$duplicateId = (int) $db->lastInsertId();
messageCheck($messages->legacyNotificationDestination(2, $conversationId, $alertId) === $chatLink, 'An ambiguous legacy alert jumped to a message.');
$db->prepare('DELETE FROM hub_private_messages WHERE id = ?')->execute([$duplicateId]);
$db->prepare('UPDATE hub_message_participants SET left_at = UTC_TIMESTAMP() WHERE conversation_id = ? AND user_id = 2')->execute([$conversationId]);
messageCheck($messages->legacyNotificationDestination(2, $conversationId, $alertId) === $chatLink, 'A former participant could resolve a legacy alert.');
$db->prepare('UPDATE hub_message_participants SET left_at = NULL, cleared_through_message_id = ? WHERE conversation_id = ? AND user_id = 2')->execute([$firstId, $conversationId]);
messageCheck($messages->legacyNotificationDestination(2, $conversationId, $alertId) === $chatLink, 'A legacy link recovered a cleared message.');

$insertNearAlert->execute([$conversationId, 1, '', $sentAt]);
$attachmentId = (int) $db->lastInsertId();
$db->prepare('INSERT INTO hub_private_message_images (message_id, storage_name, purged_at) VALUES (?, ?, ?)')
    ->execute([$attachmentId, 'expired-test-attachment', $notifiedAt]);
$insertAlert = $db->prepare("INSERT INTO hub_notifications (user_id, type, title, message, link_url, actor_user_id, created_at)
    VALUES (2, 'private_message', ?, ?, ?, 1, ?)");
$insertAlert->execute(['New private message from Sender', 'Sent an attachment', $chatLink, $notifiedAt]);
$attachmentAlert = (int) $db->lastInsertId();
messageCheck($messages->legacyNotificationDestination(2, $conversationId, $attachmentAlert) === $chatLink . '&message=' . $attachmentId, 'An older attachment alert failed to locate its message after the file expired.');

$invitePreview = 'New messages in this group will appear in your inbox.';
$insertNearAlert->execute([$conversationId, 1, $invitePreview, $sentAt]);
$insertAlert->execute(['Added to group: Example', $invitePreview, $chatLink, $notifiedAt]);
messageCheck($messages->legacyNotificationDestination(2, $conversationId, (int) $db->lastInsertId()) === $chatLink, 'A group invitation jumped to a message that coincidentally matched its preview.');
echo "Legacy private-message alerts: text and attachment previews, ownership, matching history, ambiguous and cleared fallbacks, and read-only resolution passed.\n";
