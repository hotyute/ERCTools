<?php

declare(strict_types=1);

require __DIR__ . '/test_rota_extra_duty_hours.php';

foreach (['rota_ss' => 'shift_swap', 'rota_cs' => 'pattern_changed'] as $kind => $flag) {
    $date = $clockNow->format('Y-m-d');
    $base = $balance();
    $otherBase = $balance(3);
    $mark = static fn (string $on, string $code = 'D', int $staffId = 10): array => [$flag => true] + $cell($on, $code, $staffId);
    $read = static fn (string $on, int $staffId = 10): array => $repo->rotaHours($staffId, $on, $admin, $kind);
    $record = static fn (array $data, int $minutes, string $direction = 'add', ?int $debtor = null, ?array $actor = null): array =>
        $repo->saveRotaHours(['direction' => $direction] + $payload($data, $minutes, $debtor), $actor ?? $admin, $kind);
    $typeAdd = $kind . '_add';
    $typeDeduct = $kind . '_deduct';
    $countKind = static function () use ($db, $typeAdd, $typeDeduct): int {
        $statement = $db->prepare('SELECT COUNT(*) FROM hub_leave_hours_entries WHERE entry_type IN (?, ?)');
        $statement->execute([$typeAdd, $typeDeduct]);
        return (int) $statement->fetchColumn();
    };
    $rota->saveEntry($cell($date), $admin);
    $rejects(fn () => $read($date), 'Unsaved modifier offered tracked hours: ' . $kind);
    $rejects(fn () => $record(['entry_id' => 0] + $cell($date), 30), 'Hours could be set without a saved modifier: ' . $kind);
    $rota->saveEntry($mark($date), $admin);
    $check($countKind() === 0 && $balance() === $base, 'Saving a modifier automatically recorded hours: ' . $kind);
    $data = $read($date);
    $check($data['can_set'] && $data['direction'] === 'add', 'A new modifier did not default to Increase: ' . $kind);
    $data = $record($data, 90);
    $addId = $data['entry_id'];
    $check($data['status'] === 'approved' && $balance() === $base + 90, 'The increase was not applied: ' . $kind);
    $same = $record($data, 90);
    $check($same['entry_id'] === $addId && $countKind() === 1, 'An identical save counted the increase twice: ' . $kind);
    $data = $record($data, 90, 'remove');
    $check($data['direction'] === 'remove' && $balance() === $base - 90 && $status($addId) === 'withdrawn', 'Switching direction did not replace the increase: ' . $kind);
    $rejects(fn () => $record($same, 30), 'A stale editor replaced newer hours: ' . $kind);
    $data = $record($data, $base + 1, 'remove');
    $check($balance() === -1 && $status($data['entry_id']) === 'approved', 'A modifier deduction did not reverse the company debt: ' . $kind);
    $data = $record($data, 90, 'remove');
    $rejects(fn () => $record($data, 30, 'invalid'), 'An unknown direction was accepted: ' . $kind);
    $rejects(fn () => $record($data, 30, 'add', 2), 'Self-debtor hours were allowed: ' . $kind);
    $data = $record($data, 35, 'add', 6);
    $check($balance() === $base && $balance(6) === 35, 'Changing direction and debtor did not restore the original balance: ' . $kind);
    $data = $record($data, 15, 'remove', 3);
    $check($balance(6) === 0 && $balance(3) === $otherBase - 15, 'The colleague deduction did not replace its previous credit: ' . $kind);
    $data = $record($data, 0, 'remove');
    $check($balance(3) === $otherBase && $data['minutes'] === 0, 'Removing tracked hours left a deduction: ' . $kind);
    $flagQuery = $db->prepare("SELECT $flag FROM rota_entries WHERE staff_id = 10 AND shift_date = ?");
    $flagQuery->execute([$date]);
    $check((int) $flagQuery->fetchColumn() === 1, 'Removing hours removed the saved modifier: ' . $kind);
    foreach ([['position' => 'ERC', 'can_edit_rota' => false], ['position' => 'Observer', 'can_edit_rota' => true]] as $permissions) {
        $rejects(fn () => $repo->rotaHours(10, $date, $permissions + ['id' => 2], $kind), 'Unauthorised viewing: ' . $kind);
        $rejects(fn () => $repo->saveRotaHours(['direction' => 'add'] + $payload($data, 30), $permissions + ['id' => 2], $kind), 'Unauthorised change: ' . $kind);
    }
    $data = $record($data, 100, 'remove', null, $alice);
    $check($data['status'] === 'pending' && $balance() === $base, 'A non-admin deduction bypassed approval: ' . $kind);
    $rejects(fn () => $repo->withdraw($data['entry_id'], $alice), 'A rota change was withdrawn outside the rota controls: ' . $kind);
    $rejects(fn () => $repo->create($alice, ['relationship' => 'company_owes_me', 'entry_type' => 'repaid', 'minutes' => $base - 99, 'occurred_on' => $date, 'note' => 'Overlapping repayment']), 'A pending deduction was not reserved: ' . $kind);
    $repo->review($data['entry_id'], 'approved', '', $admin);
    $check($balance() === $base - 100, 'Approval did not apply the deduction: ' . $kind);
    $rota->saveEntry(['note' => 'Timing details'] + $mark($date, 'N'), $admin);
    $check($status($data['entry_id']) === 'approved', 'A retained modifier lost its hours when shift details changed: ' . $kind);
    $rota->saveEntry($cell($date, 'N'), $admin);
    $check($status($data['entry_id']) === 'withdrawn' && $balance() === $base, 'Removing the modifier did not cancel its deduction: ' . $kind);
    $rota->saveEntry($mark($date), $admin);
    $data = $record($read($date), 30, 'add', null, $alice);
    $check($data['status'] === 'pending' && $balance() === $base, 'A pending increase affected the balance: ' . $kind);
    $db->prepare("UPDATE rota_entries SET $flag = 0 WHERE staff_id = 10 AND shift_date = ?")->execute([$date]);
    $rejects(fn () => $repo->review($data['entry_id'], 'approved', '', $admin), 'A removed modifier could still be approved: ' . $kind);
    $rota->saveEntry($cell($date), $admin);
    $rota->saveEntry($mark($date), $admin);
    $data = $record($read($date), 1);
    $rejects(fn () => $rota->saveCells([['kind' => 'clear'] + $cell($date), $cell($date, 'INVALID')], $admin), 'An invalid batch succeeded: ' . $kind);
    $check($status($data['entry_id']) === 'approved' && $balance() === $base + 1, 'A batch failure partially cancelled hours: ' . $kind);
    $rota->saveCell(['kind' => 'text', 'text' => 'Cover notes'] + $cell($date), $admin);
    $check($status($data['entry_id']) === 'withdrawn' && $balance() === $base, 'Replacing the shift with text retained hours: ' . $kind);
    foreach ([11, 12] as $staffId) {
        $rota->saveEntry($mark($date, 'L', $staffId), $admin);
        $unlinked = $read($date, $staffId);
        $check(!$unlinked['can_set'] && !$unlinked['options'], 'Unlinked staff offered hours: ' . $kind);
        $rejects(fn () => $record($unlinked, 30), 'Unlinked staff received hours: ' . $kind);
    }
    $future = $clockNow->modify('+1 day')->format('Y-m-d');
    $rota->saveEntry($mark($future), $admin);
    $data = $record($read($future), 120);
    $check($data['is_scheduled'] && $balance() === $base, 'A future increase applied early: ' . $kind);
    $scheduled = array_values(array_filter($repo->overview($admin)['all_scheduled_entries'], static fn (array $row): bool => $row['id'] === $data['entry_id']));
    $check($scheduled[0]['entry_type'] === $typeAdd, 'Scheduled increase was missing or misclassified: ' . $kind);
    $rota->saveEntry($mark($date), $admin);
    $currentDeduction = $record($read($date), $base + 1, 'remove');
    $check($balance() === -1, 'A current deduction counted future credits instead of creating debt: ' . $kind);
    $record($currentDeduction, 0, 'remove');
    $clockNow = $clockNow->modify('+1 day');
    $check($balance() === $base + 120, 'The scheduled increase did not apply on its date: ' . $kind);
    $data = $record($data, 60, 'remove');
    $check($balance() === $base - 60, 'The existing credit funded its own replacement deduction: ' . $kind);
    $db->exec('UPDATE rota_staff_assignments SET user_id = 3 WHERE id = 1');
    $check($balance() === $base, 'Reassignment kept the old person charged: ' . $kind);
    $db->exec('UPDATE rota_staff_assignments SET user_id = 2 WHERE id = 1');
    $rota->saveCell(['kind' => 'clear'] + $cell($future), $admin);
    $check($balance() === $base, 'Clearing a modifier retained its hours: ' . $kind);
    echo "$kind: both directions, replacement, reservations, approvals, dates, cancellation and permissions passed.\n";
}

