<?php
declare(strict_types=1);
ob_start(); require __DIR__ . '/test_rota_day_note_rows.php'; ob_end_clean();
$db->exec('DROP TRIGGER reject_day_note_audit');
$row = $repo->addDayNoteRow(['month' => $month], $manager);
$repo->saveDaySettings(['date' => $dates[0], 'row_id' => $row['id'], 'note' => 'Keep these notes'], $manager);
$repo->resizeDayNoteRow(['month' => $month, 'layout' => 'desktop', 'row_id' => $row['id'], 'height_px' => 32], $manager);
$notesBefore = $db->query('SELECT * FROM rota_supplementary_day_notes ORDER BY row_id, shift_date')->fetchAll();
$shiftsBefore = $snapshot()['rota_entries'];
$beforeRevision = $repo->revision($month);
$saved = $repo->renameDayNoteRow($row['id'], ['month' => $month, 'display_name' => '  Team   Briefing  ', 'previous_name' => $row['display_name']], $manager);
$check($saved['display_name'] === 'Team Briefing' && $saved['row_id'] === $row['id'] && $saved['month'] === $month, 'Names should trim and round-trip with the row identity.');
$data = array_column($repo->month($month, $reader)['day_note_rows'], null, 'id')[$row['id']];
$check($data['display_name'] === 'Team Briefing' && $data['notes'][$dates[0]]['note'] === 'Keep these notes'
    && $repo->noteRowHeights($month, $manager['id'])['desktop'][$row['id']] === 32,
    'Renaming must preserve the notes and any personal height for that row.');
$check($repo->revision($month) > $beforeRevision, 'Renaming must reach the audit trail and live viewers.');
$audit = $db->query("SELECT summary FROM rota_audit_log WHERE action = 'day_note_row_renamed' ORDER BY id DESC LIMIT 1")->fetchColumn();
$check(str_contains($audit, $row['display_name']) && str_contains($audit, 'Team Briefing'), 'The audit should identify the old and new names.');
$revision = $repo->revision($month);
$repo->renameDayNoteRow($row['id'], ['month' => $month, 'display_name' => 'Team Briefing'], $manager);
$check($repo->revision($month) === $revision, 'Saving an unchanged name must not add an audit entry.');
foreach (['', '   ', str_repeat('x', 81), "Bad\0Name", [], 12] as $invalid) {
    try { $repo->renameDayNoteRow($row['id'], ['month' => $month, 'display_name' => $invalid], $manager); throw new RuntimeException('Invalid name accepted.'); }
    catch (InvalidArgumentException) {}
}
foreach ([$reader, array_replace($manager, ['position' => 'Observer'])] as $denied) {
    $fails(fn () => $repo->renameDayNoteRow($row['id'], ['month' => $month, 'display_name' => 'Not allowed'], $denied), 'permission');
}
$fails(fn () => $repo->renameDayNoteRow(0, ['month' => $month, 'display_name' => 'Main row'], $manager), 'valid additional');
$fails(fn () => $repo->renameDayNoteRow(999999, ['month' => $month, 'display_name' => 'Missing'], $manager), 'no longer available');
$fails(fn () => $repo->renameDayNoteRow($row['id'], ['month' => $adjacent, 'display_name' => 'Wrong month'], $manager), 'row’s month');
$fails(fn () => $repo->renameDayNoteRow($row['id'], ['month' => $month, 'display_name' => 'Stale edit', 'previous_name' => $row['display_name']], $manager), 'another editor');
$unicodeName = str_repeat('é', 80);
$repo->renameDayNoteRow($row['id'], ['month' => $month, 'display_name' => $unicodeName], $manager);
$check(array_column($repo->month($month, $reader)['day_note_rows'], null, 'id')[$row['id']]['display_name'] === $unicodeName, 'The name limit should count Unicode characters.');
$db->exec("CREATE TEMP TRIGGER reject_rename_audit BEFORE INSERT ON rota_audit_log WHEN NEW.action = 'day_note_row_renamed' BEGIN SELECT RAISE(ABORT, 'Audit rejected'); END");
try { $repo->renameDayNoteRow($row['id'], ['month' => $month, 'display_name' => 'Rejected name'], $manager); throw new RuntimeException('Rejected audit was ignored.'); }
catch (PDOException) {}
$check(!$db->inTransaction() && array_column($repo->month($month, $reader)['day_note_rows'], null, 'id')[$row['id']]['display_name'] === $unicodeName, 'A failed audit must roll back the rename.');
$check($db->query('SELECT * FROM rota_supplementary_day_notes ORDER BY row_id, shift_date')->fetchAll() === $notesBefore && $snapshot()['rota_entries'] === $shiftsBefore, 'Renaming must preserve every note and shift.');
echo "Notes row names: persistence, audit/live revision, normalisation, Unicode limits, permissions, month scope, stale edits, no-op saves and rollback passed.\n";
