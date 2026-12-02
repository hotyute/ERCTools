<?php

declare(strict_types=1);

$database = getenv('ERC_DOSSIER_FIXTURE_DATABASE');
if (!is_string($database) || $database === '' || !in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
    exit(1);
}
$root = dirname(__DIR__, 2);
require $root . '/src/DossierRepository.php';
require $root . '/src/DossierRoutes.php';
require $root . '/src/PermissionRepository.php';
require $root . '/src/SiteEditorRepository.php';
require_once $root . '/src/HubIcon.php';

$db = new class ('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
};
$repo = new ERCHub\DossierRepository($db);
$db->exec('PRAGMA foreign_keys = ON');
if (PHP_SAPI === 'cli') {
    $db->exec("CREATE TABLE hub_dossier_entry_types (
        type_key TEXT PRIMARY KEY, name TEXT COLLATE NOCASE UNIQUE, icon_name TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 1, fields_json TEXT
    );
    INSERT INTO hub_dossier_entry_types (type_key, name, icon_name) VALUES
        ('abbreviation', 'Abbreviation', 'text-aa'), ('reference', 'Reference note', 'file-text'), ('section', 'Section', 'folder-open')");
    $db->exec('CREATE TABLE hub_dossier_entries (
        id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES hub_dossier_entries(id) ON DELETE RESTRICT, is_tab INTEGER NOT NULL DEFAULT 1,
        entry_type TEXT NOT NULL REFERENCES hub_dossier_entry_types(type_key) ON DELETE RESTRICT, title TEXT NOT NULL, expansion TEXT, body TEXT NOT NULL,
        version INTEGER NOT NULL DEFAULT 1, updated_at TEXT, archived_at TEXT, created_by_user_id INTEGER, updated_by_user_id INTEGER,
        field_values_json TEXT, field_search TEXT
    )');
    $db->exec('CREATE TABLE hub_site_editor_settings (setting_key TEXT PRIMARY KEY, setting_json TEXT);
               CREATE TABLE hub_site_content_overrides (content_key TEXT, content_value TEXT);
               CREATE TABLE hub_position_capabilities (position_name TEXT, capability TEXT);
               CREATE TABLE hub_user_capabilities (user_id INTEGER, capability TEXT, effect TEXT);');
    $db->exec("INSERT INTO hub_user_capabilities VALUES (3, 'write_dossier', 'allow'), (4, 'off_dossier', 'allow'), (5, 'manage_dossier', 'allow')");
    foreach ([
        ['entry_type' => 'abbreviation', 'title' => 'ETA', 'expansion' => 'Estimated time of arrival', 'body' => 'Include the time zone when sharing an ETA.'],
        ['entry_type' => 'abbreviation', 'title' => 'PPE', 'expansion' => 'Personal protective equipment'],
        ['entry_type' => 'reference', 'title' => 'Shift handover', 'body' => "Check current updates with the incoming team.\nRecord outstanding actions at handover."],
        ['entry_type' => 'abbreviation', 'title' => 'SOP', 'expansion' => 'Standard operating procedure', 'body' => 'Check Training → SOPs for the latest version.'],
    ] as $entry) {
        $repo->save(null, $entry, 1);
    }
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/assets/')) return false;
$userId = (int) ($_SERVER['HTTP_X_TEST_USER'] ?? 1);
$user = ['id' => $userId, 'username' => 'test-user', 'display_name' => 'Test User',
    'initials' => 'TU', 'position' => $userId === 1 ? 'Administrator' : 'ERC'];
$user += (new ERCHub\PermissionRepository($db))->flagsFor($user);

function hub_dossier(): ERCHub\DossierRepository { return $GLOBALS['repo']; }
function hub_url(string $path = '/'): string { return $path; }
function hub_path(): string { return $GLOBALS['path']; }
function hub_asset_url(string $asset): string { return '/assets/' . $asset; }
function hub_initials(array $user): string { return $user['initials']; }
function hub_avatar_style(array $user): string { return ''; }
function hub_flash(string $type, string $message): void {}
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_json(array $payload, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}
function hub_json_input(): array { return json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR); }
function hub_render(string $view, array $data, int $status = 200): never {
    http_response_code($status);
    extract($data, EXTR_SKIP);
    ob_start();
    require $GLOBALS['root'] . '/views/' . $view . '.php';
    $content = ob_get_clean();
    require $GLOBALS['root'] . '/views/layout.php';
    exit;
}

if (!ERCHub\PermissionRepository::allowsRankAccess($user, $path, $_GET)
    || !ERCHub\PermissionRepository::allowsRankWrite($user, $path, $method)) {
    hub_json(['ok' => false, 'error' => 'Module unavailable.'], 403);
}
if (str_starts_with($path, '/api/dossier')) {
    if ($method !== 'GET' && ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '') !== 'test-dossier-csrf') {
        hub_json(['ok' => false, 'error' => 'CSRF required.'], 419);
    }
    try {
        hub_dossier_api($path, $method, $user);
    } catch (InvalidArgumentException $error) {
        hub_json(['ok' => false, 'error' => $error->getMessage()], 422);
    }
}
$editor = new ERCHub\SiteEditorRepository($db);
$common = [
    'user' => $user,
    'siteEditorState' => $editor->state($user),
    'siteSettings' => [],
    'notificationSummary' => ['notifications' => [], 'unread' => 0],
    'sessionIdleMinutes' => 0,
    'csrfToken' => 'test-dossier-csrf',
];
if ($path === '/tools') {
    hub_render('tools', $common + [
        'pageTitle' => 'Tools', 'activePage' => 'tools', 'navigationModules' => $editor->navigationModulesFor('tools', $user),
    ]);
}
if ($path === '/tools/dossier') {
    hub_dossier_page($_GET, $user, $common);
}
hub_json(['ok' => true]);
