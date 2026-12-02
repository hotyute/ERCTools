<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/NotificationRepository.php';
require_once dirname(__DIR__) . '/src/TrainingRepository.php';

function trainingFixture(bool $withData = true, ?string $importPath = null): array
{
    $db = new class('sqlite::memory:') extends PDO {
        private function portable(string $sql): string
        {
            return str_replace(['INSERT IGNORE', ' FOR UPDATE', 'NOW()'], ['INSERT OR IGNORE', '', "datetime('now')"], $sql);
        }
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return parent::prepare($this->portable($query), $options);
        }
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            return $fetchMode === null ? parent::query($this->portable($query)) : parent::query($this->portable($query), $fetchMode, ...$fetchModeArgs);
        }
    };
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT, username TEXT, active INTEGER)');
    $db->exec("INSERT INTO users VALUES (1,'Administrator','admin',1),(2,'Reader','reader',1),
        (3,'Reader Two','reader2',1),(4,'Available Account','available',1),(5,'Inactive Reader','inactive',0),(6,'Another Account','another',1)");
    $db->exec('CREATE TABLE hub_training_items (id INTEGER PRIMARY KEY AUTOINCREMENT, legacy_key TEXT UNIQUE,
        category TEXT, title TEXT, url TEXT, edition TEXT, source_date TEXT, renewal_months INTEGER DEFAULT 0,
        active INTEGER DEFAULT 1, sort_order INTEGER DEFAULT 0)');
    $db->exec('CREATE TABLE hub_training_staff (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT,
        user_id INTEGER UNIQUE REFERENCES users(id) ON DELETE SET NULL, deleted_at TEXT, deleted_by_user_id INTEGER,
        archived_at TEXT, archived_by_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL)');
    $db->exec('CREATE TABLE hub_training_assignments (id INTEGER PRIMARY KEY AUTOINCREMENT,
        item_id INTEGER REFERENCES hub_training_items(id), user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
        staff_id INTEGER REFERENCES hub_training_staff(id), legacy_key TEXT UNIQUE, legacy_staff_name TEXT,
        due_on TEXT, active INTEGER DEFAULT 1, assigned_by_user_id INTEGER,
        UNIQUE(item_id,user_id), UNIQUE(item_id,staff_id))');
    $db->exec('CREATE TABLE hub_training_completions (id INTEGER PRIMARY KEY AUTOINCREMENT,
        assignment_id INTEGER REFERENCES hub_training_assignments(id) ON DELETE CASCADE,
        completed_on TEXT, source TEXT DEFAULT \'self\', recorded_by_user_id INTEGER, voided_at TEXT, voided_by_user_id INTEGER)');
    $db->exec('CREATE TABLE hub_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER, type TEXT, title TEXT, message TEXT, link_url TEXT, actor_user_id INTEGER)');
    if ($withData) {
        $db->exec("INSERT INTO hub_training_items (id,category,title,renewal_months,active,sort_order) VALUES
            (1,'General','First material',12,1,1),(2,'Posters','Second material',0,1,2),
            (3,'General','New material',0,1,3),(4,'Reports','Inactive material',0,0,4)");
        $db->exec("INSERT INTO hub_training_assignments (id,item_id,user_id,legacy_key,legacy_staff_name,due_on,active) VALUES
            (1,1,2,'historic:reader','Reader','2026-12-01',1),(2,2,2,NULL,NULL,'2027-01-01',0),
            (3,1,NULL,'historic:former','Former Staff',NULL,1),(4,1,5,NULL,NULL,NULL,1),
            (5,2,3,NULL,NULL,NULL,1)");
        $db->exec("INSERT INTO hub_training_completions (assignment_id,completed_on,source) VALUES
            (1,'2026-09-01','import'),(3,'2026-08-01','import')");
    }
    $repo = new ERCHub\TrainingRepository($db, new ERCHub\NotificationRepository($db), new DateTimeZone('Europe/London'), $importPath ?? __DIR__ . '/missing-training-import.json');
    return [$db, $repo, ['id' => 1, 'can_manage_training' => true, 'position' => 'Administrator']];
}

// Include from repository tests; render the real management view when executed.
if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    [$db, $repo, $user] = trainingFixture();
    $trainingData = $repo->adminOverview();
    $trainingData['staff'][] = ['id' => 99, 'name' => 'No Reading Yet', 'user_id' => null, 'account_name' => null,
        'account_active' => false, 'username' => null, 'assignment_count' => 0];
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function hub_url(string $path): string { return $path; }
    include dirname(__DIR__) . '/views/admin-training.php';
}
