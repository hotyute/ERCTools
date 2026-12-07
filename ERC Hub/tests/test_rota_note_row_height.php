<?php
declare(strict_types=1);
ob_start(); require __DIR__ . '/test_rota_day_note_rows.php'; ob_end_clean();
$db->exec('DROP TRIGGER reject_day_note_audit');
$viewer = ['id' => 2, 'position' => 'ERC', 'can_edit_rota' => false, 'read_only_modules' => ['rota']];
$observer = ['id' => 3, 'position' => 'Observer', 'observer_modules' => ['rota']];
$row = $repo->addDayNoteRow(['month' => $month], $manager);
$rowId = $row['id'];
$rowKey = ['month' => $month, 'layout' => 'desktop', 'row_id' => $rowId];
$mainKey = array_replace($rowKey, ['row_id' => 0]);
$db->prepare('UPDATE rota_months SET day_note_height_px = 140 WHERE month_start = ?')->execute([$month . '-01']);
$db->prepare('UPDATE rota_day_note_rows SET height_px = 80 WHERE id = ?')->execute([$rowId]);
$originalShifts = $snapshot()['rota_entries'];
$originalNotes = $db->query('SELECT * FROM rota_day_notes')->fetchAll();
$beforeRevision = $repo->revision($month);
$primary = $repo->resizeDayNoteRow($mainKey + ['height_px' => 192], $manager);
$extra = $repo->resizeDayNoteRow($rowKey + ['height_px' => 148], $manager);
$repo->resizeDayNoteRow(array_replace($rowKey, ['layout' => 'mobile', 'height_px' => 64]), $manager);
$repo->resizeDayNoteRow($rowKey + ['height_px' => 108, 'user_id' => $manager['id']], $viewer);
$repo->resizeDayNoteRow($mainKey + ['height_px' => 136], $observer);
$check($primary['height_px'] === 192 && $primary['layout'] === 'desktop' && $extra['row_id'] === $rowId, 'The save must identify its own layout and row.');
$check($repo->noteRowHeights($month, $manager['id']) === ['desktop' => [0 => 192, $rowId => 148], 'mobile' => [$rowId => 64]],
    'Day Details and notes row heights must persist separately for each layout.');
$check($repo->noteRowHeights($month, $viewer['id']) === ['desktop' => [$rowId => 108], 'mobile' => []]
    && $repo->noteRowHeights($month, $observer['id'])['desktop'][0] === 136, 'Read-only users and Observers with Rota access must save to their own accounts.');
