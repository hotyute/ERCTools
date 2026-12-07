<?php

declare(strict_types=1);

require __DIR__ . '/test_rota_temporary_staff.php';
$db->exec('PRAGMA foreign_keys = ON');

$monthStaff = static fn (string $month): array => array_column($repo->month($month, $manager)['staff'], 'id');
$periodsFor = static fn (int $staffId): array => array_values(array_filter($repo->temporaryStaff($manager),
    static fn (array $person): bool => $person['id'] === $staffId))[0]['assignments'];
$ranges = static fn (int $staffId): array => array_map(static fn (array $part): array => [$part['starts_on'], $part['ends_on']], $periodsFor($staffId));
$dates = static fn (string $from, string $through, string $previousFrom, string $previousThrough, string $month = '2027-01'): array => [
    'month' => $month, 'starts_on' => $from, 'ends_on' => $through, 'previous_starts_on' => $previousFrom, 'previous_ends_on' => $previousThrough,
];

// A period can carry an empty row into a month. Removing that month trims the dates and keeps the earlier shift.
$example = $repo->addTemporaryStaff(['shifts' => [['date' => '2026-12-30', 'effect' => 'day']]]
    + $cover('2026-12-29', '2027-01-03', 'Cross-month example'), $manager);
$exampleId = $example['id'];
$preview = $repo->temporaryCoverRemovalPreview($exampleId, '2027-01', $manager);
$check(in_array($exampleId, $monthStaff('2027-01'), true) && $preview['shifts'] === 0, 'Empty-month example was not reproduced.');
$repo->removeTemporaryCoverMonth($exampleId, $preview, $manager);
$check(!in_array($exampleId, $monthStaff('2027-01'), true) && in_array($exampleId, $monthStaff('2026-12'), true)
    && $ranges($exampleId) === [['2026-12-29', '2026-12-31']], 'Removing January affected earlier cover.');

// Edit one saved range, using a second period on the same identity to exercise overlap and independent dates.
$first = $repo->addTemporaryStaff(['shifts' => [['date' => '2027-01-14', 'effect' => 'day']]]
    + $cover('2027-01-12', '2027-01-16', 'Editable cover'), $manager);
$id = $first['id'];
$repo->addTemporaryStaff(['reuse_staff_id' => $id] + $cover('2027-01-21', '2027-01-23'), $manager);
$repo->saveCell(['staff_id' => $id, 'date' => '2027-01-15', 'kind' => 'text', 'text' => 'Keep this in the cover range'], $manager);
$repo->savePrivateNote(['staff_id' => $id, 'date' => '2027-01-16', 'content' => 'One private note'], $manager);
$changed = $repo->updateTemporaryCoverDates($id, $first['period_id'], $dates('2027-01-13', '2027-01-18', '2027-01-12', '2027-01-16'), $manager);
$check($changed['id'] === $first['period_id'] && $ranges($id) === [['2027-01-13', '2027-01-18'], ['2027-01-21', '2027-01-23']],
    'Saving a range changed a different period or replaced its identity.');
$changeFirst = static fn (string $from, string $through): array => $repo->updateTemporaryCoverDates($id, $first['period_id'],
    $dates($from, $through, '2027-01-13', '2027-01-18'), $manager);
$fails(fn () => $changeFirst('2027-01-13', '2027-01-21'), 'overlap');
$fails(fn () => $changeFirst('2027-01-15', '2027-01-18'), '14 Jan 2027');
$fails(fn () => $changeFirst('2027-01-13', '2027-01-14'), '15 Jan 2027');
$fails(fn () => $changeFirst('2027-01-13', '2027-01-15'), '16 Jan 2027');
$fails(fn () => $changeFirst('2027-01-19', '2027-01-18'), 'valid start');
$fails(fn () => $changeFirst('2026-12-31', '2027-01-18'), 'within the selected rota month');
$fails(fn () => $changeFirst('2027-01-13', '2027-02-01'), 'within the selected rota month');
$fails(fn () => $repo->updateTemporaryCoverDates($id, $first['period_id'],
    $dates('2027-02-03', '2027-02-08', '2027-01-13', '2027-01-18', '2027-02'), $manager), 'outside the selected rota month');
