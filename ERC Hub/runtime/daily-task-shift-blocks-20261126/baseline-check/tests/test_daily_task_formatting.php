<?php

declare(strict_types=1);

require __DIR__ . '/daily-tasks-fixture.php';
$root = dirname(__DIR__);
dailyTaskClasses($root);
$db = dailyTaskSqlite();
seedDailyTaskFixture($db, $root);
['repo' => $repo, 'actors' => $actors, 'today' => $today, 'tomorrow' => $tomorrow] = dailyTaskContext($db);
[$admin, $alice, $bob] = array_values($actors);
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$taskNamed = static function (array $actor, string $title, string $date) use ($repo): array {
    return array_values(array_filter($repo->board($actor, $date)['tasks'], static fn (array $task): bool => $task['title'] === $title))[0];
};
$ruleNamed = static function (string $title) use ($repo, $admin): array {
    return array_values(array_filter($repo->board($admin, null, 'recurring')['rules'], static fn (array $rule): bool => $rule['title'] === $title))[0];
};
$snapshot = static fn (): array => array_map(static fn (string $table): array => $db->query('SELECT * FROM ' . $table . ' ORDER BY 1')->fetchAll(),
    ['hub_daily_tasks', 'hub_daily_task_rules', 'hub_daily_task_assignment_requests', 'hub_live_revisions']);
$reject = static function (callable $operation) use ($check, $snapshot, $db): void {
    $before = $snapshot();
    try {
        $operation();
        throw new LogicException('Invalid formatting was accepted.');
    } catch (InvalidArgumentException) {
        $check(!$db->inTransaction() && $before === $snapshot(), 'Rejected formatting must leave all tasks, receipts and revisions unchanged.');
    }
};
$defaults = ['text_color' => '', 'is_bold' => false, 'is_italic' => false, 'is_underline' => false, 'text_align' => 'left'];
$style = ['text_color' => '#a1324b', 'is_bold' => true, 'is_italic' => true, 'is_underline' => true, 'text_align' => 'center'];
$normalStyle = array_replace($style, ['text_color' => '#A1324B']);
$base = ['staff_id' => 10, 'shift_date' => $today, 'shift_type_id' => 1, 'assignee_user_id' => 2,
    'title' => 'Formatted Instructions', 'instructions' => "Check the folder.\n<script>Text only</script>", 'link_url' => '/rota', 'link_new_tab' => true];
$repo->saveTask(null, $base, $admin);
$task = $taskNamed($alice, $base['title'], $today);
$check($task['instructions_format'] === $defaults, 'Existing plain instructions must use the standard appearance without any font size.');
$repo->saveTask((int) $task['id'], $base + ['version' => $task['version'], 'instructions_format' => $style], $admin);
$task = $taskNamed($alice, $base['title'], $today);
$check($task['instructions_format'] === $normalStyle && $task['instructions'] === $base['instructions'], 'Formatting must round-trip separately from the plain instructions.');
$check(!isset($task['instructions_format_json']) && !array_key_exists('font_size_px', $task['instructions_format']), 'The API must expose safe formatting, not storage fields or text sizing.');
$repo->saveTask((int) $task['id'], $base + ['version' => $task['version']], $admin);
$task = $taskNamed($alice, $base['title'], $today);
$check($task['instructions_format'] === $normalStyle && $task['link_new_tab'] === true, 'An older editor must not erase formatting or affect task links.');

foreach ([['text_color' => 'red;position:fixed'], ['text_color' => '<script>'], ['font_size_px' => 16],
    ['is_bold' => ['true']], ['is_italic' => 'yes'], ['text_align' => 'justify'], ['style' => 'display:none'],
    ['onclick' => 'alert(1)'], ['bold'], '<b>HTML</b>', null] as $invalid) {
    $reject(fn () => $repo->saveTask((int) $task['id'], $base + ['version' => $task['version'], 'instructions_format' => $invalid], $admin));
}

$batch = ['title' => 'Shared Formatting', 'instructions' => 'Read the shift notes.', 'shift_date' => $today,
    'shift_type_ids' => [1, 2], 'assign_to_all' => false, 'shifts' => [],
    'request_key' => '61aaf792-e0bd-4ee9-8a50-2c303d9ea3a3', 'instructions_format' => $style];
