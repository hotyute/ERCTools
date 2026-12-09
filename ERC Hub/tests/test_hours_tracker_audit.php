<?php

declare(strict_types=1);

// Reuse the isolated ledger, real Rota writes and existing lifecycle checks.
require __DIR__ . '/test_rota_extra_duty_hours.php';

$audit = static fn (): array => $repo->overview($admin)['audit_trail'];
$auditRows = static fn (): array => $db->query('SELECT * FROM rota_audit_log ORDER BY id')->fetchAll();
$hoursEvents = static fn (): array => $db->query("SELECT * FROM rota_audit_log
    WHERE action IN ('rota_hours_credited','rota_hours_deducted','rota_hours_cancelled') ORDER BY id")->fetchAll();
$findAudit = static function (int $id) use ($audit, $check): array {
    $matches = array_values(array_filter($audit(), static fn (array $event): bool => $event['key'] === 'rota:' . $id));
    $check(count($matches) === 1, 'A Rota event was missing or duplicated in the Hours Tracker audit trail.');
    return $matches[0];
};
$beforeRead = $auditRows();
$initial = $audit();
$check(count(array_filter($initial, static fn (array $event): bool => $event['source'] === 'rota')) > 0, 'Existing Rota hours history was not included.');
$check(count(array_filter($initial, static fn (array $event): bool => $event['source'] === 'adjustment')) > 0, 'Manual adjustments disappeared from the shared audit trail.');
$check($auditRows() === $beforeRead, 'Reading the Hours Tracker audit wrote duplicate Rota records.');
$date = $clockNow->format('Y-m-d');
$db->exec("INSERT INTO rota_shift_types (code, name, rota_effect, color, text_color) VALUES ('OFF', 'Rest day', 'none', '#E6EBF0', '#536273')");

foreach (ERCHub\HoursTrackerRepository::rotaHoursModes() as $kind => $mode) {
    $code = $mode['codes'][0] ?? 'D';
    $rota->saveCell(['kind' => 'clear'] + $cell($date), $admin);
    $rota->saveEntry(($mode['flag'] ? [$mode['flag'] => true] : []) + $cell($date, $code), $admin);
    $direction = $mode['increase'] ? 'add' : 'remove';
    $save = static fn (array $data, int $minutes, ?array $actor = null): array => $repo->saveRotaHours(
        ['direction' => $direction] + $payload($data, $minutes), $actor ?? $admin, $kind);
    $data = $save($repo->rotaHours(10, $date, $admin, $kind), 60);
    $event = $hoursEvents()[array_key_last($hoursEvents())];
    $visible = $findAudit((int) $event['id']);
    $check($visible['action'] === ($direction === 'add' ? 'rota_hours_credited' : 'rota_hours_deducted')
        && $visible['actor_user_id'] === 1 && $visible['actor_username'] === 'admin' && $visible['occurred_on'] === $date,
        'The shared trail lost the action, actor or effective Rota date.');
    $check(str_contains($visible['summary'], $mode['label']) && str_contains($visible['summary'], '60 minutes'), 'The audit lost the original amount or hours kind.');
    $check(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $visible['recorded_at']) === 1, 'Audit event time was not an unambiguous UTC timestamp.');
    $beforeRepeat = $auditRows();
    $same = $save($data, 60);
    $check($same['entry_id'] === $data['entry_id'] && $auditRows() === $beforeRepeat, 'An unchanged save added an audit event.');
    $data = $save($data, 90, $alice);
    $events = array_slice($hoursEvents(), -2);
    $check($events[0]['action'] === 'rota_hours_cancelled' && $events[1]['action'] === $visible['action'], 'An edit lost either the old cancellation or the new change.');
    foreach ($events as $event) {
        $visible = $findAudit((int) $event['id']);
        $check($visible['actor_user_id'] === 2 && $visible['actor_username'] === 'alice', 'An edit was attributed to the original editor instead of the actor.');
    }
    $check($data['status'] === 'pending' && str_contains($visible['summary'], 'submitted for approval'), 'Pending Rota activity was hidden or mislabelled.');
    $data = $save($data, 0);
    $events = $hoursEvents();
    $removed = $findAudit((int) $events[array_key_last($events)]['id']);
    $check($removed['action'] === 'rota_hours_cancelled' && str_contains($removed['summary'], '90 minutes')
        && str_contains($removed['summary'], 'Alice'), 'A removal lost its original amount or subject.');
    $check($data['minutes'] === 0, 'Auditing a removal changed the hours lifecycle.');
}

