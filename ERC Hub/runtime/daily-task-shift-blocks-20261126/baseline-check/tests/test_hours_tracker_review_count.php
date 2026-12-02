<?php

declare(strict_types=1);

ob_start();
require __DIR__ . '/test_hours_tracker_adjustments.php';
ob_end_clean();

function queueCheck(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }

$before = $repo->reviewCount($admin);
queueCheck($before === $repo->overview($admin)['review_count'], 'The page and popup must use the same approval count.');
$insert = $db->prepare("INSERT INTO hub_leave_hours_entries (creditor_user_id, entry_type, minutes, occurred_on, note, status, submitted_by_user_id) VALUES (2, 'earned', 60, ?, 'Approval badge fixture', 'pending', 2)");
for ($index = 0; $index < 151; $index++) $insert->execute([date('Y-m-d')]);
$lastId = (int) $db->lastInsertId();
$expected = $before + 151;
queueCheck($repo->reviewCount($admin) === $expected, 'The count must include the whole queue, not the visible review slice.');
$overview = $repo->overview($admin);
queueCheck($overview['review_count'] === $expected && count($overview['review']) === 150, 'Popup pagination must not truncate the badge total.');
$repo->review($lastId, 'approved', '', $admin);
queueCheck($repo->reviewCount($admin) === $expected - 1, 'Approving an entry must immediately reduce the shared count.');
$db->exec("INSERT INTO hub_leave_hours_entries (creditor_user_id, entry_type, minutes, occurred_on, note, status, submitted_by_user_id)
    VALUES (2, 'rota_extra', 60, '2026-10-07', 'Unlinked rota entry must not count', 'pending', 2)");
queueCheck($repo->reviewCount($admin) === $expected - 1, 'Inactive or unlinked rota-hours records must not inflate the actionable queue.');
queueCheck($repo->reviewCount($alice) === 0, 'Ordinary users must not see the company approval queue.');
queueCheck($repo->reviewCount($alice + ['can_manage_leave_balances' => true]) === 0, 'Balance viewing powers do not grant hours approval access.');
queueCheck($repo->reviewCount(['id' => 2, 'position' => 'Observer']) === 0, 'Observers must not see approval totals.');
$emptyDb = new PDO('sqlite::memory:');
$guarded = new ERCHub\HoursTrackerRepository($emptyDb, new ERCHub\NotificationRepository($emptyDb), 'Europe/London');
queueCheck($guarded->reviewCount($alice) === 0, 'Non-administrator page rendering must not even query the private queue.');
echo "Hours Tracker approval count: shared page/popup totals, full queue, approvals, invalid rota links and administrator-only access passed.\n";
