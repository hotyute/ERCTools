<?php

declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class DailyTaskRepository
{
    private readonly DateTimeZone $timezone;
    private readonly string $lockSuffix;

    public function __construct(private readonly PDO $db, private readonly RotaRepository $rota, string $timezone)
    {
        $this->timezone = new DateTimeZone($timezone);
        $this->lockSuffix = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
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
            return $data + [
                'shift_types' => $this->query(
                    "SELECT id, code, name FROM rota_shift_types
                     WHERE active = 1 AND rota_effect IN ('day', 'night') ORDER BY sort_order, name"
                )->fetchAll(),
                'rules' => $this->query(
                    'SELECT r.*, t.name AS shift_name
                     FROM hub_daily_task_rules r LEFT JOIN rota_shift_types t ON t.id = r.shift_type_id
                     WHERE r.cancelled_at IS NULL AND (r.ends_on IS NULL OR r.ends_on >= ?)
                     ORDER BY r.starts_on, r.id', [$today]
                )->fetchAll(),
            ];
        }

        $userId = (int) $actor['id'];
        $team = $view === 'team';
        $assignee = $team ? null : $userId;
        if ($layout === 'calendar') {
            $month = new DateTimeImmutable($date, $this->timezone);
            [$shifts, $tasks] = $this->scheduledTasks($month->format('Y-m-01'), $month->format('Y-m-t'), $assignee);
            return $data + ['days' => $this->calendarDays($tasks, $shifts)];
        }

        [$shifts, $tasks] = $this->scheduledTasks($date, $date, $assignee);
        $byPosition = array_column($shifts, null, 'staff_id');
        foreach ($tasks as &$task) {
            $onRota = $this->sameShift($task, $byPosition[$task['staff_id']] ?? null);
            $task['key'] = $this->taskKey($task);
            $task['status'] = $this->taskStatus($task, $onRota);
            $task['can_check'] = !$team && $date <= $today && $onRota && self::canWrite($actor);
            $editable = $team && $task['rule_id'] === null && in_array($task['status'], ['pending', 'rota_changed'], true);
            $task['can_edit'] = $editable && $date >= $today;
            $task['can_cancel'] = $editable;
        }
        unset($task);
        return $data + ['shifts' => $shifts, 'tasks' => $tasks];
    }

    private function scheduledTasks(string $start, string $end, ?int $assignee): array
    {
        $shifts = $this->rota->workingShiftsBetween($start, $end, $assignee);
        $scope = $assignee === null ? '' : ' AND assignee_user_id = ? AND cancelled_at IS NULL';
        $tasks = $this->query(
            'SELECT * FROM hub_daily_tasks WHERE shift_date BETWEEN ? AND ?' . $scope . ' ORDER BY shift_date, id',
            $assignee === null ? [$start, $end] : [$start, $end, $assignee]
        )->fetchAll();
        if (!$shifts) {
            return [$shifts, $tasks];
        }
        $recorded = [];
        foreach ($tasks as $task) {
            if ($task['rule_id'] !== null) {
                $recorded[$task['shift_date']][$this->taskKey($task)] = true;
            }
        }
        $rules = $this->query(
            'SELECT * FROM hub_daily_task_rules
             WHERE cancelled_at IS NULL AND starts_on <= ? AND (ends_on IS NULL OR ends_on >= ?)
             ORDER BY id', [$end, $start]
        )->fetchAll();
        $byType = [];
        foreach ($rules as $rule) {
            $byType[$rule['shift_type_id']][] = $rule;
        }
        foreach ($shifts as $shift) {
            $date = $shift['shift_date'];
            foreach ($byType[$shift['shift_type_id']] ?? [] as $rule) {
                if ($rule['starts_on'] > $date || ($rule['ends_on'] !== null && $rule['ends_on'] < $date)) {
                    continue;
                }
                $task = $this->occurrence($rule, $shift);
                if (!isset($recorded[$date][$this->taskKey($task)])) {
                    $tasks[] = $task;
                }
            }
        }
        return [$shifts, $tasks];
    }

    private function calendarDays(array $tasks, array $shifts): array
    {
        $working = [];
        foreach ($shifts as $shift) {
            $working[$shift['shift_date']][$shift['staff_id']] = $shift;
        }
        $days = [];
        foreach ($tasks as $task) {
            $date = $task['shift_date'];
            $status = $this->taskStatus($task, $this->sameShift($task, $working[$date][$task['staff_id']] ?? null));
            if ($status === 'cancelled') {
                continue;
            }
            $days[$date] ??= ['total' => 0, 'completed' => 0, 'rota_changed' => 0, 'titles' => []];
            $days[$date]['total']++;
            $days[$date]['completed'] += (int) ($status === 'completed');
            $days[$date]['rota_changed'] += (int) ($status === 'rota_changed');
            if (count($days[$date]['titles']) < 2) {
                $days[$date]['titles'][] = $task['title'];
            }
        }
        return $days;
    }

    private function taskStatus(array $task, bool $onRota): string
    {
        return match (true) {
            $task['cancelled_at'] !== null => 'cancelled',
            $task['completed_at'] !== null => 'completed',
            !$onRota => 'rota_changed',
            default => 'pending',
        };
    }

    public function saveTask(?int $id, array $input, array $actor): void
    {
        $this->requireManage($actor);
        [$title, $instructions] = $this->details($input);
        $date = $this->date($input['shift_date'] ?? null);
        if ($date < $this->today()) {
            throw new InvalidArgumentException('Choose today or a future Rota date.');
        }
        $staffId = $this->number($input['staff_id'] ?? null);
        $assignee = $this->number($input['assignee_user_id'] ?? null);
        $type = $this->number($input['shift_type_id'] ?? null);

        $this->transaction(function () use ($id, $input, $actor, $title, $instructions, $date, $staffId, $assignee, $type): void {
            if ($id !== null) {
                $task = $this->manualTask($id);
                $this->checkVersion($task, $input);
                if ($task['shift_date'] < $this->today()) {
                    throw new RuntimeException('This task is on a past Rota date.', 409);
                }
            }
            $shift = $this->lockedShift($date, $staffId);
            if ($shift['assignee_user_id'] !== $assignee || $shift['shift_type_id'] !== $type) {
                throw new RuntimeException('The selected shift changed. Refresh and choose it again.', 409);
            }
            $values = [$staffId, $date, $type, $shift['shift_code'], $shift['shift_name'],
                $assignee, $shift['assignee_name'], $title, $instructions];
            if ($id === null) {
                $this->query(
                    'INSERT INTO hub_daily_tasks (staff_id, shift_date, shift_type_id, shift_code, shift_name,
                        assignee_user_id, assignee_name, title, instructions, created_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [...$values, (int) $actor['id']]
                );
            } else {
                $this->query(
                    'UPDATE hub_daily_tasks SET staff_id = ?, shift_date = ?, shift_type_id = ?, shift_code = ?, shift_name = ?,
                        assignee_user_id = ?, assignee_name = ?, title = ?, instructions = ?, version = version + 1 WHERE id = ?',
                    [...$values, $id]
                );
            }
        });
    }

    public function cancelTask(int $id, array $input, array $actor): void
    {
        $this->requireManage($actor);
        $this->transaction(function () use ($id, $input): void {
            $task = $this->manualTask($id, true);
            if ($task['cancelled_at'] !== null) {
                return;
            }
            $this->checkVersion($task, $input);
            $this->query(
                'UPDATE hub_daily_tasks SET cancelled_at = ?, version = version + 1 WHERE id = ?',
                [gmdate('Y-m-d H:i:s'), $id]
            );
        });
    }

    public function complete(array $input, array $actor): void
    {
        if (!self::canWrite($actor)) {
            throw new RuntimeException('This account cannot check off tasks.', 403);
        }
        if (!is_bool($input['completed'] ?? null)) {
            throw new InvalidArgumentException('Choose whether the task is complete.');
        }
        $completed = $input['completed'];
        $userId = (int) $actor['id'];
        $version = $this->number($input['version'] ?? null, 0);
        $this->transaction(function () use ($input, $userId, $completed, $version): void {
            if (isset($input['id'])) {
                $task = $this->query(
                    'SELECT * FROM hub_daily_tasks WHERE id = ? AND assignee_user_id = ?' . $this->lockSuffix,
                    [$this->number($input['id']), $userId]
                )->fetch();
                if (!$task) {
                    throw new RuntimeException('That task is unavailable.', 404);
                }
                $date = $task['shift_date'];
                $this->checkCompletionDate($date);
                $shift = $this->lockedShift($date, (int) $task['staff_id']);
                if (!$this->sameShift($task, $shift)) {
                    throw new RuntimeException('The Rota changed. A manager can reassign this task.', 409);
                }
                $this->recordCompletion($task, $completed, $version);
                return;
            }

            $ruleId = $this->number($input['rule_id'] ?? null);
            $staffId = $this->number($input['staff_id'] ?? null);
            $date = $this->date($input['shift_date'] ?? null);
            $this->checkCompletionDate($date);
            // Lock the rule before materialising an occurrence so two requests
            // for the same shift always converge on one completion record.
            $rule = $this->rule($ruleId);
            $shift = $this->lockedShift($date, $staffId);
            if ($rule['cancelled_at'] !== null || $rule['starts_on'] > $date
                || ($rule['ends_on'] !== null && $rule['ends_on'] < $date)
                || $shift['shift_type_id'] !== (int) $rule['shift_type_id']
                || $shift['assignee_user_id'] !== $userId) {
                throw new RuntimeException('That recurring task is unavailable for your shift.', 409);
            }
            $task = $this->query(
                'SELECT * FROM hub_daily_tasks WHERE rule_id = ? AND staff_id = ? AND shift_date = ?
                 AND assignee_user_id = ?' . $this->lockSuffix, [$ruleId, $staffId, $date, $userId]
            )->fetch();
            if ($task) {
                $this->recordCompletion($task, $completed, $version);
            } elseif ($version !== 0) {
                throw new RuntimeException('This task changed. Refresh and try again.', 409);
            } elseif ($completed) {
                $this->query(
                    'INSERT INTO hub_daily_tasks (rule_id, staff_id, shift_date, shift_type_id, shift_code, shift_name,
                        assignee_user_id, assignee_name, title, instructions, created_by_user_id, completed_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$ruleId, $staffId, $date, $shift['shift_type_id'], $shift['shift_code'], $shift['shift_name'], $userId,
                        $shift['assignee_name'], $rule['title'], $rule['instructions'], $rule['created_by_user_id'], gmdate('Y-m-d H:i:s')]
                );
            }
        });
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
        $type = $this->number($input['shift_type_id'] ?? null);
        if (!$this->query("SELECT id FROM rota_shift_types WHERE id = ? AND active = 1 AND rota_effect IN ('day', 'night')", [$type])->fetchColumn()) {
            throw new InvalidArgumentException('Choose a working shift type from the Rota.');
        }
        $values = [$title, $instructions, $type, $start, $end];
        $this->transaction(function () use ($id, $input, $actor, $start, $today, $values): void {
            if ($id !== null) {
                $rule = $this->rule($id);
                $this->checkVersion($rule, $input);
                if ($rule['cancelled_at'] !== null || ($rule['ends_on'] !== null && $rule['ends_on'] < $today)) {
                    throw new RuntimeException('This recurring assignment has ended.', 409);
                }
                if ($rule['starts_on'] > $today) {
                    $this->query(
                        'UPDATE hub_daily_task_rules SET title = ?, instructions = ?, shift_type_id = ?,
                            starts_on = ?, ends_on = ?, version = version + 1 WHERE id = ?', [...$values, $id]
                    );
                    return;
                }
                if ($start <= $today) {
                    throw new InvalidArgumentException('Changes to an active rule can start tomorrow.');
                }
                $previousEnd = (new DateTimeImmutable($start, $this->timezone))->modify('-1 day')->format('Y-m-d');
                if ($rule['ends_on'] !== null) {
                    $previousEnd = min($rule['ends_on'], $previousEnd);
                }
                $this->query('UPDATE hub_daily_task_rules SET ends_on = ?, version = version + 1 WHERE id = ?', [$previousEnd, $id]);
            }
            $this->query(
                'INSERT INTO hub_daily_task_rules (title, instructions, shift_type_id, starts_on, ends_on, created_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?)', [...$values, (int) $actor['id']]
            );
        });
    }

    public function stopRule(int $id, array $input, array $actor): void
    {
        $this->requireManage($actor);
        $this->transaction(function () use ($id, $input): void {
            $rule = $this->rule($id);
            $today = $this->today();
            if ($rule['cancelled_at'] !== null || ($rule['ends_on'] !== null && $rule['ends_on'] <= $today)) {
                return;
            }
            $this->checkVersion($rule, $input);
            if ($rule['starts_on'] > $today) {
                $this->query('UPDATE hub_daily_task_rules SET cancelled_at = ?, version = version + 1 WHERE id = ?', [gmdate('Y-m-d H:i:s'), $id]);
            } else {
                $this->query('UPDATE hub_daily_task_rules SET ends_on = ?, version = version + 1 WHERE id = ?', [$today, $id]);
            }
        });
    }

    private function manualTask(int $id, bool $allowCancelled = false): array
    {
        $task = $this->query('SELECT * FROM hub_daily_tasks WHERE id = ? AND rule_id IS NULL' . $this->lockSuffix, [$id])->fetch();
        if (!$task) {
            throw new RuntimeException('That individual task is unavailable.', 404);
        }
        if ($task['completed_at'] !== null || (!$allowCancelled && $task['cancelled_at'] !== null)) {
            throw new RuntimeException('This task has already been completed or cancelled.', 409);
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

    private function sameShift(array $task, ?array $shift): bool
    {
        return $shift !== null && (int) $task['assignee_user_id'] === $shift['assignee_user_id']
            && (int) $task['shift_type_id'] === $shift['shift_type_id'];
    }

    private function occurrence(array $rule, array $shift): array
    {
        return $shift + [
            'id' => null, 'rule_id' => (int) $rule['id'], 'title' => $rule['title'], 'instructions' => $rule['instructions'],
            'completed_at' => null, 'cancelled_at' => null, 'version' => 0,
        ];
    }

    private function taskKey(array $task): string
    {
        return $task['rule_id'] === null ? 'task-' . $task['id']
            : implode('-', ['rule', $task['rule_id'], $task['staff_id'], $task['assignee_user_id']]);
    }

    private function recordCompletion(array $task, bool $completed, int $version): void
    {
        if ($task['cancelled_at'] !== null) {
            throw new RuntimeException('A manager cancelled this task.', 409);
        }
        if (($task['completed_at'] !== null) === $completed) {
            return;
        }
        if ((int) $task['version'] !== $version) {
            throw new RuntimeException('This task changed. Refresh and try again.', 409);
        }
        $this->query(
            'UPDATE hub_daily_tasks SET completed_at = ?, version = version + 1 WHERE id = ?',
            [$completed ? gmdate('Y-m-d H:i:s') : null, $task['id']]
        );
    }

    private function checkCompletionDate(string $date): void
    {
        if ($date > $this->today()) {
            throw new RuntimeException('You can check off this task from its Rota date.', 409);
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
        if ($title === '' || mb_strlen($title) > 160 || !is_string($instructions) || mb_strlen($instructions) > 2000) {
            throw new InvalidArgumentException('Enter a task title up to 160 characters and instructions up to 2,000.');
        }
        return [$title, trim($instructions)];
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
            $action();
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
}
