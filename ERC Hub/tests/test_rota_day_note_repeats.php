<?php

declare(strict_types=1);

ob_start(); require __DIR__ . '/test_rota_position_accounts.php'; ob_end_clean();
$db->exec('DROP TRIGGER reject_position_audit');
$reset();

$year = (int) substr($today, 0, 4) + 1;
$jan = "$year-01";
$feb = "$year-02";
$mar = "$year-03";
$nextJan = ($year + 1) . '-01';
$febEnd = (new DateTimeImmutable("$feb-01"))->modify('last day of this month')->format('Y-m-d');
$revision = $repo->revision($feb);
$schedule = static fn (string $rule, string $until, array $options = []): array => [
    'repeat_schedule' => $options + ['repeat_rule' => $rule, 'repeat_until' => $until],
];

$repo->saveDaySettings(['date' => "$jan-03", 'note' => 'Manual note'], $manager);
$repo->saveDaySettings(['date' => "$jan-02", 'note_ends_on' => "$jan-03", 'note' => 'Daily display',
    'background_color' => '#FFDDEE'] + $schedule('daily', "$jan-05"), $manager);
$repo->saveDaySettings(['date' => "$jan-09", 'note' => 'Weekly handover'] + $schedule('weekly', "$jan-23"), $manager);
$repo->saveDaySettings(['date' => "$jan-20", 'note' => 'Annual review'] + $schedule('yearly', "$nextJan-20"), $manager);

$row = $repo->addDayNoteRow(['month' => $jan], $manager);
$anchor = ['row_id' => $row['id'], 'date' => "$jan-31", 'note' => 'Monthly checklist', 'note_bold' => true, 'note_text_color' => '#123456'];
$repo->saveDaySettings($anchor + $schedule('monthly', "$mar-31", ['repeat_missing_date_direction' => 'backward']), $manager);
$check($repo->revision($feb) > $revision, 'A scheduled change in January did not reach the February revision.');

$notes = $repo->month($jan, $reader)['day_notes'];
$check($notes["$jan-03"]['note'] === 'Manual note' && $notes["$jan-04"]['note'] === 'Daily display'
    && $notes["$jan-05"]['repeat_source'] === "0:$jan-02", 'The daily occurrence did not preserve an existing note or share its origin.');
foreach ([9, 16, 23] as $day) $check($notes[sprintf('%s-%02d', $jan, $day)]['note'] === 'Weekly handover', 'Weekly handover date missing.');
$check($repo->month($nextJan, $reader)['day_notes']["$nextJan-20"]['note'] === 'Annual review', 'A yearly note did not reach the next year.');

$february = $repo->month($feb, $reader);
$carry = $february['day_note_rows'][0];
$source = $february['day_note_repeat_sources'][$row['id'] . ":$jan-31"];
$check($carry['id'] === $row['id'] && $carry['repeat_only'] && $carry['notes'][$febEnd]['note_bold']
    && $carry['notes'][$febEnd]['note_text_color'] === '#123456' && $source['shift_date'] === "$jan-31",
    'An additional row lost its identity, formatting or master date when repeated into February.');
$check($repo->resizeDayNoteRow(['month' => $feb, 'row_id' => $row['id'], 'layout' => 'mobile', 'height_px' => 55], $reader)['height_px'] === 55,
    'The continued notes row could not use the personal height controls.');
$fails(fn () => $repo->saveDaySettings($anchor + $schedule('monthly', "$mar-31"), $reader), 'permission');
$fails(fn () => $repo->saveDaySettings($anchor + $schedule('monthly', "$jan-30"), $manager), 'repeat end date');

$weeklyOccurrence = ['date' => "$jan-09", 'occurrence_date' => "$jan-16", 'occurrence_start' => "$jan-16"];
$weeklyEdit = $weeklyOccurrence + ['note' => 'Special handover', 'background_color' => '#123456', 'note_italic' => true];
$fails(fn () => $repo->saveDaySettings($weeklyEdit, $reader), 'permission');
$fails(fn () => $repo->saveDaySettings(array_replace($weeklyEdit, ['occurrence_start' => "$jan-17"]), $manager), 'occurrence has changed');
$repo->saveDaySettings($weeklyEdit, $manager);
$notes = $repo->month($jan, $reader)['day_notes'];
$check($notes["$jan-09"]['note'] === 'Weekly handover' && $notes["$jan-23"]['note'] === 'Weekly handover'
    && $notes["$jan-16"]['note'] === 'Special handover' && $notes["$jan-16"]['occurrence_changed']
    && $notes["$jan-16"]['background_color'] === '#123456' && $notes["$jan-16"]['note_italic']
    && $notes["$jan-16"]['occurrence_date'] === "$jan-16", 'Editing one weekly occurrence affected the series or lost its formatting.');
