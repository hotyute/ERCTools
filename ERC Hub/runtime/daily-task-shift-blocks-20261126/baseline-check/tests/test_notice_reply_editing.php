<?php

declare(strict_types=1);

require __DIR__ . '/test_notice_board_replies.php';
@$db->sqliteCreateFunction('SHA2', static fn (string $body, int $bits): string => hash('sha256', $body), 2);
$db->exec("UPDATE hub_notice_replies SET created_at = '2020-01-01 00:00:00', updated_at = '2020-01-01 00:00:00'");
$before = $db->query('SELECT * FROM hub_notice_replies WHERE id = 1')->fetch();
$notificationsBefore = $db->query('SELECT * FROM hub_notifications ORDER BY id')->fetchAll();
$edited = $repo->editReply(1, 1, "  Corrected author reply\nWith a second line.  ", $author, $before['body']);
check($edited['updated'] && $edited['reply_count'] === 3 && $edited['replies'][0]['can_edit'], 'The author cannot edit their existing reply.');
check($edited['replies'][0]['body'] === "Corrected author reply\nWith a second line.", 'The revised reply was not trimmed and saved.');
$after = $db->query('SELECT * FROM hub_notice_replies WHERE id = 1')->fetch();
check($after['id'] === $before['id'] && $after['created_at'] === $before['created_at'] && $after['updated_at'] !== $before['updated_at'], 'An edit recreated the reply or lost its creation date.');
check($notificationsBefore === $db->query('SELECT * FROM hub_notifications ORDER BY id')->fetchAll(), 'An edit sent a new-reply notification.');
check((int) $db->query('SELECT COUNT(*) FROM hub_notice_reads')->fetchColumn() === 0, 'Editing a reply marked the notice as read.');
check(!$repo->replies(1, 7)['replies'][1]['can_edit'] && $repo->replies(1, 8)['replies'][1]['can_edit'], 'Edit controls were not restricted to the reply’s actual author.');
check(!$repo->editReply(1, 1, $after['body'], $author, $after['body'])['updated'], 'An unchanged save should be a no-op.');
check($after === $db->query('SELECT * FROM hub_notice_replies WHERE id = 1')->fetch(), 'An unchanged save altered the timestamp.');
foreach ([[1, 2, $author + ['can_manage_notices' => true]], [1, 1, ['id' => 9, 'can_manage_notices' => true]],
    [2, 1, $author], [3, 1, $author], [4, 1, $author], [99, 1, $author], [1, 99, $author], [1, 1, ['id' => 7, 'position' => 'Observer']]] as [$noticeId, $replyId, $actor]) {
    try { $repo->editReply($noticeId, $replyId, 'Not permitted', $actor); throw new RuntimeException('An unauthorized edit was accepted.'); }
    catch (InvalidArgumentException) { }
}
foreach (['', '   ', str_repeat('é', 2001)] as $invalid) {
    try { $repo->editReply(1, 1, $invalid, $author); throw new RuntimeException('Invalid reply content was accepted.'); }
    catch (InvalidArgumentException) { }
}
try { $repo->editReply(1, 1, 'Stale edit', $author, $before['body']); throw new RuntimeException('A stale edit overwrote a newer version.'); }
catch (InvalidArgumentException) { }
check($after === $db->query('SELECT * FROM hub_notice_replies WHERE id = 1')->fetch(), 'A rejected edit changed the reply.');
$expired = $db->prepare('INSERT INTO hub_notice_replies (notice_id, author_user_id, body) VALUES (2, 7, ?)');
$expired->execute(['An existing reply on an expired notice']);
$expiredId = (int) $db->lastInsertId();
check($repo->editReply(2, $expiredId, 'A corrected existing reply', $author)['replies'][0]['body'] === 'A corrected existing reply', 'Expiry must close new replies without removing ownership of an existing reply.');
check(!$repo->replies(2, 7)['can_reply'], 'Editing an expired discussion reopened new replies.');
$long = str_repeat('é', 2000);
check($repo->editReply(1, 2, $long, $reader)['replies'][1]['body'] === $long, 'The shared 2,000-character limit must count Unicode characters.');
$db->exec("CREATE TRIGGER reject_reply_update BEFORE UPDATE ON hub_notice_replies BEGIN SELECT RAISE(ABORT, 'Isolated reply save failure'); END");
try { $repo->editReply(1, 1, 'Failure rollback', $author); throw new RuntimeException('The save failure was not triggered.'); }
catch (PDOException) { }
check(!$db->inTransaction() && $after === $db->query('SELECT * FROM hub_notice_replies WHERE id = 1')->fetch(), 'A failed reply edit did not roll back cleanly.');
echo "Notice reply editing: own-only access, unchanged creation/counts/receipts/notifications, Unicode validation, no-op saves, expired discussions, stale versions and rollback passed.\n";
