<?php
declare(strict_types=1);
require dirname(__DIR__).'/deploy/server/RotaHistoryImport.php';
$snapshot=json_decode(file_get_contents(dirname(__DIR__).'/runtime/rota-history-2025-2026-20261106/live-before.json'),true,64,JSON_THROW_ON_ERROR);
$db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$data=['rota_staff'=>$snapshot['staff'],'rota_staff_assignments'=>$snapshot['assignments'],'rota_shift_types'=>$snapshot['shift_types'],
    'rota_entries'=>array_map(static function($row){unset($row['type_code']);return $row;},$snapshot['entries']),
    'rota_audit_log'=>$snapshot['audit']];
foreach($data as $table=>$rows) {
    $columns=array_keys($rows[0]);$definitions=[];
    foreach($columns as $column) {
        if($column==='id'){$definitions[]='id INTEGER PRIMARY KEY AUTOINCREMENT';continue;}
        $values=array_filter(array_column($rows,$column),static fn($value)=>$value!==null);
        $numeric=$values&&count(array_filter($values,'is_int'))===count($values);
        $definitions[]=$column.($numeric?' INTEGER':' TEXT');
    }
    $db->exec('CREATE TABLE '.$table.' ('.implode(',',$definitions).')');
    $insert=$db->prepare('INSERT INTO '.$table.' ('.implode(',',$columns).') VALUES ('.implode(',',array_fill(0,count($columns),'?')).')');
    foreach($rows as $row)$insert->execute(array_values($row));
}
$db->exec('CREATE TABLE rota_cell_notes (id INTEGER PRIMARY KEY AUTOINCREMENT,staff_id INTEGER,shift_date TEXT,content TEXT,UNIQUE(staff_id,shift_date))');
$db->exec('CREATE UNIQUE INDEX rota_shift_slot ON rota_entries(staff_id,shift_date)');
$db->exec('CREATE TABLE rota_day_notes (shift_date TEXT PRIMARY KEY,note TEXT,note_ends_on TEXT)');
$db->exec('CREATE TABLE rota_private_note_reads (note_id INTEGER,user_id INTEGER)');
$db->exec('CREATE TABLE rota_supplementary_day_notes (row_id INTEGER,shift_date TEXT,note TEXT)');
foreach(['rota_private_notes','rota_private_note_replies','hub_leave_rota_changes','hub_leave_hours_entries','hub_leave_balance_audit','hub_notifications'] as $table)$db->exec('CREATE TABLE '.$table.' (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE hub_rota_hours_deductions (staff_id INTEGER,shift_date TEXT,entry_type TEXT,hours_entry_id INTEGER)');
$db->exec('CREATE TABLE hub_rota_sick_leave (staff_id INTEGER,shift_date TEXT)');
$db->exec('CREATE TABLE hub_leave_entitlements (user_id INTEGER,leave_year INTEGER)');
$db->exec('CREATE TABLE hub_leave_hours_cancellations (hours_entry_id INTEGER)');
$db->exec('CREATE TABLE hub_portal_settings (setting_key TEXT PRIMARY KEY,setting_value TEXT)');
$query=static function(string $sql,array $args=[]) use($db):array{$statement=$db->prepare($sql);$statement->execute($args);return $statement->fetchAll();};
$digest=static fn($value)=>hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
$period=static fn($start,$end,$name,$user=null)=>['starts_on'=>$start,'ends_on'=>$end,'display_name'=>$name,'user_id'=>$user,'team_label'=>'ERC team','is_vacant'=>false];
$shift=static fn($id,$date,$code)=>['staff_id'=>$id,'shift_date'=>$date,'kind'=>'shift','type_code'=>$code,'display_code'=>$code,'note'=>'source note','confirmed'=>true,'extra_duty'=>false,'shift_swap'=>false,'pattern_changed'=>false,'pending_confirmation'=>false];
$override=$query("SELECT * FROM rota_entries WHERE staff_id=4 AND shift_date='2026-04-10'")[0];
$manifest=['format'=>'erc-hub-rota-history-2025-2026-v1','source_sha256'=>RotaHistoryImport::SOURCE_SHA,'starts_on'=>'2025-01-01','ends_on'=>'2026-04-30',
    'reviewed_decisions'=>['fixture'=>'Isolated tests only, not an approved live import.'],'expected_source_cells'=>4,
    'cells'=>[$shift(3,'2025-01-01','D'),$shift(4394,'2025-02-01','N'),$shift(4,'2026-04-10','DO'),['staff_id'=>'stewart_training','shift_date'=>'2025-04-01','kind'=>'text','content'=>'Training 17:30']],
    'day_notes'=>[['shift_date'=>'2025-01-01','note'=>'Original workbook day detail']],
    'histories'=>[['staff_id'=>230,'starts_on'=>'2025-01-01','ends_on'=>'2026-04-30','segments'=>[$period('2025-01-01','2026-03-24','Daz'),$period('2026-03-25','2026-04-30','Mick',9)]]],
    'temporary_periods'=>[['staff_id'=>4394,...$period('2025-02-01','2025-02-01','Tony')]],
    'new_staff'=>['stewart_training'=>['display_name'=>'Stewart Training','team_label'=>'Historical cover','display_order'=>1000,'is_temporary'=>true,'description'=>'Historical source row, isolated fixture.',
        'assignments'=>[$period('2025-04-01','2025-04-01','Stewart',11)]]],
    'overrides'=>[['staff_id'=>4,'shift_date'=>'2026-04-10','type_code'=>'DO','before'=>$override]],
    'staff_baselines'=>[], 'assignment_baselines'=>[],
    'existing_entries_sha256'=>$digest($query("SELECT * FROM rota_entries WHERE shift_date>='2025-01-01' AND shift_date<'2026-05-01' ORDER BY id")),
    'existing_text_sha256'=>$digest([]),'existing_day_notes_sha256'=>$digest([])];
foreach([3,4,230,4394] as $id)$manifest['staff_baselines'][$id]=$query('SELECT * FROM rota_staff WHERE id=?',[$id])[0];
foreach([230,4394] as $id)$manifest['assignment_baselines'][$id]=$query('SELECT * FROM rota_staff_assignments WHERE staff_id=? ORDER BY starts_on,id',[$id]);
$repo=new RotaHistoryImport($db);
