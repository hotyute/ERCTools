<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use Throwable;

/** Shared requests, small checklists and an append-only record of the work. */
final class DevelopmentTrackerRepository
{
    public const PRODUCTS = ['hub' => 'ERC Hub', 'erc_tools' => 'ERC Tools', 'account_creator' => 'Account Creator', 'erc_server' => 'ERC Server', 'other' => 'Other'];
    public const KINDS = ['bug' => 'Bug', 'tweak' => 'Tweak', 'fix' => 'Fix', 'feature' => 'New Feature'];
    public const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];
    public const STATUSES = ['new' => 'New', 'planned' => 'Planned', 'in_progress' => 'In Progress', 'ready' => 'Ready to Check', 'done' => 'Done', 'not_planned' => 'Not Planned'];
    private const FIELDS = ['title', 'product', 'kind', 'priority', 'status', 'affected_area', 'description', 'expected_result', 'reproduce_steps',
        'reference_url', 'checklist_json', 'assigned_to_user_id', 'target_date'];

    public function __construct(private readonly PDO $db, private readonly ?NotificationRepository $notifications = null)
    {
    }

    public static function canView(array $actor): bool
    {
        return (int) ($actor['id'] ?? 0) > 0 && (($actor['position'] ?? '') === 'Observer'
            ? in_array('development_tracker', $actor['observer_modules'] ?? [], true)
            : (!empty($actor['can_view_development_tracker']) || !empty($actor['can_submit_development_requests']) || !empty($actor['can_manage_development_tracker'])));
    }

    public static function canSubmit(array $actor): bool
    {
        return self::canView($actor) && ObserverAccess::canWriteModule($actor, 'development_tracker')
            && (!empty($actor['can_submit_development_requests']) || self::canManage($actor));
    }

    public static function canManage(array $actor): bool
    {
        return self::canView($actor) && ($actor['position'] ?? '') !== 'Observer' && !empty($actor['can_manage_development_tracker']);
    }

    public function overview(array $actor, array $filters = []): array
    {
        $this->assertView($actor);
        $query = $this->text($filters['q'] ?? '', 200);
        $scope = (string) ($filters['scope'] ?? 'active');
        if (!in_array($scope, ['active', 'all', 'done', 'mine', 'assigned', 'archived'], true)) $scope = 'active';
        if ($scope === 'archived' && !self::canManage($actor)) throw new InvalidArgumentException('Only tracker managers can open the archive.');
        $where = [$scope === 'archived' ? 'e.archived_at IS NOT NULL' : 'e.archived_at IS NULL'];
        $params = [];
        if ($scope === 'active') $where[] = "e.status NOT IN ('done','not_planned')";
        if ($scope === 'done') $where[] = "e.status = 'done'";
        if ($scope === 'mine') { $where[] = 'e.requested_by_user_id = ?'; $params[] = (int) $actor['id']; }
        if ($scope === 'assigned') { $where[] = 'e.assigned_to_user_id = ?'; $params[] = (int) $actor['id']; }
        $normal = ['q' => $query, 'scope' => $scope];
        foreach (['status' => self::STATUSES, 'product' => self::PRODUCTS, 'kind' => self::KINDS, 'priority' => self::PRIORITIES] as $field => $options) {
            $value = (string) ($filters[$field] ?? '');
            if ($value !== '' && !isset($options[$value])) throw new InvalidArgumentException('Choose a valid ' . $field . '.');
            $normal[$field] = $value;
            if ($value !== '') { $where[] = 'e.' . $field . ' = ?'; $params[] = $value; }
        }
        if ($query !== '') {
            $like = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where[] = "(e.title LIKE ? ESCAPE '!' OR e.description LIKE ? ESCAPE '!' OR e.affected_area LIKE ? ESCAPE '!' OR CAST(e.id AS CHAR) = ?)";
            array_push($params, $like, $like, $like, ltrim($query, '#'));
        }
        $predicate = implode(' AND ', $where);
        $count = $this->db->prepare('SELECT COUNT(*) FROM hub_development_entries e WHERE ' . $predicate);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / 40));
        $page = max(1, min($pages, (int) ($filters['page'] ?? 1)));
        $normal['page'] = $page;
        $statement = $this->db->prepare($this->select() . ' WHERE ' . $predicate . ' ORDER BY e.created_at DESC, e.id DESC LIMIT 40 OFFSET ' . (($page - 1) * 40));
        $statement->execute($params);
        $stats = ['active' => 0, 'new' => 0, 'in_progress' => 0, 'ready' => 0, 'done' => 0];
        foreach ($this->db->query('SELECT status, COUNT(*) AS total FROM hub_development_entries WHERE archived_at IS NULL GROUP BY status')->fetchAll() as $row) {
            if (isset($stats[$row['status']])) $stats[$row['status']] = (int) $row['total'];
            if (!in_array($row['status'], ['done', 'not_planned'], true)) $stats['active'] += (int) $row['total'];
        }
        return ['entries' => array_map(fn (array $row): array => $this->normalise($row, $actor, false), $statement->fetchAll()),
            'stats' => $stats, 'total' => $total, 'page' => $page, 'pages' => $pages, 'filters' => $normal,
            'products' => self::PRODUCTS, 'kinds' => self::KINDS, 'priorities' => self::PRIORITIES, 'statuses' => self::STATUSES,
            'can_manage' => self::canManage($actor), 'can_submit' => self::canSubmit($actor), 'actor_id' => (int) $actor['id'],
            'managers' => $this->managers()];
    }

    public function detail(int $id, array $actor): array
    {
        $this->assertView($actor);
        $statement = $this->db->prepare($this->select() . ' WHERE e.id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        if (!$row || ($row['archived_at'] !== null && !self::canManage($actor))) throw new InvalidArgumentException('This development request is not available.');
        $entry = $this->normalise($row, $actor, true);
        $entry['activity'] = $this->activity($id, $actor, 0, false);
        return $entry;
    }

    public function activity(int $id, array $actor, int $before = 0, bool $checkAccess = true): array
    {
        if ($checkAccess) $this->detail($id, $actor);
        $statement = $this->db->prepare("SELECT a.id, a.kind, a.body, a.changes_json, a.created_at,
            COALESCE(NULLIF(u.display_name,''),u.username,'Former Account') AS actor_name
            FROM hub_development_activity a LEFT JOIN users u ON u.id = a.actor_user_id
            WHERE a.entry_id = ?" . ($before > 0 ? ' AND a.id < ?' : '') . ' ORDER BY a.id DESC LIMIT 51');
        $statement->execute($before > 0 ? [$id, $before] : [$id]);
        $rows = $statement->fetchAll();
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['changes'] = json_decode($row['changes_json'], true) ?: [];
            unset($row['changes_json']);
        }
        unset($row);
        return ['items' => $rows, 'has_more' => $more, 'before' => $rows === [] ? 0 : end($rows)['id']];
    }

    public function save(?int $id, array $input, array $actor): array
    {
        return $this->write($id, $input, $actor, 'save');
    }

    public function action(int $id, string $action, array $input, array $actor): array
    {
        if (!in_array($action, ['status', 'tick', 'archive', 'restore', 'comment'], true)) throw new InvalidArgumentException('Choose a valid action.');
        return $this->write($id, $input, $actor, $action);
    }

    private function write(?int $id, array $input, array $actor, string $action): array
    {
        $this->assertView($actor);
        $manager = self::canManage($actor);
        if (!self::canSubmit($actor)) throw new InvalidArgumentException('You do not have permission to update the Development Tracker.');
        if ($action !== 'save' && $action !== 'comment' && !$manager) throw new InvalidArgumentException('Only tracker managers can do that.');
        $this->db->beginTransaction();
        try {
            $existing = null;
            if ($id !== null) {
                $query = $this->db->prepare('SELECT * FROM hub_development_entries WHERE id = ? FOR UPDATE');
                $query->execute([$id]);
                $existing = $query->fetch();
                if (!$existing || ($existing['archived_at'] !== null && !$manager)) throw new InvalidArgumentException('This development request is not available.');
                if ($action !== 'restore' && $existing['archived_at'] !== null) throw new InvalidArgumentException('Restore this request before changing it.');
                if ($action === 'save' && !$manager && ((int) $existing['requested_by_user_id'] !== (int) $actor['id'] || $existing['status'] !== 'new')) {
                    throw new InvalidArgumentException('You can edit your own requests while they are New. Add a comment once work is underway.');
                }
                if ($action !== 'comment' && (int) ($input['version'] ?? 0) !== (int) $existing['version']) {
                    throw new InvalidArgumentException('This request changed in another window. Your draft has been kept; close and reopen Edit to load the latest version.');
                }
            }
            if ($action === 'comment') {
                $body = $this->text($input['body'] ?? '', 4000);
                if ($body === '') throw new InvalidArgumentException('Write a comment first.');
                $this->record((int) $id, $actor, 'comment', $body);
                $this->notify($existing, $actor, 'New Comment', $body);
                $this->changed();
            } elseif ($action === 'archive' || $action === 'restore') {
                if ($action === 'archive' || $existing['archived_at'] !== null) {
                    $query = $this->db->prepare('UPDATE hub_development_entries SET archived_at = ' . ($action === 'archive' ? 'CURRENT_TIMESTAMP' : 'NULL') . ', version = version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
                    $query->execute([$id]);
                    $this->record((int) $id, $actor, $action, $action === 'archive' ? 'Archived the Request' : 'Restored the Request');
                    $this->changed();
                }
            } else {
                $values = $action === 'save' ? $this->values($input, $existing, $manager)
                    : array_combine(self::FIELDS, array_map(static fn (string $field): mixed => $existing[$field], self::FIELDS));
                if ($action === 'status') $values['status'] = $this->choice($input['status'] ?? '', self::STATUSES, 'status');
                if ($action === 'tick') {
                    $checklist = json_decode($existing['checklist_json'], true) ?: [];
                    $found = false;
                    foreach ($checklist as &$item) {
                        if ($item['id'] !== ($input['item_id'] ?? '')) continue;
                        $item['done'] = $this->boolean($input['done'] ?? null);
                        $found = true;
                    }
                    unset($item);
                    if (!$found) throw new InvalidArgumentException('That checklist item is no longer available.');
                    $values['checklist_json'] = json_encode($checklist, JSON_THROW_ON_ERROR);
                }
                if ($id === null) {
                    $fields = implode(',', self::FIELDS);
                    $query = $this->db->prepare('INSERT INTO hub_development_entries (' . $fields . ', requested_by_user_id, completed_at) VALUES (' . implode(',', array_fill(0, count(self::FIELDS), '?')) . ',?,' . ($values['status'] === 'done' ? 'CURRENT_TIMESTAMP' : 'NULL') . ')');
                    $query->execute([...array_values($values), (int) $actor['id']]);
                    $id = (int) $this->db->lastInsertId();
                    $this->record($id, $actor, 'created', 'Created the Request');
                    $this->changed();
                    $this->notify(['id' => $id, 'title' => $values['title'], 'requested_by_user_id' => $actor['id'], 'assigned_to_user_id' => $values['assigned_to_user_id']], $actor, 'New Request', $values['description'], true);
                } else {
                    $changes = [];
                    foreach (self::FIELDS as $field) {
                        if ((string) $values[$field] !== (string) $existing[$field]) $changes[$field] = ['from' => $existing[$field], 'to' => $values[$field]];
                    }
                    if ($changes !== []) {
                        $sets = implode(',', array_map(static fn (string $field): string => $field . ' = ?', self::FIELDS));
                        $query = $this->db->prepare('UPDATE hub_development_entries SET ' . $sets . ', completed_at = ' . ($values['status'] === 'done' ? 'COALESCE(completed_at, CURRENT_TIMESTAMP)' : 'NULL') . ', version = version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
                        $query->execute([...array_values($values), $id]);
                        $summary = isset($changes['status']) ? 'Status: ' . self::STATUSES[$values['status']]
                            : ($action === 'tick' ? (($input['done'] ?? false) ? 'Completed a Checklist Item' : 'Reopened a Checklist Item') : 'Updated the Request');
                        $this->record($id, $actor, $action === 'tick' ? 'checklist' : 'updated', $summary, $changes);
                        $this->changed();
                        if (isset($changes['status']) || isset($changes['assigned_to_user_id'])) {
                            $this->notify(['assigned_to_user_id' => $values['assigned_to_user_id']] + $existing, $actor, $summary, $values['title']);
                        }
                    }
                }
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
        return $this->detail((int) $id, $actor);
    }

    private function values(array $input, ?array $existing, bool $manager): array
    {
        if (!$manager) {
            foreach (['status', 'assigned_to_user_id', 'target_date'] as $field) {
                if (array_key_exists($field, $input)) throw new InvalidArgumentException('Only tracker managers can change status, ownership or target dates.');
            }
        }
        $source = $input + ($existing ?? []);
        $title = $this->text($source['title'] ?? '', 200, true);
        $description = $this->text($source['description'] ?? '', 10000);
        if ($title === '' || $description === '') throw new InvalidArgumentException('Add a title and a description so the request can be understood.');
        $reference = $this->text($source['reference_url'] ?? '', 1000, true);
        if ($reference !== '' && !preg_match('#^(?:https?://[^\s]+|/(?!/)[^\s]*)$#iD', $reference)) throw new InvalidArgumentException('Use an https/http link or a page address beginning with a single /.');
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $reference)) throw new InvalidArgumentException('Use a valid reference link.');
        $checklist = json_decode($existing['checklist_json'] ?? '[]', true) ?: [];
        if (array_key_exists('checklist', $input)) {
            if (!is_array($input['checklist']) || !array_is_list($input['checklist']) || count($input['checklist']) > 40) throw new InvalidArgumentException('Use up to 40 checklist items.');
            $old = array_column($checklist, null, 'id');
            $checklist = [];
            $seen = [];
            foreach ($input['checklist'] as $item) {
                if (!is_array($item)) throw new InvalidArgumentException('Use valid checklist items.');
                $text = $this->text($item['text'] ?? '', 300, true);
                if ($text === '') throw new InvalidArgumentException('Give each checklist item some text, or remove the empty line.');
                $key = (string) ($item['id'] ?? '');
                if ($key !== '' && (!isset($old[$key]) || isset($seen[$key]))) throw new InvalidArgumentException('A checklist item is no longer valid. Reopen the editor.');
                $key = $key ?: bin2hex(random_bytes(8));
                $seen[$key] = true;
                $done = isset($item['done']) ? $this->boolean($item['done']) : (bool) ($old[$key]['done'] ?? false);
                if (!$manager && $done) throw new InvalidArgumentException('Only tracker managers can complete checklist items.');
                $checklist[] = ['id' => $key, 'text' => $text, 'done' => $done];
            }
        }
        $assigned = (int) ($manager ? ($source['assigned_to_user_id'] ?? 0) : ($existing['assigned_to_user_id'] ?? 0));
        if ($assigned > 0 && $assigned !== (int) ($existing['assigned_to_user_id'] ?? 0) && !in_array($assigned, array_column($this->managers(), 'id'), true)) throw new InvalidArgumentException('Assign this request to an active tracker manager.');
        $target = $this->text($manager ? ($source['target_date'] ?? '') : ($existing['target_date'] ?? ''), 10, true);
        if ($target !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $target);
            if (!$date || $date->format('Y-m-d') !== $target || $target < '2000-01-01' || $target > '2100-12-31') throw new InvalidArgumentException('Choose a valid target date between 2000 and 2100.');
        }
        return ['title' => $title, 'product' => $this->choice($source['product'] ?? 'hub', self::PRODUCTS, 'product'),
            'kind' => $this->choice($source['kind'] ?? 'bug', self::KINDS, 'type'),
            'priority' => $this->choice($source['priority'] ?? 'normal', self::PRIORITIES, 'priority'),
            'status' => $manager ? $this->choice($source['status'] ?? 'new', self::STATUSES, 'status') : 'new',
            'affected_area' => $this->text($source['affected_area'] ?? '', 160, true), 'description' => $description,
            'expected_result' => $this->text($source['expected_result'] ?? '', 4000), 'reproduce_steps' => $this->text($source['reproduce_steps'] ?? '', 4000),
            'reference_url' => $reference, 'checklist_json' => json_encode($checklist, JSON_THROW_ON_ERROR),
            'assigned_to_user_id' => $assigned > 0 ? $assigned : null, 'target_date' => $target ?: null];
    }

    private function select(): string
    {
        return "SELECT e.*, COALESCE(NULLIF(r.display_name,''),r.username,'Former Account') AS requester_name,
            COALESCE(NULLIF(a.display_name,''),a.username,'Unassigned') AS assignee_name,
            (SELECT COUNT(*) FROM hub_development_activity c WHERE c.entry_id = e.id AND c.kind = 'comment') AS comment_count
            FROM hub_development_entries e LEFT JOIN users r ON r.id = e.requested_by_user_id LEFT JOIN users a ON a.id = e.assigned_to_user_id";
    }

    private function normalise(array $row, array $actor, bool $full): array
    {
        foreach (['id', 'version', 'comment_count', 'requested_by_user_id', 'assigned_to_user_id'] as $key) $row[$key] = (int) ($row[$key] ?? 0);
        $row['checklist'] = json_decode($row['checklist_json'], true) ?: [];
        unset($row['checklist_json']);
        $row['checklist_total'] = count($row['checklist']);
        $row['checklist_done'] = count(array_filter($row['checklist'], static fn (array $item): bool => (bool) $item['done']));
        $row['can_edit'] = $row['archived_at'] === null && (self::canManage($actor) || (self::canSubmit($actor) && $row['requested_by_user_id'] === (int) $actor['id'] && $row['status'] === 'new'));
        if (!$full) unset($row['description'], $row['expected_result'], $row['reproduce_steps'], $row['reference_url'], $row['checklist']);
        return $row;
    }

    public function managers(): array
    {
        $permissions = new PermissionRepository($this->db);
        $managers = [];
        foreach ($this->db->query("SELECT id, username, display_name, position FROM users WHERE active = 1 AND position <> 'Observer' ORDER BY display_name, username")->fetchAll() as $user) {
            if (!$permissions->flagsFor($user)['can_manage_development_tracker']) continue;
            $managers[] = ['id' => (int) $user['id'], 'name' => trim((string) $user['display_name']) ?: $user['username']];
        }
        return $managers;
    }

    private function record(int $id, array $actor, string $kind, string $body, array $changes = []): void
    {
        $statement = $this->db->prepare('INSERT INTO hub_development_activity (entry_id, actor_user_id, kind, body, changes_json) VALUES (?,?,?,?,?)');
        $statement->execute([$id, (int) $actor['id'], $kind, $body, json_encode($changes, JSON_THROW_ON_ERROR)]);
    }

    private function notify(array $entry, array $actor, string $title, string $body, bool $new = false): void
    {
        if ($this->notifications === null) return;
        $recipients = $new ? array_column($this->managers(), 'id') : [(int) ($entry['requested_by_user_id'] ?? 0), (int) ($entry['assigned_to_user_id'] ?? 0)];
        foreach (array_unique($recipients) as $userId) {
            if ($userId < 1 || $userId === (int) $actor['id']) continue;
            $query = $this->db->prepare('SELECT id, position FROM users WHERE id = ? AND active = 1');
            $query->execute([$userId]);
            $recipient = $query->fetch();
            if ($recipient && ($recipient['position'] ?? '') === 'Observer') $recipient['observer_modules'] = (new ObserverAccess($this->db))->modulesForUser((int) $userId);
            if (!$recipient || !self::canView($recipient + (new PermissionRepository($this->db))->flagsFor($recipient))) continue;
            $this->notifications->create($userId, 'development_tracker', '#' . $entry['id'] . ' · ' . $title,
                mb_substr($entry['title'] . ' — ' . $body, 0, 1000), '/tools/development-tracker?entry=' . $entry['id'], (int) $actor['id']);
        }
    }

    private function changed(): void
    {
        $this->db->exec("UPDATE hub_live_revisions SET revision = revision + 1, updated_at = CURRENT_TIMESTAMP WHERE channel = 'development-tracker'");
    }

    private function text(mixed $value, int $max, bool $single = false): string
    {
        if (!is_scalar($value) && $value !== null) throw new InvalidArgumentException('Use plain text for text fields.');
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $value));
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
        if ($single) $text = preg_replace('/\s+/u', ' ', $text) ?? '';
        if (mb_strlen($text) > $max) throw new InvalidArgumentException('Keep this text to ' . $max . ' characters or fewer.');
        return $text;
    }

    private function choice(mixed $value, array $choices, string $label): string
    {
        if (!is_string($value) || !isset($choices[$value])) throw new InvalidArgumentException('Choose a valid ' . $label . '.');
        return $value;
    }

    private function boolean(mixed $value): bool
    {
        if (!is_bool($value)) throw new InvalidArgumentException('Use a valid checklist tick.');
        return $value;
    }

    private function assertView(array $actor): void
    {
        if (!self::canView($actor)) throw new InvalidArgumentException('Development Tracker access requires a power assigned by an Administrator.');
    }
}
