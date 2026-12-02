<?php
declare(strict_types=1);
require __DIR__.'/rota-history-import-fixture.php';
function check(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
function rejects(callable $callback):void{try{$callback();}catch(RuntimeException|PDOException){return;}throw new LogicException('Expected guarded import rejection.');}
$before=$query('SELECT * FROM rota_entries ORDER BY id');$payload=$digest($manifest);
$dry=$repo->run($manifest,false,$payload);
check($dry['shifts_added']===2&&$dry['text_cells_added']===1&&$dry['approved_conflicts_updated']===1,'Dry run must reconcile planned rows.');
check($query('SELECT * FROM rota_entries ORDER BY id')===$before,'Dry run cannot write.');
check(count($query('SELECT * FROM rota_staff'))===16&&count($query('SELECT * FROM rota_staff_assignments'))===33,'Dry run cannot create positions or rewrite history.');
$invalid=$manifest;$invalid['cells'][0]['shift_date']='2026-05-01';rejects(fn()=>$repo->run($invalid,true,$digest($invalid)));
$invalid=$manifest;$invalid['cells'][0]['note']=str_repeat('x',1001);rejects(fn()=>$repo->run($invalid,true,$digest($invalid)));
$invalid=$manifest;$invalid['cells'][]=$invalid['cells'][0];rejects(fn()=>$repo->run($invalid,true,$digest($invalid)));
$invalid=$manifest;$invalid['histories'][0]['segments'][0]['starts_on']='2025-02-30';rejects(fn()=>$repo->run($invalid,false,$digest($invalid)));
$invalid=$manifest;$invalid['temporary_periods'][0]['is_vacant']=true;rejects(fn()=>$repo->run($invalid,false,$digest($invalid)));
$invalid=$manifest;$invalid['temporary_periods'][0]['ends_on']='2025-01-31';rejects(fn()=>$repo->run($invalid,false,$digest($invalid)));
$gap=RotaWorkbookImport::splice([],['starts_on'=>'2025-01-01','ends_on'=>'2026-04-30','segments'=>[$period('2025-04-01','2025-04-02','Stewart',11),$period('2025-04-10','2025-04-11','Stewart',11)]],true);
check(count($gap)===2,'Separate cover intervals must not be merged across an unoccupied gap.');
$db->exec("UPDATE rota_entries SET display_code='Concurrent Edit' WHERE id=".(int)$before[0]['id']);
rejects(fn()=>$repo->run($manifest,true,$payload));
$db->prepare('UPDATE rota_entries SET display_code=? WHERE id=?')->execute([$before[0]['display_code'],$before[0]['id']]);
$db->exec("CREATE TRIGGER fail_history_audit BEFORE INSERT ON rota_audit_log BEGIN SELECT RAISE(ABORT,'audit unavailable'); END");
rejects(fn()=>$repo->run($manifest,true,$payload));
check($query('SELECT * FROM rota_entries ORDER BY id')===$before,'Audit failure must roll back all cells and approved corrections.');
check(count($query('SELECT * FROM rota_staff'))===16&&count($query('SELECT * FROM rota_staff_assignments'))===33,'Audit failure must roll back new staff and historical periods.');
$db->exec('DROP TRIGGER fail_history_audit');
$result=$repo->run($manifest,true,$payload);
check($result['committed']&&$result['temporary_periods_added']===1&&$result['historical_positions_updated']===1,'Apply must report actual work.');
check(count($query('SELECT * FROM rota_entries'))===56&&count($query('SELECT * FROM rota_cell_notes'))===1,'Apply must add only the planned cells.');
check($query('SELECT display_code FROM rota_entries WHERE id=?',[$override['id']])[0]['display_code']==='DO','The one reviewed conflict must change.');
check(count($query("SELECT * FROM rota_staff WHERE display_name='Tony'"))===1,'Temporary Tony must be reused, not duplicated.');
check(count($query("SELECT * FROM rota_staff WHERE display_name='John'"))===1,'Temporary John must remain untouched.');
check($query("SELECT display_name FROM rota_staff_assignments WHERE staff_id=230 AND starts_on<='2025-06-01' AND (ends_on IS NULL OR ends_on>='2025-06-01')")[0]['display_name']==='Daz','Past rota owner must be dated.');
check($query("SELECT id,display_name FROM rota_staff_assignments WHERE staff_id=230 AND starts_on<='2026-06-01' AND (ends_on IS NULL OR ends_on>='2026-06-01')")[0]===['id'=>8,'display_name'=>'Mick'],'Later occupant and assignment ID must survive.');
check($repo->run($manifest,true,$payload)['already_imported'],'Repeated application must be idempotent.');
rejects(fn()=>$repo->run($manifest,true,str_repeat('a',64)));
echo "Rota historical import: read-only dry run, bounded dates, baseline conflicts, atomic rollback, existing-cell preservation, dated occupants, temporary reuse and idempotence passed.\n";
