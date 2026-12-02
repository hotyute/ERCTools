<?php

declare(strict_types=1);

// Extend the same isolated ledger and existing DO/Extra/SS/CS regression checks.
require __DIR__ . '/test_rota_modifier_hours.php';

$readShift = static fn (string $date, int $staffId = 10): array => $repo->rotaHours($staffId, $date, $admin, 'rota_shift');
$saveShift = static fn (array $data, int $minutes, string $direction = 'add', ?int $debtor = null, ?array $actor = null): array =>
    $repo->saveRotaHours(['direction' => $direction] + $payload($data, $minutes, $debtor), $actor ?? $admin, 'rota_shift');
$shiftCount = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM hub_leave_hours_entries WHERE entry_type IN ('rota_shift_plus', 'rota_shift_minus')")->fetchColumn();

foreach (ERCHub\HoursTrackerRepository::rotaHoursModes() as $kind => $mode) {
    $check(strlen($kind) <= 16 && strlen($mode['increase'] ?? '') <= 16 && strlen($mode['deduct'] ?? '') <= 16,
        'A shared rota-hours kind exceeds the existing production schema width.');
    $routes = array_map(static fn (array $item): string => $item['api'], ERCHub\HoursTrackerRepository::rotaHoursModes());
    $check(array_search($mode['api'], $routes, true) === $kind, 'API routing lost a shared hours definition.');
}

