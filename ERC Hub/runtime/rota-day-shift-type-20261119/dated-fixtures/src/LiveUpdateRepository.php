<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;

final class LiveUpdateRepository
{
    private const CHANNELS = ['brew-fund', 'tests', 'training', 'countries', 'sentryp-tracker', 'sentryp-trip-data', 'leave', 'notices', 'calls', 'it-faults', 'threat-levels', 'appraisals', 'templates', 'school-reports', 'event-calendar', 'development-tracker', 'daily-tasks'];

    public function __construct(private readonly PDO $db)
    {
    }

    public function revision(string $channel): int
    {
        $channel = $this->normaliseChannel($channel);
        // Daily Tasks derives its assignments from saved tasks and the Rota.
        $sql = $channel === 'daily-tasks'
            ? 'SELECT COALESCE((SELECT revision FROM hub_live_revisions WHERE channel = ?), 0)
                + COALESCE((SELECT MAX(id) FROM rota_audit_log), 0)'
            : 'SELECT revision FROM hub_live_revisions WHERE channel = ? LIMIT 1';
        $statement = $this->db->prepare($sql);
        $statement->execute([$channel]);
        $revision = $statement->fetchColumn();
        return $revision === false ? 0 : (int) $revision;
    }

    public function touch(string $channel): int
    {
        $channel = $this->normaliseChannel($channel);
        $update = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'ON CONFLICT(channel) DO UPDATE SET'
            : 'ON DUPLICATE KEY UPDATE';
        $statement = $this->db->prepare(
            "INSERT INTO hub_live_revisions (channel, revision) VALUES (?, 1)
             $update revision = revision + 1, updated_at = CURRENT_TIMESTAMP"
        );
        $statement->execute([$channel]);
        return $this->revision($channel);
    }

    public function messageChannel(int $userId): string
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('A live message channel needs a valid account.');
        }
        return 'messages-' . $userId;
    }

    public function notificationChannel(int $userId): string
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('A live notification channel needs a valid account.');
        }
        return 'notifications-' . $userId;
    }

    public function subscriptionChannel(string $channel, int $userId): string
    {
        $channel = $this->normaliseChannel($channel);
        if (str_starts_with($channel, 'messages-') && $channel !== $this->messageChannel($userId)) {
            throw new InvalidArgumentException('That private live-update channel is not available to your account.');
        }
        if (str_starts_with($channel, 'notifications-') && $channel !== $this->notificationChannel($userId)) {
            throw new InvalidArgumentException('That private live-update channel is not available to your account.');
        }
        return $channel;
    }

    public function touchMessageUsers(int ...$userIds): void
    {
        foreach (array_unique(array_filter($userIds, static fn (int $userId): bool => $userId > 0)) as $userId) {
            $this->touch($this->messageChannel($userId));
        }
    }

    /** @return list<string> */
    public function channels(): array
    {
        return self::CHANNELS;
    }

    private function normaliseChannel(string $channel): string
    {
        $channel = strtolower(trim($channel));
        $isPrivateMessageChannel = preg_match('/^messages-[1-9][0-9]{0,18}$/D', $channel) === 1;
        $isPrivateNotificationChannel = preg_match('/^notifications-[1-9][0-9]{0,18}$/D', $channel) === 1;
        if (!in_array($channel, self::CHANNELS, true) && !$isPrivateMessageChannel && !$isPrivateNotificationChannel) {
            throw new InvalidArgumentException('Unknown live-update channel.');
        }
        return $channel;
    }
}
