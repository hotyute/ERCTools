<?php

declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** An isolated, per-sign-in Notice Board. Nothing here writes to the live notice tables. */
final class NoticeBoardPlayground
{
    private const SESSION_KEY = 'notice_board_playground_v1';
    private readonly DateTimeZone $timezone;

    public function __construct(
        private readonly NoticeBoardRepository $formatter,
        private readonly array $actor,
        string $timezone = 'Europe/London'
    ) {
        $this->timezone = new DateTimeZone($timezone);
    }

    public function overview(?string $rawMonth = null, string $defaultPeriod = 'week', bool $priorityAffectsOrder = true): array
    {
        $state = $this->state();
        $monthContext = $this->formatter->monthContext($rawMonth);
        $monthKey = $monthContext['month'];
        $displayPeriod = (string) ($state['display_period'] ?? $defaultPeriod);
        if (!in_array($displayPeriod, NoticeBoardRepository::DISPLAY_PERIODS, true)) {
            $displayPeriod = 'week';
        }
        $notices = [];
        $stickies = [];
        foreach ($state['notices'] as $record) {
            if (($record['status'] ?? '') !== 'published') {
                continue;
            }
            $notice = $this->present($record);
            if ($notice['kind'] === 'sticky') {
                $stickies[] = $notice;
                continue;
            }
            if ($notice['month'] !== $monthKey) {
                continue;
            }
            $notice['display_periods'] = $this->formatter->displayPeriodsForNotice($notice, $monthContext);
            $notices[] = $notice;
        }
        usort($notices, static function (array $left, array $right) use ($priorityAffectsOrder): int {
            $pinned = (int) $right['pinned'] <=> (int) $left['pinned'];
            if ($pinned !== 0) return $pinned;
            if ($priorityAffectsOrder) {
                $rank = ['normal' => 0, 'important' => 1, 'urgent' => 2];
                $priority = ($rank[$right['priority']] ?? 0) <=> ($rank[$left['priority']] ?? 0);
                if ($priority !== 0) return $priority;
            }
            return strcmp($right['created_at'], $left['created_at']) ?: ($right['id'] <=> $left['id']);
        });
        usort($stickies, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        $stats = ['active' => 0, 'pinned' => 0, 'unread' => 0, 'yours' => 0];
        foreach ($notices as $notice) {
            if (!in_array($displayPeriod, $notice['display_periods'], true)) continue;
            $stats['active']++;
            $stats['pinned'] += $notice['pinned'] ? 1 : 0;
            $stats['unread'] += $notice['is_required'] && !$notice['is_read'] ? 1 : 0;
            $stats['yours'] += $notice['author_user_id'] === (int) $this->actor['id'] ? 1 : 0;
        }
        $taxonomy = $this->formatter->taxonomy();
        return [
            'notices' => $notices,
            'sticky_notices' => $stickies,
            'stats' => $stats,
            'categories' => array_column($taxonomy['categories'], 'name'),
            'priorities' => array_column($taxonomy['priorities'], 'code'),
            'taxonomy' => $taxonomy,
            'people' => $this->people(),
            'month' => $monthKey,
            'month_label' => $monthContext['label'],
            'display_period' => $displayPeriod,
            'previous_month' => $monthContext['previous_month'],
            'next_month' => $monthContext['next_month'],
            'current_month' => $monthContext['current_month'],
        ];
    }

    public function saveDisplayPeriod(string $period): string
    {
        if (!in_array($period, NoticeBoardRepository::DISPLAY_PERIODS, true)) {
            throw new InvalidArgumentException('Choose a valid Notice Board time period.');
        }
        $state = $this->state();
        $state['display_period'] = $period;
        $this->save($state);
        return $period;
    }

    public function saveNotice(?int $id, array $payload): array
    {
        $state = $this->state();
        $existing = $id === null ? null : $this->record($state, $id);
        if ($existing === null && count($state['notices']) >= 100) {
            throw new InvalidArgumentException('This playground holds up to 100 notices. Reset it to start again.');
        }
        $kind = (string) ($payload['kind'] ?? ($existing['kind'] ?? 'standard'));
        if (!in_array($kind, ['standard', 'sticky'], true) || ($existing && $kind !== $existing['kind'])) {
            throw new InvalidArgumentException('Choose a valid notice type. An existing notice cannot change type.');
        }
        [$body, $bodyHtml] = $this->formatter->formatBody(
            (string) ($payload['body'] ?? ($existing['body'] ?? '')),
            (string) ($payload['body_html'] ?? ($existing['body_html'] ?? ''))
        );
        $title = trim((string) ($payload['title'] ?? ($existing['title'] ?? '')));
        if (mb_strlen($title) > 180) throw new InvalidArgumentException('The optional title can contain up to 180 characters.');
        $availableCategories = array_column($this->formatter->taxonomy()['categories'], 'name');
        $category = (string) ($payload['category'] ?? ($existing['category'] ?? $availableCategories[0]));
        $priority = (string) ($payload['priority'] ?? ($existing['priority'] ?? 'normal'));
        if (!in_array($category, $availableCategories, true)
            || !in_array($priority, NoticeBoardRepository::PRIORITIES, true)) {
            throw new InvalidArgumentException('Choose a valid category and priority.');
        }
        $background = strtoupper((string) ($payload['sticky_background'] ?? ($existing['sticky_background'] ?? '#FFF4A3')));
        $foreground = strtoupper((string) ($payload['sticky_text_color'] ?? ($existing['sticky_text_color'] ?? '#172B3D')));
        if (!preg_match('/^#[0-9A-F]{6}$/', $background) || !preg_match('/^#[0-9A-F]{6}$/', $foreground)) {
            throw new InvalidArgumentException('Choose valid sticky notice colours.');
        }
        $expiry = trim((string) ($payload['expires_on'] ?? ($existing['expires_on'] ?? '')));
        $expiryTime = trim((string) ($payload['expires_time'] ?? ($existing['expires_time'] ?? '')));
        if ($kind === 'standard') $this->formatter->expiryInstantForInput($expiry, $expiryTime);
        $peopleIds = array_column($this->people(), 'id');
        $rawRequired = $payload['required_user_ids'] ?? ($existing['required_user_ids'] ?? []);
        $required = $kind === 'sticky' ? [] : array_values(array_intersect(
            $peopleIds,
            is_array($rawRequired) ? array_map('intval', $rawRequired) : []
        ));
        $read = array_values(array_intersect($required, $existing['read_user_ids'] ?? []));
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $record = [
            'id' => $existing['id'] ?? $state['next_id']++,
            'kind' => $kind,
            'title' => $kind === 'sticky' ? '' : $title,
            'body' => $body,
            'body_html' => $bodyHtml,
            'category' => $kind === 'sticky' ? 'General' : $category,
            'priority' => $kind === 'sticky' ? 'normal' : $priority,
            'pinned' => $kind === 'standard' && filter_var($payload['pinned'] ?? ($existing['pinned'] ?? false), FILTER_VALIDATE_BOOL),
            'is_favourite' => $kind === 'standard' && (bool) ($existing['is_favourite'] ?? false),
            'sticky_background' => $background,
            'sticky_text_color' => $foreground,
            'expires_on' => $kind === 'sticky' ? null : ($expiry ?: null),
            'expires_time' => $kind === 'sticky' ? '' : $expiryTime,
            'required_user_ids' => $required,
            'read_user_ids' => $read,
            'replies' => $existing['replies'] ?? [],
            'author_user_id' => $existing['author_user_id'] ?? (int) $this->actor['id'],
            'status' => 'published',
            'created_at' => $existing['created_at'] ?? $now,
            'updated_at' => $now,
        ];
        $state['notices'][$record['id']] = $record;
        $this->save($state);
        return $this->present($record);
    }

    public function archive(int $id): void
    {
        $state = $this->state();
        $record = $this->record($state, $id);
        $record['status'] = 'archived';
        $state['notices'][$id] = $record;
        $this->save($state);
    }

    public function setFavourite(int $id, bool $favourite): bool
    {
        $state = $this->state();
        $record = $this->record($state, $id);
        if ($record['kind'] !== 'standard') {
            throw new InvalidArgumentException('Only standard notices can be favourited.');
        }
        $record['is_favourite'] = $favourite;
        $state['notices'][$id] = $record;
        $this->save($state);
        return $favourite;
    }

    public function setRead(int $id, bool $read): array
    {
        $state = $this->state();
        $record = $this->record($state, $id);
        $userId = (int) $this->actor['id'];
        if ($record['kind'] !== 'standard' || !in_array($userId, $record['required_user_ids'], true)) {
            throw new InvalidArgumentException('This notice does not require your acknowledgement.');
        }
        $record['read_user_ids'] = array_values(array_diff($record['read_user_ids'], [$userId]));
        if ($read) $record['read_user_ids'][] = $userId;
        $state['notices'][$id] = $record;
        $this->save($state);
        return [
            'notice_id' => $id,
            'is_read' => $read,
            'is_favourite' => $record['kind'] === 'standard' && (bool) ($record['is_favourite'] ?? false),
            'readership' => $read ? $this->readership($id) : null,
        ];
    }

    public function readership(int $id): array
    {
        $state = $this->state();
        $record = $this->record($state, $id);
        if ($record['kind'] !== 'standard') throw new InvalidArgumentException('Sticky notices do not use read receipts.');
        $readers = [];
        $awaiting = [];
        foreach ($this->people() as $person) {
            if (!in_array($person['id'], $record['required_user_ids'], true)) continue;
            $hasRead = in_array($person['id'], $record['read_user_ids'], true);
            $person['is_viewer'] = $person['id'] === (int) $this->actor['id'];
            $person['has_read'] = $hasRead;
            $person['read_at'] = $hasRead ? $record['updated_at'] : null;
            if ($hasRead) $readers[] = $person;
            else $awaiting[] = $person;
        }
        return [
            'notice_id' => $id,
            'title' => $record['title'],
            'read_count' => count($readers),
            'audience_count' => count($readers) + count($awaiting),
            'readers' => $readers,
            'awaiting' => $awaiting,
        ];
    }

    public function replies(int $id): array
    {
        $state = $this->state();
        $record = $this->record($state, $id);
        if ($record['kind'] !== 'standard') throw new InvalidArgumentException('Sticky notices do not have replies.');
        $expired = $this->expired($record);
        $isRequired = in_array((int) $this->actor['id'], $record['required_user_ids'], true);
        return [
            'notice_id' => $id,
            'title' => $record['title'],
            'is_required' => $isRequired,
            'expired' => $expired,
            'can_reply' => NoticeBoardRepository::canReplyToNotice($record, (int) $this->actor['id'], $isRequired, $expired),
            'reply_count' => count($record['replies']),
            'replies' => array_map(fn (array $reply): array => $reply + [
                'can_edit' => NoticeBoardRepository::canEditReply($reply, (int) $this->actor['id']),
                'liked_by_me' => false,
                'like_count' => (int) ($reply['liked_by_me'] ?? false),
            ], $record['replies']),
        ];
    }

    public function setReplyLike(int $id, int $replyId, bool $liked): array
    {
        $state = $this->state();
        $record = $this->record($state, $id);
        if ($record['kind'] !== 'standard') throw new InvalidArgumentException('Sticky notices do not have replies.');
        foreach ($record['replies'] as $index => $reply) {
            if ((int) $reply['id'] !== $replyId) continue;
            $record['replies'][$index]['liked_by_me'] = $liked;
            $state['notices'][$id] = $record;
            $this->save($state);
            return $this->replies($id);
        }
        throw new InvalidArgumentException('That reply is no longer available.');
    }

    public function addReply(int $id, string $body): array
    {
        $body = NoticeBoardRepository::normaliseReplyBody($body);
        $state = $this->state();
        $record = $this->record($state, $id);
        if (!NoticeBoardRepository::canReplyToNotice($record, (int) $this->actor['id'],
            in_array((int) $this->actor['id'], $record['required_user_ids'], true), $this->expired($record))) {
            throw new InvalidArgumentException('Only the author and required readers can reply to an active notice.');
        }
        if (count($record['replies']) >= 30 || $state['next_reply_id'] > 300) {
            throw new InvalidArgumentException('This playground has reached its reply limit. Reset it to start again.');
        }
        $record['replies'][] = [
            'id' => $state['next_reply_id']++,
            'notice_id' => $id,
            'author_user_id' => (int) $this->actor['id'],
            'author_name' => $this->actorName(),
            'author_initials' => (string) ($this->actor['initials'] ?? ''),
            'author_avatar_colour' => (string) ($this->actor['avatar_colour'] ?? ''),
            'author_position' => (string) ($this->actor['position'] ?? ''),
            'body' => $body,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'is_viewer' => true,
        ];
        $state['notices'][$id] = $record;
        $this->save($state);
        return $this->replies($id);
    }

    public function editReply(int $id, int $replyId, string $body, ?string $previousBody = null): array
    {
        $body = NoticeBoardRepository::normaliseReplyBody($body);
        $state = $this->state();
        $record = $this->record($state, $id);
        if ($record['kind'] !== 'standard') throw new InvalidArgumentException('Sticky notices do not have replies.');
        foreach ($record['replies'] as &$reply) {
            if ((int) $reply['id'] !== $replyId) continue;
            if (!NoticeBoardRepository::canEditReply($reply, (int) $this->actor['id'])) throw new InvalidArgumentException('You can only edit your own replies.');
            if ($previousBody !== null && $previousBody !== $reply['body']) throw new InvalidArgumentException('This reply has changed since you opened it. Cancel and reopen Edit to use the latest version.');
            $updated = $body !== $reply['body'];
            if ($updated) {
                $reply['body'] = $body;
                $reply['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
                $state['notices'][$id] = $record;
                $this->save($state);
            }
            return $this->replies($id) + ['updated' => $updated];
        }
        throw new InvalidArgumentException('That reply is no longer available.');
    }

    public function deleteReply(int $id, int $replyId): array
    {
        $state = $this->state();
        $record = $this->record($state, $id);
        if ($record['kind'] !== 'standard') throw new InvalidArgumentException('Sticky notices do not have replies.');
        foreach ($record['replies'] as $index => $reply) {
            if ((int) $reply['id'] !== $replyId) continue;
            if (!NoticeBoardRepository::canEditReply($reply, (int) $this->actor['id'])) throw new InvalidArgumentException('You can only delete your own replies.');
            array_splice($record['replies'], $index, 1);
            $state['notices'][$id] = $record;
            $this->save($state);
            return $this->replies($id);
        }
        throw new InvalidArgumentException('That reply is no longer available.');
    }

    public function reset(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
        $this->state();
    }

    private function state(): array
    {
        $state = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($state) || (int) ($state['owner_user_id'] ?? 0) !== (int) $this->actor['id']) {
            $state = $this->seed();
            $this->save($state);
        }
        return $state;
    }

    private function save(array $state): void
    {
        $_SESSION[self::SESSION_KEY] = $state;
    }

    private function record(array $state, int $id): array
    {
        $record = $state['notices'][$id] ?? null;
        if (!is_array($record) || ($record['status'] ?? '') !== 'published') {
            throw new InvalidArgumentException('That playground notice is no longer available.');
        }
        return $record;
    }

    private function present(array $record): array
    {
        $authorId = (int) $record['author_user_id'];
        $person = null;
        foreach ($this->people() as $candidate) {
            if ($candidate['id'] === $authorId) $person = $candidate;
        }
        $person ??= $this->people()[0];
        $required = $record['kind'] === 'standard'
            && in_array((int) $this->actor['id'], $record['required_user_ids'], true);
        $read = $required && in_array((int) $this->actor['id'], $record['read_user_ids'], true);
        $created = (new DateTimeImmutable($record['created_at']))->setTimezone($this->timezone);
        $expiresAt = $this->expiryInstant($record);
        $expired = $expiresAt !== null && $expiresAt < new DateTimeImmutable('now', new DateTimeZone('UTC'));
        return $record + [
            'author_name' => $person['display_name'],
            'author_initials' => $person['initials'],
            'author_avatar_colour' => $person['avatar_colour'],
            'author_is_placeholder' => false,
            'legacy_author_id' => null,
            'updated_by_user_id' => null,
            'is_required' => $required,
            'is_read' => $read,
            'read_count' => count(array_intersect($record['required_user_ids'], $record['read_user_ids'])),
            'audience_count' => count($record['required_user_ids']),
            'reply_count' => count($record['replies']),
            'expires_at' => $expiresAt?->format('Y-m-d\TH:i:s\Z'),
            'expired' => $expired,
            'can_reply' => NoticeBoardRepository::canReplyToNotice($record, (int) $this->actor['id'], $required, $expired),
            'month' => $created->format('Y-m'),
            'display_periods' => ['all'],
        ];
    }

    private function expired(array $record): bool
    {
        $expiresAt = $this->expiryInstant($record);
        return $expiresAt !== null && $expiresAt < new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function expiryInstant(array $record): ?DateTimeImmutable
    {
        return $this->formatter->expiryInstantForInput(
            (string) ($record['expires_on'] ?? ''),
            (string) ($record['expires_time'] ?? ''),
            false
        );
    }

    private function actorName(): string
    {
        return trim((string) ($this->actor['display_name'] ?? ''))
            ?: (string) ($this->actor['username'] ?? 'You');
    }

    private function people(): array
    {
        return [
            [
                'id' => (int) $this->actor['id'],
                'username' => (string) ($this->actor['username'] ?? 'you'),
                'display_name' => $this->actorName(),
                'initials' => (string) ($this->actor['initials'] ?? ''),
                'avatar_colour' => (string) ($this->actor['avatar_colour'] ?? ''),
                'position' => (string) ($this->actor['position'] ?? 'ERC user'),
            ],
            ['id' => -101, 'username' => 'sample-reader-a', 'display_name' => 'Sample reader A', 'initials' => 'A', 'avatar_colour' => '#DCEAFA', 'position' => 'Playground'],
            ['id' => -102, 'username' => 'sample-reader-b', 'display_name' => 'Sample reader B', 'initials' => 'B', 'avatar_colour' => '#F6E8BB', 'position' => 'Playground'],
        ];
    }

    private function seed(): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $monthStart = (new DateTimeImmutable('first day of this month 00:00:00', $this->timezone))
            ->setTimezone(new DateTimeZone('UTC'));
        $selfId = (int) $this->actor['id'];
        $base = static function (int $id, string $kind, string $body, int $hoursAgo) use ($now, $monthStart, $selfId): array {
            $created = $now->modify("-{$hoursAgo} hours");
            if ($created < $monthStart) $created = $monthStart->modify("+{$id} seconds");
            return [
                'id' => $id, 'kind' => $kind, 'title' => '', 'body' => $body,
                'body_html' => '<p>' . htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>',
                'category' => 'General', 'priority' => 'normal', 'pinned' => false,
                'sticky_background' => '#FFF4A3', 'sticky_text_color' => '#172B3D',
                'expires_on' => null, 'required_user_ids' => [], 'read_user_ids' => [], 'replies' => [],
                'author_user_id' => $selfId, 'status' => 'published',
                'created_at' => $created->format('Y-m-d\TH:i:s\Z'),
                'updated_at' => $now->format('Y-m-d\TH:i:s\Z'),
            ];
        };
        $sticky = $base(1, 'sticky', 'This is a sample sticky notice. Try changing its text and colour.', 6);
        $sticky['sticky_background'] = '#FFF4A3';
        $stickyTwo = $base(2, 'sticky', 'Another sticky can stay visible while you scroll the board.', 5);
        $stickyTwo['sticky_background'] = '#C7F4E4';
        $sample = $base(3, 'standard', 'Try posting, editing, reading and replying here. None of it reaches the real Notice Board.', 3);
        $sample['title'] = 'Welcome to the Notice Board Lab';
        $sample['expires_on'] = (new DateTimeImmutable('tomorrow', $this->timezone))->format('Y-m-d');
        $sample['required_user_ids'] = [$selfId, -101];
        $sample['read_user_ids'] = [-101];
        $second = $base(4, 'standard', 'This notice has no required readers. You can change its category, priority or title.', 2);
        $second['title'] = 'Optional acknowledgement';
        $second['category'] = 'Operations';
        $second['author_user_id'] = -101;
        $important = $base(5, 'standard', 'Use this card to compare how an important pinned notice is displayed.', 1);
        $important['title'] = 'Priority example';
        $important['category'] = 'Safety';
        $important['priority'] = 'important';
        $important['pinned'] = true;
        return [
            'owner_user_id' => $selfId,
            'next_id' => 6,
            'next_reply_id' => 1,
            'notices' => [1 => $sticky, 2 => $stickyTwo, 3 => $sample, 4 => $second, 5 => $important],
        ];
    }
}
