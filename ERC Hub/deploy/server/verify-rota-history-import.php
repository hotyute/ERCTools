<?php
declare(strict_types=1);
if($argc!==5)throw new RuntimeException('Usage: verify-rota-history-import.php APP_CONFIG MANIFEST BEFORE_SNAPSHOT EXPECTED_SHA256');
[$script,$configPath,$manifestPath,$beforePath,$expected]=$argv;
if(!hash_equals($expected,hash_file('sha256',$manifestPath)))throw new RuntimeException('The reviewed payload changed.');
require '/var/www/erc/src/Database.php';
require __DIR__.'/RotaHistoryImport.php';
$manifest=json_decode(file_get_contents($manifestPath),true,128,JSON_THROW_ON_ERROR);
$before=json_decode(file_get_contents($beforePath),true,64,JSON_THROW_ON_ERROR);
$config=require $configPath;$db=(new ERCHub\Database($config['database']))->pdo();
function ensure(bool $test,string $message):void {if(!$test)throw new RuntimeException($message);}
$query=static function($sql,$args=[])use($db){$q=$db->prepare($sql);$q->execute($args);return $q->fetchAll();};
$key=static fn($row)=>$row['staff_id'].'|'.$row['shift_date'];
$db->exec('SET TRANSACTION READ ONLY');$db->beginTransaction();
try {
    $marker=$query('SELECT setting_value FROM hub_portal_settings WHERE setting_key=?',[RotaHistoryImport::MARKER]);
    ensure(count($marker)===1,'The import marker is missing.');$saved=json_decode($marker[0]['setting_value'],true,64,JSON_THROW_ON_ERROR);
    ensure($saved['payload_sha256']===$expected&&$saved['result']['committed'],'The committed payload does not match.');
    $entries=$query("SELECT * FROM rota_entries WHERE shift_date>='2025-01-01' AND shift_date<='2026-04-30' ORDER BY id");
    $texts=$query("SELECT * FROM rota_cell_notes WHERE shift_date>='2025-01-01' AND shift_date<='2026-04-30' ORDER BY id");
    $entryIds=array_column($entries,null,'id');$existing=[];
    foreach($before['entries'] as $old){unset($old['type_code']);ensure(($entryIds[$old['id']]??null)===$old,'An existing historical entry changed.');$existing[$key($old)]=true;}
    $bySlot=[];foreach([...$entries,...$texts] as $row)$bySlot[$key($row)]=$row;
    $types=array_column($query('SELECT id,code FROM rota_shift_types'),null,'code');
    foreach($manifest['cells'] as $cell) {
        $slot=$key($cell);if(isset($existing[$slot]))continue;
        $row=$bySlot[$slot]??null;ensure($row!==null,'An imported cell is missing: '.$slot);
        if($cell['kind']==='text'){ensure($row['content']===$cell['content'],'Imported text differs: '.$slot);continue;}
        ensure($row['shift_type_id']===$types[$cell['type_code']]['id']&&$row['display_code']===$cell['display_code']&&($row['note']??'')===$cell['note'],'An imported shift differs: '.$slot);
        foreach(['confirmed','extra_duty','shift_swap','pattern_changed','pending_confirmation'] as $flag)ensure((bool)$row[$flag]===$cell[$flag],'An imported flag differs: '.$slot);
    }
    $days=array_column($query("SELECT shift_date,note FROM rota_day_notes WHERE shift_date>='2025-01-01' AND shift_date<='2026-04-30'"),'note','shift_date');
    foreach($manifest['day_notes'] as $day)ensure(($days[$day['shift_date']]??null)===$day['note'],'An imported day detail differs.');
    $staff=array_column($query('SELECT * FROM rota_staff ORDER BY id'),null,'id');
    ensure(count($staff)===count($before['staff']),'An unexpected staff record was created.');
    foreach($before['staff'] as $old)ensure(($staff[$old['id']]??null)===$old,'A current staff record changed.');
    $assignments=$query('SELECT * FROM rota_staff_assignments ORDER BY staff_id,starts_on,id');$assignmentIds=array_column($assignments,null,'id');
    foreach($before['assignments'] as $old) {
        ensure(isset($assignmentIds[$old['id']]),'An original assignment ID was removed.');
        foreach(['staff_id','user_id','display_name','team_label','is_vacant','changed_by_user_id'] as $field)ensure($assignmentIds[$old['id']][$field]===$old[$field],'An original assignment identity changed.');
    }
    foreach($manifest['histories'] as $history)foreach($history['segments'] as $segment)foreach([$segment['starts_on'],$segment['ends_on']] as $date) {
        $owners=array_values(array_filter($assignments,static fn($row)=>$row['staff_id']===$history['staff_id']&&$row['starts_on']<=$date&&($row['ends_on']===null||$row['ends_on']>=$date)));
        ensure(count($owners)===1,'A historical occupant boundary is ambiguous.');
        foreach(['user_id','display_name','team_label'] as $field)ensure($owners[0][$field]===$segment[$field],'A historical occupant differs from review.');
        ensure((bool)$owners[0]['is_vacant']===$segment['is_vacant'],'A historical vacancy boundary differs.');
    }
    foreach($manifest['temporary_periods'] as $period) {
        $matches=array_values(array_filter($assignments,static fn($row)=>$row['staff_id']===$period['staff_id']&&$row['starts_on']===$period['starts_on']&&$row['ends_on']===$period['ends_on']&&$row['display_name']===$period['display_name']));
        ensure(count($matches)===1,'An existing temporary staff cover period is missing.');
    }
    $db->rollBack();
    echo json_encode(['read_only'=>true,'verified_source_cells'=>count($manifest['cells']),'preserved_existing_entries'=>count($before['entries']),
        'historical_shift_entries'=>count($entries),'historical_text_entries'=>count($texts),'day_details'=>count($days),'staff_records'=>count($staff),
        'temporary_periods_verified'=>count($manifest['temporary_periods']),'payload_sha256'=>$expected,'result'=>$saved['result']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
}catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
