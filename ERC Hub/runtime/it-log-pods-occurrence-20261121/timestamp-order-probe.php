<?php
function itFaultEditingCases(PDO $db, ERCHub\ITFaultRepository $repo): void {
    $db->exec("INSERT INTO hub_it_faults (title,description) VALUES('Unmigrated synthetic test','Check UTC timestamp defaults')");
    $db->exec("INSERT INTO hub_it_fault_events (fault_id,event_type,message) VALUES(1,'created','Synthetic test')");
    $before=$db->query('SELECT created_at,updated_at FROM hub_it_faults WHERE id=1')->fetch();
    $db->exec("ALTER TABLE hub_it_faults ADD COLUMN IF NOT EXISTS occurred_at DATETIME NULL");
    $db->exec("INSERT INTO hub_it_faults (title,description) VALUES('Migrated synthetic test','Check UTC timestamp defaults')");
    $after=$db->query('SELECT created_at,updated_at FROM hub_it_faults WHERE id=2')->fetch();
    echo json_encode(['before'=>$before,'after'=>$after,'event_clock'=>$db->query('SELECT created_at FROM hub_it_fault_events')->fetchColumn()],JSON_THROW_ON_ERROR) . "\n";
}