<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;

/** The same UTF-8 PBKDF2-SHA256 credential record used by ERC Tools. */
final class PasswordCredentials
{
    public const ITERATIONS = 150000;
    public const MIN_LENGTH = 10;
    public const MAX_LENGTH = 1024;
    public const VERSION_KEY = 'auth_password_version';
    public const VERSION_SQL = "COALESCE((SELECT preference_value FROM hub_user_preferences WHERE user_id = users.id AND preference_key = 'auth_password_version'), '')";
    public const FINGERPRINT_SQL = "SHA2(CONCAT(LOWER(users.password_salt), CHAR(0), LOWER(users.password_hash), CHAR(0), users.password_iterations), 256)";

    public static function validate(string $password): void
    {
        $length = mb_strlen($password);
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH || str_contains($password, "\0")) {
            throw new InvalidArgumentException('Passwords created in the Hub must be between 10 and 1,024 characters and cannot contain null characters.');
        }
    }

    public static function create(string $password): array
    {
        self::validate($password);
        $salt = random_bytes(16);
        return [bin2hex($salt), hash_pbkdf2('sha256', $password, $salt, self::ITERATIONS, 64, false)];
    }

    public static function verify(string $password, array $record): bool
    {
        $salt = (string) ($record['password_salt'] ?? '');
        $hash = (string) ($record['password_hash'] ?? '');
        if (!preg_match('/^(?:[0-9a-f]{2})+$/iD', $salt) || !preg_match('/^[0-9a-f]{64}$/iD', $hash)) return false;
        $derived = hash_pbkdf2('sha256', $password, hex2bin($salt), max(1, (int) ($record['password_iterations'] ?? 1)), 64, false);
        return hash_equals(strtolower($hash), $derived);
    }

    public static function fingerprint(array $record): string
    {
        return hash('sha256', strtolower((string) $record['password_salt']) . "\0"
            . strtolower((string) $record['password_hash']) . "\0" . (int) $record['password_iterations']);
    }

    /** Revoke Hub sessions; password updates call this within their credential transaction. */
    public static function invalidateSessions(PDO $db, int $userId): string
    {
        $version = bin2hex(random_bytes(16));
        $db->prepare(
            'INSERT INTO hub_user_preferences (user_id, preference_key, preference_value) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE preference_value = VALUES(preference_value)'
        )->execute([$userId, self::VERSION_KEY, $version]);
        return $version;
    }
}
