<?php

declare(strict_types=1);

require __DIR__ . '/training-staff-fixture.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function rejected(callable $action, string $message): void
{
    try { $action(); } catch (InvalidArgumentException|RuntimeException) { return; }
    throw new RuntimeException($message);
}

[$db, $repo, $admin] = trainingFixture();
$all = $repo->adminOverview();
check(count($all['staff']) === 4 && count($all['assignments']) === 5, 'Existing identities and manual assignments must backfill once.');
check((int) $db->query('SELECT COUNT(*) FROM hub_training_assignments WHERE staff_id IS NULL')->fetchColumn() === 0, 'Every old assignment needs a stable roster identity.');
$staffFor = static fn (?int $userId): array => current(array_filter($repo->adminOverview()['staff'], static fn (array $person): bool => $person['user_id'] === $userId));
$reader = $staffFor(2)['id'];
$readerTwo = $staffFor(3)['id'];
$former = $staffFor(null)['id'];
$inactive = $staffFor(5)['id'];
$original = $db->query('SELECT * FROM hub_training_assignments WHERE staff_id = ' . $reader . ' ORDER BY id')->fetchAll();
$completions = $db->query('SELECT * FROM hub_training_completions ORDER BY id')->fetchAll();

$count = $repo->assignAll([$reader, $readerTwo, $reader], '2027-03-01', $admin);
check($count === 3, 'Assign All must add only each selected trainee’s missing active materials.');
check($db->query('SELECT * FROM hub_training_assignments WHERE id IN (1,2) ORDER BY id')->fetchAll() === $original, 'Bulk assignment must not reset due dates or reactivate inactive assignments.');
check($db->query('SELECT * FROM hub_training_completions ORDER BY id')->fetchAll() === $completions, 'Assign All must not touch reading dates.');
check((int) $db->query('SELECT COUNT(*) FROM hub_training_assignments WHERE item_id = 4')->fetchColumn() === 0, 'Inactive materials must not be assigned.');
check((int) $db->query('SELECT COUNT(*) FROM hub_training_assignments WHERE staff_id = ' . $former)->fetchColumn() === 1, 'Unselected trainees must be untouched.');
check((int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn() === 2, 'Bulk assignment should send one notification per changed linked trainee.');
check($repo->assignAll([$reader, $readerTwo], '2030-12-31', $admin) === 0, 'Assign All must be idempotent.');
check((int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn() === 2, 'A no-op must not send notifications.');
check($repo->assignAll([$former], null, $admin) === 2, 'Unlinked trainees also need assignments.');
check((int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn() === 2, 'Do not notify an unrelated account for unlinked staff.');

$before = $db->query('SELECT * FROM hub_training_assignments ORDER BY id')->fetchAll();
foreach ([[], [0], [-1], ['abc'], [$reader, 10000], [$reader, $inactive]] as $ids) {
    rejected(fn () => $repo->assignAll($ids, null, $admin), 'Invalid or inactive selections must fail.');
    check($db->query('SELECT * FROM hub_training_assignments ORDER BY id')->fetchAll() === $before, 'Invalid batches must make no partial changes.');
}
rejected(fn () => $repo->assignAll([$reader], '2027-02-31', $admin), 'Invalid due dates must be rejected.');
rejected(fn () => $repo->assign(4, [$reader], null, $admin), 'Inactive material cannot be assigned singly either.');
check($repo->assign(2, [$reader], null, $admin) === 1, 'Single assignment must still explicitly reactivate existing assignments.');
check($db->query('SELECT active, due_on FROM hub_training_assignments WHERE id = 2')->fetch() === ['active' => 1, 'due_on' => '2027-01-01'], 'Single reactivation must preserve the previous date when none is supplied.');

$new = $repo->saveStaff(null, ['name' => ' New Trainee ', 'user_id' => 4], $admin);
check($staffFor(4)['id'] === $new && $staffFor(4)['name'] === 'New Trainee', 'Add a trainee before they have any assignments.');
rejected(fn () => $repo->saveStaff(null, ['name' => 'new trainee'], $admin), 'Names must be case-insensitively unique.');
rejected(fn () => $repo->saveStaff(null, ['name' => 'Other', 'user_id' => 4], $admin), 'An account must not link to two trainees.');
rejected(fn () => $repo->saveStaff($new, ['name' => 'Reader'], $admin), 'Renaming must not collide with another trainee.');
rejected(fn () => $repo->saveStaff($new, ['user_id' => 5], $admin), 'New links to inactive accounts are invalid.');
rejected(fn () => $repo->saveStaff($new, ['user_id' => [4]], $admin), 'Malformed account values are invalid.');
rejected(fn () => $repo->saveStaff($new, ['name' => str_repeat('x', 121)], $admin), 'Long names are invalid.');
$repo->saveStaff($new, ['name' => 'Renamed Trainee'], $admin);
check($staffFor(4)['name'] === 'Renamed Trainee', 'Inline rename should preserve the separate account link.');
$repo->saveStaff($inactive, ['name' => 'Inactive Renamed'], $admin);

$repo->saveStaff($reader, ['user_id' => null], $admin);
check($repo->forUser(2)['assignments'] === [], 'Unlinking must immediately remove personal visibility.');
check(count(array_filter($repo->adminOverview()['assignments'], static fn (array $row): bool => $row['staff_id'] === $reader)) === 3, 'Unlinking must preserve all assignments for the manager.');
$repo->saveStaff($reader, ['name' => 'Reader Edited', 'user_id' => 6], $admin);
check(count($repo->forUser(6)['assignments']) === 3 && $repo->forUser(6)['assignments'][0]['readings'][0]['date'] === '2026-09-01', 'Relinking must expose the same history, not copies.');
rejected(fn () => $repo->recordRead(1, null, 2, false), 'A former linked account must not record readings.');
$repo->recordRead(1, null, 6, false);

// An injected DB failure must roll back the entire batch and notifications.
$db->exec("CREATE TRIGGER reject_third_material BEFORE INSERT ON hub_training_assignments WHEN NEW.item_id = 3 BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
$beforeFailure = (int) $db->query('SELECT COUNT(*) FROM hub_training_assignments')->fetchColumn();
$beforeNotifications = (int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn();
try { $repo->assignAll([$new], null, $admin); throw new RuntimeException('Batch should have failed.'); } catch (PDOException) {}
check((int) $db->query('SELECT COUNT(*) FROM hub_training_assignments')->fetchColumn() === $beforeFailure, 'Failed batches must roll back earlier inserts.');
check((int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn() === $beforeNotifications, 'Failed batches must not send notifications.');
$db->exec('DROP TRIGGER reject_third_material');

$readingCount = (int) $db->query('SELECT COUNT(*) FROM hub_training_completions')->fetchColumn();
$repo->deleteStaff($reader, $admin);
check($repo->forUser(6)['assignments'] === [], 'Removed trainees must no longer have personal visibility.');
check(count(array_filter($repo->adminOverview()['staff'], static fn (array $person): bool => $person['id'] === $reader)) === 0, 'Removed trainees disappear from the roster.');
check((int) $db->query('SELECT COUNT(*) FROM hub_training_completions')->fetchColumn() === $readingCount, 'Removal must retain dated completion history.');
check((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 6, 'Removing staff must never delete Hub accounts.');
rejected(fn () => $repo->assignAll([$reader], null, $admin), 'Archived trainees cannot receive assignments.');
rejected(fn () => $repo->saveStaff($reader, ['name' => 'Resurrect'], $admin), 'Archived trainees cannot be silently resurrected.');
rejected(fn () => $repo->saveAssignment(1, ['active' => true]), 'Archived assignments cannot be reactivated.');
rejected(fn () => $repo->recordRead(1, null, 1, true), 'Archived assignments cannot receive new readings.');
$fresh = new ERCHub\TrainingRepository($db, new ERCHub\NotificationRepository($db), new DateTimeZone('Europe/London'), __DIR__ . '/missing.json');
check(count($fresh->adminOverview()['staff']) === 4, 'A fresh request must not reseed removed staff.');
check($repo->saveStaff(null, ['name' => 'Reader Edited', 'user_id' => 6], $admin) !== $reader, 'An archived name/account can be added afresh without inheriting old dates.');
$noPowers = ['id' => 2, 'can_manage_training' => false];
rejected(fn () => $repo->saveStaff(null, ['name' => 'Forbidden'], $noPowers), 'Staff management requires the Training power.');
rejected(fn () => $repo->deleteStaff($new, $noPowers), 'Removal requires the Training power.');
rejected(fn () => $repo->assignAll([$new], null, $noPowers), 'Assignment requires the Training power.');

// Exercise the actual import and roster backfill together, including retries.
$import = dirname(__DIR__) . '/database/imports/training-reading-list-2026.json';
[$importDb, $importRepo] = trainingFixture(false, $import);
$imported = $importRepo->adminOverview();
$payload = json_decode(file_get_contents($import), true, flags: JSON_THROW_ON_ERROR);
$expectedAssignments = array_sum(array_map(static fn (array $item): int => count($item['assignments']), $payload['items']));
check(count($imported['assignments']) === $expectedAssignments, 'Roster migration must preserve every imported assignment.');
check(count($importRepo->adminOverview()['assignments']) === $expectedAssignments, 'Import and migration retries must not duplicate assignments.');
echo "Reading List roster CRUD, backfill, personal visibility, missing-only assignment, notifications, permissions, and rollback passed.\n";
