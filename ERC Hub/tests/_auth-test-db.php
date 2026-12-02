<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/PasswordCredentials.php';
require_once dirname(__DIR__) . '/src/PermissionRepository.php';
require_once dirname(__DIR__) . '/src/ObserverAccess.php';
require_once dirname(__DIR__) . '/src/Auth.php';

final class AuthTestDatabase extends PDO
{
    public function __construct(string $dsn)
    {
        parent::__construct($dsn);
        @$this->sqliteCreateFunction('UNIX_TIMESTAMP', static fn (?string $value): ?int => $value === null ? null : strtotime($value . ' UTC'));
        @$this->sqliteCreateFunction('SHA2', static fn (string $value, int $bits): string => hash('sha' . $bits, $value));
        @$this->sqliteCreateFunction('CONCAT', static fn (...$parts): string => implode('', $parts));
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace(' FOR UPDATE', '', $query);
        // SQLite already compares these text values byte-for-byte; MySQL needs
        // explicit binary casts across the credential/presence column charsets.
        $query = preg_replace('/CAST\((.*?) AS BINARY\)/s', '$1', $query);
        $query = str_replace('DATE_SUB(UTC_TIMESTAMP(), INTERVAL 45 SECOND)', "datetime('now', '-45 seconds')", $query);
        $query = str_replace('DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)', "datetime('now', '-15 minutes')", $query);
        $query = str_replace('UTC_TIMESTAMP()', 'CURRENT_TIMESTAMP', $query);
        $query = str_replace('ON DUPLICATE KEY UPDATE preference_value = VALUES(preference_value)',
            'ON CONFLICT(user_id, preference_key) DO UPDATE SET preference_value = excluded.preference_value', $query);
        $query = preg_replace('/ON DUPLICATE KEY UPDATE user_id = VALUES\(user_id\), auth_version = VALUES\(auth_version\),\s*credential_fingerprint = VALUES\(credential_fingerprint\), last_seen_at = CURRENT_TIMESTAMP/',
            'ON CONFLICT(session_key) DO UPDATE SET user_id = excluded.user_id, auth_version = excluded.auth_version, credential_fingerprint = excluded.credential_fingerprint, last_seen_at = CURRENT_TIMESTAMP', $query);
        return parent::prepare($query, $options);
    }

    public function exec(string $query): int|false
    {
        $query = str_replace('DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) LIMIT 2000', "datetime('now', '-1 hour')", $query);
        return parent::exec(str_replace('DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)', "datetime('now', '-30 days')", $query));
    }
}

function authTestDatabase(string $dsn = 'sqlite::memory:'): PDO
{
    $db = new AuthTestDatabase($dsn);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT,
        initials TEXT DEFAULT '', avatar_colour TEXT DEFAULT '', position TEXT, active INTEGER,
        password_salt TEXT, password_hash TEXT, password_iterations INTEGER, last_login_at TEXT)");
    $db->exec('CREATE TABLE IF NOT EXISTS hub_user_preferences (user_id INTEGER, preference_key TEXT, preference_value TEXT, PRIMARY KEY(user_id, preference_key))');
    $db->exec('CREATE TABLE IF NOT EXISTS hub_position_capabilities (position_name TEXT, capability TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS hub_user_capabilities (user_id INTEGER, capability TEXT, effect TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS hub_observer_module_access (user_id INTEGER, module_key TEXT, granted_by_user_id INTEGER)');
    $db->exec('CREATE TABLE IF NOT EXISTS hub_login_attempts (username TEXT, ip_address TEXT, succeeded INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    $db->exec('CREATE TABLE IF NOT EXISTS hub_account_presence (session_key TEXT PRIMARY KEY, user_id INTEGER, auth_version TEXT, credential_fingerprint TEXT, last_seen_at TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS hub_message_participants (conversation_id INTEGER, user_id INTEGER, left_at TEXT, PRIMARY KEY(conversation_id, user_id))');
    $db->exec('CREATE TABLE IF NOT EXISTS hub_message_blocks (blocker_user_id INTEGER, blocked_user_id INTEGER, PRIMARY KEY(blocker_user_id, blocked_user_id))');
    $db->exec('CREATE TABLE IF NOT EXISTS hub_account_audit (action TEXT, target_user_id INTEGER, target_username TEXT, display_name TEXT, position TEXT, active INTEGER, password_changed INTEGER, observer_modules TEXT, actor_user_id INTEGER, actor_username TEXT)');
    if ((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
        [$salt, $hash] = ERCHub\PasswordCredentials::create('Session test password!');
        $insert = $db->prepare('INSERT INTO users (id, username, display_name, position, active, password_salt, password_hash, password_iterations) VALUES (?, ?, ?, ?, 1, ?, ?, ?)');
        foreach ([[1, 'session-one', 'First user', 'ERC'], [2, 'session-two', 'Second user', 'ERC'], [3, 'session-observer', 'Observer user', 'Observer']] as [$id, $name, $display, $position]) {
            $insert->execute([$id, $name, $display, $position, $salt, $hash, ERCHub\PasswordCredentials::ITERATIONS]);
        }
    }
    return $db;
}
