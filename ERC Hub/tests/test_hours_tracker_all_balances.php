<?php

declare(strict_types=1);

require __DIR__ . '/test_hours_tracker_adjustments.php';
require_once dirname(__DIR__) . '/src/EmployeeShiftRepository.php';

use ERCHub\EmployeeShiftRepository;
use ERCHub\HoursTrackerRepository;
use ERCHub\NotificationRepository;

function allHoursCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

allHoursCheck($adminHours['can_view_all_balances'] && count($adminHours['all_balances']) === 2, 'Administrators cannot view all current balances.');
allHoursCheck(!$aliceHours['can_view_all_balances'] && $aliceHours['all_balances'] === [], 'An ordinary account received other people’s balances.');
allHoursCheck($adminHours['all_scheduled_entries'] === [] && $aliceHours['all_scheduled_entries'] === [], 'An unscheduled ledger returned scheduled balances.');
$manager = ['id' => 3, 'position' => 'ERC', 'can_manage_leave_balances' => true];
$managerHours = $repo->overview($manager);
$db->exec('CREATE TABLE hub_employee_shifts (user_id INTEGER PRIMARY KEY, shift_code TEXT)');
$db->exec("INSERT INTO hub_employee_shifts VALUES (2, 'office'), (3, 'shift')");
$withShiftUnits = new HoursTrackerRepository($db, new NotificationRepository($db), 'Europe/London',
    employeeShifts: new EmployeeShiftRepository($db));
allHoursCheck($withShiftUnits->overview($alice)['shift_unit_minutes'] === [2 => 540], 'A personal view only needs the user’s own shift length.');
allHoursCheck($withShiftUnits->overview($manager)['shift_unit_minutes'] == [2 => 540, 3 => 720],
    'All Balances should use the current duration for each assigned account.');
$db->exec("UPDATE hub_employee_shifts SET shift_code = 'shift' WHERE user_id = 2");
allHoursCheck($withShiftUnits->overview($alice)['shift_unit_minutes'] === [2 => 720], 'Hours should reflect an updated shift assignment.');
allHoursCheck($managerHours['can_view_all_balances'] && $managerHours['all_balances'] === $adminHours['all_balances'], 'Leave-balance managers cannot view the same totals as administrators.');
allHoursCheck(!$managerHours['can_review'] && $managerHours['review'] === [] && $managerHours['adjustments'] === []
    && $managerHours['all_people'] === [] && $managerHours['admin_balances'] === [], 'Read-only balance access exposed administrator controls or audit data.');
allHoursCheck(!HoursTrackerRepository::canViewAllBalances(['position' => 'Observer', 'can_manage_leave_balances' => true]), 'An Observer inherited all-account balance access.');
foreach (['adjust', 'review'] as $action) {
    try {
        if ($action === 'adjust') $repo->adjust($manager, [
            'creditor_user_id' => 2, 'direction' => 'add', 'minutes' => 60,
            'occurred_on' => $today, 'reason' => 'Not authorised',
        ]);
        else $repo->review($claim['id'], 'approved', '', $manager);
        throw new LogicException('All Balances granted administrator ' . $action . ' permissions.');
    } catch (InvalidArgumentException) { }
}

$pending = $repo->create($alice, ['relationship' => 'company_owes_me', 'entry_type' => 'earned', 'minutes' => 60,
    'occurred_on' => $today, 'note' => 'Awaiting approval']);
allHoursCheck($repo->overview($manager)['all_balances'] === $adminHours['all_balances'], 'All Balances counted an unapproved entry.');

