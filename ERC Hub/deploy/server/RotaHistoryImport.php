<?php
declare(strict_types=1);
require_once __DIR__.'/RotaWorkbookImport.php';

/** Explicitly invoked, source-verified historical migration; no live API path. */
final class RotaHistoryImport
{
    public const MARKER='rota_history_jan2025_apr2026_v1';
    public const SOURCE_SHA='eea1f91acd58fbaf58d8100c8e89612f61e59147714c415d0dbe6415021bbe28';
    public function __construct(private readonly PDO $db) {}
    private function rows(string $sql,array $args=[]):array {$q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll();}
    private function slot(array $row):string {return $row['staff_id'].'|'.$row['shift_date'];}
    private static function digest(mixed $data):string {return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));}
    private function audit(?int $staffId,string $date,string $summary):void {
        $this->db->prepare("INSERT INTO rota_audit_log (action,staff_id,shift_date,summary,actor_user_id,actor_username) VALUES ('legacy_history_imported',?,?,?,NULL,'legacy-import')")->execute([$staffId,$date,$summary]);
    }

    public function run(array $manifest,bool $apply,string $payloadHash):array
    {
        $this->validate($manifest,$payloadHash);
        $mysql=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$locked=false;
        if($apply&&$mysql) {
            $locked=(int)$this->db->query("SELECT GET_LOCK('erc-rota-history-2025-2026',10)")->fetchColumn()===1;
            if(!$locked)throw new RuntimeException('Another rota history import is running.');
        }
        try {
            if(!$apply&&$mysql)$this->db->exec('SET TRANSACTION READ ONLY');
            $this->db->beginTransaction();$lock=$apply&&$mysql?' FOR UPDATE':'';
            $marker=$this->rows('SELECT setting_value FROM hub_portal_settings WHERE setting_key=?'.$lock,[self::MARKER]);
            if($marker) {
                $saved=json_decode($marker[0]['setting_value'],true,64,JSON_THROW_ON_ERROR);
                if($saved['payload_sha256']!==$payloadHash)throw new RuntimeException('A different historical import has already been applied.');
                $this->db->rollBack();return ['already_imported'=>true,'original_result'=>$saved['result']];
            }
            $staff=$this->rows('SELECT * FROM rota_staff ORDER BY id'.$lock);
            $staffById=array_column($staff,null,'id');
            foreach($manifest['staff_baselines'] as $id=>$baseline) {
                if(!isset($staffById[$id])||self::digest($staffById[$id])!==self::digest($baseline))throw new RuntimeException('A reviewed rota staff record changed: '.$id);
            }
            $assignments=$this->rows('SELECT * FROM rota_staff_assignments ORDER BY staff_id,starts_on,id'.$lock);
            $assignmentsByStaff=[];foreach($assignments as $row)$assignmentsByStaff[$row['staff_id']][]=$row;
            foreach($manifest['assignment_baselines'] as $id=>$baseline) {
                if(self::digest($assignmentsByStaff[$id]??[])!==self::digest($baseline))throw new RuntimeException('A reviewed position timeline changed: '.$id);
            }
            $types=array_column($this->rows('SELECT id,code,active FROM rota_shift_types ORDER BY id'.$lock),null,'code');
            $existing=$this->rows("SELECT * FROM rota_entries WHERE shift_date>='2025-01-01' AND shift_date<'2026-05-01' ORDER BY id".$lock);
            $texts=$this->rows("SELECT * FROM rota_cell_notes WHERE shift_date>='2025-01-01' AND shift_date<'2026-05-01' ORDER BY id".$lock);
            if(self::digest($existing)!==$manifest['existing_entries_sha256']||self::digest($texts)!==$manifest['existing_text_sha256'])throw new RuntimeException('Existing historical cells changed since the reviewed dry run.');
            $protected=$this->protectedFingerprint();
            $occupied=[];foreach([...$existing,...$texts] as $row)$occupied[$this->slot($row)]=$row;
            $cleared=[];foreach($this->rows("SELECT DISTINCT staff_id,shift_date FROM rota_audit_log WHERE shift_date>='2025-01-01' AND shift_date<'2026-05-01' AND action IN ('cell_cleared','entry_cleared')".$lock) as $row)$cleared[$this->slot($row)]=true;
            $overrides=[];foreach($manifest['overrides'] as $row)$overrides[$this->slot($row)]=$row;
            $newCells=[];$updates=[];
            $report=['mode'=>$apply?'apply':'dry-run','source_sha256'=>self::SOURCE_SHA,'source_cells'=>count($manifest['cells']),
                'shifts_added'=>0,'text_cells_added'=>0,'preserved_existing_cells'=>0,'preserved_cleared_cells'=>0,
                'approved_conflicts_updated'=>0,'day_notes_added'=>0,'preserved_day_notes'=>0,'historical_positions_updated'=>0,
                'temporary_periods_added'=>0,'historical_staff_created'=>0,'months'=>[]];
            foreach($manifest['cells'] as $cell) {
                $key=$this->slot($cell);
                if(isset($occupied[$key])) {
                    if(isset($overrides[$key])) {
                        $old=$occupied[$key];$override=$overrides[$key];
                        if(self::digest($old)!==self::digest($override['before'])||$cell['kind']!=='shift'||$cell['type_code']!==$override['type_code'])throw new RuntimeException('An approved conflict no longer matches its reviewed baseline.');
                        $type=$types[$cell['type_code']]??null;if(!$type||!$type['active'])throw new RuntimeException('An approved shift type is unavailable.');
                        $updates[]=['id'=>$old['id'],'staff_id'=>$old['staff_id'],'shift_date'=>$old['shift_date'],'shift_type_id'=>(int)$type['id'],'display_code'=>$cell['display_code'],'old'=>$old];
                    } else $report['preserved_existing_cells']++;
                    continue;
                }
                if(isset($cleared[$key])){$report['preserved_cleared_cells']++;continue;}
                if($cell['kind']==='shift') {
                    $type=$types[$cell['type_code']]??null;if(!$type||!$type['active'])throw new RuntimeException('A source shift type is unavailable: '.$cell['type_code']);
                    $cell['shift_type_id']=(int)$type['id'];$report['shifts_added']++;
                } else $report['text_cells_added']++;
                $newCells[]=$cell;$month=substr($cell['shift_date'],0,7);$report['months'][$month][$cell['kind']]=($report['months'][$month][$cell['kind']]??0)+1;
            }
            if(count($updates)!==count($overrides))throw new RuntimeException('An approved conflict was not found in the source.');
            $report['approved_conflicts_updated']=count($updates);
            $historyPlans=[];
            foreach($manifest['histories'] as $history) {
                $original=$assignmentsByStaff[$history['staff_id']]??[];
                $historyPlans[]=['staff_id'=>$history['staff_id'],'original'=>$original,'segments'=>RotaWorkbookImport::splice($original,$history,true)];
            }
            $report['historical_positions_updated']=count($historyPlans);
            $periods=[];
            foreach($manifest['temporary_periods'] as $period) {
                $staffRow=$staffById[$period['staff_id']]??null;
                if(!$staffRow||!$staffRow['active']||!$staffRow['is_temporary'])throw new RuntimeException('An existing temporary staff record is unavailable.');
                foreach($assignmentsByStaff[$period['staff_id']]??[] as $old)if($old['starts_on']<=$period['ends_on']&&($old['ends_on']===null||$old['ends_on']>=$period['starts_on']))throw new RuntimeException('A proposed temporary cover period overlaps an existing period.');
                $periods[]=$period;
            }
            $report['temporary_periods_added']=count($periods);
            $newDays=[];
            $dayRows=$this->rows("SELECT * FROM rota_day_notes WHERE shift_date<='2026-04-30' AND COALESCE(note_ends_on,shift_date)>='2025-01-01' ORDER BY shift_date".$lock);
            if(self::digest($dayRows)!==$manifest['existing_day_notes_sha256'])throw new RuntimeException('Day details changed since inspection.');
            $editedDays=array_column($this->rows("SELECT DISTINCT shift_date FROM rota_audit_log WHERE shift_date>='2025-01-01' AND shift_date<'2026-05-01' AND action='day_settings_saved'".$lock),'shift_date');
            foreach($manifest['day_notes'] as $day) {
                $taken=in_array($day['shift_date'],$editedDays,true);
                foreach($dayRows as $old)if($old['shift_date']<=$day['shift_date']&&($old['note_ends_on']??$old['shift_date'])>=$day['shift_date'])$taken=true;
                if($taken)$report['preserved_day_notes']++;else$newDays[]=$day;
            }
            $report['day_notes_added']=count($newDays);$report['historical_staff_created']=count($manifest['new_staff']);
            // Validate ownership in the preview too, including symbolic IDs for
            // any extra historical row. Vacancies cannot acquire real shifts.
            $planned=[];$changed=array_column($historyPlans,null,'staff_id');
            foreach($assignmentsByStaff as $id=>$rows)foreach(($changed[$id]['segments']??$rows) as $row)$planned[]=['staff_id'=>$id,...$row];
            foreach($periods as $period)$planned[]=$period;
            foreach($manifest['new_staff'] as $key=>$definition)foreach($definition['assignments'] as $period)$planned[]=['staff_id'=>$key,...$period];
            $this->verifyOwners($newCells,$planned);
            if(!$apply){$this->db->rollBack();return $report;}
            $newIds=[];
            foreach($manifest['new_staff'] as $key=>$definition) {
                $this->db->prepare('INSERT INTO rota_staff (display_name,team_label,display_order,active,is_temporary,description) VALUES (?,?,?,1,?,?)')
                    ->execute([$definition['display_name'],$definition['team_label'],$definition['display_order'],(int)$definition['is_temporary'],$definition['description']]);
                $newIds[$key]=(int)$this->db->lastInsertId();
            }
            $insertAssignment=$this->db->prepare('INSERT INTO rota_staff_assignments (staff_id,user_id,display_name,team_label,is_vacant,starts_on,ends_on,changed_by_user_id) VALUES (?,?,?,?,?,?,?,NULL)');
            $insertPeriod=static function(int $id,array $row) use($insertAssignment):void {$insertAssignment->execute([$id,$row['user_id'],$row['display_name'],$row['team_label'],(int)$row['is_vacant'],$row['starts_on'],$row['ends_on']]);};
            foreach($historyPlans as $plan)foreach($plan['segments'] as $segment) {
                if($segment['id']===null)$insertPeriod((int)$plan['staff_id'],$segment);
                else {
                    $original=array_column($plan['original'],null,'id')[$segment['id']];
                    if($original['starts_on']!==$segment['starts_on']||$original['ends_on']!==$segment['ends_on'])$this->db->prepare('UPDATE rota_staff_assignments SET starts_on=?,ends_on=? WHERE id=? AND staff_id=?')->execute([$segment['starts_on'],$segment['ends_on'],$segment['id'],$plan['staff_id']]);
                }
            }
            foreach($periods as $period)$insertPeriod((int)$period['staff_id'],$period);
            foreach($manifest['new_staff'] as $key=>$definition)foreach($definition['assignments'] as $period)$insertPeriod($newIds[$key],$period);
            $insertShift=$this->db->prepare('INSERT INTO rota_entries (staff_id,shift_date,shift_type_id,display_code,note,confirmed,extra_duty,shift_swap,pattern_changed,pending_confirmation,updated_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,NULL)');
            $insertText=$this->db->prepare('INSERT INTO rota_cell_notes (staff_id,shift_date,content) VALUES (?,?,?)');
            foreach($newCells as &$cell) {
                $cell['staff_id']=$newIds[$cell['staff_id']]??$cell['staff_id'];
                if($cell['kind']==='shift')$insertShift->execute([$cell['staff_id'],$cell['shift_date'],$cell['shift_type_id'],$cell['display_code'],$cell['note']?:null,(int)$cell['confirmed'],(int)$cell['extra_duty'],(int)$cell['shift_swap'],(int)$cell['pattern_changed'],(int)$cell['pending_confirmation']]);
                else $insertText->execute([$cell['staff_id'],$cell['shift_date'],$cell['content']]);
            }unset($cell);
            foreach($updates as $update)$this->db->prepare('UPDATE rota_entries SET shift_type_id=?,display_code=? WHERE id=?')->execute([$update['shift_type_id'],$update['display_code'],$update['id']]);
            $insertDay=$this->db->prepare('INSERT INTO rota_day_notes (shift_date,note) VALUES (?,?)');foreach($newDays as $day)$insertDay->execute([$day['shift_date'],$day['note']]);
            foreach($report['months'] as $month=>$counts)$this->audit(null,$month.'-01',sprintf('Legacy rota history: %d shifts and %d text entries imported for %s; source workbook retained.', $counts['shift']??0,$counts['text']??0,$month));
            foreach($updates as $update)$this->audit((int)$update['staff_id'],$update['shift_date'],'Legacy rota history: applied the explicitly reviewed workbook conflict correction.');
            $this->verify($manifest,$existing,$texts,$updates,$newCells,$newDays,$staff,$assignments,$newIds,$historyPlans,$periods);
            if($this->protectedFingerprint()!==$protected)throw new RuntimeException('Protected data changed; rolling back the historical import.');
            $report['new_staff_ids']=$newIds;$report['committed']=true;
            $this->db->prepare('INSERT INTO hub_portal_settings (setting_key,setting_value) VALUES (?,?)')->execute([self::MARKER,json_encode(['payload_sha256'=>$payloadHash,'result'=>$report],JSON_THROW_ON_ERROR)]);
            $this->db->commit();return $report;
        } catch(Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
        finally{if($locked)$this->db->query("SELECT RELEASE_LOCK('erc-rota-history-2025-2026')");}
    }

    private function protectedFingerprint():string
    {
        $queries=["SELECT * FROM rota_entries WHERE shift_date<'2025-01-01' OR shift_date>='2026-05-01' ORDER BY id",
            "SELECT * FROM rota_cell_notes WHERE shift_date<'2025-01-01' OR shift_date>='2026-05-01' ORDER BY id",
            "SELECT * FROM rota_day_notes WHERE shift_date<'2025-01-01' OR shift_date>='2026-05-01' ORDER BY shift_date",
            'SELECT * FROM rota_shift_types ORDER BY id','SELECT * FROM rota_private_notes ORDER BY id',
            'SELECT * FROM rota_private_note_replies ORDER BY id','SELECT * FROM rota_private_note_reads ORDER BY note_id,user_id',
            'SELECT * FROM rota_supplementary_day_notes ORDER BY row_id,shift_date','SELECT * FROM hub_leave_rota_changes ORDER BY id',
            'SELECT * FROM hub_leave_hours_entries ORDER BY id','SELECT * FROM hub_rota_hours_deductions ORDER BY staff_id,shift_date,entry_type,hours_entry_id',
            'SELECT * FROM hub_rota_sick_leave ORDER BY staff_id,shift_date','SELECT * FROM hub_leave_entitlements ORDER BY user_id,leave_year',
            'SELECT * FROM hub_leave_balance_audit ORDER BY id','SELECT * FROM hub_leave_hours_cancellations ORDER BY hours_entry_id',
            'SELECT * FROM hub_notifications ORDER BY id'];
        $hash=hash_init('sha256');foreach($queries as $query)hash_update($hash,$query.self::digest($this->rows($query)));return hash_final($hash);
    }

    private function validate(array $manifest,string $payloadHash):void
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$payloadHash)||($manifest['format']??'')!=='erc-hub-rota-history-2025-2026-v1'||($manifest['source_sha256']??'')!==self::SOURCE_SHA
            ||($manifest['starts_on']??'')!=='2025-01-01'||($manifest['ends_on']??'')!=='2026-04-30'||empty($manifest['reviewed_decisions']))throw new RuntimeException('Invalid or unreviewed historical manifest.');
        $seen=[];
        foreach($manifest['cells'] as $cell) {
            $date=$cell['shift_date'];$parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
            if(!$parsed||$parsed->format('Y-m-d')!==$date||$date<'2025-01-01'||$date>'2026-04-30'||isset($seen[$this->slot($cell)]))throw new RuntimeException('Duplicate or out-of-scope source cell.');
            if(!isset($manifest['staff_baselines'][$cell['staff_id']])&&!isset($manifest['new_staff'][$cell['staff_id']]))throw new RuntimeException('Unreviewed target staff record.');
            if($cell['kind']==='shift') {
                if(trim($cell['display_code'])===''||mb_strlen($cell['display_code'])>12||mb_strlen($cell['note'])>1000)throw new RuntimeException('Source shift exceeds supported fields.');
                foreach(['confirmed','extra_duty','shift_swap','pattern_changed','pending_confirmation'] as $flag)if(!is_bool($cell[$flag]))throw new RuntimeException('Invalid source shift flag.');
            } elseif($cell['kind']!=='text'||trim($cell['content'])===''||mb_strlen($cell['content'])>500)throw new RuntimeException('Invalid source text.');
            $seen[$this->slot($cell)]=true;
        }
        if(count($seen)!==$manifest['expected_source_cells'])throw new RuntimeException('Historical cell count changed.');
        $historyIds=[];
        foreach($manifest['histories'] as $history) {
            if(!isset($manifest['staff_baselines'][$history['staff_id']],$manifest['assignment_baselines'][$history['staff_id']])||isset($historyIds[$history['staff_id']])||$history['starts_on']!=='2025-01-01'||$history['ends_on']!=='2026-04-30')throw new RuntimeException('An occupant timeline is out of scope.');
            $historyIds[$history['staff_id']]=true;
            $prior=null;
            foreach($history['segments'] as $segment) {
                if(!self::validDate($segment['starts_on'])||!self::validDate($segment['ends_on'])||$segment['starts_on']<$history['starts_on']||$segment['ends_on']>$history['ends_on']||$segment['ends_on']<$segment['starts_on']||($prior!==null&&$prior>=$segment['starts_on'])||!is_bool($segment['is_vacant'])||trim($segment['display_name'])==='')throw new RuntimeException('Invalid historical occupant period.');
                $prior=$segment['ends_on'];
            }
        }
        foreach($manifest['temporary_periods'] as $period)if(!in_array($period['staff_id'],[4394,4398],true)||!isset($manifest['assignment_baselines'][$period['staff_id']])||!self::validDate($period['starts_on'])||!self::validDate($period['ends_on'])||$period['starts_on']<'2025-01-01'||$period['ends_on']>'2026-04-30'||$period['ends_on']<$period['starts_on'])throw new RuntimeException('Unreviewed temporary cover period.');
        foreach($manifest['new_staff'] as $definition)foreach($definition['assignments'] as $period)if(!self::validDate($period['starts_on'])||!self::validDate($period['ends_on'])||$period['starts_on']<'2025-01-01'||$period['ends_on']>'2026-04-30'||$period['ends_on']<$period['starts_on'])throw new RuntimeException('An additional historical row escapes the import period.');
        $dates=[];foreach($manifest['day_notes'] as $day) {
            if(!self::validDate($day['shift_date'])||$day['shift_date']<'2025-01-01'||$day['shift_date']>'2026-04-30'||isset($dates[$day['shift_date']])||trim($day['note'])===''||mb_strlen($day['note'])>1000)throw new RuntimeException('Invalid historical day details.');
            $dates[$day['shift_date']]=true;
        }
    }

    private function verify(array $manifest,array $oldEntries,array $oldTexts,array $updates,array $newCells,array $newDays,array $oldStaff,array $oldAssignments,array $newIds,array $historyPlans,array $periods):void
    {
        $updated=array_column($updates,null,'id');
        foreach($oldEntries as $old) {
            $saved=$this->rows('SELECT * FROM rota_entries WHERE id=?',[$old['id']])[0];
            foreach($old as $field=>$value) {
                if(isset($updated[$old['id']])&&$field==='updated_at')continue;
                $expected=isset($updated[$old['id']])&&in_array($field,['shift_type_id','display_code'],true)?$updated[$old['id']][$field]:$value;
                if($saved[$field]!==$expected)throw new RuntimeException('An existing shift was unexpectedly changed.');
            }
        }
        foreach($oldTexts as $old)if($this->rows('SELECT * FROM rota_cell_notes WHERE id=?',[$old['id']])[0]!==$old)throw new RuntimeException('Existing text was overwritten.');
        foreach($oldStaff as $old)if($this->rows('SELECT * FROM rota_staff WHERE id=?',[$old['id']])[0]!==$old)throw new RuntimeException('A current staff record was changed.');
        foreach($newCells as $cell) {
            $table=$cell['kind']==='shift'?'rota_entries':'rota_cell_notes';$saved=$this->rows('SELECT * FROM '.$table.' WHERE staff_id=? AND shift_date=?',[$cell['staff_id'],$cell['shift_date']])[0]??null;
            if(!$saved)throw new RuntimeException('An imported cell is missing.');
            $fields=$cell['kind']==='shift'?['shift_type_id','display_code','note','confirmed','extra_duty','shift_swap','pattern_changed','pending_confirmation']:['content'];
            foreach($fields as $field)if(($field==='note'?($saved[$field]??''):$saved[$field])!==(is_bool($cell[$field])?(int)$cell[$field]:$cell[$field]))throw new RuntimeException('An imported cell failed source reconciliation.');
        }
        foreach($newDays as $day)if(($this->rows('SELECT note FROM rota_day_notes WHERE shift_date=?',[$day['shift_date']])[0]['note']??null)!==$day['note'])throw new RuntimeException('A day detail failed source reconciliation.');
        // Every original assignment ID must survive. Outside the requested
        // dates, the occupant and its account must remain exactly the same.
        $newAssignments=$this->rows('SELECT * FROM rota_staff_assignments ORDER BY staff_id,starts_on,id');$byId=array_column($newAssignments,null,'id');
        foreach($oldAssignments as $old) {
            if(!isset($byId[$old['id']]))throw new RuntimeException('An original assignment ID was removed.');
            foreach(['staff_id','user_id','display_name','team_label','is_vacant','changed_by_user_id'] as $field)if($byId[$old['id']][$field]!==$old[$field])throw new RuntimeException('An existing assignment identity was changed.');
            $outside=[];
            if($old['starts_on']<'2025-01-01')$outside[]=[$old['starts_on'],min($old['ends_on']??'9999-12-31','2024-12-31')];
            if(($old['ends_on']??'9999-12-31')>'2026-04-30')$outside[]=[max($old['starts_on'],'2026-05-01'),$old['ends_on']??'9999-12-31'];
            foreach($outside as [$start,$end]) {
                $pieces=array_values(array_filter($newAssignments,static fn($row)=>(int)$row['staff_id']===(int)$old['staff_id']&&$row['starts_on']<=$end&&($row['ends_on']??'9999-12-31')>=$start));
                $cursor=$start;
                foreach($pieces as $piece) {
                    if($piece['starts_on']>$cursor)throw new RuntimeException('An outside occupant interval has a gap.');
                    foreach(['user_id','display_name','team_label','is_vacant'] as $field)if($piece[$field]!==$old[$field])throw new RuntimeException('An outside occupant changed.');
                    if(($piece['ends_on']??'9999-12-31')>=$end){$cursor=null;break;}
                    $cursor=(new DateTimeImmutable($piece['ends_on']))->modify('+1 day')->format('Y-m-d');
                }
                if($cursor!==null)throw new RuntimeException('An outside occupant interval was truncated.');
            }
        }
        $last=[];foreach($newAssignments as $row) {
            $id=$row['staff_id'];if(isset($last[$id])&&($last[$id]['ends_on']??'9999-12-31')>=$row['starts_on'])throw new RuntimeException('Rota assignments overlap.');$last[$id]=$row;
        }
        $this->verifyOwners($newCells,$newAssignments);
    }

    private static function validDate(string $date):bool
    {
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        return $parsed!==false&&$parsed->format('Y-m-d')===$date;
    }

    private function verifyOwners(array $cells,array $assignments):void
    {
        $ordered=$assignments;
        usort($ordered,static fn($a,$b)=>strcmp((string)$a['staff_id'],(string)$b['staff_id'])?:strcmp($a['starts_on'],$b['starts_on']));
        $last=[];
        foreach($ordered as $row){$id=$row['staff_id'];if(isset($last[$id])&&($last[$id]['ends_on']??'9999-12-31')>=$row['starts_on'])throw new RuntimeException('Planned rota assignments overlap: '.$id);$last[$id]=$row;}
        $errors=[];
        foreach($cells as $cell) {
            $owners=array_values(array_filter($assignments,static fn($row)=>(string)$row['staff_id']===(string)$cell['staff_id']&&$row['starts_on']<=$cell['shift_date']&&($row['ends_on']===null||$row['ends_on']>=$cell['shift_date'])));
            $ref=$this->slot($cell);
            if(count($owners)!==1){$errors[]='No unique dated owner: '.$ref;continue;}
            if($cell['kind']==='shift'&&!in_array($cell['type_code'],['XX','XXN'],true)&&$owners[0]['is_vacant'])$errors[]='Working/leave entry on a vacant position: '.$ref;
        }
        if($errors)throw new RuntimeException(implode('; ',$errors));
    }
}
