<?php

declare(strict_types=1);

// Reuse the same isolated ledger, SQL adapter and DO/leave integration checks.
require __DIR__ . '/test_rota_days_owed.php';

$extraDate = $clockNow->format('Y-m-d');
$extraCell = static fn (string $date, string $code = 'D', int $staffId = 10): array => [
    'staff_id' => $staffId, 'date' => $date, 'type_code' => $code, 'extra_duty' => true, 'display_code' => $code . '/E',
];
$extraData = static fn (string $date, int $staffId = 10): array => $repo->rotaHours($staffId, $date, $admin, 'rota_extra');
$saveExtra = static fn (array $data, int $minutes, ?int $debtor = null, ?array $actor = null): array =>
    $repo->saveRotaHours($payload($data, $minutes, $debtor), $actor ?? $admin, 'rota_extra');
$extraCount = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM hub_leave_hours_entries WHERE entry_type = 'rota_extra'")->fetchColumn();
$companyBefore = $balance();
$bobBefore = $balance(3);
$db->exec("INSERT INTO users VALUES (4, 'observer', 'Observer', 1, 'Observer'), (5, 'inactive', 'Inactive', 0, 'ERC'), (6, 'newcolleague', 'New colleague', 1, 'ERC')");
$db->exec("INSERT INTO rota_shift_types (id, code, name, rota_effect, color, text_color) VALUES (4, 'N', 'Night', 'night', '#FF0000', '#000000')");

$rejects(fn () => $saveExtra(['entry_id' => 0] + $cell($extraDate, 'D'), 60), 'A normal shift allowed an Extra duty credit.');
$rota->saveEntry($extraCell($extraDate), $admin);
$check($extraCount() === 0 && $balance() === $companyBefore, 'Ticking Extra duty added hours without an explicit action.');
$data = $extraData($extraDate);
$options = array_column($data['options'], 'debtor_user_id');
$check($data['can_set'] && in_array(null, $options, true) && in_array(3, $options, true) && in_array(6, $options, true), 'Extra duty did not offer company and active colleagues, including a new balance.');
$check(!in_array(2, $options, true) && !in_array(4, $options, true) && !in_array(5, $options, true), 'Self, Observer or inactive debtors were offered.');
$data = $saveExtra($data, 75);
$firstCredit = $data['entry_id'];
$check($data['status'] === 'approved' && $balance() === $companyBefore + 75, 'Administrator Extra duty hours did not increase the balance.');
$countBefore = $extraCount();
$same = $saveExtra($data, 75);
$check($same['entry_id'] === $firstCredit && $extraCount() === $countBefore && $balance() === $companyBefore + 75, 'Repeating a save credited the same hours twice.');
$data = $saveExtra($data, 60);
$check($status($firstCredit) === 'withdrawn' && $balance() === $companyBefore + 60, 'Updating a credit stacked it on the old amount.');
$rejects(fn () => $saveExtra($same, 120), 'A stale editor overwrote a newer credit.');
foreach ([-1, 1441, 2.5] as $invalid) {
    $rejects(fn () => $repo->saveRotaHours(array_replace($payload($data, 60), ['minutes' => $invalid]), $admin, 'rota_extra'), 'Invalid credit minutes were accepted.');
}
foreach ([2, 4, 5] as $debtorId) $rejects(fn () => $saveExtra($data, 60, $debtorId), 'An invalid debtor was accepted.');
foreach ([['position' => 'ERC', 'can_edit_rota' => false], ['position' => 'Observer', 'can_edit_rota' => true]] as $permissions) {
    $rejects(fn () => $repo->rotaHours(10, $extraDate, $permissions + ['id' => 2], 'rota_extra'), 'An unauthorised account viewed Extra duty balances.');
    $rejects(fn () => $repo->saveRotaHours($payload($data, 60), $permissions + ['id' => 2], 'rota_extra'), 'An unauthorised account credited hours.');
}
$rejects(fn () => $repo->saveRotaHours($payload($data, 60), $admin, 'adjust_add'), 'An arbitrary ledger kind was accepted.');
$data = $saveExtra($data, 120, 3);
$check($balance() === $companyBefore && $balance(3) === $bobBefore + 120, 'Changing debtor did not restore the old company balance.');
$data = $saveExtra($data, 15, 6);
$check($balance(3) === $bobBefore && $balance(6) === 15, 'A new colleague balance could not be credited.');
$data = $saveExtra($data, 0);
$check($balance(6) === 0 && $data['minutes'] === 0, 'Removing a credit did not remove its balance effect.');
$check((int) $db->query("SELECT extra_duty FROM rota_entries WHERE staff_id = 10 AND shift_date = '$extraDate'")->fetchColumn() === 1, 'Removing hours cleared Extra duty itself.');

