<?php
declare(strict_types=1);
require __DIR__ . '/_auth-test-db.php';
ini_set('session.use_cookies', '0');
session_start();

$db = authTestDatabase();
$permissions = new ERCHub\PermissionRepository($db);
$auth = static fn (): ERCHub\Auth => new ERCHub\Auth($db, $permissions, 600);
$check = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$login = static function (string $name) use ($auth, $check): array {
    $_SESSION = [];
    $check($auth()->attempt($name, 'Session test password!', '192.0.2.30')['ok'], 'Test login failed.');
    return $_SESSION;
};
$version = static fn (int $id): string => (string) ($db->query("SELECT preference_value FROM hub_user_preferences WHERE user_id = $id AND preference_key = 'auth_password_version'")->fetchColumn() ?: '');

$credentials = $db->query('SELECT id, password_salt, password_hash, password_iterations FROM users ORDER BY id')->fetchAll();
$one = $login('session-one'); $two = $login('session-one'); $three = $login('session-one');
$other = $login('session-two'); $observer = $login('session-observer');
$oldOtherVersion = $version(2);
$_SESSION = $one;
$oldLocalVersion = $version(1);
$auth()->logout();
$check($_SESSION === [] && $version(1) === $oldLocalVersion, 'Device-only sign-out must clear this session without changing the account version.');
foreach ([$two, $three] as $activeDevice) {
    $_SESSION = $activeDevice;
    $check($auth()->user()['id'] === 1, 'Device-only sign-out must leave other devices signed in.');
}
$one = $login('session-one');
$_SESSION = $one;
$auth()->logoutEverywhere();
$check($_SESSION === [], 'The initiating session must also be cleared.');
$newVersion = $version(1);
$check(strlen($newVersion) === 32, 'Account-wide logout must rotate the existing server-side session version.');
$check($version(2) === $oldOtherVersion, 'Logout must not affect another account.');
$check($credentials === $db->query('SELECT id, password_salt, password_hash, password_iterations FROM users ORDER BY id')->fetchAll(), 'Logout must never change passwords.');
foreach ([$one, $two, $three, ['user_id' => 1, 'last_activity' => time()]] as $old) {
    $_SESSION = $old; $stale = $auth();
    $check($stale->user() === null && $stale->revoked() && !isset($_SESSION['user_id']), 'Every older session, including legacy sessions, must be rejected.');
    $check($version(1) === $newVersion, 'Detecting a stale session must not revoke fresh sessions again.');
}
foreach ([$other, $observer] as $unaffected) {
    $_SESSION = $unaffected;
    $check($auth()->user() !== null, 'Other accounts, including Observers, must remain signed in.');
}
$fresh = $login('session-one');
$_SESSION = $two;
$auth()->logoutEverywhere();
$check($version(1) === $newVersion, 'A stale logout must not invalidate a subsequent login.');
$_SESSION = $fresh;
$check($auth()->user()['id'] === 1, 'A new login must work after account-wide logout.');
$oldTime = time() - 601;
$_SESSION = array_replace($fresh, ['last_activity' => $oldTime]);
$idle = $auth();
$check($idle->user() === null && $idle->timedOut() && !$idle->revoked(), 'An inactivity timeout must remain local.');
$check($version(1) === $newVersion, 'Inactivity must not revoke an active device.');
$_SESSION = $fresh;
$check($auth()->user() !== null, 'The other active session must survive an inactivity timeout.');

// Live streams release the PHP session lock. Their captured credentials must
// still be checked against the latest database record without reopening it.
$streamSnapshot = $_SESSION;
session_write_close();
$check($auth()->sessionIsCurrent(), 'A valid unlocked stream must be authenticated.');
ERCHub\PasswordCredentials::invalidateSessions($db, 1);
$check(!$auth()->sessionIsCurrent() && $_SESSION === $streamSnapshot, 'Existing streams must detect revocation without changing session data.');
ob_start(); $keep = $auth()->keepStreamAuthenticated(); $event = ob_get_clean();
$check(!$keep && str_contains($event, 'event: session') && str_contains($event, 'session_revoked'), 'A revoked stream must emit the shared session-end event and stop.');
$_SESSION = $observer;
$auth()->logoutEverywhere();
$check($version(3) !== '', 'Observers must also be able to sign their account out everywhere.');
$_SESSION = $other;
$check($auth()->user()['id'] === 2, 'Observer logout must not affect another account.');
echo "Account-wide logout: three devices, legacy sessions, account isolation, fresh sign-ins, stale-request safety, local inactivity, unlocked live streams and unchanged passwords passed.\n";
