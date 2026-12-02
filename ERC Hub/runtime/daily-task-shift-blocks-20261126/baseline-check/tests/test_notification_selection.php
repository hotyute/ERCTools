<?php

declare(strict_types=1);

require __DIR__ . '/test_notification_delete_all.php';

$first = $repo->create(1, 'custom_reminder', 'Selected first', 'Keep the underlying reminder.', '/rota');
$second = $repo->create(1, 'custom_reminder', 'Selected second', 'Read and unread can be selected.', '/rota');
$third = $repo->create(1, 'private_message', 'Not selected', 'This must remain.', '/messages');
$otherId = (int) $otherInbox[0]['id'];
$before = $live->revision('notifications-1');
deleteAllCheck($repo->deleteSelectedForUser(1, [$first, (string) $second, $first, $otherId]) === 2, 'Selected deletion must deduplicate IDs and delete only owned selections.');
deleteAllCheck(array_column($repo->listForUser(1), 'id') === [$third], 'Selected deletion removed an unselected notification.');
deleteAllCheck($live->revision('notifications-1') === $before + 1, 'Selected deletion must send one shared live update.');
deleteAllCheck($otherInbox === $db->query('SELECT * FROM hub_notifications WHERE user_id = 2 ORDER BY id')->fetchAll(), 'Selected deletion changed another account’s inbox.');

foreach ([[], [0], [-1], [true], [1.5], [[]], ['1 OR 1=1'], ['id' => $third], array_fill(0, 101, $third)] as $invalid) {
    try {
        $repo->deleteSelectedForUser(1, $invalid);
        throw new RuntimeException('Invalid notification selections must not be accepted or fall back to deleting all.');
    } catch (InvalidArgumentException) { }
    deleteAllCheck(array_column($repo->listForUser(1), 'id') === [$third], 'An invalid selection changed the inbox.');
}
$before = $live->revision('notifications-1');
deleteAllCheck($repo->deleteSelectedForUser(1, [$otherId, $first]) === 0 && $live->revision('notifications-1') === $before, 'Removed or foreign selections must be an idempotent no-op.');
deleteAllCheck($repo->markRead(1, [$third, $otherId]) === 1, 'Mark selected read did not restrict itself to this account.');
deleteAllCheck($repo->listForUser(1)[0]['is_read'] && $otherInbox === $db->query('SELECT * FROM hub_notifications WHERE user_id = 2 ORDER BY id')->fetchAll(), 'Mark selected read changed another account or failed to mark the selected row.');
$before = $live->revision('notifications-1');
deleteAllCheck($repo->markRead(1, [$third]) === 0 && $live->revision('notifications-1') === $before, 'Reading an already-read selection must not send duplicate updates.');

$db->beginTransaction();
deleteAllCheck($repo->deleteSelectedForUser(1, [$third]) === 1 && $db->inTransaction(), 'Selected deletion committed the caller’s transaction.');
$db->rollBack();
deleteAllCheck(array_column($repo->listForUser(1), 'id') === [$third] && $live->revision('notifications-1') === $before, 'A caller rollback did not restore selected notifications.');
$db->exec("CREATE TRIGGER reject_selected_refresh BEFORE UPDATE ON hub_live_revisions WHEN NEW.channel = 'notifications-1'
    BEGIN SELECT RAISE(ABORT, 'Isolated selection live failure'); END");
try {
    $repo->deleteSelectedForUser(1, [$third]);
    throw new RuntimeException('The selected live-update failure was not triggered.');
} catch (PDOException) { }
deleteAllCheck(array_column($repo->listForUser(1), 'id') === [$third] && $live->revision('notifications-1') === $before && !$db->inTransaction(), 'Selected deletion did not roll back on a live-update failure.');
$db->exec('DROP TRIGGER reject_selected_refresh');

echo "Notification selection: owned subsets, unselected/other accounts retained, strict ID validation, no empty-selection delete-all, read actions, shared live updates and rollback passed.\n";
