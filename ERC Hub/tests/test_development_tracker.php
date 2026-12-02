<?php
declare(strict_types=1);
require __DIR__ . '/development-tracker-fixture.php';
require __DIR__ . '/development-tracker-cases.php';
developmentCases($db, $repo, $actors);

$before = (int) $db->query('SELECT COUNT(*) FROM hub_development_entries')->fetchColumn();
$revision = (int) $db->query("SELECT revision FROM hub_live_revisions WHERE channel='development-tracker'")->fetchColumn();
$db->exec("CREATE TRIGGER fail_dev_audit BEFORE INSERT ON hub_development_activity BEGIN SELECT RAISE(ABORT,'Audit failure'); END");
try { $repo->save(null, ['title'=>'Must Roll Back','description'=>'No partial writes.'], $actors[1]); throw new RuntimeException('Write unexpectedly succeeded.'); } catch (PDOException) {}
if ((int) $db->query('SELECT COUNT(*) FROM hub_development_entries')->fetchColumn() !== $before || (int) $db->query("SELECT revision FROM hub_live_revisions WHERE channel='development-tracker'")->fetchColumn() !== $revision) throw new RuntimeException('A failed history write was not atomic.');
echo "Atomic rollback passed.\n";

require dirname(__DIR__) . '/src/SiteEditorRepository.php';
$db->exec('CREATE TABLE hub_site_editor_settings(setting_key TEXT PRIMARY KEY,setting_json TEXT,updated_by_user_id INTEGER,updated_at TEXT)');
$site = new ERCHub\SiteEditorRepository($db);
if (!in_array('development-tracker', $site->navigation()['tools'], true)) throw new RuntimeException('Tracker navigation is missing.');
foreach ([1=>true,2=>true,3=>false,4=>true,5=>true,6=>true] as $id=>$expected) {
    $cards=array_column($site->navigationModulesFor('tools',$actors[$id]),'id');
    if (in_array('development-tracker',$cards,true)!==$expected) throw new RuntimeException('Tools discovery did not respect the tracker permission.');
}
foreach ([5=>false,6=>true] as $id=>$expected) {
    if (ERCHub\ObserverAccess::allows($actors[$id],'/api/development-tracker','POST')!==$expected) throw new RuntimeException('Observer route submission gate failed.');
    if (ERCHub\ObserverAccess::allows($actors[$id],'/api/development-tracker/1/status','POST')) throw new RuntimeException('Observer manager route was exposed.');
    if (!ERCHub\ObserverAccess::allows($actors[$id],'/api/live/revision','GET',['channel'=>'development-tracker'])) throw new RuntimeException('Observer tracker live channel is inaccessible.');
}
echo "Navigation discovery and Observer route gates passed.\n";