$fails(fn () => $repo->updateTemporaryCoverDates($id, $first['period_id'], $dates('2027-01-13', '2027-01-18', '2027-01-12', '2027-01-16'), $manager), 'has changed');
$fails(fn () => $repo->updateTemporaryCoverDates($exampleId, $first['period_id'], $dates('2027-01-13', '2027-01-18', '2027-01-13', '2027-01-18'), $manager), 'has changed');
$fails(fn () => $repo->updateTemporaryCoverDates($id, $first['period_id'], [], $reader), 'permission');
$fails(fn () => $repo->temporaryCoverRemovalPreview($id, '2027-01', $reader), 'permission');
$fails(fn () => $repo->temporaryCoverRemovalPreview($permanentId, '2027-01', $manager), 'temporary rota person');
$fails(fn () => $repo->temporaryCoverRemovalPreview($id, 'bad-month', $manager), 'valid rota month');
$fails(fn () => $repo->removeTemporaryCoverMonth($id, ['month' => '2027-01', 'revision' => 'x'], $reader), 'permission');
$observer = ['id' => 2, 'position' => 'Observer', 'can_edit_rota' => true];
$fails(fn () => $repo->temporaryCoverRemovalPreview($id, '2027-01', $observer), 'permission');
$fails(fn () => $repo->removeTemporaryCoverMonth($id, ['month' => '2027-01', 'revision' => 'x'], $observer), 'permission');
$fails(fn () => $repo->updateTemporaryCoverDates($id, $first['period_id'], $dates('2027-01-13', '2027-01-18', '2027-01-13', '2027-01-18'), $observer), 'permission');

// Confirming removes all periods in that month. Private notes and replies are part of the confirmation and the transaction.
$preview = $repo->temporaryCoverRemovalPreview($id, '2027-01', $manager);
$note = $db->query("SELECT id FROM rota_private_notes WHERE staff_id = $id")->fetchColumn();
$repo->replyToPrivateNote(['staff_id' => $id, 'date' => '2027-01-16', 'note_id' => $note, 'content' => 'A reply'], $manager);
$fails(fn () => $repo->removeTemporaryCoverMonth($id, $preview, $manager), 'changed');
$preview = $repo->temporaryCoverRemovalPreview($id, '2027-01', $manager);
$check($preview['shifts'] === 3 && $preview['text_notes'] === 1 && $preview['private_notes'] === 1 && $preview['replies'] === 1,
    'The preview omitted entries affected by removal.');
