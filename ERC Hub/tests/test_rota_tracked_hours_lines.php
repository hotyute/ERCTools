<?php

declare(strict_types=1);

require __DIR__ . '/test_rota_modifier_hours.php';

$db->exec("INSERT INTO users VALUES (7, 'claire', 'Claire', 1, 'ERC')");
$db->exec("INSERT INTO rota_staff (id, display_name) VALUES (710, 'Claire')");
$db->exec("INSERT INTO rota_staff_assignments (id, staff_id, user_id, display_name, is_vacant, starts_on)
    VALUES (710, 710, 7, 'Claire', 0, '2020-01-01')");
$date = $clockNow->format('Y-m-d');
$shift = $cell($date, 'D', 710);
$readLines = static fn (string $on): array => $repo->rotaTrackedHours(710, $on, $admin);
$saveLines = static fn (array $data, array $lines, ?array $actor = null): array => $repo->saveRotaTrackedHours([
    'staff_id' => $data['staff_id'], 'date' => $data['date'], 'revision' => $data['revision'], 'lines' => $lines,
], $actor ?? $admin);
$newLine = static fn (string $kind, int $minutes, string $direction = 'add', ?int $debtor = null): array => [
    'entry_id' => 0, 'kind' => $kind, 'minutes' => $minutes, 'direction' => $direction, 'debtor_user_id' => $debtor,
];
$company = static function () use ($repo): int {
    $data = $repo->overview(['id' => 7, 'position' => 'ERC']);
    foreach ($data['balances'] as $balance) {
        if ($balance['company']) return $balance['direction'] === 'owed_to_me' ? $balance['minutes'] : -$balance['minutes'];
    }
    return 0;
};

$rota->saveEntry(['shift_swap' => true, 'pattern_changed' => true] + $shift, $admin);
$legacy = $repo->saveRotaHours($payload($repo->rotaHours(710, $date, $admin, 'rota_shift'), 60), $admin, 'rota_shift');
$initial = $readLines($date);
$check(count($initial['lines']) === 1 && $initial['lines'][0]['entry_id'] === $legacy['entry_id'], 'The migrated line did not open in the editor.');
$draft = [
    ...$initial['lines'], $newLine('rota_shift', 60), $newLine('rota_shift', 150, 'remove'),
    $newLine('rota_ss', 30, 'add', 3), $newLine('rota_cs', 10),
];
$data = $saveLines($initial, $draft);
$ids = array_column($data['lines'], 'entry_id');
$check($ids[0] === $legacy['entry_id'] && count(array_unique($ids)) === 5 && $company() === -20,
    'The ledger replaced a same-type line, dropped a mixed-type line, or calculated the wrong net balance.');
$check($data['options'][0]['balance_minutes'] === 0, 'The projection counted existing lines a second time.');
$check($readLines($date)['lines'] === $data['lines'], 'Reopening the shift lost its saved lines.');
$rejects(fn () => $saveLines($initial, $draft), 'Retrying a stale add duplicated its ledger entries.');
$check($saveLines($data, $data['lines']) === $data, 'An unchanged save replaced a ledger entry.');

$legacy = $repo->rotaHours(710, $date, $admin, 'rota_shift');
$legacyEdit = $repo->saveRotaHours(['direction' => 'remove'] + $payload($legacy, 140), $admin, 'rota_shift');
$data = $readLines($date);
$check(array_column($data['lines'], 'entry_id') === [$ids[0], $ids[1], $legacyEdit['entry_id'], $ids[3], $ids[4]] && $company() === -10,
    'The legacy editor changed a neighbouring tracked hours line.');
[$first, $second, $third, $swap, $cover] = $data['lines'];
$changed = [array_replace($second, ['kind' => 'rota_cs', 'minutes' => 80]), $third, $swap, $cover];
$updated = $saveLines($data, $changed);
$check(array_column($updated['lines'], 'kind') === ['rota_cs', 'rota_shift', 'rota_ss', 'rota_cs'] && $company() === -50
    && $status($first['entry_id']) === 'withdrawn' && $status($second['entry_id']) === 'withdrawn'
    && array_column(array_slice($updated['lines'], 1), 'entry_id') === [$third['entry_id'], $swap['entry_id'], $cover['entry_id']],
    'Editing and removing lines together did not preserve unrelated entries and their order.');

foreach ([$newLine('rota_off', 20, 'remove'), $newLine('rota_shift', 1441), $newLine('rota_shift', 20, 'add', 7),
    $newLine('rota_shift', 20, 'add', 999), $updated['lines'][0], array_replace($cover, ['entry_id' => 99999])] as $invalid) {
    $rejects(fn () => $saveLines($updated, [...$updated['lines'], $invalid]), 'An invalid, ineligible or duplicate line was accepted.');
}
foreach ([['position' => 'ERC', 'can_edit_rota' => false], ['position' => 'Observer', 'can_edit_rota' => true]] as $permission) {
    $actor = $permission + ['id' => 3];
    $rejects(fn () => $repo->rotaTrackedHours(710, $date, $actor), 'Unauthorised account viewed tracked hours lines.');
    $rejects(fn () => $saveLines($updated, [], $actor), 'Unauthorised account removed hours lines.');
}
$db->exec("CREATE TEMP TRIGGER reject_hours_line BEFORE INSERT ON hub_leave_hours_entries WHEN NEW.minutes = 137
    BEGIN SELECT RAISE(ABORT, 'Test write failure'); END");
$auditCount = (int) $db->query('SELECT COUNT(*) FROM rota_audit_log')->fetchColumn();
$notificationCount = (int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn();
try {
    $saveLines($updated, [$newLine('rota_shift', 12), $newLine('rota_shift', 137)]);
    throw new RuntimeException('The injected write failure did not occur.');
} catch (PDOException $error) {
    $check(str_contains($error->getMessage(), 'Test write failure') && !$db->inTransaction(), 'A write failure left an open transaction.');
}
$db->exec('DROP TRIGGER reject_hours_line');
$check($readLines($date) === $updated && $company() === -50
    && (int) $db->query('SELECT COUNT(*) FROM rota_audit_log')->fetchColumn() === $auditCount
    && (int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn() === $notificationCount,
    'A failed batch partially removed or recorded lines, audits or notifications.');

$rota->saveEntry(['shift_swap' => true] + $shift, $admin);
$check(array_column($readLines($date)['lines'], 'kind') === ['rota_shift', 'rota_ss'] && $company() === -140
    && $status($cover['entry_id']) === 'withdrawn' && $status($updated['lines'][0]['entry_id']) === 'withdrawn',
    'Dropping the pattern-change flag did not cancel all lines of that type.');
$rota->saveCell(['kind' => 'clear'] + $shift, $admin);
$check($company() === 0 && $status($third['entry_id']) === 'withdrawn' && $status($swap['entry_id']) === 'withdrawn', 'Clearing the shift did not cancel all remaining lines.');

$due = $clockNow->modify('+2 days')->format('Y-m-d');
$future = ['shift_swap' => true] + $cell($due, 'D', 710);
$rota->saveEntry(['pending_confirmation' => true] + $future, $admin);
$held = $saveLines($readLines($due), [$newLine('rota_shift', 70), $newLine('rota_ss', 20, 'remove'), $newLine('rota_ss', 10, 'remove')], $alice);
$check($held['awaiting_reply'] && array_column($held['lines'], 'status') === ['pending', 'pending', 'pending'], 'Rota editors bypassed approval for a multi-line shift.');
$heldIds = array_column($held['lines'], 'entry_id');
foreach ($heldIds as $id) $check($repo->review($id, 'approved', '', $admin)['awaiting_reply'], 'Approval lifted the hold on a line.');
$clockNow = new DateTimeImmutable($due, new DateTimeZone('Europe/London'));
$check($company() === 0, 'Held lines affected the balance on their effective date.');
$revision = $live->revision('leave');
$rota->saveEntry(['confirmed' => true] + $future, $admin);
$current = $readLines($due);
$check($company() === 40 && !$current['awaiting_reply'] && array_column($current['lines'], 'entry_id') === $heldIds
    && $live->revision('leave') === $revision + 1, 'Confirming the shift did not apply and publish all original hours lines together.');
$rejects(fn () => $saveLines($held, $held['lines']), 'A stale editor changed hours after approval and shift confirmation.');
$check($saveLines($current, [])['lines'] === [] && $company() === 0 && $readLines($due)['can_set'], 'Removing all lines changed the shift or left hours in the balance.');

echo "Multi-line Rota tracked hours passed: legacy links, duplicate and mixed types, stable edits, reversals, rollback, permissions, approvals and reply holds.\n";
