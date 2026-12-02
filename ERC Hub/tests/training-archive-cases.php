<?php

declare(strict_types=1);

/** Run against the isolated SQLite fixture or connection-private MySQL tables. */
function trainingArchiveCases(PDO $db, ERCHub\TrainingRepository $repo, array $manager): void
{
    $check = static function (bool $condition, string $message): void {
        if (!$condition) throw new RuntimeException($message);
    };
    $rejected = static function (callable $action, string $message): void {
        try { $action(); } catch (InvalidArgumentException|RuntimeException) { return; }
        throw new RuntimeException($message);
    };
    $initial = $repo->adminOverview();
    $ids = array_column(array_filter($initial['staff'], static fn (array $person): bool => $person['user_id'] !== null), 'id', 'user_id');
    $reader = (int) $ids[2];
    $inactive = (int) $ids[5];
    $readerTwo = (int) $ids[3];
    $assignments = $db->query('SELECT * FROM hub_training_assignments ORDER BY id')->fetchAll();
    $readings = $db->query('SELECT * FROM hub_training_completions ORDER BY id')->fetchAll();
    $accounts = $db->query('SELECT * FROM users ORDER BY id')->fetchAll();
    $noPowers = ['id' => 2, 'can_manage_training' => false];
    $rejected(fn () => $repo->setStaffArchived($reader, true, $noPowers), 'Archiving requires Reading List management.');
    $rejected(fn () => $repo->setStaffArchived(999999, true, $manager), 'A missing trainee cannot be archived.');

    $repo->setStaffArchived($reader, true, $manager);
    $repo->setStaffArchived($inactive, true, $manager);
    $archived = $repo->adminOverview();
    $check(count($archived['staff']) === 2 && count($archived['archived_staff']) === 2, 'Active and archived rosters must be separate.');
    $check(count($archived['assignments']) === 2 && count($archived['archived_assignments']) === 3, 'Archived assignments must leave the active management list.');
    $check($archived['stats']['total'] === 2, 'Archived trainees must not inflate active reading totals.');
    $check($repo->forUser(2)['assignments'] === [] && $repo->forUser(5)['assignments'] === [], 'Archived personal readings must be hidden.');
    $saved = array_column($archived['archived_staff'], null, 'id');
    $check($saved[$inactive]['user_id'] === 5 && !$saved[$inactive]['account_active'], 'An inactive account must remain linked while archived.');
    $check($saved[$reader]['archived_by_user_id'] === 1 && $saved[$reader]['archived_at'] !== null, 'Record who archived the trainee and when.');
    $savedAssignments = array_column($archived['archived_assignments'], null, 'id');
    $check($savedAssignments[1]['readings'][0]['date'] === '2026-09-01', 'Archived reading dates must remain viewable to managers.');
    $check($db->query('SELECT * FROM hub_training_assignments ORDER BY id')->fetchAll() === $assignments, 'Archive must preserve assignment IDs, due dates, active flags and links exactly.');
    $check($db->query('SELECT * FROM hub_training_completions ORDER BY id')->fetchAll() === $readings, 'Archive must preserve all reading records exactly.');
    $check($db->query('SELECT * FROM users ORDER BY id')->fetchAll() === $accounts, 'Archive must not modify accounts.');

    $db->exec("UPDATE hub_training_staff SET archived_at = '2026-01-01 12:00:00' WHERE id = " . $reader);
    $repo->setStaffArchived($reader, true, $manager);
    $check($db->query('SELECT archived_at FROM hub_training_staff WHERE id = ' . $reader)->fetchColumn() === '2026-01-01 12:00:00', 'Repeated archive requests must preserve the original stamp.');
    $rejected(fn () => $repo->saveStaff(null, ['name' => 'Reader'], $manager), 'An archived name must remain reserved for restoration.');
    $rejected(fn () => $repo->saveStaff(null, ['name' => 'Duplicate Reader', 'user_id' => 2], $manager), 'An archived account link cannot be reused.');
    $rejected(fn () => $repo->saveStaff($reader, ['user_id' => null], $manager), 'Restore before changing an archived link.');
    $rejected(fn () => $repo->saveAssignment(1, ['active' => false]), 'Archived assignments must be read-only.');
    $rejected(fn () => $repo->recordRead(1, null, 2, false), 'Archived trainees cannot self-record readings.');
    $rejected(fn () => $repo->recordRead(1, null, 1, true), 'Archived trainees cannot receive manager readings.');
    $rejected(fn () => $repo->voidRead(1, 1), 'Archived reading dates cannot be removed.');
    $rejected(fn () => $repo->assignAll([$readerTwo, $reader], null, $manager), 'An archived trainee in Assign All must reject the entire batch.');
    $rejected(fn () => $repo->assign(3, [$reader], null, $manager), 'Archived trainees cannot receive new assignments.');
    $check($db->query('SELECT * FROM hub_training_assignments ORDER BY id')->fetchAll() === $assignments, 'Rejected operations must not change archived or active assignments.');
    $check($db->query('SELECT * FROM hub_training_completions ORDER BY id')->fetchAll() === $readings, 'Rejected operations must not change reading history.');
    $rejected(fn () => $repo->setStaffArchived($reader, false, $noPowers), 'Restoration requires Reading List management.');

    $repo->setStaffArchived($reader, false, $manager);
    $repo->setStaffArchived($inactive, false, $manager);
    $repo->setStaffArchived($reader, false, $manager);
    $restored = $repo->adminOverview();
    $check($restored['archived_staff'] === [] && $restored['archived_assignments'] === [], 'Restoration must remove the archive entry.');
    $check(array_column($restored['staff'], 'id') === array_column($initial['staff'], 'id'), 'Restore must reuse the same trainee identities.');
    $check($restored['assignments'] === $initial['assignments'] && $restored['stats'] === $initial['stats'], 'Restore must reinstate the same assignments and totals.');
    $check(count($repo->forUser(2)['assignments']) === 1, 'Restore must reinstate personal visibility without reactivating inactive assignments.');
    $check($db->query('SELECT * FROM users ORDER BY id')->fetchAll() === $accounts, 'Restoring an inactive-linked trainee must not activate the account.');
    $check((int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn() === 0, 'Archive and restore must not send new assignment notifications.');

    // A legacy backfill must reuse archived identities without making them active.
    $repo->setStaffArchived($reader, true, $manager);
    $db->exec("INSERT INTO hub_training_assignments (item_id, user_id, legacy_staff_name) VALUES (3, 2, 'Reader')");
    $fresh = new ERCHub\TrainingRepository($db, new ERCHub\NotificationRepository($db), new DateTimeZone('Europe/London'), __DIR__ . '/missing-import.json');
    $freshData = $fresh->adminOverview();
    $check(count($freshData['staff']) === 3 && count($freshData['archived_staff']) === 1, 'A fresh request must not recreate archived trainees.');
    $check(count($freshData['archived_assignments']) === 3 && $fresh->forUser(2)['assignments'] === [], 'Legacy backfill must retain archive visibility.');
    $repo->deleteStaff($reader, $manager);
    $rejected(fn () => $repo->setStaffArchived($reader, false, $manager), 'Removed trainees must not be restored via archive.');
}