// Clearing a shift produces a permanent hours cancellation, not an unrelated shift edit.
$rota->saveEntry($cell($date, 'D'), $admin);
$data = $repo->saveRotaHours(['direction' => 'remove'] + $payload($repo->rotaHours(10, $date, $admin, 'rota_shift'), 180), $admin, 'rota_shift');
$rota->saveCell(['kind' => 'clear'] + $cell($date), $admin);
$events = $hoursEvents();
$removedId = (int) $events[array_key_last($events)]['id'];
$check($findAudit($removedId)['action'] === 'rota_hours_cancelled', 'Clearing a shift did not appear in the Hours Tracker audit.');
$db->exec("INSERT INTO rota_audit_log (action, summary, actor_user_id, actor_username) VALUES ('private_note_reply_added', 'Private discussion must stay private', 1, 'admin')");
$check(array_filter($audit(), static fn (array $event): bool => ($event['action'] ?? '') === 'private_note_reply_added') === [], 'An unrelated/private Rota event leaked into the hours trail.');
$oldAudit = $findAudit($removedId);
$db->exec('UPDATE rota_staff_assignments SET user_id=3 WHERE id=1');
$check($findAudit($removedId) === $oldAudit, 'A later reassignment rewrote or hid the audit event.');
$db->exec('UPDATE rota_staff_assignments SET user_id=2 WHERE id=1');

foreach ([$alice, ['id' => 3, 'position' => 'ERC', 'can_manage_leave_balances' => true],
    ['id' => 3, 'position' => 'Observer', 'can_manage_leave_balances' => true]] as $viewer) {
    $check($repo->overview($viewer)['audit_trail'] === [], 'Non-Administrator balance access exposed private audit history.');
}

// The shared trail reads existing sources; a failed write must roll back both trails and the ledger.
$rota->saveEntry($cell($date, 'D'), $admin);
$data = $repo->rotaHours(10, $date, $admin, 'rota_shift');
$snapshot = static fn (): array => [$auditRows(), $db->query('SELECT * FROM hub_leave_hours_entries ORDER BY id')->fetchAll(),
    $db->query('SELECT * FROM hub_rota_hours_deductions ORDER BY staff_id,shift_date,entry_type')->fetchAll(),
    $db->query('SELECT * FROM hub_notifications ORDER BY id')->fetchAll()];
