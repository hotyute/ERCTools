<?php
function itFaultEditingCases(PDO $db, ERCHub\ITFaultRepository $repo): void {
    $live = $db->query("SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('hub_it_faults','hub_it_fault_events') AND COLUMN_NAME IN ('created_at','updated_at') ORDER BY TABLE_NAME,COLUMN_NAME")->fetchAll();
    $fixture = [];
    foreach (['hub_it_faults','hub_it_fault_events'] as $table) {
        $definition=$db->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];
        $fixture[$table]=array_values(array_filter(explode("\n",$definition),static fn($line)=>str_contains($line,'created_at') || str_contains($line,'updated_at')));
    }
    echo json_encode(['live_schema' => $live, 'temp_schema' => $fixture, 'clock' => $db->query('SELECT UTC_TIMESTAMP()')->fetchColumn()], JSON_THROW_ON_ERROR) . "\n";
}