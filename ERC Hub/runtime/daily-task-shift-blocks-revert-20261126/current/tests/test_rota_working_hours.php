<?php

declare(strict_types=1);

require __DIR__ . '/leave-working-shifts-fixture.php';
require_once dirname(__DIR__) . '/src/EmployeeShiftRepository.php';

$settings = new ERCHub\PortalSettingsRepository($db);
$employeeShifts = new ERCHub\EmployeeShiftRepository($db);
$expected = [
    'day' => ['start' => '05:30', 'end' => '17:30'],
    'night' => ['start' => '17:30', 'end' => '05:30'],
    'office_weekday' => ['start' => '08:30', 'end' => '17:30'],
];
$manager['can_manage_employee_shifts'] = true;

if (getenv('ERC_ADMIN_WORKING_HOURS_FIXTURE')) {
    function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    $user = $manager;
    $activeTab = 'shifts';
    $adminData = ['employee_shifts' => $employeeShifts->overview($user)];
    ?><!doctype html><html lang="en-GB"><meta charset="utf-8"><meta name="viewport" content="width=device-width">
    <main class="page-content admin-page">
      <template data-admin-state><?= e(json_encode($adminData, JSON_THROW_ON_ERROR)) ?></template>
      <?php require dirname(__DIR__) . '/views/admin-employee-shifts.php'; ?>
    </main></html><?php
    exit;
}

$check($settings->rotaWorkingHoursDefaults() === $expected, 'Initial shift defaults are incorrect.');
$check($employeeShifts->overview($manager)['working_hours_defaults'] === $expected, 'Admin Shifts must expose the defaults.');

$cell = ['staff_id' => 8800, 'date' => '2026-10-24', 'kind' => 'shift', 'type_code' => 'D'];
$custom = ['work_start_time' => '07:15', 'work_end_time' => '16:45'];
$defaults = ['work_start_time' => null, 'work_end_time' => null];
$hours = static fn (array $entry): array => array_intersect_key($entry, $defaults);
$check($hours($repo->saveCell($cell, $manager)) === $defaults, 'An existing shift must follow defaults without writing times.');
$check($hours($repo->saveCell($cell + $custom, $manager)) === $custom, 'Working hours did not save.');
$check($hours($repo->saveCell($cell + ['note' => 'Unrelated edit'], $manager)) === $custom, 'A client omitting the hours must preserve the stored pair.');
$classified = $repo->saveCell($cell + ['work_shift_type' => 'shift'], $manager);
$check($classified['work_shift_type'] === 'shift' && $hours($classified) === $custom, 'A Day shift can be classified without changing its actual hours.');
$check($repo->saveCell($cell + ['note' => 'Cover'], $manager)['work_shift_type'] === 'shift', 'Omitting the shift type must preserve a saved override.');

$before = $snapshot();
foreach ([
    [['work_start_time' => '07:15'], 'both a valid'],
    [['work_start_time' => '24:00', 'work_end_time' => '17:30'], 'both a valid'],
    [['work_start_time' => '08:30', 'work_end_time' => '08:30'], 'must be different'],
    [array_replace($custom, ['type_code' => 'L']), 'Only Day and Night'],
    [['work_shift_type' => 'invalid'], 'Choose Office or Shift Work'],
    [['type_code' => 'N', 'work_shift_type' => 'office'], 'Choose Office or Shift Work'],
] as [$invalid, $message]) {
    $fails(fn () => $repo->saveCell(array_replace($cell, $invalid), $manager), $message);
    $check($snapshot() === $before, 'Rejecting invalid working hours must leave the cell unchanged.');
}

$night = array_replace($cell, ['type_code' => 'N']);
$savedNight = $repo->saveCell($night, $manager);
$check($hours($savedNight) === $defaults && $savedNight['work_shift_type'] === null, 'Night shifts must use their own defaults.');
$overnight = ['work_start_time' => '19:15', 'work_end_time' => '06:00'];
$check($hours($repo->saveCell($night + $overnight, $manager)) === $overnight, 'Overnight hours must save as the two wall-clock times.');
$check($hours($repo->saveCell($night + $defaults, $manager)) === $defaults, 'Reset must clear the override.');
$repo->saveCells([$cell + $custom, array_replace($night + $overnight, ['date' => '2026-10-25'])], $manager);

