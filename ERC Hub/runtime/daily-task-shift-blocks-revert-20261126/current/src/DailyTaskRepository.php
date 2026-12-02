<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/TextFormatting.php';
require_once __DIR__ . '/FormattedText.php';
require_once __DIR__ . '/NotificationRepository.php';
require_once __DIR__ . '/RotaShiftBlocks.php';

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class DailyTaskRepository
{
    private const DEFAULT_SCHEDULE = [
        'frequency' => 'daily', 'interval' => 1, 'weekdays' => [1, 2, 3, 4, 5, 6, 7], 'month_day' => null,
        'assignee_user_ids' => null, 'shift_type_ids' => null, 'day_shift_types' => [], 'shared' => false,
    ];

    private readonly DateTimeZone $timezone;
    private readonly string $lockSuffix;
    private readonly PortalSettingsRepository $settings;

    public function __construct(private readonly PDO $db, private readonly RotaRepository $rota, string $timezone)
    {
        $this->timezone = new DateTimeZone($timezone);
        $this->lockSuffix = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $this->settings = new PortalSettingsRepository($db);
    }

    public static function canUse(array $actor): bool
    {
        return !empty($actor['id']) && ($actor['position'] ?? '') !== 'Observer'
            && !in_array('daily_tasks', $actor['disabled_modules'] ?? [], true);
    }

    public static function canManage(array $actor): bool
    {
        return self::canWrite($actor) && !empty($actor['can_manage_daily_tasks']);
    }

    private static function canWrite(array $actor): bool
    {
        return self::canUse($actor) && !in_array('daily_tasks', $actor['read_only_modules'] ?? [], true);
    }

    public function board(array $actor, mixed $date = null, mixed $view = 'mine', mixed $layout = 'day'): array
    {
        if (!self::canUse($actor)) {
            throw new RuntimeException('Daily Tasks is unavailable to this account.', 403);
        }
        if (!in_array($view, ['mine', 'team', 'recurring'], true)) {
            throw new InvalidArgumentException('Choose a Daily Tasks view.');
        }
        if (!in_array($layout, ['day', 'calendar'], true)) {
            throw new InvalidArgumentException('Choose the checklist or calendar layout.');
        }
        $manager = self::canManage($actor);
        if ($view !== 'mine' && !$manager) {
            throw new RuntimeException('Manage Daily Tasks access is required.', 403);
        }
        $today = $this->today();
        $date = $date === null ? $today : $this->date($date);
        $data = [
            'view' => $view, 'layout' => $view === 'recurring' ? 'day' : $layout, 'date' => $date, 'today' => $today,
            'timezone' => $this->timezone->getName(), 'can_manage' => $manager,
        ];
        if ($view === 'recurring') {
            $rows = $this->query(
                'SELECT r.*, t.name AS shift_name
                 FROM hub_daily_task_rules r LEFT JOIN rota_shift_types t ON t.id = r.shift_type_id
                 WHERE r.cancelled_at IS NULL AND (r.ends_on IS NULL OR r.ends_on >= ?)
                 ORDER BY r.starts_on, r.id', [$today]
            )->fetchAll();
            $byId = array_column($rows, null, 'id');
            $replaced = array_fill_keys(array_filter(array_column($rows, 'previous_rule_id')), true);
            $rules = [];
            $savedTypes = [];
            foreach ($rows as $rule) {
                if (isset($replaced[$rule['id']])) {
                    continue;
                }
                $previous = $byId[$rule['previous_rule_id'] ?? 0] ?? null;
                $rule['pending_update'] = $rule['starts_on'] > $today
                    && $previous !== null && $previous['starts_on'] <= $today;
                $rule['schedule'] = $this->schedule($rule);
                $rule['link_new_tab'] = (bool) $rule['link_new_tab'];
                $rule['instructions_format'] = $this->instructionsFormat($rule);
                foreach ($rule['schedule']['shift_type_ids'] ?? [] as $type) {
                    $savedTypes[$type] = true;
                }
                unset($rule['schedule_json'], $rule['previous_ends_on'], $rule['instructions_format_json']);
                $rules[] = $rule;
            }
            return $data + [
                'shift_types' => $this->recurringShiftTypes($savedTypes),
                'people' => $this->recurringPeople($rules, $today),
                'rules' => $rules,
                'block_review' => $this->blocksNeedingReassignment($today, $date),
            ];
        }

        $userId = (int) $actor['id'];
        $team = $view === 'team';
        $assignee = $team ? null : $userId;
        if ($layout === 'calendar') {
            $month = new DateTimeImmutable($date, $this->timezone);
            [, $tasks, $working] = $this->scheduledTasks($month->format('Y-m-01'), $month->format('Y-m-t'), $assignee);
            return $data + ['days' => $this->calendarDays($tasks, $working)];
        }

        $discrepancies = $this->discrepanciesForDate($date, $assignee);
        [$shifts, $tasks, $working] = $this->scheduledTasks($date, $date, $assignee, $discrepancies);
        foreach ($tasks as &$task) {
            $onRota = $this->onRota($task, $working);
            $task['key'] = $this->taskKey($task);
            $task['status'] = $this->taskStatus($task, $onRota);
            $task['link_new_tab'] = (bool) $task['link_new_tab'];
            $task['instructions_format'] = $this->instructionsFormat($task);
            unset($task['instructions_format_json']);
            $recordedBy = $task['completed_by_user_id'] ?? $task['skipped_by_user_id'];
            $canReopen = $task['assignee_user_id'] !== null || $task['status'] === 'pending' || (int) $recordedBy === $userId;
            $canUpdate = !$team && $date <= $today && $onRota && $canReopen && self::canWrite($actor);
            $task['can_check'] = $canUpdate && in_array($task['status'], ['pending', 'completed'], true);
            $task['can_skip'] = $canUpdate && in_array($task['status'], ['pending', 'skipped'], true);
            $editable = $team && $task['rule_id'] === null && in_array($task['status'], ['pending', 'rota_changed'], true);
            $task['can_edit'] = $editable && $date >= $today;
            $task['can_cancel'] = $editable;
            $flag = $discrepancies[$task['id'] ?? 0] ?? null;
            $task['discrepancy'] = $flag === null ? null : [
                'current' => (int) $flag['outcome_version'] === (int) $task['version'],
                'outcome' => $flag['outcome'], 'outcome_at' => $flag['outcome_at'],
                'flagged_at' => $flag['flagged_at'], 'flagged_by_name' => $flag['flagged_by_name'], 'note' => $flag['note'],
            ];
            $task['can_flag_discrepancy'] = $team && in_array($task['status'], ['completed', 'skipped'], true)
                && !($task['discrepancy']['current'] ?? false);
        }
        unset($task);
        return $data + ['shifts' => $shifts, 'tasks' => $tasks];
    }

    private function recurringShiftTypes(array $saved = []): array
    {
        $options = [];
        $rows = $this->query(
            "SELECT id, code, name, rota_effect, (active = 1 AND rota_effect IN ('day', 'night')) AS assignable
             FROM rota_shift_types ORDER BY sort_order, name"
        )->fetchAll();
        foreach ($rows as $type) {
            $type['assignable'] = (bool) $type['assignable'];
            if ($type['assignable'] || isset($saved[$type['id']])) {
                $options[] = $type;
            }
        }
        return $options;
    }

    private function recurringPeople(array $rules, string $date): array
    {
        $people = $this->rota->linkedAccountsFrom($date);
        $selected = [];
        foreach ($rules as $rule) {
            foreach ($rule['schedule']['assignee_user_ids'] ?? [] as $id) {
                $selected[$id] = true;
            }
        }
        $unavailable = array_diff(array_keys($selected), array_column($people, 'id'));
        if ($unavailable) {
            $placeholders = implode(', ', array_fill(0, count($unavailable), '?'));
            $names = $this->query("SELECT id, display_name FROM users WHERE id IN ($placeholders)", array_values($unavailable))
                ->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($unavailable as $id) {
                $people[] = ['id' => $id, 'display_name' => $names[$id] ?? 'Account #' . $id, 'available' => false];
            }
        }
        return $people;
    }

    private function discrepanciesForDate(string $date, ?int $recipient): array
    {
        $scope = $recipient === null ? '' : ' AND d.recipient_user_id = ?';
        $rows = $this->query(
            'SELECT d.task_id, d.outcome_version, d.outcome, d.outcome_at, d.flagged_by_name, d.flagged_at, d.note
             FROM hub_daily_tasks t JOIN hub_daily_task_discrepancies d ON d.task_id = t.id
             WHERE t.shift_date = ?' . $scope . ' ORDER BY d.outcome_version',
            $recipient === null ? [$date] : [$date, $recipient]
        )->fetchAll();
        return array_column($rows, null, 'task_id');
    }

    private function scheduledTasks(string $start, string $end, ?int $assignee, array $discrepancies = []): array
    {
        $shifts = $this->rota->workingShiftsBetween($start, $end, $assignee);
        $working = [];
        foreach ($shifts as $shift) {
            $date = $shift['shift_date'];
            $working[$date]['staff'][$shift['staff_id']] = $shift;
            $working[$date]['types'][$shift['shift_type_id']][$shift['work_shift_type'] ?? ''] = true;
            if (empty($shift['pending_confirmation'])) {
                $working[$date]['confirmed_types'][$shift['shift_type_id']][$shift['work_shift_type'] ?? ''] = true;
            }
        }
        $scope = $assignee === null ? '' : ' AND (task.assignee_user_id = ? OR task.assignee_user_id IS NULL) AND task.cancelled_at IS NULL';
        $rows = $this->query(
            'SELECT task.*, st.color AS shift_color, st.text_color AS shift_text_color
             FROM hub_daily_tasks task
             LEFT JOIN rota_shift_types st ON st.id = task.shift_type_id
             WHERE task.shift_date BETWEEN ? AND ?' . $scope . ' ORDER BY task.shift_date, task.id',
            $assignee === null ? [$start, $end] : [$start, $end, $assignee]
        )->fetchAll();
        $tasks = [];
        $recorded = [];
        foreach ($rows as $task) {
            if ($assignee !== null && $task['assignee_user_id'] === null
                && !(isset($task['block_key']) && (int) ($task['completed_by_user_id'] ?? $task['skipped_by_user_id']) === $assignee)
                && !isset($discrepancies[$task['id']]) && !$this->onRota($task, $working)) {
                continue;
            }
            $tasks[] = $task;
            if ($task['rule_id'] !== null) {
                $recorded[$task['shift_date']][$this->taskKey($task)] = true;
            }
        }
        if (!$shifts) {
            return [$shifts, $tasks, $working];
        }
        $rules = $this->query(
            'SELECT * FROM hub_daily_task_rules
             WHERE cancelled_at IS NULL AND starts_on <= ? AND (ends_on IS NULL OR ends_on >= ?)
             ORDER BY id', [$end, $start]
        )->fetchAll();
        $byType = [];
        $blockRules = [];
        foreach ($rules as $rule) {
            $rule['schedule'] = $this->schedule($rule);
            if ($rule['schedule']['frequency'] === 'shift_block') {
                $blockRules[] = $rule;
                continue;
            }
            foreach ($rule['schedule']['shift_type_ids'] ?? ['all'] as $type) {
                $byType[$type][] = $rule;
            }
        }
        foreach ($shifts as $shift) {
            $date = $shift['shift_date'];
            $shiftDay = new DateTimeImmutable($date, $this->timezone);
            foreach (array_merge($byType[$shift['shift_type_id']] ?? [], $byType['all'] ?? []) as $rule) {
                if (!$this->ruleMatchesShift($rule, $shift, $shiftDay)) {
                    continue;
                }
                $task = $this->occurrence($rule, $shift);
                $key = $this->taskKey($task);
                if (!isset($recorded[$date][$key])) {
                    $recorded[$date][$key] = true;
                    $tasks[] = $task;
                }
            }
        }
        if ($blockRules) {
            $last = (new DateTimeImmutable($end, $this->timezone))
                ->modify('+' . (PortalSettingsRepository::MAX_SHIFT_BLOCK_LENGTH - 1) . ' days')->format('Y-m-d');
            $blocks = $this->blockOccurrences($blockRules, $start, $last, $assignee);
            foreach ($blocks['tasks'] as $task) {
                if ($task['shift_date'] >= $start && $task['shift_date'] <= $end && $this->onRota($task, $working)) {
                    $tasks[] = $task;
                }
            }
        }
        return [$shifts, $tasks, $working];
    }

    private function onRota(array $task, array $working): bool
    {
        $day = $working[$task['shift_date']] ?? [];
        if ($task['assignee_user_id'] !== null) {
            $shift = $day['staff'][$task['staff_id']] ?? null;
            return $this->sameShift($task, $shift)
                && (!isset($task['block_key']) || empty($shift['pending_confirmation']));
        }
        $types = $day[isset($task['block_key']) ? 'confirmed_types' : 'types'][$task['shift_type_id']] ?? [];
        $scope = $task['work_shift_type'];
        return $scope === null ? $types !== [] : isset($types[$scope]);
    }

    private function blocksNeedingReassignment(string $today, string $date): array
    {
        $through = (new DateTimeImmutable(max($today, $date), $this->timezone))->modify('+1 month')->format('Y-m-d');
        $rules = $this->query(
            'SELECT * FROM hub_daily_task_rules WHERE cancelled_at IS NULL AND starts_on <= ? AND schedule_json LIKE ?
             ORDER BY starts_on, id', [$through, '%"frequency":"shift_block"%']
        )->fetchAll();
        if (!$rules) {
            return [];
        }
        foreach ($rules as &$rule) {
            $rule['schedule'] = $this->schedule($rule);
        }
        unset($rule);
        return $this->blockOccurrences($rules, $rules[0]['starts_on'], $through, review: true)['review'];
    }

    /**
     * A block belongs to the Rota plan. Its task may land on another working
     * date, but any recorded outcome remains attached to the original block.
     */
    private function blockOccurrences(array $rules, string $start, string $end, ?int $assignee = null, bool $review = false): array
    {
        $from = new DateTimeImmutable($start, $this->timezone);
        $through = new DateTimeImmutable($end, $this->timezone);
        $padding = PortalSettingsRepository::MAX_SHIFT_BLOCK_LENGTH - 1;
        $recorded = $this->query(
            'SELECT * FROM hub_daily_tasks WHERE block_ends_on BETWEEN ? AND ?',
            [$from->modify("-$padding days")->format('Y-m-d'), $through->modify("+$padding days")->format('Y-m-d')]
        )->fetchAll();
        $recorded = array_column($recorded, null, 'block_key');
        $plans = [];
        foreach ($rules as $rule) {
            $lengths = $rule['schedule']['block_lengths'];
            $planKey = implode(':', $lengths);
            $plans[$planKey]['lengths'] = $lengths;
            $plans[$planKey]['rules'][] = $rule;
        }
        $maximum = max(array_map(static fn (array $plan): int => max($plan['lengths']), $plans));
        $working = [];
        foreach ($this->rota->workingShiftsBetween($from->modify('-' . ($maximum - 1) . ' days')->format('Y-m-d'), $end) as $shift) {
            if (empty($shift['pending_confirmation'])) {
                $working[$shift['shift_date']][] = $shift;
            }
        }
        $now = new DateTimeImmutable('now', $this->timezone);
        $hours = $this->settings->rotaWorkingHoursDefaults();
        $tasks = [];
        $needsReview = [];
        $seen = [];
        foreach ($plans as $plan) {
            $blocks = (new RotaShiftBlocks($this->rota, $plan['lengths']))->endingBetween($from, $through);
            foreach ($blocks as $block) {
                $last = $block['last_shift'];
                foreach ($plan['rules'] as $rule) {
                    $schedule = $rule['schedule'];
                    if (!$this->ruleCoversDate($rule, $block['ends_on']) || !$this->ruleTargetsShift($rule, $last)
                        || ($assignee !== null && !$schedule['shared'] && $last['assignee_user_id'] !== $assignee)) {
                        continue;
                    }
                    $identity = $schedule['shared']
                        ? ['shared', $block['ends_on'], $last['shift_type_id'], $schedule['day_shift_types'][$last['shift_type_id']] ?? '']
                        : [$last['staff_id'], $last['assignee_user_id'], $block['starts_on']];
                    $key = hash('sha256', implode(':', [$schedule['block_series'], ...$identity]));
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $metadata = ['block_key' => $key, 'block_starts_on' => $block['starts_on'], 'block_ends_on' => $block['ends_on']];
                    if (isset($recorded[$key])) {
                        continue;
                    }
                    [$target, $reason] = $this->blockTarget($rule, $block, $working, $now, $hours);
                    if ($target !== null) {
                        $task = $this->occurrence($rule, $target) + $metadata;
                        if (!$schedule['shared']) {
                            $task['work_shift_type'] = $target['work_shift_type'];
                        }
                        $tasks[] = $task;
                    } elseif ($review) {
                        $needsReview[] = $this->occurrence($rule, $last) + $metadata + ['review_reason' => $reason];
                    }
                }
            }
        }
        if ($review) {
            foreach ($recorded as $task) {
                if ($task['block_ends_on'] >= $start && $task['block_ends_on'] <= $end
                    && $this->taskStatus($task, true) === 'pending' && !$this->assignedBlockOnRota($task)) {
                    $needsReview[] = $task + ['review_reason' => 'The assigned shift changed on the Rota.'];
                }
            }
            usort($needsReview, static fn (array $a, array $b): int => $a['block_ends_on'] <=> $b['block_ends_on'] ?: $a['title'] <=> $b['title']);
        }
        return ['tasks' => $tasks, 'review' => $needsReview];
    }

    private function blockTarget(array $rule, array $block, array $working, DateTimeImmutable $now, array $hours): array
    {
        $last = $block['last_shift'];
        $end = $block['ends_on'];
        if ($rule['schedule']['shared']) {
            foreach ($working[$end] ?? [] as $shift) {
                if ($shift['shift_type_id'] === $last['shift_type_id'] && $this->ruleTargetsShift($rule, $shift)) {
                    return [$shift, null];
                }
            }
            return [null, 'There is no eligible cover on the last shift.'];
        }

        $first = max($rule['starts_on'], $block['starts_on']);
        for ($day = new DateTimeImmutable($end, $this->timezone); $day->format('Y-m-d') >= $first; $day = $day->modify('-1 day')) {
            $date = $day->format('Y-m-d');
            foreach ($working[$date] ?? [] as $shift) {
                if ($shift['assignee_user_id'] !== $last['assignee_user_id']
                    || RotaShiftBlocks::kind($shift) !== RotaShiftBlocks::kind($last)
                    || !$this->ruleTargetsShift($rule, $shift)) {
                    continue;
                }
                if ($date === $end || $this->blockShiftEnds($day, $shift, $hours) > $now) {
                    return [$shift, null];
                }
            }
        }
        return [null, 'There is no remaining eligible shift in this block.'];
    }

    private function blockShiftEnds(DateTimeImmutable $day, array $shift, array $hours): DateTimeImmutable
    {
        $preset = RotaShiftBlocks::kind($shift) === 'office' && (int) $day->format('N') <= 5
            ? $hours['office_weekday'] : $hours[$shift['rota_effect']];
        $start = substr($shift['work_start_time'] ?? $preset['start'], 0, 5);
        $end = substr($shift['work_end_time'] ?? $preset['end'], 0, 5);
        if ($end < $start) {
            $day = $day->modify('+1 day');
        }
        return $day->setTime((int) substr($end, 0, 2), (int) substr($end, 3, 2));
    }

    private function assignedBlockOnRota(array $task): bool
    {
        foreach ($this->rota->workingShiftsOn($task['shift_date'], null, isset($task['staff_id']) ? (int) $task['staff_id'] : null) as $shift) {
            if (empty($shift['pending_confirmation']) && (int) $task['shift_type_id'] === $shift['shift_type_id']
                && self::matchesWorkShiftType($task['work_shift_type'], $shift)
                && ($task['assignee_user_id'] === null || $this->sameShift($task, $shift))) {
                return true;
            }
        }
        return false;
    }

    private function calendarDays(array $tasks, array $working): array
    {
        $days = [];
        $previews = [];
        foreach ($tasks as $task) {
            $date = $task['shift_date'];
            $status = $this->taskStatus($task, $this->onRota($task, $working));
            if ($status === 'cancelled') {
                continue;
            }
            $days[$date] ??= ['total' => 0, 'completed' => 0, 'skipped' => 0, 'rota_changed' => 0];
            $days[$date]['total']++;
            $days[$date]['completed'] += (int) ($status === 'completed');
            $days[$date]['skipped'] += (int) ($status === 'skipped');
            $days[$date]['rota_changed'] += (int) ($status === 'rota_changed');
            $title = $task['title'];
            if (isset($previews[$date][$title]) || count($previews[$date] ?? []) < 2) {
                $previews[$date][$title] ??= ['assignees' => [], 'all_skipped' => true];
                $previews[$date][$title]['all_skipped'] = $previews[$date][$title]['all_skipped'] && $status === 'skipped';
                if ($task['assignee_user_id'] !== null) {
                    $previews[$date][$title]['assignees'][(int) $task['assignee_user_id']] = true;
                }
            }
        }
        foreach ($previews as $date => $byTitle) {
            $days[$date]['titles'] = array_map('strval', array_keys($byTitle));
            $days[$date]['title_assignee_counts'] = (object) array_map(static fn (array $preview): int => count($preview['assignees']), $byTitle);
            $days[$date]['skipped_titles'] = array_map('strval', array_keys(array_filter($byTitle, static fn (array $preview): bool => $preview['all_skipped'])));
        }
        return $days;
    }

    private function taskStatus(array $task, bool $onRota): string
    {
        return match (true) {
            $task['cancelled_at'] !== null => 'cancelled',
            $task['completed_at'] !== null => 'completed',
            $task['skipped_at'] !== null => 'skipped',
            !$onRota => 'rota_changed',
            default => 'pending',
        };
    }

    public function saveTask(?int $id, array $input, array $actor): void
    {
        $this->requireManage($actor);
        [$title, $instructions] = $this->details($input);
        $date = $this->date($input['shift_date'] ?? null);
        $this->requireAssignableDate($date);
        $this->transaction(function () use ($id, $input, $actor, $title, $instructions, $date): void {
            $task = $id === null ? null : $this->manualTask($id);
            if ($task !== null) {
                $this->checkVersion($task, $input);
                if ($task['shift_date'] < $this->today()) {
                    throw new RuntimeException('This task is on a past Rota date.', 409);
                }
            }
            $type = $this->number($input['shift_type_id'] ?? null);
            $scope = array_key_exists('work_shift_type', $input)
                ? $this->workShiftType($input['work_shift_type'])
                : ($task !== null && (int) $task['shift_type_id'] === $type ? $task['work_shift_type'] : null);
            if ($task !== null && $task['assignee_user_id'] === null) {
                $shift = $this->sharedShift($this->lockedShiftOfType($date, $type, $scope));
            } else {
                $target = $this->assignmentTarget($input) + ['work_shift_type' => $scope];
                $shift = $this->lockedShift($date, $target['staff_id']);
                if (!$this->sameShift($target, $shift)) {
                    throw new RuntimeException('The selected shift changed. Refresh and choose it again.', 409);
                }
            }
            $shift['work_shift_type'] = $scope;
            $this->writeManualTask($id, $shift, $title, $instructions, $this->instructionsFormatJson($input, $task),
                $this->linkDetails($input, $task), (int) $actor['id']);
        });
    }

    public function assignTasks(array $input, array $actor): void
    {
        $this->requireManage($actor);
        [$title, $instructions] = $this->details($input);
        $link = $this->linkDetails($input);
        $instructionsFormat = $this->instructionsFormatJson($input);
        $date = $this->date($input['shift_date'] ?? null);
        $types = $this->selectedShiftTypes(array_key_exists('shift_type_ids', $input)
            ? $input['shift_type_ids'] : (isset($input['shift_type_id']) ? [$input['shift_type_id']] : null));
        $dayShiftTypes = $this->selectedDayShiftTypes($input['day_shift_types'] ?? [], $types);
        $all = $input['assign_to_all'] ?? null;
        $requestKey = $input['request_key'] ?? null;
        if (!is_bool($all) || !is_string($requestKey) || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $requestKey)) {
            throw new InvalidArgumentException('Reopen Assign Task and choose who should receive it.');
        }
        $shifts = $input['shifts'] ?? null;
        if (!is_array($shifts) || !array_is_list($shifts) || ($all && !$shifts)) {
            throw new InvalidArgumentException('Choose valid assignments for the working shifts.');
        }
        $targets = [];
        $people = [];
        foreach ($shifts as $shift) {
            if (!is_array($shift)) {
                throw new InvalidArgumentException('Choose valid working shifts.');
            }
            $target = $this->assignmentTarget($shift);
            if (isset($targets[$target['staff_id']]) || isset($people[$target['assignee_user_id']])) {
                throw new InvalidArgumentException('Choose one working shift per person.');
            }
            $targets[$target['staff_id']] = $target;
            $people[$target['assignee_user_id']] = true;
        }
        ksort($targets, SORT_NUMERIC);
        $actorId = (int) $actor['id'];
        // Keep no-link receipts (including those for a single shift type) compatible with the original form.
        $typeScope = count($types ?? []) === 1 ? $types[0] : $types;
        $payload = [$date, $title, $instructions, $typeScope, $all, $targets];
        if ($link[0] !== null) {
            $payload[] = $link;
        }
        if ($instructionsFormat !== null) {
            $payload[] = ['instructions_format' => $instructionsFormat];
        }
        if ($dayShiftTypes) {
            $payload[] = ['day_shift_types' => $dayShiftTypes];
        }
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        try {
            $this->transaction(function () use ($actorId, $requestKey, $hash, $date, $types, $dayShiftTypes, $all, $targets, $people, $title, $instructions, $instructionsFormat, $link): void {
                $this->query(
                    'INSERT INTO hub_daily_task_assignment_requests (created_by_user_id, request_key, payload_hash) VALUES (?, ?, ?)',
                    [$actorId, $requestKey, $hash]
                );
                $this->requireAssignableDate($date);
                $working = $this->rota->workingShiftsOn($date, null, null, true);
                if ($types !== null) {
                    $working = array_filter($working, static function (array $shift) use ($types, $dayShiftTypes): bool {
                        $type = $shift['shift_type_id'];
                        return in_array($type, $types, true) && self::matchesWorkShiftType($dayShiftTypes[$type] ?? null, $shift);
                    });
                }
                if (!$targets) {
                    $byType = array_column($working, null, 'shift_type_id');
                    if (!$byType || ($types !== null && array_diff($types, array_keys($byType)))) {
                        throw new RuntimeException('The Rota changed. Review the working shifts and save again.', 409);
                    }
                    foreach ($byType as $shift) {
                        $shift['work_shift_type'] = $dayShiftTypes[$shift['shift_type_id']] ?? null;
                        $this->writeManualTask(null, $this->sharedShift($shift), $title, $instructions, $instructionsFormat, $link, $actorId);
                    }
                    return;
                }
                if ($all && array_diff(array_column($working, 'assignee_user_id'), array_keys($people))) {
                    throw new RuntimeException('The Rota changed. Review the matching people and save again.', 409);
                }
                $byStaff = array_column($working, null, 'staff_id');
                foreach ($targets as $staffId => $target) {
                    $shift = $byStaff[$staffId] ?? null;
                    if (!$this->sameShift($target, $shift)) {
                        throw new RuntimeException('The Rota changed. Review the matching people and save again.', 409);
                    }
                    $shift['work_shift_type'] = $dayShiftTypes[$shift['shift_type_id']] ?? null;
                    $this->writeManualTask(null, $shift, $title, $instructions, $instructionsFormat, $link, $actorId);
                }
            });
        } catch (PDOException $error) {
            if ((string) $error->getCode() !== '23000') {
                throw $error;
            }
            $saved = $this->query(
                'SELECT payload_hash FROM hub_daily_task_assignment_requests WHERE created_by_user_id = ? AND request_key = ?',
                [$actorId, $requestKey]
            )->fetchColumn();
            if (!is_string($saved)) {
                throw $error;
            }
            if (!hash_equals($saved, $hash)) {
                throw new RuntimeException('This assignment was already saved. Reopen Assign Task to make another.', 409);
            }
        }
    }

    private function assignmentTarget(array $input): array
    {
        return [
            'staff_id' => $this->number($input['staff_id'] ?? null),
            'assignee_user_id' => $this->number($input['assignee_user_id'] ?? null),
            'shift_type_id' => $this->number($input['shift_type_id'] ?? null),
        ];
    }

    private function requireAssignableDate(string $date): void
    {
        if ($date < $this->today()) {
            throw new InvalidArgumentException('Choose today or a future Rota date.');
        }
    }

    private function writeManualTask(?int $id, array $shift, string $title, string $instructions, ?string $instructionsFormat, array $link, int $actorId): void
    {
        $values = [$shift['staff_id'], $shift['shift_date'], $shift['shift_type_id'], $shift['work_shift_type'], $shift['shift_code'], $shift['shift_name'],
            $shift['assignee_user_id'], $shift['assignee_name'], $title, $instructions, $instructionsFormat, ...$link];
        if ($id === null) {
            $this->query(
                'INSERT INTO hub_daily_tasks (staff_id, shift_date, shift_type_id, work_shift_type, shift_code, shift_name,
                    assignee_user_id, assignee_name, title, instructions, instructions_format_json, link_url, link_new_tab, created_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [...$values, $actorId]
            );
            return;
        }
        $this->query(
            'UPDATE hub_daily_tasks SET staff_id = ?, shift_date = ?, shift_type_id = ?, work_shift_type = ?, shift_code = ?, shift_name = ?,
                assignee_user_id = ?, assignee_name = ?, title = ?, instructions = ?, instructions_format_json = ?, link_url = ?, link_new_tab = ?,
                version = version + 1 WHERE id = ?',
            [...$values, $id]
        );
    }

    public function cancelTask(int $id, array $input, array $actor): void
    {
        $this->requireManage($actor);
        $this->transaction(function () use ($id, $input): bool {
            $task = $this->manualTask($id, true);
            if ($task['cancelled_at'] !== null) {
                return false;
            }
            $this->checkVersion($task, $input);
            $this->query(
                'UPDATE hub_daily_tasks SET cancelled_at = ?, version = version + 1 WHERE id = ?',
                [gmdate('Y-m-d H:i:s'), $id]
            );
            return true;
        });
    }

    public function complete(array $input, array $actor): void
    {
        $this->setOutcome($input, $actor, 'completed');
    }

    public function skip(array $input, array $actor): void
    {
        $this->setOutcome($input, $actor, 'skipped');
    }

    public function flagDiscrepancy(int $id, array $input, array $actor): void
    {
        $this->requireManage($actor);
        $note = $input['note'] ?? '';
        if (!is_string($note) || mb_strlen(trim($note)) > 500) {
            throw new InvalidArgumentException('Enter a discrepancy note up to 500 characters.');
        }
        $note = trim($note);
        $actorId = (int) $actor['id'];
        $actorName = trim((string) ($actor['display_name'] ?? '')) ?: ($actor['username'] ?? 'Daily Tasks Manager');
        $this->transaction(function () use ($id, $input, $actorId, $actorName, $note): bool {
            $task = $this->query('SELECT * FROM hub_daily_tasks WHERE id = ?' . $this->lockSuffix, [$id])->fetch();
            if (!$task) {
                throw new RuntimeException('That task is unavailable.', 404);
            }
            $this->checkVersion($task, $input);
            $outcome = $this->taskStatus($task, true);
            if (!in_array($outcome, ['completed', 'skipped'], true)) {
                throw new RuntimeException('Choose a completed or skipped task to flag.', 409);
            }
            $version = (int) $task['version'];
            // Lock the task before checking for an existing flag, so a retry
            // or another manager cannot issue a second alert for this outcome.
            $existing = $this->query(
                'SELECT flagged_by_user_id, note FROM hub_daily_task_discrepancies WHERE task_id = ? AND outcome_version = ?',
                [$id, $version]
            )->fetch();
            if ($existing) {
                if ((int) $existing['flagged_by_user_id'] === $actorId && $existing['note'] === $note) {
                    return false;
                }
                throw new RuntimeException('A discrepancy has already been flagged for this outcome.', 409);
            }
            $recipient = (int) ($task[$outcome . '_by_user_id'] ?? $task['assignee_user_id']);
            $this->query(
                'INSERT INTO hub_daily_task_discrepancies
                 (task_id, outcome_version, outcome, outcome_at, recipient_user_id, flagged_by_user_id, flagged_by_name, flagged_at, note)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $version, $outcome, $task[$outcome . '_at'], $recipient ?: null, $actorId, $actorName, gmdate('Y-m-d H:i:s'), $note]
            );
            if ($recipient > 0 && $this->query('SELECT id FROM users WHERE id = ?', [$recipient])->fetchColumn() !== false) {
                $link = '/resources/daily-tasks?view=mine&date=' . $task['shift_date'] . '#daily-task-' . $id;
                $mark = $outcome === 'completed' ? 'complete' : 'skipped';
                $message = $actorName . ' flagged a discrepancy with “' . $task['title'] . '” after it was marked ' . $mark . '.';
                (new NotificationRepository($this->db, new LiveUpdateRepository($this->db)))->create(
                    $recipient, 'daily_task_discrepancy', 'Daily Task Discrepancy', $message . ($note === '' ? '' : "\n" . $note), $link, $actorId
                );
            }
            return true;
        });
    }

    private function setOutcome(array $input, array $actor, string $outcome): void
    {
        if (!self::canWrite($actor)) {
            throw new RuntimeException('This account cannot update task status.', 403);
        }
        if (!is_bool($input[$outcome] ?? null)) {
            throw new InvalidArgumentException($outcome === 'completed' ? 'Choose whether the task is complete.' : 'Choose whether to skip the task.');
        }
        $mark = $input[$outcome];
        $userId = (int) $actor['id'];
        $version = $this->number($input['version'] ?? null, 0);
        $this->transaction(function () use ($input, $userId, $outcome, $mark, $version): bool {
            if (isset($input['id'])) {
                $task = $this->query(
                    'SELECT * FROM hub_daily_tasks WHERE id = ? AND (assignee_user_id = ? OR assignee_user_id IS NULL)' . $this->lockSuffix,
                    [$this->number($input['id']), $userId]
                )->fetch();
                if (!$task) {
                    throw new RuntimeException('That task is unavailable.', 404);
                }
                $this->checkOutcomeDate($task['shift_date']);
                return $this->recordOutcome($task, $outcome, $mark, $version, $this->lockedOutcomeShift($task, $userId));
            }

            $ruleId = $this->number($input['rule_id'] ?? null);
            $date = $this->date($input['shift_date'] ?? null);
            $this->checkOutcomeDate($date);
            // Lock the rule before materialising an occurrence so two requests
            // for the same shift always converge on one task record.
            $rule = $this->rule($ruleId);
            $rule['schedule'] = $this->schedule($rule);
            if ($rule['schedule']['frequency'] === 'shift_block') {
                return $this->setBlockOutcome($rule, $date, $input, $userId, $outcome, $mark, $version);
            }
            $shared = $rule['schedule']['shared'];
            if ($shared) {
                $type = $this->number($input['shift_type_id'] ?? null);
                $task = $this->query(
                    'SELECT * FROM hub_daily_tasks WHERE rule_id = ? AND shift_date = ? AND shared_shift_type_id = ?' . $this->lockSuffix,
                    [$ruleId, $date, $type]
                )->fetch();
                $shift = $this->lockedShiftOfType($date, $type, $rule['schedule']['day_shift_types'][$type] ?? null, $userId);
            } else {
                $staffId = $this->number($input['staff_id'] ?? null);
                $task = $this->query(
                    'SELECT * FROM hub_daily_tasks WHERE rule_id = ? AND staff_id = ? AND shift_date = ?
                     AND assignee_user_id = ?' . $this->lockSuffix, [$ruleId, $staffId, $date, $userId]
                )->fetch();
                $shift = $this->lockedShift($date, $staffId);
            }
            if ($shift['assignee_user_id'] !== $userId
                || !$this->ruleMatchesShift($rule, $shift, new DateTimeImmutable($date, $this->timezone))) {
                throw new RuntimeException('That recurring task is unavailable for your shift.', 409);
            }
            if ($task) {
                return $this->recordOutcome($task, $outcome, $mark, $version, $shift);
            }
            if ($version !== 0) {
                throw new RuntimeException('This task changed. Refresh and try again.', 409);
            }
            if (!$mark) {
                return false;
            }
            $this->storeOccurrence($this->occurrence($rule, $shift), (int) $rule['created_by_user_id'], $this->outcomeValues($outcome, $shift));
            return true;
        });
    }

    private function setBlockOutcome(array $rule, string $date, array $input, int $userId, string $outcome, bool $mark, int $version): bool
    {
        [$key, $end] = $this->blockReference($input);
        $task = $this->query('SELECT * FROM hub_daily_tasks WHERE block_key = ?' . $this->lockSuffix, [$key])->fetch();
        if ($task) {
            if ($task['shift_date'] !== $date || (int) $task['rule_id'] !== (int) $rule['id']) {
                throw new RuntimeException('The block task moved. Refresh and open the new checklist date.', 409);
            }
            return $this->recordOutcome($task, $outcome, $mark, $version, $this->lockedOutcomeShift($task, $userId));
        }

        if ($version !== 0 || !$this->ruleCoversDate($rule, $end)) {
            throw new RuntimeException('The block task changed. Refresh and try again.', 409);
        }
        $candidates = $this->blockOccurrences([$rule], $end, $end, $userId)['tasks'];
        foreach ($candidates as $candidate) {
            if ($candidate['block_key'] === $key && $candidate['shift_date'] === $date) {
                $shift = $this->lockedOutcomeShift($candidate, $userId);
                if ($mark) {
                    $this->storeOccurrence($candidate, (int) $rule['created_by_user_id'], $this->outcomeValues($outcome, $shift));
                }
                return $mark;
            }
        }
        throw new RuntimeException('The Rota changed. Refresh to see when this block task is due.', 409);
    }

    public function reassignBlockTask(array $input, array $actor): void
    {
        $this->requireManage($actor);
        [$key, $end] = $this->blockReference($input);
        $ruleId = $this->number($input['rule_id'] ?? null);
        $targetDate = $this->date($input['shift_date'] ?? null);
        $staffId = $this->number($input['staff_id'] ?? null);
        $assignee = $this->number($input['assignee_user_id'] ?? null);
        $type = $this->number($input['shift_type_id'] ?? null);
        $scope = $this->workShiftType($input['work_shift_type'] ?? null);
        $version = $this->number($input['version'] ?? null, 0);
        $this->requireAssignableDate($targetDate);
        $this->transaction(function () use ($actor, $key, $end, $ruleId, $targetDate, $staffId, $assignee, $type, $scope, $version): bool {
            $rule = $this->rule($ruleId);
            $rule['schedule'] = $this->schedule($rule);
            if ($rule['schedule']['frequency'] !== 'shift_block') {
                throw new RuntimeException('That shift-block task is unavailable.', 404);
            }
            $existing = $this->query('SELECT * FROM hub_daily_tasks WHERE block_key = ?' . $this->lockSuffix, [$key])->fetch();
            if ($existing) {
                if ((int) $existing['rule_id'] !== $ruleId || $existing['block_ends_on'] !== $end || (int) $existing['version'] !== $version
                    || $this->taskStatus($existing, true) !== 'pending' || $this->assignedBlockOnRota($existing)) {
                    throw new RuntimeException('This task changed. Refresh the reassignment list.', 409);
                }
                $task = $existing;
            } else {
                $review = $this->blockOccurrences([$rule], $end, $end, review: true)['review'];
                $task = array_column($review, null, 'block_key')[$key] ?? null;
                if ($task === null || $version !== 0) {
                    throw new RuntimeException('This block task no longer needs reassignment.', 409);
                }
            }
            $shift = $this->lockedShift($targetDate, $staffId);
            if (!empty($shift['pending_confirmation']) || $shift['assignee_user_id'] !== $assignee || $shift['shift_type_id'] !== $type
                || $shift['work_shift_type'] !== $scope) {
                throw new RuntimeException('That working shift changed. Refresh and choose it again.', 409);
            }
            $target = $task['assignee_user_id'] === null ? $this->sharedShift($shift) : $shift;
            if ($existing) {
                $this->query(
                    'UPDATE hub_daily_tasks SET staff_id = ?, shift_date = ?, shift_type_id = ?, work_shift_type = ?,
                        shift_code = ?, shift_name = ?, assignee_user_id = ?, assignee_name = ?, version = version + 1 WHERE id = ?',
                    [...$this->occurrenceAssignment($target), $existing['id']]
                );
            } else {
                $this->storeOccurrence(array_replace($task, $target), (int) $actor['id']);
            }
            return true;
        });
    }

    private function blockReference(array $input): array
    {
        $key = $input['block_key'] ?? null;
        if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) {
            throw new InvalidArgumentException('Choose a shift-block task.');
        }
        return [$key, $this->date($input['block_ends_on'] ?? null)];
    }

    private function lockedOutcomeShift(array $task, int $userId): array
    {
        $block = isset($task['block_key']);
        if ($task['assignee_user_id'] === null) {
            return $this->lockedShiftOfType($task['shift_date'], (int) $task['shift_type_id'], $task['work_shift_type'], $userId, $block);
        }
        if ((int) $task['assignee_user_id'] !== $userId) {
            throw new RuntimeException('That task is unavailable.', 404);
        }
        $shift = $this->lockedShift($task['shift_date'], (int) $task['staff_id']);
        if (!$this->sameShift($task, $shift) || ($block && !empty($shift['pending_confirmation']))) {
            throw new RuntimeException('The Rota changed. A manager can reassign this task.', 409);
        }
        return $shift;
    }

    private function occurrenceAssignment(array $task): array
    {
        return [$task['staff_id'], $task['shift_date'], $task['shift_type_id'], $task['work_shift_type'],
            $task['shift_code'], $task['shift_name'], $task['assignee_user_id'], $task['assignee_name']];
    }

    private function storeOccurrence(array $task, int $createdBy, array $outcomes = [null, null, null, null, null, null]): void
    {
        $this->query(
            'INSERT INTO hub_daily_tasks (rule_id, staff_id, shift_date, shift_type_id, work_shift_type, shift_code, shift_name,
                assignee_user_id, assignee_name, title, instructions, instructions_format_json, link_url, link_new_tab, created_by_user_id,
                completed_at, completed_by_user_id, completed_by_name, skipped_at, skipped_by_user_id, skipped_by_name,
                block_key, block_starts_on, block_ends_on)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$task['rule_id'], ...$this->occurrenceAssignment($task), $task['title'], $task['instructions'], $task['instructions_format_json'],
                $task['link_url'], $task['link_new_tab'], $createdBy, ...$outcomes, $task['block_key'] ?? null,
                $task['block_starts_on'] ?? null, $task['block_ends_on'] ?? null]
        );
    }

    public function saveRule(?int $id, array $input, array $actor): void
    {
        $this->requireManage($actor);
        [$title, $instructions] = $this->details($input);
        $start = $this->date($input['starts_on'] ?? null);
        $end = empty($input['ends_on']) ? null : $this->date($input['ends_on']);
        $today = $this->today();
        if ($start < $today || ($end !== null && $end < $start)) {
            throw new InvalidArgumentException('Choose a start from today and an end on or after the start.');
        }
        $types = $this->selectedShiftTypes(array_key_exists('shift_type_ids', $input)
            ? $input['shift_type_ids'] : [$input['shift_type_id'] ?? null]);
        $type = count($types ?? []) === 1 ? $types[0] : null;
        $scheduleInput = array_key_exists('schedule', $input) ? $this->validateSchedule($input['schedule']) : [];
        if (array_key_exists('day_shift_types', $input)) {
            $scheduleInput['day_shift_types'] = $this->selectedDayShiftTypes($input['day_shift_types'], $types);
        }
        $this->transaction(function () use ($id, $input, $actor, $start, $end, $today, $title, $instructions, $type, $types, $scheduleInput): void {
            $rule = $id === null ? null : $this->rule($id);
            if ($rule !== null) {
                $this->checkVersion($rule, $input);
                if ($rule['cancelled_at'] !== null || ($rule['ends_on'] !== null && $rule['ends_on'] < $today)) {
                    throw new RuntimeException('This recurring assignment has ended.', 409);
                }
                $this->requireLatestRule($id);
            }
            $link = $this->linkDetails($input, $rule);
            $instructionsFormat = $this->instructionsFormatJson($input, $rule);
            $previousSchedule = $rule === null ? self::DEFAULT_SCHEDULE : $this->schedule($rule);
            $schedule = array_replace($previousSchedule, $scheduleInput, ['shift_type_ids' => $types]);
            $schedule['day_shift_types'] = array_intersect_key($schedule['day_shift_types'], array_fill_keys($types ?? [], true));
            if ($schedule['frequency'] === 'shift_block') {
                $schedule['block_series'] ??= bin2hex(random_bytes(16));
                $schedule['block_lengths'] ??= $this->settings->rotaShiftBlockLengths();
            }
            if ($schedule['shared'] && $schedule['assignee_user_ids'] !== null) {
                throw new InvalidArgumentException('Choose Anyone on Shift or select individual people.');
            }
            $addedTypes = array_diff($types ?? [], $previousSchedule['shift_type_ids'] ?? []);
            if ($addedTypes && array_diff($addedTypes, array_column($this->recurringShiftTypes(), 'id'))) {
                throw new InvalidArgumentException('Choose working shift types from the Rota.');
            }
            $addedPeople = array_diff($schedule['assignee_user_ids'] ?? [], $previousSchedule['assignee_user_ids'] ?? []);
            if ($addedPeople && array_diff($addedPeople, array_column($this->rota->linkedAccountsFrom($today), 'id'))) {
                throw new InvalidArgumentException('Choose active people linked to the Rota.');
            }
            // Updating an active rule can change its effective date while keeping its original repeat cycle.
            $future = $rule !== null && $rule['starts_on'] > $today;
            $keepCycle = $rule !== null && (!$future || $rule['starts_on'] === $start)
                && $schedule['frequency'] === $previousSchedule['frequency'] && $schedule['interval'] === $previousSchedule['interval'];
            $schedule['anchor_on'] = $keepCycle ? $previousSchedule['anchor_on'] : $start;
            $scheduleJson = json_encode($schedule, JSON_THROW_ON_ERROR);

            if ($rule !== null) {
                if ($future || $schedule === $previousSchedule) {
                    if ($future && $rule['previous_rule_id'] !== null && $start !== $rule['starts_on']) {
                        if ($start <= $today) {
                            throw new InvalidArgumentException('Schedule changes can start tomorrow.');
                        }
                        $this->endBeforeReplacement((int) $rule['previous_rule_id'], $rule['previous_ends_on'], $start);
                    }
                    $this->query(
                        'UPDATE hub_daily_task_rules SET title = ?, instructions = ?, instructions_format_json = ?, link_url = ?, link_new_tab = ?, shift_type_id = ?,
                            starts_on = ?, ends_on = ?, schedule_json = ?, version = version + 1 WHERE id = ?',
                        [$title, $instructions, $instructionsFormat, ...$link, $type, $future ? $start : $rule['starts_on'], $end, $scheduleJson, $id]
                    );
                    return;
                }
                if ($start <= $today) {
                    throw new InvalidArgumentException('Schedule changes can start tomorrow.');
                }
                $this->endBeforeReplacement($id, $rule['ends_on'], $start);
            }
            $this->query(
                'INSERT INTO hub_daily_task_rules (title, instructions, instructions_format_json, link_url, link_new_tab, shift_type_id, starts_on, ends_on, schedule_json,
                    created_by_user_id, previous_rule_id, previous_ends_on)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$title, $instructions, $instructionsFormat, ...$link, $type, $start, $end, $scheduleJson, (int) $actor['id'], $id, $rule['ends_on'] ?? null]
            );
        });
    }

    private function endBeforeReplacement(int $id, ?string $originalEnd, string $replacementStart): void
    {
        $previousDay = (new DateTimeImmutable($replacementStart, $this->timezone))->modify('-1 day')->format('Y-m-d');
        $endsOn = $originalEnd === null ? $previousDay : min($previousDay, $originalEnd);
        $this->query('UPDATE hub_daily_task_rules SET ends_on = ?, version = version + 1 WHERE id = ?', [$endsOn, $id]);
    }

    private function requireLatestRule(int $id): void
    {
        if ($this->query('SELECT id FROM hub_daily_task_rules WHERE previous_rule_id = ? AND cancelled_at IS NULL LIMIT 1', [$id])->fetchColumn()) {
            throw new RuntimeException('This recurring assignment was updated. Refresh and try again.', 409);
        }
    }

    private function selectedShiftTypes(mixed $ids): ?array
    {
        if ($ids === null) {
            return null;
        }
        if (!is_array($ids) || !array_is_list($ids) || !$ids) {
            throw new InvalidArgumentException('Choose at least one Rota shift type or select All Working Shifts.');
        }
        $types = [];
        foreach ($ids as $id) {
            $type = $this->number($id);
            $types[$type] = $type;
        }
        $types = array_values($types);
        sort($types, SORT_NUMERIC);
        return $types;
    }

    private function workShiftType(mixed $scope): ?string
    {
        if ($scope !== null && (!is_string($scope) || !isset(EmployeeShiftRepository::TYPES[$scope]))) {
            throw new InvalidArgumentException('Choose a valid Day shift type from the Rota.');
        }
        return $scope;
    }

    private function selectedDayShiftTypes(mixed $scopes, ?array $types): array
    {
        if (!is_array($scopes)) {
            throw new InvalidArgumentException('Choose valid Day shift types.');
        }
        if (!$scopes) {
            return [];
        }
        $available = array_column($this->recurringShiftTypes(array_fill_keys($types ?? [], true)), 'rota_effect', 'id');
        $selected = [];
        foreach ($scopes as $id => $scope) {
            if (!in_array($id, $types ?? [], true) || ($available[$id] ?? null) !== 'day' || $scope === null) {
                throw new InvalidArgumentException('Choose working Day shift types from the Rota.');
            }
            $selected[$id] = $this->workShiftType($scope);
        }
        ksort($selected, SORT_NUMERIC);
        return $selected;
    }

    private function validateSchedule(mixed $schedule): array
    {
        $frequency = is_array($schedule) ? ($schedule['frequency'] ?? null) : null;
        if (!in_array($frequency, ['daily', 'weekly', 'monthly', 'shift_block'], true)) {
            throw new InvalidArgumentException('Choose a recurring frequency.');
        }
        $interval = $frequency === 'shift_block' ? 1 : ($schedule['interval'] ?? null);
        if (!is_int($interval) || $interval < 1 || $interval > 99) {
            throw new InvalidArgumentException('Choose a repeat interval from 1 to 99.');
        }

        $weekdays = [];
        $monthDay = null;
        if ($frequency === 'monthly') {
            $monthDay = $schedule['month_day'] ?? null;
            if (!is_int($monthDay) || $monthDay < 1 || $monthDay > 31) {
                throw new InvalidArgumentException('Choose a day of the month from 1 to 31.');
            }
        } elseif ($frequency !== 'shift_block') {
            $weekdays = $schedule['weekdays'] ?? null;
            if (!is_array($weekdays) || !array_is_list($weekdays) || !$weekdays || count($weekdays) > 7) {
                throw new InvalidArgumentException('Choose at least one day of the week.');
            }
            foreach ($weekdays as $weekday) {
                if (!in_array($weekday, self::DEFAULT_SCHEDULE['weekdays'], true)) {
                    throw new InvalidArgumentException('Choose valid days of the week.');
                }
            }
            $weekdays = array_values(array_unique($weekdays));
            sort($weekdays);
        }
        $validated = ['frequency' => $frequency, 'interval' => $interval, 'weekdays' => $weekdays, 'month_day' => $monthDay];
        if (array_key_exists('assignee_user_ids', $schedule)) {
            $validated['assignee_user_ids'] = $this->validateAssignees($schedule['assignee_user_ids']);
        }
        if (array_key_exists('shared', $schedule)) {
            if (!is_bool($schedule['shared'])) {
                throw new InvalidArgumentException('Choose a valid task assignment.');
            }
            $validated['shared'] = $schedule['shared'];
        }
        return $validated;
    }

    private function validateAssignees(mixed $ids): ?array
    {
        if ($ids === null) {
            return null;
        }
        if (!is_array($ids) || !array_is_list($ids) || !$ids) {
            throw new InvalidArgumentException('Choose at least one person or select All Matching Staff.');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new InvalidArgumentException('Choose valid people linked to the Rota.');
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function schedule(array $rule): array
    {
        $stored = $rule['schedule_json'] === null ? [] : json_decode($rule['schedule_json'], true, flags: JSON_THROW_ON_ERROR);
        $stored += ['shift_type_ids' => isset($rule['shift_type_id']) ? [(int) $rule['shift_type_id']] : null];
        if (isset($stored['block_lengths'])) {
            $stored['block_lengths'] = PortalSettingsRepository::normaliseRotaShiftBlockLengths($stored['block_lengths']);
        }
        return array_replace(self::DEFAULT_SCHEDULE, $stored) + ['anchor_on' => $rule['starts_on']];
    }

    private function ruleMatchesShift(array $rule, array $shift, DateTimeImmutable $day): bool
    {
        if (!$this->ruleCoversDate($rule, $shift['shift_date']) || !$this->ruleTargetsShift($rule, $shift)) {
            return false;
        }
        $schedule = $rule['schedule'];
        $frequency = $schedule['frequency'];
        $onSelectedDay = $frequency === 'monthly'
            ? (int) $day->format('j') === $schedule['month_day']
            : in_array((int) $day->format('N'), $schedule['weekdays'], true);
        if (!$onSelectedDay || $schedule['interval'] === 1) {
            return $onSelectedDay;
        }

        $anchor = new DateTimeImmutable($schedule['anchor_on'], $this->timezone);
        $elapsed = match ($frequency) {
            'daily' => $anchor->diff($day)->days,
            'weekly' => intdiv($anchor->diff($day)->days + (int) $anchor->format('N') - 1, 7),
            'monthly' => ((int) $day->format('Y') - (int) $anchor->format('Y')) * 12
                + (int) $day->format('n') - (int) $anchor->format('n'),
        };
        return $elapsed % $schedule['interval'] === 0;
    }

    private function ruleCoversDate(array $rule, string $date): bool
    {
        return $rule['cancelled_at'] === null && $rule['starts_on'] <= $date
            && ($rule['ends_on'] === null || $rule['ends_on'] >= $date);
    }

    private function ruleTargetsShift(array $rule, array $shift): bool
    {
        $schedule = $rule['schedule'];
        $people = $schedule['assignee_user_ids'];
        $types = $schedule['shift_type_ids'];
        return ($types === null || in_array($shift['shift_type_id'], $types, true))
            && self::matchesWorkShiftType($schedule['day_shift_types'][$shift['shift_type_id']] ?? null, $shift)
            && ($people === null || in_array($shift['assignee_user_id'], $people, true));
    }

    public function stopRule(int $id, array $input, array $actor): void
    {
        $this->requireManage($actor);
        $this->transaction(function () use ($id, $input): bool {
            $rule = $this->rule($id);
            $today = $this->today();
            if ($rule['cancelled_at'] !== null || ($rule['ends_on'] !== null && $rule['ends_on'] <= $today)) {
                return false;
            }
            $this->checkVersion($rule, $input);
            $this->requireLatestRule($id);
            if ($rule['starts_on'] > $today) {
                $this->query('UPDATE hub_daily_task_rules SET cancelled_at = ?, version = version + 1 WHERE id = ?', [gmdate('Y-m-d H:i:s'), $id]);
                if ($rule['previous_rule_id'] !== null) {
                    $this->query(
                        'UPDATE hub_daily_task_rules SET ends_on = ?, version = version + 1
                         WHERE id = ? AND cancelled_at IS NULL AND (ends_on IS NULL OR ends_on > ?)',
                        [$today, $rule['previous_rule_id'], $today]
                    );
                }
            } else {
                $this->query('UPDATE hub_daily_task_rules SET ends_on = ?, version = version + 1 WHERE id = ?', [$today, $id]);
            }
            return true;
        });
    }

    private function manualTask(int $id, bool $allowCancelled = false): array
    {
        $task = $this->query('SELECT * FROM hub_daily_tasks WHERE id = ? AND rule_id IS NULL' . $this->lockSuffix, [$id])->fetch();
        if (!$task) {
            throw new RuntimeException('That task is unavailable.', 404);
        }
        if ($task['completed_at'] !== null || $task['skipped_at'] !== null || (!$allowCancelled && $task['cancelled_at'] !== null)) {
            throw new RuntimeException('This task has already been completed, skipped or cancelled.', 409);
        }
        return $task;
    }

    private function rule(int $id): array
    {
        $rule = $this->query('SELECT * FROM hub_daily_task_rules WHERE id = ?' . $this->lockSuffix, [$id])->fetch();
        if (!$rule) {
            throw new RuntimeException('That recurring assignment is unavailable.', 404);
        }
        return $rule;
    }

    private function lockedShift(string $date, int $staffId): array
    {
        $shift = $this->rota->workingShiftsOn($date, null, $staffId, true)[0] ?? null;
        if (!$shift) {
            throw new RuntimeException('That Rota slot no longer has a linked employee on a working shift.', 409);
        }
        return $shift;
    }

    private function lockedShiftOfType(string $date, int $type, ?string $scope, ?int $userId = null, bool $confirmedOnly = false): array
    {
        foreach ($this->rota->workingShiftsOn($date, $userId, null, true) as $shift) {
            if ($shift['shift_type_id'] === $type && self::matchesWorkShiftType($scope, $shift)
                && (!$confirmedOnly || empty($shift['pending_confirmation']))) {
                return $shift;
            }
        }
        if ($userId === null) {
            throw new RuntimeException('The selected shift changed. Refresh and choose it again.', 409);
        }
        throw new RuntimeException('That task is unavailable for your shift.', 404);
    }

    private function sameShift(array $task, ?array $shift): bool
    {
        return $shift !== null && (int) $task['assignee_user_id'] === $shift['assignee_user_id']
            && (int) $task['shift_type_id'] === $shift['shift_type_id']
            && self::matchesWorkShiftType($task['work_shift_type'] ?? null, $shift);
    }

    private static function matchesWorkShiftType(?string $scope, array $shift): bool
    {
        return $scope === null || $scope === $shift['work_shift_type'];
    }

    private function occurrence(array $rule, array $shift): array
    {
        if ($rule['schedule']['shared']) {
            $shift = $this->sharedShift($shift);
        }
        $shift['work_shift_type'] = $rule['schedule']['day_shift_types'][$shift['shift_type_id']] ?? null;
        return $shift + [
            'id' => null, 'rule_id' => (int) $rule['id'], 'title' => $rule['title'], 'instructions' => $rule['instructions'],
            'instructions_format_json' => $rule['instructions_format_json'],
            'link_url' => $rule['link_url'], 'link_new_tab' => $rule['link_new_tab'],
            'completed_at' => null, 'completed_by_user_id' => null, 'completed_by_name' => null,
            'skipped_at' => null, 'skipped_by_user_id' => null, 'skipped_by_name' => null,
            'cancelled_at' => null, 'version' => 0,
        ];
    }

    private function sharedShift(array $shift): array
    {
        return array_replace($shift, [
            'staff_id' => null, 'assignee_user_id' => null, 'assignee_name' => null,
            'shift_code' => $shift['shift_type_code'],
        ]);
    }

    private function taskKey(array $task): string
    {
        if (isset($task['block_key'])) {
            return 'block-' . $task['block_key'];
        }
        if ($task['rule_id'] === null) {
            return 'task-' . $task['id'];
        }
        return $task['assignee_user_id'] === null
            ? implode('-', ['rule', $task['rule_id'], 'shift', $task['shift_type_id']])
            : implode('-', ['rule', $task['rule_id'], $task['staff_id'], $task['assignee_user_id']]);
    }

    private function recordOutcome(array $task, string $outcome, bool $mark, int $version, array $shift): bool
    {
        $current = $this->taskStatus($task, true);
        if ($current === 'cancelled') {
            throw new RuntimeException('A manager cancelled this task.', 409);
        }
        $next = $mark ? $outcome : 'pending';
        if ($current === $next) {
            return false;
        }
        if ($current !== ($mark ? 'pending' : $outcome) || (int) $task['version'] !== $version) {
            throw new RuntimeException('This task changed. Refresh and try again.', 409);
        }
        $recordedBy = $task['completed_by_user_id'] ?? $task['skipped_by_user_id'];
        if (!$mark && $task['assignee_user_id'] === null && (int) $recordedBy !== $shift['assignee_user_id']) {
            throw new RuntimeException('Only the person who updated this shared task can reopen it.', 409);
        }
        $this->query(
            'UPDATE hub_daily_tasks SET completed_at = ?, completed_by_user_id = ?, completed_by_name = ?,
                skipped_at = ?, skipped_by_user_id = ?, skipped_by_name = ?,
                version = version + 1 WHERE id = ?',
            [...$this->outcomeValues($next, $shift), $task['id']]
        );
        return true;
    }

    private function outcomeValues(string $outcome, array $shift): array
    {
        $record = [gmdate('Y-m-d H:i:s'), $shift['assignee_user_id'], $shift['assignee_name']];
        $empty = [null, null, null];
        return array_merge($outcome === 'completed' ? $record : $empty, $outcome === 'skipped' ? $record : $empty);
    }

    private function checkOutcomeDate(string $date): void
    {
        if ($date > $this->today()) {
            throw new RuntimeException('You can update this task from its Rota date.', 409);
        }
    }

    private function requireManage(array $actor): void
    {
        if (!self::canManage($actor)) {
            throw new RuntimeException('Manage Daily Tasks access is required.', 403);
        }
    }

    private function checkVersion(array $record, array $input): void
    {
        if ((int) $record['version'] !== $this->number($input['version'] ?? null)) {
            throw new RuntimeException('This record changed. Refresh and try again.', 409);
        }
    }

    private function details(array $input): array
    {
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $instructions = $input['instructions'] ?? '';
        if (is_array($input['instructions_format'] ?? null) && array_key_exists('html', $input['instructions_format'])) {
            $instructions = FormattedText::text($this->normaliseInstructionsFormat($input['instructions_format'])['html']);
        }
        if ($title === '' || mb_strlen($title) > 160 || !is_string($instructions) || mb_strlen($instructions) > 2000) {
            throw new InvalidArgumentException('Enter a task title up to 160 characters and instructions up to 2,000.');
        }
        return [$title, trim($instructions)];
    }

    private function normaliseInstructionsFormat(mixed $input): array
    {
        $html = null;
        if (is_array($input) && array_key_exists('html', $input)) {
            $html = $input['html'];
            if (!is_string($html) || strlen($html) > 60000) {
                throw new InvalidArgumentException('The formatted instructions are too large or invalid.');
            }
            unset($input['html']);
        }
        $format = TextFormatting::normalise($input);
        if ($format['font_size_px'] !== null) {
            throw new InvalidArgumentException('Task instructions use the standard text size.');
        }
        unset($format['font_size_px']);
        if ($html !== null) $format['html'] = FormattedText::html($html, false, false);
        return $format;
    }

    private function instructionsFormat(array $record): array
    {
        return $this->normaliseInstructionsFormat($record['instructions_format_json'] === null ? []
            : json_decode($record['instructions_format_json'], true, 8, JSON_THROW_ON_ERROR));
    }

    private function instructionsFormatJson(array $input, ?array $previous = null): ?string
    {
        if (!array_key_exists('instructions_format', $input)) {
            $stored = $previous['instructions_format_json'] ?? null;
            if ($stored !== null && trim($input['instructions'] ?? '') !== ($previous['instructions'] ?? '')) {
                // An older plain-text editor cannot update the rich document: never render its stale copy.
                $format = $this->normaliseInstructionsFormat(json_decode($stored, true, 8, JSON_THROW_ON_ERROR));
                unset($format['html']);
                return $format === $this->normaliseInstructionsFormat([]) ? null : json_encode($format, JSON_THROW_ON_ERROR);
            }
            return $stored;
        }
        $format = $this->normaliseInstructionsFormat($input['instructions_format']);
        return $format === $this->normaliseInstructionsFormat([]) ? null : json_encode($format, JSON_THROW_ON_ERROR);
    }

    private function linkDetails(array $input, ?array $previous = null): array
    {
        // An editor already open when the Hub is updated can still save without altering the link.
        if (!array_key_exists('link_url', $input)) {
            return [$previous['link_url'] ?? null, (int) ($previous['link_new_tab'] ?? 0)];
        }
        $url = $input['link_url'];
        $newTab = $input['link_new_tab'] ?? false;
        if (($url !== null && !is_string($url)) || !is_bool($newTab)) {
            throw new InvalidArgumentException('Choose a valid task link and tab option.');
        }
        $url = trim($url ?? '');
        if ($url === '') {
            return [null, 0];
        }
        $internal = str_starts_with($url, '/') && !str_starts_with($url, '//');
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, '\\')
            || (!$internal && (!preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false
                || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null))) {
            throw new InvalidArgumentException('Enter a valid http:// or https:// address, or a Hub path such as /rota (up to 2,048 characters).');
        }
        return [$url, (int) $newTab];
    }

    private function date(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) || $value < '1900-01-01') {
            throw new InvalidArgumentException('Choose a valid Rota date.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->timezone);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Choose a valid Rota date.');
        }
        return $value;
    }

    private function today(): string
    {
        return (new DateTimeImmutable('today', $this->timezone))->format('Y-m-d');
    }

    private function number(mixed $value, int $minimum = 1): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
        if ((!is_int($value) && !is_string($value)) || $number === false) {
            throw new InvalidArgumentException('Choose a valid task or Rota shift.');
        }
        return $number;
    }

    private function query(string $sql, array $parameters = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    private function transaction(callable $action): void
    {
        $this->db->beginTransaction();
        try {
            if ($action() !== false) {
                (new LiveUpdateRepository($this->db))->touch('daily-tasks');
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
}
