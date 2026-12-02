<?php

declare(strict_types=1);

// Reuse the isolated Hours Tracker ledger and its MySQL-to-SQLite adapter.
require __DIR__ . '/test_hours_tracker_adjustments.php';
require_once dirname(__DIR__) . '/src/LiveUpdateRepository.php';
require dirname(__DIR__) . '/src/RotaRepository.php';
require dirname(__DIR__) . '/src/LeaveRepository.php';

use ERCHub\HoursTrackerRepository;
use ERCHub\LiveUpdateRepository;
use ERCHub\NotificationRepository;
use ERCHub\RotaRepository;
use ERCHub\LeaveRepository;

$admin += ['username' => 'admin', 'can_edit_rota' => true];
$alice += ['username' => 'alice', 'can_edit_rota' => true];
$clockNow = new DateTimeImmutable('today', new DateTimeZone('Europe/London'));
$db->exec('CREATE TABLE hub_live_revisions (channel TEXT PRIMARY KEY, revision INTEGER DEFAULT 0, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$live = new LiveUpdateRepository($db);
$repo = new HoursTrackerRepository($db, new NotificationRepository($db), 'Europe/London',
    static function () use (&$clockNow): DateTimeImmutable { return $clockNow; }, $live);
$rota = new RotaRepository($db, 'Europe/London', true, $repo);
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$rejects = static function (Closure $operation, string $message) use ($check, $db): void {
    try { $operation(); } catch (InvalidArgumentException) {
        $check(!$db->inTransaction(), 'A rejected operation left its transaction open.');
        return;
    }
    throw new RuntimeException($message);
};
$balance = static function (?int $debtor = null) use ($repo, $admin): int {
    foreach ($repo->overview($admin)['admin_balances'] as $row) {
        if ($row['creditor_user_id'] === 2 && $row['debtor_user_id'] === $debtor) return $row['minutes'];
    }
    return 0;
};
$count = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM hub_leave_hours_entries WHERE entry_type = 'rota_do'")->fetchColumn();
$status = static function (int $id) use ($db): string {
    $query = $db->prepare('SELECT status FROM hub_leave_hours_entries WHERE id = ?');
    $query->execute([$id]);
    return (string) $query->fetchColumn();
};
$payload = static fn (array $data, int $minutes, ?int $debtor = null): array => [
    'staff_id' => $data['staff_id'], 'date' => $data['date'], 'entry_id' => $data['entry_id'],
    'minutes' => $minutes, 'debtor_user_id' => $debtor,
];
$cell = static fn (string $date, string $code = 'DO', int $staffId = 10): array => ['staff_id' => $staffId, 'date' => $date, 'type_code' => $code];
$db->exec("INSERT INTO rota_staff (id, display_name) VALUES (10, 'Alice'), (11, 'Unlinked'), (12, 'Vacant')");
$db->exec("INSERT INTO rota_staff_assignments (id, staff_id, user_id, display_name, is_vacant, starts_on) VALUES
    (1, 10, 2, 'Alice', 0, '2020-01-01'), (2, 11, NULL, 'Unlinked', 0, '2020-01-01'), (3, 12, NULL, 'Vacant', 1, '2020-01-01')");
$db->exec("INSERT INTO rota_shift_types (id, code, name, rota_effect, color, text_color) VALUES
    (1, 'DO', 'Days owed', 'none', '#397ADD', '#FFFFFF'), (2, 'D', 'Day', 'day', '#FFFF00', '#000000')");
$repo->adjust($admin, ['creditor_user_id' => 2, 'debtor_user_id' => null, 'direction' => 'add', 'minutes' => 600, 'occurred_on' => $today, 'reason' => 'Company hours']);
$repo->adjust($admin, ['creditor_user_id' => 2, 'debtor_user_id' => 3, 'direction' => 'add', 'minutes' => 495, 'occurred_on' => $today, 'reason' => 'Colleague hours']);

$rejects(fn () => $repo->saveRotaDaysOwed(['entry_id' => 0, 'minutes' => 60] + $cell($today), $admin), 'Hours could be deducted without a saved DO.');
$rota->saveEntry($cell($today), $admin);
$check($count() === 0 && $balance() === 600, 'Placing DO deducted hours without an explicit action.');
$data = $repo->rotaDaysOwed(10, $today, $admin);
$check($data['entry_id'] === 0 && $data['minutes'] === 0 && $data['can_deduct'] && count($data['options']) === 3, 'Company and all active colleagues, including zero balances, were not loaded.');
$data = $repo->saveRotaDaysOwed($payload($data, 60), $admin);
$firstId = $data['entry_id'];
$check($data['status'] === 'approved' && $balance() === 540 && $count() === 1, 'An Administrator deduction was not immediately applied.');
$same = $repo->saveRotaDaysOwed($payload($data, 60), $admin);
$check($same['entry_id'] === $firstId && $count() === 1 && $balance() === 540, 'Repeating the save charged the hours twice.');
$data = $repo->saveRotaDaysOwed($payload($data, 90), $admin);
$check($status($firstId) === 'withdrawn' && $balance() === 510 && $count() === 2, 'Editing added another charge instead of replacing the deduction.');
$rejects(fn () => $repo->saveRotaDaysOwed($payload($same, 120), $admin), 'A stale editor overwrote a newer deduction.');
$data = $repo->saveRotaDaysOwed($payload($data, 601), $admin);
$check($balance() === -1 && $status($data['entry_id']) === 'approved', 'A DO deduction did not create hours owed back to the company.');
$data = $repo->saveRotaDaysOwed($payload($data, 90), $admin);
$data = $repo->saveRotaDaysOwed($payload($data, 120, 3), $admin);
$check($balance() === 600 && $balance(3) === 480, 'Switching to colleague hours did not restore the company balance.');
$rota->saveEntry(['note' => 'New shift detail'] + $cell($today), $admin);
$rota->savePrivateNote(['staff_id' => 10, 'date' => $today, 'content' => 'Private context'], $admin);
$check($status($data['entry_id']) === 'approved' && $balance(3) === 480, 'Saving DO details or a private note cancelled its hours.');
$data = $repo->saveRotaDaysOwed($payload($data, 0), $admin);
$check($data['minutes'] === 0 && $balance(3) === 600 && (int) $db->query('SELECT COUNT(*) FROM rota_entries')->fetchColumn() === 1, 'Removing hours also removed the DO shift.');

foreach ([['position' => 'ERC', 'can_edit_rota' => false], ['position' => 'Observer', 'can_edit_rota' => true]] as $permissions) {
    $rejects(fn () => $repo->rotaDaysOwed(10, $today, $permissions + ['id' => 2]), 'Unauthorised account viewed deduction balances.');
    $rejects(fn () => $repo->saveRotaDaysOwed($payload($data, 60), $permissions + ['id' => 2]), 'Unauthorised account deducted hours.');
}
foreach ([1441, -1] as $invalid) $rejects(fn () => $repo->saveRotaDaysOwed($payload($data, $invalid), $admin), 'An out-of-range DO deduction was accepted.');
$rejects(fn () => $repo->saveRotaDaysOwed($payload($data, 60, 2), $admin), 'A person deducted their own debtor balance.');
foreach ([11, 12] as $id) {
    $rota->saveEntry($cell($today, 'DO', $id), $admin);
    $unlinked = $repo->rotaDaysOwed($id, $today, $admin);
    $check(!$unlinked['can_deduct'] && $unlinked['options'] === [], 'Unlinked or vacant staff were offered balances.');
    $rejects(fn () => $repo->saveRotaDaysOwed($payload($unlinked, 60), $admin), 'Unlinked or vacant staff deducted hours.');
}

$data = $repo->saveRotaDaysOwed($payload($data, 60), $alice);
$check($data['status'] === 'pending' && $balance() === 600 && $repo->overview($admin)['review_count'] === 1, 'A non-Administrator bypassed hours approval.');
$rejects(fn () => $repo->withdraw($data['entry_id'], $alice), 'A DO was withdrawn outside its rota controls.');
$rejects(fn () => $repo->create($alice, ['relationship' => 'company_owes_me', 'entry_type' => 'repaid', 'minutes' => 541, 'occurred_on' => $today, 'note' => 'Duplicate spending']), 'A pending DO did not reserve its hours.');
$repo->review($data['entry_id'], 'approved', '', $admin);
$check($balance() === 540, 'Approving a DO did not apply its deduction.');
$rota->saveEntry($cell($today, 'D'), $admin);
$check($status($data['entry_id']) === 'withdrawn' && $balance() === 600, 'Changing DO to another shift did not restore the hours.');
$rota->saveEntry($cell($today), $admin);
$data = $repo->saveRotaDaysOwed($payload($repo->rotaDaysOwed(10, $today, $admin), 1), $admin);
$check($balance() === 599, 'Minute precision was lost.');
$rota->saveCell(['kind' => 'text', 'text' => 'Cover notes', 'staff_id' => 10, 'date' => $today], $admin);
$check($status($data['entry_id']) === 'withdrawn' && $balance() === 600, 'Replacing DO with a text cell did not restore hours.');
$rota->saveEntry($cell($today), $admin);
$data = $repo->saveRotaDaysOwed($payload($repo->rotaDaysOwed(10, $today, $admin), 60), $admin);
$revision = $live->revision('leave');
$rota->saveEntry(['note' => 'Same DO with a note'] + $cell($today), $admin);
$check($live->revision('leave') === $revision, 'An unchanged rota balance triggered a live update.');
$rejects(fn () => $rota->saveCells([['kind' => 'clear'] + $cell($today), $cell($today, 'INVALID')], $admin), 'An invalid batch succeeded.');
$check($status($data['entry_id']) === 'approved' && $balance() === 540 && $live->revision('leave') === $revision,
    'A failed batch partially cancelled the deduction or published a live update.');
$rota->saveCell(['kind' => 'clear'] + $cell($today), $admin);
$check($status($data['entry_id']) === 'withdrawn' && $balance() === 600 && $live->revision('leave') === $revision + 1,
    'Clearing DO did not restore its balance and publish the change.');

$future = $clockNow->modify('+2 days')->format('Y-m-d');
$rota->saveEntry($cell($future), $admin);
$data = $repo->saveRotaDaysOwed($payload($repo->rotaDaysOwed(10, $future, $admin), 180), $admin);
$check($data['is_scheduled'] && $balance() === 600 && count($repo->overview($admin)['all_scheduled_entries']) === 1, 'A future DO affected current hours instead of being scheduled.');
$check($repo->rotaDaysOwed(10, $future, $admin)['options'][0]['available_minutes'] === 600, 'Editing did not exclude its own scheduled deduction from availability.');
$clockNow = $clockNow->modify('+2 days');
$check($balance() === 420 && $repo->overview($admin)['all_scheduled_entries'] === [], 'Scheduled DO did not apply on its effective date.');
$db->exec('UPDATE rota_staff_assignments SET user_id = 3 WHERE id = 1');
$check($balance() === 600, 'Reassigning the rota cell left another account charged for DO.');
$db->exec('UPDATE rota_staff_assignments SET user_id = 2 WHERE id = 1');
$rota->saveEntry($cell($future, 'D'), $admin);
$check($balance() === 600, 'Cancelling a scheduled/applied DO failed.');

// Exercise the existing leave-to-rota transaction, including cancellation/restoration.
$rota->saveEntry($cell($future), $admin);
$data = $repo->saveRotaDaysOwed($payload($repo->rotaDaysOwed(10, $future, $admin), 60), $admin);
$db->exec("INSERT INTO rota_shift_types (id, code, name, rota_effect) VALUES (3, 'L', 'Leave', 'leave')");
$db->exec('CREATE TABLE hub_leave_request_days (request_id INTEGER, leave_date TEXT)');
$db->exec('CREATE TABLE hub_leave_rota_changes (id INTEGER PRIMARY KEY AUTOINCREMENT, leave_request_id INTEGER,
    staff_id INTEGER, leave_date TEXT, previous_entry_json TEXT, applied_entry_id INTEGER, restored_at TEXT)');
$db->prepare('INSERT INTO hub_leave_request_days VALUES (1, ?)')->execute([$future]);
$leave = new LeaveRepository($db, new NotificationRepository($db), 'Europe/London', $repo);
$request = ['id' => 1, 'user_id' => 2];
$db->prepare('UPDATE rota_entries SET wrap_text=0 WHERE staff_id=10 AND shift_date=?')->execute([$future]);
$db->beginTransaction();
$applied = (new ReflectionMethod($leave, 'applyToRota'))->invoke($leave, $request, $admin);
$db->commit();
$check($applied === 1 && $status($data['entry_id']) === 'withdrawn' && $balance() === 600, 'Approved annual leave did not cancel the DO deduction.');
$db->beginTransaction();
$restored = (new ReflectionMethod($leave, 'restoreRota'))->invoke($leave, $request, $admin);
$db->commit();
$check($restored === 1 && $repo->rotaDaysOwed(10, $future, $admin)['minutes'] === 0 && $balance() === 600,
    'Restoring a prior DO silently charged hours again.');
$wrapRestored = $db->prepare('SELECT wrap_text FROM rota_entries WHERE staff_id=10 AND shift_date=?');
$wrapRestored->execute([$future]);
$check((int) $wrapRestored->fetchColumn() === 0, 'Cancelling approved leave must restore the prior wrap preference.');

require __DIR__ . '/_rota-days-owed-links-schema.php';
require_once dirname(__DIR__) . '/src/RotaDaysOwedLinkRepository.php';
$linkedRota = new RotaRepository($db, 'Europe/London', true, $repo, daysOwedLinks: new ERCHub\RotaDaysOwedLinkRepository($db));
$target = $linkedRota->saveEntry($cell($future, 'D', 11), $admin);
$linkedRota->saveEntry($cell($today), $admin);
$deduction = $repo->saveRotaDaysOwed($payload($repo->rotaDaysOwed(10, $today, $admin), 60), $admin);
$trackedBefore = $balance();
$linked = $linkedRota->saveEntry($cell($today) + ['do_link_id' => $target['id']], $admin);
$check($linked['do_link']['id'] === $target['id'] && $status($deduction['entry_id']) === 'approved' && $balance() === $trackedBefore,
    'Linking an existing DO must preserve its approved hours and balance.');
// Clear the test deduction before the other tracked-hours cases reuse this ledger.
$repo->saveRotaDaysOwed($payload($deduction, 0), $admin);

echo "Rota DO explicit deductions, balance selection, approval, dates, cancellation, atomicity and permissions passed.\n";