$db->exec("INSERT INTO users (id, username, display_name, active, position) VALUES (3, 'next', 'Next Occupant', 1, 'ERC')");
$db->exec("INSERT INTO hub_employee_shifts (user_id, shift_code) VALUES (2, 'office'), (3, 'shift')");
$db->exec("UPDATE rota_staff_assignments SET ends_on = '2026-10-27' WHERE staff_id = 8800");
$db->exec("INSERT INTO rota_staff_assignments (staff_id, user_id, display_name, team_label, is_vacant, starts_on)
    VALUES (8800, 3, 'Next Occupant', 'ERC Team', 0, '2026-10-28')");
$month = $repo->month('2026-10', $reader);
$member = array_column($month['staff'], null, 'id')[8800];
$assignments = array_column($member['assignments'], 'uses_office_hours', 'user_id');
$check($assignments === [2 => true, 3 => false], 'The Rota must get Office defaults from each dated occupant.');
$check($hours($month['entries']['8800:2026-10-24']) === $custom
    && $hours($month['entries']['8800:2026-10-25']) === $overnight, 'Batch saves and a read-only reload must retain overrides.');
$laterDay = array_replace($cell, ['date' => '2026-10-28']);
$repo->saveCell($laterDay, $manager);
$dayType = static fn (string $day): ?string => $repo->workingShiftsOn($day, null, 8800, true)[0]['work_shift_type'];
$weekendShift = $repo->workingShiftsBetween('2026-10-24', '2026-10-24', null, 8800)[0];
$check($weekendShift['work_shift_type'] === 'office' && $dayType('2026-10-28') === 'shift', 'Day shifts must inherit the dated occupant’s employee type.');
$repo->saveCell($laterDay + ['work_shift_type' => 'office'], $manager);
$check($dayType('2026-10-28') === 'office', 'The per-entry type must override a Shift Work profile.');
$repo->saveCell($laterDay + ['work_shift_type' => null], $manager);
$check($dayType('2026-10-28') === 'shift', 'Clearing the override must restore the employee default.');

$changes = ['night' => ['start' => '18:15', 'end' => '06:15']];
$delegated = array_replace($reader, ['position' => 'Manager', 'can_manage_employee_shifts' => true]);
foreach ([$reader, array_replace($delegated, ['position' => 'Observer'])] as $denied) {
    try {
        $settings->saveRotaWorkingHoursDefaults($changes, $denied);
        throw new LogicException('An account without Shifts access could save defaults.');
    } catch (RuntimeException $error) {
        $check($error->getCode() === 403, 'An account without Shifts access must receive a 403.');
    }
}
$fails(fn () => $settings->saveRotaWorkingHoursDefaults(
    $changes + ['day' => ['start' => '10:00', 'end' => '10:00']], $manager
), 'must be different');
$check((int) $db->query('SELECT COUNT(*) FROM hub_portal_settings')->fetchColumn() === 0, 'An invalid default must reject the entire change.');

$expected = array_replace($expected, $changes);
$revision = $repo->revision('2026-10');
$check($settings->saveRotaWorkingHoursDefaults($changes, $delegated) === $expected, 'A delegated user could not save a default.');
$updated = $repo->month('2026-10', $reader);
$check($updated['working_hours_defaults'] === $expected && $repo->revision('2026-10') > $revision, 'Saving defaults must update the Rota and its live revision.');
$check($hours($updated['entries']['8800:2026-10-25']) === $overnight, 'Editing a default must preserve custom cell hours.');
$check($employeeShifts->overview($manager)['working_hours_defaults'] === $expected, 'Admin Shifts must read the saved defaults.');
$revision = $repo->revision('2026-10');
$settings->saveRotaWorkingHoursDefaults($changes, $manager);
$check($repo->revision('2026-10') === $revision && (int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() === 1, 'Saving the same default must not create duplicate audit entries.');

$db->exec("INSERT INTO hub_leave_request_days VALUES (120, '2026-10-24', 0)");
$repo->saveCell($cell + ['work_shift_type' => 'shift'], $manager);
$request = ['id' => 120, 'user_id' => 2];
$leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London');
$db->beginTransaction();
$applied = (new ReflectionMethod($leave, 'applyToRota'))->invoke($leave, $request, $manager);
$db->commit();
$readHours = static fn (): array => $db->query(
    "SELECT work_start_time, work_end_time, work_shift_type FROM rota_entries WHERE staff_id=8800 AND shift_date='2026-10-24'"
)->fetch();
$check($applied === 1 && $readHours() === $defaults + ['work_shift_type' => null], 'Approved leave must clear active hours and the Day shift override from its cell.');

$db->beginTransaction();
$restored = (new ReflectionMethod($leave, 'restoreRota'))->invoke($leave, $request, $manager);
$db->commit();
$check($restored === 1 && $readHours() === $custom + ['work_shift_type' => 'shift'], 'Cancelling approved leave must restore the original hours and shift type.');

echo "Rota working hours passed: dated employee profiles, Admin defaults, live revision, permission checks, overrides, reset and leave restoration.\n";

$blockDefaults = ['shift' => 4, 'office' => 5];
$check($employeeShifts->overview($manager)['shift_block_lengths'] === $blockDefaults, 'Admin Shifts must expose Shift Work and Office block lengths.');
$fails(fn () => $settings->saveRotaShiftBlockLengths(['shift' => 0, 'office' => 3], $manager), 'between 1 and 31');
try {
    $settings->saveRotaShiftBlockLengths(['shift' => 3], $reader);
    throw new RuntimeException('An ordinary employee must not change block settings.');
} catch (RuntimeException $error) {
    $check($error->getCode() === 403, 'The block settings should require the employee shifts power.');
}
$check($settings->rotaShiftBlockLengths() === $blockDefaults, 'Invalid changes should leave all lengths intact.');
$db->exec("INSERT INTO hub_portal_settings (setting_key, setting_value) VALUES ('rota_shift_block_day', '3'), ('rota_shift_block_night', '3')");
$check($settings->rotaShiftBlockLengths() === array_replace($blockDefaults, ['shift' => 3]), 'A matching legacy Day and Night length should carry forward.');
$check($settings->saveRotaShiftBlockLengths(['shift' => 4], $delegated) === $blockDefaults,
    'A delegated shift manager should be able to change the block lengths.');

$future = (new DateTimeImmutable('first day of next month', new DateTimeZone('Europe/London')))->format('Y-m-d');
$db->prepare("INSERT INTO rota_months (month_start, status) VALUES (?, 'published')")->execute([$future]);
$workingCell = array_replace($cell, ['date' => $future]);
$db->prepare("INSERT INTO rota_staff_assignments (staff_id, user_id, display_name, team_label, is_vacant, starts_on)
    VALUES (8800, 2, 'Weekend worker', 'ERC team', 0, ?)")->execute([$future]);
$repo->saveCell($workingCell + ['work_shift_type' => 'office'], $manager);
$repo->saveCell(array_replace($workingCell, ['type_code' => 'N', 'pattern_changed' => true]), $manager);
$repo->saveCell(array_replace($workingCell, ['type_code' => 'L']), $manager);
$plan = $repo->workingShiftPlan($future, $future);
$original = array_column($plan['shifts'], null, 'staff_id')[8800];
$check($original['shift_type_id'] === 1 && $original['work_shift_type'] === 'office',
    'Changing a published shift twice must retain the first Day shift and its scope as the planned cell.');

$draft = (new DateTimeImmutable($future))->modify('+1 month');
$draftDate = $draft->format('Y-m-d');
$draftRest = $draft->modify('+1 day')->format('Y-m-d');
$db->prepare("INSERT INTO rota_months (month_start, status) VALUES (?, 'draft')")->execute([$draftDate]);
$db->exec("INSERT INTO rota_shift_types (id, code, name, category, rota_effect, color, text_color)
    VALUES (8801, 'DO', 'Days owed', 'other', 'none', '#69A7E8', '#173F66')");
$draftCell = array_replace($cell, ['date' => $draftDate]);
$repo->saveCell($draftCell + ['work_shift_type' => 'shift'], $manager);
$repo->saveCell(array_replace($draftCell, ['type_code' => 'DO', 'confirmed' => true]), $manager);
$repo->saveCell(array_replace($draftCell, ['date' => $draftRest, 'type_code' => 'DO']), $manager);
$draftPlan = array_column($repo->workingShiftPlan($draftDate, $draftRest)['shifts'], null, 'shift_date');
$check($repo->workingShiftsBetween($draftDate, $draftRest, null, 8800) === []
    && $draftPlan[$draftDate]['shift_type_id'] === 1 && $draftPlan[$draftDate]['work_shift_type'] === 'shift'
    && !isset($draftPlan[$draftRest]), 'Days Owed must preserve an existing planned shift even in draft, without creating a shift in an empty slot.');
echo "Shift block defaults and planned Rota snapshots passed.\n";
