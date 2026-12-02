#!/usr/bin/env php
<?php

declare(strict_types=1);

// Never runs as part of an ordinary deployment; the publisher must opt in.
if ($argc !== 2 || !in_array($argv[1], ['--inspect', '--dry-run', '--apply'], true)) {
    fwrite(STDERR, "Usage: import-rota-workbook.php --inspect|--dry-run|--apply\n");
    exit(64);
}

$root = dirname(__DIR__, 2);
require $root . '/src/Database.php';
$config = require '/etc/erc-hub/config.php';
$db = (new ERCHub\Database($config['database']))->pdo();
if ($argv[1] !== '--inspect') {
    require __DIR__ . '/RotaWorkbookImport.php';
    $path = $root . '/database/imports/rota-history-2026.json';
    if (!is_file($path) || is_link($path)) throw new RuntimeException('The reviewed private rota manifest is missing.');
    $manifest = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
    $result = (new RotaWorkbookImport($db))->run($manifest, $argv[1] === '--apply');
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
}
$db->exec('SET TRANSACTION READ ONLY');
$db->beginTransaction();
try {
    $relevantStaff = "(s.active = 1 OR EXISTS (SELECT 1 FROM rota_entries e WHERE e.staff_id = s.id
        AND e.shift_date >= '2026-01-01' AND e.shift_date < '2027-01-01')
        OR EXISTS (SELECT 1 FROM rota_cell_notes n WHERE n.staff_id = s.id
        AND n.shift_date >= '2026-01-01' AND n.shift_date < '2027-01-01'))";
    $snapshot = [
        'read_only' => true,
        'accounts' => $db->query('SELECT id, display_name, username FROM users ORDER BY id')->fetchAll(),
        'staff' => $db->query("SELECT s.id, s.user_id, s.display_name, s.team_label, s.active, s.is_temporary,
            u.display_name AS account_name, s.merged_into_staff_id
            FROM rota_staff s LEFT JOIN users u ON u.id = s.user_id
            WHERE $relevantStaff ORDER BY s.is_temporary, s.display_order, s.id")->fetchAll(),
        'assignments' => $db->query("SELECT a.id, a.staff_id, a.user_id, a.display_name, a.is_vacant,
            a.starts_on, a.ends_on FROM rota_staff_assignments a JOIN rota_staff s ON s.id = a.staff_id
            WHERE $relevantStaff AND a.starts_on < '2027-01-01'
            AND (a.ends_on IS NULL OR a.ends_on >= '2026-01-01') ORDER BY a.staff_id, a.starts_on, a.id")->fetchAll(),
        'shift_types' => $db->query('SELECT id, code, name, rota_effect, active, color, text_color FROM rota_shift_types ORDER BY sort_order, id')->fetchAll(),
        'monthly_entries' => $db->query("SELECT DATE_FORMAT(shift_date, '%Y-%m') AS month, COUNT(*) AS cells,
            COUNT(DISTINCT staff_id) AS people FROM rota_entries
            WHERE shift_date >= '2026-01-01' AND shift_date < '2027-01-01' GROUP BY month ORDER BY month")->fetchAll(),
        'monthly_text_notes' => $db->query("SELECT DATE_FORMAT(shift_date, '%Y-%m') AS month, COUNT(*) AS cells
            FROM rota_cell_notes WHERE shift_date >= '2026-01-01' AND shift_date < '2027-01-01'
            GROUP BY month ORDER BY month")->fetchAll(),
        'monthly_day_notes' => $db->query("SELECT DATE_FORMAT(shift_date, '%Y-%m') AS month, COUNT(*) AS cells
            FROM rota_day_notes WHERE shift_date >= '2026-01-01' AND shift_date < '2027-01-01'
            GROUP BY month ORDER BY month")->fetchAll(),
        'intentional_clears' => (int) $db->query("SELECT COUNT(*) FROM rota_audit_log
            WHERE shift_date >= '2026-01-01' AND shift_date < '2027-01-01'
            AND action IN ('cell_cleared', 'entry_cleared')")->fetchColumn(),
        'nat_position_existing_cells' => $db->query("SELECT e.staff_id, e.shift_date, t.code,
            e.display_code, e.note, e.confirmed, e.extra_duty, e.shift_swap, e.pattern_changed, e.updated_by_user_id
            FROM rota_entries e JOIN rota_shift_types t ON t.id = e.shift_type_id
            WHERE e.staff_id IN (221, 245) AND e.shift_date >= '2026-05-01' AND e.shift_date < '2026-07-01'
            ORDER BY e.staff_id, e.shift_date")->fetchAll(),
        'nat_position_cleared_cells' => $db->query("SELECT DISTINCT staff_id, shift_date
            FROM rota_audit_log WHERE staff_id IN (221, 245)
            AND shift_date >= '2026-05-01' AND shift_date < '2026-07-01'
            AND action IN ('cell_cleared', 'entry_cleared') ORDER BY staff_id, shift_date")->fetchAll(),
    ];
    $db->rollBack();
    echo json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    throw $error;
}