foreach (['D', 'N', 'L'] as $code) {
    $date = $clockNow->format('Y-m-d');
    $base = $balance();
    $colleagueBase = $balance(3);
    $rota->saveCell(['kind' => 'clear'] + $cell($date), $admin);
    $rejects(fn () => $readShift($date), 'An unsaved shift offered tracked hours: ' . $code);
    $rejects(fn () => $saveShift(['entry_id' => 0] + $cell($date, $code), 60), 'An unsaved shift recorded hours: ' . $code);
    $before = $shiftCount();
    $rota->saveEntry($cell($date, $code), $admin);
    $check($shiftCount() === $before && $balance() === $base, 'Saving a normal shift automatically recorded hours: ' . $code);
    $data = $readShift($date);
    $check($data['can_set'] && $data['can_deduct'] && $data['direction'] === 'add', 'Normal shift hours were not available: ' . $code);
    $options = array_column($data['options'], 'debtor_user_id');
    $check(in_array(null, $options, true) && in_array(3, $options, true) && in_array(6, $options, true), 'Company/colleague balances were unavailable.');
    $check(!in_array(2, $options, true) && !in_array(4, $options, true) && !in_array(5, $options, true), 'Self, Observer or inactive accounts were offered.');
    $data = $saveShift($data, 75);
    $firstId = $data['entry_id'];
    $check($data['status'] === 'approved' && $balance() === $base + 75, 'Normal shift increase did not apply: ' . $code);
    $same = $saveShift($data, 75);
    $check($same['entry_id'] === $firstId && $shiftCount() === $before + 1, 'Repeating a save credited twice: ' . $code);
    $data = $saveShift($data, 45, 'remove');
    $check($status($firstId) === 'withdrawn' && $balance() === $base - 45, 'Deduct did not replace Increase: ' . $code);
    $rejects(fn () => $saveShift($same, 30), 'A stale editor replaced newer hours: ' . $code);
    $data = $saveShift($data, $base + 1, 'remove');
    $check($balance() === -1 && $status($data['entry_id']) === 'approved', 'A shift deduction did not create debt: ' . $code);
    $data = $saveShift($data, 45, 'remove');
    $rejects(fn () => $saveShift($data, 30, 'invalid'), 'An invalid action was accepted.');
    $rejects(fn () => $saveShift($data, 30, 'add', 2), 'The account owed itself hours.');
    foreach ([-1, 1441, 2.5] as $invalid) {
        $rejects(fn () => $repo->saveRotaHours(array_replace($payload($data, 30), ['minutes' => $invalid]), $admin, 'rota_shift'), 'Invalid minutes were accepted.');
    }
    $data = $saveShift($data, 35, 'add', 6);
    $check($balance() === $base && $balance(6) === 35, 'Switching to a colleague left the old company change in place.');
    $data = $saveShift($data, 15, 'remove', 3);
    $check($balance(6) === 0 && $balance(3) === $colleagueBase - 15, 'Colleague deduction did not replace its credit.');
    $data = $saveShift($data, 0, 'remove');
    $check($balance(3) === $colleagueBase && $readShift($date)['minutes'] === 0, 'Removing hours did not restore balances.');
    $query = $db->prepare('SELECT st.code FROM rota_entries re JOIN rota_shift_types st ON st.id=re.shift_type_id WHERE staff_id=10 AND shift_date=?');
    $query->execute([$date]);
    $check($query->fetchColumn() === $code, 'Removing tracked hours changed the underlying shift.');
    $data = $saveShift($data, 30, 'remove', null, $alice);
    $check($data['status'] === 'pending' && $balance() === $base && $repo->reviewCount($admin) === 1, 'A rota editor bypassed Administrator approval.');
    $rejects(fn () => $repo->withdraw($data['entry_id'], $alice), 'Rota hours were withdrawn outside their rota controls.');
    $rejects(fn () => $repo->create($alice, ['relationship' => 'company_owes_me', 'entry_type' => 'repaid', 'minutes' => $base - 29, 'occurred_on' => $date, 'note' => 'Overlapping repayment']), 'A pending shift deduction was not reserved.');
    $repo->review($data['entry_id'], 'approved', '', $admin);
    $check($balance() === $base - 30, 'Approval did not apply the shift deduction.');
    $rota->saveEntry(['note' => 'Edited details', 'pattern_changed' => true] + $cell($date, $code), $admin);
    $rota->saveEntry($cell($date, $code), $admin);
    $check($status($data['entry_id']) === 'approved', 'A note/CS edit cancelled the general shift hours.');
    foreach (['D', 'N', 'L'] as $supported) $rota->saveEntry($cell($date, $supported), $admin);
    $check($balance() === $base - 30 && $readShift($date)['entry_id'] === $data['entry_id'], 'Switching between supported shifts lost their hours.');
    $rejects(fn () => $rota->saveCells([['kind' => 'clear'] + $cell($date), $cell($date, 'INVALID')], $admin), 'An invalid batch succeeded.');
    $check($status($data['entry_id']) === 'approved' && $balance() === $base - 30, 'A batch failure partially cancelled hours.');
    $rota->saveEntry($cell($date, 'DO'), $admin);
    $check($status($data['entry_id']) === 'withdrawn' && $balance() === $base, 'Changing away from D/N/L did not cancel hours.');
    $rejects(fn () => $readShift($date), 'DO offered general shift hours.');
    $rota->saveEntry($cell($date, $code), $admin);
    $data = $saveShift($readShift($date), 1);
    $rota->saveCell(['kind' => 'text', 'text' => 'Notes only'] + $cell($date), $admin);
    $check($status($data['entry_id']) === 'withdrawn' && $balance() === $base, 'Replacing a shift with text retained its hours.');
    echo "Normal $code shift: explicit company/colleague changes, replacement, approval, reservations, retention and cancellation passed.\n";
}

