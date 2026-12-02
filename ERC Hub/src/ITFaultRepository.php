<?php

declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/OperationalLogSelection.php';

final class ITFaultRepository
{
    private const CATEGORIES = ['Issue', 'Suggestion'];
    private const COMPONENTS = ['Hardware', 'Software', 'Network', 'Headset'];
    private const ASSETS = ['Pod 1', 'Pod 2', 'Pod 3', 'Pod 4', 'Pod 5', 'Pod 6', 'Pod 7', 'Pod 8', 'Pod 9', 'Pod 10'];
    private const ALL_PODS = 'All Pods';
    private const PRIORITIES = ['low', 'normal', 'high', 'critical'];
    private const STATUSES = ['open', 'investigating', 'waiting', 'resolved', 'closed'];

    private readonly DateTimeZone $timezone;

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationRepository $notifications,
        string $timezone = 'Europe/London'
    ) {
        $this->timezone = new DateTimeZone($timezone);
    }

    public function overview(array $actor, ?string $rawMonth = null, bool $deleted = false): array
    {
        $this->assertCanView($actor);
        if ($deleted && !OperationalLogSelection::manager('faults',$actor)) throw new InvalidArgumentException('Viewing deleted entries requires IT Log management power.');
        $period = $this->monthContext($rawMonth);
        $canManage = OperationalLogSelection::manager('faults',$actor);
        $parameters = [$period['start_utc'], $period['end_utc']];
        $conditions = ['f.created_at >= ?', 'f.created_at < ?', $deleted ? 'f.deleted_at IS NOT NULL' : 'f.deleted_at IS NULL'];
        $where = 'WHERE ' . implode(' AND ', $conditions);

        $statement = $this->db->prepare(
            "SELECT f.id, f.title, f.description, f.category, f.component, f.legacy_category,
                    f.priority, f.status, f.location, f.asset_name, f.reporter_user_id,
                    f.source_reporter_name, f.source_reported_on, f.legacy_source_key, f.assigned_to_user_id,
                    f.resolution_note, f.resolved_by_user_id, f.revision, f.deleted_at,
                    DATE_FORMAT(f.resolved_at, '%Y-%m-%dT%H:%i:%sZ') AS resolved_at,
                    DATE_FORMAT(f.occurred_at, '%Y-%m-%dT%H:%i:%sZ') AS occurred_at,
                    DATE_FORMAT(f.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(f.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(f.source_reporter_name, ''), NULLIF(reporter.display_name, ''), reporter.username, 'Former user') AS reporter_name,
                    COALESCE(NULLIF(assignee.display_name, ''), assignee.username, '') AS assignee_name
             FROM hub_it_faults f
             LEFT JOIN users reporter ON reporter.id = f.reporter_user_id
             LEFT JOIN users assignee ON assignee.id = f.assigned_to_user_id
             $where
             ORDER BY f.created_at DESC, f.id DESC
             LIMIT 500"
        );
        $statement->execute($parameters);
        $faults = array_map([$this, 'normaliseFault'], $statement->fetchAll());

        $stats = ['active' => 0, 'open' => 0, 'investigating' => 0, 'waiting' => 0, 'resolved' => 0];
        foreach ($faults as $fault) {
            if (in_array($fault['status'], ['open', 'investigating', 'waiting'], true)) {
                $stats['active']++;
            }
            if (array_key_exists($fault['status'], $stats)) {
                $stats[$fault['status']]++;
            }
        }

        return [
            'faults' => $faults,
            'stats' => $stats,
            'categories' => self::CATEGORIES,
            'components' => self::COMPONENTS,
            'assets' => self::ASSETS,
            'priorities' => self::PRIORITIES,
            'statuses' => self::STATUSES,
            'timezone' => $this->timezone->getName(),
            'can_manage' => $canManage,
            'month' => $period['month'],
            'month_label' => $period['label'],
            'previous_month' => $period['previous_month'],
            'next_month' => $period['next_month'],
            'current_month' => $period['current_month'],
            'deleted' => $deleted,
        ];
    }

    public function detail(int $faultId, array $actor): array
    {
        $this->assertCanView($actor);
        $fault = $this->rawFault($faultId, OperationalLogSelection::manager('faults',$actor));
        $statement = $this->db->prepare(
            "SELECT e.id, e.event_type, e.message, e.old_value, e.new_value, e.actor_user_id,
                    DATE_FORMAT(e.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, 'System') AS actor_name
             FROM hub_it_fault_events e
             LEFT JOIN users u ON u.id = e.actor_user_id
             WHERE e.fault_id = ?
             ORDER BY e.created_at ASC, e.id ASC"
        );
        $statement->execute([$faultId]);
        $events = $statement->fetchAll();
        foreach ($events as &$event) {
            $event['id'] = (int) $event['id'];
            $event['actor_user_id'] = $event['actor_user_id'] === null ? null : (int) $event['actor_user_id'];
        }
        unset($event);

        return [
            'fault' => $this->fault($faultId),
            'events' => $events,
            'can_comment' => ObserverAccess::canWriteModule($actor, 'it_faults'),
            'can_manage' => OperationalLogSelection::manager('faults',$actor) && empty($fault['deleted_at']),
            'priorities' => self::PRIORITIES,
            'statuses' => self::STATUSES,
        ];
    }

    public function create(int $userId, array $payload, array $actor): array
    {
        if (!ObserverAccess::canWriteModule($actor, 'it_faults')) throw new InvalidArgumentException('Your IT Log access is view-only.');
        $data = $this->normaliseEntryFields($payload);
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'INSERT INTO hub_it_faults
                    (title, description, category, component, priority, location, asset_name, reporter_user_id, occurred_at,
                     created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            $statement->execute([
                $data['title'], $data['description'], $data['category'], $data['component'], $data['priority'],
                $data['location'], $data['asset_name'], $userId, $data['occurred_at'],
            ]);
            $faultId = (int) $this->db->lastInsertId();
            $this->addEvent(
                $faultId,
                'created',
                'Added this IT log entry.',
                null,
                null,
                $userId
            );

            $reporter = trim((string) (($actor['display_name'] ?? '') ?: ($actor['username'] ?? 'A colleague')));
            foreach ($this->managerIds() as $managerId) {
                if ($managerId === $userId) {
                    continue;
                }
                $this->notifications->create(
                    $managerId,
                    'it_fault_reported',
                    $data['priority'] === 'critical' ? 'Critical IT issue reported' : 'New IT log entry',
                    $reporter . ': ' . $data['title'],
                    '/tools/it-faults#fault-' . $faultId,
                    $userId
                );
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->fault($faultId);
    }

    public function update(int $faultId, array $payload, array $actor, bool $batch = false): array
    {
        if (!OperationalLogSelection::manager('faults',$actor)) {
            throw new RuntimeException('You do not have permission to manage IT faults.');
        }
        if (array_key_exists('assigned_to_user_id', $payload)) {
            throw new InvalidArgumentException('Assigned owners are no longer used in IT Faults. Refresh this page and try again.');
        }
        $existing = $this->rawFault($faultId);
        $editableFields = ['title', 'description', 'category', 'component', 'location', 'asset_name', 'occurred_at'];
        $hasEntryFields = (bool) array_intersect(array_keys($payload), $editableFields);
        if ($hasEntryFields || array_key_exists('revision', $payload)) {
            $revision = $payload['revision'] ?? null;
            if ((!is_int($revision) && !is_string($revision)) || filter_var($revision, FILTER_VALIDATE_INT) === false
                || (int) $revision !== (int) $existing['revision']) {
                throw new InvalidArgumentException('This IT entry has changed. Reopen it to load the latest version before editing.');
            }
        }
        $entryFields = array_intersect_key($existing, array_flip($editableFields));
        $entryChanges = [];
        if ($hasEntryFields) {
            $validated = $this->normaliseEntryFields($payload, $existing);
            foreach ($editableFields as $field) {
                if (!array_key_exists($field, $payload)) continue;
                $entryFields[$field] = $validated[$field];
                if ((string) $entryFields[$field] !== (string) $existing[$field]) {
                    $entryChanges[$field] = ['before' => $existing[$field], 'after' => $entryFields[$field]];
                }
            }
        }
        $status = strtolower(trim((string) ($payload['status'] ?? $existing['status'])));
        $priority = strtolower(trim((string) ($payload['priority'] ?? $existing['priority'])));
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Choose a valid fault status.');
        }
        if (!in_array($priority, self::PRIORITIES, true)) {
            throw new InvalidArgumentException('Choose a valid fault priority.');
        }

        $resolution = trim((string) ($payload['resolution_note'] ?? $existing['resolution_note'] ?? ''));
        if (mb_strlen($resolution) > 5000) {
            throw new InvalidArgumentException('Keep the resolution note under 5,000 characters.');
        }
        $isComplete = in_array($status, ['resolved', 'closed'], true);
        if ($isComplete && mb_strlen($resolution) < 3) {
            throw new InvalidArgumentException('Add a resolution note before resolving or closing the fault.');
        }

        $actorId = (int) $actor['id'];
        $wasComplete = in_array((string) $existing['status'], ['resolved', 'closed'], true);
        $statusChanged = $status !== (string) $existing['status'];
        $priorityChanged = $priority !== (string) $existing['priority'];
        $resolutionChanged = $isComplete && $resolution !== (string) ($existing['resolution_note'] ?? '');
        if (!$statusChanged && !$priorityChanged && !$resolutionChanged && !$entryChanges) {
            return $batch ? [] : $this->detail($faultId, $actor);
        }

        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'UPDATE hub_it_faults
                 SET status = ?, priority = ?, resolution_note = ?,
                     resolved_by_user_id = ?, resolved_at = ?, title = ?, description = ?, category = ?,
                     component = ?, location = ?, asset_name = ?, occurred_at = ?, updated_at = UTC_TIMESTAMP(), revision = revision + 1
                 WHERE id = ? AND deleted_at IS NULL AND revision = ?'
            );
            $statement->execute([
                $status,
                $priority,
                $isComplete ? $resolution : null,
                $isComplete ? ($wasComplete ? $existing['resolved_by_user_id'] : $actorId) : null,
                $isComplete ? ($wasComplete ? $existing['resolved_at'] : gmdate('Y-m-d H:i:s')) : null,
                $entryFields['title'], $entryFields['description'], $entryFields['category'],
                $entryFields['component'], $entryFields['location'], $entryFields['asset_name'], $entryFields['occurred_at'],
                $faultId,
                (int) $existing['revision'],
            ]);
            if ($statement->rowCount() !== 1) throw new InvalidArgumentException('This IT entry changed or is no longer available. Reopen it before editing.');

            if ($entryChanges) {
                $labels = ['title' => 'Title', 'description' => 'Details', 'category' => 'Category',
                    'component' => 'Component', 'location' => 'Location', 'asset_name' => 'Device / Asset', 'occurred_at' => 'Occurred At'];
                $changes = [];
                foreach ($entryChanges as $field => $change) {
                    if ($field === 'occurred_at') {
                        $change['before'] = $this->localTimestampLabel($change['before']);
                        $change['after'] = $this->localTimestampLabel($change['after']);
                    }
                    $changes[] = $labels[$field] . "\nBefore: " . ($change['before'] ?: 'Not specified')
                        . "\nAfter: " . ($change['after'] ?: 'Not specified');
                }
                // The message is TEXT: keep the full before/after details here,
                // rather than truncating them to the 255-character summary fields.
                $this->addEvent($faultId, 'entry_edited', implode("\n\n", $changes), null, null, $actorId);
            }

            if ($statusChanged) {
                $this->addEvent($faultId, 'status_changed', 'Changed the status.', (string) $existing['status'], $status, $actorId);
            }
            if ($priorityChanged) {
                $this->addEvent($faultId, 'priority_changed', 'Changed the priority.', (string) $existing['priority'], $priority, $actorId);
            }
            if ($isComplete && ($resolutionChanged || !$wasComplete)) {
                $this->addEvent($faultId, 'resolution', $resolution, null, null, $actorId);
            }

            $reference = $this->reference($faultId);
            $reporterId = $existing['reporter_user_id'] === null ? null : (int) $existing['reporter_user_id'];
            if ($reporterId !== null && $reporterId !== $actorId) {
                $this->notifications->create(
                    $reporterId,
                    'it_fault_updated',
                    $reference . ' was updated',
                    $statusChanged
                        ? 'Status changed to ' . $this->statusLabel($status) . '.'
                        : 'Your IT report has a new management update.',
                    '/tools/it-faults#fault-' . $faultId,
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

        return $batch ? [] : $this->detail($faultId, $actor);
    }

    public function selection(array $payload, array $actor): array
    {
        return (new OperationalLogSelection($this->db,'faults'))->apply($payload,$actor,
            static function(array $row) use ($actor):void {
                if (!OperationalLogSelection::manager('faults',$actor)) throw new InvalidArgumentException('Progress changes require IT Log management power.');
            }, fn(int $id,array $changes) => $this->update($id,$changes,$actor,true));
    }

    public function comment(int $faultId, string $message, array $actor): array
    {
        if (!ObserverAccess::canWriteModule($actor, 'it_faults')) throw new InvalidArgumentException('Your IT Log access is view-only.');
        $fault = $this->rawFault($faultId);
        $this->assertCanView($actor);
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 2000) {
            throw new InvalidArgumentException('Write a comment of up to 2,000 characters.');
        }

        $actorId = (int) $actor['id'];
        $this->db->beginTransaction();
        try {
            $this->addEvent($faultId, 'comment', $message, null, null, $actorId);
            $update=$this->db->prepare('UPDATE hub_it_faults SET updated_at = UTC_TIMESTAMP(), revision = revision + 1 WHERE id = ? AND deleted_at IS NULL');
            $update->execute([$faultId]);
            if ($update->rowCount() !== 1) throw new InvalidArgumentException('This IT entry is no longer available.');
            $targets = array_filter([
                $fault['reporter_user_id'] === null ? null : (int) $fault['reporter_user_id'],
            ], static fn (?int $id): bool => $id !== null && $id !== $actorId);
            if (empty($actor['can_manage_it_faults'])) {
                $targets = [...$targets, ...$this->managerIds()];
            }
            $targets = array_values(array_unique(array_filter(
                $targets,
                static fn (int $id): bool => $id !== $actorId
            )));
            $name = trim((string) (($actor['display_name'] ?? '') ?: ($actor['username'] ?? 'A colleague')));
            foreach ($targets as $targetId) {
                $this->notifications->create(
                    $targetId,
                    'it_fault_comment',
                    'New comment on ' . $this->reference($faultId),
                    $name . ': ' . mb_substr($message, 0, 180),
                    '/tools/it-faults#fault-' . $faultId,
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

        return $this->detail($faultId, $actor);
    }

    private function fault(int $faultId): array
    {
        $statement = $this->db->prepare(
            "SELECT f.id, f.title, f.description, f.category, f.component, f.legacy_category,
                    f.priority, f.status, f.location, f.asset_name, f.reporter_user_id,
                    f.source_reporter_name, f.source_reported_on, f.legacy_source_key, f.assigned_to_user_id,
                    f.resolution_note, f.resolved_by_user_id, f.revision, f.deleted_at,
                    DATE_FORMAT(f.resolved_at, '%Y-%m-%dT%H:%i:%sZ') AS resolved_at,
                    DATE_FORMAT(f.occurred_at, '%Y-%m-%dT%H:%i:%sZ') AS occurred_at,
                    DATE_FORMAT(f.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(f.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(f.source_reporter_name, ''), NULLIF(reporter.display_name, ''), reporter.username, 'Former user') AS reporter_name,
                    COALESCE(NULLIF(assignee.display_name, ''), assignee.username, '') AS assignee_name,
                    COALESCE(NULLIF(resolver.display_name, ''), resolver.username, '') AS resolver_name
             FROM hub_it_faults f
             LEFT JOIN users reporter ON reporter.id = f.reporter_user_id
             LEFT JOIN users assignee ON assignee.id = f.assigned_to_user_id
             LEFT JOIN users resolver ON resolver.id = f.resolved_by_user_id
             WHERE f.id = ? LIMIT 1"
        );
        $statement->execute([$faultId]);
        $fault = $statement->fetch();
        if (!$fault) {
            throw new InvalidArgumentException('That IT fault could not be found.');
        }
        return $this->normaliseFault($fault);
    }

    private function rawFault(int $faultId, bool $includeDeleted = false): array
    {
        $statement = $this->db->prepare('SELECT * FROM hub_it_faults WHERE id = ?' . ($includeDeleted ? '' : ' AND deleted_at IS NULL') . ' LIMIT 1');
        $statement->execute([$faultId]);
        $fault = $statement->fetch();
        if (!$fault) {
            throw new InvalidArgumentException('That IT fault could not be found.');
        }
        return $fault;
    }

    private function normaliseEntryFields(array $payload, ?array $existing = null): array
    {
        foreach (['title', 'description', 'category', 'component', 'priority', 'location', 'asset_name'] as $field) {
            if (array_key_exists($field, $payload) && !is_string($payload[$field]) && $payload[$field] !== null) {
                throw new InvalidArgumentException('Enter a valid ' . str_replace('_', ' ', $field) . '.');
            }
        }
        $occurredAt = array_key_exists('occurred_at', $payload)
            ? $this->parseOccurredAt($payload['occurred_at'])
            : ($existing['occurred_at'] ?? null);
        $payload = array_replace($existing ?? [], $payload);
        $changed = static fn (string $field, string $value): bool => $existing === null || $value !== trim((string) ($existing[$field] ?? ''));
        $title = trim((string) ($payload['title'] ?? ''));
        $description = trim((string) ($payload['description'] ?? ''));
        if ($changed('title', $title) && (mb_strlen($title) < 3 || mb_strlen($title) > 180)) {
            throw new InvalidArgumentException('Give the entry a title between 3 and 180 characters.');
        }
        if ($changed('description', $description) && (mb_strlen($description) < 10 || mb_strlen($description) > 5000)) {
            throw new InvalidArgumentException('Describe the issue or suggestion in 10 to 5,000 characters.');
        }
        $category = trim((string) ($payload['category'] ?? 'Issue'));
        if ($changed('category', $category) && !in_array($category, self::CATEGORIES, true)) {
            throw new InvalidArgumentException('Choose Issue or Suggestion.');
        }
        $component = trim((string) ($payload['component'] ?? ''));
        if ($changed('component', $component) && $component !== '' && !in_array($component, self::COMPONENTS, true)) {
            throw new InvalidArgumentException('Choose a valid component or leave it blank.');
        }
        $priority = strtolower(trim((string) ($payload['priority'] ?? 'normal')));
        if (!in_array($priority, self::PRIORITIES, true)) {
            throw new InvalidArgumentException('Choose a valid fault priority.');
        }
        $location = mb_substr(trim((string) ($payload['location'] ?? '')), 0, 160);
        $assetName = trim((string) ($payload['asset_name'] ?? ''));
        if ($changed('asset_name', $assetName)) {
            $pods = $assetName === self::ALL_PODS ? self::ASSETS : array_map('trim', explode(',', $assetName));
            if (array_diff($pods, self::ASSETS) !== []) {
                throw new InvalidArgumentException('Choose one or more Pods from the list.');
            }
            $assetName = implode(', ', array_intersect(self::ASSETS, $pods));
        }
        return [
            'title' => $title,
            'description' => $description,
            'category' => $category,
            'component' => $component === '' ? null : $component,
            'priority' => $priority,
            'location' => $location === '' ? null : $location,
            'asset_name' => $assetName === '' ? null : $assetName,
            'occurred_at' => $occurredAt,
        ];
    }

    private function parseOccurredAt(mixed $value): ?string
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || !preg_match('/\A[1-9]\d{3}-\d{2}-\d{2}T\d{2}:\d{2}\z/', $value)) {
            throw new InvalidArgumentException('Choose a valid occurrence date and time.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $this->timezone);
        if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
            throw new InvalidArgumentException('Choose a valid occurrence date and time.');
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function addEvent(
        int $faultId,
        string $eventType,
        string $message,
        ?string $oldValue,
        ?string $newValue,
        ?int $actorId
    ): void {
        $statement = $this->db->prepare(
            'INSERT INTO hub_it_fault_events
                (fault_id, event_type, message, old_value, new_value, actor_user_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $faultId,
            mb_substr($eventType, 0, 40),
            $message,
            $oldValue === null ? null : mb_substr($oldValue, 0, 255),
            $newValue === null ? null : mb_substr($newValue, 0, 255),
            $actorId,
        ]);
    }

    private function assertCanView(array $actor): void
    {
        if ((int) ($actor['id'] ?? 0) <= 0 || in_array('it_faults', $actor['disabled_modules'] ?? [], true)
            || !ObserverAccess::allows($actor, '/tools/it-faults', 'GET')) {
            throw new InvalidArgumentException('You do not have access to the IT Log.');
        }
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
                         WHERE denied.user_id = u.id AND denied.capability = 'manage_it_faults' AND denied.effect = 'deny'
                     )
                     AND (
                         EXISTS (
                             SELECT 1 FROM hub_position_capabilities pc
                             WHERE pc.position_name = u.position AND pc.capability = 'manage_it_faults'
                         )
                         OR EXISTS (
                             SELECT 1 FROM hub_user_capabilities granted
                             WHERE granted.user_id = u.id AND granted.capability = 'manage_it_faults' AND granted.effect = 'grant'
                         )
                     )
                 )
             )"
        );
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function normaliseFault(array $fault): array
    {
        $fault['id'] = (int) $fault['id'];
        $fault['revision'] = (int) ($fault['revision'] ?? 1);
        $fault['reference'] = $this->reference($fault['id']);
        $fault['occurred_label'] = $this->localTimestampLabel($fault['occurred_at']);
        $pods = array_map('trim', explode(',', (string) $fault['asset_name']));
        $fault['asset_label'] = array_diff(self::ASSETS, $pods) === [] && array_diff($pods, self::ASSETS) === []
            ? self::ALL_PODS : $fault['asset_name'];
        $fault['created_label'] = !empty($fault['source_reported_on'])
            ? (new DateTimeImmutable((string) $fault['source_reported_on']))->format('j M Y')
            : ($this->localTimestampLabel($fault['created_at'] ?? null) ?? '');
        foreach (['reporter_user_id', 'assigned_to_user_id', 'resolved_by_user_id'] as $key) {
            $fault[$key] = ($fault[$key] ?? null) === null ? null : (int) $fault[$key];
        }
        return $fault;
    }

    private function localTimestampLabel(?string $value): ?string
    {
        return $value === null ? null : (new DateTimeImmutable($value, new DateTimeZone('UTC')))
            ->setTimezone($this->timezone)->format('j M Y, H:i');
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

    private function reference(int $faultId): string
    {
        return 'IT-' . str_pad((string) $faultId, 5, '0', STR_PAD_LEFT);
    }

    private function statusLabel(string $status): string
    {
        return ucfirst(str_replace('_', ' ', $status));
    }
}
