<?php

declare(strict_types=1);

$root = $argv[1];
$config = require $argv[2];
foreach (['Database', 'ObserverAccess', 'PermissionRepository', 'RotaTextSizes', 'RotaRepository', 'DailyTaskRepository'] as $dependency) {
    require "$root/src/$dependency.php";
}
$db = (new ERCHub\Database($config['database']))->pdo();
$timezone = $config['app']['timezone'] ?? 'Europe/London';
$today = new DateTimeImmutable('today', new DateTimeZone($timezone));
$db->beginTransaction();
try {
    $rows = $db->query('SELECT * FROM hub_daily_task_rules WHERE id IN (1, 2) ORDER BY id FOR UPDATE')->fetchAll();
    $previous = $rows[0] ?? [];
    $edited = $rows[1] ?? [];
    $schedule = json_decode($previous['schedule_json'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
    $matches = count($rows) === 2 && (int) $previous['id'] === 1 && (int) $edited['id'] === 2
        && $today->format('Y-m-d') === '2026-11-08'
        && $previous['title'] === 'Windows Updates' && $edited['title'] === $previous['title']
        && $previous['starts_on'] === '2026-11-08' && $previous['ends_on'] === $previous['starts_on']
        && $edited['starts_on'] === '2026-11-09' && $edited['ends_on'] === null
        && $previous['created_at'] === '2026-11-08 20:38:25' && $edited['created_at'] === '2026-11-08 20:42:09'
        && (int) $previous['version'] === 2 && (int) $edited['version'] === 1
        && (int) $previous['shift_type_id'] === 2 && (int) $edited['shift_type_id'] === 2
        && $previous['cancelled_at'] === null && $edited['cancelled_at'] === null
        && $previous['previous_rule_id'] === null && $edited['previous_rule_id'] === null
        && $previous['schedule_json'] === $edited['schedule_json']
        && ($schedule['frequency'] ?? '') === 'weekly'
        && !in_array((int) $today->format('N'), $schedule['weekdays'], true)
        && $previous['instructions'] === '' && mb_strlen($edited['instructions']) === 78
        && !$db->query('SELECT id FROM hub_daily_tasks WHERE rule_id IN (1, 2) LIMIT 1 FOR UPDATE')->fetchColumn();

    if ($matches) {
        $db->prepare('UPDATE hub_daily_task_rules SET instructions = ?, ends_on = ?, version = version + 1 WHERE id = 1')
            ->execute([$edited['instructions'], $edited['ends_on']]);
        $db->exec('UPDATE hub_daily_task_rules SET cancelled_at = UTC_TIMESTAMP(), version = version + 1 WHERE id = 2');
        $db->commit();
        echo "Consolidated the Windows Updates edit on the original rule.\n";
    } else {
        $db->rollBack();
        echo "Skipped the existing Windows Updates pair because its state changed.\n";
    }
} catch (Throwable $error) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    throw $error;
}

$actor = $db->query("SELECT id, position FROM users WHERE position = 'Administrator' AND active = 1 ORDER BY id LIMIT 1")->fetch();
$actor += (new ERCHub\PermissionRepository($db))->flagsFor($actor);
$tasks = new ERCHub\DailyTaskRepository($db, new ERCHub\RotaRepository($db, $timezone), $timezone);
$rules = array_column($tasks->board($actor, null, 'recurring')['rules'], null, 'id');
if ($matches && (!isset($rules[1]) || isset($rules[2]) || $rules[1]['instructions'] !== $edited['instructions'])) {
    throw new RuntimeException('The recurring board did not show the consolidated rule.');
}
$days = $tasks->board($actor, '2026-11-16', 'team', 'calendar')['days'];
foreach (['2026-11-16', '2026-11-23'] as $date) {
    $count = $days[$date]['title_assignee_counts']->{'Windows Updates'} ?? 0;
    printf("%s Windows Updates preview assignees: %d\n", $date, $count);
}