$date = $clockNow->format('Y-m-d');
$base = $balance();
foreach ([11, 12] as $staffId) {
    $rota->saveEntry($cell($date, 'L', $staffId), $admin);
    $data = $readShift($date, $staffId);
    $check(!$data['can_set'] && !$data['options'], 'Unlinked/vacant staff offered tracked hours.');
    $rejects(fn () => $saveShift($data, 30), 'Unlinked/vacant staff received tracked hours.');
}
$rota->saveEntry($cell($date, 'D'), $admin);
$data = $readShift($date);
foreach ([['position' => 'ERC', 'can_edit_rota' => false], ['position' => 'Observer', 'can_edit_rota' => true]] as $permissions) {
    $rejects(fn () => $repo->rotaHours(10, $date, $permissions + ['id' => 2], 'rota_shift'), 'Unauthorised account viewed shift balances.');
    $rejects(fn () => $saveShift($data, 30, 'add', null, $permissions + ['id' => 2]), 'Unauthorised account changed shift hours.');
}
$data = $saveShift($data, 30, 'add', null, $alice);
$db->prepare('UPDATE rota_entries SET shift_type_id=1 WHERE staff_id=10 AND shift_date=?')->execute([$date]);
$check($repo->reviewCount($admin) === 0, 'Invalid shift hours remained in the approval count.');
$rejects(fn () => $repo->review($data['entry_id'], 'approved', '', $admin), 'A replaced shift could still be approved.');
$rota->saveCell(['kind' => 'clear'] + $cell($date), $admin);

$future = $clockNow->modify('+1 day')->format('Y-m-d');
$rota->saveEntry($cell($future, 'N'), $admin);
$data = $saveShift($readShift($future), 90);
$check($data['is_scheduled'] && $balance() === $base, 'Future shift hours applied early.');
$scheduled = array_values(array_filter($repo->overview($admin)['all_scheduled_entries'], static fn (array $row): bool => $row['id'] === $data['entry_id']));
$check(count($scheduled) === 1 && $scheduled[0]['entry_type'] === 'rota_shift_plus', 'Scheduled shift credits were missing from All Balances.');
$rota->saveEntry($cell($date, 'D'), $admin);
$currentDeduction = $saveShift($readShift($date), $base + 1, 'remove');
$check($balance() === -1, 'A current shift deduction should create debt, not count future credits early.');
$saveShift($currentDeduction, 0, 'remove');
$clockNow = $clockNow->modify('+1 day');
$check($balance() === $base + 90, 'Scheduled shift credit did not apply on its date.');
$data = $saveShift($data, 30, 'remove');
$check($balance() === $base - 30, 'An existing shift credit funded its own replacement deduction.');
$db->exec('UPDATE rota_staff_assignments SET user_id=3 WHERE id=1');
$check($balance() === $base, 'A reassignment kept the old account charged.');
$db->exec('UPDATE rota_staff_assignments SET user_id=2 WHERE id=1');
$rota->saveCell(['kind' => 'clear'] + $cell($future), $admin);
$check($balance() === $base, 'Clearing the future/applied shift kept its hours.');

// New general links must never overwrite existing modifier links on the same cell.
$date = $clockNow->format('Y-m-d');
$rota->saveEntry(['shift_swap' => true, 'pattern_changed' => true, 'extra_duty' => true] + $cell($date, 'D'), $admin);
$general = $saveShift($readShift($date), 40);
$ss = $repo->saveRotaHours(['direction' => 'add'] + $payload($repo->rotaHours(10, $date, $admin, 'rota_ss'), 10), $admin, 'rota_ss');
$cs = $repo->saveRotaHours(['direction' => 'remove'] + $payload($repo->rotaHours(10, $date, $admin, 'rota_cs'), 5), $admin, 'rota_cs');
$extra = $saveExtra($extraData($date), 15);
$check($balance() === $base + 60, 'General shift and existing modifier links collided.');
$rota->saveEntry($cell($date, 'D'), $admin);
$check($status($general['entry_id']) === 'approved' && $status($ss['entry_id']) === 'withdrawn'
    && $status($cs['entry_id']) === 'withdrawn' && $status($extra['entry_id']) === 'withdrawn' && $balance() === $base + 40,
    'Removing modifiers cancelled general shift hours or retained the modifier hours.');
$rota->saveCell(['kind' => 'clear'] + $cell($date), $admin);
$check($balance() === $base, 'Clearing all shift hours failed.');
echo "Shared D/N/L eligibility, ledger widths, permissions, scheduled dates, stale approval/reassignment guards and independent legacy links passed.\n";