// Only Administrators approve. Pending credits do not count toward the signed balance.
$data = $saveExtra($data, 180, null, $alice);
$check($data['status'] === 'pending' && $balance() === $companyBefore && $repo->overview($admin)['review_count'] === 1, 'A rota editor bypassed approval or a pending credit changed balances.');
$rejects(fn () => $repo->review($data['entry_id'], 'approved', '', $alice), 'A non-Administrator approved a credit.');
$rejects(fn () => $repo->withdraw($data['entry_id'], $alice), 'A linked credit was withdrawn outside its rota controls.');
$rota->saveEntry($extraCell($extraDate, 'DO'), $admin);
$do = $repo->rotaDaysOwed(10, $extraDate, $admin);
$do = $repo->saveRotaDaysOwed($payload($do, $companyBefore + 1), $admin);
$check($balance() === -1, 'A pending credit counted early instead of the deduction creating debt.');
$do = $repo->saveRotaDaysOwed($payload($do, 0), $admin);
$repo->review($data['entry_id'], 'approved', '', $admin);
$check($balance() === $companyBefore + 180, 'Approving a credit did not apply it.');
$do = $repo->saveRotaDaysOwed($payload($do, 60), $admin);
$check($balance() === $companyBefore + 120 && $extraData($extraDate)['entry_id'] === $data['entry_id'], 'DO and Extra duty links on one cell collided.');
$rota->saveEntry(['note' => 'Extra duty timing'] + $extraCell($extraDate, 'N'), $admin);
$check($status($do['entry_id']) === 'withdrawn' && $status($data['entry_id']) === 'approved' && $balance() === $companyBefore + 180, 'Changing shift while retaining Extra duty lost its credit or kept an invalid DO.');
$rota->savePrivateNote(['staff_id' => 10, 'date' => $extraDate, 'content' => 'Private context'], $admin);
$check($status($data['entry_id']) === 'approved', 'Editing details or private notes cancelled a credit.');
$rejects(fn () => $rota->saveCells([['kind' => 'clear'] + $cell($extraDate), $cell($extraDate, 'INVALID')], $admin), 'An invalid batch succeeded.');
$check($status($data['entry_id']) === 'approved' && $balance() === $companyBefore + 180, 'A failed batch partially cancelled Extra duty hours.');
$rota->saveEntry($cell($extraDate, 'N'), $admin);
$check($status($data['entry_id']) === 'withdrawn' && $balance() === $companyBefore, 'Removing Extra duty left its hours credited.');
$rota->saveEntry($extraCell($extraDate), $admin);
$data = $saveExtra($extraData($extraDate), 30);
$rota->saveCell(['kind' => 'text', 'text' => 'Cover notes'] + $cell($extraDate), $admin);
$check($status($data['entry_id']) === 'withdrawn' && $balance() === $companyBefore, 'Replacing Extra duty with text left its hours credited.');
foreach ([11, 12] as $staffId) {
    $rota->saveEntry($extraCell($extraDate, 'L', $staffId), $admin);
    $unlinked = $extraData($extraDate, $staffId);
    $check(!$unlinked['can_set'] && !$unlinked['options'], 'Unlinked or vacant staff were offered credits.');
    $rejects(fn () => $saveExtra($unlinked, 60), 'Unlinked or vacant staff received a credit.');
}

