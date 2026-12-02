<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/NotificationRepository.php';
require dirname(__DIR__).'/src/CallLogRepository.php';
require dirname(__DIR__).'/src/ITFaultRepository.php';
require dirname(__DIR__).'/src/ReportPdf.php';
set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{if(!(error_reporting()&$severity))return false;throw new RuntimeException("$message at $file:$line");});

use ERCHub\OperationalLogSelection;
$db=new class('sqlite::memory:') extends PDO {
    public function prepare(string $query,array $options=[]):PDOStatement|false {return parent::prepare(str_replace(' FOR UPDATE','',$query),$options);}
};
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
@$db->sqliteCreateFunction('FIELD',static fn($value,...$choices):int=>($index=array_search($value,$choices,true))===false?0:$index+1,-1);
@$db->sqliteCreateFunction('UTC_TIMESTAMP',static fn():string=>'2026-10-20 15:00:00',0);
@$db->sqliteCreateFunction('DATE_FORMAT',static function($value,$format):?string {if($value===null)return null;return (new DateTimeImmutable($value,new DateTimeZone('UTC')))->format(strtr($format,['%Y'=>'Y','%m'=>'m','%d'=>'d','%H'=>'H','%i'=>'i','%s'=>'s','T'=>'\\T','Z'=>'\\Z']));},2);
@$db->sqliteCreateFunction('IF',static fn($condition,$yes,$no)=>$condition?$yes:$no,3);
$db->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,username TEXT,display_name TEXT,initials TEXT,avatar_colour TEXT,position TEXT,active INTEGER)');
$db->exec("INSERT INTO users VALUES(1,'admin','Admin','','','Administrator',1),(2,'staff','Colleague','','','ERC',1),(3,'other','Other','','','ERC',1),(4,'observer','Observer','','','Observer',1)");
$schema=file_get_contents(dirname(__DIR__).'/database/schema.sql');
$wanted=['hub_call_logs','hub_call_log_events','hub_it_faults','hub_it_fault_events','hub_call_log_categories','hub_call_log_priorities','hub_notifications','hub_portal_settings','hub_position_capabilities','hub_user_capabilities'];
preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+) \(\n(.*?)\n\) ENGINE=/s',$schema,$tables,PREG_SET_ORDER);
foreach($tables as $table){
    if(!in_array($table[1],$wanted,true))continue;$columns=[];
    foreach(explode("\n",$table[2]) as $line){
        $line=trim($line," \t\r\n,");if(!$line||preg_match('/^(?:INDEX|UNIQUE|CONSTRAINT|PRIMARY KEY)/',$line))continue;
        $line=str_starts_with($line,'id ')?'id INTEGER PRIMARY KEY AUTOINCREMENT':preg_replace('/ UNSIGNED| AUTO_INCREMENT| ON UPDATE CURRENT_TIMESTAMP/','',$line);
        $columns[]=$line;
    }
    $db->exec('CREATE TABLE '.$table[1].'('.implode(',',$columns).')');
}
preg_match_all('/ALTER TABLE (\w+)\s+ADD COLUMN IF NOT EXISTS (\w+) ([^\n,;]+)/',$schema,$added,PREG_SET_ORDER);
foreach($added as $column){
    if(!in_array($column[1],$wanted,true))continue;
    $existing=array_column($db->query('PRAGMA table_info('.$column[1].')')->fetchAll(),'name');
    if(in_array($column[2],$existing,true))continue;
    $definition=preg_replace('/\s+AFTER\s+\w+|\s+FIRST\b|\bUNSIGNED\b/','',$column[3]);
    $db->exec('ALTER TABLE '.$column[1].' ADD COLUMN '.$column[2].' '.$definition);
}
$db->exec("INSERT INTO hub_portal_settings(setting_key,setting_value) VALUES('call_log_2025_import_v1','complete:1322')");
$db->exec("INSERT INTO hub_call_log_categories(id,name,colour,active,display_order) VALUES(1,'Admin','#8067A5',1,0)");
$db->exec("INSERT INTO hub_call_log_priorities(code,name,colour,behaviour,active,display_order) VALUES('normal','Normal','#607D98','standard',1,0),('urgent','Urgent','#cc3333','urgent',1,1)");
for($id=1;$id<=3;$id++){
    $db->prepare("INSERT INTO hub_call_logs(id,received_at,caller_name,caller_number,category,subject,created_by_user_id,status,follow_up_at) VALUES(?,'2026-10-02 12:00:00','Caller','020 0000 0000','Admin','A call subject',?,'open',NULL)")->execute([$id,$id===3?3:2]);
    $db->prepare("INSERT INTO hub_it_faults(id,title,description,category,status,reporter_user_id,created_at) VALUES(?,'A network issue','A detailed description','Issue','open',?,'2026-10-02 12:00:00')")->execute([$id,$id===3?3:2]);
}
$notifications=new ERCHub\NotificationRepository($db);
$calls=new ERCHub\CallLogRepository($db,$notifications);
$faults=new ERCHub\ITFaultRepository($db,$notifications);
$admin=['id'=>1,'position'=>'Administrator','can_manage_calls'=>true,'can_manage_it_faults'=>true];
$staff=['id'=>2,'position'=>'ERC'];$observer=['id'=>4,'position'=>'Observer','can_manage_calls'=>true,'can_manage_it_faults'=>true,'observer_modules'=>['call_log','it_faults']];
$check=static function(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);};
$tablesToCheck=['hub_call_logs','hub_it_faults','hub_call_log_events','hub_it_fault_events','hub_notifications'];
$snapshot=static fn():array=>array_map(fn(string $table):array=>$db->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll(),$tablesToCheck);
$reject=static function(Closure $operation)use($check,$snapshot,$db):void{$before=$snapshot();try{$operation();throw new LogicException('Invalid selection accepted.');}catch(InvalidArgumentException|RuntimeException){}$check(!$db->inTransaction()&&$before===$snapshot(),'Rejected selection partially changed records or notifications.');};
$items=static function(string $table,array $ids)use($db):array{return array_map(static function(int $id)use($db,$table):array{$q=$db->prepare('SELECT revision FROM '.$table.' WHERE id=?');$q->execute([$id]);return ['id'=>$id,'revision'=>(int)$q->fetchColumn()];},$ids);};
foreach([[],[1,1],['1oops'],[null],[[1]],[0],[-1],[1.5],range(1,1001)] as $invalid){try{OperationalLogSelection::ids($invalid);throw new LogicException('Invalid IDs accepted.');}catch(InvalidArgumentException){}}
$check(OperationalLogSelection::ids('2,1')===[2,1],'Valid selected IDs were changed.');
$callItems=$items('hub_call_logs',[1,2]);
$reject(fn()=>$calls->selection(['action'=>'update','entries'=>$callItems,'changes'=>['status'=>'follow_up']],$observer));
$reject(fn()=>$calls->selection(['action'=>'update','entries'=>$items('hub_call_logs',[1,3]),'changes'=>['status'=>'follow_up']],$staff));
$reject(fn()=>$calls->selection(['action'=>'delete','entries'=>$callItems],$staff));
$reject(fn()=>$calls->selection(['action'=>'restore','entries'=>$callItems],$staff));
$reject(fn()=>$calls->selection(['action'=>'restore','entries'=>$callItems],$admin));
$reject(fn()=>$calls->selection(['action'=>'update','entries'=>[['id'=>1,'revision'=>1],['id'=>999,'revision'=>1]],'changes'=>['status'=>'follow_up']],$admin));
$reject(fn()=>$calls->selection(['action'=>'update','entries'=>[['id'=>1,'revision'=>true]],'changes'=>['status'=>'follow_up']],$admin));
$reject(fn()=>$calls->selection(['action'=>'update','entries'=>$callItems,'changes'=>['status'=>'completed']],$admin));
$reject(fn()=>$calls->selection(['action'=>'update','entries'=>$callItems,'changes'=>['assigned_to_user_id'=>1.5]],$admin));
$result=$calls->selection(['action'=>'update','entries'=>$callItems,'changes'=>['status'=>'follow_up','priority'=>'urgent','assigned_to_user_id'=>3]],$staff);
$check($result['count']===2&&count($db->query("SELECT id FROM hub_call_logs WHERE status='follow_up' AND priority='urgent' AND assigned_to_user_id=3")->fetchAll())===2,'Call follow-up updates did not apply to the selection.');
$check((int)$db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn()===2,'Bulk calls did not use normal assignment notifications.');
$reject(fn()=>$calls->selection(['action'=>'delete','entries'=>$callItems],$admin));
$calls->selection(['action'=>'update','entries'=>$items('hub_call_logs',[1,2]),'changes'=>['status'=>'completed','outcome'=>'Common completion outcome']],$admin);
$unchanged=$snapshot();
$calls->selection(['action'=>'update','entries'=>$items('hub_call_logs',[1,2]),'changes'=>['status'=>'completed','priority'=>'urgent']],$admin);
$check($unchanged===$snapshot(),'Unchanged follow-up fields created revisions, history or duplicate notifications.');
$beforeEventCount=(int)$db->query('SELECT COUNT(*) FROM hub_call_log_events')->fetchColumn();
$calls->selection(['action'=>'delete','entries'=>$items('hub_call_logs',[1,2])],$admin);
$check(count($calls->overview($admin,'2026-10')['calls'])===1&&count($calls->overview($admin,'2026-10',true)['calls'])===2,'Deleted calls remain in the active register or disappeared from recovery.');
$check((int)$db->query('SELECT COUNT(*) FROM hub_call_log_events')->fetchColumn()===$beforeEventCount+2,'Deletion discarded call history or missed deletion events.');
$reject(fn()=>$calls->detail(1,$staff));$check(!$calls->detail(1,$admin)['call']['can_manage'],'Deleted calls still offer workflow edits.');
$reject(fn()=>$calls->addNote(1,'Must not add to a deleted record',$admin));
$calls->selection(['action'=>'restore','entries'=>$items('hub_call_logs',[1,2])],$admin);
$check(count($calls->overview($admin,'2026-10')['calls'])===3&&$calls->detail(1,$admin)['call']['outcome']==='Common completion outcome','Restore lost the call workflow.');
$faultItems=$items('hub_it_faults',[1,2]);
$reject(fn()=>$faults->selection(['action'=>'update','entries'=>$faultItems,'changes'=>['status'=>'investigating']],$staff));
$reject(fn()=>$faults->selection(['action'=>'update','entries'=>$faultItems,'changes'=>['status'=>'resolved']],$admin));
$db->exec("CREATE TEMP TRIGGER fail_second_fault BEFORE UPDATE ON hub_it_faults WHEN OLD.id=2 BEGIN SELECT RAISE(ABORT,'Second update failed'); END");
$reject(fn()=>$faults->selection(['action'=>'update','entries'=>$faultItems,'changes'=>['status'=>'investigating']],$admin));
$db->exec('DROP TRIGGER fail_second_fault');
$faults->selection(['action'=>'update','entries'=>$faultItems,'changes'=>['status'=>'resolved','resolution_note'=>'A verified resolution']],$admin);
$faults->selection(['action'=>'delete','entries'=>$items('hub_it_faults',[1,2])],$admin);
$check(count($faults->overview($admin,'2026-10')['faults'])===1&&count($faults->overview($admin,'2026-10',true)['faults'])===2,'IT deletion visibility is wrong.');
$reject(fn()=>$faults->detail(1,$staff));$check(!$faults->detail(1,$admin)['can_manage'],'Deleted IT entries still offer Progress edits.');
$reject(fn()=>$faults->comment(1,'Must not comment on deleted entry',$admin));
$faults->selection(['action'=>'restore','entries'=>$items('hub_it_faults',[1,2])],$admin);
$check($faults->detail(1,$admin)['fault']['resolution_note']==='A verified resolution','IT restore lost the resolution.');
foreach([['calls',$calls],['faults',$faults]] as [$kind,$repository]){
    $data=$repository->overview($admin,'2026-10');$key=$kind==='calls'?'calls':'faults';
    $selected=OperationalLogSelection::report($data,'1,2',$kind);
    $check(count($selected[$key])===2&&$selected['selection_only'],'Selected print included extra rows.');
    $pdf=$kind==='calls'?ERCHub\ReportPdf::callLog($selected,'20 October 2026'):ERCHub\ReportPdf::itFaultLog($selected,'20 October 2026');
    $check(str_starts_with($pdf,'%PDF-1.4')&&str_contains($pdf,'Selected entries only'),'Selected PDF scope was missing.');
    foreach($selected[$key] as $entry)$check(str_contains($pdf,$entry['reference']),'A selected entry was missing from its PDF.');
    foreach($data[$key] as $entry)if(!in_array((int)$entry['id'],[1,2],true))$check(!str_contains($pdf,$entry['reference']),'An unselected entry was included in the PDF.');
    $selected['deleted']=true;
    $deletedPdf=$kind==='calls'?ERCHub\ReportPdf::callLog($selected,'20 October 2026'):ERCHub\ReportPdf::itFaultLog($selected,'20 October 2026');
    $check(str_contains($deletedPdf,'Deleted entries'),'Deleted report scope was missing.');
    $reject(fn()=>OperationalLogSelection::report($repository->overview($staff,'2026-09'),'1',$kind));
    $reject(fn()=>OperationalLogSelection::report($data,'1,999',$kind));
    $reject(fn()=>$repository->overview($observer,'2026-10',true));
}
// IT entries stay newest-reported first, not grouped by progress/priority or bumped by edits.
$chronology=[
    [11,'2030-04-01 10:00:00','open','critical'],[12,'2030-04-02 10:00:00','investigating','high'],
    [13,'2030-04-03 10:00:00','waiting','normal'],[14,'2030-04-04 10:00:00','resolved','low'],
    [15,'2030-04-05 10:00:00','open','critical'],[16,'2030-04-05 10:00:00','closed','low'],
];
foreach($chronology as [$id,$created,$status,$priority]) {
    $db->prepare("INSERT INTO hub_it_faults(id,title,description,category,status,priority,reporter_user_id,assigned_to_user_id,created_at,updated_at) VALUES(?,'Chronological issue','Ordering regression','Issue',?,?,?,?,?,?)")
        ->execute([$id,$status,$priority,in_array($id,[13,14],true)?3:2,$id===13?2:null,$created,'2031-01-01 10:00:00']);
}
$order=static fn(array $actor,bool $deleted=false):array=>array_column($faults->overview($actor,'2030-04',$deleted)['faults'],'id');
$check($order($admin)===[16,15,14,13,12,11],'IT entries are not newest-first with a deterministic ID tie-break.');
$check($order($staff)===[16,15,14,13,12,11],'Ordinary staff must see all active IT entries in newest-first order.');
$check($order($observer)===[16,15,14,13,12,11],'Observer IT ordering differs from the manager view.');
$faults->selection(['action'=>'update','entries'=>$items('hub_it_faults',[11]),'changes'=>['status'=>'waiting','priority'=>'low']],$admin);
$check($order($admin)===[16,15,14,13,12,11],'Changing progress or priority moved an older IT entry.');
$report=OperationalLogSelection::report($faults->overview($admin,'2030-04'),'11,16,14','faults');
$check(array_column($report['faults'],'id')===[16,14,11],'Selected IT print order is not newest-first.');
$faults->selection(['action'=>'delete','entries'=>$items('hub_it_faults',[11,15])],$admin);
$check($order($admin,true)===[15,11]&&$order($admin)===[16,14,13,12],'Active/deleted IT order is not chronological.');
$faults->selection(['action'=>'restore','entries'=>$items('hub_it_faults',[11,15])],$admin);
$check($order($admin)===[16,15,14,13,12,11],'Restoring IT entries changed their original chronological position.');
echo "IT ordering: newest-first across statuses/priorities, stable after progress edits, ID ties, staff/Observer visibility, deleted/restored entries and selected print order passed.\n";
echo "Log selections: strict IDs/revisions, staff and Observer permissions, partial changes, atomic audit/notification rollback, recoverable deletion, restore and selected-only reports passed.\n";
