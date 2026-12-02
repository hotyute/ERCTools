<?php

declare(strict_types=1);

// Reuse the isolated ledger, account and permission checks from the existing test.
require __DIR__ . '/test_hours_tracker_adjustments.php';

use ERCHub\HoursTrackerRepository;
use ERCHub\NotificationRepository;

$clockNow = (new DateTimeImmutable('today', new DateTimeZone('Europe/London')))->modify('+7 days')->setTime(11, 45);
$base = $clockNow->setTime(0, 0);
$dayOne = $base->modify('+1 day')->format('Y-m-d');
$dayTwo = $base->modify('+2 days')->format('Y-m-d');
$dayThree = $base->modify('+3 days')->format('Y-m-d');
$dayFour = $base->modify('+4 days')->format('Y-m-d');
$scheduled = new HoursTrackerRepository($db, new NotificationRepository($db), 'Europe/London', static function () use (&$clockNow): DateTimeImmutable { return $clockNow; });

function hoursCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function rejectsHours(Closure $operation, string $message): void
{
    try { $operation(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException($message);
}
function companyBalance(HoursTrackerRepository $repository, array $actor): int
{
    foreach ($repository->overview($actor)['balances'] as $balance) {
        if ($balance['company']) return $balance['direction'] === 'owed_to_me' ? $balance['minutes'] : -$balance['minutes'];
    }
    return 0;
}

$futureAdd = $scheduled->adjust($admin, [
    'creditor_user_id' => 2, 'direction' => 'add', 'minutes' => 90,
    'occurred_on' => $dayOne, 'reason' => 'Future company cover',
]);
hoursCheck($futureAdd['status'] === 'approved' && $futureAdd['is_scheduled'], 'A future administrator adjustment should be approved but scheduled.');
hoursCheck(companyBalance($scheduled, $alice) === 0, 'Future approved hours were counted before their effective date.');
hoursCheck(count(array_filter($scheduled->overview($admin)['admin_balances'], static fn (array $item): bool => $item['creditor_user_id'] === 2 && $item['debtor_user_id'] === null)) === 0, 'Future hours appeared in current administrator totals.');
hoursCheck(count(array_filter($scheduled->overview($admin)['all_balances'], static fn (array $item): bool => $item['creditor_user_id'] === 2 && $item['debtor_user_id'] === null)) === 0, 'All Balances counted scheduled hours early.');
hoursCheck(array_column($scheduled->overview($admin)['all_scheduled_entries'], 'id') === [$futureAdd['id']], 'All Balances did not list the approved future adjustment separately.');
$scheduled->adjust($admin, [
    'creditor_user_id' => 2, 'direction' => 'remove', 'minutes' => 1,
    'occurred_on' => $base->format('Y-m-d'), 'reason' => 'Spend future hours now',
]);
hoursCheck(companyBalance($scheduled, $alice) === -1, 'An immediate deduction should create debt, not apply future credits early.');
$scheduled->adjust($admin, ['creditor_user_id' => 2, 'direction' => 'add', 'minutes' => 1,
    'occurred_on' => $base->format('Y-m-d'), 'reason' => 'Restore the current baseline']);

$futureClaim = $scheduled->create($alice, [
    'relationship' => 'company_owes_me', 'entry_type' => 'earned', 'minutes' => 60,
    'occurred_on' => $dayOne, 'note' => 'Future claim awaiting approval',
]);
hoursCheck($futureClaim['status'] === 'pending', 'Scheduling bypassed administrator approval.');
hoursCheck(array_column($scheduled->overview($admin)['all_scheduled_entries'], 'id') === [$futureAdd['id']], 'All Balances treated a pending future claim as scheduled approved hours.');
rejectsHours(fn () => $scheduled->create($alice, [
    'relationship' => 'company_owes_me', 'entry_type' => 'repaid', 'minutes' => 100,
    'occurred_on' => $dayOne, 'note' => 'Cannot repay an unapproved claim',
]), 'A pending future credit funded a repayment.');
$clockNow = $base->modify('+1 day')->modify('-1 second');
hoursCheck(companyBalance($scheduled, $alice) === 0, 'Hours applied before midnight in the Hub timezone.');
$clockNow = $base->modify('+1 day');
hoursCheck(companyBalance($scheduled, $alice) === 90, 'Approved scheduled hours did not apply on their effective date.');
$allCompany = array_values(array_filter($scheduled->overview($admin)['all_balances'], static fn (array $item): bool => $item['creditor_user_id'] === 2 && $item['debtor_user_id'] === null));
hoursCheck(count($allCompany) === 1 && $allCompany[0]['minutes'] === 90, 'All Balances did not apply due hours using the shared calculation.');
hoursCheck($scheduled->overview($admin)['all_scheduled_entries'] === [], 'Due hours remained in the Scheduled section instead of moving into current balances.');
$effectiveEntry = array_values(array_filter($scheduled->overview($alice)['entries'], static fn (array $item): bool => $item['id'] === $futureAdd['id']))[0];
hoursCheck(!$effectiveEntry['is_scheduled'], 'An effective entry still showed Scheduled.');
$approvedClaim = $scheduled->review($futureClaim['id'], 'approved', '', $admin);
hoursCheck(!$approvedClaim['is_scheduled'] && companyBalance($scheduled, $alice) === 150, 'A due claim did not count after administrator approval.');

$futureRemove = $scheduled->adjust($admin, [
    'creditor_user_id' => 2, 'direction' => 'remove', 'minutes' => 30,
    'occurred_on' => $dayTwo, 'reason' => 'Future company reduction',
]);
hoursCheck($futureRemove['is_scheduled'] && companyBalance($scheduled, $alice) === 150, 'A scheduled reduction changed the current balance.');
$futureRepayment = $scheduled->create($alice, [
    'relationship' => 'company_owes_me', 'entry_type' => 'repaid', 'minutes' => 120,
    'occurred_on' => $dayTwo, 'note' => 'Repay the remaining hours tomorrow',
]);
$scheduled->adjust($admin, [
    'creditor_user_id' => 2, 'direction' => 'remove', 'minutes' => 1,
    'occurred_on' => $dayOne, 'reason' => 'Would leave the scheduled repayment uncovered',
]);
hoursCheck(companyBalance($scheduled, $alice) === 149, 'Administrator reductions must allow a later balance to become negative.');
$scheduled->adjust($admin, ['creditor_user_id' => 2, 'direction' => 'add', 'minutes' => 1,
    'occurred_on' => $dayOne, 'reason' => 'Restore the scheduled-repayment baseline']);
hoursCheck($scheduled->review($futureRepayment['id'], 'approved', '', $admin)['is_scheduled'], 'Approval applied a future repayment early, or counted its reservation twice.');
hoursCheck(companyBalance($scheduled, $alice) === 150, 'A future repayment changed current totals.');
hoursCheck(array_column($scheduled->overview($admin)['all_scheduled_entries'], 'id') === [$futureRemove['id'], $futureRepayment['id']], 'All Balances did not show approved future reductions and repayments separately.');
$notificationCount = (int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn();
$entryCount = (int) $db->query('SELECT COUNT(*) FROM hub_leave_hours_entries')->fetchColumn();
$clockNow = $base->modify('+2 days');
hoursCheck(companyBalance($scheduled, $alice) === 0, 'Scheduled company reductions and repayments did not apply on their effective date.');
hoursCheck(companyBalance($scheduled, $alice) === 0, 'Refreshing applied scheduled hours more than once.');
hoursCheck($scheduled->overview($admin)['all_scheduled_entries'] === [], 'Applied reductions or repayments still appeared as scheduled.');
hoursCheck((int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn() === $notificationCount
    && (int) $db->query('SELECT COUNT(*) FROM hub_leave_hours_entries')->fetchColumn() === $entryCount, 'Effective-date calculation created duplicate ledger entries or notifications.');

// Future credits may fund later repayments, but not earlier withdrawals.
$clockNow = $base;
$scheduled->adjust($admin, ['creditor_user_id' => 2, 'debtor_user_id' => 3, 'direction' => 'add', 'minutes' => 60, 'occurred_on' => $dayThree, 'reason' => 'Future colleague cover']);
$repayment = $scheduled->create($alice, ['relationship' => 'colleague_owes_me', 'counterparty_id' => 3, 'entry_type' => 'repaid', 'minutes' => 120, 'occurred_on' => $dayFour, 'note' => 'Scheduled after the additional hours']);
$scheduled->review($repayment['id'], 'approved', '', $admin);
$scheduled->adjust($admin, ['creditor_user_id' => 2, 'debtor_user_id' => 3, 'direction' => 'remove', 'minutes' => 46, 'occurred_on' => $base->format('Y-m-d'), 'reason' => 'Allow a later negative balance']);
$scheduled->adjust($admin, ['creditor_user_id' => 2, 'debtor_user_id' => 3, 'direction' => 'add', 'minutes' => 46, 'occurred_on' => $base->format('Y-m-d'), 'reason' => 'Restore the baseline']);
$scheduled->adjust($admin, ['creditor_user_id' => 2, 'debtor_user_id' => 3, 'direction' => 'remove', 'minutes' => 45, 'occurred_on' => $base->format('Y-m-d'), 'reason' => 'Only uncommitted hours']);
hoursCheck($scheduled->overview($alice)['owed_to_me_minutes'] === 60, 'Current totals include future credits or exclude current corrections.');
$clockNow = $base->modify('+3 days');
hoursCheck($scheduled->overview($alice)['owed_to_me_minutes'] === 120, 'The later colleague credit did not become effective.');
$clockNow = $base->modify('+4 days');
hoursCheck($scheduled->overview($alice)['owed_to_me_minutes'] === 0, 'The later colleague repayment did not become effective.');

foreach (['not a date', '2027-02-31', '2027-01-01' . "\0", $base->modify('-6 years')->format('Y-m-d')] as $invalidDate) {
    rejectsHours(fn () => $scheduled->adjust($admin, ['creditor_user_id' => 2, 'direction' => 'add', 'minutes' => 1, 'occurred_on' => $invalidDate, 'reason' => 'Invalid date test']), 'An invalid effective date was accepted.');
}
foreach (['2027-03-28' => 23, '2027-10-31' => 25] as $date => $dayHours) {
    $clockNow = new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('Europe/London'));
    $overview = $scheduled->overview($alice);
    hoursCheck($overview['today'] === $date && $overview['timezone'] === 'Europe/London', 'Hours effective dates used the wrong timezone.');
    hoursCheck((new DateTimeImmutable($overview['next_date_change_at']))->getTimestamp() - $clockNow->getTimestamp() === $dayHours * 3600, 'The automatic date refresh ignores a daylight-saving change.');
}

echo "Hours Tracker future effective date, approval, repayment reservation and timezone checks passed.\n";
