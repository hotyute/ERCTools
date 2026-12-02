<?php

declare(strict_types=1);

// The existing fixtures supply isolated SQLite adapters; no live data is used.
ob_start(); require __DIR__ . '/test_brew_and_message_site_settings.php'; ob_end_clean();
$settingsDb = $db;
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$defaults = ERCHub\RotaTextSizes::normalise();
$check($settings->rotaTextSizeLimits() === $defaults, 'Existing text-size defaults must be unchanged.');
$check(!$settings->rotaCustomTextScalingEnabled() && $settings->rotaCustomTextMinimumPx() === 8, 'Scaling defaults to off with an 8px fitted minimum.');
$textSettings = [
    'rota_text_shift_min' => 10, 'rota_text_shift_max' => 40,
    'rota_text_cell_min' => 8, 'rota_text_cell_max' => 45,
    'rota_text_day_min' => 10, 'rota_text_day_max' => 36,
];
$payload = array_replace($settings->rotaSettings(), $textSettings, ['rota_custom_text_scaling_enabled' => true, 'rota_custom_text_min_px' => 12]);
$saved = $settings->saveRotaBadgeSettings($payload, $admin);
$limits = $settings->rotaTextSizeLimits();
foreach ($textSettings as $key => $value) $check($saved[$key] === (string) $value, 'A text-size bound was not saved.');
$check($limits['shift']['max'] === 40 && $limits['cell']['min'] === 8 && $limits['day']['max'] === 36, 'Saved limits must reach the rota.');
$check($settings->rotaCustomTextScalingEnabled() && $settings->rotaCustomTextMinimumPx() === 12, 'Scaling and its adjustable minimum must be saved.');
$before = $settingsDb->query('SELECT * FROM hub_portal_settings ORDER BY setting_key')->fetchAll();
$audits = (int) $settingsDb->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn();
foreach ([
    ['rota_text_shift_min' => 5], ['rota_text_cell_max' => 73],
    ['rota_text_day_min' => 37], ['rota_text_shift_max' => '12.5'],
    ['rota_text_cell_min' => ''], ['rota_text_day_max' => ['36']],
    ['rota_custom_text_scaling_enabled' => 'invalid'], ['rota_custom_text_min_px' => 0],
    ['rota_custom_text_min_px' => 73], ['rota_custom_text_min_px' => '8.5'],
] as $invalid) {
    try { $settings->saveRotaBadgeSettings(array_replace($payload, $invalid), $admin); throw new RuntimeException('Invalid limits were accepted.'); }
    catch (InvalidArgumentException) {}
    $check(!$settingsDb->inTransaction(), 'Validation left a transaction open.');
    $check($settingsDb->query('SELECT * FROM hub_portal_settings ORDER BY setting_key')->fetchAll() === $before, 'Invalid limits partially changed other settings.');
    $check((int) $settingsDb->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() === $audits, 'Rejected settings must not be audited as saved.');
}
try { $settings->saveRotaBadgeSettings($payload, $reader); throw new LogicException('A reader changed Rota Site Settings.'); }
catch (RuntimeException $error) { if ($error instanceof LogicException) throw $error; }
$legacy = array_diff_key($payload, $textSettings, ['rota_custom_text_scaling_enabled' => true, 'rota_custom_text_min_px' => true]);
$settings->saveRotaBadgeSettings($legacy, $admin);
$check($settings->rotaTextSizeLimits() === $limits, 'An older client must not reset the limits.');
$check($settings->rotaCustomTextScalingEnabled() && $settings->rotaCustomTextMinimumPx() === 12, 'Older clients must preserve both scaling settings.');
$settings->saveRotaBadgeSettings(array_replace($payload, ['rota_custom_text_scaling_enabled' => false]), $admin);
$check(!$settings->rotaCustomTextScalingEnabled() && $settings->rotaCustomTextMinimumPx() === 12, 'Turning scaling off must preserve the chosen minimum.');
$check(ERCHub\RotaTextSizes::fromSettings(['rota_text_shift_min' => 'bad'])['shift'] === $defaults['shift'], 'Corrupt stored limits must fall back safely.');
$settings->saveRotaBadgeSettings(array_replace($payload, ['rota_text_shift_min' => 40]), $admin);
$check($settings->rotaTextSizeLimits()['shift']['min'] === 40, 'A fixed-size range should be allowed.');

