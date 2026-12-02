<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/PasswordCredentials.php';
require dirname(__DIR__) . '/src/PermissionRepository.php';
require dirname(__DIR__) . '/src/Auth.php';

use ERCHub\PasswordCredentials;
use ERCHub\Auth;
use ERCHub\PermissionRepository;

ini_set('session.use_cookies', '0');
session_start();
function checkPassword(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
function rejectsPassword(callable $action, string $message): void {
    try { $action(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException($message);
}
$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $query = str_replace(' FOR UPDATE', '', $query);
        $query = str_replace('DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)', "datetime('now', '-15 minutes')", $query);
        $query = str_replace('UTC_TIMESTAMP()', 'CURRENT_TIMESTAMP', $query);
        $query = str_replace('ON DUPLICATE KEY UPDATE preference_value = VALUES(preference_value)', 'ON CONFLICT(user_id, preference_key) DO UPDATE SET preference_value = excluded.preference_value', $query);
        return parent::prepare($query, $options);
    }
    public function exec(string $query): int|false {
        return parent::exec(str_replace('DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)', "datetime('now', '-30 days')", $query));
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, initials TEXT, avatar_colour TEXT, position TEXT, active INTEGER,
    password_salt TEXT, password_hash TEXT, password_iterations INTEGER, last_login_at TEXT)');
$db->exec('CREATE TABLE hub_user_preferences (user_id INTEGER, preference_key TEXT, preference_value TEXT, PRIMARY KEY(user_id, preference_key))');
$db->exec('CREATE TABLE hub_position_capabilities (position_name TEXT, capability TEXT)');
$db->exec('CREATE TABLE hub_user_capabilities (user_id INTEGER, capability TEXT, effect TEXT)');
$db->exec('CREATE TABLE hub_login_attempts (username TEXT, ip_address TEXT, succeeded INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE hub_account_audit (action TEXT, target_user_id INTEGER, target_username TEXT, display_name TEXT, position TEXT, active INTEGER, password_changed INTEGER,
    observer_modules TEXT, actor_user_id INTEGER, actor_username TEXT)');
$old = 'Legacy123'; // Existing short ERC Tools credentials must remain verifiable.
$salt = bin2hex(random_bytes(16));
$hash = hash_pbkdf2('sha256', $old, hex2bin($salt), PasswordCredentials::ITERATIONS, 64, false);
$insert = $db->prepare("INSERT INTO users VALUES (?, ?, ?, '', '', 'ERC', 1, ?, ?, ?, NULL)");
$insert->execute([1, 'first', 'First User', $salt, $hash, PasswordCredentials::ITERATIONS]);
$insert->execute([2, 'second', 'Second User', $salt, $hash, PasswordCredentials::ITERATIONS]);
$permissions = new PermissionRepository($db);
$authFor = static fn (): Auth => new Auth($db, $permissions, 600);
$_SESSION = ['user_id' => 1, 'last_activity' => time(), 'csrf_token' => 'fixture-csrf'];
$auth = $authFor();
$public = $auth->user();
checkPassword($public['id'] === 1 && array_intersect_key($public, array_flip(['password_salt', 'password_hash', 'password_iterations', 'password_version'])) === [], 'Public account data must never include credential material.');
$oldSession = $_SESSION;
$legacySession = ['user_id' => 1, 'last_activity' => time()];
$read = static fn (int $id): array => $db->query('SELECT * FROM users WHERE id = ' . $id)->fetch();
$before = $read(1); $otherBefore = $read(2);
$new = 'A new testing passphrase!';
$payload = ['current_password' => $old, 'new_password' => $new, 'password_confirmation' => $new, 'user_id' => 2];
rejectsPassword(fn () => $auth->changePassword(array_replace($payload, ['password_confirmation' => 'Different phrase']), '192.0.2.10'), 'Confirmation must match.');
rejectsPassword(fn () => $auth->changePassword(array_replace($payload, ['new_password' => 'short', 'password_confirmation' => 'short']), '192.0.2.10'), 'The shared length policy must be enforced.');
rejectsPassword(fn () => $auth->changePassword(array_replace($payload, ['current_password' => ['bad']]), '192.0.2.10'), 'Array-valued input must not be coerced.');
rejectsPassword(fn () => $auth->changePassword(array_replace($payload, ['current_password' => 'Not the password']), '192.0.2.10'), 'Current password must be verified.');
checkPassword($read(1) === $before && $read(2) === $otherBefore, 'Rejected requests must leave every account unchanged.');
$auth->changePassword($payload, '192.0.2.10');
$after = $read(1); $currentSession = $_SESSION;
checkPassword(PasswordCredentials::verify($new, $after) && !PasswordCredentials::verify($old, $after), 'The new credential must work and the old one must stop working.');
checkPassword(strlen($after['password_salt']) === 32 && strlen($after['password_hash']) === 64 && $after['password_iterations'] === 150000, 'The saved record must retain the ERC Tools salt, hash and iteration format.');
checkPassword($read(2) === $otherBefore, 'A supplied target user ID must never change another account.');
foreach (['username', 'display_name', 'position', 'active'] as $field) checkPassword($after[$field] === $before[$field], 'Password change must not change identity or powers.');
$audit = $db->query('SELECT * FROM hub_account_audit')->fetch();
checkPassword($audit['target_user_id'] === 1 && $audit['actor_user_id'] === 1 && $audit['password_changed'] === 1, 'The change must be audited as the signed-in user.');
checkPassword(!str_contains(json_encode($audit), $new) && !str_contains(json_encode($audit), $hash) && !str_contains(json_encode($audit), $after['password_hash']), 'Audit history must not contain credentials.');
checkPassword($authFor()->user()['id'] === 1, 'The current Hub session must remain authenticated.');
foreach ([$oldSession, $legacySession] as $stale) {
    $_SESSION = $stale;
    checkPassword($authFor()->user() === null && empty($_SESSION['user_id']), 'Other sessions, including pre-feature sessions, must be invalidated.');
}
$_SESSION = $currentSession;
$db->exec("CREATE TRIGGER fail_password_audit BEFORE INSERT ON hub_account_audit BEGIN SELECT RAISE(ABORT, 'test failure'); END");
$versionBefore = $db->query("SELECT preference_value FROM hub_user_preferences WHERE user_id = 1 AND preference_key = 'auth_password_version'")->fetchColumn();
try {
    $authFor()->changePassword(['current_password' => $new, 'new_password' => 'A further testing passphrase!', 'password_confirmation' => 'A further testing passphrase!'], '192.0.2.10');
    throw new RuntimeException('The failure trigger did not fire.');
} catch (PDOException) {
    checkPassword(!$db->inTransaction() && $read(1) === $after, 'Failed auditing must roll back the credential change.');
    checkPassword($db->query("SELECT preference_value FROM hub_user_preferences WHERE user_id = 1 AND preference_key = 'auth_password_version'")->fetchColumn() === $versionBefore, 'Failed changes must roll back session invalidation too.');
}
$db->exec('DROP TRIGGER fail_password_audit');
$db->exec('DELETE FROM hub_login_attempts');
for ($index = 0; $index < 5; $index++) rejectsPassword(fn () => $authFor()->changePassword(['current_password' => 'Wrong password', 'new_password' => $new, 'password_confirmation' => $new], '192.0.2.10'), 'Wrong verification must fail.');
rejectsPassword(fn () => $authFor()->changePassword(['current_password' => $new, 'new_password' => 'Another testing passphrase!', 'password_confirmation' => 'Another testing passphrase!'], '192.0.2.10'), 'Excessive verification attempts must be rate limited.');
checkPassword($read(1) === $after, 'Rate limiting must not change the credential.');
$db->exec('DELETE FROM hub_login_attempts');
$unicode = 'A secure pässphrase 🔑 with spaces';
[$unicodeSalt, $unicodeHash] = PasswordCredentials::create($unicode);
checkPassword(PasswordCredentials::verify($unicode, ['password_salt' => strtoupper($unicodeSalt), 'password_hash' => strtoupper($unicodeHash), 'password_iterations' => 150000]), 'UTF-8 and uppercase Windows hexadecimal records must remain compatible.');
checkPassword(!PasswordCredentials::verify($unicode, ['password_salt' => 'odd', 'password_hash' => $unicodeHash, 'password_iterations' => 150000]), 'Corrupt credentials must fail safely.');
$_SESSION = $currentSession;
$db->prepare('UPDATE users SET password_salt = ?, password_hash = ? WHERE id = 1')->execute([$unicodeSalt, $unicodeHash]);
checkPassword($authFor()->user() === null, 'A desktop-side password reset must invalidate an already bound Hub session.');
checkPassword($authFor()->attempt('first', $unicode, '192.0.2.10')['ok'], 'The normal login must accept the new shared credential.');
checkPassword($authFor()->user()['id'] === 1, 'Normal login must bind the current credential version.');
session_destroy();
echo "My Account password: verification, shared ERC Tools format, own-account isolation, validation, audits, rollback, rate limits and session invalidation passed.\n";
