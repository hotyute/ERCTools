<?php
declare(strict_types=1);
if($argc!==2 || $argv[1]!=='--read-only') throw new RuntimeException('Use --read-only.');
require '/var/www/erc/src/Database.php';
$config=require '/etc/erc-hub/config.php';
$db=(new ERCHub\Database($config['database']))->pdo();
$db->exec('SET TRANSACTION READ ONLY');$db->beginTransaction();
try {
    $scope="shift_date >= '2025-01-01' AND shift_date < '2026-05-01'";
    $snapshot=[
        'read_only'=>true,
        'accounts'=>$db->query('SELECT id,username,display_name,position,active FROM users ORDER BY id')->fetchAll(),
        'staff'=>$db->query('SELECT * FROM rota_staff ORDER BY id')->fetchAll(),
        'assignments'=>$db->query('SELECT * FROM rota_staff_assignments ORDER BY staff_id,starts_on,id')->fetchAll(),
        'shift_types'=>$db->query('SELECT * FROM rota_shift_types ORDER BY sort_order,id')->fetchAll(),
        'entries'=>$db->query("SELECT e.*,t.code AS type_code FROM rota_entries e JOIN rota_shift_types t ON t.id=e.shift_type_id WHERE $scope ORDER BY e.staff_id,e.shift_date")->fetchAll(),
        'text_notes'=>$db->query("SELECT * FROM rota_cell_notes WHERE $scope ORDER BY staff_id,shift_date")->fetchAll(),
        'day_notes'=>$db->query("SELECT * FROM rota_day_notes WHERE shift_date <= '2026-04-30' AND COALESCE(note_ends_on,shift_date)>='2025-01-01' ORDER BY shift_date")->fetchAll(),
        'supplementary_day_notes'=>$db->query("SELECT * FROM rota_supplementary_day_notes WHERE $scope ORDER BY row_id,shift_date")->fetchAll(),
        'audit'=>$db->query("SELECT * FROM rota_audit_log WHERE $scope ORDER BY id")->fetchAll(),
        'import_markers'=>$db->query("SELECT setting_key,setting_value FROM hub_portal_settings WHERE setting_key LIKE 'rota_workbook%' OR setting_key LIKE 'rota_history%'")->fetchAll(),
    ];
    $db->rollBack();echo json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
} catch(Throwable $error) {if($db->inTransaction())$db->rollBack();throw $error;}