$data = $repo->month($month, $viewer);
$rows = array_column($data['day_note_rows'], null, 'id');
$check($data['month_record']['day_note_height_px'] === 140 && $rows[$rowId]['height_px'] === 80, 'Personal resizing must preserve the old shared defaults.');
$check($data['note_row_height_limits'] === ['min' => 32, 'max' => 640], 'The browser should use server-defined height limits.');
$nextMonth = (new DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m');
$repo->resizeDayNoteRow(array_replace($mainKey, ['month' => $nextMonth, 'height_px' => 240]), $manager);
$check($repo->noteRowHeights($month, $manager['id'])['desktop'][0] === 192
    && $repo->noteRowHeights($nextMonth, $manager['id'])['desktop'][0] === 240, 'Heights must remain scoped to their month.');
foreach ([0, 31, 641, -2, 'not a height', 120.5, []] as $invalid) {
    $fails(fn () => $repo->resizeDayNoteRow($mainKey + ['height_px' => $invalid], $manager), 'between');
}
foreach ([[], $viewer + ['disabled_modules' => ['rota']], array_replace($observer, ['observer_modules' => []])] as $denied) {
    $fails(fn () => $repo->resizeDayNoteRow($mainKey + ['height_px' => 200], $denied), 'permission');
}
$fails(fn () => $repo->resizeDayNoteRow(array_replace($rowKey, ['month' => $nextMonth, 'height_px' => 200]), $manager), 'row’s month');
$fails(fn () => $repo->resizeDayNoteRow(array_replace($rowKey, ['layout' => 'other', 'height_px' => 200]), $viewer), 'mobile or desktop');
foreach ([32, 48, 64, 640, null] as $height) {
    $repo->resizeDayNoteRow($rowKey + ['height_px' => $height], $manager);
    $rowHeights = $repo->noteRowHeights($month, $manager['id'])['desktop'];
    $check(array_key_exists($rowId, $rowHeights) && $rowHeights[$rowId] === $height, 'Height limits and explicit automatic sizing must round-trip exactly.');
}
$check($repo->noteRowHeights($month, $manager['id'])['mobile'][$rowId] === 64
    && $repo->noteRowHeights($month, $viewer['id'])['desktop'][$rowId] === 108, 'Reset should leave other layouts and accounts alone.');
$check($repo->revision($month) === $beforeRevision, 'A personal height change must not trigger a shared Rota refresh.');
$db->exec("CREATE TEMP TRIGGER reject_resize BEFORE UPDATE ON hub_user_preferences BEGIN SELECT RAISE(ABORT, 'Save rejected'); END");
try { $repo->resizeDayNoteRow($mainKey + ['height_px' => 300], $manager); throw new RuntimeException('Rejected save was ignored.'); }
catch (PDOException) {}
$check(!$db->inTransaction() && $repo->noteRowHeights($month, $manager['id'])['desktop'][0] === 192, 'A failed save must roll back the height.');
$db->exec('DROP TRIGGER reject_resize');

$shared = ['month' => $month, 'row_id' => $rowId, 'height_px' => 166];
foreach ([$viewer, $observer, array_replace($viewer, ['can_write_rota' => true])] as $denied) {
    $fails(fn () => $repo->resizeSharedDayNoteRow($shared, $denied), 'permission');
}
$fails(fn () => $repo->resizeSharedDayNoteRow(array_replace($shared, ['month' => $nextMonth]), $manager), 'row’s month');
$fails(fn () => $repo->resizeSharedDayNoteRow(array_replace($shared, ['height_px' => 641]), $manager), 'between');
$db->exec("CREATE TEMP TRIGGER reject_shared_resize_audit BEFORE INSERT ON rota_audit_log WHEN NEW.action = 'day_note_row_resized' BEGIN SELECT RAISE(ABORT, 'Audit rejected'); END");
$preferencesBefore = $db->query('SELECT * FROM hub_user_preferences ORDER BY user_id, preference_key')->fetchAll();
try { $repo->resizeSharedDayNoteRow($shared, $manager); throw new RuntimeException('The global resize survived a failed audit.'); }
catch (PDOException) {}
$check(!$db->inTransaction() && (int) $db->query("SELECT height_px FROM rota_day_note_rows WHERE id = $rowId")->fetchColumn() === 80
    && $db->query('SELECT * FROM hub_user_preferences ORDER BY user_id, preference_key')->fetchAll() === $preferencesBefore,
    'A failed global resize must restore the shared height and every personal height.');
$db->exec('DROP TRIGGER reject_shared_resize_audit');

$repo->resizeSharedDayNoteRow($shared, $manager);
$check(array_column($repo->month($month, $viewer)['day_note_rows'], null, 'id')[$rowId]['height_px'] === 166
    && $repo->noteRowHeights($month, $viewer['id']) === ['desktop' => [], 'mobile' => []]
    && $repo->noteRowHeights($month, $manager['id']) === ['desktop' => [0 => 192], 'mobile' => []],
    'The global height must replace both layouts for all users on the chosen row.');
$check($repo->revision($month) > $beforeRevision, 'Changing a shared height must refresh live viewers.');
$repo->resizeDayNoteRow($rowKey + ['height_px' => 112], $viewer);
$check($repo->noteRowHeights($month, $viewer['id'])['desktop'][$rowId] === 112, 'A viewer can choose a new personal height after a shared resize.');
$repo->resizeSharedDayNoteRow(['month' => $month, 'row_id' => 0, 'height_px' => 140], $manager);
$check($repo->noteRowHeights($month, $manager['id']) === ['desktop' => [], 'mobile' => []]
    && $repo->noteRowHeights($month, $observer['id']) === ['desktop' => [], 'mobile' => []]
    && $repo->noteRowHeights($nextMonth, $manager['id'])['desktop'][0] === 240
    && $repo->noteRowHeights($month, $viewer['id'])['desktop'][$rowId] === 112,
    'Reapplying a shared height must replace current personal values for that row and month only.');
$repo->resizeSharedDayNoteRow(['month' => $month, 'row_id' => 0, 'height_px' => null], $manager);
$check($repo->month($month, $viewer)['month_record']['day_note_height_px'] === null, 'Managers can restore automatic height for everyone.');

$repo->removeDayNoteRow($rowId, $manager);
$check($repo->noteRowHeights($month, $viewer['id']) === ['desktop' => [], 'mobile' => []], 'Removing a row must clear its personal heights.');
$check($snapshot()['rota_entries'] === $originalShifts && $db->query('SELECT * FROM rota_day_notes')->fetchAll() === $originalNotes, 'Resizing must not alter shifts or note content.');
echo "Notes row heights: private and global sizing, layout and month scope, permissions, live revisions, and rollback passed.\n";
