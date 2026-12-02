<?php
declare(strict_types=1);
require __DIR__.'/trip-data-fixture.php';
use ERCHub\SenTrypTripDataRepository as Directory;
use ERCHub\ObserverAccess;
function check(bool $ok,string $message):void {if(!$ok) throw new RuntimeException($message);}
function rejects(callable $action):void {try{$action();}catch(InvalidArgumentException){return;}throw new RuntimeException('Expected access/validation rejection.');}
$data=$repo->overview($admin);
check($data['total']===653,'All workbook entries must import.');
check($data['counts']===['hotels'=>258,'agents'=>42,'travel'=>197,'coaches'=>138,'experts'=>16,'venues'=>2],'Every section must reconcile.');
check((int)$db->query('SELECT COUNT(*) FROM hub_sentryp_trip_data_events')->fetchColumn()===653,'Every imported record needs provenance history.');
$venue=array_values(array_filter($data['entries'],fn($entry)=>$entry['category']==='venues'))[0];
check(count($venue['warnings'])===1,'Numeric source phone warning must remain visible.');
$manifest=json_decode(file_get_contents($import),true,64,JSON_THROW_ON_ERROR);
foreach($manifest['records'] as $source) {
    $query=$db->prepare('SELECT * FROM hub_sentryp_trip_data_entries WHERE source_key=?');$query->execute([$source['source_key']]);$stored=$query->fetch();
    check(json_decode($stored['source_values_json'],true)===$source['source_values'],'Original workbook values must survive verbatim.');
    check($stored['details']===$source['details'],'Full text must not be truncated.');
}
check(!$repo->overview($reader)['can_write'] && !$repo->overview($observer)['can_write'],'Browse access must not imply write access.');
check($repo->overview($writer)['can_write'] && !$repo->overview($writer)['can_manage'],'Write access can edit but not delete.');
check(ObserverAccess::allows($observer,'/api/sentryp-trip-data/1','GET'),'Observer module grant includes details.');
rejects(fn()=>$repo->overview(['id'=>4,'position'=>'Observer']));
$observer['observer_write_modules']=['sentryp_trip_data'];
check(Directory::canWrite($observer) && !Directory::canManage($observer),'Observer write grant remains bounded.');
check(!ObserverAccess::allows($observer,'/api/sentryp-trip-data/1/archive','POST'),'Observers cannot delete.');
rejects(fn()=>$repo->overview(array_replace($reader,['disabled_modules'=>['sentryp_trip_data']])));
$payload=['category'=>'hotels','label'=>'New Test Hotel','details'=>'Contact: reception','country'=>'UK','website'=>'https://example.com/'];
rejects(fn()=>$repo->save(null,$payload,$reader));
$new=$repo->save(null,$payload,$writer);
check($new['version']===1,'New entries start at version one.');
$new=$repo->save($new['id'],$payload+['version'=>1],$writer);
check($new['version']===1 && count($repo->detail($new['id'],$admin)['history'])===1,'No-op saves must not pollute history.');
$payload['details']='New phone +44 1234';
$new=$repo->save($new['id'],$payload+['version'=>1],$writer);
check($new['version']===2 && $new['details']===$payload['details'],'Writer can edit shared entries.');
rejects(fn()=>$repo->save($new['id'],$payload+['version'=>1],$writer));
rejects(fn()=>$repo->archive($new['id'],['version'=>2],$writer));
$new=$repo->archive($new['id'],['version'=>2],$admin);
check($new['deleted_at']!==null && count($repo->overview($admin,true)['entries'])===1,'Deleted entries need a recoverable management view.');
rejects(fn()=>$repo->detail($new['id'],$reader));
rejects(fn()=>$repo->save($new['id'],$payload+['version'=>3],$admin));
rejects(fn()=>$repo->archive($new['id'],['version'=>2],$admin,true));
$new=$repo->archive($new['id'],['version'=>3],$admin,true);
check($new['version']===4 && $new['deleted_at']===null,'Restore must restore visibility.');
check(array_column($repo->detail($new['id'],$admin)['history'],'action')===['restored','deleted','edited','created'],'History records each meaningful change.');
foreach(['javascript:alert(1)','https://user:pass@example.com/'] as $url) rejects(fn()=>$repo->save(null,array_replace($payload,['website'=>$url]),$writer));
rejects(fn()=>$repo->save(null,array_replace($payload,['label'=>['bad']]),$writer));
$db->exec("CREATE TRIGGER fail_trip_history BEFORE INSERT ON hub_sentryp_trip_data_events BEGIN SELECT RAISE(ABORT,'history unavailable'); END");
try{$repo->save(null,$payload,$writer);throw new LogicException('Expected audit failure.');}catch(PDOException){}
check($repo->overview($admin)['total']===654,'A failed audit must roll back its entry.');
$db->exec('DROP TRIGGER fail_trip_history');
$imported=$data['entries'][0];
$changed=$repo->save($imported['id'],array_replace($imported,['label'=>'Manually Updated']),$writer);
$repo->archive($changed['id'],['version'=>$changed['version']],$admin);
$db->exec('DELETE FROM hub_portal_settings');
(new Directory($db,$import))->seed();
$persisted=$repo->detail($changed['id'],$admin)['entry'];
check($persisted['label']==='Manually Updated' && $persisted['deleted_at']!==null,'Re-running an import cannot overwrite edits or restore deletions.');
check((int)$db->query('SELECT COUNT(*) FROM hub_sentryp_trip_data_entries')->fetchColumn()===654,'Import must not duplicate records.');
$db->exec("DELETE FROM hub_user_capabilities WHERE user_id=2");
foreach (['off'=>'off_sentryp_trip_data','read'=>'read_sentryp_trip_data','write'=>'write_sentryp_trip_data','manage'=>'manage_sentryp_trip_data'] as $level=>$capability) {
    $db->exec('DELETE FROM hub_position_capabilities');
    $db->prepare('INSERT INTO hub_position_capabilities VALUES (?,?)')->execute(['ERC',$capability]);
    $identity=['id'=>2,'position'=>'ERC']; $actor=$identity+$powers->flagsFor($identity);
    check(ERCHub\PermissionRepository::allowsRankAccess($actor,'/tools/sentryp/trip-data')===($level!=='off'),'Rank access level must control the page.');
    check(Directory::canWrite($actor)===in_array($level,['write','manage'],true),'Read/Write distinction must apply to the repository.');
    check(Directory::canManage($actor)===($level==='manage'),'Only Manage includes deletion.');
}
echo "Trip Data: 653 imported records, permissions, CRUD, history, concurrency and rollback passed.\n";
