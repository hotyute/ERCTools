<?php

declare(strict_types=1);

require __DIR__ . '/test_notice_board_replies.php';

$discussion = $repo->addReply(1, 'A reply to delete', $reader);
$replyId = $discussion['replies'][array_key_last($discussion['replies'])]['id'];
$alertId = (int) $db->query('SELECT MAX(id) FROM hub_notifications')->fetchColumn();
check($repo->markRepliesSeen(1, 9, [$replyId]) === 1, 'The deletion fixture needs a reply receipt.');
$repo->setReplyLike(1, $replyId, true, $author);
check($boardNotice(7)['unread_reply_count'] === 1, 'The deletion fixture needs an unread reply.');
$observer = array_replace($reader, ['position' => 'Observer', 'observer_modules' => ['notices']]);
foreach ([[1, $author + ['can_manage_notices' => true]], [1, $observer], [1, $reader + ['read_only_modules' => ['notices']]],
    [2, $reader], [3, $reader], [4, $reader]] as [$noticeId, $actor]) {
    try { $repo->deleteReply($noticeId, $replyId, $actor); throw new RuntimeException('A forbidden reply deletion succeeded.'); }
    catch (InvalidArgumentException) {}
}

$snapshot = static function () use ($db): array {
    return [
        $db->query('SELECT * FROM hub_notice_replies ORDER BY id')->fetchAll(),
        $db->query('SELECT * FROM hub_notice_reply_reads ORDER BY reply_id, user_id')->fetchAll(),
        $db->query('SELECT * FROM hub_notice_reply_likes ORDER BY reply_id, user_id')->fetchAll(),
        $db->query('SELECT * FROM hub_notifications ORDER BY id')->fetchAll(),
    ];
};
$before = $snapshot();
$db->exec("CREATE TEMP TRIGGER reject_reply_alert_delete BEFORE DELETE ON hub_notifications WHEN OLD.id = $alertId
    BEGIN SELECT RAISE(ABORT, 'Injected reply notification delete failure'); END");
try {
    $repo->deleteReply(1, $replyId, $reader);
    throw new RuntimeException('The reply deletion failure was not triggered.');
} catch (PDOException $error) {
    check(str_contains($error->getMessage(), 'Injected reply notification delete failure')
        && !$db->inTransaction() && $snapshot() === $before, 'The reply, receipt and notification did not roll back together.');
}
$db->exec('DROP TRIGGER reject_reply_alert_delete');

$result = $repo->deleteReply(1, $replyId, $observer + ['observer_write_modules' => ['notices']]);
check($result['reply_count'] === 3 && array_column($result['replies'], 'id') === [1, 2, 3],
    'Deleting one reply altered the surrounding discussion.');
check((int) $db->query("SELECT COUNT(*) FROM hub_notice_reply_reads WHERE reply_id = $replyId")->fetchColumn() === 0,
    'The deleted reply left receipts behind.');
check((int) $db->query("SELECT COUNT(*) FROM hub_notice_reply_likes WHERE reply_id = $replyId")->fetchColumn() === 0,
    'The deleted reply left likes behind.');
check((int) $db->query("SELECT COUNT(*) FROM hub_notifications WHERE id = $alertId")->fetchColumn() === 0
    && (int) $db->query("SELECT COUNT(*) FROM hub_notifications WHERE id = $otherAlert")->fetchColumn() === 1,
    'Deletion must remove only the selected reply’s alert.');
check($boardNotice(7)['unread_reply_count'] === 0 && (int) $db->query('SELECT COUNT(*) FROM hub_notice_reads')->fetchColumn() === 0,
    'Deleting an unread reply left the bubble active or acknowledged the original notice.');
try { $repo->deleteReply(1, $replyId, $reader); throw new RuntimeException('A deleted reply was returned as a successful deletion.'); }
catch (InvalidArgumentException) {}

$db->exec("INSERT INTO hub_notice_replies (notice_id, author_user_id, body) VALUES (2, 7, 'Owned reply on an expired notice')");
$expired = $repo->deleteReply(2, (int) $db->lastInsertId(), $author);
check($expired['expired'] && $expired['reply_count'] === 0 && !$expired['can_reply'],
    'Expiry must allow deleting an owned reply without reopening posting.');

echo "Notice reply deletion, ownership, rollback, unread count and notification cleanup passed.\n";
