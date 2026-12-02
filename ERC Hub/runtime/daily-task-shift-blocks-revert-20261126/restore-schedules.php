<?php

declare(strict_types=1);

require '/var/www/erc/src/bootstrap.php';

if ($argc !== 2 || file_exists($argv[1])) {
    throw new InvalidArgumentException('Provide a new private backup path.');
}

$db = hub_db();
$db->beginTransaction();
try {
    $rules = $db->query('SELECT * FROM hub_daily_task_rules ORDER BY id FOR UPDATE')->fetchAll();
    $byId = array_column($rules, null, 'id');
    $blockRules = [];
    $normalSchedules = [];
    foreach ($rules as $rule) {
        $schedule = $rule['schedule_json'] === null ? [] : json_decode($rule['schedule_json'], true, flags: JSON_THROW_ON_ERROR);
        if (($schedule['frequency'] ?? null) === 'shift_block') {
            $blockRules[$rule['id']] = $rule;
        } elseif (array_key_exists('block_series', $schedule) || array_key_exists('block_lengths', $schedule)) {
            unset($schedule['block_series'], $schedule['block_lengths']);
            $normalSchedules[$rule['id']] = $schedule;
        }
    }

    if ((int) $db->query('SELECT COUNT(*) FROM hub_daily_tasks
        WHERE block_key IS NOT NULL OR block_starts_on IS NOT NULL OR block_ends_on IS NOT NULL')->fetchColumn() > 0) {
        throw new RuntimeException('Recorded block outcomes need to be retained before reverting the schema.');
    }
    $restore = [];
    foreach ($blockRules as $id => $block) {
        $dependent = array_filter($rules, static fn (array $rule): bool => (int) $rule['previous_rule_id'] === (int) $id);
        $hasTasks = $db->prepare('SELECT id FROM hub_daily_tasks WHERE rule_id = ? LIMIT 1');
        $hasTasks->execute([$id]);
        if ($dependent || $hasTasks->fetchColumn() !== false) {
            throw new RuntimeException('Rule ' . $id . ' has later revisions or recorded tasks.');
        }
        if ($block['cancelled_at'] !== null || $block['previous_rule_id'] === null) {
            continue;
        }

        $previousId = $block['previous_rule_id'];
        $previous = $byId[$previousId] ?? null;
        $otherRevision = array_filter($rules, static fn (array $rule): bool =>
            $rule['cancelled_at'] === null && $rule['previous_rule_id'] === $previousId && $rule['id'] !== $block['id']);
        $dayBefore = (new DateTimeImmutable($block['starts_on']))->modify('-1 day')->format('Y-m-d');
        $supersededEnd = $block['previous_ends_on'] === null ? $dayBefore : min($dayBefore, $block['previous_ends_on']);
        if (!$previous || $previous['cancelled_at'] !== null || $previous['ends_on'] !== $supersededEnd
            || isset($blockRules[$previousId]) || $otherRevision) {
            throw new RuntimeException('The schedule preceding rule ' . $id . ' changed independently.');
        }
        $restore[$previousId] = $block;
    }

    $settingKeys = ['rota_shift_block_day', 'rota_shift_block_night', 'rota_shift_block_shift', 'rota_shift_block_office'];
    $settings = $db->query("SELECT * FROM hub_portal_settings WHERE setting_key IN
        ('rota_shift_block_day','rota_shift_block_night','rota_shift_block_shift','rota_shift_block_office') FOR UPDATE")->fetchAll();
    $backup = [
        'rules' => array_values(array_intersect_key($byId, $blockRules + $normalSchedules + $restore)),
        'planned_cells' => $db->query('SELECT * FROM rota_planned_shift_cells ORDER BY staff_id, shift_date FOR UPDATE')->fetchAll(),
        'settings' => $settings,
    ];
    $archive = json_encode($backup, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
    if (file_put_contents($argv[1], $archive, LOCK_EX) !== strlen($archive)) {
        throw new RuntimeException('Could not archive the scheduling data.');
    }

    $previousRule = $db->prepare(
        'UPDATE hub_daily_task_rules SET ends_on = ?, title = ?, instructions = ?, instructions_format_json = ?,
             link_url = ?, link_new_tab = ?, version = version + 1 WHERE id = ?'
    );
    foreach ($restore as $id => $rule) {
        $previousRule->execute([
            $rule['previous_ends_on'], $rule['title'], $rule['instructions'], $rule['instructions_format_json'],
            $rule['link_url'], $rule['link_new_tab'], $id,
        ]);
    }
    $remove = $db->prepare('DELETE FROM hub_daily_task_rules WHERE id = ?');
    foreach (array_keys($blockRules) as $id) {
        $remove->execute([$id]);
    }
    $updateSchedule = $db->prepare('UPDATE hub_daily_task_rules SET schedule_json = ?, version = version + 1 WHERE id = ?');
    foreach ($normalSchedules as $id => $schedule) {
        $updateSchedule->execute([json_encode($schedule, JSON_THROW_ON_ERROR), $id]);
    }
    $removeSetting = $db->prepare('DELETE FROM hub_portal_settings WHERE setting_key = ?');
    foreach ($settingKeys as $key) {
        $removeSetting->execute([$key]);
    }
    if ($blockRules || $normalSchedules || $settings) {
        hub_live_updates()->touch('daily-tasks');
    }
    $db->commit();
    echo json_encode([
        'archived_block_revisions' => array_keys($blockRules),
        'restored_schedule_ids' => array_keys($restore),
        'other_frequency_ids' => array_keys($normalSchedules),
        'archived_planned_cells' => count($backup['planned_cells']),
    ], JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    throw $error;
}