$db->exec("CREATE TEMP TRIGGER rota_test_reject_period_delete BEFORE DELETE ON rota_staff_assignments WHEN OLD.staff_id = $id
    BEGIN SELECT RAISE(ABORT, 'Injected cover removal error'); END");
$beforeFailure = $snapshot();
try {
    $repo->removeTemporaryCoverMonth($id, $preview, $manager);
    throw new RuntimeException('The test did not inject a removal failure.');
} catch (PDOException $error) {
    $check(str_contains($error->getMessage(), 'Injected cover removal error') && !$db->inTransaction() && $snapshot() === $beforeFailure,
        'A failed removal wrote changes outside the transaction.');
}
$db->exec('DROP TRIGGER rota_test_reject_period_delete');
$repo->removeTemporaryCoverMonth($id, $preview, $manager);
$check(!in_array($id, $monthStaff('2027-01'), true) && $ranges($id) === [], 'Removing the final period regenerated an empty rota row or removed the reusable identity.');
$check((int) $db->query("SELECT COUNT(*) FROM rota_private_note_replies WHERE note_id = $note")->fetchColumn() === 0, 'A removed private note left its replies behind.');
$fails(fn () => $repo->addTemporaryStaff(['reuse_staff_id' => $id, 'month' => '2027-03']
    + $cover('2027-03-30', '2027-04-01'), $manager), 'within the selected rota month');
$fails(fn () => $repo->addTemporaryStaff(['reuse_staff_id' => $id, 'month' => null]
    + $cover('2027-03-02', '2027-03-04'), $manager), 'valid rota month');
$reused = $repo->addTemporaryStaff(['reuse_staff_id' => $id, 'month' => '2027-03'] + $cover('2027-03-02', '2027-03-04'), $manager);
$check($id === $reused['id'] && $ranges($id) === [['2027-03-02', '2027-03-04']], 'The identity became unavailable for future cover.');

// A period spanning both sides of a month splits into two when that month is removed.
$split = $repo->addTemporaryStaff($cover('2026-12-30', '2027-02-03', 'Split cover'), $manager);
$splitId = $split['id'];
$repo->saveEntry(['staff_id' => $splitId, 'date' => '2027-01-15', 'type_code' => 'D'], $manager);
$repo->removeTemporaryCoverMonth($splitId, $repo->temporaryCoverRemovalPreview($splitId, '2027-01', $manager), $manager);
$check($ranges($splitId) === [['2026-12-30', '2026-12-31'], ['2027-02-01', '2027-02-03']]
    && $db->query("SELECT shift_date FROM rota_entries WHERE staff_id = $splitId ORDER BY shift_date")->fetchAll(PDO::FETCH_COLUMN) === ['2026-12-30', '2027-02-03'],
    'A partial-month removal did not retain both sides of the original cover period.');

// A row removal clears only that period's visible dates, including their shifts and notes.
$selected = $repo->addTemporaryStaff($cover('2026-12-30', '2027-01-06', 'Independent cover'), $manager);
$selectedStaffId = $selected['id'];
$selectedPeriodId = $selected['period_id'];
$other = $repo->addTemporaryStaff(['reuse_staff_id' => $selectedStaffId] + $cover('2027-01-15', '2027-01-17'), $manager);
$month = '2027-01';
$selectedPreview = static fn (): array => $repo->temporaryCoverRemovalPreview($selectedStaffId, $month, $manager, $selectedPeriodId);
$removeSelected = static fn (array $preview): array => $repo->removeTemporaryCoverMonth($selectedStaffId, $preview, $manager, $selectedPeriodId);
$repo->saveCell(['staff_id' => $selectedStaffId, 'date' => '2027-01-02', 'kind' => 'text', 'text' => 'Remove with its cover'], $manager);
$repo->savePrivateNote(['staff_id' => $selectedStaffId, 'date' => '2027-01-06', 'content' => 'Remove with its shift'], $manager);
$repo->savePrivateNote(['staff_id' => $selectedStaffId, 'date' => '2027-01-15', 'content' => 'Keep with the other cover'], $manager);
$preview = $selectedPreview();
$check($preview['period_id'] === $selectedPeriodId && $preview['starts_on'] === '2027-01-01' && $preview['ends_on'] === '2027-01-06'
    && $preview['shifts'] === 1 && $preview['text_notes'] === 1 && $preview['private_notes'] === 1,
    'The removal preview included dates or entries from outside the selected cover.');
$fails(fn () => $repo->removeTemporaryCoverMonth($selectedStaffId, $preview, $manager, $other['period_id']), 'changed');
$fails(fn () => $repo->removeTemporaryCoverMonth($selectedStaffId, $preview, $manager), 'changed');
$fails(fn () => $repo->temporaryCoverRemovalPreview($selectedStaffId, $month, $manager, $first['period_id']), 'no longer available');
$fails(fn () => $repo->temporaryCoverRemovalPreview($selectedStaffId, $month, $observer, $selectedPeriodId), 'permission');
$fails(fn () => $repo->removeTemporaryCoverMonth($selectedStaffId, $preview, $observer, $selectedPeriodId), 'permission');
$db->prepare("UPDATE rota_staff_assignments SET starts_on = '2027-01-06' WHERE id = ?")->execute([$other['period_id']]);
$fails($selectedPreview, 'overlap');
$db->prepare("UPDATE rota_staff_assignments SET starts_on = '2027-01-15' WHERE id = ?")->execute([$other['period_id']]);
$repo->saveEntry(['staff_id' => $selectedStaffId, 'date' => '2027-01-01', 'type_code' => 'D'], $manager);
$fails(fn () => $removeSelected($preview), 'changed');
$removeSelected($selectedPreview());
$check(in_array($selectedStaffId, $monthStaff($month), true)
    && $ranges($selectedStaffId) === [['2026-12-30', '2026-12-31'], ['2027-01-15', '2027-01-17']],
    'Removing one row lost surrounding cover or left the removed dates booked.');
$check($db->query("SELECT shift_date FROM rota_entries WHERE staff_id = $selectedStaffId ORDER BY shift_date")->fetchAll(PDO::FETCH_COLUMN)
        === ['2026-12-30', '2027-01-15', '2027-01-17']
    && !(int) $db->query("SELECT COUNT(*) FROM rota_cell_notes WHERE staff_id = $selectedStaffId")->fetchColumn()
    && $db->query("SELECT shift_date FROM rota_private_notes WHERE staff_id = $selectedStaffId")->fetchAll(PDO::FETCH_COLUMN) === ['2027-01-15'],
    'Row removal deleted entries outside its dates or left entries on the removed dates.');
$fails($selectedPreview, 'no longer available');
$lastRow = $repo->temporaryCoverRemovalPreview($selectedStaffId, $month, $manager, $other['period_id']);
$repo->removeTemporaryCoverMonth($selectedStaffId, $lastRow, $manager, $other['period_id']);
$check(!in_array($selectedStaffId, $monthStaff($month), true) && $ranges($selectedStaffId) === [['2026-12-30', '2026-12-31']],
    'Removing the last row did not take the member out of the selected month.');

// Edit the visible slice of a period spanning three months. The surrounding shifts and cover remain dated as before.
$lapped = $repo->addTemporaryStaff($cover('2026-12-29', '2027-02-04', 'Three-month cover'), $manager);
$lappedId = $lapped['id'];
$editSlice = static fn (string $from, string $through, string $previousFrom, string $previousThrough): array =>
    $repo->updateTemporaryCoverDates($lappedId, $lapped['period_id'], $dates($from, $through, $previousFrom, $previousThrough), $manager);
$repo->saveEntry(['staff_id' => $lappedId, 'date' => '2027-01-15', 'type_code' => 'D'], $manager);
$allShiftDates = static fn (): array => $db->query("SELECT shift_date FROM rota_entries WHERE staff_id = $lappedId ORDER BY shift_date")->fetchAll(PDO::FETCH_COLUMN);
$before = $periodsFor($lappedId);
$same = $editSlice('2027-01-01', '2027-01-31', '2027-01-01', '2027-01-31');
$check($same['id'] === $lapped['period_id'] && $same['starts_on'] === '2027-01-01' && $same['ends_on'] === '2027-01-31'
    && $periodsFor($lappedId) === $before, 'A no-op month edit split or widened the period.');
$edited = $editSlice('2027-01-01', '2027-01-28', '2027-01-01', '2027-01-31');
$check($edited['starts_on'] === '2027-01-01' && $edited['ends_on'] === '2027-01-28'
    && $ranges($lappedId) === [['2026-12-29', '2027-01-28'], ['2027-02-01', '2027-02-04']],
    'An edit adjoining December separated its cover unnecessarily or affected February.');
$editSlice('2027-01-04', '2027-01-27', '2027-01-01', '2027-01-28');
$check($ranges($lappedId) === [['2026-12-29', '2026-12-31'], ['2027-01-04', '2027-01-27'], ['2027-02-01', '2027-02-04']]
    && $allShiftDates() === ['2026-12-29', '2027-01-15', '2027-02-04'],
    'Editing January changed coverage or logged shifts outside the edited dates.');

echo "Temporary cover edits, additions, individual period removal, month removal, preview, rollback and reuse passed.\n";
