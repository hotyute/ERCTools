<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/PermissionRepository.php';
require_once dirname(__DIR__) . '/src/DevelopmentTrackerRepository.php';
require_once dirname(__DIR__) . '/src/NotificationRepository.php';

$db = new class(getenv('ERC_DEV_TEST_DB') ? 'sqlite:' . getenv('ERC_DEV_TEST_DB') : 'sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn()) {
    $db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, position TEXT, active INTEGER DEFAULT 1);
        INSERT INTO users(id,username,display_name,position) VALUES(1,'sam','Sam','Administrator'),(2,'office','Office Manager','Manager'),(3,'staff','Colleague','ERC'),(4,'dev','Tracker Manager','Manager'),(5,'observer','Observer','Observer'),(6,'writer','Observer Writer','Observer');
        CREATE TABLE hub_position_capabilities(position_name TEXT,capability TEXT);
        CREATE TABLE hub_user_capabilities(user_id INTEGER,capability TEXT,effect TEXT);
        INSERT INTO hub_user_capabilities VALUES(2,'submit_development_requests','grant'),(4,'manage_development_tracker','grant');
        CREATE TABLE hub_observer_module_access(user_id INTEGER,module_key TEXT);
        INSERT INTO hub_observer_module_access VALUES(5,'development_tracker'),(6,'development_tracker'),(6,'write:development_tracker');
        CREATE TABLE hub_live_revisions(channel TEXT PRIMARY KEY,revision INTEGER DEFAULT 0,updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
        INSERT INTO hub_live_revisions(channel,revision) VALUES('development-tracker',0);
        CREATE TABLE hub_notifications(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,type TEXT,title TEXT,message TEXT,link_url TEXT,actor_user_id INTEGER,is_read INTEGER DEFAULT 0,created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $schema = file_get_contents(dirname(__DIR__) . '/database/migrations/20261027-development-tracker.sql');
    preg_match_all('/CREATE TABLE IF NOT EXISTS (hub_development_\w+) \(\n(.*?)\n\) ENGINE=/s', $schema, $tables, PREG_SET_ORDER);
    foreach ($tables as $table) {
        $columns = [];
        foreach (explode("\n", $table[2]) as $line) {
            $line = trim($line, " \t\r\n,");
            if (preg_match('/^(?:INDEX|CONSTRAINT)/', $line)) continue;
            $columns[] = str_starts_with($line, 'id ') ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : preg_replace('/ ON UPDATE CURRENT_TIMESTAMP| UNSIGNED/', '', $line);
        }
        $db->exec('CREATE TABLE ' . $table[1] . '(' . implode(',', $columns) . ')');
    }
}
$permissions = new ERCHub\PermissionRepository($db);
$actors = [];
foreach ($db->query('SELECT * FROM users')->fetchAll() as $actor) {
    if ((int) $actor['id'] >= 5) {
        $actor['observer_modules'] = ['development_tracker'];
        $actor['observer_write_modules'] = (int) $actor['id'] === 6 ? ['development_tracker'] : [];
    }
    $actors[(int) $actor['id']] = $actor + $permissions->flagsFor($actor);
}
$repo = new ERCHub\DevelopmentTrackerRepository($db, new ERCHub\NotificationRepository($db));
if (getenv('ERC_DEV_SEED') === '1' && !(int) $db->query('SELECT COUNT(*) FROM hub_development_entries')->fetchColumn()) {
    $repo->save(null, ['title' => 'Keep Shift Notes Clear on Small Screens', 'description' => "Long shift notes are difficult to read on a phone.\nKeep the code visible and give the notes a clearer place in the popup.", 'product' => 'hub', 'kind' => 'bug', 'priority' => 'high', 'affected_area' => 'Rota / Shift Details', 'expected_result' => 'Clear, readable shift notes on desktop and mobile.', 'checklist' => [['text' => 'Reproduce on a narrow screen'], ['text' => 'Check badge placement'], ['text' => 'Verify desktop and mobile']]], $actors[2]);
    $repo->save(null, ['title' => 'Remember the Last Tool Opened', 'description' => 'When reopening ERC Tools, return to the last tool instead of starting from the home screen.', 'product' => 'erc_tools', 'kind' => 'feature', 'status' => 'planned', 'assigned_to_user_id' => 1, 'checklist' => [['text' => 'Save the selected tool'], ['text' => 'Restore it on startup']]], $actors[1]);
    $repo->save(null, ['title' => 'A More Compact Country Assignment View', 'description' => 'Reduce the extra spacing so more assignments fit on the screen.', 'kind' => 'tweak', 'status' => 'ready', 'assigned_to_user_id' => 4], $actors[1]);
}