// Future approved credits finance DO only on/after their effective date.
$futureExtra = $clockNow->modify('+1 day')->format('Y-m-d');
$rota->saveEntry($extraCell($futureExtra, 'DO'), $admin);
$data = $saveExtra($extraData($futureExtra), 120);
$check($data['is_scheduled'] && $balance() === $companyBefore, 'A future credit was applied early.');
$scheduled = $repo->overview($admin)['all_scheduled_entries'];
$check(count($scheduled) === 1 && $scheduled[0]['entry_type'] === 'rota_extra' && $scheduled[0]['minutes'] === 120, 'Scheduled credits were absent from All Balances.');
$rota->saveEntry($cell($extraDate), $admin);
$currentDeduction = $repo->saveRotaDaysOwed($payload($repo->rotaDaysOwed(10, $extraDate, $admin), $companyBefore + 1), $admin);
$check($balance() === -1, 'A current deduction should create debt without counting future credits early.');
$repo->saveRotaDaysOwed($payload($currentDeduction, 0), $admin);
$futureDo = $repo->rotaDaysOwed(10, $futureExtra, $admin);
$check($futureDo['options'][0]['available_minutes'] === $companyBefore + 120, 'Future credits were not available for DO on the same date.');
$repo->saveRotaDaysOwed($payload($futureDo, $companyBefore + 120), $admin);
$clockNow = $clockNow->modify('+1 day');
$check($balance() === 0 && !$repo->overview($admin)['all_scheduled_entries'], 'The scheduled credit/deduction did not take effect together.');
$rota->saveEntry($extraCell($futureExtra), $admin); // Retain credit, cancel DO.
$check($balance() === $companyBefore + 120, 'The approved credit was misclassified as a deduction.');
echo json_encode(['date' => $futureExtra, 'assignments' => $db->query('SELECT id, staff_id, user_id, starts_on, ends_on FROM rota_staff_assignments WHERE staff_id = 10 ORDER BY starts_on, id')->fetchAll()]), PHP_EOL;
$db->exec('UPDATE rota_staff_assignments SET user_id = 3 WHERE id = 1');
echo json_encode(['expected' => $companyBefore, 'actual' => $balance(), 'approved' => $db->query("SELECT entry_type, SUM(minutes) AS minutes FROM hub_leave_hours_entries WHERE creditor_user_id = 2 AND debtor_user_id IS NULL AND status = 'approved' GROUP BY entry_type")->fetchAll()]), PHP_EOL;
$check($balance() === $companyBefore, 'A reassigned rota cell still credited the former person.');
$db->exec('UPDATE rota_staff_assignments SET user_id = 2 WHERE id = 1');

// Annual leave replacement cancels hours; restoring a shift does not recredit.
$db->prepare('INSERT INTO hub_leave_request_days VALUES (2, ?)')->execute([$futureExtra]);
$request = ['id' => 2, 'user_id' => 2];
$db->beginTransaction();
(new ReflectionMethod($leave, 'applyToRota'))->invoke($leave, $request, $admin);
$db->commit();
$check($status($data['entry_id']) === 'withdrawn' && $balance() === $companyBefore, 'Approved leave did not cancel the Extra duty credit.');
$db->beginTransaction();
(new ReflectionMethod($leave, 'restoreRota'))->invoke($leave, $request, $admin);
$db->commit();
$check($extraData($futureExtra)['minutes'] === 0 && $balance() === $companyBefore, 'Restoring Extra duty silently recredited hours.');
$check((int) $db->query("SELECT COUNT(*) FROM rota_audit_log WHERE action = 'rota_hours_credited'")->fetchColumn() > 0, 'Credits were not audited.');
$check((int) $db->query("SELECT COUNT(*) FROM hub_notifications WHERE title LIKE 'Extra duty%'")->fetchColumn() > 0, 'Credits did not use the existing notifications system.');

$db->exec("INSERT INTO rota_staff (id, display_name) VALUES (13, 'Admin')");
$db->exec("INSERT INTO rota_staff_assignments (id, staff_id, user_id, display_name, starts_on) VALUES (13, 13, 1, 'Admin', '2020-01-01')");
$rota->saveEntry($extraCell($futureExtra, 'D', 13), $admin);
$ownCredit = $saveExtra($extraData($futureExtra, 13), 30);
$check($ownCredit['status'] === 'approved', 'An Administrator could not approve their own Extra duty hours.');
$pendingCredit = $saveExtra($ownCredit, 60, null, $alice);
$repo->review($pendingCredit['entry_id'], 'declined', 'Not worked', $admin);
$check($extraData($futureExtra, 13)['status'] === 'declined', 'A declined credit still appeared active.');
$reapproved = $saveExtra($extraData($futureExtra, 13), 45);
$check($reapproved['status'] === 'approved' && $reapproved['entry_id'] !== $pendingCredit['entry_id'], 'A corrected declined credit could not be recorded with its own history.');

echo "Extra duty explicit credits, debtors, approvals, dates, DO integration, cancellation, atomicity and permissions passed.\n";
