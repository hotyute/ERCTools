<?php
declare(strict_types=1);
if(PHP_OS_FAMILY!=='Linux'||posix_geteuid()!==0||$argc!==4)throw new RuntimeException('Run as root with source, private database config and migration.');
[$script,$source,$configPath,$migration]=$argv;
$config=json_decode(preg_replace('/^\xEF\xBB\xBF/','',file_get_contents($configPath)),true,32,JSON_THROW_ON_ERROR);$credentials=[];
foreach(explode(';',$config['databaseConnectionString'])as$part){if(!str_contains($part,'='))continue;[$key,$value]=array_map('trim',explode('=',$part,2));$credentials[strtoupper($key)]=$value;}
$db=new PDO('mysql:host='.$credentials['SERVER'].';port='.($credentials['PORT']??3306).';dbname='.$credentials['DATABASE'].';charset=utf8mb4',$credentials['UID'],$credentials['PWD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$db->exec("SET time_zone='+00:00'");
foreach(['EmployeeShiftRepository','NotificationRepository','LeaveRepository']as$class)require $source.'/src/'.$class.'.php';

// All writes use connection-private temporary tables. Only schema metadata is read
// from live tables; no production account, request or Rota data is copied or changed.
$db->exec('CREATE TEMPORARY TABLE users(id BIGINT UNSIGNED PRIMARY KEY,username VARCHAR(120),display_name VARCHAR(160),position VARCHAR(40),active TINYINT,initials VARCHAR(10),avatar_colour VARCHAR(20))');
$db->exec("INSERT INTO users VALUES(1,'admin','Administrator','Administrator',1,'AD','#123456'),(2,'employee','Employee','ERC',1,'EE','#123456')");
foreach(['rota_staff','rota_staff_assignments','rota_shift_types','rota_entries','rota_cell_notes','rota_bank_holidays','rota_private_notes','rota_private_note_replies','rota_private_note_reads','rota_audit_log','hub_leave_entitlements','hub_leave_requests','hub_leave_request_periods','hub_leave_request_days','hub_leave_balance_audit','hub_leave_replenishment_schedules','hub_leave_rota_changes','hub_notifications','hub_user_capabilities','hub_position_capabilities']as$table){
    $ddl=$db->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1];
    $lines=array_filter(explode("\n",$ddl),static fn($line)=>!preg_match('/^\s*CONSTRAINT /',$line));
    $ddl=preg_replace('/,\s*\) ENGINE=/s',"\n) ENGINE=",implode("\n",$lines));
    $db->exec(preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$ddl));
}
preg_match_all('/CREATE TABLE IF NOT EXISTS (hub_\w+) \(\n(.*?)\n\) ENGINE=([^;]+);/s',str_replace("\r\n","\n",file_get_contents($migration)),$tables,PREG_SET_ORDER);
if(count($tables)!==3)throw new RuntimeException('Incomplete Employee Shifts schema.');
foreach($tables as$table){$lines=array_filter(explode("\n",$table[2]),static fn($line)=>!preg_match('/^\s*CONSTRAINT /',$line));$body=preg_replace('/,\s*$/','',implode("\n",$lines));$db->exec('CREATE TEMPORARY TABLE '.$table[1]." (\n".$body."\n) ENGINE=".$table[3]);}
$db->exec("INSERT INTO rota_staff(id,user_id,display_name,active) VALUES(8800,2,'Employee',1)");
$db->exec("INSERT INTO rota_staff_assignments(staff_id,user_id,display_name,team_label,is_vacant,starts_on) VALUES(8800,2,'Employee','ERC team',0,'2026-01-01')");
$db->exec("INSERT INTO rota_shift_types(id,code,name,rota_effect,color,text_color) VALUES(1,'D','Day','day','#FFFF00','#000000'),(2,'N','Night','night','#FF0000','#000000'),(3,'L','Leave','leave','#666666','#FFFFFF')");
$db->exec("INSERT INTO rota_entries(staff_id,shift_date,shift_type_id,display_code) VALUES(8800,'2026-11-13',1,'D'),(8800,'2026-11-14',2,'N'),(8800,'2026-11-16',1,'D')");
$admin=['id'=>1,'position'=>'Administrator','username'=>'admin','display_name'=>'Administrator'];$shifts=new ERCHub\EmployeeShiftRepository($db);$leave=new ERCHub\LeaveRepository($db,new ERCHub\NotificationRepository($db),'Europe/London',null,null,$shifts);
$check=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$period=['periods'=>[['start_date'=>'2026-11-13','end_date'=>'2026-11-16']]];
$shifts->save(2,['shift_code'=>'office','revision'=>0],$admin);$preview=$leave->previewRequest($period,2);$check($preview['ordinary_leave_days']===2,'Native Office preview failed.');
$request=$leave->createRequest(2,$period+['schedule_token'=>$preview['schedule_token'],'shift_revision'=>1]);$check($request['requested_days']===2.0,'Native Office submission failed.');
$shifts->save(2,['shift_code'=>'shift','revision'=>1],$admin);$preview=$leave->previewRequest($period,2);$check($preview['ordinary_leave_days']===3,'Native Shift Work Rota preview failed.');
$review=$leave->pendingShiftReview(2,$admin)[0];$check($review['new_days']===3&&$review['changed'],'Native pending correction preview failed.');$leave->recalculatePendingShift($request['id'],['preview_token'=>$review['preview_token']],$admin);
$check((float)$db->query('SELECT requested_days FROM hub_leave_requests')->fetchColumn()===3.0,'Native pending correction failed.');
$approved=$leave->review($request['id'],'approved','',$admin);$check($approved['status']==='approved'&&(float)$db->query('SELECT used_days FROM hub_leave_entitlements')->fetchColumn()===3.0,'Native approval failed.');
$cancelled=$leave->cancelApproved($request['id'],'Temporary-table regression',$admin);$check($cancelled['restored_rota_cells']===3&&(float)$db->query('SELECT used_days FROM hub_leave_entitlements')->fetchColumn()===0.0,'Native cancellation failed.');
$check(count($shifts->history(2,$admin))===3,'Native shift audit failed.');$check(count($shifts->overview($admin)['people'])===2,'Native Admin overview failed.');
echo "MariaDB Employee Shifts: native prepared statements, Office/Shift Work dates, snapshots, pending correction, approval, cancellation and audit passed using temporary tables. No live records changed.\n";
