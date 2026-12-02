<?php
declare(strict_types=1);
/** Native MariaDB rehearsal. Every writable/imported table is shadowed by a
 * connection-private temporary copy before the importer can be invoked. */
if($argc!==5)throw new RuntimeException('Usage: preflight-rota-history-import.php APP_CONFIG ADMIN_CONFIG MANIFEST EXPECTED_SHA256');
[$script,$configPath,$adminPath,$manifestPath,$expected]=$argv;
if(!is_file($manifestPath)||is_link($manifestPath)||!hash_equals($expected,hash_file('sha256',$manifestPath)))throw new RuntimeException('The rehearsal payload changed.');
require '/var/www/erc/src/Database.php';
require __DIR__.'/RotaHistoryImport.php';
$server=json_decode(preg_replace('/^\xEF\xBB\xBF/','',file_get_contents($adminPath)),true,32,JSON_THROW_ON_ERROR);
$parts=[];
foreach(explode(';',$server['databaseConnectionString']) as $part)if(str_contains($part,'=')){[$key,$value]=array_map('trim',explode('=',$part,2));$parts[strtoupper($key)]=$value;}
$connection=['dsn'=>'mysql:host='.$parts['SERVER'].';port='.($parts['PORT']??'3306').';dbname='.$parts['DATABASE'].';charset=utf8mb4','username'=>$parts['UID'],'password'=>$parts['PWD']];
$db=(new ERCHub\Database($connection))->pdo();
$tables=['rota_staff','rota_staff_assignments','rota_shift_types','rota_entries','rota_cell_notes','rota_day_notes','rota_audit_log','hub_portal_settings',
    'rota_private_notes','rota_private_note_replies','rota_private_note_reads','rota_supplementary_day_notes','hub_leave_rota_changes',
    'hub_leave_hours_entries','hub_rota_hours_deductions','hub_rota_sick_leave','hub_leave_entitlements','hub_leave_balance_audit','hub_leave_hours_cancellations','hub_notifications'];
$copies=[];
// Obtain one consistent read-only snapshot, with native schemas and scalar types.
$db->exec('SET TRANSACTION READ ONLY');$db->beginTransaction();
foreach($tables as $table) {
    $ddl=$db->query('SHOW CREATE TABLE `'.$table.'`')->fetch()['Create Table'];
    $columns=$db->query('SHOW FULL COLUMNS FROM `'.$table.'`')->fetchAll();
    $columns=array_column(array_filter($columns,static fn($row)=>!str_contains($row['Extra'],'GENERATED')),'Field');
    $select=implode(',',array_map(static fn($column)=>'`'.$column.'`',$columns));
    $copies[$table]=['ddl'=>$ddl,'columns'=>$columns,'rows'=>$db->query('SELECT '.$select.' FROM `'.$table.'`')->fetchAll()];
}
$db->rollBack();
foreach($copies as $table=>$copy) {
    $ddl=preg_replace('/^CREATE TABLE /','CREATE TEMPORARY TABLE ',$copy['ddl'],1,$replaced);
    if($replaced!==1)throw new RuntimeException('Cannot build a connection-private schema copy.');
    $ddl=preg_replace('/^\s*CONSTRAINT [^\n]+ FOREIGN KEY [^\n]+\n?/m','',$ddl);
    $ddl=preg_replace('/,\s*\)/',"\n)",$ddl);
    $db->exec($ddl);
    $fields=implode(',',array_map(static fn($column)=>'`'.$column.'`',$copy['columns']));
    $insert=$db->prepare('INSERT INTO `'.$table.'` ('.$fields.') VALUES ('.implode(',',array_fill(0,count($copy['columns']),'?')).')');
    foreach($copy['rows'] as $row)$insert->execute(array_values($row));
}
if(count($copies)!==count($tables))throw new RuntimeException('Incomplete connection-private shadow tables.');
$manifest=json_decode(file_get_contents($manifestPath),true,128,JSON_THROW_ON_ERROR);
$repo=new RotaHistoryImport($db);
$dry=$repo->run($manifest,false,$expected);
$apply=$repo->run($manifest,true,$expected);
if(!$apply['committed']||!$repo->run($manifest,true,$expected)['already_imported'])throw new RuntimeException('Native rehearsal failed apply/idempotence verification.');
foreach(['shifts_added','text_cells_added','approved_conflicts_updated','preserved_existing_cells','temporary_periods_added','historical_staff_created','day_notes_added'] as $field)if($dry[$field]!==$apply[$field])throw new RuntimeException('Native dry-run and rehearsal counts differ.');
echo json_encode(['connection_private'=>true,'native_schema_tables'=>count($copies),'persistent_rows_written'=>0,'result'=>$apply],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
