<?php

declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Throwable;

final class TestCentreRepository
{
    private const QUESTION_TYPES = ['single', 'multiple', 'true_false', 'text'];
    private const TEST_STATUSES = ['draft', 'published', 'archived'];
    private const INTEGRITY_EVENTS = [
        'visibility_hidden', 'window_blur', 'fullscreen_exit', 'copy', 'cut', 'paste',
        'context_menu', 'blocked_shortcut', 'duplicate_tab', 'refresh', 'network_reconnect',
        'multiple_displays_at_gate', 'multiple_displays_during_attempt',
        'display_configuration_changed', 'screen_check_unavailable',
    ];
    private const INTEGRITY_DEFAULTS = [
        'visibility_hidden' => ['classification' => 'review', 'counts_toward_limit' => true, 'auto_submit' => false],
        'window_blur' => ['classification' => 'review', 'counts_toward_limit' => true, 'auto_submit' => false],
        'fullscreen_exit' => ['classification' => 'review', 'counts_toward_limit' => true, 'auto_submit' => false],
        'copy' => ['classification' => 'breach', 'counts_toward_limit' => false, 'auto_submit' => false],
        'cut' => ['classification' => 'breach', 'counts_toward_limit' => false, 'auto_submit' => false],
        'paste' => ['classification' => 'breach', 'counts_toward_limit' => false, 'auto_submit' => false],
        'context_menu' => ['classification' => 'review', 'counts_toward_limit' => false, 'auto_submit' => false],
        'blocked_shortcut' => ['classification' => 'breach', 'counts_toward_limit' => false, 'auto_submit' => false],
        'duplicate_tab' => ['classification' => 'breach', 'counts_toward_limit' => true, 'auto_submit' => false],
        'refresh' => ['classification' => 'review', 'counts_toward_limit' => false, 'auto_submit' => false],
        'network_reconnect' => ['classification' => 'record', 'counts_toward_limit' => false, 'auto_submit' => false],
        'multiple_displays_at_gate' => ['classification' => 'breach', 'counts_toward_limit' => false, 'auto_submit' => false],
        'multiple_displays_during_attempt' => ['classification' => 'breach', 'counts_toward_limit' => true, 'auto_submit' => false],
        'display_configuration_changed' => ['classification' => 'breach', 'counts_toward_limit' => true, 'auto_submit' => false],
        'screen_check_unavailable' => ['classification' => 'review', 'counts_toward_limit' => false, 'auto_submit' => false],
    ];
    private const FOCUS_EVENTS = [
        'visibility_hidden', 'window_blur', 'fullscreen_exit', 'duplicate_tab',
        'multiple_displays_during_attempt', 'display_configuration_changed',
    ];

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationRepository $notifications,
        private readonly string $timezone
    ) {
    }

    public function userOverview(int $userId): array
    {
        $this->expireUserAttempts($userId);
        $statement = $this->db->prepare(
            "SELECT a.id, a.test_id, a.status, DATE_FORMAT(a.due_at, '%Y-%m-%dT%H:%i:%sZ') AS due_at,
                    DATE_FORMAT(a.assigned_at, '%Y-%m-%dT%H:%i:%sZ') AS assigned_at,
                    t.title, t.description, t.instructions, t.time_limit_minutes,
                    t.pass_mark_percent, t.max_attempts, t.require_fullscreen,
                    t.max_focus_violations,
                    (SELECT COUNT(*) FROM hub_test_assignments cycle
                     WHERE cycle.test_id = a.test_id AND cycle.user_id = a.user_id
                       AND cycle.id <= a.id) AS assignment_sequence,
                    (SELECT COUNT(*) FROM hub_test_assignments cycle
                     WHERE cycle.test_id = a.test_id AND cycle.user_id = a.user_id) AS assignment_total,
                    (SELECT COUNT(*) FROM hub_test_questions tq
                     JOIN hub_question_bank q ON q.id = tq.question_id AND q.active = 1
                     WHERE tq.test_id = t.id) AS question_count,
                    (SELECT COUNT(*) FROM hub_test_attempts x WHERE x.assignment_id = a.id) AS attempts_used,
                    latest.id AS latest_attempt_id, latest.status AS latest_attempt_status,
                    latest.percentage AS latest_percentage, latest.passed AS latest_passed,
                    DATE_FORMAT(latest.expires_at, '%Y-%m-%dT%H:%i:%sZ') AS latest_expires_at
             FROM hub_test_assignments a
             JOIN hub_tests t ON t.id = a.test_id
             LEFT JOIN hub_test_attempts latest ON latest.id = (
                 SELECT x2.id FROM hub_test_attempts x2 WHERE x2.assignment_id = a.id ORDER BY x2.attempt_number DESC LIMIT 1
             )
             WHERE a.user_id = ? AND a.status <> 'revoked'
             ORDER BY FIELD(a.status, 'in_progress', 'assigned', 'completed'), a.due_at IS NULL, a.due_at, a.assigned_at DESC"
        );
        $statement->execute([$userId]);
        $assignments = $statement->fetchAll();
        foreach ($assignments as &$assignment) {
            foreach (['id', 'test_id', 'time_limit_minutes', 'max_attempts', 'max_focus_violations', 'question_count', 'attempts_used', 'assignment_sequence', 'assignment_total'] as $field) {
                $assignment[$field] = (int) $assignment[$field];
            }
            $assignment['pass_mark_percent'] = (float) $assignment['pass_mark_percent'];
            $assignment['require_fullscreen'] = (bool) $assignment['require_fullscreen'];
            $assignment['latest_attempt_id'] = $assignment['latest_attempt_id'] === null ? null : (int) $assignment['latest_attempt_id'];
            $assignment['latest_percentage'] = $assignment['latest_percentage'] === null ? null : (float) $assignment['latest_percentage'];
            $assignment['latest_passed'] = $assignment['latest_passed'] === null ? null : (bool) $assignment['latest_passed'];
            $assignment['can_start'] = $assignment['status'] === 'assigned'
                && $assignment['attempts_used'] < $assignment['max_attempts']
                && ($assignment['due_at'] === null || strtotime($assignment['due_at']) >= time())
                && $assignment['question_count'] > 0;
        }
        unset($assignment);
        return ['assignments' => $assignments];
    }

    public function adminOverview(): array
    {
        $categories = $this->questionCategories();
        $categoriesById = [];
        foreach ($categories as $category) {
            $categoriesById[(int) $category['id']] = $category;
        }
        $tests = $this->db->query(
            "SELECT t.*,
                    (SELECT COUNT(*) FROM hub_test_questions tq WHERE tq.test_id = t.id) AS question_count,
                    (SELECT COUNT(*) FROM hub_test_assignments a WHERE a.test_id = t.id AND a.status <> 'revoked') AS assignment_count
             FROM hub_tests t ORDER BY FIELD(t.status, 'published', 'draft', 'archived'), t.updated_at DESC"
        )->fetchAll();
        foreach ($tests as &$test) {
            $test = $this->normaliseTest($test);
            $test['question_ids'] = $this->questionIds((int) $test['id']);
            $test['question_count'] = (int) $test['question_count'];
            $test['assignment_count'] = (int) $test['assignment_count'];
        }
        unset($test);

        $questions = $this->db->query(
            "SELECT q.*, COALESCE(c.name, q.category, 'General') AS resolved_category,
                    (SELECT COUNT(*) FROM hub_test_questions tq WHERE tq.question_id = q.id) AS test_count
             FROM hub_question_bank q
             LEFT JOIN hub_question_categories c ON c.id = q.category_id
             ORDER BY q.active DESC, COALESCE(c.display_order, 999999), COALESCE(c.name, q.category),
                      CASE WHEN q.display_order > 0 THEN 0 ELSE 1 END, q.display_order, q.updated_at DESC, q.id DESC"
        )->fetchAll();
        foreach ($questions as &$question) {
            $question = $this->normaliseAdminQuestion($question);
            $category = $question['category_id'] === null ? null : ($categoriesById[$question['category_id']] ?? null);
            $question['category_path'] = $category['path'] ?? $question['category'];
            $question['category_depth'] = (int) ($category['depth'] ?? 0);
        }
        unset($question);

        $assignments = $this->db->query(
            "SELECT a.id, a.test_id, a.user_id, a.status, t.title, t.max_attempts, t.pass_mark_percent,
                    u.username, u.display_name, COALESCE(u.initials, '') AS initials,
                    COALESCE(u.avatar_colour, '') AS avatar_colour,
                    DATE_FORMAT(a.due_at, '%Y-%m-%dT%H:%i:%sZ') AS due_at,
                    DATE_FORMAT(a.assigned_at, '%Y-%m-%dT%H:%i:%sZ') AS assigned_at,
                    (SELECT COUNT(*) FROM hub_test_assignments cycle
                     WHERE cycle.test_id = a.test_id AND cycle.user_id = a.user_id
                       AND cycle.id <= a.id) AS assignment_sequence,
                    (SELECT COUNT(*) FROM hub_test_assignments cycle
                     WHERE cycle.test_id = a.test_id AND cycle.user_id = a.user_id) AS assignment_total,
                    (SELECT COUNT(*) FROM hub_test_attempts x WHERE x.assignment_id = a.id) AS attempts,
                    latest.id AS latest_attempt_id, latest.percentage, latest.passed,
                    latest.integrity_status, latest.focus_violations
             FROM hub_test_assignments a
             JOIN hub_tests t ON t.id = a.test_id
             JOIN users u ON u.id = a.user_id
             LEFT JOIN hub_test_attempts latest ON latest.id = (
                 SELECT x2.id FROM hub_test_attempts x2 WHERE x2.assignment_id = a.id ORDER BY x2.attempt_number DESC LIMIT 1
             )
             ORDER BY FIELD(a.status, 'in_progress', 'assigned', 'completed', 'revoked'), a.assigned_at DESC
             LIMIT 200"
        )->fetchAll();
        foreach ($assignments as &$assignment) {
            foreach (['id', 'test_id', 'user_id', 'attempts', 'max_attempts', 'focus_violations', 'assignment_sequence', 'assignment_total'] as $field) {
                $assignment[$field] = $assignment[$field] === null ? null : (int) $assignment[$field];
            }
            $assignment['pass_mark_percent'] = (float) $assignment['pass_mark_percent'];
            $assignment['latest_attempt_id'] = $assignment['latest_attempt_id'] === null ? null : (int) $assignment['latest_attempt_id'];
            $assignment['percentage'] = $assignment['percentage'] === null ? null : (float) $assignment['percentage'];
            $assignment['passed'] = $assignment['passed'] === null ? null : (bool) $assignment['passed'];
            $assignment['attempt_history'] = [];
        }
        unset($assignment);

        if ($assignments !== []) {
            $assignmentIndexes = [];
            foreach ($assignments as $index => $assignment) {
                $assignmentIndexes[(int) $assignment['id']] = $index;
            }
            $placeholders = implode(',', array_fill(0, count($assignmentIndexes), '?'));
            $historyStatement = $this->db->prepare(
                "SELECT x.id, x.assignment_id, x.attempt_number, x.status, x.percentage, x.passed,
                        x.integrity_status, x.focus_violations, x.integrity_events,
                        TIMESTAMPDIFF(SECOND, x.started_at, COALESCE(x.submitted_at, LEAST(x.expires_at, UTC_TIMESTAMP()))) AS duration_seconds,
                        DATE_FORMAT(x.started_at, '%Y-%m-%dT%H:%i:%sZ') AS started_at,
                        DATE_FORMAT(x.submitted_at, '%Y-%m-%dT%H:%i:%sZ') AS submitted_at
                 FROM hub_test_attempts x
                 WHERE x.assignment_id IN ($placeholders)
                 ORDER BY x.assignment_id, x.attempt_number DESC"
            );
            $historyStatement->execute(array_keys($assignmentIndexes));
            foreach ($historyStatement->fetchAll() as $attempt) {
                foreach (['id', 'assignment_id', 'attempt_number', 'focus_violations', 'integrity_events', 'duration_seconds'] as $field) {
                    $attempt[$field] = (int) $attempt[$field];
                }
                $attempt['percentage'] = $attempt['percentage'] === null ? null : (float) $attempt['percentage'];
                $attempt['passed'] = $attempt['passed'] === null ? null : (bool) $attempt['passed'];
                $assignments[$assignmentIndexes[$attempt['assignment_id']]]['attempt_history'][] = $attempt;
            }
        }

        $users = $this->db->query(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position FROM users WHERE active = 1
             ORDER BY FIELD(position, 'Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'), display_name, username"
        )->fetchAll();
        foreach ($users as &$user) {
            $user['id'] = (int) $user['id'];
        }
        unset($user);

        return [
            'tests' => $tests,
            'questions' => $questions,
            'categories' => $categories,
            'assignments' => $assignments,
            'users' => $users,
            'integrity_rules' => $this->integrityRules(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function questionCategories(): array
    {
        $rows = $this->db->query(
            'SELECT c.id, c.name, c.parent_id, c.display_order,
                    (SELECT COUNT(*) FROM hub_question_bank q WHERE q.category_id = c.id) AS question_count
             FROM hub_question_categories c
             ORDER BY c.display_order, c.name, c.id'
        )->fetchAll();
        $records = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $records[$id] = [
                'id' => $id,
                'name' => (string) $row['name'],
                'parent_id' => $row['parent_id'] === null ? null : (int) $row['parent_id'],
                'display_order' => (int) $row['display_order'],
                'question_count' => (int) $row['question_count'],
            ];
        }
        foreach ($records as &$record) {
            if ($record['parent_id'] !== null && !isset($records[$record['parent_id']])) {
                $record['parent_id'] = null;
            }
        }
        unset($record);

        $children = [];
        foreach ($records as $record) {
            $key = $record['parent_id'] === null ? 'root' : (string) $record['parent_id'];
            $children[$key][] = $record['id'];
        }
        foreach ($children as &$ids) {
            usort($ids, static function (int $left, int $right) use ($records): int {
                return $records[$left]['display_order'] <=> $records[$right]['display_order']
                    ?: strnatcasecmp($records[$left]['name'], $records[$right]['name'])
                    ?: $left <=> $right;
            });
        }
        unset($ids);

        $ordered = [];
        $visited = [];
        $walk = function (int $id, int $depth, array $ancestors) use (&$walk, &$ordered, &$visited, $records, $children): void {
            if (isset($visited[$id]) || !isset($records[$id])) {
                return;
            }
            $visited[$id] = true;
            $record = $records[$id];
            $record['depth'] = $depth;
            $record['path'] = implode(' / ', [...$ancestors, $record['name']]);
            $ordered[] = $record;
            foreach ($children[(string) $id] ?? [] as $childId) {
                $walk($childId, $depth + 1, [...$ancestors, $record['name']]);
            }
        };
        foreach ($children['root'] ?? [] as $rootId) {
            $walk($rootId, 0, []);
        }
        // A defensive fallback keeps malformed legacy cycles visible so an
        // administrator can move them back into a valid branch.
        foreach (array_keys($records) as $id) {
            if (!isset($visited[$id])) {
                $walk($id, 0, []);
            }
        }

        $totals = [];
        foreach ($ordered as $category) {
            $totals[$category['id']] = $category['question_count'];
        }
        foreach (array_reverse($ordered) as $category) {
            if ($category['parent_id'] !== null && isset($totals[$category['parent_id']])) {
                $totals[$category['parent_id']] += $totals[$category['id']];
            }
        }
        foreach ($ordered as &$category) {
            $category['total_question_count'] = $totals[$category['id']] ?? $category['question_count'];
        }
        unset($category);
        return $ordered;
    }

    /** @return list<array<string, mixed>> */
    public function createQuestionCategory(string $rawName, ?int $parentId, array $actor): array
    {
        $name = $this->questionCategoryName($rawName);
        if ($parentId !== null && $parentId < 1) {
            $parentId = null;
        }
        if ($parentId !== null) {
            $parent = $this->db->prepare('SELECT COUNT(*) FROM hub_question_categories WHERE id = ?');
            $parent->execute([$parentId]);
            if ((int) $parent->fetchColumn() !== 1) {
                throw new InvalidArgumentException('The parent category no longer exists.');
            }
        }
        $duplicate = $this->db->prepare(
            'SELECT COUNT(*) FROM hub_question_categories
             WHERE parent_id <=> ? AND LOWER(TRIM(name)) = LOWER(?)'
        );
        $duplicate->execute([$parentId, $name]);
        if ((int) $duplicate->fetchColumn() > 0) {
            throw new InvalidArgumentException('That category already exists in this section.');
        }
        $order = $this->db->prepare(
            'SELECT COALESCE(MAX(display_order), 0) + 100 FROM hub_question_categories WHERE parent_id <=> ?'
        );
        $order->execute([$parentId]);
        $this->db->prepare(
            'INSERT INTO hub_question_categories (name, parent_id, display_order, created_by_user_id, updated_by_user_id)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$name, $parentId, (int) $order->fetchColumn(), (int) $actor['id'], (int) $actor['id']]);
        return $this->questionCategories();
    }

    /** @return list<array<string, mixed>> */
    public function renameQuestionCategory(int $categoryId, string $rawName, array $actor): array
    {
        $name = $this->questionCategoryName($rawName);
        $statement = $this->db->prepare('SELECT id, parent_id FROM hub_question_categories WHERE id = ? LIMIT 1');
        $statement->execute([$categoryId]);
        $category = $statement->fetch();
        if (!$category) {
            throw new InvalidArgumentException('That category no longer exists.');
        }
        $duplicate = $this->db->prepare(
            'SELECT COUNT(*) FROM hub_question_categories
             WHERE parent_id <=> ? AND LOWER(TRIM(name)) = LOWER(?) AND id <> ?'
        );
        $duplicate->execute([$category['parent_id'], $name, $categoryId]);
        if ((int) $duplicate->fetchColumn() > 0) {
            throw new InvalidArgumentException('That category already exists in this section.');
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                'UPDATE hub_question_categories SET name = ?, updated_by_user_id = ? WHERE id = ?'
            )->execute([$name, (int) $actor['id'], $categoryId]);
            $this->db->prepare(
                'UPDATE hub_question_bank SET category = ?, updated_by_user_id = ? WHERE category_id = ?'
            )->execute([$name, (int) $actor['id'], $categoryId]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->questionCategories();
    }

    /** @return list<array<string, mixed>> */
    public function reorderQuestionCategories(array $rawItems, array $actor): array
    {
        if ($rawItems === [] || count($rawItems) > 500) {
            throw new InvalidArgumentException('The category order was incomplete. Refresh and try again.');
        }
        $items = [];
        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                throw new InvalidArgumentException('The category order was not valid.');
            }
            $id = filter_var($rawItem['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $parentId = $rawItem['parent_id'] ?? null;
            if ($parentId !== null && $parentId !== '') {
                $parentId = filter_var($parentId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($parentId === false) {
                    throw new InvalidArgumentException('One parent category was not valid.');
                }
                $parentId = (int) $parentId;
            } else {
                $parentId = null;
            }
            if ($id === false || isset($items[(int) $id]) || (int) $id === $parentId) {
                throw new InvalidArgumentException('Each category must appear once and cannot contain itself.');
            }
            $items[(int) $id] = ['parent_id' => $parentId, 'display_order' => count($items) * 100 + 100];
        }

        $this->db->beginTransaction();
        try {
            $stored = $this->db->query('SELECT id, name FROM hub_question_categories FOR UPDATE')->fetchAll();
            $storedIds = array_map(static fn (array $row): int => (int) $row['id'], $stored);
            $submittedIds = array_keys($items);
            sort($storedIds, SORT_NUMERIC);
            sort($submittedIds, SORT_NUMERIC);
            if ($storedIds !== $submittedIds) {
                throw new InvalidArgumentException('The categories changed while they were being moved. Refresh and try again.');
            }
            $validIds = array_fill_keys($storedIds, true);
            foreach ($items as $id => $item) {
                if ($item['parent_id'] !== null && !isset($validIds[$item['parent_id']])) {
                    throw new InvalidArgumentException('One parent category no longer exists.');
                }
                $seen = [$id => true];
                $cursor = $item['parent_id'];
                while ($cursor !== null) {
                    if (isset($seen[$cursor])) {
                        throw new InvalidArgumentException('A category cannot be moved inside one of its own subcategories.');
                    }
                    $seen[$cursor] = true;
                    $cursor = $items[$cursor]['parent_id'] ?? null;
                }
            }
            $names = [];
            foreach ($stored as $row) {
                $id = (int) $row['id'];
                $key = ($items[$id]['parent_id'] ?? 'root') . '|' . mb_strtolower(trim((string) $row['name']));
                if (isset($names[$key])) {
                    throw new InvalidArgumentException('Two categories with the same name cannot share a parent.');
                }
                $names[$key] = true;
            }
            $siblingOrder = [];
            $update = $this->db->prepare(
                'UPDATE hub_question_categories SET parent_id = ?, display_order = ?, updated_by_user_id = ? WHERE id = ?'
            );
            foreach ($items as $id => $item) {
                $parentKey = $item['parent_id'] === null ? 'root' : (string) $item['parent_id'];
                $siblingOrder[$parentKey] = ($siblingOrder[$parentKey] ?? 0) + 100;
                $update->execute([$item['parent_id'], $siblingOrder[$parentKey], (int) $actor['id'], $id]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->questionCategories();
    }

    /** @return list<int> */
    public function reorderQuestions(int $categoryId, array $rawIds, array $actor): array
    {
        if ($categoryId < 1 || $rawIds === [] || count($rawIds) > 20000) {
            throw new InvalidArgumentException('Choose a valid question order.');
        }
        $ids = [];
        foreach ($rawIds as $rawId) {
            $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || isset($ids[(int) $id])) {
                throw new InvalidArgumentException('Each question must appear once in the order.');
            }
            $ids[(int) $id] = true;
        }
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT id FROM hub_question_bank WHERE category_id = ? ORDER BY id FOR UPDATE'
            );
            $statement->execute([$categoryId]);
            $storedIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
            $submittedIds = array_keys($ids);
            sort($submittedIds, SORT_NUMERIC);
            if ($storedIds !== $submittedIds) {
                throw new InvalidArgumentException('The questions in this category changed. Refresh and try again.');
            }
            $update = $this->db->prepare(
                'UPDATE hub_question_bank SET display_order = ?, updated_by_user_id = ?, updated_at = updated_at WHERE id = ?'
            );
            foreach (array_keys($ids) as $index => $id) {
                $update->execute([($index + 1) * 100, (int) $actor['id'], $id]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return array_keys($ids);
    }

    /** @return list<array<string, mixed>> */
    public function integrityRules(): array
    {
        $rules = $this->db->query(
            'SELECT event_type, name, description, classification, counts_toward_limit, auto_submit, display_order,
                    DATE_FORMAT(updated_at, "%Y-%m-%dT%H:%i:%sZ") AS updated_at
             FROM hub_test_integrity_rules ORDER BY display_order, name'
        )->fetchAll();
        foreach ($rules as &$rule) {
            $rule['counts_toward_limit'] = (bool) $rule['counts_toward_limit'];
            $rule['auto_submit'] = (bool) $rule['auto_submit'];
            $rule['display_order'] = (int) $rule['display_order'];
        }
        unset($rule);
        return $rules;
    }

    /** @return list<array<string, mixed>> */
    public function saveIntegrityRules(array $payload, array $actor): array
    {
        $rules = is_array($payload['rules'] ?? null) ? $payload['rules'] : [];
        if ($rules === [] || count($rules) > count(self::INTEGRITY_EVENTS)) {
            throw new InvalidArgumentException('Choose at least one valid anti-cheat signal to update.');
        }
        $seen = [];
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'UPDATE hub_test_integrity_rules
                 SET classification = ?, counts_toward_limit = ?, auto_submit = ?, updated_by_user_id = ?
                 WHERE event_type = ?'
            );
            foreach ($rules as $rule) {
                if (!is_array($rule)) {
                    throw new InvalidArgumentException('Every anti-cheat rule must contain valid settings.');
                }
                $eventType = trim((string) ($rule['event_type'] ?? ''));
                if (!in_array($eventType, self::INTEGRITY_EVENTS, true) || isset($seen[$eventType])) {
                    throw new InvalidArgumentException('An unsupported or duplicate anti-cheat signal was supplied.');
                }
                $seen[$eventType] = true;
                $classification = strtolower(trim((string) ($rule['classification'] ?? '')));
                if (!in_array($classification, ['record', 'review', 'breach'], true)) {
                    throw new InvalidArgumentException('Choose Record only, Review or Breach for every anti-cheat signal.');
                }
                // "Record only" is deliberately passive: it must never build
                // toward a forced submission even if a stale client sends a
                // previously checked focus-limit value.
                $countsTowardLimit = (
                    $classification !== 'record'
                    && filter_var($rule['counts_toward_limit'] ?? false, FILTER_VALIDATE_BOOL)
                ) ? 1 : 0;
                $autoSubmit = (
                    $classification === 'breach'
                    && filter_var($rule['auto_submit'] ?? false, FILTER_VALIDATE_BOOL)
                ) ? 1 : 0;
                $statement->execute([$classification, $countsTowardLimit, $autoSubmit, $actor['id'], $eventType]);
                if ($statement->rowCount() < 1) {
                    $exists = $this->db->prepare('SELECT COUNT(*) FROM hub_test_integrity_rules WHERE event_type = ?');
                    $exists->execute([$eventType]);
                    if ((int) $exists->fetchColumn() < 1) {
                        throw new InvalidArgumentException('One anti-cheat signal is no longer available. Refresh and try again.');
                    }
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->integrityRules();
    }

    /** @return list<array<string, mixed>> */
    public function restoreIntegrityRules(array $actor): array
    {
        $statement = $this->db->prepare(
            'UPDATE hub_test_integrity_rules
             SET classification = ?, counts_toward_limit = ?, auto_submit = ?, updated_by_user_id = ?
             WHERE event_type = ?'
        );

        $this->db->beginTransaction();
        try {
            foreach (self::INTEGRITY_DEFAULTS as $eventType => $defaults) {
                $statement->execute([
                    $defaults['classification'],
                    $defaults['counts_toward_limit'] ? 1 : 0,
                    $defaults['auto_submit'] ? 1 : 0,
                    (int) $actor['id'],
                    $eventType,
                ]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->integrityRules();
    }

    public function saveTest(?int $testId, array $payload, array $actor): array
    {
        $title = mb_substr(trim((string) ($payload['title'] ?? '')), 0, 180);
        if ($title === '') {
            throw new InvalidArgumentException('Enter a test title.');
        }
        $description = $this->nullableText($payload['description'] ?? null, 1000);
        $instructions = $this->nullableText($payload['instructions'] ?? null, 10000);
        $minutes = $this->integer($payload['time_limit_minutes'] ?? null, 1, 480, 'Choose a time limit between 1 and 480 minutes.');
        $passMark = round((float) ($payload['pass_mark_percent'] ?? 80), 2);
        if ($passMark < 0 || $passMark > 100) {
            throw new InvalidArgumentException('Choose a pass mark between 0 and 100%.');
        }
        $questionsPerAttempt = $this->integer($payload['questions_per_attempt'] ?? 0, 0, 500, 'Questions per attempt must be between 0 and 500.');
        $maxAttempts = $this->integer($payload['max_attempts'] ?? 1, 1, 20, 'Maximum attempts must be between 1 and 20.');
        $maxViolations = $this->integer($payload['max_focus_violations'] ?? 3, 1, 20, 'Focus violations must be between 1 and 20.');
        $status = (string) ($payload['status'] ?? 'draft');
        if (!in_array($status, self::TEST_STATUSES, true)) {
            throw new InvalidArgumentException('Choose a valid test status.');
        }
        if ($testId === null && $status === 'published') {
            $status = 'draft';
        }
        if ($testId !== null && $status === 'published' && $this->questionCount($testId) < 1) {
            throw new InvalidArgumentException('Add at least one active question before publishing the test.');
        }
        $values = [
            $title, $description, $instructions, $minutes, $passMark, $questionsPerAttempt,
            $maxAttempts, $this->bool($payload['randomize_questions'] ?? true),
            $this->bool($payload['randomize_options'] ?? true),
            $this->bool($payload['require_fullscreen'] ?? true), $maxViolations, $status,
        ];
        if ($testId === null) {
            $statement = $this->db->prepare(
                'INSERT INTO hub_tests
                    (title, description, instructions, time_limit_minutes, pass_mark_percent,
                     questions_per_attempt, max_attempts, randomize_questions, randomize_options,
                     require_fullscreen, max_focus_violations, status, created_by_user_id, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([...$values, $actor['id'], $actor['id']]);
            $testId = (int) $this->db->lastInsertId();
        } else {
            $this->assertTest($testId);
            $statement = $this->db->prepare(
                'UPDATE hub_tests SET title = ?, description = ?, instructions = ?, time_limit_minutes = ?,
                    pass_mark_percent = ?, questions_per_attempt = ?, max_attempts = ?,
                    randomize_questions = ?, randomize_options = ?, require_fullscreen = ?,
                    max_focus_violations = ?, status = ?, updated_by_user_id = ?
                 WHERE id = ?'
            );
            $statement->execute([...$values, $actor['id'], $testId]);
        }
        return $this->test($testId);
    }

    public function archiveTest(int $testId, array $actor): array
    {
        return $this->saveTest($testId, array_replace($this->test($testId), ['status' => 'archived']), $actor);
    }

    public function saveQuestion(?int $questionId, array $payload, array $actor): array
    {
        $text = trim((string) ($payload['question_text'] ?? ''));
        if ($text === '') {
            throw new InvalidArgumentException('Enter the question text.');
        }
        $type = (string) ($payload['question_type'] ?? 'single');
        if (!in_array($type, self::QUESTION_TYPES, true)) {
            throw new InvalidArgumentException('Choose a valid question type.');
        }
        $categoryId = filter_var($payload['category_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $category = null;
        if ($categoryId !== false) {
            $categoryStatement = $this->db->prepare('SELECT id, name FROM hub_question_categories WHERE id = ? LIMIT 1');
            $categoryStatement->execute([(int) $categoryId]);
            $categoryRecord = $categoryStatement->fetch();
            if (!$categoryRecord) {
                throw new InvalidArgumentException('Choose an available question category.');
            }
            $categoryId = (int) $categoryRecord['id'];
            $category = (string) $categoryRecord['name'];
        } else {
            $category = $this->questionCategoryName((string) ($payload['category'] ?? 'General'));
            $categoryStatement = $this->db->prepare(
                'SELECT id, name FROM hub_question_categories
                 WHERE parent_id IS NULL AND LOWER(TRIM(name)) = LOWER(?) LIMIT 1'
            );
            $categoryStatement->execute([$category]);
            $categoryRecord = $categoryStatement->fetch();
            if (!$categoryRecord) {
                $order = (int) $this->db->query(
                    'SELECT COALESCE(MAX(display_order), 0) + 100 FROM hub_question_categories WHERE parent_id IS NULL'
                )->fetchColumn();
                $this->db->prepare(
                    'INSERT INTO hub_question_categories (name, parent_id, display_order, created_by_user_id, updated_by_user_id)
                     VALUES (?, NULL, ?, ?, ?)'
                )->execute([$category, $order, (int) $actor['id'], (int) $actor['id']]);
                $categoryId = (int) $this->db->lastInsertId();
            } else {
                $categoryId = (int) $categoryRecord['id'];
                $category = (string) $categoryRecord['name'];
            }
        }
        $points = round((float) ($payload['points'] ?? 1), 2);
        if ($points <= 0 || $points > 1000) {
            throw new InvalidArgumentException('Question points must be greater than zero and no more than 1,000.');
        }
        $options = [];
        $correct = [];
        if (in_array($type, ['single', 'multiple'], true)) {
            $rawOptions = is_array($payload['options'] ?? null) ? $payload['options'] : [];
            foreach ($rawOptions as $rawOption) {
                $value = mb_substr(trim((string) $rawOption), 0, 1000);
                if ($value !== '') {
                    $options[] = ['key' => (string) count($options), 'text' => $value];
                }
            }
            if (count($options) < 2 || count($options) > 12) {
                throw new InvalidArgumentException('Choice questions need between 2 and 12 options.');
            }
            $correct = array_values(array_unique(array_map('strval', is_array($payload['correct_answers'] ?? null) ? $payload['correct_answers'] : [])));
            $validKeys = array_column($options, 'key');
            if ($correct === [] || array_diff($correct, $validKeys) !== []) {
                throw new InvalidArgumentException('Choose a valid correct option.');
            }
            if ($type === 'single' && count($correct) !== 1) {
                throw new InvalidArgumentException('Single-choice questions must have exactly one correct option.');
            }
        } elseif ($type === 'true_false') {
            $options = [['key' => 'true', 'text' => 'True'], ['key' => 'false', 'text' => 'False']];
            $value = mb_strtolower((string) ((is_array($payload['correct_answers'] ?? null) ? $payload['correct_answers'][0] ?? '' : '')));
            if (!in_array($value, ['true', 'false'], true)) {
                throw new InvalidArgumentException('Choose whether the statement is true or false.');
            }
            $correct = [$value];
        } else {
            $answers = is_array($payload['correct_answers'] ?? null) ? $payload['correct_answers'] : [];
            foreach ($answers as $answer) {
                $answer = mb_substr(trim((string) $answer), 0, 2000);
                if ($answer !== '') {
                    $correct[] = $answer;
                }
            }
            $correct = array_values(array_unique($correct));
            if ($correct === []) {
                throw new InvalidArgumentException('Add at least one accepted text answer.');
            }
        }
        $values = [
            mb_substr($text, 0, 10000), $type, $category, $categoryId,
            $options === [] ? null : json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            json_encode($correct, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $this->nullableText($payload['explanation'] ?? null, 10000), $points,
            $this->nullableText($payload['tags'] ?? null, 500),
        ];
        if ($questionId === null) {
            $orderStatement = $this->db->prepare(
                'SELECT COALESCE(MAX(display_order), 0) + 100 FROM hub_question_bank WHERE category_id = ?'
            );
            $orderStatement->execute([$categoryId]);
            $displayOrder = (int) $orderStatement->fetchColumn();
            $statement = $this->db->prepare(
                'INSERT INTO hub_question_bank
                    (question_text, question_type, category, category_id, display_order, options_json, correct_answer_json,
                     explanation, points, tags, created_by_user_id, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([...array_slice($values, 0, 4), $displayOrder, ...array_slice($values, 4), $actor['id'], $actor['id']]);
            $questionId = (int) $this->db->lastInsertId();
        } else {
            $this->assertQuestion($questionId);
            $currentCategory = $this->db->prepare('SELECT category_id FROM hub_question_bank WHERE id = ?');
            $currentCategory->execute([$questionId]);
            $categoryChanged = (int) $currentCategory->fetchColumn() !== $categoryId;
            $displayOrder = null;
            if ($categoryChanged) {
                $orderStatement = $this->db->prepare(
                    'SELECT COALESCE(MAX(display_order), 0) + 100 FROM hub_question_bank WHERE category_id = ?'
                );
                $orderStatement->execute([$categoryId]);
                $displayOrder = (int) $orderStatement->fetchColumn();
            }
            $statement = $this->db->prepare(
                'UPDATE hub_question_bank SET question_text = ?, question_type = ?, category = ?, category_id = ?,
                    options_json = ?, correct_answer_json = ?, explanation = ?, points = ?, tags = ?,
                    display_order = COALESCE(?, display_order), active = 1, updated_by_user_id = ? WHERE id = ?'
            );
            $statement->execute([...$values, $displayOrder, $actor['id'], $questionId]);
        }
        return $this->adminQuestion($questionId);
    }

    public function archiveQuestion(int $questionId, array $actor): void
    {
        $blocking = $this->db->prepare(
            "SELECT t.title FROM hub_tests t
             JOIN hub_test_questions tq ON tq.test_id = t.id
             WHERE tq.question_id = ? AND t.status = 'published'
               AND (SELECT COUNT(*) FROM hub_test_questions other
                    JOIN hub_question_bank q2 ON q2.id = other.question_id AND q2.active = 1
                    WHERE other.test_id = t.id) <= 1
             LIMIT 1"
        );
        $blocking->execute([$questionId]);
        $testTitle = $blocking->fetchColumn();
        if ($testTitle !== false) {
            throw new InvalidArgumentException('This is the final active question in published test “' . $testTitle . '”. Unpublish the test first.');
        }
        $statement = $this->db->prepare('UPDATE hub_question_bank SET active = 0, updated_by_user_id = ? WHERE id = ? AND active = 1');
        $statement->execute([$actor['id'], $questionId]);
        if ($statement->rowCount() !== 1) {
            throw new InvalidArgumentException('That question is already archived or does not exist.');
        }
    }

    public function setTestQuestions(int $testId, array $questionIds): array
    {
        $test = $this->test($testId);
        $questionIds = array_values(array_unique(array_filter(array_map('intval', $questionIds), static fn (int $id): bool => $id > 0)));
        if ($test['status'] === 'published' && $questionIds === []) {
            throw new InvalidArgumentException('A published test must contain at least one question.');
        }
        if ($questionIds !== []) {
            $placeholders = implode(',', array_fill(0, count($questionIds), '?'));
            $available = $this->db->prepare("SELECT id FROM hub_question_bank WHERE active = 1 AND id IN ($placeholders)");
            $available->execute($questionIds);
            if (count($available->fetchAll(PDO::FETCH_COLUMN)) !== count($questionIds)) {
                throw new InvalidArgumentException('One or more selected questions are unavailable.');
            }
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM hub_test_questions WHERE test_id = ?')->execute([$testId]);
            $insert = $this->db->prepare('INSERT INTO hub_test_questions (test_id, question_id, display_order) VALUES (?, ?, ?)');
            foreach ($questionIds as $index => $questionId) {
                $insert->execute([$testId, $questionId, ($index + 1) * 10]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->test($testId) + ['question_ids' => $questionIds];
    }

    public function assign(int $testId, array $userIds, ?string $dueAt, array $actor): array
    {
        $test = $this->test($testId);
        if ($test['status'] !== 'published' || $this->questionCount($testId) < 1) {
            throw new InvalidArgumentException('Only a published test with questions can be assigned.');
        }
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if ($userIds === []) {
            throw new InvalidArgumentException('Choose at least one user.');
        }
        $due = $this->normaliseDueAt($dueAt);
        $created = [];
        $repeated = 0;
        $this->db->beginTransaction();
        try {
            $active = $this->db->prepare('SELECT id FROM users WHERE id = ? AND active = 1');
            $previousAssignments = $this->db->prepare(
                'SELECT COUNT(*) FROM hub_test_assignments WHERE test_id = ? AND user_id = ?'
            );
            $insert = $this->db->prepare(
                'INSERT INTO hub_test_assignments (test_id, user_id, due_at, assigned_by_user_id)
                 VALUES (?, ?, ?, ?)'
            );
            foreach ($userIds as $userId) {
                $active->execute([$userId]);
                if (!$active->fetchColumn()) {
                    continue;
                }
                $previousAssignments->execute([$testId, $userId]);
                $previousCount = (int) $previousAssignments->fetchColumn();
                $insert->execute([$testId, $userId, $due, $actor['id']]);
                $created[] = (int) $this->db->lastInsertId();
                if ($previousCount > 0) {
                    $repeated++;
                }
                $dueCopy = $due === null ? '' : ' due ' . $this->displayDue($due);
                $message = $previousCount > 0
                    ? sprintf('You have been assigned another copy of “%s” (assignment %d)%s.', $test['title'], $previousCount + 1, $dueCopy)
                    : sprintf('You have been assigned “%s”%s.', $test['title'], $dueCopy);
                $this->notifications->create(
                    $userId,
                    'test_assigned',
                    'New test assigned',
                    $message,
                    '/tests',
                    (int) $actor['id']
                );
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        if ($created === []) {
            throw new InvalidArgumentException('No assignments were created; the selected accounts may no longer be active.');
        }
        return ['created' => count($created), 'repeated' => $repeated, 'assignment_ids' => $created];
    }

    public function revokeAssignment(int $assignmentId, array $actor): void
    {
        $statement = $this->db->prepare(
            "SELECT a.user_id, a.status, t.title FROM hub_test_assignments a
             JOIN hub_tests t ON t.id = a.test_id WHERE a.id = ?"
        );
        $statement->execute([$assignmentId]);
        $assignment = $statement->fetch();
        if (!$assignment || !in_array($assignment['status'], ['assigned', 'in_progress'], true)) {
            throw new InvalidArgumentException('Only an outstanding assignment can be revoked.');
        }
        $this->db->prepare("UPDATE hub_test_assignments SET status = 'revoked' WHERE id = ?")->execute([$assignmentId]);
        $this->db->prepare(
            "UPDATE hub_test_attempts SET status = 'revoked', submitted_at = UTC_TIMESTAMP(), forced_reason = 'Assignment revoked'
             WHERE assignment_id = ? AND status = 'in_progress'"
        )->execute([$assignmentId]);
        $this->notifications->create((int) $assignment['user_id'], 'test_revoked', 'Test assignment withdrawn', 'Your assignment for “' . $assignment['title'] . '” has been withdrawn.', '/tests', (int) $actor['id']);
    }

    public function clearAssignmentHistory(int $assignmentId, array $actor): array
    {
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                "SELECT a.id, a.user_id, a.due_at, t.title,
                        COALESCE(NULLIF(u.display_name, ''), u.username) AS user_name
                 FROM hub_test_assignments a
                 JOIN hub_tests t ON t.id = a.test_id
                 JOIN users u ON u.id = a.user_id
                 WHERE a.id = ? FOR UPDATE"
            );
            $statement->execute([$assignmentId]);
            $assignment = $statement->fetch();
            if (!$assignment) {
                throw new InvalidArgumentException('That test assignment could not be found.');
            }

            $count = $this->db->prepare('SELECT COUNT(*) FROM hub_test_attempts WHERE assignment_id = ?');
            $count->execute([$assignmentId]);
            $deleted = (int) $count->fetchColumn();
            if ($deleted < 1) {
                throw new InvalidArgumentException('This assignment has no attempt history to clear.');
            }

            // Child answers and integrity events are removed by their attempt foreign-key cascades.
            $this->db->prepare('DELETE FROM hub_test_attempts WHERE assignment_id = ?')->execute([$assignmentId]);
            $this->db->prepare(
                "UPDATE hub_test_assignments
                 SET status = 'assigned', completed_at = NULL,
                     due_at = CASE WHEN due_at IS NOT NULL AND due_at < UTC_TIMESTAMP() THEN NULL ELSE due_at END,
                     assigned_by_user_id = ?, assigned_at = UTC_TIMESTAMP()
                 WHERE id = ?"
            )->execute([(int) $actor['id'], $assignmentId]);

            $this->notifications->create(
                (int) $assignment['user_id'],
                'test_assignment_reset',
                'Test assignment reset',
                sprintf('Your attempt history for “%s” has been cleared and the assignment is ready to begin again.', $assignment['title']),
                '/tests',
                (int) $actor['id']
            );
            $this->db->commit();

            return [
                'assignment_id' => $assignmentId,
                'attempts_deleted' => $deleted,
                'test_title' => (string) $assignment['title'],
                'user_name' => (string) $assignment['user_name'],
            ];
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    public function deleteAttemptResult(int $attemptId, array $actor): array
    {
        if (empty($actor['can_manage_tests'])) {
            throw new InvalidArgumentException('You do not have permission to delete test results.');
        }

        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                "SELECT x.id, x.assignment_id, x.attempt_number, x.status,
                        a.status AS assignment_status, a.user_id, t.title, t.max_attempts,
                        COALESCE(NULLIF(u.display_name, ''), u.username) AS user_name
                 FROM hub_test_attempts x
                 JOIN hub_test_assignments a ON a.id = x.assignment_id
                 JOIN hub_tests t ON t.id = a.test_id
                 JOIN users u ON u.id = a.user_id
                 WHERE x.id = ? FOR UPDATE"
            );
            $statement->execute([$attemptId]);
            $attempt = $statement->fetch();
            if (!$attempt) {
                throw new InvalidArgumentException('That test result could not be found.');
            }
            if ((string) $attempt['status'] === 'in_progress') {
                throw new InvalidArgumentException('An attempt that is still in progress cannot be deleted. Revoke or finish it first.');
            }

            // Answers and integrity events follow the attempt through their
            // foreign-key cascades; no orphaned evidence can remain.
            $this->db->prepare('DELETE FROM hub_test_attempts WHERE id = ?')->execute([$attemptId]);

            // Keep visible attempt numbering compact and ensure a newly freed
            // attempt slot can safely be used again without violating the
            // unique assignment/attempt-number key.
            $remaining = $this->db->prepare(
                'SELECT id FROM hub_test_attempts WHERE assignment_id = ? ORDER BY attempt_number, id'
            );
            $remaining->execute([(int) $attempt['assignment_id']]);
            $remainingIds = array_map('intval', $remaining->fetchAll(PDO::FETCH_COLUMN));
            if ($remainingIds !== []) {
                $this->db->prepare(
                    'UPDATE hub_test_attempts SET attempt_number = attempt_number + 1000 WHERE assignment_id = ?'
                )->execute([(int) $attempt['assignment_id']]);
                $renumber = $this->db->prepare('UPDATE hub_test_attempts SET attempt_number = ? WHERE id = ?');
                foreach ($remainingIds as $index => $remainingId) {
                    $renumber->execute([$index + 1, $remainingId]);
                }
            }

            if ((string) $attempt['assignment_status'] !== 'revoked') {
                $summary = $this->db->prepare(
                    "SELECT COUNT(*) AS attempts,
                            COALESCE(MAX(status = 'in_progress'), 0) AS has_open,
                            COALESCE(MAX(passed = 1), 0) AS has_pass,
                            MAX(submitted_at) AS latest_submission
                     FROM hub_test_attempts WHERE assignment_id = ?"
                );
                $summary->execute([(int) $attempt['assignment_id']]);
                $remainingSummary = $summary->fetch();
                $hasOpen = (bool) ($remainingSummary['has_open'] ?? false);
                $terminal = (bool) ($remainingSummary['has_pass'] ?? false)
                    || (int) ($remainingSummary['attempts'] ?? 0) >= (int) $attempt['max_attempts'];
                $status = $hasOpen ? 'in_progress' : ($terminal ? 'completed' : 'assigned');
                $completedAt = $terminal ? ($remainingSummary['latest_submission'] ?? gmdate('Y-m-d H:i:s')) : null;
                $this->db->prepare(
                    'UPDATE hub_test_assignments SET status = ?, completed_at = ? WHERE id = ?'
                )->execute([$status, $completedAt, (int) $attempt['assignment_id']]);
            }

            $this->db->commit();
            return [
                'attempt_id' => $attemptId,
                'assignment_id' => (int) $attempt['assignment_id'],
                'attempt_number' => (int) $attempt['attempt_number'],
                'remaining_attempts' => count($remainingIds),
                'test_title' => (string) $attempt['title'],
                'user_name' => (string) $attempt['user_name'],
            ];
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    public function progression(int $userId, array $actor): array
    {
        if (empty($actor['can_manage_tests'])) {
            throw new InvalidArgumentException('You do not have permission to view test progression reports.');
        }
        $personStatement = $this->db->prepare(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position, active
             FROM users WHERE id = ? LIMIT 1"
        );
        $personStatement->execute([$userId]);
        $person = $personStatement->fetch();
        if (!$person) {
            throw new InvalidArgumentException('That account could not be found.');
        }
        $person['id'] = (int) $person['id'];
        $person['active'] = (bool) $person['active'];

        $assignments = $this->db->prepare(
            "SELECT a.id, a.test_id, a.status, a.assigned_at, a.due_at, a.completed_at,
                    t.title, t.pass_mark_percent, t.max_attempts
             FROM hub_test_assignments a
             JOIN hub_tests t ON t.id = a.test_id
             WHERE a.user_id = ?
             ORDER BY t.title, a.assigned_at, a.id"
        );
        $assignments->execute([$userId]);
        $assignmentRows = $assignments->fetchAll();

        $tests = [];
        $assignmentLookup = [];
        foreach ($assignmentRows as $assignment) {
            $testId = (int) $assignment['test_id'];
            if (!isset($tests[$testId])) {
                $tests[$testId] = [
                    'id' => $testId,
                    'title' => (string) $assignment['title'],
                    'pass_mark_percent' => (float) $assignment['pass_mark_percent'],
                    'max_attempts' => (int) $assignment['max_attempts'],
                    'assignment_count' => 0,
                    'latest_status' => (string) $assignment['status'],
                    'assigned_label' => $this->reportDate((string) $assignment['assigned_at']),
                    'attempts' => [],
                ];
            }
            $tests[$testId]['assignment_count']++;
            $tests[$testId]['latest_status'] = (string) $assignment['status'];
            $tests[$testId]['assigned_label'] = $this->reportDate((string) $assignment['assigned_at']);
            $assignmentLookup[(int) $assignment['id']] = [
                'test_id' => $testId,
                'sequence' => $tests[$testId]['assignment_count'],
            ];
        }

        $attemptCount = 0;
        $bestPercentage = null;
        if ($assignmentLookup !== []) {
            $placeholders = implode(',', array_fill(0, count($assignmentLookup), '?'));
            $attempts = $this->db->prepare(
                "SELECT id, assignment_id, attempt_number, status, percentage, passed,
                        integrity_status, focus_violations, integrity_events, started_at, submitted_at
                 FROM hub_test_attempts
                 WHERE assignment_id IN ($placeholders)
                 ORDER BY assignment_id, attempt_number"
            );
            $attempts->execute(array_keys($assignmentLookup));
            foreach ($attempts->fetchAll() as $attempt) {
                $lookup = $assignmentLookup[(int) $attempt['assignment_id']];
                $percentage = $attempt['percentage'] === null ? null : (float) $attempt['percentage'];
                $tests[$lookup['test_id']]['attempts'][] = [
                    'id' => (int) $attempt['id'],
                    'assignment_id' => (int) $attempt['assignment_id'],
                    'assignment_sequence' => (int) $lookup['sequence'],
                    'attempt_number' => (int) $attempt['attempt_number'],
                    'status' => (string) $attempt['status'],
                    'percentage' => $percentage,
                    'passed' => $attempt['passed'] === null ? null : (bool) $attempt['passed'],
                    'integrity_status' => (string) $attempt['integrity_status'],
                    'focus_violations' => (int) $attempt['focus_violations'],
                    'integrity_events' => (int) $attempt['integrity_events'],
                    'started_label' => $this->reportDate((string) $attempt['started_at']),
                    'finished_label' => $attempt['submitted_at'] === null ? null : $this->reportDate((string) $attempt['submitted_at']),
                ];
                $attemptCount++;
                if ($percentage !== null && ($bestPercentage === null || $percentage > $bestPercentage)) {
                    $bestPercentage = $percentage;
                }
            }
        }

        $tests = array_values($tests);
        $testsPassed = count(array_filter(
            $tests,
            static fn (array $test): bool => count(array_filter(
                $test['attempts'],
                static fn (array $attempt): bool => $attempt['passed'] === true
            )) > 0
        ));

        return [
            'person' => $person,
            'tests' => $tests,
            'stats' => [
                'tests_assigned' => count($tests),
                'assignments' => count($assignmentRows),
                'attempts' => $attemptCount,
                'tests_passed' => $testsPassed,
                'best_percentage' => $bestPercentage,
            ],
            'generated_label' => (new DateTimeImmutable('now', new DateTimeZone($this->timezone)))->format('j F Y, H:i'),
        ];
    }

    public function startAssignment(int $assignmentId, int $userId): array
    {
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT a.*, t.title, t.time_limit_minutes, t.questions_per_attempt, t.max_attempts,
                        t.randomize_questions, t.randomize_options, t.status AS test_status
                 FROM hub_test_assignments a JOIN hub_tests t ON t.id = a.test_id
                 WHERE a.id = ? AND a.user_id = ? FOR UPDATE'
            );
            $statement->execute([$assignmentId, $userId]);
            $assignment = $statement->fetch();
            if (!$assignment || $assignment['status'] === 'revoked') {
                throw new InvalidArgumentException('Test assignment not found.');
            }
            if ($assignment['status'] === 'completed') {
                throw new InvalidArgumentException('This assignment has already been completed.');
            }
            if ($assignment['test_status'] !== 'published') {
                throw new InvalidArgumentException('This test is not currently available.');
            }
            if ($assignment['due_at'] !== null && strtotime((string) $assignment['due_at'] . ' UTC') < time()) {
                throw new InvalidArgumentException('The due date for this test has passed. Ask a Test Centre administrator to reassign it.');
            }

            $open = $this->db->prepare(
                "SELECT id, attempt_number, expires_at, session_hash FROM hub_test_attempts
                 WHERE assignment_id = ? AND status = 'in_progress' ORDER BY attempt_number DESC LIMIT 1 FOR UPDATE"
            );
            $open->execute([$assignmentId]);
            $attempt = $open->fetch();
            if ($attempt && strtotime((string) $attempt['expires_at'] . ' UTC') > time()) {
                if (!hash_equals((string) $attempt['session_hash'], $this->sessionHash($userId))) {
                    throw new InvalidArgumentException('This test is already open in another signed-in browser session.');
                }
                $this->db->commit();
                return ['attempt_id' => (int) $attempt['id'], 'resumed' => true];
            }
            if ($attempt) {
                $finished = $this->finishLockedAttempt((int) $attempt['id'], 'expired', 'Time limit reached');
                if (!empty($finished['passed']) || (int) $attempt['attempt_number'] >= (int) $assignment['max_attempts']) {
                    $this->db->commit();
                    return ['attempt_id' => (int) $attempt['id'], 'resumed' => false, 'finished' => true];
                }
            }
            $countStatement = $this->db->prepare('SELECT COUNT(*) FROM hub_test_attempts WHERE assignment_id = ?');
            $countStatement->execute([$assignmentId]);
            $attemptNumber = (int) $countStatement->fetchColumn() + 1;
            if ($attemptNumber > (int) $assignment['max_attempts']) {
                throw new InvalidArgumentException('No attempts remain for this assignment.');
            }

            $questions = $this->sourceQuestions(
                (int) $assignment['test_id'],
                (bool) $assignment['randomize_questions'],
                (int) $assignment['questions_per_attempt']
            );
            if ($questions === []) {
                throw new InvalidArgumentException('This test has no active questions.');
            }
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $expires = $now->modify('+' . (int) $assignment['time_limit_minutes'] . ' minutes');
            $insert = $this->db->prepare(
                'INSERT INTO hub_test_attempts
                    (assignment_id, attempt_number, session_hash, started_at, expires_at, ip_address, user_agent)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $assignmentId, $attemptNumber, $this->sessionHash($userId),
                $now->format('Y-m-d H:i:s'), $expires->format('Y-m-d H:i:s'),
                mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
            ]);
            $attemptId = (int) $this->db->lastInsertId();
            $snapshot = $this->db->prepare(
                'INSERT INTO hub_test_attempt_questions
                    (attempt_id, question_id, display_order, question_text, question_type,
                     options_json, correct_answer_json, points)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($questions as $index => $question) {
                $options = $this->jsonArray($question['options_json']);
                if ((bool) $assignment['randomize_options'] && in_array($question['question_type'], ['single', 'multiple'], true)) {
                    shuffle($options);
                }
                $snapshot->execute([
                    $attemptId, $question['id'], $index + 1, $question['question_text'],
                    $question['question_type'], $options === [] ? null : json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $question['correct_answer_json'], $question['effective_points'],
                ]);
            }
            $this->db->prepare("UPDATE hub_test_assignments SET status = 'in_progress' WHERE id = ?")->execute([$assignmentId]);
            $this->db->commit();
            return ['attempt_id' => $attemptId, 'resumed' => false];
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    public function attempt(int $attemptId, int $userId): array
    {
        $attempt = $this->attemptRow($attemptId, $userId);
        if ($attempt['status'] === 'in_progress' && strtotime($attempt['expires_at'] . ' UTC') <= time()) {
            $this->finishAttempt($attemptId, $userId, 'expired', 'Time limit reached');
            $attempt = $this->attemptRow($attemptId, $userId);
        }
        if ($attempt['status'] !== 'in_progress') {
            return [
                'id' => (int) $attempt['id'],
                'status' => $attempt['status'],
                'finished' => true,
                'result_url' => '/tests/result/' . (int) $attempt['id'],
            ];
        }
        $this->assertAttemptSession($attempt, $userId);
        $questions = $this->db->prepare(
            'SELECT id, display_order, question_text, question_type, options_json, answer_json, points
             FROM hub_test_attempt_questions WHERE attempt_id = ? ORDER BY display_order'
        );
        $questions->execute([$attemptId]);
        $items = $questions->fetchAll();
        foreach ($items as &$question) {
            $question['id'] = (int) $question['id'];
            $question['display_order'] = (int) $question['display_order'];
            $question['points'] = (float) $question['points'];
            $question['options'] = $this->jsonArray($question['options_json']);
            $question['answer'] = $this->jsonArray($question['answer_json']);
            unset($question['options_json'], $question['answer_json']);
        }
        unset($question);
        return [
            'id' => (int) $attempt['id'],
            'assignment_id' => (int) $attempt['assignment_id'],
            'attempt_number' => (int) $attempt['attempt_number'],
            'status' => $attempt['status'],
            'finished' => false,
            'title' => $attempt['title'],
            'instructions' => $attempt['instructions'],
            'started_at' => $this->iso($attempt['started_at']),
            'expires_at' => $this->iso($attempt['expires_at']),
            'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
            'remaining_seconds' => max(0, strtotime($attempt['expires_at'] . ' UTC') - time()),
            'require_fullscreen' => (bool) $attempt['require_fullscreen'],
            'max_focus_violations' => (int) $attempt['max_focus_violations'],
            'focus_violations' => (int) $attempt['focus_violations'],
            'integrity_rules' => $this->attemptIntegrityRules(),
            'questions' => $items,
        ];
    }

    public function saveAnswer(int $attemptId, int $attemptQuestionId, mixed $rawAnswer, int $userId): array
    {
        $attempt = $this->attemptRow($attemptId, $userId);
        if ($attempt['status'] !== 'in_progress') {
            throw new InvalidArgumentException('This attempt is no longer accepting answers.');
        }
        $this->assertAttemptSession($attempt, $userId);
        if (strtotime($attempt['expires_at'] . ' UTC') <= time()) {
            $this->finishAttempt($attemptId, $userId, 'expired', 'Time limit reached');
            throw new InvalidArgumentException('The test time limit has been reached.');
        }
        $questionStatement = $this->db->prepare(
            'SELECT question_type, options_json FROM hub_test_attempt_questions WHERE id = ? AND attempt_id = ?'
        );
        $questionStatement->execute([$attemptQuestionId, $attemptId]);
        $question = $questionStatement->fetch();
        if (!$question) {
            throw new InvalidArgumentException('Question not found in this attempt.');
        }
        $answer = $this->normaliseAnswer($question['question_type'], $question['options_json'], $rawAnswer);
        $this->db->prepare(
            'UPDATE hub_test_attempt_questions SET answer_json = ?, answered_at = UTC_TIMESTAMP()
             WHERE id = ? AND attempt_id = ?'
        )->execute([json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $attemptQuestionId, $attemptId]);
        return ['question_id' => $attemptQuestionId, 'answer' => $answer, 'saved_at' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    public function logEvent(int $attemptId, string $eventType, mixed $details, int $userId): array
    {
        if (!in_array($eventType, self::INTEGRITY_EVENTS, true)) {
            throw new InvalidArgumentException('Unsupported test integrity event.');
        }
        $this->db->beginTransaction();
        try {
            $attempt = $this->lockedAttemptRow($attemptId, $userId);
            if ($attempt['status'] !== 'in_progress') {
                $this->db->commit();
                return ['finished' => true, 'result_url' => '/tests/result/' . $attemptId];
            }
            $this->assertAttemptSession($attempt, $userId);
            $detailsJson = is_array($details)
                ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null;
            if ($detailsJson !== null && strlen($detailsJson) > 4000) {
                $detailsJson = json_encode(['note' => 'Details omitted: too large']);
            }
            $rule = $this->integrityRuleForEvent($eventType);
            $classification = $rule['classification'];
            $focusIncrement = $rule['counts_toward_limit'] ? 1 : 0;
            $this->db->prepare(
                'INSERT INTO hub_test_attempt_events
                    (attempt_id, event_type, classification, counts_toward_limit, details_json)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$attemptId, $eventType, $classification, $focusIncrement, $detailsJson]);
            $currentIntegrity = in_array($attempt['integrity_status'], ['clear', 'review', 'breached'], true)
                ? $attempt['integrity_status']
                : 'clear';
            $nextIntegrity = $classification === 'breach'
                ? 'breached'
                : ($classification === 'review' && $currentIntegrity === 'clear' ? 'review' : $currentIntegrity);
            $this->db->prepare(
                "UPDATE hub_test_attempts SET integrity_events = integrity_events + 1,
                    focus_violations = focus_violations + ?, integrity_status = ?
                 WHERE id = ?"
            )->execute([$focusIncrement, $nextIntegrity, $attemptId]);
            $focus = (int) $attempt['focus_violations'] + $focusIncrement;
            $forced = $rule['auto_submit'] || $focus >= (int) $attempt['max_focus_violations'];
            if ($forced) {
                $this->finishLockedAttempt(
                    $attemptId,
                    'forced',
                    $rule['auto_submit'] ? $rule['name'] . ' triggered automatic submission' : 'Integrity threshold reached'
                );
            }
            $this->db->commit();
            return [
                'focus_violations' => $focus,
                'max_focus_violations' => (int) $attempt['max_focus_violations'],
                'classification' => $classification,
                'integrity_status' => $forced ? 'breached' : $nextIntegrity,
                'forced_submit' => $forced,
                'finished' => $forced,
                'result_url' => $forced ? '/tests/result/' . $attemptId : null,
            ];
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    public function submit(int $attemptId, int $userId): array
    {
        $attempt = $this->attemptRow($attemptId, $userId);
        $expired = $attempt['status'] === 'in_progress' && strtotime($attempt['expires_at'] . ' UTC') <= time();
        return $this->finishAttempt(
            $attemptId,
            $userId,
            $expired ? 'expired' : 'submitted',
            $expired ? 'Time limit reached' : null
        );
    }

    public function result(int $attemptId, array $viewer): array
    {
        $statement = $this->db->prepare(
            "SELECT x.*, a.user_id, a.test_id, t.title, t.pass_mark_percent, t.max_attempts,
                    u.username, u.display_name,
                    (SELECT COUNT(*) FROM hub_test_attempts z WHERE z.assignment_id = a.id) AS attempts_used
             FROM hub_test_attempts x
             JOIN hub_test_assignments a ON a.id = x.assignment_id
             JOIN hub_tests t ON t.id = a.test_id
             JOIN users u ON u.id = a.user_id
             WHERE x.id = ? LIMIT 1"
        );
        $statement->execute([$attemptId]);
        $result = $statement->fetch();
        $viewerIsManager = !empty($viewer['can_manage_tests']);
        if (!$result || ((int) $result['user_id'] !== (int) $viewer['id'] && !$viewerIsManager)) {
            throw new InvalidArgumentException('Test result not found.');
        }
        if ($result['status'] === 'in_progress') {
            if (strtotime((string) $result['expires_at'] . ' UTC') <= time()) {
                $this->finishAttempt($attemptId, (int) $result['user_id'], 'expired', 'Time limit reached', true);
                return $this->result($attemptId, $viewer);
            }
            throw new InvalidArgumentException('This test attempt is still in progress.');
        }
        $events = $this->db->prepare(
            'SELECT event_type, classification, COUNT(*) AS event_count FROM hub_test_attempt_events
             WHERE attempt_id = ? GROUP BY event_type, classification
             ORDER BY FIELD(classification, "breach", "review", "record"), event_count DESC, event_type'
        );
        $events->execute([$attemptId]);
        $eventSummary = $events->fetchAll();
        foreach ($eventSummary as &$event) {
            $event['event_count'] = (int) $event['event_count'];
        }
        unset($event);

        $canReviewAnswers = !empty($viewer['can_review_test_answers']);
        $incorrectQuestions = [];
        if ($canReviewAnswers) {
            $questions = $this->db->prepare(
                'SELECT display_order, question_text, question_type, options_json,
                        correct_answer_json, answer_json, points
                 FROM hub_test_attempt_questions
                 WHERE attempt_id = ? ORDER BY display_order'
            );
            $questions->execute([$attemptId]);
            foreach ($questions->fetchAll() as $question) {
                $answer = $this->jsonArray($question['answer_json']);
                $correct = $this->jsonArray($question['correct_answer_json']);
                if ($this->answerIsCorrect((string) $question['question_type'], $answer, $correct)) {
                    continue;
                }
                $options = $this->jsonArray($question['options_json']);
                $incorrectQuestions[] = [
                    'display_order' => (int) $question['display_order'],
                    'question_text' => (string) $question['question_text'],
                    'question_type' => (string) $question['question_type'],
                    'points' => (float) $question['points'],
                    'given_answers' => $this->answerLabels((string) $question['question_type'], $answer, $options),
                    'correct_answers' => $this->answerLabels((string) $question['question_type'], $correct, $options),
                    'unanswered' => $answer === [],
                ];
            }
        }

        return [
            'id' => (int) $result['id'],
            'assignment_id' => (int) $result['assignment_id'],
            'user_id' => (int) $result['user_id'],
            'user_name' => $result['display_name'] ?: $result['username'],
            'title' => $result['title'],
            'attempt_number' => (int) $result['attempt_number'],
            'attempts_used' => (int) $result['attempts_used'],
            'max_attempts' => (int) $result['max_attempts'],
            'status' => $result['status'],
            'score_points' => (float) $result['score_points'],
            'possible_points' => (float) $result['possible_points'],
            'percentage' => (float) $result['percentage'],
            'pass_mark_percent' => (float) $result['pass_mark_percent'],
            'passed' => (bool) $result['passed'],
            'integrity_status' => $result['integrity_status'],
            'focus_violations' => (int) $result['focus_violations'],
            'integrity_events' => (int) $result['integrity_events'],
            'forced_reason' => $result['forced_reason'],
            'started_at' => $this->iso($result['started_at']),
            'submitted_at' => $this->iso($result['submitted_at']),
            'event_summary' => $eventSummary,
            'viewer_is_manager' => $viewerIsManager,
            'can_review_answers' => $canReviewAnswers,
            'incorrect_questions' => $incorrectQuestions,
        ];
    }

    private function finishAttempt(int $attemptId, int $userId, string $status, ?string $reason, bool $managerOverride = false): array
    {
        $this->db->beginTransaction();
        try {
            $attempt = $this->lockedAttemptRow($attemptId, $userId);
            if ($attempt['status'] !== 'in_progress') {
                $this->db->commit();
                return ['attempt_id' => $attemptId, 'status' => $attempt['status'], 'result_url' => '/tests/result/' . $attemptId];
            }
            if (!$managerOverride) {
                $this->assertAttemptSession($attempt, $userId);
            }
            if ($status === 'submitted' && strtotime($attempt['expires_at'] . ' UTC') <= time()) {
                $status = 'expired';
                $reason = 'Time limit reached';
            }
            $result = $this->finishLockedAttempt($attemptId, $status, $reason);
            $this->db->commit();
            return $result;
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    private function finishLockedAttempt(int $attemptId, string $status, ?string $reason): array
    {
        $attemptStatement = $this->db->prepare(
            'SELECT x.*, a.user_id, a.id AS assignment_id, a.test_id, t.title,
                    t.pass_mark_percent, t.max_attempts
             FROM hub_test_attempts x
             JOIN hub_test_assignments a ON a.id = x.assignment_id
             JOIN hub_tests t ON t.id = a.test_id
             WHERE x.id = ? FOR UPDATE'
        );
        $attemptStatement->execute([$attemptId]);
        $attempt = $attemptStatement->fetch();
        if (!$attempt) {
            throw new InvalidArgumentException('Test attempt not found.');
        }
        if ($attempt['status'] !== 'in_progress') {
            return ['attempt_id' => $attemptId, 'status' => $attempt['status'], 'result_url' => '/tests/result/' . $attemptId];
        }
        $questions = $this->db->prepare(
            'SELECT question_type, correct_answer_json, answer_json, points
             FROM hub_test_attempt_questions WHERE attempt_id = ?'
        );
        $questions->execute([$attemptId]);
        $score = 0.0;
        $possible = 0.0;
        foreach ($questions->fetchAll() as $question) {
            $points = (float) $question['points'];
            $possible += $points;
            if ($this->answerIsCorrect(
                $question['question_type'],
                $this->jsonArray($question['answer_json']),
                $this->jsonArray($question['correct_answer_json'])
            )) {
                $score += $points;
            }
        }
        $percentage = $possible > 0 ? round(($score / $possible) * 100, 2) : 0.0;
        $passed = $percentage >= (float) $attempt['pass_mark_percent'];
        $storedIntegrityStatus = in_array($attempt['integrity_status'], ['clear', 'review', 'breached'], true)
            ? $attempt['integrity_status']
            : ((int) $attempt['integrity_events'] > 0 ? 'review' : 'clear');
        $integrityStatus = $status === 'forced' ? 'breached' : $storedIntegrityStatus;
        $finalStatus = in_array($status, ['submitted', 'expired', 'forced', 'revoked'], true) ? $status : 'submitted';
        $this->db->prepare(
            'UPDATE hub_test_attempts SET status = ?, submitted_at = UTC_TIMESTAMP(), score_points = ?,
                possible_points = ?, percentage = ?, passed = ?, integrity_status = ?, forced_reason = ?
             WHERE id = ?'
        )->execute([$finalStatus, $score, $possible, $percentage, $passed ? 1 : 0, $integrityStatus, $reason, $attemptId]);

        $terminal = $passed || (int) $attempt['attempt_number'] >= (int) $attempt['max_attempts'];
        $assignmentStatus = $terminal ? 'completed' : 'assigned';
        $this->db->prepare(
            'UPDATE hub_test_assignments SET status = ?, completed_at = ? WHERE id = ?'
        )->execute([$assignmentStatus, $terminal ? gmdate('Y-m-d H:i:s') : null, $attempt['assignment_id']]);

        $this->notifications->create(
            (int) $attempt['user_id'],
            'test_result',
            $passed ? 'Test passed' : 'Test completed',
            sprintf('Your result for “%s” is %s%% — %s.', $attempt['title'], $this->number($percentage), $passed ? 'passed' : ($terminal ? 'not passed' : 'another attempt is available')),
            '/tests/result/' . $attemptId
        );
        return [
            'attempt_id' => $attemptId,
            'status' => $finalStatus,
            'percentage' => $percentage,
            'passed' => $passed,
            'result_url' => '/tests/result/' . $attemptId,
        ];
    }

    private function attemptRow(int $attemptId, int $userId): array
    {
        $statement = $this->db->prepare(
            'SELECT x.*, a.user_id, t.title, t.instructions, t.require_fullscreen, t.max_focus_violations
             FROM hub_test_attempts x
             JOIN hub_test_assignments a ON a.id = x.assignment_id
             JOIN hub_tests t ON t.id = a.test_id
             WHERE x.id = ? AND a.user_id = ? LIMIT 1'
        );
        $statement->execute([$attemptId, $userId]);
        $attempt = $statement->fetch();
        if (!$attempt) {
            throw new InvalidArgumentException('Test attempt not found.');
        }
        return $attempt;
    }

    private function lockedAttemptRow(int $attemptId, int $userId): array
    {
        $statement = $this->db->prepare(
            'SELECT x.*, a.user_id, t.max_focus_violations
             FROM hub_test_attempts x
             JOIN hub_test_assignments a ON a.id = x.assignment_id
             JOIN hub_tests t ON t.id = a.test_id
             WHERE x.id = ? AND a.user_id = ? FOR UPDATE'
        );
        $statement->execute([$attemptId, $userId]);
        $attempt = $statement->fetch();
        if (!$attempt) {
            throw new InvalidArgumentException('Test attempt not found.');
        }
        return $attempt;
    }

    /** @return array{name:string, classification:string, counts_toward_limit:bool, auto_submit:bool} */
    private function integrityRuleForEvent(string $eventType): array
    {
        $statement = $this->db->prepare(
            'SELECT name, classification, counts_toward_limit, auto_submit
             FROM hub_test_integrity_rules WHERE event_type = ? LIMIT 1'
        );
        $statement->execute([$eventType]);
        $rule = $statement->fetch();
        if (!$rule) {
            return [
                'name' => ucwords(str_replace('_', ' ', $eventType)),
                'classification' => 'review',
                'counts_toward_limit' => in_array($eventType, self::FOCUS_EVENTS, true),
                'auto_submit' => false,
            ];
        }
        $classification = in_array($rule['classification'], ['record', 'review', 'breach'], true)
            ? $rule['classification']
            : 'review';
        return [
            'name' => (string) $rule['name'],
            'classification' => $classification,
            'counts_toward_limit' => $classification !== 'record' && (bool) $rule['counts_toward_limit'],
            'auto_submit' => $classification === 'breach' && (bool) $rule['auto_submit'],
        ];
    }

    /** @return array<string, array{classification:string, counts_toward_limit:bool, auto_submit:bool}> */
    private function attemptIntegrityRules(): array
    {
        $policies = [];
        foreach ($this->integrityRules() as $rule) {
            $policies[(string) $rule['event_type']] = [
                'classification' => (string) $rule['classification'],
                'counts_toward_limit' => (bool) $rule['counts_toward_limit'],
                'auto_submit' => (bool) $rule['auto_submit'],
            ];
        }
        return $policies;
    }

    private function sourceQuestions(int $testId, bool $random, int $limit): array
    {
        $sql = "SELECT q.id, q.question_text, q.question_type, q.options_json,
                       q.correct_answer_json, COALESCE(tq.points_override, q.points) AS effective_points
                FROM hub_test_questions tq JOIN hub_question_bank q ON q.id = tq.question_id
                WHERE tq.test_id = ? AND q.active = 1
                ORDER BY " . ($random ? 'RAND()' : 'tq.display_order, q.id');
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }
        $statement = $this->db->prepare($sql);
        $statement->execute([$testId]);
        return $statement->fetchAll();
    }

    private function normaliseAnswer(string $type, ?string $optionsJson, mixed $rawAnswer): array
    {
        $answer = is_array($rawAnswer) ? array_values($rawAnswer) : [$rawAnswer];
        if ($type === 'text') {
            $value = mb_substr(trim((string) ($answer[0] ?? '')), 0, 2000);
            return $value === '' ? [] : [$value];
        }
        $answer = array_values(array_unique(array_map('strval', $answer)));
        if ($answer === []) {
            return [];
        }
        $valid = array_column($this->jsonArray($optionsJson), 'key');
        if ($answer === [] || array_diff($answer, $valid) !== []) {
            throw new InvalidArgumentException('Choose a valid answer.');
        }
        if (in_array($type, ['single', 'true_false'], true) && count($answer) !== 1) {
            throw new InvalidArgumentException('Choose one answer.');
        }
        sort($answer, SORT_STRING);
        return $answer;
    }

    private function answerIsCorrect(string $type, array $answer, array $correct): bool
    {
        if ($answer === []) {
            return false;
        }
        if ($type === 'text') {
            $given = $this->normalisedText((string) ($answer[0] ?? ''));
            foreach ($correct as $accepted) {
                if ($given !== '' && hash_equals($this->normalisedText((string) $accepted), $given)) {
                    return true;
                }
            }
            return false;
        }
        $answer = array_map('strval', $answer);
        $correct = array_map('strval', $correct);
        sort($answer, SORT_STRING);
        sort($correct, SORT_STRING);
        return $answer === $correct;
    }

    private function answerLabels(string $type, array $answers, array $options): array
    {
        if ($type === 'text') {
            return array_values(array_map('strval', $answers));
        }
        $labels = [];
        foreach ($options as $option) {
            if (is_array($option) && array_key_exists('key', $option)) {
                $labels[(string) $option['key']] = (string) ($option['text'] ?? $option['key']);
            }
        }
        return array_values(array_map(
            static fn (mixed $answer): string => $labels[(string) $answer]
                ?? ucfirst(str_replace('_', ' ', (string) $answer)),
            $answers
        ));
    }

    private function expireUserAttempts(int $userId): void
    {
        $statement = $this->db->prepare(
            "SELECT x.id FROM hub_test_attempts x
             JOIN hub_test_assignments a ON a.id = x.assignment_id
             WHERE a.user_id = ? AND x.status = 'in_progress' AND x.expires_at <= UTC_TIMESTAMP()"
        );
        $statement->execute([$userId]);
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $attemptId) {
            $this->finishAttempt((int) $attemptId, $userId, 'expired', 'Time limit reached', true);
        }
    }

    private function test(int $testId): array
    {
        $statement = $this->db->prepare('SELECT * FROM hub_tests WHERE id = ? LIMIT 1');
        $statement->execute([$testId]);
        $test = $statement->fetch();
        if (!$test) {
            throw new InvalidArgumentException('Test not found.');
        }
        return $this->normaliseTest($test);
    }

    private function normaliseTest(array $test): array
    {
        foreach (['id', 'time_limit_minutes', 'questions_per_attempt', 'max_attempts', 'max_focus_violations'] as $field) {
            $test[$field] = (int) $test[$field];
        }
        $test['pass_mark_percent'] = (float) $test['pass_mark_percent'];
        foreach (['randomize_questions', 'randomize_options', 'require_fullscreen'] as $field) {
            $test[$field] = (bool) $test[$field];
        }
        return $test;
    }

    private function adminQuestion(int $questionId): array
    {
        $statement = $this->db->prepare(
            "SELECT q.*, COALESCE(c.name, q.category, 'General') AS resolved_category,
                    (SELECT COUNT(*) FROM hub_test_questions tq WHERE tq.question_id = q.id) AS test_count
             FROM hub_question_bank q
             LEFT JOIN hub_question_categories c ON c.id = q.category_id
             WHERE q.id = ? LIMIT 1"
        );
        $statement->execute([$questionId]);
        $question = $statement->fetch();
        if (!$question) {
            throw new InvalidArgumentException('Question not found.');
        }
        return $this->normaliseAdminQuestion($question);
    }

    private function normaliseAdminQuestion(array $question): array
    {
        $question['id'] = (int) $question['id'];
        $question['category'] = trim((string) ($question['resolved_category'] ?? $question['category'] ?? '')) ?: 'General';
        $question['category_id'] = empty($question['category_id']) ? null : (int) $question['category_id'];
        $question['display_order'] = (int) ($question['display_order'] ?? 0);
        $question['points'] = (float) $question['points'];
        $question['active'] = (bool) $question['active'];
        $question['test_count'] = (int) ($question['test_count'] ?? 0);
        $question['options'] = $this->jsonArray($question['options_json'] ?? null);
        $question['correct_answers'] = $this->jsonArray($question['correct_answer_json'] ?? null);
        unset($question['options_json'], $question['correct_answer_json'], $question['resolved_category']);
        return $question;
    }

    private function questionIds(int $testId): array
    {
        $statement = $this->db->prepare('SELECT question_id FROM hub_test_questions WHERE test_id = ? ORDER BY display_order, question_id');
        $statement->execute([$testId]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function questionCount(int $testId): int
    {
        $statement = $this->db->prepare(
            'SELECT COUNT(*) FROM hub_test_questions tq
             JOIN hub_question_bank q ON q.id = tq.question_id AND q.active = 1 WHERE tq.test_id = ?'
        );
        $statement->execute([$testId]);
        return (int) $statement->fetchColumn();
    }

    private function assertTest(int $testId): void
    {
        $this->test($testId);
    }

    private function assertQuestion(int $questionId): void
    {
        $statement = $this->db->prepare('SELECT COUNT(*) FROM hub_question_bank WHERE id = ?');
        $statement->execute([$questionId]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new InvalidArgumentException('Question not found.');
        }
    }

    private function questionCategoryName(string $rawName): string
    {
        $name = preg_replace('/\s+/u', ' ', trim($rawName)) ?? '';
        $name = mb_substr($name, 0, 120);
        if ($name === '') {
            throw new InvalidArgumentException('Give the category a name.');
        }
        return $name;
    }

    private function assertAttemptSession(array $attempt, int $userId): void
    {
        if (!hash_equals((string) $attempt['session_hash'], $this->sessionHash($userId))) {
            throw new InvalidArgumentException('This attempt belongs to another signed-in browser session.');
        }
    }

    private function sessionHash(int $userId): string
    {
        return hash('sha256', session_id() . '|' . $userId . '|erc-hub-test');
    }

    private function normaliseDueAt(?string $dueAt): ?string
    {
        if ($dueAt === null || trim($dueAt) === '') {
            return null;
        }
        $local = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', trim($dueAt), new DateTimeZone($this->timezone));
        $errors = DateTimeImmutable::getLastErrors();
        if (!$local || (is_array($errors) && ($errors['warning_count'] || $errors['error_count']))) {
            throw new InvalidArgumentException('Choose a valid due date and time.');
        }
        if ($local->getTimestamp() <= time()) {
            throw new InvalidArgumentException('The due date must be in the future.');
        }
        return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function displayDue(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($this->timezone))
            ->format('j M Y \a\t H:i');
    }

    private function reportDate(string $utc): string
    {
        if ($utc === '') {
            return '';
        }
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($this->timezone))
            ->format('j M Y, H:i');
    }

    private function jsonArray(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? array_values($decoded) : [];
    }

    private function integer(mixed $value, int $min, int $max, string $message): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if ($integer === false || $integer < $min || $integer > $max) {
            throw new InvalidArgumentException($message);
        }
        return (int) $integer;
    }

    private function bool(mixed $value): int
    {
        return filter_var($value, FILTER_VALIDATE_BOOL) ? 1 : 0;
    }

    private function nullableText(mixed $value, int $length): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : mb_substr($value, 0, $length);
    }

    private function normalisedText(string $value): string
    {
        $value = mb_strtolower(trim($value));
        return preg_replace('/\s+/u', ' ', $value) ?? $value;
    }

    private function iso(?string $value): ?string
    {
        return $value === null ? null : str_replace(' ', 'T', $value) . 'Z';
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