$repo->assignTasks($batch, $admin);
$repo->assignTasks(array_replace($batch, ['instructions_format' => array_reverse($normalStyle, true)]), $admin);
foreach ([$alice, $bob] as $employee) {
    $check($taskNamed($employee, $batch['title'], $today)['instructions_format'] === $normalStyle, 'Every assigned shift must receive the same formatting.');
}
try {
    $repo->assignTasks(array_replace($batch, ['instructions_format' => []]), $admin);
    throw new LogicException('A retried assignment accepted a different style.');
} catch (RuntimeException $error) {
    $check($error->getCode() === 409, 'Assignment receipts must include canonical formatting.');
}
$check((int) $db->query("SELECT COUNT(*) FROM hub_daily_tasks WHERE title = 'Shared Formatting'")->fetchColumn() === 2, 'A formatted assignment retry must not duplicate tasks.');

$ruleInput = ['title' => 'Recurring Instructions', 'instructions' => 'Check both doors.', 'starts_on' => $today,
    'shift_type_ids' => [1], 'instructions_format' => $style,
    'schedule' => ['frequency' => 'daily', 'interval' => 1, 'weekdays' => range(1, 7), 'shared' => true]];
$repo->saveRule(null, $ruleInput, $admin);
$rule = $ruleNamed($ruleInput['title']);
$check($rule['instructions_format'] === $normalStyle && $taskNamed($alice, $ruleInput['title'], $today)['instructions_format'] === $normalStyle,
    'A recurring rule and its unrecorded occurrences must share formatting.');
$outcome = ['rule_id' => $rule['id'], 'shift_date' => $today, 'shift_type_id' => 1, 'version' => 0, 'skipped' => true];
$repo->skip($outcome, $alice);
$check($taskNamed($alice, $ruleInput['title'], $today)['instructions_format'] === $normalStyle, 'Materialising a skipped occurrence must snapshot its formatting.');
$nextStyle = array_replace($normalStyle, ['text_align' => 'right', 'is_bold' => false]);
$repo->saveRule((int) $rule['id'], array_replace($ruleInput, ['starts_on' => $tomorrow, 'version' => $rule['version'], 'instructions_format' => $nextStyle]), $admin);
$rule = $ruleNamed($ruleInput['title']);
$check($taskNamed($alice, $ruleInput['title'], $today)['instructions_format'] === $normalStyle
    && $taskNamed($alice, $ruleInput['title'], $tomorrow)['instructions_format'] === $nextStyle,
    'Updating instructions must not restyle an already recorded occurrence.');
$legacyRule = $ruleInput;
unset($legacyRule['instructions_format']);
$repo->saveRule((int) $rule['id'], array_replace($legacyRule, ['starts_on' => $tomorrow, 'version' => $rule['version'],
    'schedule' => array_replace($ruleInput['schedule'], ['interval' => 2])]), $admin);
$replacement = $ruleNamed($ruleInput['title']);
$check($replacement['id'] !== $rule['id'] && $replacement['instructions_format'] === $nextStyle,
    'A replacement schedule must keep formatting omitted by an older editor.');
$reject(fn () => $repo->saveRule((int) $replacement['id'], array_replace($ruleInput, ['starts_on' => $tomorrow,
    'version' => $replacement['version'], 'instructions_format' => ['text_align' => 'bad']]), $admin));
$repo->saveRule((int) $replacement['id'], array_replace($legacyRule, ['starts_on' => $tomorrow,
    'version' => $replacement['version'], 'schedule' => $replacement['schedule'], 'instructions_format' => []]), $admin);
$check($ruleNamed($ruleInput['title'])['instructions_format'] === $defaults
    && $taskNamed($alice, $ruleInput['title'], $tomorrow)['instructions_format'] === $defaults,
    'Resetting a recurring assignment must restore standard formatting for future occurrences.');

$repo->complete(['id' => $task['id'], 'version' => $task['version'], 'completed' => true], $alice);
$check($taskNamed($alice, $base['title'], $today)['instructions_format'] === $normalStyle, 'Completing a task must preserve its appearance.');
$shared = $taskNamed($alice, $batch['title'], $today);
$repo->saveTask((int) $shared['id'], ['title' => $batch['title'], 'instructions' => $batch['instructions'], 'shift_date' => $today,
    'shift_type_id' => 1, 'version' => $shared['version'], 'instructions_format' => []], $admin);
$check($taskNamed($alice, $batch['title'], $today)['instructions_format'] === $defaults, 'Reset must restore the standard formatting.');
$check($taskNamed($bob, $batch['title'], $today)['instructions_format'] === $normalStyle, 'Resetting one shift must not restyle another assignment.');

