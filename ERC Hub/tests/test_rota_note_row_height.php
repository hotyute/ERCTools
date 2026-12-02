<?php
declare(strict_types=1);
ob_start(); require __DIR__ . '/test_rota_day_note_rows.php'; ob_end_clean();
$db->exec('DROP TRIGGER reject_day_note_audit');
$viewer = ['id' => 2, 'position' => 'ERC', 'can_edit_rota' => false];
$row = $repo->addDayNoteRow(['month' => $month], $manager);
$originalShifts = $snapshot()['rota_entries'];
$originalNotes = $db->query('SELECT * FROM rota_day_notes')->fetchAll();
$beforeRevision = $repo->revision($month);
$primary = $repo->resizeDayNoteRow(['month' => $month, 'row_id' => 0, 'height_px' => 192], $manager);
$extra = $repo->resizeDayNoteRow(['month' => $month, 'row_id' => $row['id'], 'height_px' => 148], $manager);
$data = $repo->month($month, $viewer);
$check($primary['height_px'] === 192 && $data['month_record']['day_note_height_px'] === 192, 'Primary height must persist and be readable without editing powers.');
$rows = array_column($data['day_note_rows'], null, 'id');
$check($rows[$row['id']]['height_px'] === 148 && $extra['row_id'] === $row['id'], 'Additional row heights must persist independently.');
$check($data['note_row_height_limits'] === ['min' => 32, 'max' => 640], 'The browser should use server-defined height limits.');
$nextMonth = (new DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m');
$repo->resizeDayNoteRow(['month' => $nextMonth, 'row_id' => 0, 'height_px' => 240], $manager);
$check($repo->month($month, $viewer)['month_record']['day_note_height_px'] === 192, 'Heights must remain scoped to their month.');
foreach ([0, 31, 641, -2, 'not a height', 120.5, []] as $invalid) {
    try { $repo->resizeDayNoteRow(['month' => $month, 'row_id' => 0, 'height_px' => $invalid], $manager); throw new RuntimeException('Invalid height accepted.'); }
    catch (InvalidArgumentException) {}
}
foreach ([$viewer, array_replace($manager, ['position' => 'Observer'])] as $denied) {
    try { $repo->resizeDayNoteRow(['month' => $month, 'row_id' => 0, 'height_px' => 200], $denied); throw new RuntimeException('Unauthorised resize accepted.'); }
    catch (InvalidArgumentException) {}
}
try { $repo->resizeDayNoteRow(['month' => $nextMonth, 'row_id' => $row['id'], 'height_px' => 200], $manager); throw new RuntimeException('Cross-month row accepted.'); }
catch (InvalidArgumentException) {}
foreach ([32, 48, 64, 640, null] as $height) {
    $repo->resizeDayNoteRow(['month' => $month, 'row_id' => $row['id'], 'height_px' => $height], $manager);
    $check(array_column($repo->month($month, $viewer)['day_note_rows'], null, 'id')[$row['id']]['height_px'] === $height, 'Height limits and reset must round-trip exactly.');
}
$repo->resizeDayNoteRow(['month' => $month, 'row_id' => 0, 'height_px' => null], $manager);
$check($repo->month($month, $viewer)['month_record']['day_note_height_px'] === null, 'Reset should restore automatic primary-row sizing.');
$check($repo->revision($month) > $beforeRevision, 'A height change must be audited and picked up by live viewers.');
$db->exec("CREATE TEMP TRIGGER reject_resize_audit BEFORE INSERT ON rota_audit_log WHEN NEW.action = 'day_note_row_resized' BEGIN SELECT RAISE(ABORT, 'Audit rejected'); END");
try { $repo->resizeDayNoteRow(['month' => $month, 'row_id' => 0, 'height_px' => 300], $manager); throw new RuntimeException('Rejected audit was ignored.'); }
catch (PDOException) {}
$check(!$db->inTransaction() && $repo->month($month, $viewer)['month_record']['day_note_height_px'] === null, 'A failed save must roll back the height.');
$check($snapshot()['rota_entries'] === $originalShifts && $db->query('SELECT * FROM rota_day_notes')->fetchAll() === $originalNotes, 'Resizing must not alter shifts or note content.');
echo "Notes row heights: main/additional persistence, month isolation, limits/reset, read-only display, permissions, live revisions, unchanged content and rollback passed.\n";
