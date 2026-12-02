<?php

declare(strict_types=1);

$file = getenv('ERC_DAILY_TASK_TEST_DB');
if (!$file || !in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
    exit(1);
}
$root = dirname(__DIR__);
require __DIR__ . '/daily-tasks-fixture.php';
dailyTaskClasses($root);
$db = dailyTaskSqlite($file);
if (PHP_SAPI === 'cli') {
    seedDailyTaskFixture($db, $root);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/assets/')) {
    return false;
}
['repo' => $taskFixtureRepo, 'actors' => $actors] = dailyTaskContext($db);
$liveUpdates = new ERCHub\LiveUpdateRepository($db);
$user = $actors[(int) ($_SERVER['HTTP_X_TEST_USER'] ?? 1)];
$method = $_SERVER['REQUEST_METHOD'];

function hub_daily_tasks(): ERCHub\DailyTaskRepository { return $GLOBALS['taskFixtureRepo']; }
function hub_path(): string { return $GLOBALS['path']; }
function hub_url(string $path = '/'): string { return $path; }
function hub_asset_url(string $file): string { return '/assets/' . $file; }
function hub_initials(mixed ...$unused): string { return 'DT'; }
function hub_avatar_style(array $user): string { return ''; }
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_json_input(): array { return json_decode(file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR); }
function hub_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}

if (in_array($path, ['/api/live/revision', '/api/live/stream'], true)) {
    $channel = $liveUpdates->subscriptionChannel((string) ($_GET['channel'] ?? ''), (int) $user['id']);
    if ($channel !== 'daily-tasks' || !ERCHub\DailyTaskRepository::canUse($user)) {
        hub_json(['ok' => false], 403);
    }
    $revision = $liveUpdates->revision($channel);
    if ($path === '/api/live/revision') {
        hub_json(['ok' => true, 'channel' => $channel, 'revision' => $revision]);
    }
    // End each stream promptly so the single-threaded test server can handle task requests.
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    echo "retry: 350\n\n";
    if ($revision > max((int) ($_GET['since'] ?? 0), (int) ($_SERVER['HTTP_LAST_EVENT_ID'] ?? 0))) {
        $payload = json_encode(['channel' => $channel, 'revision' => $revision], JSON_THROW_ON_ERROR);
        echo "id: $revision\nevent: module\ndata: $payload\n\n";
    }
    exit;
}
if (str_starts_with($path, '/api/daily-tasks')) {
    require $root . '/src/DailyTaskRoutes.php';
    if ($method === 'POST' && ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '') !== 'daily-task-test') {
        hub_json(['ok' => false, 'error' => 'Test CSRF token required.'], 419);
    }
    try {
        hub_daily_task_api($path, $method, $user);
    } catch (InvalidArgumentException $error) {
        hub_json(['ok' => false, 'error' => $error->getMessage()], 422);
    }
}
$notifications = new ERCHub\NotificationRepository($db, $liveUpdates);
if ($path === '/api/notifications' && $method === 'GET') {
    hub_json(['ok' => true, 'data' => $notifications->summaryForUser((int) $user['id'], (int) ($_GET['limit'] ?? 8), $user)]);
}
if ($path === '/api/notifications/read' && $method === 'POST') {
    if (($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '') !== 'daily-task-test') {
        hub_json(['ok' => false, 'error' => 'Test CSRF token required.'], 419);
    }
    $input = hub_json_input();
    $notifications->markRead((int) $user['id'], $input['ids'] ?? [], $input['all'] ?? false);
    hub_json(['ok' => true, 'data' => $notifications->summaryForUser((int) $user['id'], 8, $user)]);
}
if ($path !== '/resources/daily-tasks') {
    hub_json(['ok' => true]);
}
require $root . '/src/SiteEditorRepository.php';
$liveRevision = $liveUpdates->revision('daily-tasks');
$dailyTasksData = hub_daily_tasks()->board($user, $_GET['date'] ?? null, $_GET['view'] ?? 'mine', $_GET['layout'] ?? 'day');
$notificationSummary = $notifications->summaryForUser((int) $user['id'], 6, $user);
$siteEditorState = (new ERCHub\SiteEditorRepository($db))->state($user);
$activePage = 'daily-tasks';
$pageTitle = 'Daily Tasks';
$pageStyles = ['daily-tasks.css'];
$pageScripts = ['live-module.js', 'daily-tasks.js'];
$sessionIdleMinutes = 0;
$csrfToken = 'daily-task-test';
ob_start();
require $root . '/views/daily-tasks.php';
$content = ob_get_clean();
require $root . '/views/layout.php';
