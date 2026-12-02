<?php
declare(strict_types=1);
namespace ERCHub;

require_once __DIR__ . '/PasswordCredentials.php';

use PDO;

/** Ephemeral Hub connectivity, independent of chat viewing/typing and idle activity. */
final class AccountPresenceRepository
{
    public const HEARTBEAT_SECONDS = 15;
    public const ONLINE_SECONDS = 45;

    public function __construct(private readonly PDO $db) {}

    public function heartbeat(int $userId, string $key, string $version, string $fingerprint): void
    {
        $this->db->prepare('INSERT INTO hub_account_presence (session_key, user_id, auth_version, credential_fingerprint, last_seen_at)
            VALUES (?, ?, ?, ?, UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), auth_version = VALUES(auth_version),
                credential_fingerprint = VALUES(credential_fingerprint), last_seen_at = UTC_TIMESTAMP()')
            ->execute([$key, $userId, $version, $fingerprint]);
    }

    public function leave(string $key): void
    {
        $this->db->prepare('DELETE FROM hub_account_presence WHERE session_key = ?')->execute([$key]);
    }

    public function purgeExpired(): void
    {
        $this->db->exec('DELETE FROM hub_account_presence WHERE last_seen_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) LIMIT 2000');
    }

    /** Only expose accounts available in this person's private messaging workspace. */
    public function forMessaging(int $viewerId, bool $includeRecipients): array
    {
        $statement = $this->db->prepare("SELECT users.id FROM users WHERE users.id <> ? AND (
            (? = 1 AND users.active = 1 AND (users.position <> 'Observer' OR EXISTS (
                SELECT 1 FROM hub_observer_module_access observer_access
                WHERE observer_access.user_id = users.id AND observer_access.module_key = 'messages'
            ))) OR EXISTS (
                SELECT 1 FROM hub_message_participants me JOIN hub_message_participants partner
                  ON partner.conversation_id = me.conversation_id AND partner.user_id = users.id
                WHERE me.user_id = ? AND me.left_at IS NULL AND partner.left_at IS NULL
            ))");
        $statement->bindValue(1, $viewerId, PDO::PARAM_INT);
        $statement->bindValue(2, (int) $includeRecipients, PDO::PARAM_INT);
        $statement->bindValue(3, $viewerId, PDO::PARAM_INT);
        $statement->execute();
        return $this->statusesFor($viewerId, array_column($statement->fetchAll(), 'id'));
    }

    /** No last-seen history, session identifiers or credential material is returned. */
    public function statusesFor(int $viewerId, array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0 && $id !== $viewerId)));
        if ($ids === []) return [];
        $statuses = [];
        foreach ($ids as $id) $statuses[$id] = ['user_id' => $id, 'online' => false, 'expires_in' => 0];
        $parameters = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->db->prepare("SELECT users.id, MAX(UNIX_TIMESTAMP(presence.last_seen_at)) AS online_at
            FROM users LEFT JOIN hub_account_presence presence ON presence.user_id = users.id
              AND presence.last_seen_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . self::ONLINE_SECONDS . " SECOND)
              AND CAST(presence.auth_version AS BINARY) = CAST(" . PasswordCredentials::VERSION_SQL . " AS BINARY)
              AND CAST(presence.credential_fingerprint AS BINARY) = CAST(" . PasswordCredentials::FINGERPRINT_SQL . " AS BINARY)
            WHERE users.id IN ($parameters) AND users.active = 1
              AND (users.position <> 'Observer' OR EXISTS (
                  SELECT 1 FROM hub_observer_module_access observer_access
                  WHERE observer_access.user_id = users.id AND observer_access.module_key = 'messages'
              )) AND NOT EXISTS (
                  SELECT 1 FROM hub_message_blocks blocked_presence
                  WHERE (blocked_presence.blocker_user_id = ? AND blocked_presence.blocked_user_id = users.id)
                     OR (blocked_presence.blocker_user_id = users.id AND blocked_presence.blocked_user_id = ?)
              ) GROUP BY users.id");
        $statement->execute([...$ids, $viewerId, $viewerId]);
        foreach ($statement->fetchAll() as $row) {
            $remaining = max(0, min(self::ONLINE_SECONDS, (int) ($row['online_at'] ?? 0) + self::ONLINE_SECONDS - time()));
            $id = (int) $row['id'];
            $statuses[$id] = ['user_id' => $id, 'online' => $remaining > 0, 'expires_in' => $remaining];
        }
        return array_values($statuses);
    }
}
