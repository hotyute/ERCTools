<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';
require_once __DIR__ . '/FormattedText.php';

require_once __DIR__ . '/NoticeAttachmentRepository.php';

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class NoticeBoardRepository
{
    public const CATEGORIES = ['General', 'Operations', 'Safety', 'People', 'Training', 'Urgent'];
    public const PRIORITIES = ['normal', 'important', 'urgent'];
    private const DEFAULT_TAXONOMY = [
        'categories' => [
            ['name' => 'General', 'background' => '#EDF2F4', 'text' => '#466174'],
            ['name' => 'Operations', 'background' => '#E7F5F1', 'text' => '#176B5E'],
            ['name' => 'Safety', 'background' => '#FFF1D9', 'text' => '#825619'],
            ['name' => 'People', 'background' => '#E8F1FC', 'text' => '#345E91'],
            ['name' => 'Training', 'background' => '#F0EAF9', 'text' => '#69489A'],
            ['name' => 'Urgent', 'background' => '#FDE7E4', 'text' => '#A13B36'],
        ],
        'priorities' => [
            ['code' => 'normal', 'name' => 'Standard', 'background' => '#E9F7F3', 'text' => '#287565', 'accent' => '#8EB9AD'],
            ['code' => 'important', 'name' => 'Important', 'background' => '#B96B00', 'text' => '#FFFFFF', 'accent' => '#CF8916'],
            ['code' => 'urgent', 'name' => 'Urgent', 'background' => '#BD2D29', 'text' => '#FFFFFF', 'accent' => '#C93632'],
        ],
    ];
    public const DISPLAY_PERIODS = ['24', '48', '72', 'week', 'all'];
    private const DEFAULT_DISPLAY_PERIOD = 'week';
    private const DISPLAY_PERIOD_PREFERENCE = 'notice_display_period';
    private const LEGACY_IMPORT_KEY = 'notice_board_2026_import_v1';
    private const LEGACY_FOLLOWUP_KEY = 'notice_board_2026_followup_20260927_v1';

    private readonly DateTimeZone $timezone;
    private readonly NoticeAttachmentRepository $attachments;
    private bool $legacyImportChecked = false;

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationRepository $notifications,
        string $timezone = 'Europe/London',
        string $attachmentPath = '',
        array $attachmentSettings = []
    ) {
        $this->timezone = new DateTimeZone($timezone);
        $defaultPath = DIRECTORY_SEPARATOR === '/' ? '/var/lib/erc-hub/notice-attachments'
            : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erc-hub-notice-attachments';
        $maxMegabytes = max(0.5, min(30, (float) ($attachmentSettings['notice_attachment_max_mb'] ?? 5)));
        $expiryHours = max(1, min(720, (int) ($attachmentSettings['notice_attachment_expiry_hours'] ?? 720)));
        $this->attachments = new NoticeAttachmentRepository(
            $db,
            rtrim($attachmentPath !== '' ? $attachmentPath : $defaultPath, '/\\'),
            (string) ($attachmentSettings['notice_attachments_enabled'] ?? '1') === '1',
            (int) round($maxMegabytes * 1024 * 1024),
            $expiryHours * 60 * 60
        );
    }

    public function importLegacySource(): void
    {
        $this->ensureLegacyImport();
    }

    public function composingUsers(int $viewerId): array
    {
        $statement = $this->db->prepare(
            "SELECT c.user_id AS id, COALESCE(NULLIF(u.display_name, ''), u.username) AS name
             FROM hub_notice_composing c
             JOIN users u ON u.id = c.user_id AND u.active = 1 AND " . ObserverAccess::writableAccountSql('u', 'notices') . "
             WHERE c.user_id <> ? AND c.updated_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 12 SECOND)
             ORDER BY c.updated_at DESC LIMIT 6"
        );
        $statement->execute([$viewerId]);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
        ], $statement->fetchAll());
    }

    public function setComposing(int $userId, bool $active): void
    {
        if ($active) {
            $this->db->prepare(
                'INSERT INTO hub_notice_composing (user_id, updated_at)
                 VALUES (?, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UTC_TIMESTAMP()'
            )->execute([$userId]);
        } else {
            $this->db->prepare('DELETE FROM hub_notice_composing WHERE user_id = ?')->execute([$userId]);
        }
    }

    public function taxonomy(): array
    {
        $statement = $this->db->query('SELECT config_json FROM hub_notice_taxonomy WHERE id = 1');
        return $this->taxonomyFromJson($statement->fetchColumn());
    }

    public function saveTaxonomy(array $payload, array $actor): array
    {
        if (empty($actor['can_manage_notices'])) {
            throw new InvalidArgumentException('You do not have permission to manage Notice Board categories and priorities.');
        }
        $this->db->beginTransaction();
        try {
            $defaultJson = json_encode(self::DEFAULT_TAXONOMY, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->db->prepare('INSERT IGNORE INTO hub_notice_taxonomy (id, config_json) VALUES (1, ?)')->execute([$defaultJson]);
            $select = $this->db->prepare('SELECT config_json FROM hub_notice_taxonomy WHERE id = 1 FOR UPDATE');
            $select->execute();
            $beforeJson = (string) $select->fetchColumn();
            $before = $this->taxonomyFromJson($beforeJson);
            if (!hash_equals($before['version'], (string) ($payload['expected_version'] ?? ''))) {
                throw new InvalidArgumentException('These settings changed while you were editing. Reopen the popup and try again.');
            }

            $rawCategories = $payload['categories'] ?? null;
            $rawPriorities = $payload['priorities'] ?? null;
            if (!is_array($rawCategories) || !array_is_list($rawCategories) || count($rawCategories) < 1 || count($rawCategories) > 20
                || !is_array($rawPriorities) || !array_is_list($rawPriorities)) {
                throw new InvalidArgumentException('Keep between 1 and 20 categories and all three priority levels.');
            }
            $oldNames = array_column($before['categories'], 'name');
            $oldNameLookup = array_fill_keys($oldNames, true);
            $usedSources = [];
            $usedNames = [];
            $categories = [];
            $renames = [];
            foreach ($rawCategories as $raw) {
                if (!is_array($raw)) throw new InvalidArgumentException('Check the Notice Board category list.');
                $name = $this->taxonomyName($raw['name'] ?? '', 40, 'category');
                $folded = mb_strtolower($name);
                if (isset($usedNames[$folded])) throw new InvalidArgumentException('Category names must be unique.');
                $usedNames[$folded] = true;
                $source = trim((string) ($raw['original_name'] ?? ''));
                if ($source !== '') {
                    if (!isset($oldNameLookup[$source]) || isset($usedSources[$source])) {
                        throw new InvalidArgumentException('This category list is out of date. Reopen the popup and try again.');
                    }
                    $usedSources[$source] = true;
                    if ($source !== $name) $renames[$source] = $name;
                }
                $categories[] = [
                    'name' => $name,
                    'background' => $this->taxonomyColour($raw['background'] ?? null),
                    'text' => $this->taxonomyColour($raw['text'] ?? null),
                ];
            }
            $priorityByCode = [];
            foreach ($rawPriorities as $raw) {
                if (!is_array($raw)) throw new InvalidArgumentException('Check the Notice Board priority list.');
                $code = (string) ($raw['code'] ?? '');
                if (!in_array($code, self::PRIORITIES, true) || isset($priorityByCode[$code])) {
                    throw new InvalidArgumentException('Keep the three stable priority levels.');
                }
                $priorityByCode[$code] = [
                    'code' => $code,
                    'name' => $this->taxonomyName($raw['name'] ?? '', 24, 'priority'),
                    'background' => $this->taxonomyColour($raw['background'] ?? null),
                    'text' => $this->taxonomyColour($raw['text'] ?? null),
                    'accent' => $this->taxonomyColour($raw['accent'] ?? null),
                ];
            }
            if (count($priorityByCode) !== count(self::PRIORITIES)) {
                throw new InvalidArgumentException('Keep the three stable priority levels.');
            }
            $priorities = array_map(static fn (string $code): array => $priorityByCode[$code], self::PRIORITIES);
            $new = ['categories' => $categories, 'priorities' => $priorities];
            $afterJson = json_encode($new, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $fallback = $categories[0]['name'];
            // Reassign in one pass, so a rename to another category's old name
            // cannot accidentally reclassify its notices a second time.
            $cases = [];
            $caseValues = [];
            foreach ($oldNames as $oldName) {
                $target = $renames[$oldName] ?? (isset($usedSources[$oldName]) ? $oldName : $fallback);
                if ($target === $oldName) continue;
                $cases[] = 'WHEN category = ? THEN ?';
                $caseValues[] = $oldName;
                $caseValues[] = $target;
            }
            if ($cases !== []) {
                $where = implode(',', array_fill(0, intdiv(count($caseValues), 2), '?'));
                // Build the WHERE list independently of target names.
                $sourceNames = [];
                for ($i = 0; $i < count($caseValues); $i += 2) $sourceNames[] = $caseValues[$i];
                $statement = $this->db->prepare('UPDATE hub_notice_posts SET category = CASE ' . implode(' ', $cases) . ' ELSE category END WHERE category IN (' . $where . ')');
                $statement->execute([...$caseValues, ...$sourceNames]);
            }
            $this->db->prepare('UPDATE hub_notice_taxonomy SET config_json = ?, updated_by_user_id = ? WHERE id = 1')
                ->execute([$afterJson, (int) $actor['id']]);
            if ($beforeJson !== $afterJson) {
                $this->db->prepare(
                    'INSERT INTO hub_site_edit_audit (action, target_key, previous_value, new_value, actor_user_id, actor_username)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute(['notice_taxonomy_updated', 'notice_board_taxonomy', $beforeJson, $afterJson, (int) $actor['id'], (string) $actor['username']]);
            }
            $this->db->commit();
            return $this->taxonomyFromJson($afterJson);
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $throwable;
        }
    }

    private function taxonomyFromJson(string|false $json): array
    {
        $data = $json ? json_decode($json, true) : null;
        if (!is_array($data) || !isset($data['categories'], $data['priorities'])) $data = self::DEFAULT_TAXONOMY;
        $data['version'] = hash('sha256', json_encode(['categories' => $data['categories'], 'priorities' => $data['priorities']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $data;
    }

    private function taxonomyName(mixed $value, int $limit, string $type): string
    {
        $name = trim((string) $value);
        if ($name === '' || mb_strlen($name) > $limit || preg_match('/[\x00-\x1F\x7F]/u', $name)) {
            throw new InvalidArgumentException("Choose a $type name up to $limit characters.");
        }
        return $name;
    }

    private function taxonomyColour(mixed $value): string
    {
        $colour = strtoupper(trim((string) $value));
        if (!preg_match('/^#[0-9A-F]{6}$/', $colour)) {
            throw new InvalidArgumentException('Choose valid six-digit colours for every category and priority.');
        }
        return $colour;
    }

    public function overview(
        int $userId,
        ?string $rawMonth = null,
        string $defaultDisplayPeriod = self::DEFAULT_DISPLAY_PERIOD,
        bool $priorityAffectsOrder = true
    ): array
    {
        $this->ensureLegacyImport();
        $period = $this->monthContext($rawMonth);
        $displayPeriod = $this->displayPeriod($userId, $defaultDisplayPeriod);
        $orderBy = $this->noticeOrderBy($priorityAffectsOrder);
        $statement = $this->db->prepare(
            "SELECT n.id, n.title, n.body, n.body_html, n.category, n.priority, n.pinned,
                    n.kind, n.sticky_background, n.sticky_text_color, n.status,
                    n.author_user_id, n.legacy_author_id, n.legacy_source_key, n.updated_by_user_id,
                    legacy.source_key AS legacy_author_source_key,
                    (n.author_user_id IS NULL AND legacy.id IS NOT NULL) AS author_is_placeholder,
                    DATE_FORMAT(n.expires_at, '%Y-%m-%d') AS expires_on,
                    DATE_FORMAT(n.expires_at, '%Y-%m-%dT%H:%i:%sZ') AS expires_at,
                    DATE_FORMAT(n.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(n.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, NULLIF(legacy.display_name, ''), 'Former user') AS author_name,
                    COALESCE(NULLIF(u.initials, ''), legacy.initials, '') AS author_initials,
                    COALESCE(NULLIF(u.avatar_colour, ''), IF(n.author_user_id IS NULL AND legacy.id IS NOT NULL, '#8A96A3', '')) AS author_avatar_colour,
                    (required_reader.notice_id IS NOT NULL) AS is_required,
                    (r.notice_id IS NOT NULL) AS is_read,
                    (f.notice_id IS NOT NULL) AS is_favourite,
                    (SELECT COUNT(*)
                     FROM hub_notice_required_readers target
                     JOIN users reader ON reader.id = target.user_id AND reader.active = 1 AND " . ObserverAccess::writableAccountSql('reader', 'notices') . "
                     JOIN hub_notice_reads receipt
                       ON receipt.notice_id = target.notice_id AND receipt.user_id = target.user_id
                     WHERE target.notice_id = n.id) AS read_count,
                    (SELECT COUNT(*)
                     FROM hub_notice_required_readers target
                     JOIN users reader ON reader.id = target.user_id AND reader.active = 1 AND " . ObserverAccess::writableAccountSql('reader', 'notices') . "
                     WHERE target.notice_id = n.id) AS audience_count,
                    (SELECT COUNT(*)
                     FROM hub_notice_replies reply
                     WHERE reply.notice_id = n.id) AS reply_count,
                    (SELECT COUNT(*)
                     FROM hub_notice_replies reply
                     WHERE reply.notice_id = n.id
                       AND (reply.author_user_id IS NULL OR reply.author_user_id <> ?)
                       AND NOT EXISTS (SELECT 1 FROM hub_notice_reply_reads seen
                                       WHERE seen.reply_id = reply.id AND seen.user_id = ?)) AS unread_reply_count,
                    (n.expires_at IS NOT NULL AND n.expires_at < UTC_TIMESTAMP()) AS expired
             FROM hub_notice_posts n
             LEFT JOIN users u ON u.id = n.author_user_id
             LEFT JOIN hub_notice_import_authors legacy ON legacy.id = n.legacy_author_id
             LEFT JOIN hub_notice_required_readers required_reader
               ON required_reader.notice_id = n.id AND required_reader.user_id = ?
               AND EXISTS (SELECT 1 FROM users viewer WHERE viewer.id = required_reader.user_id
                           AND viewer.active = 1 AND " . ObserverAccess::writableAccountSql('viewer', 'notices') . ")
             LEFT JOIN hub_notice_reads r ON r.notice_id = n.id AND r.user_id = ?
             LEFT JOIN hub_notice_favourites f ON f.notice_id = n.id AND f.user_id = ?
             WHERE n.status = 'published'
               AND n.kind = 'standard'
               AND n.created_at >= ? AND n.created_at < ?
             ORDER BY {$orderBy}
             LIMIT 250"
        );
        $statement->execute([$userId, $userId, $userId, $userId, $userId, $period['start_utc'], $period['end_utc']]);
        $notices = array_map(fn (array $notice): array => $this->normaliseNotice($notice, $userId), $statement->fetchAll());
        $requiredReaders = $this->requiredReaderMap(array_column($notices, 'id'));
        $attachmentMap = $this->attachments->forNotices(array_column($notices, 'id'));
        foreach ($notices as &$notice) {
            $notice['required_user_ids'] = $requiredReaders[$notice['id']] ?? [];
            $notice['attachments'] = $attachmentMap[$notice['id']] ?? [];
            $notice['display_periods'] = $this->displayPeriodsForNotice($notice, $period);
        }
        unset($notice);

        // Sticky notices are a separate, undated strip. They remain visible
        // when people browse older months or narrow the ordinary notice list.
        $stickyStatement = $this->db->prepare(
            "SELECT n.id, n.title, n.body, n.body_html, n.category, n.priority, n.pinned,
                    n.kind, n.sticky_background, n.sticky_text_color, n.status,
                    n.author_user_id, n.legacy_author_id, n.updated_by_user_id,
                    (n.author_user_id IS NULL AND legacy.id IS NOT NULL) AS author_is_placeholder,
                    DATE_FORMAT(n.expires_at, '%Y-%m-%d') AS expires_on,
                    DATE_FORMAT(n.expires_at, '%Y-%m-%dT%H:%i:%sZ') AS expires_at,
                    DATE_FORMAT(n.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(n.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, NULLIF(legacy.display_name, ''), 'Former user') AS author_name,
                    COALESCE(NULLIF(u.initials, ''), legacy.initials, '') AS author_initials,
                    COALESCE(NULLIF(u.avatar_colour, ''), '#8A96A3') AS author_avatar_colour,
                    0 AS is_required, 0 AS is_read, 0 AS read_count, 0 AS audience_count,
                    0 AS reply_count, 0 AS expired
             FROM hub_notice_posts n
             LEFT JOIN users u ON u.id = n.author_user_id
             LEFT JOIN hub_notice_import_authors legacy ON legacy.id = n.legacy_author_id
             WHERE n.status = 'published' AND n.kind = 'sticky'
               AND (n.expires_at IS NULL OR n.expires_at >= UTC_TIMESTAMP())
             ORDER BY n.created_at ASC, n.id ASC
             LIMIT 250"
        );
        $stickyStatement->execute();
        $stickyNotices = array_map(fn (array $notice): array => $this->normaliseNotice($notice, $userId), $stickyStatement->fetchAll());

        $stats = ['active' => 0, 'pinned' => 0, 'unread' => 0, 'yours' => 0];
        foreach ($notices as $notice) {
            if (!in_array($displayPeriod, $notice['display_periods'], true)) {
                continue;
            }
            $stats['active']++;
            $stats['pinned'] += $notice['pinned'] ? 1 : 0;
            $stats['unread'] += $notice['is_required'] && !$notice['is_read'] ? 1 : 0;
            $stats['yours'] += $notice['author_user_id'] === $userId ? 1 : 0;
        }

        $taxonomy = $this->taxonomy();
        return [
            'notices' => $notices,
            'sticky_notices' => $stickyNotices,
            'stats' => $stats,
            'categories' => array_column($taxonomy['categories'], 'name'),
            'priorities' => array_column($taxonomy['priorities'], 'code'),
            'taxonomy' => $taxonomy,
            'people' => $this->activePeople(),
            'month' => $period['month'],
            'month_label' => $period['label'],
            'display_period' => $displayPeriod,
            'previous_month' => $period['previous_month'],
            'next_month' => $period['next_month'],
            'current_month' => $period['current_month'],
        ];
    }

    public function saveDisplayPeriod(int $userId, string $rawPeriod): string
    {
        $period = strtolower(trim($rawPeriod));
        if (!in_array($period, self::DISPLAY_PERIODS, true)) {
            throw new InvalidArgumentException('Choose a valid Notice Board time period.');
        }

        $statement = $this->db->prepare(
            'INSERT INTO hub_user_preferences (user_id, preference_key, preference_value)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE preference_value = VALUES(preference_value)'
        );
        $statement->execute([$userId, self::DISPLAY_PERIOD_PREFERENCE, $period]);
        return $period;
    }

    public function latestForUser(int $userId, int $limit = 4): array
    {
        $this->ensureLegacyImport();
        $limit = max(1, min(8, $limit));
        $statement = $this->db->prepare(
            "SELECT n.id, n.title, n.body, n.body_html, n.category, n.priority, n.pinned,
                    n.kind, n.sticky_background, n.sticky_text_color, n.status,
                    n.author_user_id, n.legacy_author_id, n.legacy_source_key, n.updated_by_user_id,
                    legacy.source_key AS legacy_author_source_key,
                    (n.author_user_id IS NULL AND legacy.id IS NOT NULL) AS author_is_placeholder,
                    DATE_FORMAT(n.expires_at, '%Y-%m-%d') AS expires_on,
                    DATE_FORMAT(n.expires_at, '%Y-%m-%dT%H:%i:%sZ') AS expires_at,
                    DATE_FORMAT(n.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(n.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, NULLIF(legacy.display_name, ''), 'Former user') AS author_name,
                    COALESCE(NULLIF(u.initials, ''), legacy.initials, '') AS author_initials,
                    COALESCE(NULLIF(u.avatar_colour, ''), IF(n.author_user_id IS NULL AND legacy.id IS NOT NULL, '#8A96A3', '')) AS author_avatar_colour,
                    (required_reader.notice_id IS NOT NULL) AS is_required,
                    (r.notice_id IS NOT NULL) AS is_read,
                    0 AS expired
             FROM hub_notice_posts n
             LEFT JOIN users u ON u.id = n.author_user_id
             LEFT JOIN hub_notice_import_authors legacy ON legacy.id = n.legacy_author_id
             LEFT JOIN hub_notice_required_readers required_reader
               ON required_reader.notice_id = n.id AND required_reader.user_id = ?
               AND EXISTS (SELECT 1 FROM users viewer WHERE viewer.id = required_reader.user_id
                           AND viewer.active = 1 AND " . ObserverAccess::writableAccountSql('viewer', 'notices') . ")
             LEFT JOIN hub_notice_reads r ON r.notice_id = n.id AND r.user_id = ?
             WHERE n.status = 'published'
               AND n.kind = 'standard'
               AND (n.expires_at IS NULL OR n.expires_at >= UTC_TIMESTAMP())
             ORDER BY n.created_at DESC, n.id DESC
             LIMIT {$limit}"
        );
        $statement->execute([$userId, $userId]);
        return array_map(fn (array $notice): array => $this->normaliseNotice($notice, $userId), $statement->fetchAll());
    }

    private function noticeOrderBy(bool $priorityAffectsOrder): string
    {
        if ($priorityAffectsOrder) {
            return "n.pinned DESC, FIELD(n.priority, 'urgent', 'important', 'normal'), n.created_at DESC, n.id DESC";
        }

        return 'n.pinned DESC, n.created_at DESC, n.id DESC';
    }

    public function create(int $userId, array $payload, array $actor, array $uploads = []): array
    {
        if (!ObserverAccess::canWriteModule($actor, 'notices')) throw new InvalidArgumentException('Your Notice Board access is view-only.');
        $data = $this->normalisePayload($payload, null, !empty($actor['can_manage_notices']));
        if ($data['kind'] !== 'standard' && $uploads !== []) {
            throw new InvalidArgumentException('Attachments belong on standard notices, not sticky strips.');
        }
        $prepared = $this->attachments->prepare($uploads, 0, 0);
        $storedPaths = [];
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'INSERT INTO hub_notice_posts
                    (title, body, body_html, category, priority, pinned, kind, sticky_background, sticky_text_color,
                     expires_at, author_user_id, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([
                $data['title'], $data['body'], $data['body_html'], $data['category'], $data['priority'],
                $data['pinned'] ? 1 : 0, $data['kind'], $data['sticky_background'], $data['sticky_text_color'],
                $data['expires_at'], $userId, $userId,
            ]);
            $noticeId = (int) $this->db->lastInsertId();
            $this->attachments->store($noticeId, $prepared, $storedPaths);
            $this->syncRequiredReaders($noticeId, $data['required_user_ids']);
            $author = trim((string) (($actor['display_name'] ?? '') ?: ($actor['username'] ?? 'A colleague')));
            $this->notifyRequiredReaders(
                $noticeId,
                $data['required_user_ids'],
                $userId,
                $author,
                $data['title'],
                $data['priority'],
                (new DateTimeImmutable('now', $this->timezone))->format('Y-m'),
                false
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->attachments->removeFiles($storedPaths);
            throw $throwable;
        }

        return $this->notice($noticeId, $userId);
    }

    public function update(int $noticeId, array $payload, array $actor, array $uploads = []): array
    {
        $existing = $this->rawNotice($noticeId);
        $existing['required_user_ids'] = $this->requiredReaderIds($noticeId);
        $this->assertCanChange($existing, $actor);
        $data = $this->normalisePayload($payload, $existing, !empty($actor['can_manage_notices']));
        $removeIds = $payload['remove_attachment_ids'] ?? [];
        if (!is_array($removeIds) || !array_is_list($removeIds)) {
            throw new InvalidArgumentException('Choose valid attachments to remove.');
        }
        if ($data['kind'] !== 'standard' && ($uploads !== [] || $removeIds !== [])) {
            throw new InvalidArgumentException('Attachments belong on standard notices, not sticky strips.');
        }
        $removal = $this->attachments->removal($noticeId, $removeIds);
        $prepared = $this->attachments->prepare($uploads, $removal['count'], $removal['bytes']);
        $storedPaths = [];
        $newReaders = array_values(array_diff($data['required_user_ids'], $existing['required_user_ids']));
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'UPDATE hub_notice_posts
                 SET title = ?, body = ?, body_html = ?, category = ?, priority = ?, pinned = ?,
                     sticky_background = ?, sticky_text_color = ?, expires_at = ?, updated_by_user_id = ?
                 WHERE id = ? AND status = \'published\''
            );
            $statement->execute([
                $data['title'], $data['body'], $data['body_html'], $data['category'], $data['priority'],
                $data['pinned'] ? 1 : 0, $data['sticky_background'], $data['sticky_text_color'],
                $data['expires_at'], (int) $actor['id'], $noticeId,
            ]);
            $this->attachments->deleteRows($noticeId, $removeIds);
            $this->attachments->store($noticeId, $prepared, $storedPaths);
            $this->syncRequiredReaders($noticeId, $data['required_user_ids']);
            if ($newReaders !== []) {
                $author = trim((string) (($actor['display_name'] ?? '') ?: ($actor['username'] ?? 'A colleague')));
                $created = (new DateTimeImmutable((string) $existing['created_at']))->setTimezone($this->timezone);
                $this->notifyRequiredReaders(
                    $noticeId,
                    $newReaders,
                    (int) $actor['id'],
                    $author,
                    $data['title'],
                    $data['priority'],
                    $created->format('Y-m'),
                    true
                );
            }
            $this->db->commit();
            $this->attachments->removeFiles($removal['paths']);
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->attachments->removeFiles($storedPaths);
            throw $throwable;
        }
        return $this->notice($noticeId, (int) $actor['id']);
    }

    public function archive(int $noticeId, array $actor): void
    {
        $existing = $this->rawNotice($noticeId);
        $this->assertCanChange($existing, $actor);
        $statement = $this->db->prepare(
            "UPDATE hub_notice_posts SET status = 'archived', pinned = 0, updated_by_user_id = ?
             WHERE id = ? AND status = 'published'"
        );
        $statement->execute([(int) $actor['id'], $noticeId]);
        if ($statement->rowCount() !== 1) {
            throw new InvalidArgumentException('That notice has already been removed.');
        }
    }

    public function setFavourite(int $noticeId, int $userId, bool $favourite): bool
    {
        $available = $this->db->prepare(
            "SELECT id FROM hub_notice_posts WHERE id = ? AND kind = 'standard' AND status = 'published' LIMIT 1"
        );
        $available->execute([$noticeId]);
        if (!$available->fetchColumn()) {
            throw new InvalidArgumentException('That notice is no longer available to favourite.');
        }
        if ($favourite) {
            $this->db->prepare(
                'INSERT IGNORE INTO hub_notice_favourites (notice_id, user_id) VALUES (?, ?)'
            )->execute([$noticeId, $userId]);
        } else {
            $this->db->prepare(
                'DELETE FROM hub_notice_favourites WHERE notice_id = ? AND user_id = ?'
            )->execute([$noticeId, $userId]);
        }
        return $favourite;
    }

    public function linkImportedAuthor(int $legacyAuthorId, int $userId, array $actor): array
    {
        if (strcasecmp(trim((string) ($actor['position'] ?? '')), 'Administrator') !== 0) {
            throw new InvalidArgumentException('Only an Administrator can link an imported notice author.');
        }
        if ($legacyAuthorId < 1 || $userId < 1) {
            throw new InvalidArgumentException('Choose a valid imported author and Hub account.');
        }

        $account = $this->db->prepare(
            "SELECT id, username, display_name
             FROM users
             WHERE id = ? AND active = 1
             LIMIT 1"
        );
        $account->execute([$userId]);
        $linkedAccount = $account->fetch();
        if (!$linkedAccount) {
            throw new InvalidArgumentException('That Hub account is no longer available.');
        }

        $this->db->beginTransaction();
        try {
            $placeholder = $this->db->prepare(
                'SELECT id, display_name
                 FROM hub_notice_import_authors
                 WHERE id = ?
                 FOR UPDATE'
            );
            $placeholder->execute([$legacyAuthorId]);
            $legacyAuthor = $placeholder->fetch();
            if (!$legacyAuthor) {
                throw new InvalidArgumentException('That imported author could not be found.');
            }

            $this->db->prepare(
                'UPDATE hub_notice_import_authors
                 SET linked_user_id = ?, linked_by_user_id = ?, linked_at = UTC_TIMESTAMP()
                 WHERE id = ?'
            )->execute([$userId, (int) $actor['id'], $legacyAuthorId]);
            $notices = $this->db->prepare(
                'UPDATE hub_notice_posts
                 SET author_user_id = ?, updated_by_user_id = ?
                 WHERE legacy_author_id = ?'
            );
            $notices->execute([$userId, (int) $actor['id'], $legacyAuthorId]);
            $noticeCount = $notices->rowCount();
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return [
            'legacy_author_id' => $legacyAuthorId,
            'legacy_name' => (string) $legacyAuthor['display_name'],
            'user_id' => (int) $linkedAccount['id'],
            'display_name' => trim((string) ($linkedAccount['display_name'] ?? ''))
                ?: (string) $linkedAccount['username'],
            'notice_count' => $noticeCount,
        ];
    }

    public function markRead(int $userId, array $rawIds): int
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): int => (int) $id,
            $rawIds
        ), static fn (int $id): bool => $id > 0))), 0, 250);
        if ($ids === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->db->prepare(
            "INSERT IGNORE INTO hub_notice_reads (notice_id, user_id)
             SELECT n.id, ?
             FROM hub_notice_posts n
             JOIN hub_notice_required_readers target
               ON target.notice_id = n.id AND target.user_id = ?
             WHERE n.status = 'published' AND n.kind = 'standard' AND n.id IN ($placeholders)"
        );
        $statement->execute([$userId, $userId, ...$ids]);
        return $statement->rowCount();
    }

    public function setRead(int $noticeId, int $userId, bool $read): array
    {
        $notice = $this->rawNotice($noticeId);
        if ((string) ($notice['kind'] ?? 'standard') === 'sticky') {
            throw new InvalidArgumentException('Sticky notices do not use read receipts.');
        }
        $required = $this->db->prepare(
            'SELECT 1 FROM hub_notice_required_readers WHERE notice_id = ? AND user_id = ? LIMIT 1'
        );
        $required->execute([$noticeId, $userId]);
        if ($required->fetchColumn() === false) {
            throw new InvalidArgumentException('This notice does not require your acknowledgement.');
        }
        if ($read) {
            $statement = $this->db->prepare(
                "INSERT IGNORE INTO hub_notice_reads (notice_id, user_id)
                 SELECT id, ? FROM hub_notice_posts WHERE id = ? AND status = 'published'"
            );
            $statement->execute([$userId, $noticeId]);
        } else {
            $statement = $this->db->prepare(
                'DELETE FROM hub_notice_reads WHERE notice_id = ? AND user_id = ?'
            );
            $statement->execute([$noticeId, $userId]);
        }
        return [
            'notice_id' => $noticeId,
            'is_read' => $read,
            'readership' => $read ? $this->readership($noticeId, $userId) : null,
        ];
    }

    public function readership(int $noticeId, int $viewerId, bool $canManage = false): array
    {
        $notice = $this->rawNotice($noticeId);
        if ((string) ($notice['kind'] ?? 'standard') === 'sticky') {
            throw new InvalidArgumentException('Sticky notices do not use read receipts.');
        }
        $acknowledged = $this->db->prepare(
            'SELECT 1 FROM hub_notice_reads WHERE notice_id = ? AND user_id = ? LIMIT 1'
        );
        $acknowledged->execute([$noticeId, $viewerId]);
        $isAuthor = (int) ($notice['author_user_id'] ?? 0) === $viewerId;
        if (!$isAuthor && !$canManage && $acknowledged->fetchColumn() === false) {
            throw new InvalidArgumentException('Acknowledge this notice before viewing other read confirmations.');
        }

        $statement = $this->db->prepare(
            "SELECT u.id, u.username, u.display_name, COALESCE(u.initials, '') AS initials,
                    COALESCE(u.avatar_colour, '') AS avatar_colour, u.position,
                    DATE_FORMAT(r.read_at, '%Y-%m-%dT%H:%i:%sZ') AS read_at
             FROM hub_notice_required_readers target
             JOIN users u ON u.id = target.user_id AND u.active = 1 AND " . ObserverAccess::writableAccountSql('u', 'notices') . "
             LEFT JOIN hub_notice_reads r
               ON r.user_id = target.user_id AND r.notice_id = target.notice_id
             WHERE target.notice_id = ?
             ORDER BY (r.read_at IS NULL), r.read_at ASC,
                      COALESCE(NULLIF(u.display_name, ''), u.username) ASC"
        );
        $statement->execute([$noticeId]);
        $readers = [];
        $awaiting = [];
        foreach ($statement->fetchAll() as $person) {
            $person['id'] = (int) $person['id'];
            $person['display_name'] = trim((string) ($person['display_name'] ?? ''))
                ?: (string) $person['username'];
            $person['is_viewer'] = $person['id'] === $viewerId;
            $person['has_read'] = $person['read_at'] !== null;
            if ($person['has_read']) {
                $readers[] = $person;
            } else {
                $awaiting[] = $person;
            }
        }

        return [
            'notice_id' => $noticeId,
            'title' => (string) $notice['title'],
            'read_count' => count($readers),
            'audience_count' => count($readers) + count($awaiting),
            'readers' => $readers,
            'awaiting' => $awaiting,
        ];
    }

    public function replies(int $noticeId, int $viewerId): array
    {
        $context = $this->replyContext($noticeId, $viewerId);
        $statement = $this->db->prepare(
            "SELECT reply.id, reply.notice_id, reply.author_user_id, reply.body,
                    DATE_FORMAT(reply.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(reply.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, NULLIF(legacy.display_name, ''), 'Former user') AS author_name,
                    COALESCE(NULLIF(u.initials, ''), legacy.initials, '') AS author_initials,
                    COALESCE(NULLIF(u.avatar_colour, ''), IF(legacy.id IS NULL, '', '#8A96A3')) AS author_avatar_colour,
                    COALESCE(u.position, '') AS author_position,
                    (SELECT COUNT(*) FROM hub_notice_reply_likes reaction WHERE reaction.reply_id = reply.id) AS like_count,
                    EXISTS (SELECT 1 FROM hub_notice_reply_likes reaction
                            WHERE reaction.reply_id = reply.id AND reaction.user_id = ?) AS liked_by_me
             FROM hub_notice_replies reply
             LEFT JOIN users u ON u.id = reply.author_user_id
             LEFT JOIN hub_notice_import_authors legacy ON legacy.id = reply.legacy_author_id
             WHERE reply.notice_id = ?
             ORDER BY reply.created_at ASC, reply.id ASC"
        );
        $statement->execute([$viewerId, $noticeId]);
        $replies = array_map(
            fn (array $reply): array => $this->normaliseReply($reply, $viewerId),
            $statement->fetchAll()
        );
        if ($replies !== []) {
            $seenBy = $this->replyReadership($noticeId);
            foreach ($replies as &$reply) {
                $reply['seen_by'] = $seenBy[$reply['id']] ?? [];
                $reply['seen_by_viewer'] = in_array($viewerId, array_column($reply['seen_by'], 'id'), true);
            }
            unset($reply);
        }

        return [
            'notice_id' => $noticeId,
            'title' => (string) $context['notice']['title'],
            'is_required' => $context['is_required'],
            'expired' => $context['expired'],
            'can_reply' => $context['can_reply'],
            'reply_count' => count($replies),
            'replies' => $replies,
        ];
    }

    public function markRepliesSeen(int $noticeId, int $viewerId, array $replyIds): int
    {
        if ($viewerId < 1 || $replyIds === [] || count($replyIds) > 100
            || array_filter($replyIds, static fn (mixed $id): bool => !is_int($id) || $id < 1) !== []) {
            throw new InvalidArgumentException('Choose between 1 and 100 valid replies.');
        }
        $this->replyContext($noticeId, $viewerId);
        $replyIds = array_values(array_unique($replyIds));
        $placeholders = implode(',', array_fill(0, count($replyIds), '?'));

        $this->db->beginTransaction();
        try {
            $record = $this->db->prepare(
                "INSERT IGNORE INTO hub_notice_reply_reads (reply_id, user_id)
                 SELECT reply.id, viewer.id
                 FROM hub_notice_replies reply
                 JOIN hub_notice_posts notice ON notice.id = reply.notice_id
                 JOIN users viewer ON viewer.id = ? AND viewer.active = 1
                 WHERE notice.id = ? AND notice.status = 'published' AND notice.kind = 'standard'
                   AND (reply.author_user_id IS NULL OR reply.author_user_id <> viewer.id)
                   AND reply.id IN ($placeholders)"
            );
            $record->execute([$viewerId, $noticeId, ...$replyIds]);
            $updated = $record->rowCount();

            if ($updated > 0) {
                $seen = $this->db->prepare(
                    "SELECT seen.reply_id
                     FROM hub_notice_reply_reads seen
                     JOIN hub_notice_replies reply ON reply.id = seen.reply_id
                     WHERE seen.user_id = ? AND reply.notice_id = ? AND seen.reply_id IN ($placeholders)"
                );
                $seen->execute([$viewerId, $noticeId, ...$replyIds]);
                $this->notifications->markNoticeRepliesRead($viewerId, $noticeId, $seen->fetchAll(PDO::FETCH_COLUMN));
            }

            $this->db->commit();
            return $updated;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    public function setReplyLike(int $noticeId, int $replyId, bool $liked, array $actor): array
    {
        $userId = (int) ($actor['id'] ?? 0);
        if ($userId < 1 || !ObserverAccess::canWriteModule($actor, 'notices')) {
            throw new InvalidArgumentException('You cannot like replies with this account.');
        }

        $this->db->beginTransaction();
        try {
            $available = $this->db->prepare(
                "SELECT reply.id
                 FROM hub_notice_replies reply
                 JOIN hub_notice_posts notice ON notice.id = reply.notice_id
                 JOIN users viewer ON viewer.id = ? AND viewer.active = 1
                 WHERE notice.id = ? AND reply.id = ? AND notice.status = 'published'
                   AND notice.kind = 'standard' FOR UPDATE"
            );
            $available->execute([$userId, $noticeId, $replyId]);
            if ($available->fetchColumn() === false) {
                throw new InvalidArgumentException('That reply is no longer available.');
            }

            $save = $this->db->prepare($liked
                ? 'INSERT IGNORE INTO hub_notice_reply_likes (reply_id, user_id) VALUES (?, ?)'
                : 'DELETE FROM hub_notice_reply_likes WHERE reply_id = ? AND user_id = ?');
            $save->execute([$replyId, $userId]);
            $updated = $save->rowCount() > 0;
            $discussion = $this->replies($noticeId, $userId) + ['updated' => $updated];
            if ($updated) (new LiveUpdateRepository($this->db))->touch('notices');
            $this->db->commit();
            return $discussion;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function replyReadership(int $noticeId): array
    {
        $statement = $this->db->prepare(
            "SELECT seen.reply_id, reader.id,
                    COALESCE(NULLIF(TRIM(reader.display_name), ''), reader.username) AS display_name,
                    DATE_FORMAT(seen.seen_at, '%Y-%m-%dT%H:%i:%sZ') AS seen_at
             FROM hub_notice_replies reply
             JOIN hub_notice_reply_reads seen ON seen.reply_id = reply.id
             JOIN users reader ON reader.id = seen.user_id
             WHERE reply.notice_id = ?
             ORDER BY seen.seen_at, reader.id"
        );
        $statement->execute([$noticeId]);
        $readersByReply = [];
        foreach ($statement->fetchAll() as $reader) {
            $readersByReply[(int) $reader['reply_id']][] = [
                'id' => (int) $reader['id'],
                'display_name' => (string) $reader['display_name'],
                'seen_at' => (string) $reader['seen_at'],
            ];
        }
        return $readersByReply;
    }

    public function addReply(int $noticeId, string $body, array $actor): array
    {
        if (!ObserverAccess::canWriteModule($actor, 'notices')) throw new InvalidArgumentException('Your Notice Board access is view-only.');
        $userId = (int) ($actor['id'] ?? 0);
        $body = self::normaliseReplyBody($body);
        if ($userId < 1) {
            throw new InvalidArgumentException('Sign in again before replying.');
        }
        $context = $this->replyContext($noticeId, $userId);
        if (!$context['can_reply']) {
            throw new InvalidArgumentException($context['expired']
                ? 'This notice has expired and is no longer accepting replies.'
                : 'Only the author and people required to read this notice can reply.');
        }

        $this->db->beginTransaction();
        try {
            $insert = $this->db->prepare(
                "INSERT INTO hub_notice_replies (notice_id, author_user_id, body)
                 SELECT n.id, ?, ?
                 FROM hub_notice_posts n
                 WHERE n.id = ? AND n.status = 'published' AND n.kind = 'standard'
                   AND (n.author_user_id = ? OR EXISTS (
                       SELECT 1 FROM hub_notice_required_readers target
                       WHERE target.notice_id = n.id AND target.user_id = ?
                   ))
                   AND (n.expires_at IS NULL OR n.expires_at >= UTC_TIMESTAMP())"
            );
            $insert->execute([$userId, $body, $noticeId, $userId, $userId]);
            if ($insert->rowCount() !== 1) {
                throw new InvalidArgumentException('You are no longer able to reply to this notice.');
            }
            $replyId = (int) $this->db->lastInsertId();

            $authorId = (int) ($context['notice']['author_user_id'] ?? 0);
            if ($authorId > 0 && $authorId !== $userId) {
                $actorName = trim((string) (($actor['display_name'] ?? '') ?: ($actor['username'] ?? 'A colleague')));
                $noticeTitle = trim((string) ($context['notice']['title'] ?? ''));
                $this->notifications->create(
                    $authorId,
                    'notice_reply',
                    'New reply to your notice',
                    $noticeTitle !== ''
                        ? $actorName . ' replied to “' . $noticeTitle . '”.'
                        : $actorName . ' replied to your notice.',
                    $this->replyNotificationLink($context['notice'], $replyId),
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

        return $this->replies($noticeId, $userId);
    }

    public function editReply(int $noticeId, int $replyId, string $body, array $actor, ?string $previousBody = null): array
    {
        $userId = (int) ($actor['id'] ?? 0);
        if ($userId < 1 || !ObserverAccess::canWriteModule($actor, 'notices')) {
            throw new InvalidArgumentException('You cannot edit replies with this account.');
        }
        $body = self::normaliseReplyBody($body);
        // Published discussions stay editable by their authors, even when the
        // notice has stopped accepting new replies. Archived/sticky posts do not.
        $this->replyContext($noticeId, $userId);
        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare('SELECT body FROM hub_notice_replies WHERE id = ? AND notice_id = ? AND author_user_id = ?');
            $find->execute([$replyId, $noticeId, $userId]);
            $stored = $find->fetchColumn();
            if ($stored === false) throw new InvalidArgumentException('You can only edit your own replies.');
            if ($previousBody !== null && $previousBody !== $stored) {
                throw new InvalidArgumentException('This reply has changed since you opened it. Cancel and reopen Edit to use the latest version.');
            }
            $updated = $body !== $stored;
            if ($updated) {
                $save = $this->db->prepare("UPDATE hub_notice_replies SET body = ?, updated_at = UTC_TIMESTAMP()
                    WHERE id = ? AND notice_id = ? AND author_user_id = ? AND SHA2(body, 256) = ?
                      AND EXISTS (SELECT 1 FROM hub_notice_posts n WHERE n.id = hub_notice_replies.notice_id AND n.status = 'published' AND n.kind = 'standard')");
                $save->execute([$body, $replyId, $noticeId, $userId, hash('sha256', $stored)]);
                if ($save->rowCount() !== 1) throw new InvalidArgumentException('That reply has changed or the notice is no longer available. Reopen the discussion and try again.');
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return $this->replies($noticeId, $userId) + ['updated' => $updated];
    }

    public function deleteReply(int $noticeId, int $replyId, array $actor): array
    {
        $userId = (int) ($actor['id'] ?? 0);
        if ($userId < 1 || !ObserverAccess::canWriteModule($actor, 'notices')) {
            throw new InvalidArgumentException('You cannot delete replies with this account.');
        }
        $notice = $this->replyContext($noticeId, $userId)['notice'];
        $this->db->beginTransaction();
        try {
            $delete = $this->db->prepare(
                "DELETE FROM hub_notice_replies
                 WHERE id = ? AND notice_id = ? AND author_user_id = ?
                   AND EXISTS (SELECT 1 FROM hub_notice_posts n WHERE n.id = hub_notice_replies.notice_id
                               AND n.status = 'published' AND n.kind = 'standard')"
            );
            $delete->execute([$replyId, $noticeId, $userId]);
            if ($delete->rowCount() !== 1) {
                throw new InvalidArgumentException('You can only delete your own replies while the notice is available.');
            }
            $noticeAuthorId = (int) ($notice['author_user_id'] ?? 0);
            if ($noticeAuthorId > 0 && $noticeAuthorId !== $userId) {
                $this->notifications->deleteNoticeReplyAlert($noticeAuthorId, $this->replyNotificationLink($notice, $replyId));
            }
            $discussion = $this->replies($noticeId, $userId);
            $this->db->commit();
            return $discussion;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function replyNotificationLink(array $notice, int $replyId): string
    {
        $month = (new DateTimeImmutable((string) $notice['created_at'], new DateTimeZone('UTC')))
            ->setTimezone($this->timezone)->format('Y-m');
        return '/tools/notice-board?month=' . $month . '&reply=' . $replyId . '#notice-' . (int) $notice['id'];
    }

    public static function normaliseReplyBody(string $body): string
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 2000) throw new InvalidArgumentException('Write a reply of up to 2,000 characters.');
        return $body;
    }

    public static function canEditReply(array $reply, int $viewerId): bool
    {
        return $viewerId > 0 && (int) ($reply['author_user_id'] ?? 0) === $viewerId;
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
            $this->ensureLegacyFollowupImport();
            return;
        }

        $sourcePath = dirname(__DIR__) . '/database/imports/notice-board-2026.json';
        if (!is_file($sourcePath) || is_link($sourcePath)) {
            throw new RuntimeException('The historical Notice Board import file is missing or unsafe.');
        }
        $source = file_get_contents($sourcePath);
        if ($source === false) {
            throw new RuntimeException('The historical Notice Board import file could not be read.');
        }
        $import = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        $people = is_array($import['people'] ?? null) ? $import['people'] : [];
        $authors = is_array($import['authors'] ?? null) ? $import['authors'] : [];
        $notices = is_array($import['notices'] ?? null) ? $import['notices'] : [];
        $expected = (int) ($import['expected_notices'] ?? 0);
        if (($import['import_key'] ?? null) !== self::LEGACY_IMPORT_KEY
            || $expected < 1
            || count($notices) !== $expected
            || $people === []
            || $authors === []) {
            throw new RuntimeException('The historical Notice Board import file did not pass validation.');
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
            if (str_starts_with((string) $lockedMarker->fetchColumn(), 'complete:')) {
                $this->db->commit();
                return;
            }

            $accountIndex = $this->importAccountIndex();
            $personAccounts = [];
            foreach ($people as $person) {
                if (!is_array($person)) {
                    throw new RuntimeException('The historical Notice Board contains an invalid person.');
                }
                $code = strtoupper(trim((string) ($person['initials'] ?? '')));
                if ($code === '' || isset($personAccounts[$code])) {
                    throw new RuntimeException('The historical Notice Board contains an invalid person code.');
                }
                $personAccounts[$code] = $this->resolveImportedAccount($person, $accountIndex);
            }

            $upsertAuthor = $this->db->prepare(
                'INSERT INTO hub_notice_import_authors
                    (source_key, display_name, initials, linked_user_id)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    display_name = VALUES(display_name),
                    initials = VALUES(initials),
                    linked_user_id = COALESCE(linked_user_id, VALUES(linked_user_id))'
            );
            $findAuthor = $this->db->prepare(
                'SELECT id, linked_user_id FROM hub_notice_import_authors WHERE source_key = ? LIMIT 1'
            );
            $authorIds = [];
            $authorAccounts = [];
            foreach ($authors as $author) {
                if (!is_array($author)) {
                    throw new RuntimeException('The historical Notice Board contains an invalid author.');
                }
                $sourceKey = trim((string) ($author['source_key'] ?? ''));
                $displayName = trim((string) ($author['display_name'] ?? ''));
                $initials = strtoupper(trim((string) ($author['initials'] ?? '')));
                if (!str_starts_with($sourceKey, 'notice-board-2026:author:')
                    || $displayName === ''
                    || mb_strlen($displayName) > 160
                    || mb_strlen($initials) > 12
                    || isset($authorIds[$sourceKey])) {
                    throw new RuntimeException('The historical Notice Board contains an invalid author.');
                }
                $matchedAccount = $this->resolveImportedAccount($author, $accountIndex);
                $upsertAuthor->execute([$sourceKey, $displayName, $initials, $matchedAccount]);
                $findAuthor->execute([$sourceKey]);
                $storedAuthor = $findAuthor->fetch();
                if (!$storedAuthor) {
                    throw new RuntimeException('The historical Notice Board author could not be prepared.');
                }
                $authorIds[$sourceKey] = (int) $storedAuthor['id'];
                $authorAccounts[$sourceKey] = $storedAuthor['linked_user_id'] === null
                    ? null
                    : (int) $storedAuthor['linked_user_id'];
            }

            $insertNotice = $this->db->prepare(
                'INSERT IGNORE INTO hub_notice_posts
                    (title, body, body_html, category, priority, pinned, status, expires_at,
                     author_user_id, legacy_author_id, legacy_source_key, updated_by_user_id,
                     created_at, updated_at)
                 VALUES (?, ?, NULL, ?, ?, ?, \'published\', NULL, ?, ?, ?, NULL, ?, ?)'
            );
            $findNotice = $this->db->prepare(
                'SELECT id FROM hub_notice_posts WHERE legacy_source_key = ? LIMIT 1'
            );
            $insertRequired = $this->db->prepare(
                'INSERT IGNORE INTO hub_notice_required_readers (notice_id, user_id, required_at)
                 VALUES (?, ?, ?)'
            );
            $insertRead = $this->db->prepare(
                'INSERT IGNORE INTO hub_notice_reads (notice_id, user_id, read_at)
                 VALUES (?, ?, ?)'
            );

            foreach ($notices as $notice) {
                if (!is_array($notice)) {
                    throw new RuntimeException('The historical Notice Board contains an invalid notice.');
                }
                $sourceKey = trim((string) ($notice['legacy_source_key'] ?? ''));
                $authorSourceKey = trim((string) ($notice['author_source_key'] ?? ''));
                $title = trim((string) ($notice['title'] ?? ''));
                $body = trim((string) ($notice['body'] ?? ''));
                $category = trim((string) ($notice['category'] ?? 'General'));
                $priority = strtolower(trim((string) ($notice['priority'] ?? 'normal')));
                $createdAt = trim((string) ($notice['created_at'] ?? ''));
                if (!str_starts_with($sourceKey, 'notice-board-2026:')
                    || !isset($authorIds[$authorSourceKey])
                    || mb_strlen($title) < 3
                    || mb_strlen($title) > 180
                    || $body === ''
                    || mb_strlen($body) > 5000
                    || !in_array($category, self::CATEGORIES, true)
                    || !in_array($priority, self::PRIORITIES, true)
                    || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $createdAt)) {
                    throw new RuntimeException('The historical Notice Board contains an invalid notice.');
                }

                $insertNotice->execute([
                    $title,
                    $body,
                    $category,
                    $priority,
                    !empty($notice['pinned']) ? 1 : 0,
                    $authorAccounts[$authorSourceKey],
                    $authorIds[$authorSourceKey],
                    $sourceKey,
                    $createdAt,
                    $createdAt,
                ]);
                $findNotice->execute([$sourceKey]);
                $noticeId = (int) $findNotice->fetchColumn();
                if ($noticeId < 1) {
                    throw new RuntimeException('The historical Notice Board notice could not be prepared.');
                }

                $requiredCodes = is_array($notice['required_person_codes'] ?? null)
                    ? $notice['required_person_codes']
                    : [];
                $readCodes = array_fill_keys(
                    is_array($notice['read_person_codes'] ?? null) ? $notice['read_person_codes'] : [],
                    true
                );
                foreach (array_values(array_unique($requiredCodes)) as $rawCode) {
                    $code = strtoupper(trim((string) $rawCode));
                    $requiredUserId = $personAccounts[$code] ?? null;
                    if ($requiredUserId === null) {
                        continue;
                    }
                    $insertRequired->execute([$noticeId, $requiredUserId, $createdAt]);
                    if (isset($readCodes[$code])) {
                        $insertRead->execute([$noticeId, $requiredUserId, $createdAt]);
                    }
                }
            }

            $count = $this->db->query(
                "SELECT COUNT(*) FROM hub_notice_posts
                 WHERE legacy_source_key LIKE 'notice-board-2026:%'
                   AND legacy_source_key NOT LIKE 'notice-board-2026:followup:%'"
            )->fetchColumn();
            if ((int) $count !== $expected) {
                throw new RuntimeException('The historical Notice Board import did not complete.');
            }
            $this->db->prepare(
                'UPDATE hub_portal_settings SET setting_value = ? WHERE setting_key = ?'
            )->execute(['complete:' . $expected, self::LEGACY_IMPORT_KEY]);
            $this->db->commit();
            $this->ensureLegacyFollowupImport();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    private function ensureLegacyFollowupImport(): void
    {
        $marker = $this->db->prepare(
            'SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? LIMIT 1'
        );
        $marker->execute([self::LEGACY_FOLLOWUP_KEY]);
        if (str_starts_with((string) $marker->fetchColumn(), 'complete:')) {
            return;
        }

        $sourcePath = dirname(__DIR__) . '/database/imports/notice-board-2026-followup-20260927.json';
        if (!is_file($sourcePath) || is_link($sourcePath)) {
            throw new RuntimeException('The Notice Board follow-up import file is missing or unsafe.');
        }
        $source = file_get_contents($sourcePath);
        if ($source === false) {
            throw new RuntimeException('The Notice Board follow-up import file could not be read.');
        }
        $import = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        $people = $import['people'] ?? null;
        $authors = $import['authors'] ?? null;
        $newNotices = $import['new_notices'] ?? null;
        $corrections = $import['corrections'] ?? null;
        $replies = $import['replies'] ?? null;
        if (($import['import_key'] ?? null) !== self::LEGACY_FOLLOWUP_KEY
            || ($import['source_import_key'] ?? null) !== self::LEGACY_IMPORT_KEY
            || !is_array($people) || !is_array($authors)
            || !is_array($newNotices) || !is_array($corrections) || !is_array($replies)
            || count($newNotices) !== (int) ($import['expected_new_notices'] ?? -1)
            || count($corrections) !== (int) ($import['expected_corrections'] ?? -1)
            || count($replies) !== (int) ($import['expected_replies'] ?? -1)
            || $newNotices === [] || $authors === []) {
            throw new RuntimeException('The Notice Board follow-up import did not pass validation.');
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                "INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value)
                 VALUES (?, 'running')"
            )->execute([self::LEGACY_FOLLOWUP_KEY]);
            $lockedMarker = $this->db->prepare(
                'SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE'
            );
            $lockedMarker->execute([self::LEGACY_FOLLOWUP_KEY]);
            if (str_starts_with((string) $lockedMarker->fetchColumn(), 'complete:')) {
                $this->db->commit();
                return;
            }

            $accountIndex = $this->importAccountIndex();
            $personAccounts = [];
            foreach ($people as $person) {
                if (!is_array($person)) {
                    throw new RuntimeException('The Notice Board follow-up contains an invalid person.');
                }
                $code = strtoupper(trim((string) ($person['initials'] ?? '')));
                if ($code === '' || isset($personAccounts[$code])) {
                    throw new RuntimeException('The Notice Board follow-up contains an invalid person code.');
                }
                $personAccounts[$code] = $this->resolveImportedAccount($person, $accountIndex);
            }

            $upsertAuthor = $this->db->prepare(
                'INSERT INTO hub_notice_import_authors
                    (source_key, display_name, initials, linked_user_id)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    display_name = VALUES(display_name),
                    initials = VALUES(initials),
                    linked_user_id = COALESCE(linked_user_id, VALUES(linked_user_id))'
            );
            $findAuthor = $this->db->prepare(
                'SELECT id, linked_user_id FROM hub_notice_import_authors WHERE source_key = ? LIMIT 1'
            );
            $authorIds = [];
            $authorAccounts = [];
            foreach ($authors as $author) {
                if (!is_array($author)) {
                    throw new RuntimeException('The Notice Board follow-up contains an invalid author.');
                }
                $sourceKey = trim((string) ($author['source_key'] ?? ''));
                $displayName = trim((string) ($author['display_name'] ?? ''));
                $initials = strtoupper(trim((string) ($author['initials'] ?? '')));
                if (!str_starts_with($sourceKey, 'notice-board-2026:author:')
                    || $displayName === '' || mb_strlen($displayName) > 160
                    || mb_strlen($initials) > 12 || isset($authorIds[$sourceKey])) {
                    throw new RuntimeException('The Notice Board follow-up contains an invalid author.');
                }
                $upsertAuthor->execute([
                    $sourceKey,
                    $displayName,
                    $initials,
                    $this->resolveImportedAccount($author, $accountIndex),
                ]);
                $findAuthor->execute([$sourceKey]);
                $storedAuthor = $findAuthor->fetch();
                if (!$storedAuthor) {
                    throw new RuntimeException('The Notice Board follow-up author could not be prepared.');
                }
                $authorIds[$sourceKey] = (int) $storedAuthor['id'];
                $authorAccounts[$sourceKey] = $storedAuthor['linked_user_id'] === null
                    ? null : (int) $storedAuthor['linked_user_id'];
            }

            $insertNotice = $this->db->prepare(
                'INSERT IGNORE INTO hub_notice_posts
                    (title, body, body_html, category, priority, pinned, status, expires_at,
                     author_user_id, legacy_author_id, legacy_source_key, updated_by_user_id,
                     created_at, updated_at)
                 VALUES (?, ?, NULL, ?, ?, ?, \'published\', NULL, ?, ?, ?, NULL, ?, ?)'
            );
            $findNotice = $this->db->prepare(
                'SELECT id, title, body, author_user_id, legacy_author_id, updated_by_user_id
                 FROM hub_notice_posts WHERE legacy_source_key = ? LIMIT 1 FOR UPDATE'
            );
            $insertRequired = $this->db->prepare(
                'INSERT IGNORE INTO hub_notice_required_readers (notice_id, user_id, required_at)
                 VALUES (?, ?, ?)'
            );
            $insertRead = $this->db->prepare(
                'INSERT IGNORE INTO hub_notice_reads (notice_id, user_id, read_at)
                 VALUES (?, ?, ?)'
            );
            $newIds = [];
            foreach ($newNotices as $notice) {
                if (!is_array($notice)) {
                    throw new RuntimeException('The Notice Board follow-up contains an invalid notice.');
                }
                $sourceKey = trim((string) ($notice['legacy_source_key'] ?? ''));
                $authorKey = trim((string) ($notice['author_source_key'] ?? ''));
                $title = trim((string) ($notice['title'] ?? ''));
                $body = trim((string) ($notice['body'] ?? ''));
                $category = trim((string) ($notice['category'] ?? 'General'));
                $priority = strtolower(trim((string) ($notice['priority'] ?? 'normal')));
                $createdAt = trim((string) ($notice['created_at'] ?? ''));
                if (!str_starts_with($sourceKey, 'notice-board-2026:followup:20260927:sep2026:')
                    || isset($newIds[$sourceKey]) || !isset($authorIds[$authorKey])
                    || mb_strlen($title) > 180 || $body === '' || mb_strlen($body) > 5000
                    || !in_array($category, self::CATEGORIES, true)
                    || !in_array($priority, self::PRIORITIES, true)
                    || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $createdAt)) {
                    throw new RuntimeException('The Notice Board follow-up contains an invalid notice.');
                }
                $insertNotice->execute([
                    $title, $body, $category, $priority, !empty($notice['pinned']) ? 1 : 0,
                    $authorAccounts[$authorKey], $authorIds[$authorKey], $sourceKey,
                    $createdAt, $createdAt,
                ]);
                $findNotice->execute([$sourceKey]);
                $stored = $findNotice->fetch();
                if (!$stored) {
                    throw new RuntimeException('The Notice Board follow-up notice could not be prepared.');
                }
                $noticeId = (int) $stored['id'];
                $newIds[$sourceKey] = $noticeId;

                $readCodes = array_fill_keys(
                    is_array($notice['read_person_codes'] ?? null) ? $notice['read_person_codes'] : [],
                    true
                );
                $requiredCodes = is_array($notice['required_person_codes'] ?? null)
                    ? $notice['required_person_codes'] : [];
                foreach (array_unique($requiredCodes) as $rawCode) {
                    $code = strtoupper(trim((string) $rawCode));
                    $userId = $personAccounts[$code] ?? null;
                    if ($userId === null) {
                        continue;
                    }
                    $insertRequired->execute([$noticeId, $userId, $createdAt]);
                    if (isset($readCodes[$code])) {
                        $insertRead->execute([$noticeId, $userId, $createdAt]);
                    }
                }
            }

            $correctNotice = $this->db->prepare(
                'UPDATE hub_notice_posts
                 SET title = ?, body = ?, body_html = NULL,
                     author_user_id = ?, legacy_author_id = ?, updated_at = updated_at
                 WHERE id = ?'
            );
            $correctionsApplied = 0;
            $correctionsSkipped = 0;
            foreach ($corrections as $correction) {
                if (!is_array($correction)) {
                    throw new RuntimeException('The Notice Board follow-up contains an invalid correction.');
                }
                $sourceKey = trim((string) ($correction['legacy_source_key'] ?? ''));
                $authorKey = trim((string) ($correction['author_source_key'] ?? ''));
                if (!str_starts_with($sourceKey, 'notice-board-2026:')
                    || str_contains($sourceKey, ':followup:') || !isset($authorIds[$authorKey])) {
                    throw new RuntimeException('The Notice Board follow-up contains an invalid correction.');
                }
                $findNotice->execute([$sourceKey]);
                $stored = $findNotice->fetch();
                if (!$stored) {
                    throw new RuntimeException('An earlier imported notice is missing.');
                }
                $originalBody = (string) ($correction['original_body'] ?? '');
                $replacementBody = (string) ($correction['body'] ?? '');
                if ($originalBody === '' || $replacementBody === '') {
                    throw new RuntimeException('The Notice Board follow-up correction is empty.');
                }
                if ((string) $stored['body'] !== $originalBody) {
                    $correctionsSkipped++;
                    continue;
                }
                $title = (string) $stored['title'] === (string) ($correction['original_title'] ?? '')
                    ? (string) ($correction['title'] ?? '')
                    : (string) $stored['title'];
                $canCorrectAuthor = $stored['updated_by_user_id'] === null;
                $correctNotice->execute([
                    $title,
                    $replacementBody,
                    $canCorrectAuthor ? $authorAccounts[$authorKey] : $stored['author_user_id'],
                    $canCorrectAuthor ? $authorIds[$authorKey] : $stored['legacy_author_id'],
                    (int) $stored['id'],
                ]);
                $correctionsApplied++;
            }

            $manualReply = $this->db->prepare(
                'SELECT id FROM hub_notice_replies
                 WHERE notice_id = ? AND legacy_source_key IS NULL AND body = ?
                   AND author_user_id <=> ? LIMIT 1'
            );
            $insertReply = $this->db->prepare(
                'INSERT IGNORE INTO hub_notice_replies
                    (notice_id, author_user_id, legacy_author_id, legacy_source_key,
                     body, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $seenReplyKeys = [];
            $repliesInserted = 0;
            $repliesAlreadyPresent = 0;
            foreach ($replies as $reply) {
                if (!is_array($reply)) {
                    throw new RuntimeException('The Notice Board follow-up contains an invalid reply.');
                }
                $sourceKey = trim((string) ($reply['legacy_source_key'] ?? ''));
                $noticeKey = trim((string) ($reply['notice_legacy_source_key'] ?? ''));
                $authorKey = trim((string) ($reply['author_source_key'] ?? ''));
                $body = trim((string) ($reply['body'] ?? ''));
                $createdAt = trim((string) ($reply['created_at'] ?? ''));
                if (!str_starts_with($sourceKey, 'notice-board-2026:followup:20260927:reply:')
                    || isset($seenReplyKeys[$sourceKey]) || !isset($authorIds[$authorKey])
                    || $body === '' || mb_strlen($body) > 5000
                    || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $createdAt)) {
                    throw new RuntimeException('The Notice Board follow-up contains an invalid reply.');
                }
                $seenReplyKeys[$sourceKey] = true;
                if (isset($newIds[$noticeKey])) {
                    $noticeId = $newIds[$noticeKey];
                } else {
                    $findNotice->execute([$noticeKey]);
                    $stored = $findNotice->fetch();
                    if (!$stored) {
                        throw new RuntimeException('The Notice Board follow-up reply has no notice.');
                    }
                    $noticeId = (int) $stored['id'];
                }
                $manualReply->execute([$noticeId, $body, $authorAccounts[$authorKey]]);
                if ($manualReply->fetchColumn() !== false) {
                    $repliesAlreadyPresent++;
                    continue;
                }
                $insertReply->execute([
                    $noticeId, $authorAccounts[$authorKey], $authorIds[$authorKey],
                    $sourceKey, $body, $createdAt, $createdAt,
                ]);
                $repliesInserted += $insertReply->rowCount();
            }

            $countStatement = $this->db->prepare(
                "SELECT COUNT(*) FROM hub_notice_posts
                 WHERE legacy_source_key LIKE 'notice-board-2026:followup:20260927:sep2026:%'"
            );
            $countStatement->execute();
            if ((int) $countStatement->fetchColumn() !== count($newNotices)) {
                throw new RuntimeException('The Notice Board follow-up notice count did not match.');
            }
            $markerValue = sprintf(
                'complete:%d:%d:%d:%d:%d',
                count($newNotices), $repliesInserted, $correctionsApplied,
                $correctionsSkipped, $repliesAlreadyPresent
            );
            $this->db->prepare(
                'UPDATE hub_portal_settings SET setting_value = ? WHERE setting_key = ?'
            )->execute([$markerValue, self::LEGACY_FOLLOWUP_KEY]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    private function importAccountIndex(): array
    {
        $index = ['initials' => [], 'names' => []];
        $accounts = $this->db->query(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials FROM users"
        )->fetchAll();
        foreach ($accounts as $account) {
            $id = (int) $account['id'];
            $this->addUniqueImportMatch($index['initials'], (string) $account['initials'], $id);
            foreach ([(string) $account['username'], (string) $account['display_name']] as $identity) {
                $this->addUniqueImportMatch($index['names'], $identity, $id);
                $firstName = preg_split('/\s+/u', trim($identity))[0] ?? '';
                $this->addUniqueImportMatch($index['names'], $firstName, $id);
            }
        }
        return $index;
    }

    private function addUniqueImportMatch(array &$map, string $rawValue, int $userId): void
    {
        $key = $this->normaliseImportIdentity($rawValue);
        if ($key === '') {
            return;
        }
        $map[$key] = !array_key_exists($key, $map) || $map[$key] === $userId
            ? $userId
            : null;
    }

    private function resolveImportedAccount(array $person, array $index): ?int
    {
        $initials = $this->normaliseImportIdentity((string) ($person['initials'] ?? ''));
        if ($initials !== '' && $initials !== '?' && isset($index['initials'][$initials])) {
            return (int) $index['initials'][$initials];
        }
        $identities = [(string) ($person['display_name'] ?? '')];
        if (is_array($person['aliases'] ?? null)) {
            $identities = [...$identities, ...$person['aliases']];
        }
        foreach ($identities as $identity) {
            $key = $this->normaliseImportIdentity((string) $identity);
            if ($key !== '' && !str_starts_with($key, 'unidentified') && isset($index['names'][$key])) {
                return (int) $index['names'][$key];
            }
        }
        return null;
    }

    private function normaliseImportIdentity(string $value): string
    {
        return mb_strtolower((string) preg_replace('/[^\pL\pN]+/u', '', trim($value)));
    }

    private function notice(int $noticeId, int $userId): array
    {
        $statement = $this->db->prepare(
            "SELECT n.id, n.title, n.body, n.body_html, n.category, n.priority, n.pinned,
                    n.kind, n.sticky_background, n.sticky_text_color, n.status,
                    n.author_user_id, n.legacy_author_id, n.legacy_source_key, n.updated_by_user_id,
                    legacy.source_key AS legacy_author_source_key,
                    (n.author_user_id IS NULL AND legacy.id IS NOT NULL) AS author_is_placeholder,
                    DATE_FORMAT(n.expires_at, '%Y-%m-%d') AS expires_on,
                    DATE_FORMAT(n.expires_at, '%Y-%m-%dT%H:%i:%sZ') AS expires_at,
                    DATE_FORMAT(n.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(n.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, NULLIF(legacy.display_name, ''), 'Former user') AS author_name,
                    COALESCE(NULLIF(u.initials, ''), legacy.initials, '') AS author_initials,
                    COALESCE(NULLIF(u.avatar_colour, ''), IF(n.author_user_id IS NULL AND legacy.id IS NOT NULL, '#8A96A3', '')) AS author_avatar_colour,
                    (required_reader.notice_id IS NOT NULL) AS is_required,
                    (r.notice_id IS NOT NULL) AS is_read,
                    (f.notice_id IS NOT NULL) AS is_favourite,
                    (SELECT COUNT(*)
                     FROM hub_notice_required_readers target
                     JOIN users reader ON reader.id = target.user_id AND reader.active = 1 AND " . ObserverAccess::writableAccountSql('reader', 'notices') . "
                     JOIN hub_notice_reads receipt
                       ON receipt.notice_id = target.notice_id AND receipt.user_id = target.user_id
                     WHERE target.notice_id = n.id) AS read_count,
                    (SELECT COUNT(*)
                     FROM hub_notice_required_readers target
                     JOIN users reader ON reader.id = target.user_id AND reader.active = 1 AND " . ObserverAccess::writableAccountSql('reader', 'notices') . "
                     WHERE target.notice_id = n.id) AS audience_count,
                    (SELECT COUNT(*)
                     FROM hub_notice_replies reply
                     WHERE reply.notice_id = n.id) AS reply_count,
                    (n.expires_at IS NOT NULL AND n.expires_at < UTC_TIMESTAMP()) AS expired
             FROM hub_notice_posts n
             LEFT JOIN users u ON u.id = n.author_user_id
             LEFT JOIN hub_notice_import_authors legacy ON legacy.id = n.legacy_author_id
             LEFT JOIN hub_notice_required_readers required_reader
               ON required_reader.notice_id = n.id AND required_reader.user_id = ?
               AND EXISTS (SELECT 1 FROM users viewer WHERE viewer.id = required_reader.user_id
                           AND viewer.active = 1 AND " . ObserverAccess::writableAccountSql('viewer', 'notices') . ")
             LEFT JOIN hub_notice_reads r ON r.notice_id = n.id AND r.user_id = ?
             LEFT JOIN hub_notice_favourites f ON f.notice_id = n.id AND f.user_id = ?
             WHERE n.id = ? LIMIT 1"
        );
        $statement->execute([$userId, $userId, $userId, $noticeId]);
        $notice = $statement->fetch();
        if (!$notice) {
            throw new InvalidArgumentException('That notice could not be found.');
        }
        $notice = $this->normaliseNotice($notice, $userId);
        $notice['required_user_ids'] = $this->requiredReaderIds($noticeId);
        $notice['attachments'] = $this->attachments->forNotice($noticeId);
        return $notice;
    }

    public function attachmentForViewer(int $attachmentId): array
    {
        return $this->attachments->fileForViewer($attachmentId);
    }

    public function purgeExpiredAttachments(): int
    {
        return $this->attachments->purgeExpired();
    }

    public function attachmentStorageSummary(): array
    {
        return $this->attachments->storageSummary();
    }

    public function purgeAllAttachments(array $actor): array
    {
        return $this->attachments->purgeAll($actor);
    }

    public function monthContext(?string $rawMonth): array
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
        $displayAnchor = $month->format('Y-m') === $current->format('Y-m')
            ? new DateTimeImmutable('now', $this->timezone)
            : $next;
        $utc = new DateTimeZone('UTC');
        return [
            'month' => $month->format('Y-m'),
            'label' => $month->format('F Y'),
            'start_utc' => $month->setTimezone($utc)->format('Y-m-d H:i:s'),
            'end_utc' => $next->setTimezone($utc)->format('Y-m-d H:i:s'),
            'previous_month' => $month->modify('-1 month')->format('Y-m'),
            'next_month' => $month < $current ? $next->format('Y-m') : null,
            'current_month' => $current->format('Y-m'),
            'display_anchor' => $displayAnchor->setTimezone($utc),
        ];
    }

    private function displayPeriod(int $userId, string $defaultPeriod = self::DEFAULT_DISPLAY_PERIOD): string
    {
        $statement = $this->db->prepare(
            'SELECT preference_value
             FROM hub_user_preferences
             WHERE user_id = ? AND preference_key = ?
             LIMIT 1'
        );
        $statement->execute([$userId, self::DISPLAY_PERIOD_PREFERENCE]);
        $period = strtolower(trim((string) ($statement->fetchColumn() ?: '')));
        $fallback = in_array($defaultPeriod, self::DISPLAY_PERIODS, true)
            ? $defaultPeriod
            : self::DEFAULT_DISPLAY_PERIOD;
        return in_array($period, self::DISPLAY_PERIODS, true)
            ? $period
            : $fallback;
    }

    public function displayPeriodsForNotice(array $notice, array $monthContext): array
    {
        $created = new DateTimeImmutable((string) $notice['created_at']);
        $anchor = $monthContext['display_anchor'];
        $age = $anchor->getTimestamp() - $created->getTimestamp();
        $periods = ['all'];
        if ($age < 0) {
            return $periods;
        }
        if ($age <= 7 * 86400) {
            $periods[] = 'week';
        }
        if ($age <= 72 * 3600) {
            $periods[] = '72';
        }
        if ($age <= 48 * 3600) {
            $periods[] = '48';
        }
        if ($age <= 24 * 3600) {
            $periods[] = '24';
        }
        return $periods;
    }

    private function rawNotice(int $noticeId): array
    {
        $statement = $this->db->prepare('SELECT * FROM hub_notice_posts WHERE id = ? LIMIT 1');
        $statement->execute([$noticeId]);
        $notice = $statement->fetch();
        if (!$notice || (string) $notice['status'] !== 'published') {
            throw new InvalidArgumentException('That notice is no longer available.');
        }
        return $notice;
    }

    private function assertCanChange(array $notice, array $actor): void
    {
        if (!ObserverAccess::canWriteModule($actor, 'notices')) throw new InvalidArgumentException('Your Notice Board access is view-only.');
        if ((int) ($notice['author_user_id'] ?? 0) !== (int) ($actor['id'] ?? 0)
            && empty($actor['can_manage_notices'])) {
            throw new InvalidArgumentException('You can only change notices that you posted.');
        }
    }

    private function normalisePayload(array $payload, ?array $existing, bool $canManage): array
    {
        $title = trim((string) ($payload['title'] ?? ''));
        [$body, $bodyHtml] = $this->formatBody(
            (string) ($payload['body'] ?? ''),
            (string) ($payload['body_html'] ?? '')
        );
        $kind = strtolower(trim((string) ($payload['kind'] ?? ($existing['kind'] ?? 'standard'))));
        if (!in_array($kind, ['standard', 'sticky'], true)) {
            throw new InvalidArgumentException('Choose a valid notice type.');
        }
        if ($existing !== null && $kind !== (string) ($existing['kind'] ?? 'standard')) {
            throw new InvalidArgumentException('An existing notice cannot change type. Create a new notice instead.');
        }
        if ($kind === 'sticky') {
            $background = strtoupper(trim((string) ($payload['sticky_background'] ?? ($existing['sticky_background'] ?? '#FFF4A3'))));
            $textColor = strtoupper(trim((string) ($payload['sticky_text_color'] ?? ($existing['sticky_text_color'] ?? '#172B3D'))));
            if (!preg_match('/^#[0-9A-F]{6}$/', $background) || !preg_match('/^#[0-9A-F]{6}$/', $textColor)) {
                throw new InvalidArgumentException('Choose valid sticky notice colours.');
            }
            $defaultCategory = $this->taxonomy()['categories'][0]['name'];
            return [
                'title' => '', 'body' => $body, 'body_html' => $bodyHtml,
                'category' => $defaultCategory, 'priority' => 'normal', 'pinned' => false,
                'kind' => 'sticky', 'sticky_background' => $background, 'sticky_text_color' => $textColor,
                'expires_at' => null, 'required_user_ids' => [],
            ];
        }
        if (mb_strlen($title) > 180) {
            throw new InvalidArgumentException('The optional notice title can contain up to 180 characters.');
        }
        $categories = array_column($this->taxonomy()['categories'], 'name');
        $category = trim((string) ($payload['category'] ?? $categories[0]));
        if (!in_array($category, $categories, true)) {
            throw new InvalidArgumentException('Choose a valid notice category.');
        }
        $priority = strtolower(trim((string) ($payload['priority'] ?? 'normal')));
        if (!in_array($priority, self::PRIORITIES, true)) {
            throw new InvalidArgumentException('Choose a valid notice priority.');
        }

        $expiryInstant = $this->expiryInstantForInput(
            (string) ($payload['expires_on'] ?? ''),
            (string) ($payload['expires_time'] ?? '')
        );

        $pinned = $existing ? (bool) $existing['pinned'] : false;
        if ($canManage) {
            $pinned = filter_var($payload['pinned'] ?? false, FILTER_VALIDATE_BOOL);
        }
        $requiredUserIds = $this->normaliseRequiredUserIds(
            $payload['required_user_ids'] ?? null,
            is_array($existing['required_user_ids'] ?? null) ? $existing['required_user_ids'] : null
        );
        return [
            'title' => $title,
            'body' => $body,
            'body_html' => $bodyHtml,
            'category' => $category,
            'priority' => $priority,
            'pinned' => $pinned,
            'kind' => 'standard',
            'sticky_background' => '#FFF4A3',
            'sticky_text_color' => '#172B3D',
            'expires_at' => $expiryInstant?->format('Y-m-d H:i:s'),
            'required_user_ids' => $requiredUserIds,
        ];
    }

    /** Date-only expiries retain their original 23:59:59 UTC instant; selected times are UK local time. */
    public function expiryInstantForInput(string $rawDate, string $rawTime = '', bool $requireFuture = true): ?DateTimeImmutable
    {
        $date = trim($rawDate);
        $time = trim($rawTime);
        if ($date === '') {
            if ($time !== '') {
                throw new InvalidArgumentException('Choose an expiry date before setting a time.');
            }
            return null;
        }
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidArgumentException('Choose a valid expiry date.');
        }
        if ($time === '') {
            if ($requireFuture && $parsedDate < new DateTimeImmutable('today', $this->timezone)) {
                throw new InvalidArgumentException('The expiry date cannot be in the past.');
            }
            return new DateTimeImmutable($date . ' 23:59:59', new DateTimeZone('UTC'));
        }
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new InvalidArgumentException('Choose a valid expiry time.');
        }
        $instant = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time, $this->timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$instant || $instant->format('Y-m-d H:i') !== $date . ' ' . $time
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidArgumentException('Choose a valid UK-local expiry date and time.');
        }
        $instant = $instant->setTimezone(new DateTimeZone('UTC'));
        if ($requireFuture && $instant <= new DateTimeImmutable('now', new DateTimeZone('UTC'))) {
            throw new InvalidArgumentException('The expiry time must be in the future.');
        }
        return $instant;
    }

    private function normaliseNotice(array $notice, int $viewerId = 0): array
    {
        $notice['id'] = (int) $notice['id'];
        $notice['author_user_id'] = $notice['author_user_id'] === null ? null : (int) $notice['author_user_id'];
        $notice['legacy_author_id'] = ($notice['legacy_author_id'] ?? null) === null
            ? null
            : (int) $notice['legacy_author_id'];
        $notice['author_is_placeholder'] = (bool) ($notice['author_is_placeholder'] ?? false);
        $notice['updated_by_user_id'] = $notice['updated_by_user_id'] === null ? null : (int) $notice['updated_by_user_id'];
        $notice['pinned'] = (bool) $notice['pinned'];
        $notice['kind'] = (string) ($notice['kind'] ?? 'standard') === 'sticky' ? 'sticky' : 'standard';
        $notice['sticky_background'] = (string) ($notice['sticky_background'] ?? '#FFF4A3');
        $notice['sticky_text_color'] = (string) ($notice['sticky_text_color'] ?? '#172B3D');
        $notice['is_required'] = $notice['kind'] === 'standard' && (bool) ($notice['is_required'] ?? false);
        $notice['is_read'] = $notice['kind'] === 'standard' && (bool) ($notice['is_read'] ?? false);
        $notice['is_favourite'] = $notice['kind'] === 'standard' && (bool) ($notice['is_favourite'] ?? false);
        $notice['read_count'] = (int) ($notice['read_count'] ?? 0);
        $notice['audience_count'] = (int) ($notice['audience_count'] ?? 0);
        $notice['reply_count'] = (int) ($notice['reply_count'] ?? 0);
        $notice['unread_reply_count'] = (int) ($notice['unread_reply_count'] ?? 0);
        $notice['expired'] = (bool) ($notice['expired'] ?? false);
        $notice['can_reply'] = self::canReplyToNotice($notice, $viewerId, $notice['is_required'], $notice['expired']);
        $notice['expires_time'] = '';
        if (!empty($notice['expires_at'])) {
            $expiry = new DateTimeImmutable((string) $notice['expires_at'], new DateTimeZone('UTC'));
            if ($expiry->format('H:i:s') !== '23:59:59') {
                $localExpiry = $expiry->setTimezone($this->timezone);
                $notice['expires_on'] = $localExpiry->format('Y-m-d');
                $notice['expires_time'] = $localExpiry->format('H:i');
            }
        }
        $notice['body_html'] = trim((string) ($notice['body_html'] ?? ''));
        if ($notice['body_html'] === '') {
            $notice['body_html'] = $this->plainBodyHtml((string) ($notice['body'] ?? ''));
        }
        $notice['month'] = (new DateTimeImmutable((string) $notice['created_at']))
            ->setTimezone($this->timezone)
            ->format('Y-m');
        return $notice;
    }

    /** Shared, side-effect-free formatting rules for live and playground notices. */
    public function formatBody(string $rawText, string $rawHtml): array
    {
        $fallbackText = trim((string) preg_replace("/\r\n?/", "\n", $rawText));
        if (mb_strlen($rawHtml) > 60000) {
            throw new InvalidArgumentException('The formatted notice is too large.');
        }

        if (trim($rawHtml) === '' || !class_exists(\DOMDocument::class)) {
            if ($fallbackText === '' || mb_strlen($fallbackText) > 5000) {
                throw new InvalidArgumentException('Write a notice of up to 5,000 characters.');
            }
            return [$fallbackText, $this->plainBodyHtml($fallbackText)];
        }

        $bodyHtml = $this->sanitiseFormattedHtml($rawHtml);
        $body = $this->formattedHtmlToText($bodyHtml);
        if ($body === '' && $fallbackText !== '') {
            $body = $fallbackText;
            $bodyHtml = $this->plainBodyHtml($body);
        }
        if ($body === '' || mb_strlen($body) > 5000) {
            throw new InvalidArgumentException('Write a notice of up to 5,000 characters.');
        }
        return [$body, $bodyHtml];
    }

    private function sanitiseFormattedHtml(string $rawHtml): string
    {
        return FormattedText::html($rawHtml);
    }

    private function formattedHtmlToText(string $html): string
    {
        return FormattedText::text($html);
    }

    private function plainBodyHtml(string $body): string
    {
        return FormattedText::plainHtml($body);
    }

    /** Shared reply permissions for the live board and playground, independent of read receipts. */
    public static function canReplyToNotice(array $notice, int $viewerId, bool $isRequired, bool $expired): bool
    {
        return $viewerId > 0
            && (string) ($notice['kind'] ?? 'standard') === 'standard'
            && !$expired
            && ($isRequired || (int) ($notice['author_user_id'] ?? 0) === $viewerId);
    }

    private function replyContext(int $noticeId, int $viewerId): array
    {
        $notice = $this->rawNotice($noticeId);
        if ((string) ($notice['kind'] ?? 'standard') === 'sticky') {
            throw new InvalidArgumentException('Sticky notices do not have replies.');
        }
        $required = $this->db->prepare(
            'SELECT 1 FROM hub_notice_required_readers WHERE notice_id = ? AND user_id = ? LIMIT 1'
        );
        $required->execute([$noticeId, $viewerId]);
        $isRequired = (string) ($notice['kind'] ?? 'standard') !== 'sticky'
            && $required->fetchColumn() !== false;
        $expired = $notice['expires_at'] !== null
            && (string) $notice['expires_at'] !== ''
            && new DateTimeImmutable((string) $notice['expires_at'], new DateTimeZone('UTC'))
                < new DateTimeImmutable('now', new DateTimeZone('UTC'));
        return [
            'notice' => $notice,
            'is_required' => $isRequired,
            'expired' => $expired,
            'can_reply' => self::canReplyToNotice($notice, $viewerId, $isRequired, $expired),
        ];
    }

    private function normaliseReply(array $reply, int $viewerId): array
    {
        $reply['id'] = (int) $reply['id'];
        $reply['notice_id'] = (int) $reply['notice_id'];
        $reply['author_user_id'] = $reply['author_user_id'] === null
            ? null
            : (int) $reply['author_user_id'];
        $reply['is_viewer'] = $reply['author_user_id'] === $viewerId;
        $reply['can_edit'] = self::canEditReply($reply, $viewerId);
        $reply['like_count'] = (int) $reply['like_count'];
        $reply['liked_by_me'] = (bool) $reply['liked_by_me'];
        return $reply;
    }

    private function activePeople(): array
    {
        $people = $this->db->query(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position
             FROM users u
             WHERE active = 1 AND " . ObserverAccess::writableAccountSql('u', 'notices') . "
             ORDER BY FIELD(position, 'Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'),
                      COALESCE(NULLIF(display_name, ''), username), id"
        )->fetchAll();
        foreach ($people as &$person) {
            $person['id'] = (int) $person['id'];
            $person['display_name'] = trim((string) ($person['display_name'] ?? ''))
                ?: (string) $person['username'];
        }
        unset($person);
        return $people;
    }

    private function normaliseRequiredUserIds(mixed $rawIds, ?array $fallback = null): array
    {
        $people = $this->activePeople();
        $activeIds = array_map(static fn (array $person): int => (int) $person['id'], $people);
        $source = is_array($rawIds) ? $rawIds : ($fallback ?? $activeIds);
        $requested = array_fill_keys(array_map('intval', $source), true);
        $required = array_values(array_filter(
            $activeIds,
            static fn (int $userId): bool => isset($requested[$userId])
        ));
        return $required;
    }

    private function requiredReaderIds(int $noticeId): array
    {
        $statement = $this->db->prepare(
            "SELECT target.user_id
             FROM hub_notice_required_readers target
             JOIN users u ON u.id = target.user_id AND u.active = 1 AND " . ObserverAccess::writableAccountSql('u', 'notices') . "
             WHERE target.notice_id = ?
             ORDER BY target.required_at, target.user_id"
        );
        $statement->execute([$noticeId]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function requiredReaderMap(array $noticeIds): array
    {
        $noticeIds = array_values(array_unique(array_filter(array_map('intval', $noticeIds))));
        if ($noticeIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($noticeIds), '?'));
        $statement = $this->db->prepare(
            "SELECT target.notice_id, target.user_id
             FROM hub_notice_required_readers target
             JOIN users u ON u.id = target.user_id AND u.active = 1 AND " . ObserverAccess::writableAccountSql('u', 'notices') . "
             WHERE target.notice_id IN ($placeholders)
             ORDER BY target.notice_id, target.required_at, target.user_id"
        );
        $statement->execute($noticeIds);
        $map = [];
        foreach ($statement->fetchAll() as $row) {
            $map[(int) $row['notice_id']][] = (int) $row['user_id'];
        }
        return $map;
    }

    private function syncRequiredReaders(int $noticeId, array $userIds): void
    {
        if ($userIds === []) {
            $this->db->prepare(
                'DELETE FROM hub_notice_reads WHERE notice_id = ?'
            )->execute([$noticeId]);
            $this->db->prepare(
                'DELETE FROM hub_notice_required_readers WHERE notice_id = ?'
            )->execute([$noticeId]);
            return;
        }
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $this->db->prepare(
            "DELETE FROM hub_notice_reads
             WHERE notice_id = ? AND user_id NOT IN ($placeholders)"
        )->execute([$noticeId, ...$userIds]);
        $this->db->prepare(
            "DELETE FROM hub_notice_required_readers
             WHERE notice_id = ? AND user_id NOT IN ($placeholders)"
        )->execute([$noticeId, ...$userIds]);
        $insert = $this->db->prepare(
            'INSERT IGNORE INTO hub_notice_required_readers (notice_id, user_id) VALUES (?, ?)'
        );
        foreach ($userIds as $userId) {
            $insert->execute([$noticeId, (int) $userId]);
        }
    }

    private function notifyRequiredReaders(
        int $noticeId,
        array $userIds,
        int $actorId,
        string $author,
        string $title,
        string $priority,
        string $month,
        bool $addedLater
    ): void {
        $notificationReference = trim($title) !== '' ? trim($title) : 'New notice';
        foreach ($userIds as $targetId) {
            $targetId = (int) $targetId;
            if ($targetId === $actorId) {
                continue;
            }
            $this->notifications->create(
                $targetId,
                'notice_posted',
                $priority === 'urgent'
                    ? 'Urgent notice requires your acknowledgement'
                    : ($addedLater ? 'A notice now requires your acknowledgement' : 'Notice requires your acknowledgement'),
                $author . ': ' . $notificationReference,
                '/tools/notice-board?month=' . rawurlencode($month) . '#notice-' . $noticeId,
                $actorId
            );
        }
    }
}