$db->exec("INSERT INTO rota_shift_types (code, name, rota_effect, color, text_color)
    VALUES ('OFF', 'Rest day', 'none', '#E6EBF0', '#536273')");
$readOff = static fn (string $on): array => $repo->rotaHours(10, $on, $admin, 'rota_off');
$saveOff = static fn (array $data, int $minutes, ?int $debtor = null, ?array $actor = null): array =>
    $repo->saveRotaHours($payload($data, $minutes, $debtor), $actor ?? $admin, 'rota_off');

$rota->saveEntry($cell($date, 'D'), $admin);
$normal = $saveShift($readShift($date), 20);
$rejects(fn () => $readOff($date), 'OFF deductions were offered on a saved D shift.');
$rota->saveEntry($cell($date, 'OFF'), $admin);
$off = $readOff($date);
$check($off['can_deduct'] && $off['direction'] === 'remove' && $off['entry_id'] === 0 && $balance() === $base
    && $status($normal['entry_id']) === 'withdrawn', 'An OFF shift must offer deduction without inheriting or recording any hours.');
$rejects(fn () => $readShift($date), 'OFF offered the general increase controls.');
$rejects(fn () => $repo->saveRotaHours(['direction' => 'add'] + $payload($off, 45), $admin, 'rota_off'), 'OFF allowed an increase.');

$off = $saveOff($off, 75, null, $alice);
$check($off['status'] === 'pending' && $balance() === $base && $repo->reviewCount($admin) === 1,
    'An OFF deduction by a rota editor must go to approvals.');
$repo->review($off['entry_id'], 'approved', '', $admin);
$check($balance() === $base - 75, 'An approved OFF deduction must debit the company balance.');
$check($saveOff($off, 75)['entry_id'] === $off['entry_id'] && $balance() === $base - 75, 'Retrying the same OFF deduction duplicated it.');
$rota->saveEntry(['note' => 'Edited rest-day details'] + $cell($date, 'OFF'), $admin);
$check($readOff($date)['entry_id'] === $off['entry_id'], 'An edit to the note must preserve the OFF deduction.');
$colleagueBase = $balance(3);
$off = $saveOff($off, 45, 3);
$check($balance() === $base && $balance(3) === $colleagueBase - 45, 'Changing the OFF balance did not transfer the debit.');
$saveOff($off, 0, 3);
$check($balance(3) === $colleagueBase && $readOff($date)['minutes'] === 0, 'Removing the deduction must restore hours and preserve OFF.');

$futureOff = $clockNow->modify('+1 day')->format('Y-m-d');
$rota->saveEntry($cell($futureOff, 'OFF'), $admin);
$off = $saveOff($readOff($futureOff), 90);
$scheduledOff = array_values(array_filter($repo->overview($admin)['all_scheduled_entries'], static fn (array $row): bool => $row['id'] === $off['entry_id']));
$check($off['is_scheduled'] && $balance() === $base && ($scheduledOff[0]['entry_type'] ?? null) === 'rota_off', 'A future OFF deduction must appear as scheduled.');
$rota->saveEntry($cell($futureOff, 'D'), $admin);
$check($status($off['entry_id']) === 'withdrawn' && $balance() === $base, 'Replacing OFF must cancel its deduction.');
echo "OFF deductions passed: opt-in, fixed direction, approvals, company and colleague balances, scheduling and cancellation.\n";

$heldDate = $clockNow->modify('+2 days')->format('Y-m-d');
$later = $clockNow->modify('+3 days')->format('Y-m-d');
$confirmedShift = ['confirmed' => true, 'pattern_changed' => true] + $cell($heldDate, 'N');
$awaitingShift = ['pending_confirmation' => true, 'confirmed' => false] + $confirmedShift;
$rota->saveEntry($awaitingShift, $admin);
$rota->saveEntry($cell($later, 'D'), $admin);
$projected = static fn (): array => $readShift($later)['options'][0];
$mineBefore = $repo->overview($alice)['owed_to_me_minutes'];
$credit = $saveShift($readShift($heldDate), 120);
$deduction = $repo->saveRotaHours(['direction' => 'remove']
    + $payload($repo->rotaHours(10, $heldDate, $alice, 'rota_cs'), 30), $alice, 'rota_cs');
$check($credit['awaiting_reply'] && $credit['minutes'] === 120 && $deduction['awaiting_reply'] && $deduction['status'] === 'pending',
    'Awaiting-reply shifts must still accept saved or reviewable hours.');
$check($projected()['balance_minutes'] === $base && $projected()['available_minutes'] === $base,
    'Provisional credits and pending deductions affected the balance or reservations.');
$rejects(fn () => $repo->create($alice, ['relationship' => 'company_owes_me', 'entry_type' => 'repaid',
    'minutes' => $base + 1, 'occurred_on' => $later, 'note' => 'Cannot spend the held credit']), 'A held credit funded repayment.');
$approved = $repo->review($deduction['entry_id'], 'approved', '', $admin);
$scheduled = array_column($repo->overview($admin)['all_scheduled_entries'], null, 'id');
$decisions = array_column($repo->approvalAudit($admin)['entries'], null, 'id');
$check($approved['awaiting_reply'] && $scheduled[$credit['entry_id']]['awaiting_reply']
    && $scheduled[$deduction['entry_id']]['awaiting_reply'] && $decisions[$deduction['entry_id']]['awaiting_reply'],
    'Scheduled hours and audit must identify an approved entry still awaiting the shift reply.');
$check($projected()['balance_minutes'] === $base && $projected()['available_minutes'] === $base,
    'Approving hours bypassed the Rota reply hold.');

$revision = $live->revision('leave');
$rejects(fn () => $rota->saveCells([$confirmedShift, $cell($later, 'INVALID')], $admin), 'A batch with an invalid cell succeeded.');
$check($live->revision('leave') === $revision && $readShift($heldDate)['awaiting_reply'] && $projected()['balance_minutes'] === $base,
    'A failed batch lifted the reply hold or sent a live update.');
$rota->saveEntry($confirmedShift, $admin);
$scheduled = array_column($repo->overview($admin)['all_scheduled_entries'], null, 'id');
$check($live->revision('leave') === ++$revision && !$scheduled[$credit['entry_id']]['awaiting_reply']
    && !$scheduled[$deduction['entry_id']]['awaiting_reply'] && $projected()['balance_minutes'] === $base + 90
    && $balance() === $base, 'Clearing the flag must restore the projection immediately and leave current hours until the shift date.');

$rota->saveEntry($awaitingShift, $admin);
$check($live->revision('leave') === ++$revision, 'Putting a linked shift back on hold must publish a live update.');
$clockNow = new DateTimeImmutable($heldDate, new DateTimeZone('Europe/London'));
$history = array_column($repo->overview($alice)['entries'], null, 'id');
$check($balance() === $base && $repo->overview($alice)['owed_to_me_minutes'] === $mineBefore
    && $history[$credit['entry_id']]['awaiting_reply'] && $history[$credit['entry_id']]['status'] === 'approved',
    'Reaching the shift date must leave held hours out of personal and all-account balances, with approval history intact.');
$rota->saveEntry($confirmedShift, $admin);
$check($live->revision('leave') === ++$revision && $balance() === $base + 90
    && $repo->overview($alice)['owed_to_me_minutes'] === $mineBefore + 90
    && $readShift($heldDate)['entry_id'] === $credit['entry_id'], 'A late reply must apply the original entries once without creating replacements.');
$rota->saveEntry($confirmedShift, $admin);
$check($live->revision('leave') === $revision && $balance() === $base + 90, 'An unchanged reply state triggered a second balance update.');
echo "Awaiting reply passed: holds additions and deductions through approval and the due date, preserves history, restores projections, and publishes atomic live updates.\n";
