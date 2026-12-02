<?php
declare(strict_types=1);
require __DIR__.'/leave-working-shifts-fixture.php';
require dirname(__DIR__).'/src/EmployeeShiftRepository.php';
require_once dirname(__DIR__).'/src/PermissionRepository.php';
$schema=file_get_contents(dirname(__DIR__).'/database/migrations/20261030-employee-shifts.sql');preg_match_all('/CREATE TABLE IF NOT EXISTS (hub_\w+) \(\n(.*?)\n\) ENGINE=/s',$schema,$tables,PREG_SET_ORDER);
foreach($tables as$table){$lines=[];foreach(explode("\n",$table[2])as$line){$line=trim($line," ,\t\r");if(preg_match('/^(?:INDEX|CONSTRAINT)/',$line))continue;$lines[]=str_starts_with($line,'id ')?'id INTEGER PRIMARY KEY AUTOINCREMENT':str_replace(' UNSIGNED','',$line);}$db->exec('CREATE TABLE IF NOT EXISTS '.$table[1].'('.implode(',',$lines).')');}
$shifts=new ERCHub\EmployeeShiftRepository($db);$leave=new ERCHub\LeaveRepository($db,new ERCHub\NotificationRepository($db),'Europe/London',null,null,$shifts);
$admin=['id'=>1,'username'=>'admin','display_name'=>'Administrator','position'=>'Administrator'];$staff=['id'=>2,'position'=>'ERC'];$manager=$admin+['can_review_leave'=>true,'can_manage_leave_balances'=>true];
$check=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$reject=static function(callable $work,?int $code=null)use($check):void{try{$work();}catch(InvalidArgumentException|RuntimeException $e){if($code)$check($e->getCode()===$code,'Unexpected rejection: '.$e->getMessage());return;}throw new RuntimeException('Protected action succeeded.');};
$period=['periods'=>[['start_date'=>'2026-11-13','end_date'=>'2026-11-16']]];
$db->exec("INSERT INTO rota_entries(staff_id,shift_date,shift_type_id,display_code) VALUES(8800,'2026-11-13',1,'D'),(8800,'2026-11-14',2,'N'),(8800,'2026-11-16',1,'D')");
$check($leave->previewRequest($period,2)['ordinary_leave_days']===4,'Unassigned employees must retain existing booking rules.');
$reject(fn()=>$shifts->save(2,['shift_code'=>'office','revision'=>0],$staff),403);
$shifts->save(2,['shift_code'=>'office','revision'=>0],$admin);$office=$leave->previewRequest($period,2);
$check($office['ordinary_leave_days']===2&&$office['employee_shift']['minutes_per_shift']===540,'Office leave must count Friday and Monday, at 9 hours per working day.');
$check(array_column(array_filter($office['date_breakdown'],static fn($d)=>!$d['is_working_day']),'date')===['2026-11-14','2026-11-15'],'Office weekends must be visibly excluded.');
$reject(fn()=>$shifts->save(2,['shift_code'=>'shift','revision'=>0],$admin),409);
$officeRequest=$leave->createRequest(2,$period+['shift_revision'=>1]);$check($officeRequest['requested_days']===2.0,'Office request saved the wrong count.');
$check($officeRequest['shift_snapshot']['minutes_per_shift']==540,'Request must retain its shift duration.');
$reject(fn()=>$leave->createRequest(2,['periods'=>[['start_date'=>'2026-11-21','end_date'=>'2026-11-22']]]));
$shifts->save(2,['shift_code'=>'shift','revision'=>1],$admin);$shift=$leave->previewRequest($period,2);$check($shift['ordinary_leave_days']===3&&$shift['employee_shift']['minutes_per_shift']===720,'Shift staff must count working Rota days, including the Saturday night, and exclude Sunday without a shift.');
$review=$leave->pendingShiftReview(2,$admin);$entry=array_values(array_filter($review,static fn($r)=>$r['id']===$officeRequest['id']))[0];$check($entry['old_days']===2.0&&$entry['new_days']===3,'Pending review must show the changed count before applying it.');
$reject(fn()=>$leave->recalculatePendingShift($officeRequest['id'],['preview_token'=>'stale'],$admin),409);
$leave->recalculatePendingShift($officeRequest['id'],['preview_token'=>$entry['preview_token']],$admin);$check((float)$db->query('SELECT requested_days FROM hub_leave_requests WHERE id='.$officeRequest['id'])->fetchColumn()===3.0,'Pending correction failed.');
$shifts->save(2,['shift_code'=>'office','revision'=>2],$admin);$entry=array_values(array_filter($leave->pendingShiftReview(2,$admin),static fn($r)=>$r['id']===$officeRequest['id']))[0];$leave->recalculatePendingShift($officeRequest['id'],['preview_token'=>$entry['preview_token']],$admin);
$check((float)$db->query('SELECT used_days FROM hub_leave_entitlements WHERE user_id=2 AND leave_year=2026')->fetchColumn()===1.0,'A pending correction must not change approved leave usage.');
$saved=$db->query('SELECT * FROM hub_leave_request_days WHERE request_id=100')->fetchAll();$check(count($saved)===1&&$saved[0]['leave_date']==='2026-01-09','Approved request history changed.');
$db->exec("INSERT INTO rota_bank_holidays(holiday_date,title) VALUES('2026-11-16','Office Holiday'),('2026-11-14','Weekend Holiday')");$bh=$leave->previewRequest($period,2);$check($bh['ordinary_leave_days']===1&&array_column($bh['bank_holidays'],'date')===['2026-11-16'],'Office bank holiday choices must only include eligible weekdays.');
$reject(fn()=>$leave->createRequest(2,$period+['shift_revision'=>0]));
$before=$shifts->forUser(2);$db->exec("CREATE TRIGGER fail_shift_audit BEFORE INSERT ON hub_employee_shift_audit BEGIN SELECT RAISE(ABORT,'Audit failed'); END");try{$shifts->save(2,['shift_code'=>'shift','revision'=>$before['revision']],$admin);throw new LogicException('A failed audit did not reject the write.');}catch(PDOException){}$check($shifts->forUser(2)===$before,'Audit failure did not roll back the assignment.');
$db->exec('DROP TRIGGER fail_shift_audit');$check(count($shifts->history(2,$admin))>=5,'Shift changes and pending corrections must be audited.');
$permissions=new ERCHub\PermissionRepository($db);
$db->exec("INSERT INTO hub_user_capabilities(user_id,capability,effect) VALUES(2,'manage_employee_shifts','grant')");
$flags=$permissions->flagsFor($staff);
$check($flags['can_manage_employee_shifts']&&$flags['can_manage_portal']&&!$flags['can_manage_permissions'],'The shift power must open only its authorised Admin controls.');
$reject(fn()=>$shifts->save(2,['shift_code'=>'office','revision'=>3],['id'=>2,'position'=>'Observer','can_manage_employee_shifts'=>true]),403);
$historyCount=count($shifts->history(2,$admin));$shifts->save(2,['shift_code'=>'office','revision'=>3],$admin);
$check(count($shifts->history(2,$admin))===$historyCount,'Saving an unchanged assignment must not add an audit entry.');

