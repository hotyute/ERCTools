<?php
declare(strict_types=1);
ob_start(); require __DIR__ . '/test_rota_position_accounts.php'; ob_end_clean();
$db->exec('DROP TRIGGER reject_position_audit'); $reset();
$month = substr($today, 0, 7);
$dates = [$month . '-05', $month . '-06', $month . '-07'];
$original = $snapshot();
$first = $repo->addDayNoteRow(['month' => $month], $manager);
$second = $repo->addDayNoteRow(['month' => $month], $manager);
$check($first['id'] !== $second['id'] && $second['display_order'] === 2, 'Additions need distinct, ordered row identities.');
$check($first['notes'] === [] && $first['month_start'] === $month . '-01', 'New rows should be empty and belong only to the chosen month.');
$check($original['rota_entries'] === $snapshot()['rota_entries'], 'Creating note rows must not alter shifts.');
$note = ['date' => $dates[0], 'note' => 'Independent public note', 'note_ends_on' => $dates[2],
    'note_font_size_px' => 14, 'note_text_color' => '#112233', 'note_bold' => true];
$primary = $repo->saveDaySettings($note + ['bank_holiday' => false], $manager);
$saved = $repo->saveDaySettings($note + ['row_id' => $first['id'], 'background_color' => '#FFF0AA', 'bank_holiday' => true], $manager);
$other = $repo->saveDaySettings(array_replace($note, ['row_id' => $second['id'], 'note' => 'A different note in the same dates']), $manager);
$check($saved['row_id'] === $first['id'] && $saved['day_note']['note_bold'] && $saved['bank_holiday'] === null, 'Extra notes must use the shared formatter without changing holidays.');
$check((int) $db->query('SELECT COUNT(*) FROM rota_bank_holidays')->fetchColumn() === 0, 'An extra row must never create a Bank Holiday.');
$monthData = $repo->month($month, $reader);
$check(count($monthData['day_note_rows']) === 2, 'Readers should see the saved supplementary rows.');
$check($monthData['day_note_rows'][0]['notes'][$dates[0]]['note_font_size_px'] === 14
    && $monthData['day_note_rows'][1]['notes'][$dates[0]]['note'] === 'A different note in the same dates', 'Rows and their multi-day blocks must stay independent.');
$check($monthData['day_notes'][$dates[0]]['note'] === $note['note'], 'The main Day Details row must remain unchanged.');
$fails(fn () => $repo->saveDaySettings(array_replace($note, ['date' => $dates[1], 'row_id' => $first['id'], 'note' => 'Collision']), $manager), 'different Day Details entry');
$fails(fn () => $repo->saveDaySettings($note + ['row_id' => 999999], $manager), 'no longer available');
$fails(fn () => $repo->saveDaySettings($note + ['row_id' => 0], $manager), 'valid additional');
$adjacent = (new DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m');
$fails(fn () => $repo->saveDaySettings(array_replace($note, ['date' => $adjacent . '-05', 'note_ends_on' => $adjacent . '-07', 'row_id' => $first['id']]), $manager), 'row’s month');
$fails(fn () => $repo->addDayNoteRow(['month' => $month], $reader), 'permission');
$fails(fn () => $repo->saveDaySettings($note + ['row_id' => $first['id']], $reader), 'permission');
$fails(fn () => $repo->removeDayNoteRow($first['id'], $reader), 'permission');
$observer = $manager; $observer['position'] = 'Observer';
$fails(fn () => $repo->addDayNoteRow(['month' => $month], $observer), 'permission');
$adjacentData = $repo->month($adjacent, $reader);
$check($adjacentData['day_note_rows'] === [], 'Empty supplementary rows must not appear in another month.');
$future = $repo->addDayNoteRow(['month' => $adjacent], $manager);
$check($future['display_order'] === 1, 'Row numbering starts independently in each month.');
$repo->saveDaySettings(['date' => $dates[0], 'row_id' => $second['id'], 'note' => '', 'background_color' => ''], $manager);
$check($repo->month($month, $manager)['day_note_rows'][1]['notes'] === [], 'Clearing a note should keep its row for reuse.');
$narrow = new ERCHub\RotaRepository($db, 'Europe/London', textSizeLimits: ['day' => ['min' => 20, 'max' => 24]]);
$check($narrow->saveDaySettings($note + ['row_id' => $first['id']], $manager)['day_note']['note_font_size_px'] === 14, 'Unchanged historic sizes must remain editable on supplementary rows.');
$fails(fn () => $narrow->saveDaySettings($note + ['row_id' => $second['id']], $manager), '20px and 24px');
$beforeDelete = $repo->revision($month);
$repo->removeDayNoteRow($first['id'], $manager);
$check((int) $db->query('SELECT COUNT(*) FROM rota_supplementary_day_notes WHERE row_id=' . $first['id'])->fetchColumn() === 0, 'Removing a row must remove only that row’s notes.');
$remaining = $repo->month($month, $manager);
$check(count($remaining['day_note_rows']) === 1 && $remaining['day_notes'][$dates[0]]['note'] === $note['note'], 'Removing an extra row must preserve other rows and the main note.');
$check($repo->revision($month) > $beforeDelete, 'Add/edit/remove operations must reach the existing live update stream.');
$check($original['rota_entries'] === $snapshot()['rota_entries'] && $original['rota_staff'] === $snapshot()['rota_staff'], 'No staff or shift data may change.');
$repo->saveDaySettings($note + ['row_id' => $second['id']], $manager);
$db->exec("CREATE TEMP TRIGGER reject_day_note_audit BEFORE INSERT ON rota_audit_log WHEN NEW.action IN ('day_note_row_added','day_note_row_removed','day_settings_saved') BEGIN SELECT RAISE(ABORT, 'Audit rejected'); END");
$rowsBefore = $db->query('SELECT * FROM rota_day_note_rows ORDER BY id')->fetchAll();
$notesBefore = $db->query('SELECT * FROM rota_supplementary_day_notes ORDER BY row_id, shift_date')->fetchAll();
foreach ([fn () => $repo->addDayNoteRow(['month' => $month], $manager), fn () => $repo->removeDayNoteRow($second['id'], $manager),
    fn () => $repo->saveDaySettings($note + ['row_id' => $second['id']], $manager)] as $action) {
    try { $action(); throw new RuntimeException('A rejected audit was accepted.'); } catch (PDOException) {}
    $check(!$db->inTransaction() && $db->query('SELECT * FROM rota_day_note_rows ORDER BY id')->fetchAll() === $rowsBefore, 'Failed writes must roll back the row change.');
    $check($db->query('SELECT * FROM rota_supplementary_day_notes ORDER BY row_id, shift_date')->fetchAll() === $notesBefore, 'Failed writes must roll back note changes too.');
}
echo "Supplementary day-details rows: month ownership, ordered additions, shared formatting/blocks, independent notes and colours, read-only access, overlap guards, scoped removal, font limits, live revisions, unchanged shifts and transaction rollback passed.\n";
