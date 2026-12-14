<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/PermissionRepository.php';
require_once __DIR__ . '/HubIcon.php';

use InvalidArgumentException;
use PDO;
use Throwable;

final class NotificationRepository
{
    public const ACTIVITY_INBOX = 'activity';
    public const MESSAGES_INBOX = 'messages';

    private const MESSAGE_NOTIFICATION = "(type = 'private_message' OR type LIKE 'private!_message!_%' ESCAPE '!')";

    public function __construct(private readonly PDO $db, private readonly ?LiveUpdateRepository $liveUpdates = null)
    {
    }

    public function create(
        int $userId,
        string $type,
        string $title,
        string $message,
        ?string $linkUrl = null,
        ?int $actorUserId = null
    ): int {
        $linkUrl = $this->safeLink($linkUrl);
        $statement = $this->db->prepare(
            'INSERT INTO hub_notifications (user_id, type, title, message, link_url, actor_user_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $userId,
            mb_substr(trim($type) ?: 'general', 0, 40),
            mb_substr(trim($title), 0, 180),
            mb_substr(trim($message), 0, 1000),
            $linkUrl,
            $actorUserId,
        ]);
        $id = (int) $this->db->lastInsertId();
        $this->touchUser($userId);
        return $id;
    }

    public function touchUser(int $userId): void
    {
        if ($this->liveUpdates !== null) {
            $this->liveUpdates->touch($this->liveUpdates->notificationChannel($userId));
        }
    }

    public function listForUser(int $userId, int $limit = 40, array $actor = [], ?string $inbox = null): array
    {
        $limit = max(1, min(100, $limit));
        $batch = empty($actor['disabled_modules']) ? $limit : 100;
        $statement = $this->db->prepare(
            'SELECT id, type, title, message, link_url, is_read,
                    DATE_FORMAT(read_at, "%Y-%m-%dT%H:%i:%sZ") AS read_at,
                    DATE_FORMAT(created_at, "%Y-%m-%dT%H:%i:%sZ") AS created_at
             FROM hub_notifications
             WHERE user_id = ?' . $this->inboxFilter($inbox) . '
             ORDER BY created_at DESC, id DESC
             LIMIT ' . $batch . ' OFFSET ?'
        );
        $statement->bindValue(1, $userId, PDO::PARAM_INT);
        $items = [];
        for ($offset = 0; count($items) < $limit; $offset += $batch) {
            $statement->bindValue(2, $offset, PDO::PARAM_INT);
            $statement->execute();
            $rows = $statement->fetchAll();
            foreach ($rows as $item) {
                if (!PermissionRepository::allowsRankLink($actor, (string) ($item['link_url'] ?? ''))) continue;
                $item['id'] = (int) $item['id'];
                $item['is_read'] = (bool) $item['is_read'];
                if ($item['type'] === 'private_message' && preg_match('#^/messages\?conversation=[1-9]\d*$#D', (string) $item['link_url'])) {
                    $item['link_url'] .= '&notification=' . $item['id'];
                }
                $item['icon'] = match ($item['type']) {
                    'custom_reminder' => HubIcon::moduleName('admin-reminders'),
                    'daily_task_discrepancy' => 'flag',
                    default => HubIcon::moduleName($this->moduleForNotification((string) $item['type'], $item['link_url']) ?? '', 'bell'),
                };
                $items[] = $item;
                if (count($items) === $limit) break;
            }
            if (count($rows) < $batch) break;
        }
        return $items;
    }

    public function summaryForUser(int $userId, int $limit = 6, array $actor = [], ?string $inbox = null): array
    {
        return $this->unreadBreakdown($userId, $actor, $inbox) + ['items' => $this->listForUser($userId, $limit, $actor, $inbox)];
    }

    public function inboxesForUser(int $userId, int $limit, array $actor, string $inbox = self::ACTIVITY_INBOX): array
    {
        $previewLimit = min($limit, 8);
        $activityLimit = $inbox === self::ACTIVITY_INBOX ? $limit : $previewLimit;
        $messageLimit = $inbox === self::MESSAGES_INBOX ? $limit : $previewLimit;
        $activity = $this->summaryForUser($userId, $activityLimit, $actor, self::ACTIVITY_INBOX);
        $messages = PermissionRepository::allowsRankAccess($actor, '/messages')
            ? $this->summaryForUser($userId, $messageLimit, $actor, self::MESSAGES_INBOX)
            : ['unread_count' => 0, 'module_counts' => [], 'items' => []];
        foreach ($messages['module_counts'] as $module => $count) {
            $activity['module_counts'][$module] = ($activity['module_counts'][$module] ?? 0) + $count;
        }
        return $activity + ['messages' => $messages];
    }

    /**
     * Return the unread notification total for every navigation destination.
     * Keeping this derived from notification links means menu items retain the
     * correct counter when an Administrator moves them between sidebar groups.
     */
    public function unreadCountsByModule(int $userId): array
    {
        return $this->unreadBreakdown($userId, [])['module_counts'];
    }

    private function unreadBreakdown(int $userId, array $actor, ?string $inbox = null): array
    {
        $statement = $this->db->prepare(
            'SELECT type, link_url, COUNT(*) AS unread_count
             FROM hub_notifications
             WHERE user_id = ? AND is_read = 0' . $this->inboxFilter($inbox) . '
             GROUP BY type, link_url'
        );
        $statement->execute([$userId]);

        $total = 0;
        $counts = [];
        foreach ($statement->fetchAll() as $row) {
            $link = isset($row['link_url']) ? (string) $row['link_url'] : null;
            if (!PermissionRepository::allowsRankLink($actor, $link ?? '')) continue;
            $unread = (int) $row['unread_count'];
            $total += $unread;
            $module = $this->moduleForNotification((string) ($row['type'] ?? ''), $link);
            if ($module !== null) {
                $counts[$module] = ($counts[$module] ?? 0) + $unread;
            }
        }
        return ['unread_count' => $total, 'module_counts' => $counts];
    }

    /**
     * Visiting a module is equivalent to opening its notification destination.
     * Private messages and notice replies keep their own read state.
     */
    public function markReadForLocation(int $userId, string $path, array $query = []): int
    {
        $location = $path;
        if ($query !== []) {
            $location .= '?' . http_build_query($query);
        }
        $module = $this->moduleForNotification('', $location);
        if ($module === null) {
            return 0;
        }

        $statement = $this->db->prepare(
            'SELECT id, type, link_url
             FROM hub_notifications
             WHERE user_id = ? AND is_read = 0' . $this->inboxFilter(self::ACTIVITY_INBOX)
        );
        $statement->execute([$userId]);
        $ids = [];
        foreach ($statement->fetchAll() as $row) {
            if ($row['type'] === 'notice_reply') continue;
            if ($this->moduleForNotification(
                (string) ($row['type'] ?? ''),
                isset($row['link_url']) ? (string) $row['link_url'] : null
            ) === $module) {
                $ids[] = (int) $row['id'];
            }
        }
        return $ids === [] ? 0 : $this->markRead($userId, $ids);
    }

    public function markNoticeRepliesRead(int $userId, int $noticeId, array $replyIds): int
    {
        if ($replyIds === []) return 0;
        $wanted = array_fill_keys($replyIds, true);
        $statement = $this->db->prepare(
            "SELECT id, link_url FROM hub_notifications
             WHERE user_id = ? AND is_read = 0 AND type = 'notice_reply'"
        );
        $statement->execute([$userId]);
        $ids = [];
        foreach ($statement->fetchAll() as $alert) {
            $link = parse_url((string) $alert['link_url']);
            if (($link['path'] ?? '') !== '/tools/notice-board' || ($link['fragment'] ?? '') !== 'notice-' . $noticeId) continue;
            parse_str($link['query'] ?? '', $query);
            if (is_string($query['reply'] ?? null) && isset($wanted[$query['reply']])) {
                $ids[] = (int) $alert['id'];
            }
        }
        return $ids === [] ? 0 : $this->markRead($userId, $ids);
    }

    public function deleteNoticeReplyAlert(int $userId, string $link): void
    {
        $statement = $this->db->prepare("DELETE FROM hub_notifications WHERE user_id = ? AND type = 'notice_reply' AND link_url = ?");
        $statement->execute([$userId, $link]);
        if ($statement->rowCount() > 0) $this->touchUser($userId);
    }

    public function markRead(int $userId, array $ids = [], bool $all = false, ?string $inbox = null): int
    {
        $where = $this->inboxFilter($inbox);
        $selected = [];
        if (!$all) {
            $selected = array_values(array_unique(array_filter(array_map(
                static fn (mixed $id): int => (int) $id,
                $ids
            ), static fn (int $id): bool => $id > 0)));
            if ($selected === []) {
                throw new InvalidArgumentException('Choose at least one notification.');
            }
            $where .= ' AND id IN (' . implode(',', array_fill(0, count($selected), '?')) . ')';
        }
        $statement = $this->db->prepare(
            'UPDATE hub_notifications SET is_read = 1, read_at = COALESCE(read_at, UTC_TIMESTAMP())
             WHERE user_id = ? AND is_read = 0' . $where
        );
        $statement->execute([$userId, ...$selected]);
        $updated = $statement->rowCount();
        if ($updated > 0) {
            $this->touchUser($userId);
        }
        return $updated;
    }

    public function deleteForUser(int $userId, int $notificationId, ?string $inbox = null): bool
    {
        if ($notificationId <= 0) {
            throw new InvalidArgumentException('Choose a valid notification.');
        }
        return $this->deleteMatchingForUser($userId, [$notificationId], $inbox) > 0;
    }

    public function deleteAllForUser(int $userId, ?string $inbox = null): int
    {
        return $this->deleteMatchingForUser($userId, null, $inbox);
    }

    public function deleteSelectedForUser(int $userId, array $ids, ?string $inbox = null): int
    {
        if (!array_is_list($ids) || $ids === [] || count($ids) > 100) {
            throw new InvalidArgumentException('Select between one and 100 notifications.');
        }
        $selected = [];
        foreach ($ids as $id) {
            $validId = (is_int($id) || is_string($id)) ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($validId === false) {
                throw new InvalidArgumentException('Select valid notifications.');
            }
            $selected[$validId] = $validId;
        }
        return $this->deleteMatchingForUser($userId, array_values($selected), $inbox);
    }

    private function deleteMatchingForUser(int $userId, ?array $ids, ?string $inbox): int
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Choose a valid account.');
        }
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            // Every delete is account-scoped. Only the explicit all-inbox action
            // omits the ID filter; an empty selection never reaches this method.
            $where = $this->inboxFilter($inbox);
            if ($ids !== null) {
                $where .= ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            }
            $statement = $this->db->prepare('DELETE FROM hub_notifications WHERE user_id = ?' . $where);
            $statement->execute([$userId, ...($ids ?? [])]);
            $deleted = $statement->rowCount();
            if ($deleted > 0) {
                $this->touchUser($userId);
            }
            if ($ownsTransaction) {
                $this->db->commit();
            }
            return $deleted;
        } catch (Throwable $error) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    private function inboxFilter(?string $inbox): string
    {
        return match ($inbox) {
            self::ACTIVITY_INBOX => ' AND NOT ' . self::MESSAGE_NOTIFICATION,
            self::MESSAGES_INBOX => ' AND ' . self::MESSAGE_NOTIFICATION,
            null => '',
            default => throw new InvalidArgumentException('Choose a valid notification inbox.'),
        };
    }

    private function safeLink(?string $linkUrl): ?string
    {
        if ($linkUrl === null || trim($linkUrl) === '') {
            return null;
        }
        $linkUrl = trim($linkUrl);
        if (!str_starts_with($linkUrl, '/') || str_starts_with($linkUrl, '//')) {
            return null;
        }
        return mb_substr($linkUrl, 0, 500);
    }

    private function moduleForNotification(string $type, ?string $linkUrl): ?string
    {
        $path = is_string($linkUrl) ? (string) (parse_url($linkUrl, PHP_URL_PATH) ?? '') : '';
        $query = [];
        if (is_string($linkUrl)) {
            parse_str((string) (parse_url($linkUrl, PHP_URL_QUERY) ?? ''), $query);
        }

        if ($path === '/admin' && (string) ($query['tab'] ?? '') === 'leave') {
            return 'admin-leave-review';
        }
        if ($path === '/tests' || preg_match('#^/tests/(?:attempt|result)/\d+$#', $path)) {
            return 'test-centre';
        }
        if ($path === '/leave') {
            return 'leave';
        }
        if ($path === '/rota') {
            return 'rota';
        }
        if ($path === '/resources/appraisals' || preg_match('#^/resources/appraisals/\d+/summary$#', $path)) {
            return 'appraisals';
        }
        if ($path === '/resources/training') {
            return 'training';
        }
        if ($path === '/messages') {
            return 'messages';
        }
        if ($path === '/tools/event-calendar') {
            return 'event-calendar';
        }
        if ($path === '/tools/notice-board') {
            return 'notice-board';
        }
        if ($path === '/tools/call-log' || $path === '/tools/call-log/summary') {
            return 'call-log';
        }
        if ($path === '/tools/it-faults' || $path === '/tools/it-faults/summary') {
            return 'it-faults';
        }
        if ($path === '/tools/brew-fund') {
            return 'brew-fund';
        }
        if ($path === '/tools/development-tracker') {
            return 'development-tracker';
        }
        if ($path === '/resources/daily-tasks') {
            return 'daily-tasks';
        }

        return match (true) {
            str_starts_with($type, 'test_') => 'test-centre',
            str_starts_with($type, 'leave_') => 'leave',
            str_starts_with($type, 'appraisal_') => 'appraisals',
            str_starts_with($type, 'training_') => 'training',
            $type === 'private_message' => 'messages',
            str_starts_with($type, 'notice_') => 'notice-board',
            str_starts_with($type, 'event_calendar_') => 'event-calendar',
            str_starts_with($type, 'call_log_') => 'call-log',
            str_starts_with($type, 'it_fault_') => 'it-faults',
            str_starts_with($type, 'brew_fund_') => 'brew-fund',
            default => null,
        };
    }
}