// An approved request uses its saved working dates. Weekend Rota cells remain intact.
$approved=$leave->review($officeRequest['id'],'approved','',$manager);
$check($approved['status']==='approved'&&(float)$db->query('SELECT used_days FROM hub_leave_entitlements WHERE user_id=2')->fetchColumn()===3.0,'Office approval must charge exactly two days.');
$check($db->query("SELECT display_code FROM rota_entries WHERE staff_id=8800 AND shift_date='2026-11-14'")->fetchColumn()==='N','Office approval changed an excluded weekend Rota cell.');
$reject(fn()=>$leave->recalculatePendingShift($officeRequest['id'],['preview_token'=>$entry['preview_token']],$admin));
$cancelled=$leave->cancelApproved($officeRequest['id'],'Shift calculation regression',$manager);
$check($cancelled['restored_rota_cells']===2&&(float)$db->query('SELECT used_days FROM hub_leave_entitlements WHERE user_id=2')->fetchColumn()===1.0,'Cancellation must restore the two saved working dates and leave prior usage intact.');

$shifts->save(2,['shift_code'=>'shift','revision'=>3],$admin);
$beforeChange=$leave->previewRequest($period,2);
$db->exec("UPDATE rota_entries SET shift_type_id=8800,display_code='L' WHERE staff_id=8800 AND shift_date='2026-11-14'");
$reject(fn()=>$leave->createRequest(2,$period+['schedule_token'=>$beforeChange['schedule_token']]));
$check($leave->previewRequest($period,2)['ordinary_leave_days']===1,'A non-working Rota type and a Bank Holiday not booked must not count.');
$db->exec("UPDATE rota_staff_assignments SET ends_on='2026-11-12' WHERE staff_id=8800");
$check($leave->previewRequest($period,2)['ordinary_leave_days']===0,'An employee must not inherit Rota days outside their dated position assignment.');

echo "Employee shifts: office/shift weekend rules, 9h/12h durations, exclusions, stored snapshots, permissions, revisions, pending corrections, approved/cancelled leave, stale Rota previews, dated assignments, bank holidays and atomic audit rollback passed.\n";
