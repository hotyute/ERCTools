<?php

declare(strict_types=1);

require __DIR__ . '/daily-tasks-fixture.php';
$root = $argv[1] ?? dirname(__DIR__);
dailyTaskClasses($root);

if (isset($argv[3])) {
    require $root . '/src/Database.php';
    $config = require $argv[2];
    if (($argv[4] ?? '') === '--installed') {
        $app = (new ERCHub\Database($config['database']))->pdo();
        $app->query('SELECT id, rule_id, assignee_user_id, completed_at, completed_by_user_id, completed_by_name,
            skipped_at, skipped_by_user_id, skipped_by_name, shared_shift_type_id, link_url, link_new_tab,
            instructions_format_json, work_shift_type FROM hub_daily_tasks LIMIT 0');
        $app->query('SELECT work_shift_type FROM rota_entries LIMIT 0');
        $app->query('SELECT staff_id, shift_date, shift_type_id, work_shift_type FROM rota_planned_shift_cells LIMIT 0');
        $app->query('SELECT block_key, block_starts_on, block_ends_on, regular_rule_id FROM hub_daily_tasks LIMIT 0');
        $app->query('SELECT id, shift_type_id, starts_on, ends_on, schedule_json, previous_rule_id, previous_ends_on,
            link_url, link_new_tab, instructions_format_json FROM hub_daily_task_rules LIMIT 0');
        $nullable = $app->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_daily_task_rules' AND COLUMN_NAME = 'shift_type_id'")->fetchColumn();
        if ($nullable !== 'YES') {
            throw new RuntimeException('Recurring rules must support more than one shift type.');
        }
        $app->query('SELECT created_by_user_id, request_key, payload_hash FROM hub_daily_task_assignment_requests LIMIT 0');
        $app->query('SELECT task_id, outcome_version, outcome, outcome_at, recipient_user_id, flagged_by_user_id,
            flagged_by_name, flagged_at, note FROM hub_daily_task_discrepancies LIMIT 0');
        $actor = $app->query("SELECT id, position FROM users WHERE position = 'Administrator' AND active = 1 ORDER BY id LIMIT 1")->fetch();
        if (!$actor) {
            throw new RuntimeException('An active Administrator is required for the installed read check.');
        }
        $actor += (new ERCHub\PermissionRepository($app))->flagsFor($actor);
        $timezone = (string) ($config['app']['timezone'] ?? 'Europe/London');
        (new ERCHub\LiveUpdateRepository($app))->revision('daily-tasks');
        $installed = new ERCHub\DailyTaskRepository($app, new ERCHub\RotaRepository($app, $timezone), $timezone);
        $installed->board($actor, null, 'team');
        $installed->board($actor, null, 'recurring');
        $installed->board($actor, null, 'team', 'calendar');
    }
    $admin = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($argv[3])), true, 32, JSON_THROW_ON_ERROR);
    $parts = [];
    foreach (explode(';', $admin['databaseConnectionString']) as $item) {
        if (str_contains($item, '=')) {
            [$key, $value] = array_map('trim', explode('=', $item, 2));
            $parts[strtoupper($key)] = $value;
        }
    }
    $db = (new ERCHub\Database(array_replace($config['database'], ['username' => $parts['UID'], 'password' => $parts['PWD']])))->pdo();
} else {
    $db = dailyTaskSqlite();
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejected(callable $operation, int $status): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        check($error->getCode() === $status, 'Unexpected rejection: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected request rejection.');
}

seedDailyTaskFixture($db, $root);
['repo' => $repo, 'actors' => $actors, 'today' => $today, 'tomorrow' => $tomorrow] = dailyTaskContext($db);
[$admin, $alice, $bob, $authorised, $manager, $observer] = array_values($actors);
check(ERCHub\DailyTaskRepository::canManage($authorised), 'Powers must enable team management.');
rejected(fn () => $repo->board($manager, $today, 'team'), 403);
rejected(fn () => $repo->board($observer), 403);
check(!ERCHub\ObserverAccess::allows($observer, '/resources/daily-tasks', 'GET'), 'Observer route gate must reject Daily Tasks.');
check(!ERCHub\PermissionRepository::allowsRankLink(['disabled_modules' => ['daily_tasks']], '/resources/daily-tasks'), 'Off must hide the module.');
check(!ERCHub\PermissionRepository::allowsRankAccess(['disabled_modules' => ['daily_tasks']], '/api/live/stream', ['channel' => 'DAILY-TASKS']), 'Off must also block the Daily Tasks stream.');
check(!ERCHub\PermissionRepository::allowsRankWrite(['read_only_modules' => ['daily_tasks']], '/api/daily-tasks/complete', 'POST'), 'Read must block completion.');

$live = new ERCHub\LiveUpdateRepository($db);
check($live->revision('daily-tasks') === 0, 'A fresh fixture must have no Daily Tasks revisions.');
$shifts = $repo->board($authorised, $today, 'team')['shifts'];
check(array_column($shifts, 'staff_id') === [10,11], 'Only working slots with active linked employees are assignable.');
check($shifts[0]['assignee_user_id'] === 2, 'The dated occupant must win over the cached account.');
$individual = ['staff_id' => 10, 'shift_date' => $today, 'shift_type_id' => 1, 'assignee_user_id' => 2,
    'title' => 'Check the handover folder', 'instructions' => 'Read and verify the latest notes.',
    'link_url' => '  /rota#handover  ', 'link_new_tab' => true];
rejected(fn () => $repo->saveTask(null, array_replace($individual, ['assignee_user_id' => 3]), $admin), 409);
rejected(fn () => $repo->saveTask(null, $individual, $manager), 403);
foreach (['javascript:alert(1)', 'data:text/html,test', 'file:///tmp/example', '//example.test', '/\\example.test',
    "https://example.test/a\nb", 'https://', 'https://user:secret@example.test', '/' . str_repeat('a', 2048), ['url']] as $invalidLink) {
    try {
        $repo->saveTask(null, array_replace($individual, ['link_url' => $invalidLink]), $admin);
        throw new RuntimeException('Unsafe or invalid task link was accepted.');
    } catch (InvalidArgumentException) {
        // Validation must reject the whole write without changing any tasks.
    }
}
check($live->revision('daily-tasks') === 0, 'Rejected changes must leave the live revision unchanged.');
$repo->saveTask(null, $individual, $authorised);
check($live->revision('daily-tasks') === 1, 'Assigning a task must advance the live revision.');
$task = $repo->board($alice)['tasks'][0];
check($task['link_url'] === '/rota#handover' && $task['link_new_tab'] === true, 'The assignee must get the trimmed link and tab setting.');
$check = ['id' => $task['id'], 'version' => $task['version'], 'completed' => true];
check($repo->board($bob)['tasks'] === [], 'Employees must only see their own assigned tasks.');
rejected(fn () => $repo->complete($check, $bob), 404);
rejected(fn () => $repo->complete($check, array_replace($alice, ['read_only_modules' => ['daily_tasks']])), 403);
$repo->complete($check, $alice);
check($live->revision('daily-tasks') === 2, 'Completing a task must advance the live revision.');
$repo->complete($check, $alice);
check($live->revision('daily-tasks') === 2, 'Retrying a successful completion must preserve the revision.');
$complete = $repo->board($admin, $today, 'team')['tasks'][0];
check($complete['status'] === 'completed' && $complete['completed_at'] !== null, 'Manager must see employee completion and its time.');
check((int) $complete['version'] === 2, 'Retrying completion should preserve the same record.');
rejected(fn () => $repo->cancelTask((int) $task['id'], ['version' => 2], $admin), 409);

$repo->saveTask(null, array_replace($individual, ['title' => 'Open handover follow-up']), $admin);
$db->exec('UPDATE rota_entries SET shift_type_id = 3 WHERE staff_id = 10 AND shift_date = ' . $db->quote($today));
$db->exec('INSERT INTO rota_audit_log (id) VALUES (1)');
check($live->revision('daily-tasks') === 4 && $live->revision('notices') === 0, 'Daily Tasks must follow Rota revisions without advancing unrelated channels.');
$items = $repo->board($admin, $today, 'team')['tasks'];
check(array_column($items, 'status') === ['completed', 'rota_changed'], 'Completion must survive a shift change and open work must be flagged.');
$changedDay = $repo->board($admin, $today, 'team', 'calendar')['days'][$today];
check($changedDay['completed'] === 1 && $changedDay['rota_changed'] === 1, 'The calendar must show the same completion and Rota change as the checklist.');
rejected(fn () => $repo->complete(['id' => $items[1]['id'], 'version' => 1, 'completed' => true], $alice), 409);
$repo->cancelTask((int) $items[1]['id'], ['version' => 1], $authorised);
check($live->revision('daily-tasks') === 5, 'Cancelling a task must advance the live revision.');
check(count($repo->board($alice)['tasks']) === 1, 'Cancelled work must leave the employee checklist.');

$recurrence = ['title' => 'Night security check', 'shift_type_id' => 2, 'starts_on' => $today, 'ends_on' => ''];
$recurrence['link_url'] = 'https://example.test/security/night%20checks#doors';
$repo->saveRule(null, $recurrence, $authorised);
check($live->revision('daily-tasks') === 6, 'Creating a recurring task must advance the live revision.');
$db->exec('UPDATE hub_daily_task_rules SET schedule_json = NULL');
$rule = $repo->board($admin, $today, 'recurring')['rules'][0];
check($rule['schedule']['weekdays'] === range(1, 7) && $rule['schedule']['interval'] === 1, 'Existing rules must match every eligible Rota shift.');
check($rule['schedule']['assignee_user_ids'] === null, 'Existing rules must default to all matching staff.');
check($rule['schedule']['shift_type_ids'] === [2], 'Existing rules must retain their original shift type.');
check(count($repo->board($bob)['tasks']) === 1 && count($repo->board($alice)['tasks']) === 1, 'The rule must match only eligible Night shifts.');
check($repo->board($bob)['tasks'][0]['link_url'] === $recurrence['link_url'], 'Upcoming tasks must inherit the schedule link.');
$night = ['rule_id' => $rule['id'], 'staff_id' => 11, 'shift_date' => $today, 'version' => 0, 'completed' => true];
rejected(fn () => $repo->complete($night, $alice), 409);
rejected(fn () => $repo->complete(array_replace($night, ['shift_date' => $tomorrow]), $bob), 409);
$repo->complete($night, $bob);
$repo->complete($night, $bob);
$recordedNight = $repo->board($bob)['tasks'][0];
check($recordedNight['link_url'] === $recurrence['link_url'] && $recordedNight['link_new_tab'] === false,
    'Recording a recurring occurrence must keep the link and default to the same tab.');
check((int) $db->query('SELECT COUNT(*) FROM hub_daily_tasks WHERE rule_id IS NOT NULL')->fetchColumn() === 1, 'A recurring completion retry must create a single record.');
$teamDay = $repo->board($admin, $today, 'team', 'calendar')['days'][$today];
$personalDay = $repo->board($bob, $today, 'mine', 'calendar')['days'][$today];
$nextDay = $repo->board($bob, $tomorrow, 'mine', 'calendar')['days'][$tomorrow];
check($teamDay['completed'] === 2 && $teamDay['total'] === 2, 'Calendar totals must exclude cancelled tasks and avoid double-counting recurring completions.');
check($personalDay['total'] === 1 && $personalDay['titles'] === ['Night security check'], 'The calendar must only show tasks assigned to the employee.');
check($nextDay['total'] === 1 && $nextDay['completed'] === 0, 'A completion on one date must not suppress the next recurring occurrence.');
rejected(fn () => $repo->board($bob, $today, 'team', 'calendar'), 403);
$ruleId = (int) $rule['id'];
$legacySchedule = $rule['schedule'];
unset($legacySchedule['assignee_user_ids'], $legacySchedule['shift_type_ids']);
$db->prepare('UPDATE hub_daily_task_rules SET schedule_json = ? WHERE id = ?')->execute([json_encode($legacySchedule), $ruleId]);
$repo->saveRule($ruleId, array_replace($recurrence, [
    'starts_on' => $tomorrow, 'instructions' => 'Check both doors.', 'version' => $rule['version'], 'schedule' => $rule['schedule'],
]), $admin);
$rules = $repo->board($admin, $today, 'recurring')['rules'];
$edited = $rules[0];
check(count($rules) === 1 && (int) $edited['id'] === $ruleId && $edited['starts_on'] === $today, 'Editing instructions must update the existing active rule.');
check($repo->board($bob)['tasks'][0]['instructions'] === '', 'Recorded completions must keep the original instructions.');
check($repo->board($bob, $tomorrow)['tasks'][0]['instructions'] === 'Check both doors.', 'Uncompleted occurrences must use the updated instructions.');
$todayDate = new DateTimeImmutable($today, new DateTimeZone('Europe/London'));
$inTwoDays = $todayDate->modify('+2 days')->format('Y-m-d');
$replacement = array_replace($recurrence, [
    'starts_on' => $tomorrow, 'title' => 'Updated Night Check', 'version' => $edited['version'],
    'schedule' => ['frequency' => 'weekly', 'interval' => 1, 'weekdays' => [(int) $todayDate->modify('+1 day')->format('N')]],
]);
$repo->saveRule($ruleId, $replacement, $admin);
$rules = $repo->board($admin, $today, 'recurring')['rules'];
$newRule = $rules[0];
check(count($rules) === 1 && $newRule['pending_update'] && (int) $newRule['previous_rule_id'] === $ruleId, 'A scheduled change must appear on one recurring task card.');
check($repo->board($bob)['tasks'][0]['title'] === 'Night security check', 'Schedule changes must preserve today’s occurrence.');
check(array_column($repo->board($bob, $tomorrow)['tasks'], 'title') === ['Updated Night Check'], 'The revised schedule must take over without duplicate assignments.');
$repo->saveRule((int) $newRule['id'], array_replace($replacement, [
    'starts_on' => $inTwoDays, 'version' => $newRule['version'],
]), $admin);
check(array_column($repo->board($bob, $tomorrow)['tasks'], 'title') === ['Night security check'], 'Moving the scheduled change must keep the previous rule in effect until the new date.');
$newRule = $repo->board($admin, $today, 'recurring')['rules'][0];
$repo->stopRule((int) $newRule['id'], ['version' => $newRule['version']], $admin);
check($repo->board($bob, $tomorrow)['tasks'] === [], 'Ending a rule with an upcoming update must remove all future occurrences.');

$shared = array_replace($individual, ['title' => 'Windows Updates', 'shift_date' => $tomorrow]);
foreach ([$shared, $shared, array_replace($shared, ['title' => 'Check inventory']), array_replace($shared, ['title' => 'Check equipment']),
    array_replace($shared, ['staff_id' => 11, 'assignee_user_id' => 3, 'shift_type_id' => 2])] as $assignment) {
    $repo->saveTask(null, $assignment, $admin);
}
$grouped = $repo->board($admin, $tomorrow, 'team', 'calendar')['days'][$tomorrow];
check($grouped['titles'] === ['Windows Updates', 'Check inventory'], 'The calendar must show two distinct preview titles.');
check($grouped['total'] === 5 && $grouped['title_assignee_counts']->{'Windows Updates'} === 2, 'The preview must count distinct people, while progress counts each assignment.');
$aliceDay = $repo->board($alice, $tomorrow, 'mine', 'calendar')['days'][$tomorrow];
check($aliceDay['title_assignee_counts']->{'Windows Updates'} === 1, 'Personal calendars must only count the signed-in employee.');

$move = $db->prepare('UPDATE rota_staff_assignments SET user_id = ?, display_name = ? WHERE staff_id = ?');
$move->execute([2, 'Alice', 11]);
$newChecklist = $repo->board($alice)['tasks'];
check(count($newChecklist) === 2 && $newChecklist[1]['status'] === 'pending', 'The replacement employee must get a separate recurring task.');
check($repo->board($bob)['tasks'][0]['status'] === 'completed', 'The original completion must stay with the original employee.');

$titlesOn = static fn (string $date): array => array_column($repo->board($alice, $date)['tasks'], 'title');
$findRule = static fn (string $title): array => array_column($repo->board($admin, null, 'recurring')['rules'], null, 'title')[$title];
$firstMonday = $todayDate->modify('+7 days')->modify('next monday');
$dateInWeek = static fn (int $offset): string => $firstMonday->modify("+$offset days")->format('Y-m-d');
$addShift = $db->prepare('INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code) VALUES (11, ?, ?, ?)');
foreach ([0, 2, 3, 10, 14] as $offset) {
    $addShift->execute([$dateInWeek($offset), 2, 'N']);
}
$addShift->execute([$dateInWeek(17), 1, 'D']);
$weekly = array_replace($recurrence, [
    'title' => 'Fortnightly checks', 'starts_on' => $dateInWeek(2), 'ends_on' => $dateInWeek(17),
    'schedule' => ['frequency' => 'weekly', 'interval' => 2, 'weekdays' => [1, 4]],
]);
$repo->saveRule(null, $weekly, $authorised);
foreach ([0, 2, 3, 10, 14, 17] as $offset) {
    $date = $dateInWeek($offset);
    $expected = in_array($offset, [3, 14], true);
    check(in_array($weekly['title'], $titlesOn($date), true) === $expected, 'Weekly cadence must use Monday weeks, selected weekdays, effective dates and the selected Rota shift.');
    $calendar = $repo->board($alice, $date, 'mine', 'calendar');
    check(in_array($weekly['title'], $calendar['days'][$date]['titles'] ?? [], true) === $expected, 'Calendar dates must use the same recurrence as the checklist.');
}
$weeklyRule = $findRule($weekly['title']);
$repo->saveRule((int) $weeklyRule['id'], array_replace($weekly, [
    'version' => $weeklyRule['version'], 'schedule' => ['frequency' => 'weekly', 'interval' => 1, 'weekdays' => [4]],
]), $authorised);
check(in_array($weekly['title'], $titlesOn($dateInWeek(10)), true), 'Updating a future rule must apply the new cadence.');

$nextWeekday = (int) $todayDate->modify('+1 day')->format('N');
$filtered = array_replace($recurrence, [
    'title' => 'Selected weekday only',
    'schedule' => ['frequency' => 'daily', 'interval' => 1, 'weekdays' => [$nextWeekday]],
]);
$repo->saveRule(null, $filtered, $admin);
$filteredRule = $findRule($filtered['title']);
check(!in_array($filtered['title'], $titlesOn($today), true) && in_array($filtered['title'], $titlesOn($tomorrow), true), 'Daily rules must honour selected weekdays.');
rejected(fn () => $repo->complete([
    'rule_id' => $filteredRule['id'], 'staff_id' => 11, 'shift_date' => $today, 'version' => 0, 'completed' => true,
], $alice), 409);

$addShift->execute([$inTwoDays, 2, 'N']);
$daily = array_replace($recurrence, [
    'title' => 'Alternate nights', 'schedule' => ['frequency' => 'daily', 'interval' => 2, 'weekdays' => range(1, 7)],
]);
$repo->saveRule(null, $daily, $admin);
$dailyRule = $findRule($daily['title']);
$repo->complete(['rule_id' => $dailyRule['id'], 'staff_id' => 11, 'shift_date' => $today, 'version' => 0, 'completed' => true], $alice);
$repo->saveRule((int) $dailyRule['id'], array_replace($recurrence, [
    'title' => 'Updated alternate nights', 'starts_on' => $tomorrow, 'version' => $dailyRule['version'],
]), $authorised);
check(!in_array('Updated alternate nights', $titlesOn($tomorrow), true) && in_array('Updated alternate nights', $titlesOn($inTwoDays), true), 'Editing an active rule must preserve its existing repeat cycle.');
$todayTasks = array_column($repo->board($alice, $today)['tasks'], null, 'title');
check($todayTasks[$daily['title']]['status'] === 'completed', 'Changing a rule must keep the original completion.');

$year = (int) $todayDate->format('Y') + 1;
$nextYear = $year + 1;
$monthly = array_replace($recurrence, [
    'title' => 'Month-end inventory', 'starts_on' => "$year-12-01",
    'schedule' => ['frequency' => 'monthly', 'interval' => 2, 'month_day' => 31],
]);
$repo->saveRule(null, $monthly, $admin);
foreach (["$year-12-31" => true, "$nextYear-01-31" => false, "$nextYear-02-28" => false, "$nextYear-08-31" => true] as $date => $expected) {
    $addShift->execute([$date, 2, 'N']);
    check(in_array($monthly['title'], $titlesOn($date), true) === $expected, 'Monthly rules must keep the chosen date across years and skip shorter months.');
}

$db->exec('INSERT INTO rota_staff VALUES (16,4,1,0,NULL,70),(17,3,1,0,NULL,80)');
$addOccupant = $db->prepare('INSERT INTO rota_staff_assignments VALUES (?,?,?,?,?,?,?,?)');
$addOccupant->execute([8, 16, 3, 'Bob', 'Team', 0, $today, $today]);
$addOccupant->execute([9, 16, 4, 'Supervisor with Power', 'Team', 0, $tomorrow, null]);
$addOccupant->execute([10, 17, 3, 'Bob', 'Team', 0, $tomorrow, null]);
$addNight = $db->prepare("INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code) VALUES (?, ?, 2, 'N')");
$addNight->execute([16, $today]);
$addNight->execute([16, $tomorrow]);
$addNight->execute([17, $tomorrow]);
$people = $repo->board($authorised, $today, 'recurring')['people'];
check(array_map('intval', array_column($people, 'id')) === [2, 3, 4], 'The picker must include active current and upcoming Rota accounts.');

$targeted = array_replace($recurrence, [
    'title' => 'Targeted Handover',
    'schedule' => ['frequency' => 'daily', 'interval' => 1, 'weekdays' => range(1, 7), 'assignee_user_ids' => [3]],
]);
$beforeCount = $repo->board($admin, $tomorrow, 'team', 'calendar')['days'][$tomorrow]['total'];
$repo->saveRule(null, $targeted, $authorised);
$targetedRule = $findRule($targeted['title']);
$targetedOn = static function (array $actor, string $date) use ($repo, $targeted): ?array {
    return array_column($repo->board($actor, $date)['tasks'], null, 'title')[$targeted['title']] ?? null;
};
check((int) $targetedOn($bob, $today)['staff_id'] === 16 && (int) $targetedOn($bob, $tomorrow)['staff_id'] === 17, 'The rule must follow the selected account across Rota positions.');
check($targetedOn($alice, $today) === null && $targetedOn($authorised, $tomorrow) === null, 'Other people on the matching shift must not receive a targeted task.');
check($repo->board($admin, $tomorrow, 'team', 'calendar')['days'][$tomorrow]['total'] === $beforeCount + 1, 'The team calendar must count only selected assignees.');
$targetCompletion = ['rule_id' => $targetedRule['id'], 'staff_id' => 16, 'shift_date' => $today, 'version' => 0, 'completed' => true];
rejected(fn () => $repo->complete(array_replace($targetCompletion, ['staff_id' => 11]), $alice), 409);
$repo->complete($targetCompletion, $bob);

$nextTarget = array_replace($targeted, [
    'starts_on' => $tomorrow, 'version' => $targetedRule['version'],
    'schedule' => array_replace($targeted['schedule'], ['assignee_user_ids' => [4, 2, 4]]),
]);
$repo->saveRule((int) $targetedRule['id'], $nextTarget, $authorised);
$revisedTarget = $findRule($targeted['title']);
check($revisedTarget['pending_update'] && $revisedTarget['schedule']['assignee_user_ids'] === [2, 4], 'Editing the assignees must schedule one rule revision with distinct people.');
check($targetedOn($bob, $today)['status'] === 'completed' && $targetedOn($bob, $tomorrow) === null, 'A recipient edit must preserve existing completions and use the new recipients from its start.');
check($targetedOn($alice, $tomorrow) !== null && $targetedOn($authorised, $tomorrow) !== null, 'A rule must support multiple selected people.');

$db->exec('UPDATE users SET active = 0 WHERE id = 4');
$peopleById = array_column($repo->board($authorised, $today, 'recurring')['people'], null, 'id');
check($peopleById[4]['available'] === false && $targetedOn($authorised, $tomorrow) === null, 'Saved inactive recipients must remain identifiable for editing and receive no new work.');
$repo->saveRule((int) $revisedTarget['id'], array_replace($recurrence, [
    'title' => $targeted['title'], 'starts_on' => $tomorrow, 'version' => $revisedTarget['version'],
    'schedule' => ['frequency' => 'daily', 'interval' => 1, 'weekdays' => range(1, 7)],
]), $admin);
check($findRule($targeted['title'])['schedule']['assignee_user_ids'] === [2, 4], 'An older edit payload must preserve the saved recipient scope.');
$revisedTarget = $findRule($targeted['title']);
$repo->saveRule((int) $revisedTarget['id'], array_replace($nextTarget, [
    'version' => $revisedTarget['version'], 'schedule' => array_replace($targeted['schedule'], ['assignee_user_ids' => null]),
]), $admin);
check($targetedOn($alice, $tomorrow) !== null && $targetedOn($bob, $tomorrow) !== null, 'Switching back to all staff must clear the person filter.');

$batchDate = $todayDate->modify('+3 days')->format('Y-m-d');
$db->exec('UPDATE users SET active = 1 WHERE id = 4');
$db->prepare("INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code) VALUES (10, ?, 1, 'D')")->execute([$batchDate]);
foreach ([11, 16, 17] as $slot) {
    $addNight->execute([$slot, $batchDate]);
}
$teamTargets = [
    ['staff_id' => 10, 'assignee_user_id' => 2, 'shift_type_id' => 1],
    ['staff_id' => 17, 'assignee_user_id' => 3, 'shift_type_id' => 2],
];
$batch = [
    'title' => 'Team Handover', 'instructions' => 'Check the handover notes.',
    'shift_date' => $batchDate, 'shift_type_id' => null, 'assign_to_all' => false,
    'request_key' => '3df5eeb4-494b-45e5-bfc4-312474e3c4e1', 'shifts' => $teamTargets,
    'link_url' => '/rota?view=handover', 'link_new_tab' => true,
];
$batchTasks = static fn (string $title): array => array_values(array_filter(
    $repo->board($admin, $batchDate, 'team')['tasks'],
    static fn (array $task): bool => $task['title'] === $title
));
rejected(fn () => $repo->assignTasks($batch, $manager), 403);
$stale = $batch;
$stale['shifts'][1]['assignee_user_id'] = 5;
rejected(fn () => $repo->assignTasks($stale, $authorised), 409);
check($batchTasks($batch['title']) === [], 'A stale target must roll back every assignment in the submission.');
$repo->assignTasks($batch, $authorised);
$repo->assignTasks(array_replace($batch, ['shifts' => array_reverse($teamTargets)]), $authorised);
rejected(fn () => $repo->assignTasks(array_replace($batch, ['instructions' => 'Different instructions']), $authorised), 409);
rejected(fn () => $repo->assignTasks(array_replace($batch, ['link_new_tab' => false]), $authorised), 409);
$assignments = $batchTasks($batch['title']);
check(array_map('intval', array_column($assignments, 'assignee_user_id')) === [2, 3], 'Selected staff must each get one assignment, including after a retry.');
$repo->saveTask((int) $assignments[0]['id'], array_replace($teamTargets[0], [
    'title' => $batch['title'], 'shift_date' => $batchDate, 'version' => $assignments[0]['version'], 'instructions' => 'Check Alice’s notes.',
]), $admin);
check(array_column($batchTasks($batch['title']), 'instructions') === ['Check Alice’s notes.', $batch['instructions']], 'Editing one person’s task must preserve the other assignment.');
check(array_column($batchTasks($batch['title']), 'link_url') === [$batch['link_url'], $batch['link_url']],
    'Each assignment gets the link, and a legacy edit that omits it must keep it.');

$allBatch = array_replace($batch, [
    'title' => 'All Working Staff', 'assign_to_all' => true, 'request_key' => '68ace989-232e-43f2-8a92-e095d3562162',
]);
rejected(fn () => $repo->assignTasks($allBatch, $admin), 409);
check($batchTasks($allBatch['title']) === [], 'All Matching Staff must reject a stale list that misses an eligible person.');
$allBatch['shifts'][] = ['staff_id' => 16, 'assignee_user_id' => 4, 'shift_type_id' => 2];
$repo->assignTasks($allBatch, $admin);
check(array_map('intval', array_column($batchTasks($allBatch['title']), 'assignee_user_id')) === [2, 4, 3], 'All Working Shifts must cover each person once, even if they occupy more than one shift.');
$nightBatch = array_replace($allBatch, [
    'title' => 'All Night Staff', 'shift_type_id' => 2, 'request_key' => '455e8ee4-e872-4eca-9b78-b22214130d16',
]);
$nightBatch['shifts'][0] = ['staff_id' => 11, 'assignee_user_id' => 2, 'shift_type_id' => 2];
$repo->assignTasks($nightBatch, $admin);
$repo->assignTasks(array_replace($nightBatch, ['shift_type_ids' => [2]]), $admin);
check(array_map('intval', array_column($batchTasks($nightBatch['title']), 'shift_type_id')) === [2, 2, 2], 'All Matching Staff must use the chosen shift type.');

$db->exec("INSERT INTO rota_shift_types VALUES (4,'LT','Late Shift','day',40,1,'#6545A5','#FFFFFF')");
$db->prepare("UPDATE rota_entries SET shift_type_id = 4, display_code = 'LT' WHERE staff_id = 16 AND shift_date = ?")
    ->execute([$batchDate]);
$multiBatch = array_replace($allBatch, [
    'title' => 'Day and Night Staff', 'shift_type_ids' => [2, 1], 'shifts' => $teamTargets,
    'request_key' => '39252bf5-1ef7-4f14-a787-1c1c559c915a',
]);
$repo->assignTasks($multiBatch, $admin);
check(array_map('intval', array_column($batchTasks($multiBatch['title']), 'assignee_user_id')) === [2, 3], 'Multiple selected shift types must exclude people on other shifts.');

$multiRule = ['title' => 'Day and Night Recurrence', 'starts_on' => $today, 'shift_type_ids' => [2, 1, 2]];
$allRule = ['title' => 'All Shift Recurrence', 'starts_on' => $today, 'shift_type_ids' => null];
$repo->saveRule(null, $multiRule, $admin);
$repo->saveRule(null, $allRule, $admin);
$savedMulti = $findRule($multiRule['title']);
$savedAll = $findRule($allRule['title']);
check($savedMulti['schedule']['shift_type_ids'] === [1, 2] && $savedAll['schedule']['shift_type_ids'] === null, 'Both a specific selection and all working shifts must round-trip.');
check(array_map('intval', array_column($batchTasks($multiRule['title']), 'shift_type_id')) === [1, 2, 2], 'Recurring projections must match every selected type.');
$allOccurrences = $batchTasks($allRule['title']);
check(array_map('intval', array_column($allOccurrences, 'shift_type_id')) === [1, 2, 4, 2], 'An all-shifts rule must also match other working shift types.');
check($allOccurrences[2]['shift_color'] === '#6545A5' && $allOccurrences[2]['shift_text_color'] === '#FFFFFF',
    'Projected tasks must use the custom shift colours from the Rota Key.');
$db->prepare("UPDATE rota_entries SET shift_type_id = 4, display_code = 'LT' WHERE staff_id = 10 AND shift_date = ?")
    ->execute([$today]);
$checkCustom = ['rule_id' => $savedMulti['id'], 'staff_id' => 10, 'shift_date' => $today, 'version' => 0, 'completed' => true];
rejected(fn () => $repo->complete($checkCustom, $alice), 409);
$repo->complete(array_replace($checkCustom, ['rule_id' => $savedAll['id']]), $alice);
$completedAll = array_column($repo->board($alice, $today)['tasks'], null, 'staff_id');
check($completedAll[10]['title'] === $allRule['title'] && $completedAll[10]['status'] === 'completed', 'An employee must be able to complete an all-shifts task on their actual shift.');
$db->exec("UPDATE rota_shift_types SET color = '#403075' WHERE id = 4");
$recordedAll = array_column($repo->board($alice, $today)['tasks'], null, 'staff_id')[10];
check($recordedAll['shift_color'] === '#403075' && $recordedAll['shift_text_color'] === '#FFFFFF',
    'Recorded tasks must read the current Rota Key colours.');
$repo->saveRule((int) $savedMulti['id'], array_replace($multiRule, [
    'starts_on' => $tomorrow, 'shift_type_ids' => [1, 2], 'version' => $savedMulti['version'], 'instructions' => 'New instructions.',
]), $admin);
check($findRule($multiRule['title'])['id'] === $savedMulti['id'], 'Editing a multi-shift rule with the same types must keep the original rule.');

foreach ([
    ['frequency' => 'weekly', 'interval' => 1, 'weekdays' => []],
    ['frequency' => 'weekly', 'interval' => 0, 'weekdays' => [1]],
    ['frequency' => 'weekly', 'interval' => 1, 'weekdays' => [8]],
    ['frequency' => 'monthly', 'interval' => 1, 'month_day' => 32],
    array_replace($targeted['schedule'], ['assignee_user_ids' => []]),
    array_replace($targeted['schedule'], ['assignee_user_ids' => [7]]),
    array_replace($targeted['schedule'], ['assignee_user_ids' => [1]]),
] as $invalidSchedule) {
    try {
        $repo->saveRule(null, array_replace($recurrence, ['schedule' => $invalidSchedule]), $admin);
        throw new RuntimeException('Expected the invalid repeat schedule to be rejected.');
    } catch (InvalidArgumentException) {
        // The rule must fail before it can be saved.
    }
}

$teamDay = static fn (): array => $repo->board($admin, $today, 'team', 'calendar')['days'][$today];
$tasksNamed = static fn (array $actor, string $title, string $date, string $view = 'mine'): array => array_values(array_filter(
    $repo->board($actor, $date, $view)['tasks'],
    static fn (array $task): bool => $task['title'] === $title
));
$sharedTitle = 'Shared shift handover';
$sharedBatch = array_replace($batch, [
    'title' => $sharedTitle, 'shift_date' => $today, 'shift_type_ids' => [2, 4], 'shifts' => [],
    'request_key' => '82b09915-42f9-44a2-9d5c-b1dc3269ca81',
]);
$before = $teamDay();
$repo->assignTasks($sharedBatch, $admin);
$repo->assignTasks($sharedBatch, $admin);
$sharedTasks = array_column($tasksNamed($admin, $sharedTitle, $today, 'team'), null, 'shift_type_id');
check(count($sharedTasks) === 2 && $teamDay()['total'] === $before['total'] + 2, 'A batch must create and count one shared item per shift type, including after a retry.');
$sharedNight = $sharedTasks[2];
$sharedLate = $sharedTasks[4];
check($sharedNight['staff_id'] === null && $sharedNight['assignee_user_id'] === null, 'A shared task must be independent of any employee or position.');
$aliceShifts = array_column($tasksNamed($alice, $sharedTitle, $today), null, 'shift_type_id');
check($aliceShifts[2]['id'] === $tasksNamed($bob, $sharedTitle, $today)[0]['id'], 'Coworkers on Night must see the same task.');
check(count($tasksNamed($bob, $sharedTitle, $today)) === 1, 'A worker must see only the shared tasks for their working shifts.');
$lateCheck = ['id' => $sharedLate['id'], 'version' => $sharedLate['version'], 'completed' => true];
rejected(fn () => $repo->complete($lateCheck, $bob), 404);
$repo->saveTask((int) $sharedNight['id'], [
    'title' => $sharedTitle, 'instructions' => 'Check the whole shift.', 'shift_date' => $today,
    'shift_type_id' => 2, 'version' => $sharedNight['version'],
], $admin);
$sharedNight = $tasksNamed($bob, $sharedTitle, $today)[0];
check($sharedNight['instructions'] === 'Check the whole shift.', 'A manager must be able to edit the shared item for everyone.');
$nightCheck = ['id' => $sharedNight['id'], 'version' => $sharedNight['version'], 'completed' => true];
$repo->complete($nightCheck, $alice);
$checkedNight = $tasksNamed($bob, $sharedTitle, $today)[0];
$repo->complete($nightCheck, $bob);
$again = $tasksNamed($bob, $sharedTitle, $today)[0];
check($again['status'] === 'completed' && (int) $again['completed_by_user_id'] === 2
    && $again['completed_by_name'] === 'Alice' && $again['completed_at'] !== null
    && $again['completed_at'] === $checkedNight['completed_at'] && $again['version'] === $checkedNight['version'],
    'A second check must preserve the original completion time and employee.');
check(!$again['can_check'] && $teamDay()['completed'] === $before['completed'] + 1, 'Coworkers must see one completion and only the completer can reopen it.');
$reopen = array_replace($nightCheck, ['version' => $again['version'], 'completed' => false]);
rejected(fn () => $repo->complete($reopen, $bob), 409);
$repo->complete($reopen, $alice);
check($tasksNamed($bob, $sharedTitle, $today)[0]['status'] === 'pending', 'Reopening must update the shared item for the whole shift.');

$pendingNight = $tasksNamed($bob, $sharedTitle, $today)[0];
$skip = ['id' => $pendingNight['id'], 'version' => $pendingNight['version'], 'skipped' => true];
$repo->skip($skip, $alice);
$repo->skip($skip, $bob);
$skippedNight = $tasksNamed($bob, $sharedTitle, $today)[0];
check($skippedNight['status'] === 'skipped' && $skippedNight['completed_at'] === null && !$skippedNight['can_check']
    && $skippedNight['skipped_by_name'] === 'Alice' && $skippedNight['skipped_at'] !== null && !$skippedNight['can_skip'],
    'A shared skip must keep its original attribution and be visible to coworkers without counting as completion.');
$skippedDay = $teamDay();
check($skippedDay['skipped'] === 1 && $skippedDay['completed'] === $before['completed'] && $skippedDay['total'] === $before['total'] + 2,
    'Calendar must count a shared skip once and preserve the assignment and completion totals.');
rejected(fn () => $repo->complete(['id' => $skippedNight['id'], 'version' => $skippedNight['version'], 'completed' => true], $bob), 409);
$undoSkip = array_replace($skip, ['version' => $skippedNight['version'], 'skipped' => false]);
rejected(fn () => $repo->skip($undoSkip, $bob), 409);
$repo->skip($undoSkip, $alice);
check($tasksNamed($bob, $sharedTitle, $today)[0]['status'] === 'pending' && $teamDay()['skipped'] === 0,
    'Undoing a skip must restore the outstanding task for the whole shift.');

$sharedRuleTitle = 'Shared recurring checks';
$repo->saveRule(null, [
    'title' => $sharedRuleTitle, 'starts_on' => $today, 'shift_type_ids' => [2, 4],
    'schedule' => ['frequency' => 'daily', 'interval' => 1, 'weekdays' => range(1, 7), 'shared' => true],
], $admin);
$sharedRule = $findRule($sharedRuleTitle);
$recurringTasks = $tasksNamed($admin, $sharedRuleTitle, $today, 'team');
check(count($recurringTasks) === 2 && count($tasksNamed($bob, $sharedRuleTitle, $today)) === 1, 'Recurring projections must also collapse to one task per dated shift.');
$projection = ['rule_id' => $sharedRule['id'], 'shift_type_id' => 2, 'shift_date' => $today, 'version' => 0, 'completed' => true];
rejected(fn () => $repo->complete(array_replace($projection, ['shift_type_id' => 4]), $bob), 404);
$repo->complete($projection, $bob);
$repo->complete($projection, $alice);
$repo->complete(array_replace($projection, ['shift_type_id' => 4]), $alice);
$recurringDone = array_column($tasksNamed($admin, $sharedRuleTitle, $today, 'team'), null, 'shift_type_id');
check(count($recurringDone) === 2 && $recurringDone[2]['completed_by_name'] === 'Bob'
    && $recurringDone[4]['completed_by_name'] === 'Alice' && $teamDay()['completed'] === $before['completed'] + 2,
    'Shared recurring completions must keep the original attribution and stay independent across shifts.');
check($tasksNamed($bob, $sharedRuleTitle, $tomorrow)[0]['status'] === 'pending', 'The next date must have a fresh occurrence.');

$skipRuleTitle = 'Optional recurring check';
$repo->saveRule(null, [
    'title' => $skipRuleTitle, 'starts_on' => $today, 'shift_type_ids' => [2],
    'schedule' => ['frequency' => 'daily', 'interval' => 1, 'weekdays' => range(1, 7), 'shared' => true],
], $admin);
$skipRule = $findRule($skipRuleTitle);
$projectedSkip = ['rule_id' => $skipRule['id'], 'shift_type_id' => 2, 'shift_date' => $today, 'version' => 0, 'skipped' => true];
rejected(fn () => $repo->skip(array_replace($projectedSkip, ['shift_date' => $tomorrow]), $bob), 409);
$repo->skip($projectedSkip, $bob);
$repo->skip($projectedSkip, $alice);
$decisions = $tasksNamed($admin, $skipRuleTitle, $today, 'team');
check(count($decisions) === 1 && $decisions[0]['id'] !== null && $decisions[0]['status'] === 'skipped'
    && $decisions[0]['skipped_by_name'] === 'Bob', 'Skipping a recurring task must record one attributed occurrence.');
check($tasksNamed($bob, $skipRuleTitle, $tomorrow)[0]['status'] === 'pending', 'A skip must apply only to the selected recurring occurrence.');

$completedId = (int) $complete['id'];
$completedFlag = ['version' => $complete['version'], 'note' => '  Check the handover folder again.  '];
$skippedId = (int) $decisions[0]['id'];
$skippedFlag = ['version' => $decisions[0]['version'], 'note' => 'Please confirm why this was skipped.'];
$pendingFlag = $tasksNamed($bob, $sharedTitle, $today)[0];
$beforeFlags = $teamDay();
$revision = $live->revision('daily-tasks');
$recipientLive = $live->notificationChannel((int) $bob['id']);
$beforeRecipient = $live->revision($recipientLive);
$inbox = new ERCHub\NotificationRepository($db, $live);

check($decisions[0]['can_flag_discrepancy'] && !$pendingFlag['can_flag_discrepancy'], 'Only a marked result can be flagged.');
rejected(fn () => $repo->flagDiscrepancy($skippedId, $skippedFlag, $manager), 403);
rejected(fn () => $repo->flagDiscrepancy($skippedId, $skippedFlag, $bob), 403);
rejected(fn () => $repo->flagDiscrepancy($skippedId, $skippedFlag, array_replace($authorised, ['read_only_modules' => ['daily_tasks']])), 403);
rejected(fn () => $repo->flagDiscrepancy((int) $pendingFlag['id'], ['version' => $pendingFlag['version']], $authorised), 409);
rejected(fn () => $repo->flagDiscrepancy($skippedId, ['version' => (int) $skippedFlag['version'] + 1], $authorised), 409);
try {
    $repo->flagDiscrepancy($skippedId, array_replace($skippedFlag, ['note' => str_repeat('x', 501)]), $authorised);
    throw new RuntimeException('An oversized discrepancy note was accepted.');
} catch (InvalidArgumentException) {}
check($live->revision('daily-tasks') === $revision, 'Rejected flags must leave the checklist revision unchanged.');

// Imported outcomes can predate actor tracking. The individual assignee is then the recipient.
$db->prepare('UPDATE hub_daily_tasks SET completed_by_user_id = NULL, completed_by_name = NULL WHERE id = ?')->execute([$completedId]);
$repo->flagDiscrepancy($completedId, $completedFlag, $authorised);
$repo->flagDiscrepancy($skippedId, $skippedFlag, $authorised);
$repo->flagDiscrepancy($skippedId, $skippedFlag, $authorised);
rejected(fn () => $repo->flagDiscrepancy($skippedId, $skippedFlag, $admin), 409);
check($live->revision('daily-tasks') === $revision + 2 && $live->revision($recipientLive) === $beforeRecipient + 1,
    'Two flags should refresh the checklist, while a retry must not send another notification.');
check($teamDay() == $beforeFlags, 'Flags must preserve completion, skip and Calendar totals.');
$flaggedCompleted = $tasksNamed($alice, $complete['title'], $today)[0];
$flaggedSkipped = $tasksNamed($admin, $skipRuleTitle, $today, 'team')[0];
check($flaggedCompleted['status'] === 'completed' && $flaggedCompleted['discrepancy']['note'] === trim($completedFlag['note']),
    'A legacy completion must retain its status and show its flag to the individual employee.');
check($flaggedSkipped['status'] === 'skipped' && $flaggedSkipped['discrepancy']['outcome_at'] === $decisions[0]['skipped_at']
    && $flaggedSkipped['discrepancy']['flagged_by_name'] === $authorised['display_name']
    && !$flaggedSkipped['can_flag_discrepancy'], 'The flag must preserve the precise outcome and record who raised it.');
check($tasksNamed($bob, $skipRuleTitle, $today)[0]['discrepancy']['current'] === true
    && $tasksNamed($alice, $skipRuleTitle, $today)[0]['discrepancy'] === null,
    'The private details of a shared flag belong to the employee who marked it and to managers.');

$bobInbox = $inbox->summaryForUser((int) $bob['id']);
$aliceInbox = $inbox->listForUser((int) $alice['id']);
check(count($bobInbox['items']) === 1 && $bobInbox['module_counts'] === ['daily-tasks' => 1]
    && $bobInbox['items'][0]['type'] === 'daily_task_discrepancy'
    && $bobInbox['items'][0]['link_url'] === '/resources/daily-tasks?view=mine&date=' . $today . '#daily-task-' . $skippedId
    && str_contains($bobInbox['items'][0]['message'], $skippedFlag['note'])
    && count($aliceInbox) === 1 && str_ends_with($aliceInbox[0]['link_url'], '#daily-task-' . $completedId),
    'Notifications must be private, give the reason, and link to the exact dated task.');
check($inbox->markReadForLocation((int) $bob['id'], '/resources/daily-tasks', ['date' => $today]) === 1
    && $inbox->summaryForUser((int) $bob['id'])['unread_count'] === 0, 'Daily Tasks must clear its unread counter on visit.');

$repo->skip(['id' => $skippedId, 'version' => $flaggedSkipped['version'], 'skipped' => false], $bob);
$reopened = $tasksNamed($admin, $skipRuleTitle, $today, 'team')[0];
check($reopened['status'] === 'pending' && $reopened['discrepancy']['outcome'] === 'skipped'
    && !$reopened['discrepancy']['current'] && !$reopened['can_flag_discrepancy'],
    'Reopening must retain the earlier discrepancy as history.');
$repo->complete(['id' => $skippedId, 'version' => $reopened['version'], 'completed' => true], $alice);
$newOutcome = $tasksNamed($admin, $skipRuleTitle, $today, 'team')[0];
check($newOutcome['can_flag_discrepancy'], 'A new outcome must be eligible for review.');
$repo->flagDiscrepancy($skippedId, ['version' => $newOutcome['version']], $admin);
check($tasksNamed($alice, $skipRuleTitle, $today)[0]['discrepancy']['outcome'] === 'completed'
    && $tasksNamed($bob, $skipRuleTitle, $today)[0]['discrepancy']['note'] === $skippedFlag['note'],
    'A new flag on the same shared task must be stored separately and go to the new recorder.');
$db->prepare('UPDATE rota_entries SET shift_type_id = 3 WHERE staff_id = 11 AND shift_date = ?')->execute([$today]);
check((int) $tasksNamed($bob, $skipRuleTitle, $today)[0]['id'] === $skippedId, 'The notification link must still work after a Rota change.');

if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $db->exec("CREATE TEMP TRIGGER reject_flag_notification BEFORE INSERT ON hub_notifications
        BEGIN SELECT RAISE(ABORT, 'Test notification failure'); END");
    $revision = $live->revision('daily-tasks');
    try {
        $repo->flagDiscrepancy((int) $recurringDone[2]['id'], ['version' => $recurringDone[2]['version']], $admin);
        throw new RuntimeException('Expected the test notification to fail.');
    } catch (PDOException $error) {
        check(str_contains($error->getMessage(), 'Test notification failure'), 'Unexpected notification test error.');
    }
    $unflagged = array_column($tasksNamed($admin, $sharedRuleTitle, $today, 'team'), null, 'shift_type_id')[2];
    check($unflagged['discrepancy'] === null && $live->revision('daily-tasks') === $revision,
        'A notification failure must roll back the flag and the live update.');
}

$move->execute([3, 'Bob', 11]);
$db->prepare("UPDATE rota_entries SET shift_type_id = 1, display_code = 'D' WHERE staff_id IN (10, 11) AND shift_date IN (?, ?)")
    ->execute([$today, $tomorrow]);
$db->prepare("UPDATE rota_entries SET work_shift_type = CASE WHEN staff_id = 10 THEN 'shift' ELSE 'office' END
    WHERE staff_id IN (10, 11) AND shift_date = ?")->execute([$tomorrow]);
$profiles = array_column($repo->board($admin, $today, 'team')['shifts'], 'work_shift_type', 'staff_id');
check($profiles[10] === 'office' && $profiles[11] === 'shift', 'The board must distinguish Office and Shift Work on the same Day code.');

$officeBatch = array_replace($sharedBatch, [
    'title' => 'Office handover', 'shift_type_ids' => [1], 'day_shift_types' => [1 => 'office'],
    'request_key' => '63c3645e-024f-49f2-be10-5c409dd6ec3d',
]);
$repo->assignTasks($officeBatch, $admin);
$repo->assignTasks($officeBatch, $admin);
$officeItem = $tasksNamed($alice, $officeBatch['title'], $today)[0];
check($officeItem['work_shift_type'] === 'office' && $tasksNamed($bob, $officeBatch['title'], $today) === [],
    'A shared Office task should reach only people on Office Day.');
$officeCheck = ['id' => $officeItem['id'], 'version' => $officeItem['version'], 'completed' => true];
rejected(fn () => $repo->complete($officeCheck, $bob), 404);
$repo->complete($officeCheck, $alice);
check($tasksNamed($alice, $officeBatch['title'], $today)[0]['completed_by_name'] === 'Alice', 'A matching employee can check off an Office task.');
$bothBatch = array_replace($officeBatch, [
    'title' => 'Both Day handover', 'day_shift_types' => [], 'request_key' => '361b4672-65dc-4fe0-96f0-82c3eb95e610',
]);
$repo->assignTasks($bothBatch, $admin);
check($tasksNamed($alice, $bothBatch['title'], $today)[0]['id'] === $tasksNamed($bob, $bothBatch['title'], $today)[0]['id'],
    'A task for Both Day Shifts must remain a single shared item.');

$coverRule = [
    'title' => 'Shift Work Day checks', 'starts_on' => $today, 'shift_type_ids' => [1], 'day_shift_types' => [1 => 'shift'],
    'schedule' => ['frequency' => 'daily', 'interval' => 1, 'weekdays' => range(1, 7), 'shared' => true],
];
$repo->saveRule(null, $coverRule, $admin);
$savedCoverRule = $findRule($coverRule['title']);
check($savedCoverRule['schedule']['day_shift_types'] === [1 => 'shift'], 'A recurring Day classification must round-trip.');
check(count($tasksNamed($bob, $coverRule['title'], $today)) === 1 && $tasksNamed($alice, $coverRule['title'], $today) === [],
    'Only the employee on the selected Day type can see the recurring item.');
check(count($tasksNamed($alice, $coverRule['title'], $tomorrow)) === 1 && $tasksNamed($bob, $coverRule['title'], $tomorrow) === [],
    'A Day cover override must change eligibility independently of employee profiles.');
$coverCheck = ['rule_id' => $savedCoverRule['id'], 'shift_type_id' => 1, 'shift_date' => $today, 'version' => 0, 'completed' => true];
rejected(fn () => $repo->complete($coverCheck, $alice), 404);
$repo->complete($coverCheck, $bob);
$completedCover = $tasksNamed($admin, $coverRule['title'], $today, 'team')[0];
check($completedCover['work_shift_type'] === 'shift' && $completedCover['completed_by_name'] === 'Bob',
    'Materialising a recurring item must preserve both its Day type and completion attribution.');

echo "Daily Tasks passed: destination links, individual assignments, shared shifts, attributed completions and skips, recurrence and Calendar.\n";
echo "Discrepancy flags passed: Powers, historical outcomes, shared privacy, notification links, retries and atomic delivery.\n";
echo "Day shift targeting passed: profile defaults, cover overrides, shared access, legacy Day tasks and recurrence.\n";

// Use the fixture's dated Rota positions, with a clean plan for block cases.
$db->exec('DELETE FROM rota_entries');
$db->exec('UPDATE hub_daily_task_rules SET cancelled_at = CURRENT_TIMESTAMP');
$insertShift = $db->prepare('INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code) VALUES (?, ?, ?, ?)');
$insertSnapshot = $db->prepare('INSERT INTO rota_planned_shift_cells (staff_id, shift_date, shift_type_id, work_shift_type) VALUES (?, ?, ?, ?)');
$shiftUpdate = $db->prepare('UPDATE rota_entries SET shift_type_id = ?, display_code = ? WHERE staff_id = ? AND shift_date = ?');
$day = new DateTimeImmutable($today, new DateTimeZone('Europe/London'));
$dateAt = static fn (DateTimeImmutable $base, int $offset): string => $base->modify(sprintf('%+d days', $offset))->format('Y-m-d');
$startAcrossMonth = $day->modify('first day of this month')->modify('+2 months')->modify('-2 days');
$crossing = array_map(static fn (int $i): string => $dateAt($startAcrossMonth, $i), range(0, 3));
foreach ($crossing as $date) {
    $insertShift->execute([11, $date, 1, 'D']);
}
$personalBlock = [
    'title' => 'End of block workstation', 'starts_on' => $today, 'shift_type_ids' => [1], 'day_shift_types' => [1 => 'shift'],
    'schedule' => ['frequency' => 'shift_block', 'assignee_user_ids' => [3], 'shared' => false],
];
$repo->saveRule(null, $personalBlock, $admin);
$personalRule = $findRule($personalBlock['title']);
check($personalRule['schedule']['block_lengths'] === ['shift' => 4, 'office' => 5],
    'A new rule should use the configured block lengths.');
$blockTasks = static fn (string $date, ?array $actor = null): array => $tasksNamed($actor ?? $bob, $personalBlock['title'], $date);
foreach (array_slice($crossing, 0, 3) as $date) {
    check($blockTasks($date) === [], 'A block task should be hidden on the first three shifts.');
}
$last = $blockTasks($crossing[3])[0];
check($last['block_starts_on'] === $crossing[0] && $last['block_ends_on'] === $crossing[3],
    'A Day block can span two months.');
$calendar = $repo->board($bob, $crossing[3], 'mine', 'calendar');
check(in_array($personalBlock['title'], $calendar['days'][$crossing[3]]['titles'], true),
    'The calendar should show the block task on the same date as its checklist.');

$leaveId = $db->prepare('SELECT id FROM rota_entries WHERE staff_id = 11 AND shift_date = ?');
$leaveId->execute([$crossing[1]]);
$db->prepare('INSERT INTO hub_leave_rota_changes VALUES (11, ?, 456, ?, ?, NULL)')
    ->execute([$crossing[1], '{"shift_type_id":1,"work_shift_type":null}', $leaveId->fetchColumn()]);
$db->prepare("UPDATE rota_entries SET shift_type_id = 3, display_code = 'L', note = 'Approved leave #456' WHERE staff_id = 11 AND shift_date = ?")
    ->execute([$crossing[1]]);
check($blockTasks($crossing[0]) === [] && $blockTasks($crossing[3])[0]['block_key'] === $last['block_key'],
    'Approved leave in the middle of a run should preserve a single block.');

$insertSnapshot->execute([11, $crossing[3], 1, 'shift']);
$shiftUpdate->execute([2, 'N/CS', 11, $crossing[3]]);
check($blockTasks($crossing[3]) === [] && $blockTasks($crossing[2])[0]['block_key'] === $last['block_key'],
    'A non-matching final shift should move an individual task to the last eligible shift.');
check($blockTasks($crossing[2], $alice) === [], 'A moved individual task must stay private to its assignee.');
$shiftUpdate->execute([1, 'D', 11, $crossing[3]]);
check($blockTasks($crossing[2]) === [] && $blockTasks($crossing[3])[0]['block_key'] === $last['block_key'],
    'Restoring an unrecorded final shift should move the task back.');

$currentRun = array_map(static fn (int $i): string => $dateAt($day, $i), range(-3, 0));
foreach ($currentRun as $date) {
    $insertShift->execute([11, $date, 1, 'D']);
}
$db->prepare('UPDATE hub_daily_task_rules SET starts_on = ? WHERE id = ?')->execute([$currentRun[0], $personalRule['id']]);
$blockToday = $blockTasks($today)[0];
$completeBlock = [
    'block_key' => $blockToday['block_key'], 'block_ends_on' => $today, 'rule_id' => $personalRule['id'], 'shift_date' => $today,
    'staff_id' => 11, 'version' => 0, 'completed' => true,
];
rejected(fn () => $repo->complete($completeBlock, $alice), 409);
$repo->complete($completeBlock, $bob);
$repo->complete($completeBlock, $bob);
$insertSnapshot->execute([11, $today, 1, 'shift']);
$shiftUpdate->execute([3, 'L', 11, $today]);
check($blockTasks($today)[0]['completed_by_name'] === 'Bob' && count($blockTasks($today)) === 1
    && $blockTasks($currentRun[2]) === [], 'A recorded outcome should stay on its original checklist after leave is added.');

$db->exec("INSERT INTO rota_staff VALUES (90,4,1,0,NULL,70)");
$db->exec("INSERT INTO rota_staff_assignments VALUES (90,90,4,'Supervisor with Power','Team',0,'2025-01-01',NULL)");
foreach ($currentRun as $date) {
    $insertShift->execute([90, $date, 1, 'D']);
}
$sharedBlock = array_replace($personalBlock, ['title' => 'Shared end of block', 'schedule' => ['frequency' => 'shift_block', 'shared' => true]]);
$repo->saveRule(null, $sharedBlock, $admin);
$shared = $tasksNamed($authorised, $sharedBlock['title'], $today);
check(count($shared) === 1 && $shared[0]['assignee_user_id'] === null && $tasksNamed($bob, $sharedBlock['title'], $today) === [],
    'The shared task should appear once and be completable by eligible cover on the planned end date.');
$sharedCheck = ['rule_id' => $shared[0]['rule_id'], 'block_key' => $shared[0]['block_key'], 'block_ends_on' => $today,
    'shift_date' => $today, 'shift_type_id' => 1, 'version' => 0, 'completed' => true];
$repo->complete($sharedCheck, $authorised);
$sharedRecorded = $tasksNamed($admin, $sharedBlock['title'], $today, 'team');
check(count($sharedRecorded) === 1 && $sharedRecorded[0]['completed_by_name'] === 'Supervisor with Power' && $sharedRecorded[0]['completed_at'],
    'Both planned endings should resolve to the same shared task, with the actual person and time recorded.');

$lateBlock = array_replace($personalBlock, ['title' => 'Late individual block']);
$repo->saveRule(null, $lateBlock, $admin);
$lateRule = $findRule($lateBlock['title']);
$db->prepare('UPDATE hub_daily_task_rules SET starts_on = ? WHERE id = ?')->execute([$currentRun[0], $lateRule['id']]);
$review = $repo->board($authorised, $today, 'recurring')['block_review'];
check(count($review) === 1 && $review[0]['title'] === $lateBlock['title'] && $review[0]['block_ends_on'] === $today,
    'A changed last day with no remaining working shift should require reassignment, excluding completed tasks.');
$move = [
    'rule_id' => $lateRule['id'], 'block_key' => $review[0]['block_key'], 'block_ends_on' => $today,
    'shift_date' => $today, 'staff_id' => 90, 'assignee_user_id' => 4, 'shift_type_id' => 1, 'work_shift_type' => 'shift', 'version' => 0,
];
rejected(fn () => $repo->reassignBlockTask($move, $manager), 403);
rejected(fn () => $repo->reassignBlockTask(array_replace($move, ['assignee_user_id' => 3]), $authorised), 409);
$repo->reassignBlockTask($move, $authorised);
check($repo->board($authorised, $today, 'recurring')['block_review'] === [], 'The reassignment should resolve the review.');
$assigned = $tasksNamed($authorised, $lateBlock['title'], $today)[0];
check($assigned['block_key'] === $review[0]['block_key'] && $assigned['assignee_name'] === 'Supervisor with Power',
    'Reassignment should preserve the block and put it on the selected checklist.');
$repo->skip(['id' => $assigned['id'], 'version' => $assigned['version'], 'skipped' => true], $authorised);
$recordedSkip = $tasksNamed($authorised, $lateBlock['title'], $today)[0];
check($recordedSkip['skipped_by_name'] === 'Supervisor with Power' && $recordedSkip['skipped_at'],
    'A reassigned task should record the person and time for a skip.');

$draft = $day->modify('first day of this month')->modify('+5 months');
foreach ([0, 1] as $offset) {
    $insertShift->execute([11, $dateAt($draft, $offset), 1, 'D']);
}
check($blockTasks($dateAt($draft, 1)) === [], 'An unfinished future Rota should not turn a partial run into a final shift.');
echo "Shift-block tasks passed: month boundaries, mid-block leave, shorter unfinished drafts, cover, stable outcomes and reassignment.\n";

$mixedStart = $day->modify('first day of this month')->modify('+7 months');
$mixedRuleInput = array_replace($personalBlock, [
    'title' => 'Mixed Shift Work handover', 'starts_on' => $mixedStart->format('Y-m-d'), 'shift_type_ids' => [1, 2],
]);
$repo->saveRule(null, $mixedRuleInput, $admin);
$mixedRule = $findRule($mixedRuleInput['title']);
$legacySchedule = $mixedRule['schedule'];
$legacySchedule['block_lengths'] = ['day' => 4, 'night' => 4, 'office' => 5];
$db->prepare('UPDATE hub_daily_task_rules SET schedule_json = ? WHERE id = ?')
    ->execute([json_encode($legacySchedule, JSON_THROW_ON_ERROR), $mixedRule['id']]);
check($findRule($mixedRuleInput['title'])['schedule']['block_lengths'] === ['shift' => 4, 'office' => 5],
    'Saved Day and Night lengths should load as a single Shift Work length.');
$nightOnly = array_replace($mixedRuleInput, ['title' => 'Night-only handover', 'shift_type_ids' => [2], 'day_shift_types' => []]);
$repo->saveRule(null, $nightOnly, $admin);
$mixedTasks = static fn (string $date): array => $tasksNamed($bob, $mixedRuleInput['title'], $date);

// Exercise all sixteen four-shift combinations, including the usual D-D-N-N.
foreach (range(0, 15) as $pattern) {
    $first = $mixedStart->modify('+' . ($pattern * 6) . ' days');
    foreach (range(0, 3) as $offset) {
        $night = (bool) ($pattern & (1 << $offset));
        $insertShift->execute([11, $dateAt($first, $offset), $night ? 2 : 1, $night ? 'N' : 'D']);
    }
    foreach (range(0, 2) as $offset) {
        check($mixedTasks($dateAt($first, $offset)) === [], 'A Day/Night transition must not trigger an early block task.');
    }
    $end = $dateAt($first, 3);
    $endTasks = $mixedTasks($end);
    check(count($endTasks) === 1 && $endTasks[0]['block_starts_on'] === $dateAt($first, 0),
        'Each four-shift combination should produce one task on shift four.');
    check(count($tasksNamed($bob, $nightOnly['title'], $end)) === (int) (bool) ($pattern & 8),
        'A Night-only task should be due only when the full block ends in a Night shift.');
}

$lastNight = $dateAt($mixedStart, 8 * 6 + 3);
$priorDay = $dateAt($mixedStart, 8 * 6 + 2);
$originalTask = $mixedTasks($lastNight)[0];
$insertSnapshot->execute([11, $lastNight, 2, null]);
$shiftUpdate->execute([3, 'L', 11, $lastNight]);
check($mixedTasks($lastNight) === [] && $mixedTasks($priorDay)[0]['block_key'] === $originalTask['block_key'],
    'If the fourth shift is Night, a task eligible for both can move to the preceding Day shift.');
$mixedShared = array_replace($mixedRuleInput, [
    'title' => 'Shared mixed block with no cover', 'schedule' => ['frequency' => 'shift_block', 'shared' => true],
]);
$repo->saveRule(null, $mixedShared, $admin);
$reviews = array_values(array_filter($repo->board($authorised, $lastNight, 'recurring')['block_review'],
    static fn (array $task): bool => $task['title'] === $mixedShared['title'] && $task['block_ends_on'] === $lastNight));
check(count($reviews) === 1 && $reviews[0]['shift_code'] === 'N',
    'A shared final Night without cover should retain the planned shift code in the reassignment list.');
$shiftUpdate->execute([1, 'D/CS', 11, $lastNight]);
check($mixedTasks($priorDay) === [] && $mixedTasks($lastNight)[0]['shift_type_id'] === 1,
    'A Day cover shift can keep the individual task on the last planned date when both types are selected.');

$incomplete = $mixedStart->modify('+100 days');
$db->prepare("INSERT INTO rota_months (month_start, status) VALUES (?, 'published')")->execute([$incomplete->format('Y-m-01')]);
$insertShift->execute([11, $dateAt($incomplete, 0), 1, 'D']);
$insertShift->execute([11, $dateAt($incomplete, 1), 2, 'N']);
$insertShift->execute([11, $dateAt($incomplete, 2), 2, 'N']);
check($mixedTasks($dateAt($incomplete, 2)) === [], 'A real three-shift run followed by rest must not fire the four-shift task.');
echo "Mixed Shift Work blocks passed: all sixteen Day/Night combinations, existing recurring rules, final shift filters and mixed cover.\n";

$daysOwed = $mixedStart->modify('+115 days');
$db->exec("INSERT INTO rota_shift_types VALUES (90, 'DO', 'Days owed', 'none', 90, 1, '#69A7E8', '#173F66')");
foreach ([[90, 'DO'], [1, 'D'], [2, 'N'], [2, 'N']] as $offset => [$type, $code]) {
    $insertShift->execute([11, $dateAt($daysOwed, $offset), $type, $code]);
}
$endOfBlock = $dateAt($daysOwed, 3);
check($mixedTasks($endOfBlock) === [], 'A Days Owed cell without an original working shift does not count toward a work block.');
$insertSnapshot->execute([11, $dateAt($daysOwed, 0), 1, 'shift']);
check($mixedTasks($dateAt($daysOwed, 0)) === [] && $mixedTasks($dateAt($daysOwed, 1)) === []
    && count($mixedTasks($endOfBlock)) === 1, 'Days Owed in the first planned slot must preserve the fourth slot as the block end.');
$sharedEnd = $tasksNamed($bob, $mixedShared['title'], $endOfBlock);
check(count($sharedEnd) === 1 && $sharedEnd[0]['shift_code'] === 'N',
    'A shared block task should be available on the fourth shift when the first was converted to Days Owed.');
echo "Days Owed in the first block slot preserves the fourth-shift task.\n";
