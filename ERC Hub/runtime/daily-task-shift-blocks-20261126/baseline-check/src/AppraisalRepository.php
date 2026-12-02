<?php

declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class AppraisalRepository
{
    private const STATUSES = ['draft', 'shared', 'acknowledged', 'finalised', 'archived'];
    private const OBJECTIVE_STATUSES = ['planned', 'in_progress', 'completed', 'deferred'];
    private const REMINDER_OFFSETS = [20160, 10080, 4320, 1440, 60];
    private const INTERVIEW_TYPES = ['single', 'multiple', 'true_false', 'text'];

    private readonly DateTimeZone $timezone;

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationRepository $notifications,
        string $timezone = 'Europe/London'
    ) {
        $this->timezone = new DateTimeZone($timezone);
    }

    public function overview(array $actor, ?int $year = null, string $view = 'auto'): array
    {
        $year = $this->normaliseYear($year);
        $canManage = !empty($actor['can_manage_appraisals']);
        if (!in_array($view, ['auto', 'mine', 'all'], true)) {
            throw new InvalidArgumentException('Choose a valid appraisal view.');
        }
        if ($view === 'all' && !$canManage) {
            throw new RuntimeException('You do not have permission to view all appraisals.');
        }
        $view = $view === 'auto' ? ($canManage ? 'all' : 'mine') : $view;
        $conditions = ['a.period_start <= ?', 'a.period_end >= ?'];
        $parameters = [sprintf('%04d-12-31', $year), sprintf('%04d-01-01', $year)];
        if ($view === 'mine') {
            $conditions[] = 'a.subject_user_id = ?';
            $parameters[] = (int) ($actor['id'] ?? 0);
        }
        if (!$canManage) $conditions[] = "a.status IN ('shared', 'acknowledged', 'finalised')";

        $statement = $this->db->prepare(
            "SELECT a.id, a.subject_user_id, a.subject_name, a.subject_username, a.subject_position,
                    a.reviewer_user_id, a.reviewer_name, a.period_start, a.period_end,
                    DATE_FORMAT(a.meeting_at, '%Y-%m-%dT%H:%i:%sZ') AS meeting_at,
                    a.status, a.overall_grade_code, a.overall_grade_name,
                    COALESCE(subject_user.avatar_colour, '') AS subject_avatar_colour,
                    a.overall_grade_colour, a.overall_grade_score,
                    DATE_FORMAT(a.employee_acknowledged_at, '%Y-%m-%dT%H:%i:%sZ') AS employee_acknowledged_at,
                    DATE_FORMAT(a.shared_at, '%Y-%m-%dT%H:%i:%sZ') AS shared_at,
                    DATE_FORMAT(a.finalised_at, '%Y-%m-%dT%H:%i:%sZ') AS finalised_at,
                    DATE_FORMAT(a.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(a.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    (SELECT COUNT(*) FROM hub_appraisal_objectives objective WHERE objective.appraisal_id = a.id) AS objective_count,
                    (SELECT COUNT(*) FROM hub_appraisal_ratings rating WHERE rating.appraisal_id = a.id AND rating.grade_id IS NOT NULL) AS rated_count
             FROM hub_appraisals a
             LEFT JOIN users subject_user ON subject_user.id = a.subject_user_id
             WHERE " . implode(' AND ', $conditions) . "
             ORDER BY FIELD(a.status, 'shared', 'acknowledged', 'draft', 'finalised', 'archived'),
                      a.period_end DESC, a.updated_at DESC, a.id DESC
             LIMIT 500"
        );
        $statement->execute($parameters);
        $records = array_map([$this, 'normaliseSummary'], $statement->fetchAll());

        $stats = [
            'total' => count($records),
            'draft' => 0,
            'awaiting_employee' => 0,
            'acknowledged' => 0,
            'finalised' => 0,
        ];
        foreach ($records as $record) {
            if ($record['status'] === 'draft') {
                $stats['draft']++;
            } elseif ($record['status'] === 'shared') {
                $stats['awaiting_employee']++;
            } elseif ($record['status'] === 'acknowledged') {
                $stats['acknowledged']++;
            } elseif ($record['status'] === 'finalised') {
                $stats['finalised']++;
            }
        }

        return [
            'year' => $year,
            'years' => $this->availableYears($actor, $year, $view),
            'view' => $view,
            'records' => $records,
            'stats' => $stats,
            'can_manage' => $canManage,
            'people' => $canManage ? $this->activePeople() : [],
            'grades' => $canManage ? $this->grades(true) : [],
            'criteria' => $canManage ? $this->criteria(true) : [],
            'interview_categories' => $canManage ? $this->interviewCategories() : [],
            'interview_bank' => $canManage ? $this->interviewBank() : [],
            'objective_statuses' => self::OBJECTIVE_STATUSES,
        ];
    }

    public function detail(int $appraisalId, array $actor): array
    {
        $appraisal = $this->appraisal($appraisalId);
        $this->assertCanView($appraisal, $actor);
        $canManage = !empty($actor['can_manage_appraisals']);

        $ratingStatement = $this->db->prepare(
            'SELECT id, criterion_id, grade_id, criterion_name, criterion_description,
                    grade_code, grade_name, grade_colour, grade_score, manager_comment, display_order
             FROM hub_appraisal_ratings
             WHERE appraisal_id = ?
             ORDER BY display_order, id'
        );
        $ratingStatement->execute([$appraisalId]);
        $ratings = $ratingStatement->fetchAll();
        foreach ($ratings as &$rating) {
            $rating['id'] = (int) $rating['id'];
            $rating['criterion_id'] = $rating['criterion_id'] === null ? null : (int) $rating['criterion_id'];
            $rating['grade_id'] = $rating['grade_id'] === null ? null : (int) $rating['grade_id'];
            $rating['grade_score'] = $rating['grade_score'] === null ? null : (float) $rating['grade_score'];
            $rating['display_order'] = (int) $rating['display_order'];
        }
        unset($rating);

        $objectiveStatement = $this->db->prepare(
            "SELECT id, title, description, success_measure, due_date, status, employee_update, display_order,
                    DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at
             FROM hub_appraisal_objectives
             WHERE appraisal_id = ?
             ORDER BY display_order, id"
        );
        $objectiveStatement->execute([$appraisalId]);
        $objectives = $objectiveStatement->fetchAll();
        foreach ($objectives as &$objective) {
            $objective['id'] = (int) $objective['id'];
            $objective['display_order'] = (int) $objective['display_order'];
        }
        unset($objective);

        $eventStatement = $this->db->prepare(
            "SELECT id, actor_user_id, actor_name, event_type, message, old_value, new_value,
                    DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at
             FROM hub_appraisal_events
             WHERE appraisal_id = ?
             ORDER BY created_at, id"
        );
        $eventStatement->execute([$appraisalId]);
        $events = $eventStatement->fetchAll();
        foreach ($events as &$event) {
            $event['id'] = (int) $event['id'];
            $event['actor_user_id'] = $event['actor_user_id'] === null ? null : (int) $event['actor_user_id'];
        }
        unset($event);

        $canPrepare = $canManage && (int) ($appraisal['reviewer_user_id'] ?? 0) === (int) ($actor['id'] ?? 0);
        $preparation = [];
        if ($canPrepare) {
            $preparationStatement = $this->db->prepare(
                'SELECT id, dialogue, possible_answer, display_order
                 FROM hub_appraisal_preparation_items WHERE appraisal_id = ?
                 ORDER BY display_order, id'
            );
            $preparationStatement->execute([$appraisalId]);
            $preparation = $preparationStatement->fetchAll();
            foreach ($preparation as &$item) {
                $item['id'] = (int) $item['id'];
                $item['display_order'] = (int) $item['display_order'];
            }
            unset($item);
        }

        $interviewQuestions = [];
        if ($canPrepare) {
            $questionStatement = $this->db->prepare(
                'SELECT id, bank_question_id, prompt, answer_type, options_json, response_json, display_order
                 FROM hub_appraisal_interview_items WHERE appraisal_id = ? ORDER BY display_order, id'
            );
            $questionStatement->execute([$appraisalId]);
            foreach ($questionStatement->fetchAll() as $row) {
                $row['id'] = (int) $row['id'];
                $row['bank_question_id'] = $row['bank_question_id'] === null ? null : (int) $row['bank_question_id'];
                $row['display_order'] = (int) $row['display_order'];
                $row['options'] = $this->decodeStringList((string) $row['options_json']);
                $row['response'] = $row['response_json'] === null ? null : json_decode((string) $row['response_json'], true);
                unset($row['options_json'], $row['response_json']);
                $interviewQuestions[] = $row;
            }
        }

        if (!$canManage) {
            unset($appraisal['private_notes']);
        }

        $isSubject = (int) ($appraisal['subject_user_id'] ?? 0) === (int) ($actor['id'] ?? 0);
        return [
            'appraisal' => $appraisal,
            'ratings' => $ratings,
            'objectives' => $objectives,
            'preparation' => $preparation,
            'interview_questions' => $interviewQuestions,
            'events' => $events,
            'can_manage' => $canManage,
            'can_prepare' => $canPrepare,
            'can_edit' => $canManage && !in_array($appraisal['status'], ['finalised', 'archived'], true),
            'can_respond' => $isSubject && in_array($appraisal['status'], ['shared', 'acknowledged'], true),
            'grades' => $canManage ? $this->grades(true) : [],
            'criteria' => $canManage ? $this->criteria(true) : [],
            'objective_statuses' => self::OBJECTIVE_STATUSES,
        ];
    }

    public function savePreparationAnswer(int $appraisalId, int $itemId, mixed $rawAnswer, array $actor): array
    {
        $this->assertCanManage($actor);
        if (!is_string($rawAnswer)) {
            throw new InvalidArgumentException('Enter a valid possible answer.');
        }
        $answer = $this->text($rawAnswer, 5000, 'possible answer', true);

        $this->db->beginTransaction();
        try {
            $appraisalStatement = $this->db->prepare(
                'SELECT reviewer_user_id, status FROM hub_appraisals WHERE id = ? FOR UPDATE'
            );
            $appraisalStatement->execute([$appraisalId]);
            $appraisal = $appraisalStatement->fetch();
            if (!$appraisal) {
                throw new InvalidArgumentException('That appraisal could not be found.');
            }
            if ((int) $appraisal['reviewer_user_id'] !== (int) ($actor['id'] ?? 0)) {
                throw new InvalidArgumentException('Only the assigned appraiser can edit their meeting preparation.');
            }
            if (!in_array((string) $appraisal['status'], ['draft', 'shared', 'acknowledged'], true)) {
                throw new InvalidArgumentException('Reopen this appraisal before editing its meeting preparation.');
            }

            $itemStatement = $this->db->prepare(
                'SELECT id FROM hub_appraisal_preparation_items WHERE id = ? AND appraisal_id = ? FOR UPDATE'
            );
            $itemStatement->execute([$itemId, $appraisalId]);
            if (!$itemStatement->fetch()) {
                throw new InvalidArgumentException('That conversation prompt no longer exists. Refresh the appraisal.');
            }

            $update = $this->db->prepare(
                'UPDATE hub_appraisal_preparation_items SET possible_answer = ? WHERE id = ? AND appraisal_id = ?'
            );
            $update->execute([$answer === '' ? null : $answer, $itemId, $appraisalId]);
            $this->db->commit();
            return ['id' => $itemId, 'possible_answer' => $answer];
        } catch (Throwable $throwable) {
            $this->db->rollBack();
            throw $throwable;
        }
    }

    public function interviewCategories(): array
    {
        $rows = $this->db->query(
            'SELECT id, name, display_order FROM hub_appraisal_interview_categories ORDER BY display_order, name, id'
        )->fetchAll();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['display_order'] = (int) $row['display_order'];
        }
        unset($row);
        return $rows;
    }

    public function reorderInterviewCategories(array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $ids = $payload['category_ids'] ?? null;
        if (!is_array($ids) || array_values($ids) !== $ids) {
            throw new InvalidArgumentException('Send the complete category order.');
        }
        $this->db->beginTransaction();
        try {
            $existing = array_map('intval', $this->db->query(
                'SELECT id FROM hub_appraisal_interview_categories ORDER BY id FOR UPDATE'
            )->fetchAll(PDO::FETCH_COLUMN));
            $ordered = [];
            foreach ($ids as $id) {
                if (!is_int($id) || $id <= 0) throw new InvalidArgumentException('The category order contains an invalid ID.');
                $ordered[] = $id;
            }
            $sorted = $ordered;
            sort($sorted, SORT_NUMERIC);
            if ($sorted !== $existing) {
                throw new InvalidArgumentException('Categories changed while you were reordering. Refresh and try again.');
            }
            $update = $this->db->prepare('UPDATE hub_appraisal_interview_categories SET display_order = ? WHERE id = ?');
            foreach ($ordered as $index => $id) $update->execute([($index + 1) * 10, $id]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            $this->db->rollBack();
            throw $throwable;
        }
        return $this->interviewCategories();
    }

    public function reorderInterviewBank(array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $groups = $payload['groups'] ?? null;
        if (!is_array($groups) || array_values($groups) !== $groups) {
            throw new InvalidArgumentException('Send the complete interview question order.');
        }
        $this->db->beginTransaction();
        try {
            $existingCategories = array_map('intval', $this->db->query(
                'SELECT id FROM hub_appraisal_interview_categories ORDER BY id FOR UPDATE'
            )->fetchAll(PDO::FETCH_COLUMN));
            $existingQuestions = array_map('intval', $this->db->query(
                'SELECT id FROM hub_appraisal_interview_bank ORDER BY id FOR UPDATE'
            )->fetchAll(PDO::FETCH_COLUMN));
            $categoryIds = [];
            $questionIds = [];
            $uncategorisedCount = 0;
            foreach ($groups as $group) {
                if (!is_array($group) || !array_key_exists('category_id', $group)
                    || !isset($group['question_ids']) || !is_array($group['question_ids'])
                    || array_values($group['question_ids']) !== $group['question_ids']) {
                    throw new InvalidArgumentException('The question order has an invalid category section.');
                }
                $categoryId = $group['category_id'];
                if ($categoryId === null) $uncategorisedCount++;
                elseif (is_int($categoryId) && $categoryId > 0) $categoryIds[] = $categoryId;
                else throw new InvalidArgumentException('The question order contains an invalid category ID.');
                foreach ($group['question_ids'] as $id) {
                    if (!is_int($id) || $id <= 0) throw new InvalidArgumentException('The question order contains an invalid ID.');
                    $questionIds[] = $id;
                }
            }
            sort($categoryIds, SORT_NUMERIC);
            sort($questionIds, SORT_NUMERIC);
            if ($uncategorisedCount !== 1 || $categoryIds !== $existingCategories || $questionIds !== $existingQuestions) {
                throw new InvalidArgumentException('The interview bank changed while you were reordering. Refresh and try again.');
            }
            $update = $this->db->prepare(
                'UPDATE hub_appraisal_interview_bank SET category_id = ?, display_order = ?
                 WHERE id = ? AND NOT (category_id <=> ? AND display_order = ?)'
            );
            foreach ($groups as $group) {
                foreach ($group['question_ids'] as $index => $id) {
                    $order = ($index + 1) * 10;
                    $update->execute([$group['category_id'], $order, $id, $group['category_id'], $order]);
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            $this->db->rollBack();
            throw $throwable;
        }
        return $this->interviewBank();
    }

    public function saveInterviewCategory(?int $id, array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $name = $this->text($payload['name'] ?? '', 120, 'category');
        if (mb_strtolower($name) === 'uncategorised') {
            throw new InvalidArgumentException('Choose another name; Uncategorised is reserved for questions without a category.');
        }
        $duplicate = $this->db->prepare(
            $id === null
                ? 'SELECT id FROM hub_appraisal_interview_categories WHERE name = ? LIMIT 1'
                : 'SELECT id FROM hub_appraisal_interview_categories WHERE name = ? AND id <> ? LIMIT 1'
        );
        $duplicate->execute($id === null ? [$name] : [$name, $id]);
        if ($duplicate->fetch()) throw new InvalidArgumentException('That interview category already exists.');
        if ($id === null) {
            $order = (int) $this->db->query('SELECT COALESCE(MAX(display_order), 0) + 10 FROM hub_appraisal_interview_categories')->fetchColumn();
            $statement = $this->db->prepare('INSERT INTO hub_appraisal_interview_categories (name, display_order) VALUES (?, ?)');
            $statement->execute([$name, $order]);
        } else {
            $statement = $this->db->prepare('UPDATE hub_appraisal_interview_categories SET name = ? WHERE id = ?');
            $statement->execute([$name, $id]);
            if ($statement->rowCount() === 0) {
                $exists = $this->db->prepare('SELECT id FROM hub_appraisal_interview_categories WHERE id = ?');
                $exists->execute([$id]);
                if (!$exists->fetch()) throw new InvalidArgumentException('That interview category could not be found.');
            }
        }
        return ['categories' => $this->interviewCategories(), 'questions' => $this->interviewBank()];
    }

    public function deleteInterviewCategory(int $id, array $actor): array
    {
        $this->assertCanManage($actor);
        $this->db->beginTransaction();
        try {
            $category = $this->db->prepare('SELECT id FROM hub_appraisal_interview_categories WHERE id = ? FOR UPDATE');
            $category->execute([$id]);
            if (!$category->fetch()) throw new InvalidArgumentException('That interview category could not be found.');
            $this->db->prepare('UPDATE hub_appraisal_interview_bank SET category_id = NULL WHERE category_id = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM hub_appraisal_interview_categories WHERE id = ?')->execute([$id]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            $this->db->rollBack();
            throw $throwable;
        }
        return ['categories' => $this->interviewCategories(), 'questions' => $this->interviewBank()];
    }

    public function interviewBank(): array
    {
        $rows = $this->db->query(
            'SELECT question.id, question.category_id, category.name AS category_name,
                    question.prompt, question.answer_type, question.options_json, question.active, question.display_order
             FROM hub_appraisal_interview_bank question
             LEFT JOIN hub_appraisal_interview_categories category ON category.id = question.category_id
             ORDER BY question.display_order, question.id'
        )->fetchAll();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['category_id'] = $row['category_id'] === null ? null : (int) $row['category_id'];
            $row['category_name'] = $row['category_name'] ?? 'Uncategorised';
            $row['active'] = (bool) $row['active'];
            $row['display_order'] = (int) $row['display_order'];
            $row['options'] = $this->decodeStringList((string) $row['options_json']);
            unset($row['options_json']);
        }
        unset($row);
        return $rows;
    }

    public function saveInterviewBankQuestion(?int $id, array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $prompt = $this->text($payload['prompt'] ?? '', 1000, 'interview question');
        $type = (string) ($payload['answer_type'] ?? 'text');
        if (!in_array($type, self::INTERVIEW_TYPES, true)) {
            throw new InvalidArgumentException('Choose a valid interview question type.');
        }
        $options = $this->normaliseInterviewOptions($type, $payload['options'] ?? []);
        $rawCategoryId = $payload['category_id'] ?? null;
        $categoryId = null;
        if ($rawCategoryId !== null && $rawCategoryId !== '') {
            $categoryId = filter_var($rawCategoryId, FILTER_VALIDATE_INT);
            if ($categoryId === false || $categoryId <= 0) {
                throw new InvalidArgumentException('Choose a valid interview category.');
            }
        }
        $order = filter_var($payload['display_order'] ?? 0, FILTER_VALIDATE_INT);
        if ($order === false || $order < -9999 || $order > 99999) {
            throw new InvalidArgumentException('Choose a valid question order.');
        }
        $this->db->beginTransaction();
        try {
            if ($categoryId !== null) {
                $category = $this->db->prepare('SELECT id FROM hub_appraisal_interview_categories WHERE id = ? FOR UPDATE');
                $category->execute([$categoryId]);
                if (!$category->fetch()) throw new InvalidArgumentException('That interview category no longer exists.');
            }
            if ($id === null) {
                $statement = $this->db->prepare(
                    'INSERT INTO hub_appraisal_interview_bank
                     (category_id, prompt, answer_type, options_json, display_order, created_by_user_id, updated_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $statement->execute([$categoryId, $prompt, $type, json_encode($options), $order, (int) $actor['id'], (int) $actor['id']]);
            } else {
                $statement = $this->db->prepare(
                    'UPDATE hub_appraisal_interview_bank
                     SET category_id = ?, prompt = ?, answer_type = ?, options_json = ?, display_order = ?, updated_by_user_id = ? WHERE id = ?'
                );
                $statement->execute([$categoryId, $prompt, $type, json_encode($options), $order, (int) $actor['id'], $id]);
                if ($statement->rowCount() === 0) {
                    $exists = $this->db->prepare('SELECT id FROM hub_appraisal_interview_bank WHERE id = ?');
                    $exists->execute([$id]);
                    if (!$exists->fetch()) throw new InvalidArgumentException('That interview question could not be found.');
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            $this->db->rollBack();
            throw $throwable;
        }
        return $this->interviewBank();
    }

    public function deleteInterviewBankQuestion(int $id, array $actor): array
    {
        $this->assertCanManage($actor);
        // Appraisal items keep their own wording, choices and answers; the FK becomes NULL.
        $statement = $this->db->prepare('DELETE FROM hub_appraisal_interview_bank WHERE id = ?');
        $statement->execute([$id]);
        if ($statement->rowCount() === 0) {
            throw new InvalidArgumentException('That interview question could not be found.');
        }
        return $this->interviewBank();
    }

    public function saveInterviewResponse(int $appraisalId, int $itemId, mixed $rawResponse, array $actor): array
    {
        $this->assertCanManage($actor);
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT a.reviewer_user_id, a.status, q.id, q.answer_type, q.options_json
                 FROM hub_appraisals a JOIN hub_appraisal_interview_items q ON q.appraisal_id = a.id
                 WHERE a.id = ? AND q.id = ? FOR UPDATE'
            );
            $statement->execute([$appraisalId, $itemId]);
            $row = $statement->fetch();
            if (!$row) throw new InvalidArgumentException('That interview question no longer exists. Refresh the appraisal.');
            if ((int) $row['reviewer_user_id'] !== (int) ($actor['id'] ?? 0)) {
                throw new RuntimeException('Only the assigned appraiser can record interview answers.');
            }
            if (!in_array((string) $row['status'], ['draft', 'shared', 'acknowledged'], true)) {
                throw new InvalidArgumentException('Reopen this appraisal before editing interview answers.');
            }
            $response = $this->normaliseInterviewResponse(
                (string) $row['answer_type'], $this->decodeStringList((string) $row['options_json']), $rawResponse
            );
            $update = $this->db->prepare('UPDATE hub_appraisal_interview_items SET response_json = ? WHERE id = ?');
            $update->execute([$response === null ? null : json_encode($response, JSON_UNESCAPED_UNICODE), $itemId]);
            $this->db->commit();
            return ['id' => $itemId, 'response' => $response];
        } catch (Throwable $throwable) {
            $this->db->rollBack();
            throw $throwable;
        }
    }

    public function save(?int $appraisalId, array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $existing = $appraisalId === null ? null : $this->rawAppraisal($appraisalId);
        if ($existing !== null && in_array((string) $existing['status'], ['finalised', 'archived'], true)) {
            throw new InvalidArgumentException('Reopen this appraisal before editing it.');
        }

        $data = $this->normaliseAppraisalPayload($payload, $existing);
        $actorId = (int) $actor['id'];
        if (array_key_exists('preparation', $payload)
            && $existing !== null && (int) ($existing['reviewer_user_id'] ?? 0) !== $actorId) {
            throw new RuntimeException('Only the assigned appraiser can edit their meeting preparation.');
        }
        if ((array_key_exists('interview_question_ids', $payload) || array_key_exists('retained_interview_item_ids', $payload))
            && $existing !== null && (int) ($existing['reviewer_user_id'] ?? 0) !== $actorId) {
            throw new RuntimeException('Only the assigned appraiser can choose interview questions.');
        }
        $actorName = $this->actorName($actor);
        $resetAcknowledgement = $existing !== null && (string) $existing['status'] === 'acknowledged';

        $this->db->beginTransaction();
        try {
            if ($existing === null) {
                $statement = $this->db->prepare(
                    'INSERT INTO hub_appraisals
                        (subject_user_id, subject_name, subject_username, subject_position,
                         reviewer_user_id, reviewer_name, period_start, period_end, meeting_at, meeting_reminder_offsets,
                         status, overall_grade_id, overall_grade_code, overall_grade_name,
                         overall_grade_colour, overall_grade_score, summary, achievements,
                         development_needs, private_notes, created_by_user_id, updated_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'draft\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $statement->execute([
                    $data['subject']['id'], $data['subject']['name'], $data['subject']['username'], $data['subject']['position'],
                    $actorId, $actorName, $data['period_start'], $data['period_end'], $data['meeting_at'],
                    json_encode($data['meeting_reminder_offsets']),
                    $data['grade']['id'] ?? null, $data['grade']['code'] ?? null, $data['grade']['name'] ?? null,
                    $data['grade']['colour'] ?? null, $data['grade']['score'] ?? null,
                    $data['summary'], $data['achievements'], $data['development_needs'], $data['private_notes'],
                    $actorId, $actorId,
                ]);
                $appraisalId = (int) $this->db->lastInsertId();
                $this->addEvent($appraisalId, $actor, 'created', 'Created the appraisal as a private draft.');
            } else {
                $status = $resetAcknowledgement ? 'shared' : (string) $existing['status'];
                $statement = $this->db->prepare(
                    'UPDATE hub_appraisals
                     SET subject_user_id = ?, subject_name = ?, subject_username = ?, subject_position = ?,
                         period_start = ?, period_end = ?, meeting_at = ?, meeting_reminder_offsets = ?, status = ?,
                         overall_grade_id = ?, overall_grade_code = ?, overall_grade_name = ?,
                         overall_grade_colour = ?, overall_grade_score = ?, summary = ?, achievements = ?,
                         development_needs = ?, private_notes = ?, employee_acknowledged_at = ?,
                         updated_by_user_id = ?, version = version + 1
                     WHERE id = ?'
                );
                $statement->execute([
                    $data['subject']['id'], $data['subject']['name'], $data['subject']['username'], $data['subject']['position'],
                    $data['period_start'], $data['period_end'], $data['meeting_at'],
                    json_encode($data['meeting_reminder_offsets']), $status,
                    $data['grade']['id'] ?? null, $data['grade']['code'] ?? null, $data['grade']['name'] ?? null,
                    $data['grade']['colour'] ?? null, $data['grade']['score'] ?? null,
                    $data['summary'], $data['achievements'], $data['development_needs'], $data['private_notes'],
                    $resetAcknowledgement ? null : $existing['employee_acknowledged_at'],
                    $actorId, $appraisalId,
                ]);
                $this->addEvent($appraisalId, $actor, 'updated', 'Updated the appraisal record.');
                if ($resetAcknowledgement) {
                    $this->addEvent(
                        $appraisalId,
                        $actor,
                        'acknowledgement_reset',
                        'Changed the appraisal after acknowledgement; a fresh acknowledgement is required.'
                    );
                }
            }

            $this->replaceRatings($appraisalId, $data['ratings']);
            $this->replaceObjectives($appraisalId, $data['objectives']);
            if ($data['preparation'] !== null) {
                $this->replacePreparation($appraisalId, $data['preparation']);
            }
            if ($data['interview_question_ids'] !== null) {
                $this->syncInterviewQuestions($appraisalId, $data['interview_question_ids'], $data['retained_interview_item_ids']);
            }
            $this->syncMeetingReminders(
                $appraisalId,
                $data['meeting_at'],
                $data['meeting_reminder_offsets'],
                $data['subject']['id'],
                $existing === null ? $actorId : (int) ($existing['reviewer_user_id'] ?? 0),
                $existing === null ? 'draft' : ($resetAcknowledgement ? 'shared' : (string) $existing['status'])
            );

            if ($resetAcknowledgement && $data['subject']['id'] !== $actorId) {
                $this->notifications->create(
                    $data['subject']['id'],
                    'appraisal_updated',
                    'Your appraisal was updated',
                    $actorName . ' changed your appraisal. Please review and acknowledge the new version.',
                    '/resources/appraisals#appraisal-' . $appraisalId,
                    $actorId
                );
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->detail((int) $appraisalId, $actor);
    }

    public function transition(int $appraisalId, string $action, array $actor): array
    {
        $this->assertCanManage($actor);
        $existing = $this->rawAppraisal($appraisalId);
        $action = strtolower(trim($action));
        $status = (string) $existing['status'];
        $newStatus = $status;
        $message = '';
        $notification = null;

        if ($action === 'share') {
            if (!in_array($status, ['draft', 'shared'], true)) {
                throw new InvalidArgumentException('Only a draft appraisal can be shared.');
            }
            $this->assertReadyToShare($appraisalId, $existing);
            $newStatus = 'shared';
            $message = $status === 'shared' ? 'Shared the appraisal with the employee again.' : 'Shared the appraisal with the employee.';
            $notification = ['appraisal_shared', 'Your appraisal is ready', 'Review the appraisal, add your comments and acknowledge it.'];
        } elseif ($action === 'finalise') {
            if ($status !== 'acknowledged') {
                throw new InvalidArgumentException('The employee must acknowledge the appraisal before it can be finalised.');
            }
            $newStatus = 'finalised';
            $message = 'Finalised the acknowledged appraisal.';
            $notification = ['appraisal_finalised', 'Your appraisal was finalised', 'The completed appraisal is now part of your appraisal history.'];
        } elseif ($action === 'reopen') {
            if ($status !== 'finalised') {
                throw new InvalidArgumentException('Only a finalised appraisal can be reopened.');
            }
            $newStatus = 'shared';
            $message = 'Reopened the appraisal; a fresh acknowledgement is required.';
            $notification = ['appraisal_reopened', 'Your appraisal was reopened', 'Please review the updated appraisal and acknowledge it again.'];
        } elseif ($action === 'archive') {
            if ($status === 'archived') {
                throw new InvalidArgumentException('That appraisal is already archived.');
            }
            $newStatus = 'archived';
            $message = 'Archived the appraisal.';
        } elseif ($action === 'restore') {
            if ($status !== 'archived') {
                throw new InvalidArgumentException('Only an archived appraisal can be restored.');
            }
            $newStatus = 'draft';
            $message = 'Restored the appraisal as a private draft.';
        } else {
            throw new InvalidArgumentException('Choose a valid appraisal action.');
        }

        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                "UPDATE hub_appraisals
                 SET status = ?,
                     shared_at = CASE WHEN ? = 'shared' THEN COALESCE(shared_at, UTC_TIMESTAMP()) ELSE shared_at END,
                     finalised_at = CASE WHEN ? = 'finalised' THEN UTC_TIMESTAMP() WHEN ? = 'shared' THEN NULL ELSE finalised_at END,
                     archived_at = CASE WHEN ? = 'archived' THEN UTC_TIMESTAMP() WHEN ? = 'draft' THEN NULL ELSE archived_at END,
                     employee_acknowledged_at = CASE WHEN ? IN ('shared', 'draft') THEN NULL ELSE employee_acknowledged_at END,
                     updated_by_user_id = ?, version = version + 1
                 WHERE id = ?"
            );
            $statement->execute([
                $newStatus, $newStatus, $newStatus, $newStatus, $newStatus, $newStatus,
                $newStatus, (int) $actor['id'], $appraisalId,
            ]);
            $this->addEvent($appraisalId, $actor, $action, $message, $status, $newStatus);
            $this->syncMeetingReminders(
                $appraisalId,
                $existing['meeting_at'] === null ? null : (string) $existing['meeting_at'],
                $this->decodeReminderOffsets((string) ($existing['meeting_reminder_offsets'] ?? '[]')),
                (int) ($existing['subject_user_id'] ?? 0),
                (int) ($existing['reviewer_user_id'] ?? 0),
                $newStatus
            );
            if ($notification !== null) {
                $subjectId = (int) ($existing['subject_user_id'] ?? 0);
                if ($subjectId > 0 && $subjectId !== (int) $actor['id']) {
                    $this->notifications->create(
                        $subjectId,
                        $notification[0],
                        $notification[1],
                        $notification[2],
                        '/resources/appraisals#appraisal-' . $appraisalId,
                        (int) $actor['id']
                    );
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->detail($appraisalId, $actor);
    }

    public function respond(int $appraisalId, array $payload, array $actor): array
    {
        $existing = $this->rawAppraisal($appraisalId);
        if ((int) ($existing['subject_user_id'] ?? 0) !== (int) ($actor['id'] ?? 0)) {
            throw new RuntimeException('Only the employee named on this appraisal can respond to it.');
        }
        if (!in_array((string) $existing['status'], ['shared', 'acknowledged'], true)) {
            throw new InvalidArgumentException('This appraisal is not currently awaiting an employee response.');
        }
        $comment = $this->text($payload['comment'] ?? '', 10000, 'employee comment', true);
        $acknowledge = filter_var($payload['acknowledge'] ?? false, FILTER_VALIDATE_BOOL);
        if ($comment === '' && !$acknowledge) {
            throw new InvalidArgumentException('Add a comment or confirm that you acknowledge the appraisal.');
        }

        $oldStatus = (string) $existing['status'];
        $newStatus = $acknowledge ? 'acknowledged' : 'shared';
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'UPDATE hub_appraisals
                 SET employee_comment = ?, employee_responded_at = UTC_TIMESTAMP(),
                     employee_acknowledged_at = ?, status = ?, updated_by_user_id = ?, version = version + 1
                 WHERE id = ?'
            );
            $statement->execute([
                $comment ?: null,
                $acknowledge ? gmdate('Y-m-d H:i:s') : null,
                $newStatus,
                (int) $actor['id'],
                $appraisalId,
            ]);
            $this->addEvent(
                $appraisalId,
                $actor,
                $acknowledge ? 'acknowledged' : 'employee_comment',
                $acknowledge ? 'Reviewed and acknowledged the appraisal.' : 'Added or updated the employee comment.',
                $oldStatus,
                $newStatus
            );
            $reviewerId = (int) ($existing['reviewer_user_id'] ?? 0);
            if ($reviewerId > 0 && $reviewerId !== (int) $actor['id']) {
                $this->notifications->create(
                    $reviewerId,
                    $acknowledge ? 'appraisal_acknowledged' : 'appraisal_response',
                    $acknowledge ? 'Appraisal acknowledged' : 'New appraisal response',
                    $this->actorName($actor) . ($acknowledge ? ' acknowledged their appraisal.' : ' added a comment to their appraisal.'),
                    '/resources/appraisals#appraisal-' . $appraisalId,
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

        return $this->detail($appraisalId, $actor);
    }

    public function saveGrade(?int $gradeId, array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $code = mb_strtoupper(trim((string) ($payload['code'] ?? '')));
        if (!preg_match('/^[A-Z0-9][A-Z0-9 _+-]{0,11}$/D', $code)) {
            throw new InvalidArgumentException('Use a grade code of up to 12 letters, numbers, + or - characters.');
        }
        $name = $this->text($payload['name'] ?? '', 80, 'grade name');
        $description = $this->text($payload['description'] ?? '', 500, 'grade description', true);
        $score = filter_var($payload['score'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($score === false || $score < 0 || $score > 100) {
            throw new InvalidArgumentException('Enter a grade score between 0 and 100.');
        }
        $colour = $this->colour((string) ($payload['colour'] ?? ''));
        $order = max(-999, min(9999, (int) ($payload['display_order'] ?? 0)));
        $active = !array_key_exists('active', $payload) || filter_var($payload['active'], FILTER_VALIDATE_BOOL);

        $duplicate = $this->db->prepare('SELECT id FROM hub_appraisal_grades WHERE code = ? AND id <> ? LIMIT 1');
        $duplicate->execute([$code, $gradeId ?? 0]);
        if ($duplicate->fetchColumn() !== false) {
            throw new InvalidArgumentException('That grade code already exists.');
        }

        if ($gradeId === null) {
            $statement = $this->db->prepare(
                'INSERT INTO hub_appraisal_grades
                    (code, name, description, score, colour, display_order, active, created_by_user_id, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([$code, $name, $description ?: null, $score, $colour, $order, $active ? 1 : 0, (int) $actor['id'], (int) $actor['id']]);
        } else {
            $this->grade($gradeId, true);
            if (!$active) {
                $this->assertFrameworkCanDeactivate('grade', $gradeId);
            }
            $statement = $this->db->prepare(
                'UPDATE hub_appraisal_grades
                 SET code = ?, name = ?, description = ?, score = ?, colour = ?, display_order = ?, active = ?, updated_by_user_id = ?
                 WHERE id = ?'
            );
            $statement->execute([$code, $name, $description ?: null, $score, $colour, $order, $active ? 1 : 0, (int) $actor['id'], $gradeId]);
        }
        return $this->framework();
    }

    public function setGradeActive(int $gradeId, bool $active, array $actor): array
    {
        $this->assertCanManage($actor);
        $this->grade($gradeId, true);
        if (!$active) {
            $this->assertFrameworkCanDeactivate('grade', $gradeId);
        }
        $statement = $this->db->prepare('UPDATE hub_appraisal_grades SET active = ?, updated_by_user_id = ? WHERE id = ?');
        $statement->execute([$active ? 1 : 0, (int) $actor['id'], $gradeId]);
        return $this->framework();
    }

    public function saveCriterion(?int $criterionId, array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $name = $this->text($payload['name'] ?? '', 120, 'criterion name');
        $description = $this->text($payload['description'] ?? '', 1000, 'criterion description', true);
        $order = max(-999, min(9999, (int) ($payload['display_order'] ?? 0)));
        $active = !array_key_exists('active', $payload) || filter_var($payload['active'], FILTER_VALIDATE_BOOL);

        if ($criterionId === null) {
            $statement = $this->db->prepare(
                'INSERT INTO hub_appraisal_criteria
                    (name, description, display_order, active, created_by_user_id, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([$name, $description ?: null, $order, $active ? 1 : 0, (int) $actor['id'], (int) $actor['id']]);
        } else {
            $this->criterion($criterionId, true);
            if (!$active) {
                $this->assertFrameworkCanDeactivate('criterion', $criterionId);
            }
            $statement = $this->db->prepare(
                'UPDATE hub_appraisal_criteria
                 SET name = ?, description = ?, display_order = ?, active = ?, updated_by_user_id = ?
                 WHERE id = ?'
            );
            $statement->execute([$name, $description ?: null, $order, $active ? 1 : 0, (int) $actor['id'], $criterionId]);
        }
        return $this->framework();
    }

    public function setCriterionActive(int $criterionId, bool $active, array $actor): array
    {
        $this->assertCanManage($actor);
        $this->criterion($criterionId, true);
        if (!$active) {
            $this->assertFrameworkCanDeactivate('criterion', $criterionId);
        }
        $statement = $this->db->prepare('UPDATE hub_appraisal_criteria SET active = ?, updated_by_user_id = ? WHERE id = ?');
        $statement->execute([$active ? 1 : 0, (int) $actor['id'], $criterionId]);
        return $this->framework();
    }

    public function framework(): array
    {
        return [
            'grades' => $this->grades(true),
            'criteria' => $this->criteria(true),
        ];
    }

    private function appraisal(int $appraisalId): array
    {
        $statement = $this->db->prepare(
            "SELECT a.*,
                    COALESCE(subject_user.avatar_colour, '') AS subject_avatar_colour,
                    DATE_FORMAT(a.meeting_at, '%Y-%m-%dT%H:%i:%sZ') AS meeting_at_iso,
                    DATE_FORMAT(a.employee_responded_at, '%Y-%m-%dT%H:%i:%sZ') AS employee_responded_at_iso,
                    DATE_FORMAT(a.employee_acknowledged_at, '%Y-%m-%dT%H:%i:%sZ') AS employee_acknowledged_at_iso,
                    DATE_FORMAT(a.shared_at, '%Y-%m-%dT%H:%i:%sZ') AS shared_at_iso,
                    DATE_FORMAT(a.finalised_at, '%Y-%m-%dT%H:%i:%sZ') AS finalised_at_iso,
                    DATE_FORMAT(a.archived_at, '%Y-%m-%dT%H:%i:%sZ') AS archived_at_iso,
                    DATE_FORMAT(a.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at_iso,
                    DATE_FORMAT(a.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at_iso
             FROM hub_appraisals a
             LEFT JOIN users subject_user ON subject_user.id = a.subject_user_id
             WHERE a.id = ? LIMIT 1"
        );
        $statement->execute([$appraisalId]);
        $row = $statement->fetch();
        if (!$row) {
            throw new InvalidArgumentException('That appraisal could not be found.');
        }
        return $this->normaliseAppraisal($row);
    }

    private function rawAppraisal(int $appraisalId): array
    {
        $statement = $this->db->prepare('SELECT * FROM hub_appraisals WHERE id = ? LIMIT 1');
        $statement->execute([$appraisalId]);
        $row = $statement->fetch();
        if (!$row) {
            throw new InvalidArgumentException('That appraisal could not be found.');
        }
        return $row;
    }

    private function normaliseSummary(array $row): array
    {
        foreach (['id', 'subject_user_id', 'reviewer_user_id', 'objective_count', 'rated_count'] as $field) {
            $row[$field] = $row[$field] === null ? null : (int) $row[$field];
        }
        $row['overall_grade_score'] = $row['overall_grade_score'] === null ? null : (float) $row['overall_grade_score'];
        $row['period_label'] = $this->periodLabel((string) $row['period_start'], (string) $row['period_end']);
        $row['status_label'] = $this->statusLabel((string) $row['status']);
        return $row;
    }

    private function normaliseAppraisal(array $row): array
    {
        foreach (['id', 'subject_user_id', 'reviewer_user_id', 'overall_grade_id', 'created_by_user_id', 'updated_by_user_id', 'version'] as $field) {
            $row[$field] = $row[$field] === null ? null : (int) $row[$field];
        }
        $row['overall_grade_score'] = $row['overall_grade_score'] === null ? null : (float) $row['overall_grade_score'];
        $row['meeting_reminder_offsets'] = $this->decodeReminderOffsets((string) ($row['meeting_reminder_offsets'] ?? '[]'));
        foreach (['meeting_at', 'employee_responded_at', 'employee_acknowledged_at', 'shared_at', 'finalised_at', 'archived_at', 'created_at', 'updated_at'] as $field) {
            if (array_key_exists($field . '_iso', $row)) {
                $row[$field] = $row[$field . '_iso'];
                unset($row[$field . '_iso']);
            }
        }
        $row['period_label'] = $this->periodLabel((string) $row['period_start'], (string) $row['period_end']);
        $row['status_label'] = $this->statusLabel((string) $row['status']);
        return $row;
    }

    private function normaliseAppraisalPayload(array $payload, ?array $existing): array
    {
        $subjectId = (int) ($payload['subject_user_id'] ?? ($existing['subject_user_id'] ?? 0));
        if ($subjectId <= 0) {
            throw new InvalidArgumentException('Choose the employee being appraised.');
        }
        if ($existing !== null && (string) $existing['status'] !== 'draft' && $subjectId !== (int) $existing['subject_user_id']) {
            throw new InvalidArgumentException('The employee cannot be changed after an appraisal has been shared.');
        }
        $subject = $this->activePerson($subjectId);
        $periodStart = $this->date((string) ($payload['period_start'] ?? ''), 'period start');
        $periodEnd = $this->date((string) ($payload['period_end'] ?? ''), 'period end');
        if ($periodEnd < $periodStart) {
            throw new InvalidArgumentException('The appraisal period must end on or after its start date.');
        }
        $start = new DateTimeImmutable($periodStart);
        $end = new DateTimeImmutable($periodEnd);
        if ($start->diff($end)->days > 1096) {
            throw new InvalidArgumentException('Keep an appraisal period within three years.');
        }

        $meetingAt = $this->dateTime((string) ($payload['meeting_at'] ?? ''));
        $reminderOffsets = $this->normaliseReminderOffsets(
            $payload['meeting_reminder_offsets'] ?? ($existing === null
                ? []
                : $this->decodeReminderOffsets((string) ($existing['meeting_reminder_offsets'] ?? '[]')))
        );
        if ($reminderOffsets !== [] && $meetingAt === null) {
            throw new InvalidArgumentException('Set a meeting date and time before choosing reminders.');
        }
        $gradeId = (int) ($payload['overall_grade_id'] ?? 0);
        $grade = $gradeId > 0 ? $this->grade($gradeId, $existing !== null) : null;
        $existingCriterionIds = [];
        if ($existing !== null) {
            $statement = $this->db->prepare('SELECT criterion_id FROM hub_appraisal_ratings WHERE appraisal_id = ? AND criterion_id IS NOT NULL');
            $statement->execute([(int) $existing['id']]);
            $existingCriterionIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        }

        $ratings = [];
        $seenCriteria = [];
        $rawRatings = is_array($payload['ratings'] ?? null) ? array_slice($payload['ratings'], 0, 100) : [];
        foreach ($rawRatings as $index => $rawRating) {
            if (!is_array($rawRating)) {
                continue;
            }
            $criterionId = (int) ($rawRating['criterion_id'] ?? 0);
            if ($criterionId <= 0 || isset($seenCriteria[$criterionId])) {
                continue;
            }
            $criterion = $this->criterion($criterionId, in_array($criterionId, $existingCriterionIds, true));
            $ratingGradeId = (int) ($rawRating['grade_id'] ?? 0);
            $ratingGrade = $ratingGradeId > 0 ? $this->grade($ratingGradeId, $existing !== null) : null;
            $ratings[] = [
                'criterion' => $criterion,
                'grade' => $ratingGrade,
                'comment' => $this->text($rawRating['comment'] ?? '', 5000, 'rating comment', true),
                'display_order' => (int) ($rawRating['display_order'] ?? ($criterion['display_order'] ?? (($index + 1) * 10))),
            ];
            $seenCriteria[$criterionId] = true;
        }

        $objectives = [];
        $rawObjectives = is_array($payload['objectives'] ?? null) ? array_slice($payload['objectives'], 0, 30) : [];
        foreach ($rawObjectives as $index => $rawObjective) {
            if (!is_array($rawObjective)) {
                continue;
            }
            $title = $this->text($rawObjective['title'] ?? '', 180, 'objective title', true);
            $description = $this->text($rawObjective['description'] ?? '', 10000, 'objective description', true);
            $measure = $this->text($rawObjective['success_measure'] ?? '', 10000, 'success measure', true);
            $employeeUpdate = $this->text($rawObjective['employee_update'] ?? '', 10000, 'objective update', true);
            if ($title === '' && $description === '' && $measure === '') {
                continue;
            }
            if ($title === '') {
                throw new InvalidArgumentException('Give every objective a title.');
            }
            $objectiveStatus = strtolower(trim((string) ($rawObjective['status'] ?? 'planned')));
            if (!in_array($objectiveStatus, self::OBJECTIVE_STATUSES, true)) {
                throw new InvalidArgumentException('Choose a valid objective status.');
            }
            $dueDate = trim((string) ($rawObjective['due_date'] ?? ''));
            $objectives[] = [
                'title' => $title,
                'description' => $description,
                'success_measure' => $measure,
                'due_date' => $dueDate === '' ? null : $this->date($dueDate, 'objective due date'),
                'status' => $objectiveStatus,
                'employee_update' => $employeeUpdate,
                'display_order' => (int) ($rawObjective['display_order'] ?? (($index + 1) * 10)),
            ];
        }

        $preparation = null;
        if (array_key_exists('preparation', $payload)) {
            if (!is_array($payload['preparation']) || count($payload['preparation']) > 40) {
                throw new InvalidArgumentException('Keep meeting preparation to 40 dialogue prompts or fewer.');
            }
            $preparation = [];
            foreach ($payload['preparation'] as $rawItem) {
                if (!is_array($rawItem)) {
                    continue;
                }
                $dialogue = $this->text($rawItem['dialogue'] ?? '', 5000, 'dialogue', true);
                $possibleAnswer = $this->text($rawItem['possible_answer'] ?? '', 5000, 'possible answer', true);
                if ($dialogue === '' && $possibleAnswer === '') {
                    continue;
                }
                if ($dialogue === '') {
                    throw new InvalidArgumentException('Add dialogue to every prepared response.');
                }
                $preparation[] = ['dialogue' => $dialogue, 'possible_answer' => $possibleAnswer];
            }
        }

        $interviewQuestionIds = null;
        if (array_key_exists('interview_question_ids', $payload)) {
            if (!is_array($payload['interview_question_ids']) || count($payload['interview_question_ids']) > 40) {
                throw new InvalidArgumentException('Choose no more than 40 interview questions.');
            }
            $interviewQuestionIds = [];
            foreach ($payload['interview_question_ids'] as $rawId) {
                $id = filter_var($rawId, FILTER_VALIDATE_INT);
                if ($id === false || $id <= 0) {
                    throw new InvalidArgumentException('Choose valid interview questions.');
                }
                $interviewQuestionIds[$id] = $id;
            }
            $interviewQuestionIds = array_values($interviewQuestionIds);
        }

        $retainedInterviewItemIds = null;
        if (array_key_exists('retained_interview_item_ids', $payload)) {
            if (!is_array($payload['retained_interview_item_ids']) || count($payload['retained_interview_item_ids']) > 40) {
                throw new InvalidArgumentException('Choose no more than 40 existing interview questions.');
            }
            $retainedInterviewItemIds = [];
            foreach ($payload['retained_interview_item_ids'] as $rawId) {
                $id = filter_var($rawId, FILTER_VALIDATE_INT);
                if ($id === false || $id <= 0) {
                    throw new InvalidArgumentException('Choose valid existing interview questions.');
                }
                $retainedInterviewItemIds[$id] = $id;
            }
            $retainedInterviewItemIds = array_values($retainedInterviewItemIds);
        }
        if ($interviewQuestionIds !== null && $retainedInterviewItemIds !== null
            && count($interviewQuestionIds) + count($retainedInterviewItemIds) > 40) {
            throw new InvalidArgumentException('Choose no more than 40 interview questions in total.');
        }

        return [
            'subject' => $subject,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'meeting_at' => $meetingAt,
            'meeting_reminder_offsets' => $reminderOffsets,
            'grade' => $grade,
            'summary' => $this->text($payload['summary'] ?? '', 20000, 'performance summary', true),
            'achievements' => $this->text($payload['achievements'] ?? '', 20000, 'achievements', true),
            'development_needs' => $this->text($payload['development_needs'] ?? '', 20000, 'development plan', true),
            'private_notes' => $this->text($payload['private_notes'] ?? '', 20000, 'private notes', true),
            'ratings' => $ratings,
            'objectives' => $objectives,
            'preparation' => $preparation,
            'interview_question_ids' => $interviewQuestionIds,
            'retained_interview_item_ids' => $retainedInterviewItemIds,
        ];
    }

    private function decodeStringList(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    private function normaliseInterviewOptions(string $type, mixed $rawOptions): array
    {
        if (!in_array($type, ['single', 'multiple'], true)) return [];
        if (!is_array($rawOptions)) throw new InvalidArgumentException('Enter one answer option per line.');
        $options = [];
        foreach ($rawOptions as $rawOption) {
            if (!is_string($rawOption)) throw new InvalidArgumentException('Enter valid answer options.');
            $option = $this->text($rawOption, 200, 'answer option', true);
            if ($option !== '') $options[] = $option;
        }
        if (count($options) < 2 || count($options) > 12 || count(array_unique(array_map('mb_strtolower', $options))) !== count($options)) {
            throw new InvalidArgumentException('Enter 2 to 12 distinct answer options.');
        }
        return $options;
    }

    private function normaliseInterviewResponse(string $type, array $options, mixed $raw): mixed
    {
        if ($type === 'text') {
            if (!is_string($raw)) throw new InvalidArgumentException('Enter a valid interview answer.');
            $value = $this->text($raw, 5000, 'interview answer', true);
            return $value === '' ? null : $value;
        }
        if ($type === 'multiple') {
            if (!is_array($raw)) throw new InvalidArgumentException('Choose valid interview answers.');
            $chosen = [];
            foreach ($raw as $value) {
                if (!is_string($value) || !in_array($value, $options, true)) {
                    throw new InvalidArgumentException('Choose an answer from the question options.');
                }
                $chosen[$value] = $value;
            }
            return $chosen === [] ? null : array_values($chosen);
        }
        if ($raw === null || $raw === '') return null;
        if (!is_string($raw)) throw new InvalidArgumentException('Choose a valid interview answer.');
        $allowed = $type === 'true_false' ? ['true', 'false'] : $options;
        if (!in_array($raw, $allowed, true)) {
            throw new InvalidArgumentException('Choose an answer from the question options.');
        }
        return $raw;
    }

    private function syncInterviewQuestions(int $appraisalId, array $ids, ?array $retainedItemIds): void
    {
        $existingStatement = $this->db->prepare(
            'SELECT id, bank_question_id FROM hub_appraisal_interview_items WHERE appraisal_id = ? FOR UPDATE'
        );
        $existingStatement->execute([$appraisalId]);
        $existing = [];
        $orphaned = [];
        foreach ($existingStatement->fetchAll() as $row) {
            if ($row['bank_question_id'] !== null) $existing[(int) $row['bank_question_id']] = (int) $row['id'];
            else $orphaned[(int) $row['id']] = true;
        }
        $selected = array_fill_keys($ids, true);
        $delete = $this->db->prepare('DELETE FROM hub_appraisal_interview_items WHERE id = ? AND appraisal_id = ?');
        foreach ($existing as $bankId => $itemId) {
            if (!isset($selected[$bankId])) $delete->execute([$itemId, $appraisalId]);
        }
        if ($retainedItemIds !== null) {
            foreach ($retainedItemIds as $itemId) {
                if (!isset($orphaned[$itemId])) {
                    throw new InvalidArgumentException('One of the retained interview questions is no longer available. Refresh the appraisal.');
                }
            }
            $retained = array_fill_keys($retainedItemIds, true);
            foreach ($orphaned as $itemId => $_) {
                if (!isset($retained[$itemId])) $delete->execute([$itemId, $appraisalId]);
            }
        }
        $bank = $this->db->prepare(
            'SELECT prompt, answer_type, options_json, active FROM hub_appraisal_interview_bank WHERE id = ?'
        );
        $insert = $this->db->prepare(
            'INSERT INTO hub_appraisal_interview_items
             (appraisal_id, bank_question_id, prompt, answer_type, options_json, display_order)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $update = $this->db->prepare('UPDATE hub_appraisal_interview_items SET display_order = ? WHERE id = ?');
        foreach ($ids as $index => $bankId) {
            if (isset($existing[$bankId])) {
                $update->execute([($index + 1) * 10, $existing[$bankId]]);
                continue;
            }
            $bank->execute([$bankId]);
            $question = $bank->fetch();
            if (!$question || !(bool) $question['active']) {
                throw new InvalidArgumentException('One of the selected interview questions is no longer available.');
            }
            $insert->execute([
                $appraisalId, $bankId, $question['prompt'], $question['answer_type'],
                $question['options_json'], ($index + 1) * 10,
            ]);
        }
        if ($retainedItemIds !== null) {
            foreach ($retainedItemIds as $index => $itemId) {
                $update->execute([(count($ids) + $index + 1) * 10, $itemId]);
            }
        }
    }

    private function normaliseReminderOffsets(mixed $rawOffsets): array
    {
        if (!is_array($rawOffsets)) {
            throw new InvalidArgumentException('Choose valid meeting reminder periods.');
        }
        $offsets = [];
        foreach ($rawOffsets as $rawOffset) {
            $offset = filter_var($rawOffset, FILTER_VALIDATE_INT);
            if ($offset === false || !in_array($offset, self::REMINDER_OFFSETS, true)) {
                throw new InvalidArgumentException('Choose a supported meeting reminder period.');
            }
            $offsets[$offset] = $offset;
        }
        return array_values($offsets);
    }

    private function decodeReminderOffsets(string $stored): array
    {
        $decoded = json_decode($stored, true);
        if (!is_array($decoded)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('intval', $decoded),
            static fn (int $value): bool => in_array($value, self::REMINDER_OFFSETS, true))));
    }

    private function replacePreparation(int $appraisalId, array $items): void
    {
        $this->db->prepare('DELETE FROM hub_appraisal_preparation_items WHERE appraisal_id = ?')->execute([$appraisalId]);
        $insert = $this->db->prepare(
            'INSERT INTO hub_appraisal_preparation_items (appraisal_id, dialogue, possible_answer, display_order)
             VALUES (?, ?, ?, ?)'
        );
        foreach ($items as $index => $item) {
            $insert->execute([$appraisalId, $item['dialogue'], $item['possible_answer'] ?: null, ($index + 1) * 10]);
        }
    }

    private function syncMeetingReminders(
        int $appraisalId,
        ?string $meetingAt,
        array $offsets,
        int $subjectId,
        int $reviewerId,
        string $status
    ): void {
        $this->db->prepare(
            'DELETE FROM hub_appraisal_meeting_reminders WHERE appraisal_id = ? AND sent_at IS NULL'
        )->execute([$appraisalId]);
        if ($meetingAt === null || $offsets === []
            || !in_array($status, ['draft', 'shared', 'acknowledged'], true)) {
            return;
        }
        $utc = new DateTimeZone('UTC');
        $meeting = new DateTimeImmutable($meetingAt, $utc);
        $now = new DateTimeImmutable('now', $utc);
        if ($meeting <= $now) {
            return;
        }
        $recipients = array_values(array_unique(array_filter([$subjectId, $reviewerId], static fn (int $id): bool => $id > 0)));
        $insert = $this->db->prepare(
            'INSERT IGNORE INTO hub_appraisal_meeting_reminders
                (appraisal_id, recipient_user_id, meeting_at, offset_minutes, send_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($offsets as $offset) {
            $sendAt = $meeting->modify('-' . $offset . ' minutes');
            if ($sendAt <= $now) {
                continue;
            }
            foreach ($recipients as $recipientId) {
                $insert->execute([$appraisalId, $recipientId, $meetingAt, $offset, $sendAt->format('Y-m-d H:i:s')]);
            }
        }
    }

    public function processDueMeetingReminders(): int
    {
        $lock = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute(['erc_hub_appraisal_meeting_reminders']);
        if ((int) $lock->fetchColumn() !== 1) {
            return 0;
        }
        $processed = 0;
        try {
            $due = $this->db->query(
                'SELECT id FROM hub_appraisal_meeting_reminders
                 WHERE sent_at IS NULL AND send_at <= UTC_TIMESTAMP() AND meeting_at > UTC_TIMESTAMP()
                 ORDER BY send_at, id LIMIT 50'
            );
            foreach (array_map('intval', $due->fetchAll(PDO::FETCH_COLUMN)) as $reminderId) {
                $this->db->beginTransaction();
                try {
                    $statement = $this->db->prepare(
                        'SELECT r.*, a.status, a.subject_name, a.reviewer_name,
                                a.subject_user_id, a.reviewer_user_id, a.meeting_at AS current_meeting_at,
                                u.active AS recipient_active
                         FROM hub_appraisal_meeting_reminders r
                         JOIN hub_appraisals a ON a.id = r.appraisal_id
                         JOIN users u ON u.id = r.recipient_user_id
                         WHERE r.id = ? FOR UPDATE'
                    );
                    $statement->execute([$reminderId]);
                    $row = $statement->fetch();
                    if (!$row || $row['sent_at'] !== null
                        || (string) $row['send_at'] > gmdate('Y-m-d H:i:s')) {
                        $this->db->commit();
                        continue;
                    }
                    if (!$row['recipient_active']
                        || !in_array((string) $row['status'], ['draft', 'shared', 'acknowledged'], true)
                        || (string) $row['current_meeting_at'] !== (string) $row['meeting_at']
                        || (string) $row['meeting_at'] <= gmdate('Y-m-d H:i:s')
                        || !in_array((int) $row['recipient_user_id'], [(int) $row['subject_user_id'], (int) $row['reviewer_user_id']], true)) {
                        $this->db->prepare('DELETE FROM hub_appraisal_meeting_reminders WHERE id = ?')->execute([$reminderId]);
                        $this->db->commit();
                        continue;
                    }
                    $meeting = (new DateTimeImmutable((string) $row['meeting_at'], new DateTimeZone('UTC')))
                        ->setTimezone($this->timezone)->format('l j F Y \a\t g:ia');
                    $lead = match ((int) $row['offset_minutes']) {
                        20160 => '2 weeks', 10080 => '1 week', 4320 => '3 days',
                        1440 => '1 day', 60 => '1 hour', default => 'soon',
                    };
                    $otherPerson = (int) $row['recipient_user_id'] === (int) $row['subject_user_id']
                        ? (string) $row['reviewer_name'] : (string) $row['subject_name'];
                    $canOpenAppraisal = $row['status'] !== 'draft'
                        || (int) $row['recipient_user_id'] === (int) $row['reviewer_user_id'];
                    $this->notifications->create(
                        (int) $row['recipient_user_id'],
                        'appraisal_meeting_reminder',
                        'Appraisal meeting in ' . $lead,
                        'Your appraisal meeting with ' . $otherPerson . ' is scheduled for ' . $meeting . '.',
                        $canOpenAppraisal ? '/resources/appraisals#appraisal-' . (int) $row['appraisal_id'] : null
                    );
                    $this->db->prepare('UPDATE hub_appraisal_meeting_reminders SET sent_at = UTC_TIMESTAMP() WHERE id = ?')
                        ->execute([$reminderId]);
                    $this->db->commit();
                    $processed++;
                } catch (Throwable $throwable) {
                    if ($this->db->inTransaction()) {
                        $this->db->rollBack();
                    }
                    error_log('Appraisal meeting reminder ' . $reminderId . ' failed: ' . $throwable->getMessage());
                }
            }
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('erc_hub_appraisal_meeting_reminders')");
        }
        return $processed;
    }

    private function replaceRatings(int $appraisalId, array $ratings): void
    {
        $this->db->prepare('DELETE FROM hub_appraisal_ratings WHERE appraisal_id = ?')->execute([$appraisalId]);
        if ($ratings === []) {
            return;
        }
        $statement = $this->db->prepare(
            'INSERT INTO hub_appraisal_ratings
                (appraisal_id, criterion_id, grade_id, criterion_name, criterion_description,
                 grade_code, grade_name, grade_colour, grade_score, manager_comment, display_order)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($ratings as $rating) {
            $criterion = $rating['criterion'];
            $grade = $rating['grade'];
            $statement->execute([
                $appraisalId, $criterion['id'], $grade['id'] ?? null, $criterion['name'], $criterion['description'] ?: null,
                $grade['code'] ?? null, $grade['name'] ?? null, $grade['colour'] ?? null, $grade['score'] ?? null,
                $rating['comment'] ?: null, $rating['display_order'],
            ]);
        }
    }

    private function replaceObjectives(int $appraisalId, array $objectives): void
    {
        $this->db->prepare('DELETE FROM hub_appraisal_objectives WHERE appraisal_id = ?')->execute([$appraisalId]);
        if ($objectives === []) {
            return;
        }
        $statement = $this->db->prepare(
            'INSERT INTO hub_appraisal_objectives
                (appraisal_id, title, description, success_measure, due_date, status, employee_update, display_order)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($objectives as $objective) {
            $statement->execute([
                $appraisalId, $objective['title'], $objective['description'] ?: null,
                $objective['success_measure'] ?: null, $objective['due_date'], $objective['status'],
                $objective['employee_update'] ?: null, $objective['display_order'],
            ]);
        }
    }

    private function assertReadyToShare(int $appraisalId, array $appraisal): void
    {
        if (trim((string) ($appraisal['summary'] ?? '')) === '' || empty($appraisal['overall_grade_id'])) {
            throw new InvalidArgumentException('Add an overall grade and performance summary before sharing.');
        }
        $statement = $this->db->prepare(
            'SELECT COUNT(*) AS total, SUM(grade_id IS NOT NULL) AS rated
             FROM hub_appraisal_ratings WHERE appraisal_id = ?'
        );
        $statement->execute([$appraisalId]);
        $counts = $statement->fetch() ?: ['total' => 0, 'rated' => 0];
        if ((int) $counts['total'] < 1 || (int) $counts['rated'] !== (int) $counts['total']) {
            throw new InvalidArgumentException('Grade every appraisal criterion before sharing.');
        }
    }

    private function assertCanView(array $appraisal, array $actor): void
    {
        if (!empty($actor['can_manage_appraisals'])) {
            return;
        }
        if ((int) ($appraisal['subject_user_id'] ?? 0) !== (int) ($actor['id'] ?? 0)
            || !in_array((string) $appraisal['status'], ['shared', 'acknowledged', 'finalised'], true)) {
            throw new RuntimeException('You do not have permission to view that appraisal.');
        }
    }

    private function assertCanManage(array $actor): void
    {
        if (empty($actor['can_manage_appraisals'])) {
            throw new RuntimeException('You do not have permission to manage appraisals.');
        }
    }

    private function activePeople(): array
    {
        $rows = $this->db->query(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position
             FROM users WHERE active = 1 ORDER BY display_name, username"
        )->fetchAll();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['name'] = trim((string) ($row['display_name'] ?: $row['username']));
        }
        unset($row);
        return $rows;
    }

    private function activePerson(int $userId): array
    {
        $statement = $this->db->prepare(
            "SELECT id, username, display_name, position FROM users WHERE id = ? AND active = 1 LIMIT 1"
        );
        $statement->execute([$userId]);
        $person = $statement->fetch();
        if (!$person) {
            throw new InvalidArgumentException('Choose an active ERC Hub account.');
        }
        return [
            'id' => (int) $person['id'],
            'username' => (string) $person['username'],
            'name' => trim((string) ($person['display_name'] ?: $person['username'])),
            'position' => trim((string) ($person['position'] ?? '')),
        ];
    }

    private function grades(bool $includeInactive = false): array
    {
        $sql = 'SELECT id, code, name, description, score, colour, display_order, active
                FROM hub_appraisal_grades' . ($includeInactive ? '' : ' WHERE active = 1') .
               ' ORDER BY active DESC, display_order, score DESC, id';
        $rows = $this->db->query($sql)->fetchAll();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['score'] = (float) $row['score'];
            $row['display_order'] = (int) $row['display_order'];
            $row['active'] = (bool) $row['active'];
        }
        unset($row);
        return $rows;
    }

    private function grade(int $gradeId, bool $allowInactive = false): array
    {
        $statement = $this->db->prepare(
            'SELECT id, code, name, description, score, colour, display_order, active
             FROM hub_appraisal_grades WHERE id = ?' . ($allowInactive ? '' : ' AND active = 1') . ' LIMIT 1'
        );
        $statement->execute([$gradeId]);
        $grade = $statement->fetch();
        if (!$grade) {
            throw new InvalidArgumentException('Choose an active appraisal grade.');
        }
        $grade['id'] = (int) $grade['id'];
        $grade['score'] = (float) $grade['score'];
        $grade['display_order'] = (int) $grade['display_order'];
        $grade['active'] = (bool) $grade['active'];
        return $grade;
    }

    private function criteria(bool $includeInactive = false): array
    {
        $sql = 'SELECT id, name, description, display_order, active
                FROM hub_appraisal_criteria' . ($includeInactive ? '' : ' WHERE active = 1') .
               ' ORDER BY active DESC, display_order, id';
        $rows = $this->db->query($sql)->fetchAll();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['display_order'] = (int) $row['display_order'];
            $row['active'] = (bool) $row['active'];
        }
        unset($row);
        return $rows;
    }

    private function criterion(int $criterionId, bool $allowInactive = false): array
    {
        $statement = $this->db->prepare(
            'SELECT id, name, description, display_order, active
             FROM hub_appraisal_criteria WHERE id = ?' . ($allowInactive ? '' : ' AND active = 1') . ' LIMIT 1'
        );
        $statement->execute([$criterionId]);
        $criterion = $statement->fetch();
        if (!$criterion) {
            throw new InvalidArgumentException('Choose an active appraisal criterion.');
        }
        $criterion['id'] = (int) $criterion['id'];
        $criterion['display_order'] = (int) $criterion['display_order'];
        $criterion['active'] = (bool) $criterion['active'];
        return $criterion;
    }

    private function assertFrameworkCanDeactivate(string $type, int $id): void
    {
        $table = $type === 'grade' ? 'hub_appraisal_grades' : 'hub_appraisal_criteria';
        $current = $this->db->prepare("SELECT active FROM {$table} WHERE id = ? LIMIT 1");
        $current->execute([$id]);
        if (!(bool) $current->fetchColumn()) {
            return;
        }
        $statement = $this->db->query("SELECT COUNT(*) FROM {$table} WHERE active = 1");
        if ((int) $statement->fetchColumn() <= 1) {
            throw new InvalidArgumentException('Keep at least one active appraisal ' . $type . '.');
        }
    }

    private function availableYears(array $actor, int $current, string $view): array
    {
        $parameters = [];
        $where = '';
        if ($view === 'mine') {
            $where = ' WHERE subject_user_id = ?';
            $parameters[] = (int) $actor['id'];
        }
        if (empty($actor['can_manage_appraisals'])) $where .= " AND status IN ('shared', 'acknowledged', 'finalised')";
        $statement = $this->db->prepare(
            'SELECT DISTINCT YEAR(period_start) AS year FROM hub_appraisals' . $where . ' ORDER BY year DESC'
        );
        $statement->execute($parameters);
        $years = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        if (!in_array($current, $years, true)) {
            $years[] = $current;
        }
        rsort($years, SORT_NUMERIC);
        return array_values($years);
    }

    private function addEvent(
        int $appraisalId,
        array $actor,
        string $type,
        string $message,
        ?string $oldValue = null,
        ?string $newValue = null
    ): void {
        $statement = $this->db->prepare(
            'INSERT INTO hub_appraisal_events
                (appraisal_id, actor_user_id, actor_name, event_type, message, old_value, new_value)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $appraisalId,
            (int) ($actor['id'] ?? 0) ?: null,
            $this->actorName($actor),
            mb_substr($type, 0, 40),
            mb_substr($message, 0, 1000),
            $oldValue === null ? null : mb_substr($oldValue, 0, 500),
            $newValue === null ? null : mb_substr($newValue, 0, 500),
        ]);
    }

    private function actorName(array $actor): string
    {
        return trim((string) (($actor['display_name'] ?? '') ?: ($actor['username'] ?? 'System'))) ?: 'System';
    }

    private function normaliseYear(?int $year): int
    {
        $year ??= (int) (new DateTimeImmutable('now', $this->timezone))->format('Y');
        if ($year < 2000 || $year > 2100) {
            throw new InvalidArgumentException('Choose a valid appraisal year.');
        }
        return $year;
    }

    private function date(string $value, string $label): string
    {
        $value = trim($value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Choose a valid ' . $label . '.');
        }
        return $value;
    }

    private function dateTime(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $this->timezone)
            ?: DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value, $this->timezone);
        if (!$date) {
            throw new InvalidArgumentException('Choose a valid appraisal meeting date and time.');
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function text(mixed $value, int $maxLength, string $label, bool $optional = false): string
    {
        $text = trim((string) $value);
        if (!$optional && $text === '') {
            throw new InvalidArgumentException('Enter a ' . $label . '.');
        }
        if (mb_strlen($text) > $maxLength) {
            throw new InvalidArgumentException('Keep the ' . $label . ' under ' . number_format($maxLength) . ' characters.');
        }
        return $text;
    }

    private function colour(string $value): string
    {
        $value = mb_strtoupper(trim($value));
        if (!preg_match('/^#[0-9A-F]{6}$/D', $value)) {
            throw new InvalidArgumentException('Choose a valid grade colour.');
        }
        return $value;
    }

    private function periodLabel(string $start, string $end): string
    {
        $startDate = new DateTimeImmutable($start);
        $endDate = new DateTimeImmutable($end);
        if ($start === $end) {
            return $startDate->format('j F Y');
        }
        if ($startDate->format('Y') === $endDate->format('Y')) {
            return $startDate->format('j M') . ' – ' . $endDate->format('j M Y');
        }
        return $startDate->format('j M Y') . ' – ' . $endDate->format('j M Y');
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'draft' => 'Private draft',
            'shared' => 'Awaiting employee',
            'acknowledged' => 'Acknowledged',
            'finalised' => 'Finalised',
            'archived' => 'Archived',
            default => ucwords(str_replace('_', ' ', $status)),
        };
    }
}