// Flags on one cell are independent, and DO/Extra retain their fixed directions.
$date = $clockNow->format('Y-m-d');
$base = $balance();
$rota->saveEntry(['shift_swap' => true, 'pattern_changed' => true] + $cell($date), $admin);
$ss = $repo->saveRotaHours(['direction' => 'add'] + $payload($repo->rotaHours(10, $date, $admin, 'rota_ss'), 70), $admin, 'rota_ss');
$cs = $repo->saveRotaHours(['direction' => 'remove'] + $payload($repo->rotaHours(10, $date, $admin, 'rota_cs'), 20), $admin, 'rota_cs');
$check($balance() === $base + 50, 'SS and CS links on one cell collided.');
$rota->saveEntry(['pattern_changed' => true] + $cell($date), $admin);
$check($status($ss['entry_id']) === 'withdrawn' && $status($cs['entry_id']) === 'approved' && $balance() === $base - 20, 'Removing SS cancelled CS as well.');
$rota->saveEntry($extraCell($date, 'DO'), $admin);
$rejects(fn () => $repo->saveRotaHours(['direction' => 'add'] + $payload($repo->rotaDaysOwed(10, $date, $admin), 30), $admin, 'rota_do'), 'DO allowed an increase.');
$rejects(fn () => $repo->saveRotaHours(['direction' => 'remove'] + $payload($repo->rotaHours(10, $date, $admin, 'rota_extra'), 30), $admin, 'rota_extra'), 'Extra duty allowed a deduction.');
echo "Independent SS/CS links and fixed DO/Extra directions passed.\n";