// Stable identities are essential when names match or a legacy negative total reverses a debt.
$db->exec("INSERT INTO users VALUES (4, 'same1', 'Same Name', 1, 'ERC'), (5, 'same2', 'Same Name', 1, 'ERC')");
$insert = $db->prepare("INSERT INTO hub_leave_hours_entries
    (creditor_user_id, debtor_user_id, entry_type, minutes, occurred_on, note, status, submitted_by_user_id)
    VALUES (?, ?, ?, ?, ?, 'Legacy ledger fixture', 'approved', 1)");
$insert->execute([4, null, 'earned', 45, $today]);
$insert->execute([5, null, 'earned', 75, $today]);
$insert->execute([3, null, 'repaid', 15, $today]);
$all = $repo->overview($manager)['all_balances'];
$names = array_values(array_filter($all, static fn (array $item): bool => $item['creditor_name'] === 'Same Name'));
allHoursCheck(count($names) === 2 && count(array_unique(array_column($names, 'creditor_user_id'))) === 2, 'Identically named people lost their separate grouping identities.');
$reversed = array_values(array_filter($all, static fn (array $item): bool => $item['creditor_user_id'] === null));
allHoursCheck(count($reversed) === 1 && $reversed[0]['is_reversed'] === true && $reversed[0]['creditor_name'] === 'Company'
    && $reversed[0]['debtor_user_id'] === 3 && $reversed[0]['debtor_name'] === 'Bob' && $reversed[0]['minutes'] === 15, 'A negative legacy total grouped the wrong person as owed.');
allHoursCheck(count(array_filter($all, static fn (array $item): bool => $item['is_reversed'])) === 1, 'Only reversed balances should reverse the sign of scheduled changes.');

$db->exec("INSERT INTO users VALUES (6, 'future', 'Future Only', 1, 'ERC')");
$futureDate = (new DateTimeImmutable($today))->modify('+2 days')->format('Y-m-d');
$future = $repo->adjust($admin, ['creditor_user_id' => 6, 'direction' => 'add', 'minutes' => 45,
    'occurred_on' => $futureDate, 'reason' => 'Private adjustment audit explanation']);
$reduction = $repo->adjust($admin, ['creditor_user_id' => 2, 'debtor_user_id' => 3, 'direction' => 'remove', 'minutes' => 15,
    'occurred_on' => $futureDate, 'reason' => 'Future reduction']);
$repayment = $repo->create($alice, ['relationship' => 'colleague_owes_me', 'counterparty_id' => 3, 'entry_type' => 'repaid', 'minutes' => 30,
    'occurred_on' => $futureDate, 'note' => 'Future repayment']);
$repo->review($repayment['id'], 'approved', 'Private review note', $admin);
$repo->create($alice, ['relationship' => 'company_owes_me', 'entry_type' => 'earned', 'minutes' => 60,
    'occurred_on' => $futureDate, 'note' => 'Unapproved future claim']);
$managerScheduled = $repo->overview($manager);
allHoursCheck($managerScheduled['all_balances'] === $all, 'Displaying scheduled entries altered the current balances.');
allHoursCheck(array_column($managerScheduled['all_scheduled_entries'], 'id') === [$future['id'], $reduction['id'], $repayment['id']], 'Scheduled balance summaries missed approved additions, reductions or repayments, or included pending hours.');
$futureSummary = $managerScheduled['all_scheduled_entries'][0];
allHoursCheck($futureSummary['creditor_user_id'] === 6 && $futureSummary['creditor_name'] === 'Future Only'
    && $futureSummary['debtor_user_id'] === null && $futureSummary['debtor_name'] === 'Company'
    && $futureSummary['occurred_on'] === $futureDate && $futureSummary['minutes'] === 45 && $futureSummary['awaiting_reply'] === false,
    'An account with only future hours did not receive a usable scheduled summary.');
allHoursCheck(array_diff(array_keys($futureSummary), ['id', 'creditor_user_id', 'debtor_user_id', 'entry_type', 'minutes', 'occurred_on',
    'creditor_name', 'debtor_name', 'awaiting_reply']) === [], 'Read-only scheduled balances exposed private notes or audit fields.');
allHoursCheck($repo->overview($admin)['all_scheduled_entries'] === $managerScheduled['all_scheduled_entries'], 'Administrators and balance viewers received different scheduled summaries.');
allHoursCheck($repo->overview($alice)['all_scheduled_entries'] === []
    && $repo->overview(['id' => 3, 'position' => 'Observer', 'can_manage_leave_balances' => true])['all_scheduled_entries'] === [], 'An account without All Balances permission received other people’s schedules.');

// Account inactivity is a display rule, including either side of a debt and
// negative legacy totals. It must never rewrite the underlying hours ledger.
$beforeInactive = $repo->overview($admin);
$ledgerSnapshot = $db->query('SELECT * FROM hub_leave_hours_entries ORDER BY id')->fetchAll();
$historySnapshot = $repo->overview($alice)['entries'];
$db->exec('UPDATE users SET active = 0 WHERE id IN (2, 5, 6)');
$hidden = $repo->overview($admin);
$withoutPeople = static fn (array $rows, array $ids): array => array_values(array_filter($rows,
    static fn (array $row): bool => !in_array($row['creditor_user_id'], $ids, true) && !in_array($row['debtor_user_id'], $ids, true)));
foreach (['all_balances', 'admin_balances', 'all_scheduled_entries'] as $key) {
    allHoursCheck($hidden[$key] === $withoutPeople($beforeInactive[$key], [2, 5, 6]), 'Inactive creditors or scheduled-only accounts appeared in ' . $key . '.');
}
allHoursCheck($repo->overview($alice)['balances'] === [] && $repo->overview($alice)['owed_to_me_minutes'] === 0,
    'An inactive account still received personal balance summaries.');
allHoursCheck(count(array_filter($repo->overview($manager)['balances'], static fn (array $row): bool => $row['person'] === 'Alice')) === 0,
    'An inactive colleague appeared in an active account’s personal balances.');
allHoursCheck($repo->overview($alice)['entries'] === $historySnapshot && $hidden['adjustments'] === $beforeInactive['adjustments']
    && $hidden['audit_trail'] === $beforeInactive['audit_trail'], 'Account inactivity hid or changed historical entries or audit records.');
allHoursCheck($db->query('SELECT * FROM hub_leave_hours_entries ORDER BY id')->fetchAll() === $ledgerSnapshot,
    'Hiding inactive accounts changed the stored ledger.');
$db->exec('UPDATE users SET active = 1 WHERE id IN (2, 5, 6)');
foreach (['all_balances', 'admin_balances', 'all_scheduled_entries'] as $key) {
    allHoursCheck($repo->overview($admin)[$key] === $beforeInactive[$key], 'Reactivating accounts did not restore their original ' . $key . '.');
}

// Bob is a debtor to Alice and has a negative company balance. Check both the
// original debtor and the reversed creditor/debtor presentation independently.
$db->exec('UPDATE users SET active = 0 WHERE id = 3');
$inactiveDebtor = $repo->overview($admin);
foreach (['all_balances', 'admin_balances', 'all_scheduled_entries'] as $key) {
    allHoursCheck($inactiveDebtor[$key] === $withoutPeople($beforeInactive[$key], [3]), 'Inactive debtors or reversed negative balances appeared in ' . $key . '.');
}
allHoursCheck($repo->overview($alice)['balances'] === [] && $repo->overview($alice)['entries'] === $historySnapshot,
    'Inactive debtors must leave balance summaries while remaining in personal history.');
$db->exec('UPDATE users SET active = 1 WHERE id = 3');
allHoursCheck($repo->overview($admin)['all_balances'] === $beforeInactive['all_balances'], 'Restoring an inactive debtor changed their hours.');
allHoursCheck($db->query('SELECT * FROM hub_leave_hours_entries ORDER BY id')->fetchAll() === $ledgerSnapshot, 'Filtering or reactivation modified the stored ledger.');

echo "Hours Tracker All Balances permissions, active-account filtering, preserved history, current/scheduled separation and grouping identities passed.\n";
