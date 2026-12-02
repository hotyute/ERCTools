<?php

declare(strict_types=1);

function dailyTaskClasses(string $root): void
{
    require_once $root . '/src/PermissionRepository.php';
    require_once $root . '/src/EmployeeShiftRepository.php';
    require_once $root . '/src/RotaRepository.php';
    require_once $root . '/src/LiveUpdateRepository.php';
    require_once $root . '/src/DailyTaskRepository.php';
}

function dailyTaskSqlite(string $file = ':memory:'): PDO
{
    $driver = class_exists(Pdo\Sqlite::class) ? Pdo\Sqlite::class : PDO::class;
    return new $driver('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function dailyTaskContext(PDO $db): array
{
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    if ($db instanceof Pdo\Sqlite) {
        $db->createFunction('DATE_FORMAT', static fn ($date, $format) => $date, 2);
        $db->createFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'), 0);
    } elseif ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $db->sqliteCreateFunction('DATE_FORMAT', static fn ($date, $format) => $date, 2);
        $db->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'), 0);
    }
    $permissions = new ERCHub\PermissionRepository($db);
    $actors = [];
    foreach ($db->query('SELECT * FROM users ORDER BY id')->fetchAll() as $actor) {
        $actors[(int) $actor['id']] = $actor + $permissions->flagsFor($actor);
    }
    $timezone = 'Europe/London';
    $today = new DateTimeImmutable('today', new DateTimeZone($timezone));
    return [
        'repo' => new ERCHub\DailyTaskRepository($db, new ERCHub\RotaRepository($db, $timezone), $timezone),
        'actors' => $actors,
        'today' => $today->format('Y-m-d'),
        'tomorrow' => $today->modify('+1 day')->format('Y-m-d'),
    ];
}

function seedDailyTaskFixture(PDO $db, string $root): void
{
    $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $create = $mysql ? 'CREATE TEMPORARY TABLE ' : 'CREATE TABLE ';
    $tables = [
        'users' => 'id INTEGER PRIMARY KEY, display_name VARCHAR(100), position VARCHAR(40), active INTEGER',
        'hub_position_capabilities' => 'position_name VARCHAR(40), capability VARCHAR(100)',
        'hub_user_capabilities' => 'user_id INTEGER, capability VARCHAR(100), effect VARCHAR(12)',
        'hub_employee_shifts' => 'user_id INTEGER PRIMARY KEY, shift_code VARCHAR(8) NOT NULL',
        'hub_site_editor_settings' => 'setting_key VARCHAR(100) PRIMARY KEY, setting_json TEXT, updated_by_user_id INTEGER, updated_at DATETIME',
        'hub_portal_settings' => 'setting_key VARCHAR(100) PRIMARY KEY, setting_value VARCHAR(100)',
        'hub_site_content_overrides' => 'content_key VARCHAR(120) PRIMARY KEY, content_value TEXT, updated_by_user_id INTEGER, updated_at DATETIME',
        'hub_live_revisions' => 'channel VARCHAR(40) PRIMARY KEY, revision INTEGER NOT NULL DEFAULT 0, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'hub_notifications' => ($mysql ? 'id BIGINT PRIMARY KEY AUTO_INCREMENT' : 'id INTEGER PRIMARY KEY AUTOINCREMENT') . ',
            user_id INTEGER NOT NULL, type VARCHAR(40) NOT NULL, title VARCHAR(180) NOT NULL, message VARCHAR(1000) NOT NULL,
            link_url VARCHAR(500), is_read INTEGER NOT NULL DEFAULT 0, read_at DATETIME, actor_user_id INTEGER,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'rota_audit_log' => 'id INTEGER PRIMARY KEY',
        'rota_staff' => 'id INTEGER PRIMARY KEY, user_id INTEGER NULL, active INTEGER, is_temporary INTEGER,
            merged_into_staff_id INTEGER NULL, display_order INTEGER',
        'rota_staff_assignments' => 'id INTEGER PRIMARY KEY, staff_id INTEGER, user_id INTEGER NULL,
            display_name VARCHAR(120), team_label VARCHAR(40), is_vacant INTEGER, starts_on DATE, ends_on DATE NULL',
        'rota_shift_types' => 'id INTEGER PRIMARY KEY, code VARCHAR(12), name VARCHAR(80), rota_effect VARCHAR(20),
            sort_order INTEGER, active INTEGER, color CHAR(7) NOT NULL, text_color CHAR(7) NOT NULL',
        'rota_entries' => ($mysql ? 'id INTEGER PRIMARY KEY AUTO_INCREMENT' : 'id INTEGER PRIMARY KEY AUTOINCREMENT') . ',
            staff_id INTEGER, shift_date DATE, shift_type_id INTEGER, display_code VARCHAR(12),
            work_start_time TIME, work_end_time TIME, pending_confirmation INTEGER NOT NULL DEFAULT 0, note VARCHAR(500),
            UNIQUE (staff_id, shift_date)',
        'rota_months' => 'month_start DATE PRIMARY KEY, status VARCHAR(16)',
        'hub_leave_rota_changes' => 'staff_id INTEGER, leave_date DATE, leave_request_id INTEGER, previous_entry_json TEXT,
            applied_entry_id INTEGER, restored_at DATETIME',
    ];
    foreach ($tables as $table => $columns) {
        $db->exec($create . $table . '(' . $columns . ')' . ($mysql ? ' ENGINE=InnoDB' : ''));
    }
    $migration = file_get_contents($root . '/database/migrations/20261108-daily-tasks.sql');
    if (!$mysql) {
        $migration = preg_replace('/^    UNIQUE KEY uq_daily_task_occurrence[^\r\n]+\R/m', '', $migration);
        // SQLite declares the final type up front because it cannot modify the column.
        $migration = preg_replace('/shift_type_id SMALLINT UNSIGNED NOT NULL,/', 'shift_type_id SMALLINT UNSIGNED NULL,', $migration, 1);
        $migration = str_replace(
            ['staff_id BIGINT UNSIGNED NOT NULL', 'assignee_user_id BIGINT UNSIGNED NOT NULL', 'assignee_name VARCHAR(255) NOT NULL'],
            ['staff_id BIGINT UNSIGNED NULL', 'assignee_user_id BIGINT UNSIGNED NULL', 'assignee_name VARCHAR(255) NULL'],
            $migration
        );
    }
    $migration .= "\n" . file_get_contents($root . '/database/migrations/20261108-daily-task-schedules.sql')
        . "\n" . file_get_contents($root . '/database/migrations/20261108-daily-task-revisions.sql')
        . "\n" . file_get_contents($root . '/database/migrations/20261108-daily-task-assignment-requests.sql');
    if ($mysql) {
        $migration .= "\n" . file_get_contents($root . '/database/migrations/20261110-daily-task-shift-types.sql')
            . "\n" . file_get_contents($root . '/database/migrations/20261111-daily-task-shared-shifts.sql');
        $migration = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $migration);
        $migration = preg_replace('/,\s*CONSTRAINT fk_daily_task_rule[^\r\n]+/', '', $migration);
    } else {
        $migration = preg_replace('/^    INDEX [^\r\n]+\R/m', '', $migration);
        $migration = preg_replace('/UNIQUE KEY \w+ /', 'UNIQUE ', $migration);
        $migration = str_replace('BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', $migration);
        $migration = preg_replace('/\b(BIGINT|SMALLINT|INT) UNSIGNED\b/', 'INTEGER', $migration);
        $migration = preg_replace('/\) ENGINE=[^;]+;/', ');', $migration);
        $migration = preg_replace('/,\s*\);/', "\n);", $migration);
        $migration = str_replace('ADD COLUMN IF NOT EXISTS', 'ADD COLUMN', $migration);
        $migration = preg_replace('/,\s+ADD COLUMN previous_ends_on/', ";\nALTER TABLE hub_daily_task_rules ADD COLUMN previous_ends_on", $migration);
        $migration .= <<<'SQL'

ALTER TABLE hub_daily_tasks ADD COLUMN completed_by_user_id INTEGER NULL;
ALTER TABLE hub_daily_tasks ADD COLUMN completed_by_name VARCHAR(255) NULL;
ALTER TABLE hub_daily_tasks ADD COLUMN shared_shift_type_id INTEGER
    GENERATED ALWAYS AS (CASE WHEN assignee_user_id IS NULL THEN shift_type_id END) VIRTUAL;
CREATE UNIQUE INDEX uq_daily_task_shared_occurrence ON hub_daily_tasks (rule_id, shift_date, shared_shift_type_id);
SQL;
    }
    $skipMigration = file_get_contents($root . '/database/migrations/20261115-daily-task-skips.sql');
    if (!$mysql) {
        $skipMigration = preg_replace('/,\s+ADD COLUMN IF NOT EXISTS /', ";\nALTER TABLE hub_daily_tasks ADD COLUMN ", $skipMigration);
        $skipMigration = str_replace('ADD COLUMN IF NOT EXISTS', 'ADD COLUMN', $skipMigration);
    }
    $migration .= "\n" . $skipMigration;
    $linkMigration = file_get_contents($root . '/database/migrations/20261117-daily-task-links.sql');
    $migration .= "\n" . ($mysql ? $linkMigration : str_replace('ADD COLUMN IF NOT EXISTS', 'ADD COLUMN', $linkMigration));
    $formatMigration = file_get_contents($root . '/database/migrations/20261117-daily-task-instructions-formatting.sql');
    $migration .= "\n" . ($mysql ? $formatMigration : str_replace('ADD COLUMN IF NOT EXISTS', 'ADD COLUMN', $formatMigration));
    $discrepancyMigration = file_get_contents($root . '/database/migrations/20261119-daily-task-discrepancies.sql');
    if ($mysql) {
        $discrepancyMigration = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $discrepancyMigration);
        $discrepancyMigration = preg_replace('/,\s*CONSTRAINT fk_daily_task_discrepancy_task[^\r\n]+/', '', $discrepancyMigration);
    } else {
        $discrepancyMigration = preg_replace('/\b(BIGINT|INT) UNSIGNED\b/', 'INTEGER', $discrepancyMigration);
        $discrepancyMigration = preg_replace('/\) ENGINE=[^;]+;/', ');', $discrepancyMigration);
    }
    $migration .= "\n" . $discrepancyMigration;
    $shiftTypeMigration = file_get_contents($root . '/database/migrations/20261119-rota-day-shift-types.sql');
    $migration .= "\n" . ($mysql ? $shiftTypeMigration : str_replace('ADD COLUMN IF NOT EXISTS', 'ADD COLUMN', $shiftTypeMigration));
    if ($mysql) {
        $migration .= "\n" . str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE',
            file_get_contents($root . '/database/migrations/20261126-daily-task-shift-blocks.sql'));
    } else {
        $migration .= <<<'SQL'

CREATE TABLE rota_planned_shift_cells (staff_id INTEGER, shift_date DATE, shift_type_id INTEGER, work_shift_type VARCHAR(8),
    PRIMARY KEY (staff_id, shift_date));
ALTER TABLE hub_daily_tasks ADD COLUMN block_key CHAR(64) NULL;
ALTER TABLE hub_daily_tasks ADD COLUMN block_starts_on DATE NULL;
ALTER TABLE hub_daily_tasks ADD COLUMN block_ends_on DATE NULL;
ALTER TABLE hub_daily_tasks ADD COLUMN regular_rule_id INTEGER GENERATED ALWAYS AS (CASE WHEN block_ends_on IS NULL THEN rule_id END) VIRTUAL;
DROP INDEX uq_daily_task_shared_occurrence;
CREATE UNIQUE INDEX uq_daily_task_block ON hub_daily_tasks (block_key);
CREATE UNIQUE INDEX uq_daily_task_occurrence ON hub_daily_tasks (regular_rule_id, staff_id, shift_date, assignee_user_id);
CREATE UNIQUE INDEX uq_daily_task_shared_occurrence ON hub_daily_tasks (regular_rule_id, shift_date, shared_shift_type_id);
SQL;
    }
    foreach (explode(';', $migration) as $statement) {
        if (trim($statement) !== '') {
            $db->exec($statement);
        }
    }

    $db->exec("INSERT INTO users VALUES
        (1,'Administrator','Administrator',1),(2,'Alice','ERC',1),(3,'Bob','ERC',1),
        (4,'Supervisor with Power','Supervisor',1),(5,'Manager','Manager',1),
        (6,'Observer','Observer',1),(7,'Inactive Employee','ERC',0)");
    $db->exec("INSERT INTO hub_user_capabilities VALUES (4,'manage_daily_tasks','grant')");
    $db->exec("INSERT INTO hub_employee_shifts VALUES (2,'office'),(3,'shift')");
    $db->exec("INSERT INTO rota_shift_types VALUES
        (1,'D','Day Shift','day',10,1,'#F4D35E','#5F4700'),
        (2,'N','Night Shift','night',20,1,'#EF6461','#742927'),
        (3,'L','Leave','leave',30,1,'#667085','#FFFFFF')");
    $db->exec('INSERT INTO rota_staff VALUES
        (10,3,1,0,NULL,10),(11,3,1,0,NULL,20),(12,2,1,0,NULL,30),
        (13,NULL,1,0,NULL,40),(14,NULL,1,1,NULL,50),(15,7,1,0,NULL,60)');

    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/London'));
    $yesterday = $today->modify('-1 day')->format('Y-m-d');
    $date = $today->format('Y-m-d');
    $occupants = $db->prepare('INSERT INTO rota_staff_assignments VALUES (?,?,?,?,?,?,?,?)');
    $occupants->execute([1, 10, 3, 'Bob', 'Team', 0, '2025-01-01', $yesterday]);
    $occupants->execute([2, 10, 2, 'Alice', 'Team', 0, $date, null]);
    $occupants->execute([3, 11, 3, 'Bob', 'Team', 0, '2025-01-01', null]);
    $occupants->execute([4, 12, 2, 'Alice', 'Team', 0, '2025-01-01', null]);
    $occupants->execute([5, 13, null, 'Vacant', 'Team', 1, '2025-01-01', null]);
    $occupants->execute([6, 14, null, 'Unlinked Cover', 'Temporary cover', 0, '2025-01-01', null]);
    $occupants->execute([7, 15, 7, 'Inactive Employee', 'Team', 0, '2025-01-01', null]);
    $entry = $db->prepare('INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code) VALUES (?,?,?,?)');
    foreach ([$date, $today->modify('+1 day')->format('Y-m-d')] as $day) {
        foreach ([[10,1,'D/CS'],[11,2,'N'],[12,3,'L'],[13,1,'D'],[14,2,'N'],[15,1,'D']] as [$slot,$type,$code]) {
            $entry->execute([$slot, $day, $type, $code]);
        }
    }
    $entry->execute([10, $yesterday, 1, 'D']);
}