$beforeFailure = $snapshot();
$db->exec("CREATE TEMP TRIGGER reject_hours_audit BEFORE INSERT ON rota_audit_log WHEN NEW.action='rota_hours_deducted'
    BEGIN SELECT RAISE(ABORT, 'Audit failure'); END");
try {
    $repo->saveRotaHours(['direction' => 'remove'] + $payload($data, 30), $admin, 'rota_shift');
    throw new RuntimeException('A rejected audit was ignored.');
} catch (PDOException) {}
$check(!$db->inTransaction() && $snapshot() === $beforeFailure, 'An audit failure left hours, links, notifications or audit events behind.');
$db->exec('DROP TRIGGER reject_hours_audit');
$all = $audit();
$check(count(array_unique(array_column($all, 'key'))) === count($all), 'The audit log duplicated keys.');
for ($index = 1; $index < count($all); ++$index) {
    $check($all[$index - 1]['recorded_at'] >= $all[$index]['recorded_at'], 'Audit activity was not sorted by recorded time.');
}

echo "Hours Tracker audit: existing/manual and all Rota kinds, additions, edits, removals, shift clearing, actors/dates, privacy, read-only reuse, no-op saves and atomic rollback passed.\n";

// Explicit approval history is independent of the current ledger status.
$approval = static fn (int $id): array => array_column($repo->approvalAudit($admin)['entries'], null, 'id')[$id];
$newClaim = static fn (string $note): array => $repo->create($alice, [
    'relationship' => 'company_owes_me', 'entry_type' => 'earned',
    'minutes' => 135, 'occurred_on' => $date, 'note' => $note,
]);
$claim = $newClaim('Submitted from the company ledger');
$declined = $repo->review($claim['id'], 'declined', 'Shift was already recorded.', $admin);
$recordedDecline = $approval($claim['id']);
$check($recordedDecline['decision'] === 'declined' && $recordedDecline['status'] === 'declined'
    && $recordedDecline['review_note'] === 'Shift was already recorded.' && $recordedDecline['reviewer_name'] === 'Admin'
    && $recordedDecline['reviewed_by_user_id'] === 1 && $recordedDecline['submitter_name'] === 'Alice'
    && $recordedDecline['debtor_name'] === 'Company' && $recordedDecline['minutes'] === 135
    && $recordedDecline['occurred_on'] === $date && $recordedDecline['note'] === $declined['note']
    && $recordedDecline['reviewed_at'] === str_replace(' ', 'T', $declined['reviewed_at']) . 'Z',
    'A decline lost its decision, reviewer, affected balance, effective date, original notes or timestamp.');

$shiftApproval = $repo->saveRotaHours(['direction' => 'add'] + $payload($repo->rotaHours(10, $date, $alice, 'rota_shift'), 90), $alice, 'rota_shift');
$repo->review($shiftApproval['entry_id'], 'approved', 'Leave the original approval note intact.', $admin);
$rota->saveCell(['kind' => 'clear'] + $cell($date), $admin);
$withdrawnApproval = $approval($shiftApproval['entry_id']);
$check($withdrawnApproval['decision'] === 'approved' && $withdrawnApproval['status'] === 'withdrawn'
    && $withdrawnApproval['review_note'] === 'Leave the original approval note intact.',
    'A Rota edit must preserve the original approval and note in the audit.');

$spent = $repo->create($alice, ['relationship' => 'company_owes_me', 'entry_type' => 'earned', 'minutes' => 25,
    'occurred_on' => $clockNow->modify('+3 days')->format('Y-m-d'), 'note' => 'Approved future hours']);
$repo->review($spent['id'], 'approved', 'Checked against the rota.', $admin);
$repo->cancelScheduled($spent['id'], $admin);
$cancelledApproval = $approval($spent['id']);
$check($cancelledApproval['decision'] === 'approved' && $cancelledApproval['status'] === 'cancelled'
    && $cancelledApproval['review_note'] === 'Checked against the rota.', 'Cancelling future hours hid their original approval.');

$db->exec("UPDATE users SET display_name = 'Renamed administrator' WHERE id = 1");
$check($approval($claim['id']) === $recordedDecline, 'Renaming an account rewrote the audit reviewer.');
$db->exec("UPDATE users SET display_name = 'Admin' WHERE id = 1");
foreach ([$alice, ['id' => 3, 'position' => 'ERC', 'can_manage_leave_balances' => true],
    ['id' => 3, 'position' => 'Observer']] as $viewer) {
    try {
        $repo->approvalAudit($viewer);
        throw new LogicException('A non-Administrator read the approval audit.');
    } catch (InvalidArgumentException) {}
}

$reviewTables = static fn (): array => [$snapshot(), $db->query('SELECT * FROM hub_leave_hours_approval_log ORDER BY hours_entry_id')->fetchAll()];
$beforeRepeat = $reviewTables();
try {
    $repo->review($claim['id'], 'declined', 'A second attempt', $admin);
    throw new LogicException('A repeated decision was accepted.');
} catch (InvalidArgumentException) {}
$check($reviewTables() === $beforeRepeat, 'Retrying a review changed the ledger, audit or notifications.');
$pending = $newClaim('Keep pending if the audit write fails');
$beforeRejection = $reviewTables();
$db->exec("CREATE TEMP TRIGGER reject_approval_audit BEFORE INSERT ON hub_leave_hours_approval_log
    BEGIN SELECT RAISE(ABORT, 'Approval audit failure'); END");
try {
    $repo->review($pending['id'], 'approved', '', $admin);
    throw new LogicException('An approval was committed without its audit record.');
} catch (PDOException $error) {
    $check(str_contains($error->getMessage(), 'Approval audit failure'), 'The test did not reach the audit write.');
}
$check(!$db->inTransaction() && $reviewTables() === $beforeRejection, 'An audit write failure left a partial approval or notification.');
$db->exec('DROP TRIGGER reject_approval_audit');

$legacy = $db->prepare("INSERT INTO hub_leave_hours_entries
    (creditor_user_id, entry_type, minutes, occurred_on, note, status, submitted_by_user_id, reviewed_by_user_id, reviewed_at, review_note, created_at)
    VALUES (2, ?, 45, '2020-11-03', 'Legacy request', ?, ?, ?, ?, ?, '2020-11-03 09:00:00')");
$legacy->execute(['earned', 'cancelled', 1, 1, '2020-11-04 11:00:00', 'Earlier approval']);
$historicId = (int) $db->lastInsertId();
$legacy->execute(['repaid', 'declined', 2, 1, '2020-11-04 11:00:00', 'Earlier decline']);
$historicDecline = (int) $db->lastInsertId();
$legacy->execute(['rota_extra', 'withdrawn', 2, 1, '2020-11-04 11:00:00', 'Later Rota removal message']);
$historicRota = (int) $db->lastInsertId();
$legacy->execute(['rota_extra', 'approved', 1, 1, '2020-11-03 09:00:00', null]);
$automatic = (int) $db->lastInsertId();
$legacy->execute(['adjust_add', 'approved', 1, 1, '2020-11-03 09:00:00', null]);
$directAdjustment = (int) $db->lastInsertId();
for ($i = 0; $i < 30; $i++) {
    $legacy->execute(['earned', 'approved', 2, 1, '2020-11-04 11:00:00', null]);
}
$db->exec($backfillHoursApprovals);
$imported = $reviewTables();
$db->exec($backfillHoursApprovals);
$check($reviewTables() === $imported, 'Reapplying the backfill rewrote decisions or duplicated imported records.');

$page = $repo->approvalAudit($admin);
$firstIds = array_column($page['entries'], 'id');
$check(count($firstIds) === 25 && $page['next_before'] === $firstIds[24], 'The approval audit lost its bounded history cursor.');
$repo->review($pending['id'], 'approved', 'Reviewed after the first page was loaded.', $admin);
$older = $repo->approvalAudit($admin, $page['next_before']);
$ids = [...$firstIds, ...array_column($older['entries'], 'id')];
$entries = array_column([...$page['entries'], ...$older['entries']], null, 'id');
$check(count($ids) === count(array_unique($ids)) && !in_array($pending['id'], $ids, true) && $older['next_before'] === null,
    'A newer approval caused pagination to skip, repeat or mix in newer decisions.');
$check($entries[$historicId]['decision'] === 'approved' && $entries[$historicId]['review_note'] === 'Earlier approval'
    && $entries[$historicDecline]['decision'] === 'declined' && $entries[$historicRota]['decision'] === 'approved'
    && $entries[$historicRota]['review_note'] === null
    && !isset($entries[$automatic]) && !isset($entries[$directAdjustment]),
    'The migration lost recorded decisions or treated automatic actions or a later Rota note as approvals.');
for ($i = 1; $i < count($ids); $i++) {
    $prior = $entries[$ids[$i - 1]];
    $current = $entries[$ids[$i]];
    $check($prior['reviewed_at'] > $current['reviewed_at'] || ($prior['reviewed_at'] === $current['reviewed_at'] && $prior['id'] > $current['id']),
        'Approval decisions are not in descending timestamp and ID order.');
}
$db->exec('PRAGMA foreign_keys = ON');
$db->exec("INSERT INTO rota_staff (id, display_name) VALUES (41, 'Bob')");
$db->exec("INSERT INTO rota_staff_assignments (staff_id, user_id, display_name, starts_on) VALUES (41, 3, 'Bob', '2020-01-01')");
$linkDate = $clockNow->modify('+7 days')->format('Y-m-d');
$coverShift = ['extra_duty' => true, 'shift_swap' => true] + $cell($linkDate, 'N', 41);
$target = $rota->saveEntry($coverShift, $admin);
$unrelated = $rota->saveEntry($cell($linkDate, 'D', 13), $admin);
$claim = $repo->create($alice, ['relationship' => 'colleague_owes_me', 'counterparty_id' => 3,
    'entry_type' => 'earned', 'minutes' => 37, 'occurred_on' => $date, 'note' => 'Reviewed cover hours']);
$choices = $repo->approvalShiftOptions($claim['id'], $linkDate, $admin);
$check(array_map('intval', array_column($choices, 'id')) === [$target['id']], 'The picker did not restrict shifts to people on the request.');
$check(array_column($choices[0]['hours_types'], 'kind') === ['rota_shift', 'rota_extra', 'rota_ss'],
    'The picker did not use the saved shift and its flags to offer compatible hours types.');
$rejects(fn () => $repo->approvalShiftOptions($claim['id'], $linkDate, $alice), 'A Rota editor could inspect approval link options.');
$rejects(fn () => $repo->review($claim['id'], 'approved', '', array_replace($admin, ['can_edit_rota' => false]), $target['id']),
    'An approver without Rota edit access could link a shift.');
$rejects(fn () => $repo->review($claim['id'], 'declined', 'Not agreed', $admin, $target['id']), 'Declining a request linked it to a shift.');
$rejects(fn () => $repo->review($claim['id'], 'approved', '', $admin, $unrelated['id']), 'A request could be linked to an unrelated shift.');
$rejects(fn () => $repo->review($claim['id'], 'approved', '', $admin, null, 'rota_ss'), 'An hours type could be attached without a shift.');
$rejects(fn () => $repo->review($claim['id'], 'approved', '', $admin, $target['id'], 'rota_do'), 'A night shift accepted the DO hours type.');
$rota->saveEntry(['extra_duty' => true] + $cell($linkDate, 'N', 41), $admin);
$rejects(fn () => $repo->review($claim['id'], 'approved', '', $admin, $target['id'], 'rota_ss'), 'Approval accepted an hours type whose shift flag was removed.');
$rota->saveEntry($coverShift, $admin);
$beforeLink = $reviewTables();
$db->exec("CREATE TEMP TRIGGER reject_hours_rota_link BEFORE INSERT ON hub_hours_approval_rota_links
    BEGIN SELECT RAISE(ABORT, 'Link write failed'); END");
try {
    $repo->review($claim['id'], 'approved', '', $admin, $target['id'], 'rota_ss');
    throw new LogicException('Approval succeeded when the selected link could not be stored.');
} catch (PDOException) {
    $check(!$db->inTransaction() && $reviewTables() === $beforeLink, 'A failed link partially approved the request.');
}
$db->exec('DROP TRIGGER reject_hours_rota_link');
$entryCount = (int) $db->query('SELECT COUNT(*) FROM hub_leave_hours_entries')->fetchColumn();
$beforeBalance = $balance(3);
$linked = $repo->review($claim['id'], 'approved', 'Approved after checking cover', $admin, $target['id'], 'rota_ss');
$tracked = $repo->rotaTrackedHours(41, $linkDate, $admin);
$check($linked['id'] === $claim['id'] && $linked['occurred_on'] === $date && (int) $linked['rota_shift']['id'] === $target['id']
    && $balance(3) === $beforeBalance + 37 && (int) $db->query('SELECT COUNT(*) FROM hub_leave_hours_entries')->fetchColumn() === $entryCount,
    'The link changed the effective date or recorded the approved hours more than once.');
$check($tracked['lines'] === [] && array_map('intval', array_column($tracked['linked_approvals'], 'id')) === [$claim['id']]
    && $approval($claim['id'])['rota_shift']['shift_date'] === $linkDate
    && $linked['rota_shift']['hours_label'] === 'Shift swap'
    && $tracked['linked_approvals'][0]['hours_label'] === 'Shift swap'
    && $approval($claim['id'])['rota_shift']['hours_label'] === 'Shift swap',
    'The selected hours type was missing from the linked request or its audit.');
$repayment = $repo->create($alice, ['relationship' => 'colleague_owes_me', 'counterparty_id' => 3,
    'entry_type' => 'repaid', 'minutes' => 1, 'occurred_on' => $date, 'note' => 'Time paid back']);
$repaymentChoices = $repo->approvalShiftOptions($repayment['id'], $linkDate, $admin);
$check(array_column($repaymentChoices[0]['hours_types'], 'kind') === ['rota_shift', 'rota_ss'],
    'Extra duty was offered for a deduction.');
$rejects(fn () => $repo->review($repayment['id'], 'approved', '', $admin, $target['id'], 'rota_extra'),
    'A repayment was linked as Extra duty.');
$repo->withdraw($repayment['id'], $alice);
$rejects(fn () => $repo->review($claim['id'], 'approved', '', $admin, $target['id']), 'Reviewing a stale request duplicated its Rota link.');
$rota->saveCell(['kind' => 'clear'] + $cell($linkDate, 'N', 41), $admin);
$check((int) $db->query('SELECT COUNT(*) FROM hub_hours_approval_rota_links')->fetchColumn() === 0
    && $status($claim['id']) === 'approved' && $balance(3) === $beforeBalance + 37,
    'Removing the shift left a dangling link or changed the approved hours.');

echo "Hours Tracker approval audit passed, including compatible Rota hours types, atomic links and single-entry balances.\n";
