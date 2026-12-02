<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class UserRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function all(): array
    {
        $users = $this->db->query(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position, active
             FROM users
             ORDER BY active DESC, FIELD(position, 'Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'), display_name, username"
        )->fetchAll();
        foreach ($users as &$user) {
            $user['id'] = (int) $user['id'];
            $user['active'] = (bool) $user['active'];
        }
        unset($user);
        return $users;
    }

    public function updateInitials(int $userId, mixed $value, mixed $avatarColour, array $actor): array
    {
        if (empty($actor['can_manage_initials'])) {
            throw new RuntimeException('You do not have permission to change account initials.');
        }
        $initials = mb_strtoupper(trim((string) $value));
        if ($initials !== '' && (mb_strlen($initials) > 6 || !preg_match('/^[\p{L}\p{N}]{1,6}$/u', $initials))) {
            throw new InvalidArgumentException('Initials must be 1 to 6 letters or numbers, without spaces.');
        }

        $colour = strtoupper(trim((string) $avatarColour));
        if ($colour !== '' && !preg_match('/^#[0-9A-F]{6}$/', $colour)) {
            throw new InvalidArgumentException('Choose a valid six-digit avatar colour.');
        }

        $statement = $this->db->prepare('SELECT username, display_name FROM users WHERE id = ? LIMIT 1');
        $statement->execute([$userId]);
        $target = $statement->fetch();
        if (!$target) {
            throw new InvalidArgumentException('That user account no longer exists.');
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE users SET initials = ?, avatar_colour = ? WHERE id = ?')->execute([
                $initials === '' ? null : $initials,
                $colour === '' ? null : $colour,
                $userId,
            ]);
            $name = trim((string) ($target['display_name'] ?: $target['username']));
            $initialsSummary = $initials === '' ? 'automatic initials' : 'initials ' . $initials;
            $colourSummary = $colour === '' ? 'automatic avatar colour' : 'avatar colour ' . $colour;
            $summary = $name . ' identity changed to ' . $initialsSummary . ' and ' . $colourSummary;
            $this->db->prepare(
                'INSERT INTO rota_audit_log (action, summary, actor_user_id, actor_username) VALUES (?, ?, ?, ?)'
            )->execute(['user_avatar_updated', mb_substr($summary, 0, 500), $actor['id'], $actor['username']]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            $this->db->rollBack();
            throw $throwable;
        }

        return ['id' => $userId, 'initials' => $initials, 'avatar_colour' => $colour];
    }
}
