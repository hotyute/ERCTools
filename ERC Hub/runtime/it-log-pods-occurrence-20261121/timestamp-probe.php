<?php
function itFaultEditingCases(PDO $db, ERCHub\ITFaultRepository $repo): void {
    $db->exec("INSERT INTO hub_it_faults (title,description) VALUES('Without prepared statement','Synthetic smoke test only')");
    $db->prepare("INSERT INTO hub_it_faults (title,description) VALUES(?,?)")->execute(['With prepared statement','Synthetic smoke test only']);
    $db->beginTransaction();
    $db->prepare("INSERT INTO hub_it_faults (title,description,occurred_at) VALUES(?,?,?)")->execute(['Occurrence with transaction','Synthetic smoke test only','2026-07-13 14:36:00']);
    $db->commit();
    $db->exec("INSERT INTO hub_it_faults (title,description,created_at,updated_at) VALUES('Explicit UTC_TIMESTAMP','Synthetic smoke test only',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    echo json_encode($db->query('SELECT title,created_at,updated_at,occurred_at FROM hub_it_faults ORDER BY id')->fetchAll(),JSON_THROW_ON_ERROR) . "\n";
}