$richHtml = '<p><b>Check</b> the <i>folder</i>, <font color="#a1324b"><u>today</u></font>.</p><p style="text-align:right">Café 🚨 handover.</p>';
$richInput = array_replace($base, ['title' => 'Selected Word Formatting', 'instructions' => 'The server derives the plain copy.',
    'instructions_format' => ['html' => $richHtml]]);
$repo->saveTask(null, $richInput, $admin);
$richTask = $taskNamed($alice, $richInput['title'], $today);
$check($richTask['instructions'] === "Check the folder, today.\nCafé 🚨 handover.", 'Mixed-format instructions must retain a consistent plain copy and Unicode.');
$check(str_contains($richTask['instructions_format']['html'], '<b>Check</b>')
    && str_contains($richTask['instructions_format']['html'], '<i>folder</i>') && !$richTask['instructions_format']['is_bold'],
    'Word-level formatting must not turn into whole-field formatting.');
$repo->saveTask((int) $richTask['id'], array_replace($richInput, ['version' => $richTask['version']]), $admin);
$richTask = $taskNamed($alice, $richInput['title'], $today);
$legacyEdit = $richInput;
unset($legacyEdit['instructions_format']);
$legacyEdit['instructions'] = $richTask['instructions'];
$repo->saveTask((int) $richTask['id'], $legacyEdit + ['version' => $richTask['version']], $admin);
$check($taskNamed($alice, $richInput['title'], $today)['instructions_format']['html'] === $richTask['instructions_format']['html'],
    'An older editor must not erase selected text styles.');
$richTask = $taskNamed($alice, $richInput['title'], $today);
$repo->saveTask((int) $richTask['id'], array_replace($legacyEdit, ['instructions' => 'Changed in an older editor.', 'version' => $richTask['version']]), $admin);
$legacyChanged = $taskNamed($alice, $richInput['title'], $today);
$check($legacyChanged['instructions'] === 'Changed in an older editor.' && !isset($legacyChanged['instructions_format']['html']),
    'A changed plain-text edit must not display stale rich instructions.');

$unsafe = '<p onclick="bad()"><b>Safe</b><img src=x onerror="bad()"><script>bad()</script>'
    . '<a href="javascript:bad()"> words</a><span style="font-size:32px;position:fixed;color:#123456"> only</span><font size="7">.</font></p>';
$repo->saveTask(null, array_replace($base, ['title' => 'Sanitised Words', 'instructions_format' => ['html' => $unsafe]]), $admin);
$safeTask = $taskNamed($alice, 'Sanitised Words', $today);
$safeHtml = $safeTask['instructions_format']['html'];
$check($safeTask['instructions'] === 'Safe words only.' && !preg_match('/script|onclick|onerror|<img|<a\b|font-size|position|size=/i', $safeHtml),
    'Selected text must not introduce unsafe HTML, links, or sizing.');
$check(str_contains($safeHtml, 'color:#123456'), 'Sanitising must keep valid selected text colours.');
foreach ([['html' => []], ['html' => str_repeat('x', 60001)], ['html' => '<p>' . str_repeat('x', 2001) . '</p>']] as $invalidRich) {
    $reject(fn () => $repo->saveTask(null, array_replace($base, ['instructions_format' => $invalidRich]), $admin));
}

$richRuleInput = array_replace($ruleInput, ['title' => 'Recurring Mixed Words', 'instructions_format' => ['html' => $richHtml]]);
$repo->saveRule(null, $richRuleInput, $admin);
$richRule = $ruleNamed($richRuleInput['title']);
$repo->complete(['rule_id' => $richRule['id'], 'shift_date' => $today, 'shift_type_id' => 1, 'version' => 0, 'completed' => true], $alice);
$recordedHtml = $taskNamed($alice, $richRuleInput['title'], $today)['instructions_format']['html'];
$repo->saveRule((int) $richRule['id'], array_replace($richRuleInput, ['version' => $richRule['version'],
    'instructions_format' => ['html' => '<p>Check the <u>new</u> handover.</p>']]), $admin);
$check($taskNamed($alice, $richRuleInput['title'], $today)['instructions_format']['html'] === $recordedHtml
    && str_contains($taskNamed($alice, $richRuleInput['title'], $tomorrow)['instructions_format']['html'], '<u>new</u>'),
    'Editing mixed-format instructions must keep completed snapshots and update future occurrences.');

echo "Daily Task formatting passed: selected words, safe HTML, Unicode, fixed sizing, legacy saves, batch retries, shared shifts, recurring snapshots, replacements, completion, skip and reset.\n";
