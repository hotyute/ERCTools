<?php
declare(strict_types=1);
// An isolated test router; it never reads the live Hub configuration/database.
$databasePath = getenv('ERC_SESSION_TEST_DB');
$sessionPath = getenv('ERC_SESSION_TEST_DIR');
if (!$databasePath || !$sessionPath || !in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
    http_response_code(503); exit('Session test configuration is required.');
}
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (str_starts_with($path, '/assets/')) return false;
require __DIR__ . '/_auth-test-db.php';
$db = authTestDatabase('sqlite:' . $databasePath);
session_save_path($sessionPath);
session_name('erc_hub_session_test');
session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
session_start();
header('Cache-Control: no-store, private');
$presence = new ERCHub\AccountPresenceRepository($db);
$auth = new ERCHub\Auth($db, new ERCHub\PermissionRepository($db), 600, $presence);
$json = static function (array $body, int $status = 200): never {
    http_response_code($status); header('Content-Type: application/json'); echo json_encode($body); exit;
};
$redirect = static function (string $location): never { header('Location: ' . $location, true, 303); exit; };
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$user = $auth->user();
if ($path === '/login' && $method === 'POST') {
    if (!$auth->validCsrf($_POST['_csrf'] ?? null)) $json(['ok' => false, 'error' => 'Invalid CSRF token'], 419);
    $result = $auth->attempt((string) ($_POST['username'] ?? ''), (string) ($_POST['password'] ?? ''), '192.0.2.40');
    if (!$result['ok']) $json($result, 422);
    $redirect('/app');
}
if ($path === '/login') {
    if ($user) $redirect('/app');
    $token = htmlspecialchars($auth->csrfToken(), ENT_QUOTES);
    echo '<!doctype html><body class="login-body"><h1>Sign in</h1><form class="login-form" method="post" action="/login"><input type="hidden" name="_csrf" value="' . $token . '"><input name="username"><input type="password" name="password"><button type="submit">Sign in</button></form><script src="/assets/app.js"></script><script src="/assets/session-recovery.js"></script></body>';
    exit;
}
if (!$user) {
    if (str_starts_with($path, '/api/')) $json(['ok' => false, 'reason' => $auth->timedOut() ? 'session_inactive' : ($auth->revoked() ? 'session_revoked' : 'sign_in_required')], 401);
    $redirect('/login');
}
if ($path === '/logout' && $method === 'POST') {
    if (!$auth->validCsrf($_POST['_csrf'] ?? null)) $json(['ok' => false, 'error' => 'Invalid CSRF token'], 419);
    $scope = $_POST['scope'] ?? 'device';
    if (!in_array($scope, ['device', 'everywhere'], true)) $json(['ok' => false, 'error' => 'Choose a valid sign-out option.'], 422);
    if ($scope === 'everywhere') $auth->logoutEverywhere();
    else $auth->logout();
    $redirect('/login');
}
if ($path === '/test/expire-session' && $method === 'POST') {
    if (!$auth->validCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) $json(['ok' => false], 419);
    $_SESSION['last_activity'] = time() - 601;
    $json(['ok' => true]);
}
if ($path === '/api/session/activity' && $method === 'POST') {
    if (!$auth->validCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) $json(['ok' => false], 419);
    $auth->recordActivity();
}
if ($path === '/api/messages/presence' && $method === 'GET') {
    if (!ERCHub\ObserverAccess::allows($user, $path, $method)) $json(['ok' => false], 403);
    $json(['ok' => true, 'data' => $presence->forMessaging((int) $user['id'], ERCHub\ObserverAccess::canMessageAction($user, 'start'))]);
}
if (str_starts_with($path, '/api/')) $json(['ok' => true, 'data' => ['user_id' => (int) $user['id'], 'timeout_seconds' => 600, 'remaining_seconds' => $auth->secondsUntilTimeout()]]);
$auth->recordActivity();
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
$csrfToken = $auth->csrfToken();
echo '<!doctype html><body data-user-id="' . $user['id'] . '" data-csrf-token="' . e($csrfToken) . '" data-session-idle-minutes="10" data-notifications-live="0"><h1>Protected workspace</h1><form id="draft"><input name="draft_note"></form>';
include dirname(__DIR__) . '/views/_sign-out-options.php';
echo '<script src="/assets/app.js"></script><script src="/assets/session-recovery.js"></script></body>';
