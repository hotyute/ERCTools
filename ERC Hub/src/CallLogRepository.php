<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/OperationalLogSelection.php';
require_once __DIR__ . '/CallLogSearch.php';

final class CallLogRepository
{
    private const CATEGORIES = [
        'Accidental',
        'Accidental, Called Back',
        'Accidental, Covert',
        'Accidental, SLK',
        'Accidental, Unknown',
        'Admin',
        'AG',
        'Called Back',
        'Covert',
        'EST',
        'Missed Call',
        'NHS Monitor',
        'NST',
        'NST Dub',
        'NST, Accidental',
        'NST, Test',
        'SLK',
        'Test',
        'Test Overt',
        'Test, AG',
        'Test, Covert',
        'Training',
        'Travel',
        'Unknown',
        'Unknown, NST',
    ];
    private const PRIORITIES = ['normal', 'important', 'urgent'];
    private const STATUSES = ['open', 'follow_up', 'waiting', 'completed'];
    private const LEGACY_IMPORT_KEY = 'call_log_2025_import_v1';

    private readonly DateTimeZone $timezone;
    private bool $legacyImportChecked = false;
    private bool $optionDefinitionsChecked = false;
    private ?array $categoryOptionsCache = null;
    private ?array $priorityOptionsCache = null;

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationRepository $notifications,
        string $timezone = 'Europe/London'
    ) {
        $this->timezone = new DateTimeZone($timezone);
    }

    public function overview(array $actor, ?string $rawMonth = null, bool $deleted = false, array $searchInput = []): array
    {
        if ($deleted && !OperationalLogSelection::manager('calls', $actor)) throw new InvalidArgumentException('Viewing deleted calls requires Call Log management power.');
        $this->ensureLegacyImport();
        $this->ensureOptionDefinitions();
        $period = $this->monthContext($rawMonth);
        $search = CallLogSearch::context($searchInput, $period, $this->timezone);
        $deletedCondition = $deleted ? 'c.deleted_at IS NOT NULL' : 'c.deleted_at IS NULL';
        $where = $search['where'] . ' AND ' . $deletedCondition;
        $statement = $this->db->prepare(
            "SELECT c.id, c.received_at, c.caller_name, c.caller_email, c.caller_number, c.organisation,
                    c.category, c.priority, c.subject, c.message, c.action_required, c.status,
                    c.assigned_to_user_id, c.follow_up_at, c.outcome, c.created_by_user_id,
                    c.updated_by_user_id, c.completed_at, c.revision, c.deleted_at,
                    DATE_FORMAT(c.received_at, '%Y-%m-%dT%H:%i:%sZ') AS received_at_iso,
                    DATE_FORMAT(c.follow_up_at, '%Y-%m-%dT%H:%i:%sZ') AS follow_up_at_iso,
                    DATE_FORMAT(c.completed_at, '%Y-%m-%dT%H:%i:%sZ') AS completed_at_iso,
                    DATE_FORMAT(c.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(c.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(creator.display_name, ''), creator.username,
                             IF(c.legacy_source_key IS NULL, 'Former user', 'Spreadsheet import')) AS created_by_name,
                    COALESCE(NULLIF(assignee.display_name, ''), assignee.username, '') AS assigned_to_name,
                    (c.status <> 'completed' AND c.follow_up_at IS NOT NULL AND c.follow_up_at < UTC_TIMESTAMP()) AS overdue
             FROM hub_call_logs c
             LEFT JOIN users creator ON creator.id = c.created_by_user_id
             LEFT JOIN users assignee ON assignee.id = c.assigned_to_user_id
             LEFT JOIN hub_call_log_priorities priority_definition ON priority_definition.code = c.priority
             WHERE $where
             ORDER BY FIELD(c.status, 'follow_up', 'open', 'waiting', 'completed'),
                      FIELD(COALESCE(priority_definition.behaviour, 'standard'), 'urgent', 'important', 'standard'),
                      COALESCE(priority_definition.display_order, 9999),
                      c.received_at DESC, c.id DESC
             LIMIT 1000"
        );
        $statement->execute($search['params']);
        $calls = array_map(fn (array $call): array => $this->normaliseCall($call, $actor), $statement->fetchAll());

        $stats = ['total' => count($calls), 'action' => 0, 'overdue' => 0, 'completed' => 0];
        foreach ($calls as $call) {
            $stats['action'] += $call['status'] !== 'completed' && $call['action_required'] ? 1 : 0;
            $stats['overdue'] += $call['overdue'] ? 1 : 0;
            $stats['completed'] += $call['status'] === 'completed' ? 1 : 0;
        }
        if (count($calls) === 1000) {
            $totals = $this->db->prepare("SELECT COUNT(*) AS total,
                COALESCE(SUM(c.status <> 'completed' AND c.action_required = 1), 0) AS action,
                COALESCE(SUM(c.status <> 'completed' AND c.follow_up_at < UTC_TIMESTAMP()), 0) AS overdue,
                COALESCE(SUM(c.status = 'completed'), 0) AS completed
                FROM hub_call_logs c LEFT JOIN users creator ON creator.id = c.created_by_user_id
                LEFT JOIN users assignee ON assignee.id = c.assigned_to_user_id WHERE $where");
            $totals->execute($search['params']);
            $stats = array_map('intval', $totals->fetch());
        }

        $usedCategories = array_values(array_unique(array_column($calls, 'category')));
        $usedPriorities = array_values(array_unique(array_column($calls, 'priority')));
        if (isset($search['query']['find_category'])) $usedCategories[] = $search['query']['find_category'];
        if (isset($search['query']['find_priority'])) $usedPriorities[] = $search['query']['find_priority'];
        $categoryOptions = $this->categoryChoices($usedCategories);
        $priorityOptions = $this->priorityChoices($usedPriorities);

        return [
            'calls' => $calls,
            'stats' => $stats,
            'categories' => array_column($categoryOptions, 'name'),
            'category_options' => $categoryOptions,
            'priorities' => array_column($priorityOptions, 'code'),
            'priority_options' => $priorityOptions,
            'statuses' => self::STATUSES,
            'users' => ObserverAccess::canWriteModule($actor, 'call_log') ? $this->activeUsers() : [],
            'month' => $period['month'],
            'month_label' => $search['label'],
            'search' => array_diff_key($search, ['where' => true, 'params' => true]),
            'truncated' => $stats['total'] > count($calls),
            'previous_month' => $period['previous_month'],
            'next_month' => $period['next_month'],
            'current_month' => $period['current_month'],
            'deleted' => $deleted,
        ];
    }

    public function create(array $payload, array $actor): array
    {
        if (!ObserverAccess::canWriteModule($actor, 'call_log')) throw new InvalidArgumentException('Your Call Log access is view-only.');
        $data = $this->normaliseCreate($payload);
        $actorId = (int) $actor['id'];
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'INSERT INTO hub_call_logs
                    (received_at, caller_name, caller_email, caller_number, organisation, category, priority,
                     subject, message, action_required, status, assigned_to_user_id, follow_up_at,
                     created_by_user_id, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([
                $data['received_at'], $data['caller_name'], $data['caller_email'], $data['caller_number'], $data['organisation'],
                $data['category'], $data['priority'], $data['subject'], $data['message'],
                $data['action_required'] ? 1 : 0, $data['status'], $data['assigned_to_user_id'],
                $data['follow_up_at'], $actorId, $actorId,
            ]);
            $callId = (int) $this->db->lastInsertId();
            $this->addEvent($callId, 'created', 'Logged the incoming call.', null, null, $actorId);
            if ($data['action_required']) {
                $this->addEvent($callId, 'follow_up_requested', 'Marked this call as requiring follow-up.', null, null, $actorId);
            }
            $this->notifyNewCall($callId, $data, $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->detail($callId, $actor);
    }

    public function detail(int $callId, array $actor): array
    {
        $this->ensureLegacyImport();
        $this->ensureOptionDefinitions();
        $call = $this->call($callId, $actor);
        $statement = $this->db->prepare(
            "SELECT e.id, e.event_type, e.message, e.old_value, e.new_value,
                    e.actor_user_id,
                    DATE_FORMAT(e.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, 'System') AS actor_name
             FROM hub_call_log_events e
             LEFT JOIN users u ON u.id = e.actor_user_id
             WHERE e.call_id = ?
             ORDER BY e.created_at DESC, e.id DESC"
        );
        $statement->execute([$callId]);
        $events = $statement->fetchAll();
        foreach ($events as &$event) {
            $event['id'] = (int) $event['id'];
            $event['actor_user_id'] = $event['actor_user_id'] === null ? null : (int) $event['actor_user_id'];
        }
        unset($event);
        $categoryOptions = $this->categoryChoices([(string) $call['category']]);
        $priorityOptions = $this->priorityChoices([(string) $call['priority']]);
        return [
            'call' => $call,
            'events' => $events,
            'categories' => array_column($categoryOptions, 'name'),
            'category_options' => $categoryOptions,
            'priorities' => array_column($priorityOptions, 'code'),
            'priority_options' => $priorityOptions,
            'statuses' => self::STATUSES,
            'users' => ObserverAccess::canWriteModule($actor, 'call_log') ? $this->activeUsers() : [],
        ];
    }

    public function update(int $callId, array $payload, array $actor, bool $batch = false): array
    {
        $this->ensureOptionDefinitions();
        $actorId = (int) $actor['id'];
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT * FROM hub_call_logs WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
            $statement->execute([$callId]);
            $existing = $statement->fetch();
            if (!$existing) {
                throw new InvalidArgumentException('That call record could not be found.');
            }
            $this->assertCanManage($existing, $actor);

            $status = strtolower(trim((string) ($payload['status'] ?? $existing['status'])));
            $priority = strtolower(trim((string) ($payload['priority'] ?? $existing['priority'])));
            if (!in_array($status, self::STATUSES, true)) {
                throw new InvalidArgumentException('Choose a valid call status.');
            }
            if ($priority !== (string) $existing['priority'] && !$this->priorityIsActive($priority)) {
                throw new InvalidArgumentException('Choose a valid priority.');
            }
            $receivedAt = $this->parseLocalDateTime($payload['received_at'] ?? null, 'received date')
                ?? (string) $existing['received_at'];
            $callerName = trim((string) ($payload['caller_name'] ?? $existing['caller_name']));
            $callerEmail = trim((string) ($payload['caller_email'] ?? ($existing['caller_email'] ?? '')));
            $callerNumber = trim((string) ($payload['caller_number'] ?? ($existing['caller_number'] ?? '')));
            $organisation = trim((string) ($payload['organisation'] ?? ($existing['organisation'] ?? '')));
            $category = trim((string) ($payload['category'] ?? $existing['category']));
            $subject = trim((string) ($payload['subject'] ?? $existing['subject']));
            $message = trim((string) ($payload['message'] ?? ($existing['message'] ?? '')));
            if (mb_strlen($callerName) < 2 || mb_strlen($callerName) > 160) {
                throw new InvalidArgumentException('Enter the caller’s name (2 to 160 characters).');
            }
            if (mb_strlen($callerEmail) > 254 || mb_strlen($callerNumber) > 80 || mb_strlen($organisation) > 160) {
                throw new InvalidArgumentException('The email, phone number or organisation is too long.');
            }
            if ($category !== (string) $existing['category'] && !$this->categoryIsActive($category)) {
                throw new InvalidArgumentException('Choose a valid call category.');
            }
            if (mb_strlen($subject) < 3 || mb_strlen($subject) > 180 || mb_strlen($message) > 5000) {
                throw new InvalidArgumentException('Check the subject and call-detail lengths.');
            }
            $assigneeId = array_key_exists('assigned_to_user_id', $payload)
                ? $this->nullablePositiveInt($payload['assigned_to_user_id'])
                : ($existing['assigned_to_user_id'] === null ? null : (int) $existing['assigned_to_user_id']);
            if ($assigneeId !== null) {
                $this->activeUser($assigneeId);
            }
            $actionRequired = array_key_exists('action_required', $payload)
                ? filter_var($payload['action_required'], FILTER_VALIDATE_BOOL)
                : (bool) $existing['action_required'];
            $followUpAt = array_key_exists('follow_up_at', $payload)
                ? $this->parseLocalDateTime($payload['follow_up_at'], 'follow-up date', true)
                : ($existing['follow_up_at'] === null ? null : (string) $existing['follow_up_at']);
            if ($assigneeId !== null || $followUpAt !== null) {
                $actionRequired = true;
            }
            $outcome = trim((string) ($payload['outcome'] ?? ($existing['outcome'] ?? '')));
            if (mb_strlen($outcome) > 5000) {
                throw new InvalidArgumentException('Keep the outcome under 5,000 characters.');
            }
            $wasComplete = (string) $existing['status'] === 'completed';
            $existingOutcome = trim((string) ($existing['outcome'] ?? ''));
            if ($status === 'completed'
                && mb_strlen($outcome) < 3
                && (!$wasComplete || $existingOutcome !== '' || $outcome !== '')) {
                throw new InvalidArgumentException('Add a short outcome before completing the call.');
            }
            if ($status === 'follow_up') {
                $actionRequired = true;
            }

            $oldAssigneeId = $existing['assigned_to_user_id'] === null ? null : (int) $existing['assigned_to_user_id'];
            $isComplete = $status === 'completed';
            $completedAt = $isComplete
                ? ($wasComplete ? $existing['completed_at'] : gmdate('Y-m-d H:i:s'))
                : null;
            $coreChanged = $callerName !== (string) $existing['caller_name']
                || $callerEmail !== (string) ($existing['caller_email'] ?? '')
                || $callerNumber !== (string) ($existing['caller_number'] ?? '')
                || $organisation !== (string) ($existing['organisation'] ?? '')
                || $category !== (string) $existing['category']
                || $subject !== (string) $existing['subject']
                || $message !== (string) ($existing['message'] ?? '');
            $workflowChanged = $receivedAt !== (string) $existing['received_at']
                || $status !== (string) $existing['status'] || $priority !== (string) $existing['priority']
                || $assigneeId !== $oldAssigneeId || $actionRequired !== (bool) $existing['action_required']
                || $followUpAt !== $existing['follow_up_at'] || $outcome !== $existingOutcome
                || $completedAt !== $existing['completed_at'];
            if (!$coreChanged && !$workflowChanged) {
                if ($ownsTransaction) $this->db->commit();
                return $batch ? [] : $this->detail($callId,$actor);
            }
            $update = $this->db->prepare(
                'UPDATE hub_call_logs
                 SET received_at = ?, caller_name = ?, caller_email = ?, caller_number = ?, organisation = ?, category = ?, subject = ?, message = ?,
                      status = ?, priority = ?, assigned_to_user_id = ?, action_required = ?,
                      follow_up_at = ?, outcome = ?, completed_at = ?, updated_by_user_id = ?, revision = revision + 1
                 WHERE id = ?'
            );
            $update->execute([
                $receivedAt, $callerName, $callerEmail === '' ? null : $callerEmail, $callerNumber === '' ? null : $callerNumber,
                $organisation === '' ? null : $organisation, $category, $subject, $message === '' ? null : $message,
                $status, $priority, $assigneeId, $actionRequired ? 1 : 0,
                $followUpAt, $outcome === '' ? null : $outcome, $completedAt, $actorId, $callId,
            ]);

            if ($coreChanged) {
                $this->addEvent($callId, 'details_corrected', 'Corrected the recorded call details.', null, null, $actorId);
            }

            $changes = [
                ['received_time_changed', 'Changed when the call was received.', (string) $existing['received_at'], $receivedAt],
                ['status_changed', 'Changed the status.', (string) $existing['status'], $status],
                ['priority_changed', 'Changed the priority.', (string) $existing['priority'], $priority],
                ['assignment_changed', 'Changed the follow-up owner.', $this->userName($oldAssigneeId), $this->userName($assigneeId)],
                ['action_changed', 'Changed whether action is required.', (int) $existing['action_required'] ? 'Required' : 'Not required', $actionRequired ? 'Required' : 'Not required'],
                ['follow_up_changed', 'Changed the follow-up date.', $existing['follow_up_at'], $followUpAt],
            ];
            foreach ($changes as [$eventType, $message, $before, $after]) {
                if ((string) ($before ?? '') !== (string) ($after ?? '')) {
                    $this->addEvent($callId, $eventType, $message, $before === null ? null : (string) $before, $after === null ? null : (string) $after, $actorId);
                }
            }
            if ($outcome !== trim((string) ($existing['outcome'] ?? '')) && $outcome !== '') {
                $this->addEvent($callId, $isComplete ? 'completed' : 'outcome', $outcome, null, null, $actorId);
            }

            if ($assigneeId !== null && $assigneeId !== $oldAssigneeId && $assigneeId !== $actorId) {
                $this->notifications->create(
                    $assigneeId,
                    'call_log_assigned',
                    $this->reference($callId, (string) $existing['received_at']) . ' assigned to you',
                    (string) $existing['subject'],
                    '/tools/call-log?month=' . $this->localMonth((string) $existing['received_at']) . '#call-' . $callId,
                    $actorId
                );
            }
            $creatorId = $existing['created_by_user_id'] === null ? null : (int) $existing['created_by_user_id'];
            if ($creatorId !== null && $creatorId !== $actorId && ($status !== (string) $existing['status'] || $isComplete)) {
                $this->notifications->create(
                    $creatorId,
                    'call_log_updated',
                    $this->reference($callId, (string) $existing['received_at']) . ' was updated',
                    'Status: ' . $this->statusLabel($status),
                    '/tools/call-log?month=' . $this->localMonth((string) $existing['received_at']) . '#call-' . $callId,
                    $actorId
                );
            }
            if ($ownsTransaction) $this->db->commit();
        } catch (Throwable $throwable) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $batch ? [] : $this->detail($callId, $actor);
    }

    public function selection(array $payload, array $actor): array
    {
        $this->ensureOptionDefinitions();
        return (new OperationalLogSelection($this->db,'calls'))->apply($payload,$actor,
            fn(array $row) => $this->assertCanManage($row,$actor),
            fn(int $id,array $changes) => $this->update($id,$changes,$actor,true));
    }

    public function addNote(int $callId, string $message, array $actor): array
    {
        if (!ObserverAccess::canWriteModule($actor, 'call_log')) throw new InvalidArgumentException('Your Call Log access is view-only.');
        $call = $this->rawCall($callId);
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 3000) {
            throw new InvalidArgumentException('Write a note of up to 3,000 characters.');
        }
        $this->db->beginTransaction();
        try {
            $this->addEvent($callId, 'note', $message, null, null, (int) $actor['id']);
            $update = $this->db->prepare('UPDATE hub_call_logs SET updated_at = UTC_TIMESTAMP(), updated_by_user_id = ?, revision = revision + 1 WHERE id = ? AND deleted_at IS NULL');
            $update->execute([(int) $actor['id'], $callId]);
            if ($update->rowCount() !== 1) throw new InvalidArgumentException('This call is no longer available.');
            $actorId = (int) $actor['id'];
            $targets = array_values(array_unique(array_filter([
                $call['created_by_user_id'] === null ? null : (int) $call['created_by_user_id'],
                $call['assigned_to_user_id'] === null ? null : (int) $call['assigned_to_user_id'],
            ], static fn (?int $id): bool => $id !== null && $id !== $actorId)));
            foreach ($targets as $targetId) {
                $this->notifications->create(
                    $targetId,
                    'call_log_note',
                    'New note on ' . $this->reference($callId, (string) $call['received_at']),
                    mb_substr($message, 0, 180),
                    '/tools/call-log?month=' . $this->localMonth((string) $call['received_at']) . '#call-' . $callId,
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
        return $this->detail($callId, $actor);
    }

    public function adminSettings(array $actor): array
    {
        $this->assertCanManageDefinitions($actor);
        $this->ensureOptionDefinitions();

        $categories = $this->db->query(
            'SELECT d.id, d.name, d.colour, d.active, d.display_order, COUNT(c.id) AS call_count
             FROM hub_call_log_categories d
             LEFT JOIN hub_call_logs c ON c.category = d.name
             WHERE d.deleted_at IS NULL
             GROUP BY d.id, d.name, d.colour, d.active, d.display_order
             ORDER BY d.active DESC, d.display_order, d.name'
        )->fetchAll();
        foreach ($categories as &$category) {
            $category['id'] = (int) $category['id'];
            $category['active'] = (bool) $category['active'];
            $category['display_order'] = (int) $category['display_order'];
            $category['call_count'] = (int) $category['call_count'];
        }
        unset($category);

        $priorities = $this->db->query(
            'SELECT d.code, d.name, d.colour, d.behaviour, d.active, d.display_order,
                    COUNT(c.id) AS call_count
             FROM hub_call_log_priorities d
             LEFT JOIN hub_call_logs c ON c.priority = d.code
             WHERE d.deleted_at IS NULL
             GROUP BY d.code, d.name, d.colour, d.behaviour, d.active, d.display_order
             ORDER BY d.active DESC, d.display_order, d.name'
        )->fetchAll();
        foreach ($priorities as &$priority) {
            $priority['active'] = (bool) $priority['active'];
            $priority['display_order'] = (int) $priority['display_order'];
            $priority['call_count'] = (int) $priority['call_count'];
        }
        unset($priority);

        return [
            'categories' => $categories,
            'priorities' => $priorities,
            'behaviours' => [
                ['code' => 'standard', 'name' => 'Standard', 'description' => 'Normal display and notifications.'],
                ['code' => 'important', 'name' => 'Important', 'description' => 'Highlighted above standard calls.'],
                ['code' => 'urgent', 'name' => 'Urgent', 'description' => 'Alerts people with Call Log management power when logged.'],
            ],
            'stats' => [
                'active_categories' => count(array_filter($categories, static fn (array $item): bool => $item['active'])),
                'active_priorities' => count(array_filter($priorities, static fn (array $item): bool => $item['active'])),
                'total_calls' => (int) $this->db->query('SELECT COUNT(*) FROM hub_call_logs')->fetchColumn(),
            ],
        ];
    }

    public function saveCategory(?int $categoryId, array $payload, array $actor): array
    {
        $this->assertCanManageDefinitions($actor);
        $this->ensureOptionDefinitions();
        $name = $this->definitionName($payload['name'] ?? '', 80, 'category');
        $colour = $this->definitionColour($payload['colour'] ?? '');
        $displayOrder = $this->definitionOrder($payload['display_order'] ?? 0);
        $active = filter_var($payload['active'] ?? true, FILTER_VALIDATE_BOOL);
        $actorId = (int) $actor['id'];

        $this->db->beginTransaction();
        try {
            if ($categoryId === null) {
                $duplicate = $this->db->prepare('SELECT id FROM hub_call_log_categories WHERE name = ? LIMIT 1');
                $duplicate->execute([$name]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new InvalidArgumentException('A category with that name already exists.');
                }
                $statement = $this->db->prepare(
                    'INSERT INTO hub_call_log_categories
                        (name, colour, active, display_order, created_by_user_id, updated_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $statement->execute([$name, $colour, $active ? 1 : 0, $displayOrder, $actorId, $actorId]);
            } else {
                $statement = $this->db->prepare('SELECT * FROM hub_call_log_categories WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
                $statement->execute([$categoryId]);
                $existing = $statement->fetch();
                if (!$existing) {
                    throw new InvalidArgumentException('That call category could not be found.');
                }
                $duplicate = $this->db->prepare('SELECT id FROM hub_call_log_categories WHERE name = ? AND id <> ? LIMIT 1');
                $duplicate->execute([$name, $categoryId]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new InvalidArgumentException('A category with that name already exists.');
                }
                $this->assertDefinitionCanBeArchived('hub_call_log_categories', 'id', $categoryId, (bool) $existing['active'], $active, 'category');
                if ($name !== (string) $existing['name']) {
                    $rename = $this->db->prepare('UPDATE hub_call_logs SET category = ?, revision = revision + 1 WHERE category = ?');
                    $rename->execute([$name, (string) $existing['name']]);
                }
                $update = $this->db->prepare(
                    'UPDATE hub_call_log_categories
                     SET name = ?, colour = ?, active = ?, display_order = ?, updated_by_user_id = ?
                     WHERE id = ?'
                );
                $update->execute([$name, $colour, $active ? 1 : 0, $displayOrder, $actorId, $categoryId]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        $this->resetOptionCaches();
        return $this->adminSettings($actor);
    }

    public function savePriority(?string $priorityCode, array $payload, array $actor): array
    {
        $this->assertCanManageDefinitions($actor);
        $this->ensureOptionDefinitions();
        $name = $this->definitionName($payload['name'] ?? '', 60, 'priority');
        $colour = $this->definitionColour($payload['colour'] ?? '');
        $behaviour = strtolower(trim((string) ($payload['behaviour'] ?? 'standard')));
        if (!in_array($behaviour, ['standard', 'important', 'urgent'], true)) {
            throw new InvalidArgumentException('Choose a valid priority behaviour.');
        }
        $displayOrder = $this->definitionOrder($payload['display_order'] ?? 0);
        $active = filter_var($payload['active'] ?? true, FILTER_VALIDATE_BOOL);
        $actorId = (int) $actor['id'];

        $this->db->beginTransaction();
        try {
            if ($priorityCode === null) {
                $requestedCode = strtolower(trim((string) ($payload['code'] ?? '')));
                $code = $requestedCode === '' ? $this->availablePriorityCode($name) : $requestedCode;
                if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,19}$/', $code)) {
                    throw new InvalidArgumentException('Use 2 to 20 lowercase letters, numbers, dashes or underscores for the priority code.');
                }
                $duplicate = $this->db->prepare('SELECT code FROM hub_call_log_priorities WHERE code = ? OR name = ? LIMIT 1');
                $duplicate->execute([$code, $name]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new InvalidArgumentException('A priority with that code or name already exists.');
                }
                $statement = $this->db->prepare(
                    'INSERT INTO hub_call_log_priorities
                        (code, name, colour, behaviour, active, display_order, created_by_user_id, updated_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $statement->execute([$code, $name, $colour, $behaviour, $active ? 1 : 0, $displayOrder, $actorId, $actorId]);
            } else {
                $priorityCode = strtolower(trim($priorityCode));
                $statement = $this->db->prepare('SELECT * FROM hub_call_log_priorities WHERE code = ? AND deleted_at IS NULL FOR UPDATE');
                $statement->execute([$priorityCode]);
                $existing = $statement->fetch();
                if (!$existing) {
                    throw new InvalidArgumentException('That call priority could not be found.');
                }
                $duplicate = $this->db->prepare('SELECT code FROM hub_call_log_priorities WHERE name = ? AND code <> ? LIMIT 1');
                $duplicate->execute([$name, $priorityCode]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new InvalidArgumentException('A priority with that name already exists.');
                }
                $this->assertDefinitionCanBeArchived('hub_call_log_priorities', 'code', $priorityCode, (bool) $existing['active'], $active, 'priority');
                $update = $this->db->prepare(
                    'UPDATE hub_call_log_priorities
                     SET name = ?, colour = ?, behaviour = ?, active = ?, display_order = ?, updated_by_user_id = ?
                     WHERE code = ?'
                );
                $update->execute([$name, $colour, $behaviour, $active ? 1 : 0, $displayOrder, $actorId, $priorityCode]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        $this->resetOptionCaches();
        return $this->adminSettings($actor);
    }

    public function deleteCategory(int $categoryId, array $actor): array
    {
        $this->assertCanManageDefinitions($actor);
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT id, name, active FROM hub_call_log_categories WHERE id = ? AND deleted_at IS NULL FOR UPDATE'
            );
            $statement->execute([$categoryId]);
            $category = $statement->fetch();
            if (!$category) {
                throw new InvalidArgumentException('That call category has already been deleted or could not be found.');
            }
            $this->assertDefinitionCanBeDeleted(
                'hub_call_log_categories',
                'id',
                $categoryId,
                (bool) $category['active'],
                'category'
            );
            $this->db->prepare(
                'UPDATE hub_call_log_categories
                 SET active = 0, deleted_at = UTC_TIMESTAMP(), deleted_by_user_id = ?, updated_by_user_id = ?
                 WHERE id = ?'
            )->execute([(int) $actor['id'], (int) $actor['id'], $categoryId]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        $this->resetOptionCaches();
        return $this->adminSettings($actor);
    }

    public function deletePriority(string $priorityCode, array $actor): array
    {
        $this->assertCanManageDefinitions($actor);
        $priorityCode = strtolower(trim($priorityCode));
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT code, name, active FROM hub_call_log_priorities WHERE code = ? AND deleted_at IS NULL FOR UPDATE'
            );
            $statement->execute([$priorityCode]);
            $priority = $statement->fetch();
            if (!$priority) {
                throw new InvalidArgumentException('That call priority has already been deleted or could not be found.');
            }
            $this->assertDefinitionCanBeDeleted(
                'hub_call_log_priorities',
                'code',
                $priorityCode,
                (bool) $priority['active'],
                'priority'
            );
            $this->db->prepare(
                'UPDATE hub_call_log_priorities
                 SET active = 0, deleted_at = UTC_TIMESTAMP(), deleted_by_user_id = ?, updated_by_user_id = ?
                 WHERE code = ?'
            )->execute([(int) $actor['id'], (int) $actor['id'], $priorityCode]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        $this->resetOptionCaches();
        return $this->adminSettings($actor);
    }

    private function call(int $callId, array $actor): array
    {
        $statement = $this->db->prepare(
            "SELECT c.id, c.received_at, c.caller_name, c.caller_email, c.caller_number, c.organisation,
                    c.category, c.priority, c.subject, c.message, c.action_required, c.status,
                    c.assigned_to_user_id, c.follow_up_at, c.outcome, c.created_by_user_id,
                    c.updated_by_user_id, c.completed_at, c.revision, c.deleted_at,
                    DATE_FORMAT(c.received_at, '%Y-%m-%dT%H:%i:%sZ') AS received_at_iso,
                    DATE_FORMAT(c.follow_up_at, '%Y-%m-%dT%H:%i:%sZ') AS follow_up_at_iso,
                    DATE_FORMAT(c.completed_at, '%Y-%m-%dT%H:%i:%sZ') AS completed_at_iso,
                    DATE_FORMAT(c.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(c.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(creator.display_name, ''), creator.username,
                             IF(c.legacy_source_key IS NULL, 'Former user', 'Spreadsheet import')) AS created_by_name,
                    COALESCE(NULLIF(assignee.display_name, ''), assignee.username, '') AS assigned_to_name,
                    (c.status <> 'completed' AND c.follow_up_at IS NOT NULL AND c.follow_up_at < UTC_TIMESTAMP()) AS overdue
             FROM hub_call_logs c
             LEFT JOIN users creator ON creator.id = c.created_by_user_id
             LEFT JOIN users assignee ON assignee.id = c.assigned_to_user_id
             WHERE c.id = ? LIMIT 1"
        );
        $statement->execute([$callId]);
        $call = $statement->fetch();
        if (!$call || ($call['deleted_at'] !== null && !OperationalLogSelection::manager('calls',$actor))) {
            throw new InvalidArgumentException('That call record could not be found.');
        }
        return $this->normaliseCall($call, $actor);
    }

    private function rawCall(int $callId): array
    {
        $statement = $this->db->prepare('SELECT * FROM hub_call_logs WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        $statement->execute([$callId]);
        $call = $statement->fetch();
        if (!$call) {
            throw new InvalidArgumentException('That call record could not be found.');
        }
        return $call;
    }

    private function ensureLegacyImport(): void
    {
        if ($this->legacyImportChecked) {
            return;
        }
        $this->legacyImportChecked = true;

        $marker = $this->db->prepare(
            'SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? LIMIT 1'
        );
        $marker->execute([self::LEGACY_IMPORT_KEY]);
        $markerValue = $marker->fetchColumn();
        if (is_string($markerValue) && str_starts_with($markerValue, 'complete:')) {
            return;
        }

        $sourcePath = dirname(__DIR__) . '/database/imports/call-log-2025.json';
        if (!is_file($sourcePath) || is_link($sourcePath)) {
            throw new RuntimeException('The historical Call Log import file is missing or unsafe.');
        }
        $source = file_get_contents($sourcePath);
        if ($source === false) {
            throw new RuntimeException('The historical Call Log import file could not be read.');
        }
        $import = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        $rows = is_array($import['rows'] ?? null) ? $import['rows'] : [];
        $expectedRows = (int) ($import['expected_rows'] ?? 0);
        $importCategories = is_array($import['categories'] ?? null) ? $import['categories'] : [];
        if (($import['import_key'] ?? null) !== self::LEGACY_IMPORT_KEY
            || $expectedRows < 1
            || count($rows) !== $expectedRows
            || array_diff($importCategories, self::CATEGORIES) !== []
            || array_diff(self::CATEGORIES, $importCategories) !== []) {
            throw new RuntimeException('The historical Call Log import file did not pass validation.');
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                "INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value)
                 VALUES (?, 'running')"
            )->execute([self::LEGACY_IMPORT_KEY]);
            $lockedMarker = $this->db->prepare(
                'SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE'
            );
            $lockedMarker->execute([self::LEGACY_IMPORT_KEY]);
            $lockedValue = $lockedMarker->fetchColumn();
            if (is_string($lockedValue) && str_starts_with($lockedValue, 'complete:')) {
                $this->db->commit();
                return;
            }

            $insert = $this->db->prepare(
                'INSERT IGNORE INTO hub_call_logs
                    (legacy_source_key, received_at, caller_name, caller_email, caller_number,
                     organisation, category, priority, subject, message, action_required,
                     status, completed_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $event = $this->db->prepare(
                'INSERT INTO hub_call_log_events
                    (call_id, event_type, message, actor_user_id, created_at)
                 VALUES (?, ?, ?, NULL, ?)'
            );

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new RuntimeException('The historical Call Log contains an invalid row.');
                }
                $category = trim((string) ($row['category'] ?? ''));
                $sourceKey = trim((string) ($row['legacy_source_key'] ?? ''));
                $receivedAt = trim((string) ($row['received_at'] ?? ''));
                if (!in_array($category, self::CATEGORIES, true)
                    || $sourceKey === ''
                    || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $receivedAt)) {
                    throw new RuntimeException('The historical Call Log contains an invalid row.');
                }
                $insert->execute([
                    mb_substr($sourceKey, 0, 190),
                    $receivedAt,
                    mb_substr(trim((string) ($row['caller_name'] ?? 'Not recorded')), 0, 160),
                    $this->nullableImportText($row['caller_email'] ?? null, 254),
                    $this->nullableImportText($row['caller_number'] ?? null, 80),
                    $this->nullableImportText($row['organisation'] ?? null, 160),
                    $category,
                    in_array(($row['priority'] ?? null), self::PRIORITIES, true) ? $row['priority'] : 'normal',
                    mb_substr(trim((string) ($row['subject'] ?? ($category . ' call'))), 0, 180),
                    $this->nullableImportText($row['message'] ?? null, 5000),
                    !empty($row['action_required']) ? 1 : 0,
                    in_array(($row['status'] ?? null), self::STATUSES, true) ? $row['status'] : 'completed',
                    $row['completed_at'] ?? $receivedAt,
                    $receivedAt,
                    $receivedAt,
                ]);
                if ($insert->rowCount() === 1) {
                    $event->execute([
                        (int) $this->db->lastInsertId(),
                        'imported',
                        'Imported from the previous Call Log workbook.',
                        $receivedAt,
                    ]);
                }
            }

            $count = $this->db->query(
                "SELECT COUNT(*) FROM hub_call_logs WHERE legacy_source_key LIKE 'call-log-2025:%'"
            )->fetchColumn();
            if ((int) $count !== $expectedRows) {
                throw new RuntimeException('The historical Call Log import did not complete.');
            }
            $this->db->prepare(
                'UPDATE hub_portal_settings SET setting_value = ? WHERE setting_key = ?'
            )->execute(['complete:' . $expectedRows, self::LEGACY_IMPORT_KEY]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    private function nullableImportText(mixed $value, int $limit): ?string
    {
        $text = trim((string) ($value ?? ''));
        return $text === '' ? null : mb_substr($text, 0, $limit);
    }

    private function normaliseCreate(array $payload): array
    {
        $this->ensureOptionDefinitions();
        $callerName = trim((string) ($payload['caller_name'] ?? ''));
        $callerEmail = trim((string) ($payload['caller_email'] ?? ''));
        $callerNumber = trim((string) ($payload['caller_number'] ?? ''));
        $organisation = trim((string) ($payload['organisation'] ?? ''));
        $subject = trim((string) ($payload['subject'] ?? ''));
        $message = trim((string) ($payload['message'] ?? ''));
        if (mb_strlen($callerName) < 2 || mb_strlen($callerName) > 160) {
            throw new InvalidArgumentException('Enter the caller’s name (2 to 160 characters).');
        }
        if ($callerNumber === '') {
            throw new InvalidArgumentException('Enter the caller’s phone number.');
        }
        if (mb_strlen($callerEmail) > 254 || mb_strlen($callerNumber) > 80 || mb_strlen($organisation) > 160) {
            throw new InvalidArgumentException('The email, phone number or organisation is too long.');
        }
        if (mb_strlen($subject) < 3 || mb_strlen($subject) > 180) {
            throw new InvalidArgumentException('Enter a call subject between 3 and 180 characters.');
        }
        if (mb_strlen($message) > 5000) {
            throw new InvalidArgumentException('Keep call notes under 5,000 characters.');
        }
        $category = trim((string) ($payload['category'] ?? $this->defaultCategoryName()));
        $priority = strtolower(trim((string) ($payload['priority'] ?? $this->defaultPriorityCode())));
        if (!$this->categoryIsActive($category)) {
            throw new InvalidArgumentException('Choose a valid call category.');
        }
        if (!$this->priorityIsActive($priority)) {
            throw new InvalidArgumentException('Choose a valid call priority.');
        }
        $assigneeId = $this->nullablePositiveInt($payload['assigned_to_user_id'] ?? null);
        if ($assigneeId !== null) {
            $this->activeUser($assigneeId);
        }
        $actionRequired = filter_var($payload['action_required'] ?? false, FILTER_VALIDATE_BOOL)
            || $assigneeId !== null
            || trim((string) ($payload['follow_up_at'] ?? '')) !== '';
        return [
            'received_at' => $this->parseLocalDateTime($payload['received_at'] ?? null, 'received date')
                ?? gmdate('Y-m-d H:i:s'),
            'caller_name' => $callerName,
            'caller_email' => $callerEmail === '' ? null : $callerEmail,
            'caller_number' => $callerNumber,
            'organisation' => $organisation === '' ? null : $organisation,
            'category' => $category,
            'priority' => $priority,
            'subject' => $subject,
            'message' => $message === '' ? null : $message,
            'action_required' => $actionRequired,
            'status' => $actionRequired ? 'follow_up' : 'open',
            'assigned_to_user_id' => $assigneeId,
            'follow_up_at' => $this->parseLocalDateTime($payload['follow_up_at'] ?? null, 'follow-up date', true),
        ];
    }

    private function normaliseCall(array $call, array $actor): array
    {
        $call['id'] = (int) $call['id'];
        $call['revision'] = (int) ($call['revision'] ?? 1);
        foreach (['assigned_to_user_id', 'created_by_user_id', 'updated_by_user_id'] as $key) {
            $call[$key] = ($call[$key] ?? null) === null ? null : (int) $call[$key];
        }
        $call['action_required'] = (bool) $call['action_required'];
        $call['overdue'] = (bool) ($call['overdue'] ?? false);
        $call['received_at'] = (string) ($call['received_at_iso'] ?? $call['received_at']);
        $call['follow_up_at'] = $call['follow_up_at_iso'] ?? null;
        $call['completed_at'] = $call['completed_at_iso'] ?? null;
        unset($call['received_at_iso'], $call['follow_up_at_iso'], $call['completed_at_iso']);
        $call['reference'] = $this->reference($call['id'], $call['received_at']);
        $call['month'] = $this->localMonth($call['received_at']);
        $call['received_label'] = (new DateTimeImmutable($call['received_at']))
            ->setTimezone($this->timezone)
            ->format('j M Y, H:i');
        $categoryDefinition = $this->categoryOption((string) $call['category']);
        $priorityDefinition = $this->priorityOption((string) $call['priority']);
        $call['category_colour'] = (string) ($categoryDefinition['colour'] ?? '#718096');
        $call['category_active'] = (bool) ($categoryDefinition['active'] ?? false);
        $call['priority_label'] = (string) ($priorityDefinition['name'] ?? $this->statusLabel((string) $call['priority']));
        $call['priority_colour'] = (string) ($priorityDefinition['colour'] ?? '#718096');
        $call['priority_behaviour'] = (string) ($priorityDefinition['behaviour'] ?? 'standard');
        $call['priority_active'] = (bool) ($priorityDefinition['active'] ?? false);
        $actorId = (int) ($actor['id'] ?? 0);
        $call['can_add_note'] = $actorId > 0 && ObserverAccess::canWriteModule($actor, 'call_log');
        $call['can_manage'] = empty($call['deleted_at']) && ObserverAccess::canWriteModule($actor, 'call_log')
            && (!empty($actor['can_manage_calls'])
                || $call['created_by_user_id'] === $actorId
                || $call['assigned_to_user_id'] === $actorId);
        return $call;
    }

    private function assertCanManage(array $call, array $actor): void
    {
        $actorId = (int) ($actor['id'] ?? 0);
        if (!ObserverAccess::canWriteModule($actor, 'call_log') || (int)($actor['id'] ?? 0) < 1 || (empty($actor['can_manage_calls'])
            && (int) ($call['created_by_user_id'] ?? 0) !== $actorId
            && (int) ($call['assigned_to_user_id'] ?? 0) !== $actorId)) {
            throw new InvalidArgumentException('Only the logger, assigned owner or someone with Call Log management power can manage this call.');
        }
    }

    private function addEvent(int $callId, string $type, string $message, ?string $old, ?string $new, ?int $actorId): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO hub_call_log_events
                (call_id, event_type, message, old_value, new_value, actor_user_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $callId, mb_substr($type, 0, 40), $message,
            $old === null ? null : mb_substr($old, 0, 255),
            $new === null ? null : mb_substr($new, 0, 255), $actorId,
        ]);
    }

    private function notifyNewCall(int $callId, array $data, array $actor): void
    {
        $actorId = (int) $actor['id'];
        $priority = $this->priorityOption((string) $data['priority']);
        $urgent = ($priority['behaviour'] ?? 'standard') === 'urgent';
        $targets = [];
        if ($data['assigned_to_user_id'] !== null && $data['assigned_to_user_id'] !== $actorId) {
            $targets[] = $data['assigned_to_user_id'];
        }
        if ($urgent) {
            $targets = [...$targets, ...$this->managerIds()];
        }
        $targets = array_values(array_unique(array_filter($targets, static fn (int $id): bool => $id !== $actorId)));
        foreach ($targets as $targetId) {
            $this->notifications->create(
                $targetId,
                'call_log_created',
                ($urgent ? 'Urgent call: ' : '') . $data['subject'],
                $data['caller_name'] . ($data['organisation'] ? ' · ' . $data['organisation'] : ''),
                '/tools/call-log?month=' . $this->localMonth($data['received_at']) . '#call-' . $callId,
                $actorId
            );
        }
    }

    private function ensureOptionDefinitions(): void
    {
        if ($this->optionDefinitionsChecked) {
            return;
        }
        $this->optionDefinitionsChecked = true;
    }

    private function categoryOptions(bool $includeInactive = true): array
    {
        $this->ensureOptionDefinitions();
        if ($this->categoryOptionsCache === null) {
            $rows = $this->db->query(
                'SELECT id, name, colour, active, display_order, deleted_at
                 FROM hub_call_log_categories
                 ORDER BY display_order, name'
            )->fetchAll();
            foreach ($rows as &$row) {
                $row['id'] = (int) $row['id'];
                $row['active'] = (bool) $row['active'];
                $row['deleted'] = $row['deleted_at'] !== null;
                $row['display_order'] = (int) $row['display_order'];
                unset($row['deleted_at']);
            }
            unset($row);
            $this->categoryOptionsCache = $rows;
        }
        if ($includeInactive) {
            return $this->categoryOptionsCache;
        }
        return array_values(array_filter(
            $this->categoryOptionsCache,
            static fn (array $item): bool => $item['active'] && !$item['deleted']
        ));
    }

    private function priorityOptions(bool $includeInactive = true): array
    {
        $this->ensureOptionDefinitions();
        if ($this->priorityOptionsCache === null) {
            $rows = $this->db->query(
                'SELECT code, name, colour, behaviour, active, display_order, deleted_at
                 FROM hub_call_log_priorities
                 ORDER BY display_order, name'
            )->fetchAll();
            foreach ($rows as &$row) {
                $row['active'] = (bool) $row['active'];
                $row['deleted'] = $row['deleted_at'] !== null;
                $row['display_order'] = (int) $row['display_order'];
                unset($row['deleted_at']);
            }
            unset($row);
            $this->priorityOptionsCache = $rows;
        }
        if ($includeInactive) {
            return $this->priorityOptionsCache;
        }
        return array_values(array_filter(
            $this->priorityOptionsCache,
            static fn (array $item): bool => $item['active'] && !$item['deleted']
        ));
    }

    private function categoryChoices(array $includedNames = []): array
    {
        $included = array_fill_keys(array_map('strval', $includedNames), true);
        return array_values(array_filter(
            $this->categoryOptions(),
            static fn (array $item): bool => ($item['active'] && !$item['deleted']) || isset($included[(string) $item['name']])
        ));
    }

    private function priorityChoices(array $includedCodes = []): array
    {
        $included = array_fill_keys(array_map('strval', $includedCodes), true);
        return array_values(array_filter(
            $this->priorityOptions(),
            static fn (array $item): bool => ($item['active'] && !$item['deleted']) || isset($included[(string) $item['code']])
        ));
    }

    private function categoryOption(string $name): ?array
    {
        foreach ($this->categoryOptions() as $option) {
            if ((string) $option['name'] === $name) {
                return $option;
            }
        }
        return null;
    }

    private function priorityOption(string $code): ?array
    {
        foreach ($this->priorityOptions() as $option) {
            if ((string) $option['code'] === $code) {
                return $option;
            }
        }
        return null;
    }

    private function categoryIsActive(string $name): bool
    {
        $option = $this->categoryOption($name);
        return (bool) ($option['active'] ?? false) && empty($option['deleted']);
    }

    private function priorityIsActive(string $code): bool
    {
        $option = $this->priorityOption($code);
        return (bool) ($option['active'] ?? false) && empty($option['deleted']);
    }

    private function defaultCategoryName(): string
    {
        $options = $this->categoryOptions(false);
        foreach ($options as $option) {
            if ((string) $option['name'] === 'Accidental') {
                return 'Accidental';
            }
        }
        return (string) ($options[0]['name'] ?? 'General');
    }

    private function defaultPriorityCode(): string
    {
        $options = $this->priorityOptions(false);
        foreach ($options as $option) {
            if ((string) $option['code'] === 'normal') {
                return 'normal';
            }
        }
        return (string) ($options[0]['code'] ?? 'normal');
    }

    private function definitionName(mixed $value, int $limit, string $label): string
    {
        $name = preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';
        if (mb_strlen($name) < 2 || mb_strlen($name) > $limit) {
            throw new InvalidArgumentException('Enter a ' . $label . ' name between 2 and ' . $limit . ' characters.');
        }
        return $name;
    }

    private function definitionColour(mixed $value): string
    {
        $colour = strtoupper(trim((string) $value));
        if (!preg_match('/^#[0-9A-F]{6}$/', $colour)) {
            throw new InvalidArgumentException('Choose a valid six-digit colour.');
        }
        return $colour;
    }

    private function definitionOrder(mixed $value): int
    {
        $order = filter_var($value, FILTER_VALIDATE_INT);
        if ($order === false || $order < 0 || $order > 9999) {
            throw new InvalidArgumentException('Display order must be between 0 and 9,999.');
        }
        return (int) $order;
    }

    private function availablePriorityCode(string $name): string
    {
        $base = strtolower($name);
        $base = preg_replace('/[^a-z0-9]+/', '-', $base) ?? '';
        $base = trim($base, '-');
        $base = mb_substr($base === '' ? 'priority' : $base, 0, 20);
        $candidate = $base;
        $suffix = 2;
        $statement = $this->db->prepare('SELECT COUNT(*) FROM hub_call_log_priorities WHERE code = ?');
        while (true) {
            $statement->execute([$candidate]);
            if ((int) $statement->fetchColumn() === 0) {
                return $candidate;
            }
            $ending = '-' . $suffix++;
            $candidate = mb_substr($base, 0, 20 - mb_strlen($ending)) . $ending;
        }
    }

    private function assertDefinitionCanBeArchived(
        string $table,
        string $keyColumn,
        int|string $key,
        bool $wasActive,
        bool $willBeActive,
        string $label
    ): void {
        if (!$wasActive || $willBeActive) {
            return;
        }
        $statement = $this->db->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE active = 1 AND {$keyColumn} <> ?"
        );
        $statement->execute([$key]);
        if ((int) $statement->fetchColumn() === 0) {
            throw new InvalidArgumentException('Keep at least one active ' . $label . '.');
        }
    }

    private function assertDefinitionCanBeDeleted(
        string $table,
        string $keyColumn,
        int|string $key,
        bool $wasActive,
        string $label
    ): void {
        if (!$wasActive) {
            return;
        }
        $statement = $this->db->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE active = 1 AND deleted_at IS NULL AND {$keyColumn} <> ?"
        );
        $statement->execute([$key]);
        if ((int) $statement->fetchColumn() === 0) {
            throw new InvalidArgumentException('Keep at least one active ' . $label . '.');
        }
    }

    private function assertCanManageDefinitions(array $actor): void
    {
        if (empty($actor['can_manage_calls'])) {
            throw new InvalidArgumentException('You do not have permission to manage Call Log settings.');
        }
    }

    private function resetOptionCaches(): void
    {
        $this->categoryOptionsCache = null;
        $this->priorityOptionsCache = null;
    }

    private function activeUsers(): array
    {
        $users = $this->db->query(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position
             FROM users WHERE active = 1
             ORDER BY FIELD(position, 'Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'), display_name, username"
        )->fetchAll();
        foreach ($users as &$user) {
            $user['id'] = (int) $user['id'];
        }
        unset($user);
        return $users;
    }

    private function activeUser(int $userId): array
    {
        $statement = $this->db->prepare('SELECT id, username, display_name FROM users WHERE id = ? AND active = 1 LIMIT 1');
        $statement->execute([$userId]);
        $user = $statement->fetch();
        if (!$user) {
            throw new InvalidArgumentException('Choose an active account for the follow-up owner.');
        }
        return $user;
    }

    private function userName(?int $userId): ?string
    {
        if ($userId === null) {
            return null;
        }
        $statement = $this->db->prepare('SELECT username, display_name FROM users WHERE id = ? LIMIT 1');
        $statement->execute([$userId]);
        $user = $statement->fetch();
        return $user ? trim((string) ($user['display_name'] ?: $user['username'])) : 'Former user';
    }

    private function managerIds(): array
    {
        $statement = $this->db->query(
            "SELECT DISTINCT u.id
             FROM users u
             WHERE u.active = 1 AND (
                 u.position = 'Administrator'
                 OR (
                     NOT EXISTS (
                         SELECT 1 FROM hub_user_capabilities denied
                         WHERE denied.user_id = u.id AND denied.capability = 'manage_calls' AND denied.effect = 'deny'
                     )
                     AND (
                         EXISTS (
                             SELECT 1 FROM hub_position_capabilities pc
                             WHERE pc.position_name = u.position AND pc.capability = 'manage_calls'
                         )
                         OR EXISTS (
                             SELECT 1 FROM hub_user_capabilities granted
                             WHERE granted.user_id = u.id AND granted.capability = 'manage_calls' AND granted.effect = 'grant'
                         )
                     )
                 )
             )"
        );
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function nullablePositiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        return $id !== false && $id > 0 ? (int) $id : null;
    }

    private function parseLocalDateTime(mixed $value, string $label, bool $nullable = false): ?string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            if ($nullable) {
                return null;
            }
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $raw, $this->timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidArgumentException('Choose a valid ' . $label . '.');
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function monthContext(?string $rawMonth): array
    {
        $current = new DateTimeImmutable('first day of this month 00:00:00', $this->timezone);
        $month = is_string($rawMonth) && preg_match('/^\d{4}-\d{2}$/', $rawMonth)
            ? DateTimeImmutable::createFromFormat('!Y-m', $rawMonth, $this->timezone)
            : false;
        if (!$month) {
            $month = $current;
        }
        $month = $month->setTime(0, 0);
        $next = $month->modify('+1 month');
        $utc = new DateTimeZone('UTC');
        return [
            'month' => $month->format('Y-m'),
            'label' => $month->format('F Y'),
            'start_utc' => $month->setTimezone($utc)->format('Y-m-d H:i:s'),
            'end_utc' => $next->setTimezone($utc)->format('Y-m-d H:i:s'),
            'previous_month' => $month->modify('-1 month')->format('Y-m'),
            'next_month' => $month < $current ? $next->format('Y-m') : null,
            'current_month' => $current->format('Y-m'),
        ];
    }

    private function reference(int $callId, string $receivedAt): string
    {
        $period = str_replace('-', '', substr($this->localMonth($receivedAt), 2));
        return 'CALL-' . $period . '-' . str_pad((string) $callId, 5, '0', STR_PAD_LEFT);
    }

    private function localMonth(string $utcDate): string
    {
        return (new DateTimeImmutable($utcDate, new DateTimeZone('UTC')))
            ->setTimezone($this->timezone)
            ->format('Y-m');
    }

    private function statusLabel(string $status): string
    {
        return ucfirst(str_replace('_', ' ', $status));
    }
}