ob_start(); require __DIR__ . '/test_rota_position_accounts.php'; ob_end_clean();
$db->exec('DROP TRIGGER reject_position_audit'); $reset();
$expanded = new ERCHub\RotaRepository($db, 'Europe/London', textSizeLimits: $limits);
$shift = ['staff_id' => 101, 'date' => $today, 'kind' => 'shift', 'type_code' => 'D', 'display_code' => 'D/E', 'note' => 'Unchanged content'];
$cell = ['staff_id' => 101, 'date' => $offset(2), 'kind' => 'text', 'text' => 'Cell note'];
$day = ['date' => $offset(3), 'note' => 'Day details', 'bank_holiday' => false];
$check($expanded->saveCell($shift + ['text_size_px' => 40], $manager)['text_size_px'] === 40, 'Expanded shift maxima must be usable.');
$check($expanded->saveCell($cell + ['font_size_px' => 8], $manager)['font_size_px'] === 8, 'Reduced cell-note minima must be usable.');
$check($expanded->saveDaySettings($day + ['note_font_size_px' => 36], $manager)['day_note']['note_font_size_px'] === 36, 'Expanded day-detail maxima must be usable.');
$fails(fn () => $expanded->saveCell($shift + ['text_size_px' => 41], $manager), '10px and 40px');
$fails(fn () => $expanded->saveCell($cell + ['font_size_px' => 7], $manager), '8px and 45px');
$fails(fn () => $expanded->saveDaySettings($day + ['note_font_size_px' => 37], $manager), '10px and 36px');
$narrowLimits = ERCHub\RotaTextSizes::normalise(['shift' => ['min' => 20, 'max' => 24], 'cell' => ['min' => 20, 'max' => 24], 'day' => ['min' => 20, 'max' => 24]]);
$narrow = new ERCHub\RotaRepository($db, 'Europe/London', textSizeLimits: $narrowLimits);
$check($narrow->saveCell($shift + ['text_size_px' => 40, 'confirmed' => true], $manager)['text_size_px'] === 40, 'Unchanged historical shift sizes must remain editable.');
$check($narrow->saveCell($cell + ['font_size_px' => 8, 'is_bold' => true], $manager)['font_size_px'] === 8, 'Unchanged historical cell-note sizes must remain editable.');
$check($narrow->saveDaySettings($day + ['note_font_size_px' => 36, 'note_bold' => true], $manager)['day_note']['note_font_size_px'] === 36, 'Unchanged historical day-detail sizes must remain editable.');
$fails(fn () => $narrow->saveCell($shift + ['text_size_px' => 39], $manager), '20px and 24px');
$fails(fn () => $narrow->saveCell(array_replace($shift, ['date' => $offset(4), 'text_size_px' => 40]), $manager), '20px and 24px');
$fails(fn () => $narrow->saveCell($cell + ['font_size_px' => 9], $manager), '20px and 24px');
$fails(fn () => $narrow->saveDaySettings($day + ['note_font_size_px' => 35], $manager), '20px and 24px');
$frozen = $snapshot();
$fails(fn () => $narrow->saveCells([$shift + ['text_size_px' => 24], array_replace($shift, ['date' => $offset(5), 'text_size_px' => 25])], $manager), '20px and 24px');
$check($snapshot() === $frozen, 'A rejected batch must roll back all size changes.');
$check($narrow->saveCell($shift + ['text_size_px' => ''], $manager)['text_size_px'] === null, 'The automatic shift size must still be available.');
$check($narrow->saveCell($cell + ['font_size_px' => null], $manager)['font_size_px'] === null, 'Automatic cell-note sizes must remain unchanged.');
$check($narrow->saveDaySettings($day + ['note_font_size_px' => null], $manager)['day_note']['note_font_size_px'] === null, 'Automatic day-detail sizes must remain unchanged.');
$check($narrow->month(substr($today, 0, 7), $manager)['text_size_limits'] === $narrowLimits, 'Live snapshots must include the limits.');
$check(!$narrow->month(substr($today, 0, 7), $manager)['custom_text_scaling_enabled']
    && $narrow->month(substr($today, 0, 7), $manager)['custom_text_min_px'] === 8, 'Live snapshots must default to capped mode at 8px.');
$scaled = new ERCHub\RotaRepository($db, 'Europe/London', customTextScalingEnabled: true, customTextMinimumPx: 12);
$scaledSnapshot = $scaled->month(substr($today, 0, 7), $manager);
$check($scaledSnapshot['custom_text_scaling_enabled'] && $scaledSnapshot['custom_text_min_px'] === 12, 'Configured scaling and minimum must reach live clients.');
$check($narrowLimits['cell']['default'] === 20 && $narrowLimits['day']['default'] === 20, 'New note editors must start within the configured limits.');
echo "Rota text sizes: defaults, audited settings, access control, atomic validation, legacy clients, all three editors, expanded/narrowed limits, unchanged historical sizes, batch rollback and live snapshots passed.\n";
