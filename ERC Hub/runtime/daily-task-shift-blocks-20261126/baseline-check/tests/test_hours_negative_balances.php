<?php

declare(strict_types=1);

require __DIR__ . '/test_rota_shift_hours.php';

$db->exec("INSERT INTO users VALUES (7, 'zero', 'Zero Balance', 1, 'ERC'), (8, 'counterparty', 'Counterparty', 1, 'ERC')");
$db->exec("INSERT INTO rota_staff (id, display_name) VALUES (701, 'Zero Balance')");
$db->exec("INSERT INTO rota_staff_assignments (id, staff_id, user_id, display_name, is_vacant, starts_on)
    VALUES (704, 701, 7, 'Zero Balance', 0, '2020-01-01')");
$person = ['id' => 7, 'username' => 'zero', 'position' => 'ERC', 'can_edit_rota' => true];
$counterparty = ['id' => 8, 'position' => 'ERC'];
$date = $clockNow->format('Y-m-d');
$readNegative = static fn (string $date, string $kind): array => $repo->rotaHours(701, $date, $admin, $kind);
$deductNegative = static fn (array $data, int $minutes, ?int $debtor, string $kind, ?array $actor = null): array =>
    $repo->saveRotaHours(['direction' => 'remove'] + $payload($data, $minutes, $debtor), $actor ?? $admin, $kind);
$assertDebt = static function (int $minutes, ?int $debtor) use ($repo, $person, $counterparty, $admin, $check): void {
    $mine = $repo->overview($person);
    $check($mine['i_owe_minutes'] === $minutes && $mine['owed_to_me_minutes'] === 0, 'My hours did not display the reversed debt.');
    $check(count($mine['balances']) === ($minutes ? 1 : 0), 'Zero/reversed balances were miscounted.');
    if (!$minutes) return;
    $check($mine['balances'][0]['direction'] === 'i_owe' && $mine['balances'][0]['minutes'] === $minutes
        && $mine['balances'][0]['person'] === ($debtor === null ? 'Company' : 'Counterparty'), 'The person was shown owing the wrong party.');
    $all = array_values(array_filter($repo->overview($admin)['all_balances'], static fn (array $row): bool => $row['debtor_user_id'] === 7));
    $check(count($all) === 1 && $all[0]['creditor_user_id'] === $debtor && $all[0]['minutes'] === $minutes, 'All Balances did not reverse the creditor/debtor.');
    if ($debtor !== null) $check($repo->overview($counterparty)['owed_to_me_minutes'] === $minutes, 'The colleague did not see hours owed to them.');
};

foreach ([['rota_shift', 'D', null], ['rota_shift', 'N', null], ['rota_shift', 'L', null],
    ['rota_do', 'DO', null], ['rota_ss', 'D', 'shift_swap'], ['rota_cs', 'N', 'pattern_changed']] as [$kind, $code, $flag]) {
    foreach ([null, 8] as $debtor) {
        $rota->saveEntry(($flag ? [$flag => true] : []) + $cell($date, $code, 701), $admin);
        $data = $readNegative($date, $kind);
        $option = array_values(array_filter($data['options'], static fn (array $row): bool => $row['debtor_user_id'] === $debtor))[0];
        $check($option['balance_minutes'] === 0, 'Zero-balance company/colleague options were not offered.');
        $data = $deductNegative($data, 180, $debtor, $kind);
        $check($data['status'] === 'approved', 'Administrator deduction required existing positive hours.');
        $assertDebt(180, $debtor);
        $same = $deductNegative($data, 180, $debtor, $kind);
        $check($same['entry_id'] === $data['entry_id'], 'An identical negative save recorded debt twice.');
        // Another cell must see the signed debt, not a clamped zero.
        $otherDate = $clockNow->modify('+1 day')->format('Y-m-d');
        $rota->saveEntry($cell($otherDate, 'D', 701), $admin);
        $other = $readNegative($otherDate, 'rota_shift');
        $option = array_values(array_filter($other['options'], static fn (array $row): bool => $row['debtor_user_id'] === $debtor))[0];
        $check($option['balance_minutes'] === -180 && $option['available_minutes'] === 0, 'The signed projection lost existing debt.');
        $data = $deductNegative($data, 240, $debtor, $kind);
        $assertDebt(240, $debtor);
        $data = $deductNegative($data, 0, $debtor, $kind);
        $assertDebt(0, $debtor);
        $rota->saveCell(['kind' => 'clear'] + $cell($date, '', 701), $admin);
    }
}

$rota->saveEntry($cell($date, 'D', 701), $admin);
$data = $deductNegative($readNegative($date, 'rota_shift'), 180, null, 'rota_shift', $person);
$check($data['status'] === 'pending', 'A zero-balance deduction bypassed approval.');
$assertDebt(0, null);
$rejects(fn () => $repo->review($data['entry_id'], 'approved', '', $person), 'A non-Administrator approved reversed debt.');
$repo->review($data['entry_id'], 'approved', '', $admin);
$assertDebt(180, null);
$rota->saveCell(['kind' => 'clear'] + $cell($date, '', 701), $admin);
$assertDebt(0, null);

$future = $clockNow->modify('+2 days')->format('Y-m-d');
$rota->saveEntry($cell($future, 'L', 701), $admin);
$data = $deductNegative($readNegative($future, 'rota_shift'), 180, 8, 'rota_shift', $person);
$repo->review($data['entry_id'], 'approved', '', $admin);
$assertDebt(0, 8);
$check($readNegative($future, 'rota_shift')['is_scheduled'], 'Future reversed debt did not stay scheduled.');
$scheduled = array_values(array_filter($repo->overview($admin)['all_scheduled_entries'], static fn (array $row): bool => $row['id'] === $data['entry_id']));
$check(count($scheduled) === 1 && $scheduled[0]['entry_type'] === 'rota_shift_minus', 'The future deduction was missing from scheduled balances.');
$clockNow = $clockNow->modify('+2 days');
$assertDebt(180, 8);
$rota->saveCell(['kind' => 'clear'] + $cell($future, '', 701), $admin);
$assertDebt(0, 8);

$repo->adjust($admin, ['creditor_user_id' => 7, 'debtor_user_id' => null, 'direction' => 'remove', 'minutes' => 180,
    'occurred_on' => $clockNow->format('Y-m-d'), 'reason' => 'Company hours owed from zero']);
$assertDebt(180, null);
$repo->adjust($admin, ['creditor_user_id' => 7, 'debtor_user_id' => null, 'direction' => 'add', 'minutes' => 180,
    'occurred_on' => $clockNow->format('Y-m-d'), 'reason' => 'Work off the debt']);
$assertDebt(0, null);

echo "Zero minus 3h: D/N/L, DO, SS/CS, company/colleague debt reversal, signed projections, replacement/removal, approvals, future dates and Administrator corrections passed.\n";
