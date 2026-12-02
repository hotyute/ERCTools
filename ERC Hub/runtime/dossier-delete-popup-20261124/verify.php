<?php
declare(strict_types=1);

putenv('ERC_HUB_CONFIG=/etc/erc-hub/config.php');
require '/var/www/erc/src/bootstrap.php';

$db = hub_db();
$db->query('EXPLAIN DELETE FROM hub_dossier_entries WHERE id = 0 AND version = 0');
$db->query("EXPLAIN DELETE FROM hub_dossier_entry_types WHERE type_key = '' AND version = 0");
$constraints = $db->query(
    "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_dossier_entries'
       AND CONSTRAINT_NAME IN ('fk_dossier_entry_type', 'fk_dossier_parent')
       AND DELETE_RULE IN ('RESTRICT', 'NO ACTION')"
)->fetchColumn();
if ((int) $constraints !== 2) {
    throw new RuntimeException('Dossier delete needs both dependency constraints.');
}
if (!method_exists(ERCHub\DossierRepository::class, 'deleteEntry') || !method_exists(ERCHub\DossierRepository::class, 'deleteType')) {
    throw new RuntimeException('Dossier delete methods did not load.');
}
echo "Live Dossier delete privileges, nested-entry constraints and type dependencies verified.\n";