$repo->saveDaySettings($weeklyOccurrence + ['remove_occurrence' => true], $manager);
$notes = $repo->month($jan, $reader)['day_notes'];
$check(!isset($notes["$jan-16"]) && isset($notes["$jan-09"], $notes["$jan-23"]), 'Deleting the edited day note did not preserve its series.');

$monthlyOccurrence = ['row_id' => $row['id'], 'date' => "$jan-31", 'occurrence_date' => $febEnd, 'occurrence_start' => $febEnd];
$repo->saveDaySettings($monthlyOccurrence + ['note' => 'February checklist', 'note_ends_on' => "$mar-01"], $manager);
$check($repo->month($feb, $reader)['day_note_rows'][0]['notes'][$febEnd]['note'] === 'February checklist'
    && $repo->month($mar, $reader)['day_note_rows'][0]['notes']["$mar-01"]['occurrence_end'] === "$mar-01"
    && $repo->month($mar, $reader)['day_note_rows'][0]['notes']["$mar-31"]['note'] === 'Monthly checklist',
    'The adjusted monthly occurrence lost its extra day across the month boundary or changed the March note.');
$repo->saveDaySettings($monthlyOccurrence + ['remove_occurrence' => true], $manager);
$check(!$repo->month($feb, $reader)['day_note_rows'] && !isset($repo->month($mar, $reader)['day_note_rows'][0]['notes']["$mar-01"]),
    'Deleting an adjusted occurrence left part of its block on the Rota.');

$weekend = (new DateTimeImmutable("$feb-07"))->modify('next saturday');
$holiday = $weekend->modify('+2 days')->format('Y-m-d');
$tuesday = $weekend->modify('+3 days')->format('Y-m-d');
$db->prepare("INSERT INTO rota_bank_holidays (holiday_date, title, source) VALUES (?, 'Fixture holiday', 'manual')")->execute([$holiday]);
$repo->saveDaySettings(['date' => $weekend->format('Y-m-d'), 'background_color' => '#BDDFFE']
    + $schedule('weekly', $weekend->format('Y-m-d'), ['repeat_weekend_direction' => 'forward', 'repeat_move_for' => 'weekends_and_bank_holidays']), $manager);
$february = $repo->month($feb, $reader);
$check(isset($february['bank_holidays'][$holiday]) && !isset($february['bank_holidays'][$tuesday])
    && $february['day_notes'][$tuesday]['background_color'] === '#BDDFFE' && !isset($february['day_notes'][$weekend->format('Y-m-d')]),
    'The repeat did not use the Rota’s holidays or accidentally moved the holiday marking.');

$repo->saveDaySettings(array_replace($anchor, ['note' => 'Updated checklist', 'editing_repeat' => true]) + $schedule('monthly', "$mar-31"), $manager);
$check($repo->month($feb, $reader)['day_note_rows'] === [], 'Disabling missing-date adjustment did not skip February.');
$check($repo->month($mar, $reader)['day_note_rows'][0]['notes']["$mar-31"]['note'] === 'Updated checklist', 'A series edit did not update future text.');
$db->exec("CREATE TEMP TRIGGER reject_repeat_audit BEFORE INSERT ON rota_audit_log WHEN NEW.action = 'day_note_schedule_saved' BEGIN SELECT RAISE(ABORT, 'Audit rejected'); END");
try {
    $repo->saveDaySettings(array_replace($anchor, ['note' => 'Rejected change', 'editing_repeat' => true]) + $schedule('monthly', "$mar-31"), $manager);
    throw new RuntimeException('A rejected repeat audit was accepted.');
} catch (PDOException) {
    $check(!$db->inTransaction() && $repo->month($mar, $reader)['day_note_rows'][0]['notes']["$mar-31"]['note'] === 'Updated checklist',
        'A failed repeat update changed the series.');
}
$db->exec('DROP TRIGGER reject_repeat_audit');
$repo->saveDaySettings(['date' => "$jan-31", 'row_id' => $row['id'], 'note' => '', 'editing_repeat' => true, 'repeat_schedule' => ['repeat_rule' => 'none']], $manager);
$check($repo->month($mar, $reader)['day_note_rows'] === [] && count($repo->month($jan, $reader)['day_note_rows']) === 1,
    'Deleting a series must remove all future occurrences and preserve the original additional row.');
$fails(fn () => $repo->saveDaySettings($anchor + ['editing_repeat' => true] + $schedule('monthly', "$mar-31"), $manager), 'changed while this popup');

echo "Rota day-note repeats: four frequencies, individual edits and deletions, cross-month rows, permissions, precedence, live revisions, and transactions passed.\n";
