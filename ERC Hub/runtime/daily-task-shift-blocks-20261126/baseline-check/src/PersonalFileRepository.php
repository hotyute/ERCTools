<?php
declare(strict_types=1);
namespace ERCHub;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/AttachmentFile.php';

/** Confidential employee dossiers. Source modules retain ownership of their records. */
final class PersonalFileRepository
{
    public const SECTIONS = [
        'recruitment' => 'Recruitment & Joining', 'employment' => 'Contracts & Employment',
        'appointments' => 'Appointments & Service History', 'training' => 'Training & Qualifications',
        'performance' => 'Appraisals & Development', 'awards' => 'Recognition & Awards',
        'absence' => 'Leave & Absence', 'pay' => 'Pay, Benefits & Pension',
        'vetting' => 'Vetting & Right to Work', 'conduct' => 'Conduct & Discipline',
        'grievance' => 'Grievances & Investigations', 'welfare' => 'Welfare & Support',
        'health' => 'Occupational Health & Adjustments', 'equipment' => 'Equipment & Property',
        'correspondence' => 'Correspondence & Interviews', 'exit' => 'Leaving & Handover',
    ];
    public const STATUSES = ['open' => 'Open', 'in_progress' => 'In Progress', 'filed' => 'Filed', 'completed' => 'Completed', 'not_applicable' => 'Not Applicable', 'withdrawn' => 'Withdrawn'];
    public const RESTRICTED = ['pay', 'vetting', 'conduct', 'grievance', 'welfare', 'health'];
    public const PROFILE_FIELDS = [
        'legal_name' => 'Legal Name', 'preferred_name' => 'Preferred Name', 'date_of_birth' => 'Date of Birth',
        'personal_email' => 'Personal Email', 'phone' => 'Telephone', 'address' => 'Home Address',
        'emergency_name' => 'Emergency Contact', 'emergency_relationship' => 'Relationship', 'emergency_phone' => 'Emergency Telephone',
        'second_emergency_name' => 'Second Emergency Contact', 'second_emergency_phone' => 'Second Emergency Telephone',
        'department' => 'Department / Team', 'job_title' => 'Job Title', 'work_location' => 'Work Location',
        'employment_type' => 'Employment Type', 'contracted_hours' => 'Contracted Hours', 'probation_ends_on' => 'Probation Review Date',
        'originals_location' => 'Original Paper Documents Held At',
    ];
    private const TEMPLATES = [
        'starter' => ['Recruitment & Joining', [
            ['recruitment','Offer & Contract Accepted'], ['vetting','Identity & Right to Work Checked'],
            ['recruitment','References Reviewed'], ['recruitment','Emergency Contacts Confirmed'],
            ['training','Induction & Mandatory Training'], ['equipment','Equipment Issued'], ['employment','Probation Review'],
        ]],
        'review' => ['Periodic File Review', [
            ['employment','Personal & Employment Details Reviewed'], ['training','Qualifications & Renewals Reviewed'],
            ['performance','Appraisal & Development Review'], ['equipment','Equipment Register Reviewed'],
        ]],
        'leaver' => ['Leaving & Handover', [
            ['exit','Leaving Date & Reason Recorded'], ['exit','Work Handover Completed'], ['equipment','Equipment Returned'],
            ['exit','Account & Access Closure Arranged'], ['exit','Final Pay & Leave Reconciliation'], ['exit','Retention Review Scheduled'],
        ]],
    ];

    public function __construct(private readonly PDO $db, private readonly string $storagePath = '') {}
    public static function canView(array $actor): bool { return (int)($actor['id'] ?? 0) > 0 && ($actor['position'] ?? '') !== 'Observer' && (($actor['position'] ?? '') === 'Administrator' || !empty($actor['can_view_personal_files']) || !empty($actor['can_manage_personal_files'])); }
    public static function canManage(array $actor): bool { return self::canView($actor) && (($actor['position'] ?? '') === 'Administrator' || !empty($actor['can_manage_personal_files'])); }
    public static function canRestricted(array $actor): bool { return self::canView($actor) && (($actor['position'] ?? '') === 'Administrator' || !empty($actor['can_view_restricted_personal_files'])); }
    private function access(array $actor, bool $write = false): void { if (!($write ? self::canManage($actor) : self::canView($actor))) throw new RuntimeException('You do not have permission to ' . ($write ? 'manage' : 'view') . ' Personal Files.', 403); }
    private function sensitive(array $actor, bool $restricted): void { if ($restricted && !self::canRestricted($actor)) throw new RuntimeException('This record requires the Restricted P-Files power.', 403); }
    private function query(string $sql, array $args = []): \PDOStatement { $q=$this->db->prepare($sql); $q->execute($args); return $q; }
    private function now(): string { return gmdate('Y-m-d H:i:s'); }
    private function text(mixed $value, int $length): string { if (!is_scalar($value) && $value !== null) throw new InvalidArgumentException('Enter valid text.'); $text=trim((string)$value); if (mb_strlen($text)>$length || str_contains($text,"\0")) throw new InvalidArgumentException("Keep this field within $length characters."); return $text; }
    private function date(mixed $raw): ?string { $v=$this->text($raw,10); if ($v==='') return null; $d=DateTimeImmutable::createFromFormat('!Y-m-d',$v); if (!$d || $d->format('Y-m-d')!==$v) throw new InvalidArgumentException('Choose a valid date.'); return $v; }
    private function json(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
    private function transaction(callable $work): mixed { $this->db->beginTransaction(); try { $result=$work(); $this->db->commit(); return $result; } catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; } }
    private function revision(array $row,array $input): void { if (!isset($input['revision']) || (int)$input['revision']!==(int)$row['revision']) throw new RuntimeException('This file changed while you were editing. Reload it and review your changes.',409); }
    private function file(int $id, bool $lock=false): array { return $this->query('SELECT * FROM hub_personnel_files WHERE id=?'.($lock?' FOR UPDATE':''),[$id])->fetch() ?: throw new RuntimeException('Personal File not found.',404); }
    private function writable(array $file): void { if ($file['archived_at']) throw new InvalidArgumentException('Restore this archived file before changing its contents.'); }
    private function actorName(array $actor): string { return mb_substr((string)($actor['display_name']??$actor['username']??('Account #'.$actor['id'])),0,160); }
    private function audit(int $id,array $actor,string $action,string $summary,array $details=[],bool $restricted=false,?int $record=null): void { $this->query('INSERT INTO hub_personnel_activity(file_id,record_id,action,summary,details_json,restricted,actor_name,actor_user_id,created_at) VALUES(?,?,?,?,?,?,?,?,?)',[$id,$record,$action,$summary,$this->json($details),(int)$restricted,$this->actorName($actor),(int)$actor['id'],$this->now()]); }
    private function account(mixed $id): ?int { $id=(int)$id; if (!$id) return null; if (!$this->query('SELECT id FROM users WHERE id=?',[$id])->fetchColumn()) throw new InvalidArgumentException('Choose an existing account.'); return $id; }
    private function owner(mixed $id): ?int { $id=$this->account($id); if ($id && !$this->query('SELECT id FROM users WHERE id=? AND active=1',[$id])->fetchColumn()) throw new InvalidArgumentException('Choose an active file owner.'); return $id; }
    private function normalFile(array $input,array $old=[]): array {
        $name=$this->text($input['employee_name']??$old['employee_name']??'',160); if ($name==='') throw new InvalidArgumentException('Enter the employee’s name.');
        $status=(string)($input['employment_status']??$old['employment_status']??'active'); if (!in_array($status,['joining','active','leaver','left'],true)) throw new InvalidArgumentException('Choose an employment status.');
        $profile=[]; $raw=$input['profile']??json_decode($old['profile_json']??'{}',true); if (!is_array($raw)) throw new InvalidArgumentException('Enter valid employee details.');
        foreach (self::PROFILE_FIELDS as $key=>$label) { $profile[$key]=$this->text($raw[$key]??'', $key==='address'?2000:250); if (in_array($key,['date_of_birth','probation_ends_on'],true)) $profile[$key]=$this->date($profile[$key]); }
        if ($profile['personal_email']!=='' && !filter_var($profile['personal_email'],FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid personal email address.');
        $result=['user_id'=>$this->account($input['user_id']??$old['user_id']??null),'employee_name'=>$name,'employee_number'=>$this->text($input['employee_number']??$old['employee_number']??'',60),'employment_status'=>$status];
        foreach (['joined_on','left_on','review_on','retention_review_on'] as $key) $result[$key]=$this->date($input[$key]??$old[$key]??'');
        if ($result['joined_on'] && $result['left_on'] && $result['left_on']<$result['joined_on']) throw new InvalidArgumentException('The leaving date must be on or after the joining date.');
        if ($profile['date_of_birth'] && $profile['date_of_birth']>date('Y-m-d')) throw new InvalidArgumentException('Date of birth cannot be in the future.');
        $result['owner_user_id']=$this->owner($input['owner_user_id']??$old['owner_user_id']??null); $result['profile_json']=$this->json($profile); $result['legal_hold']=(int)filter_var($input['legal_hold']??$old['legal_hold']??false,FILTER_VALIDATE_BOOL); return $result;
    }
    public function overview(array $actor): array {
        $this->access($actor); $restricted=self::canRestricted($actor)?'1=1':'r.restricted=0';
        $files=$this->query("SELECT f.id,f.user_id,f.employee_name,f.employee_number,f.employment_status,f.joined_on,f.left_on,f.review_on,f.retention_review_on,f.legal_hold,f.archived_at,f.revision,f.updated_at,u.active AS account_active,u.initials,u.avatar_colour,
            (SELECT COUNT(*) FROM hub_personnel_records r WHERE r.file_id=f.id AND $restricted AND r.status IN ('open','in_progress')) AS open_records
            FROM hub_personnel_files f LEFT JOIN users u ON u.id=f.user_id ORDER BY f.employee_name,f.id")->fetchAll();
        foreach($files as &$file) $file['reference']=sprintf('PF-%06d',$file['id']); unset($file);
        $accounts=self::canManage($actor)?$this->query('SELECT id,display_name,username,position,active FROM users ORDER BY active DESC,display_name,username')->fetchAll():[];
        $actions=$this->query("SELECT r.id,r.file_id,r.title,r.section_key,r.status,r.event_on,r.due_on,r.expires_on,r.owner_user_id,f.employee_name FROM hub_personnel_records r JOIN hub_personnel_files f ON f.id=r.file_id WHERE f.archived_at IS NULL AND $restricted AND r.status NOT IN ('withdrawn','not_applicable') AND ((r.status IN ('open','in_progress') AND r.due_on IS NOT NULL) OR r.expires_on IS NOT NULL) ORDER BY COALESCE(r.due_on,r.expires_on),r.id LIMIT 500")->fetchAll();
        return ['files'=>$files,'accounts'=>$accounts,'actions'=>$actions,'sections'=>self::SECTIONS,'statuses'=>self::STATUSES,'restricted_sections'=>self::RESTRICTED,'profile_fields'=>self::PROFILE_FIELDS,'templates'=>array_map(static fn($t)=>$t[0],self::TEMPLATES),'can_manage'=>self::canManage($actor),'can_restricted'=>self::canRestricted($actor),'today'=>date('Y-m-d')];
    }
    public function detail(int $id,array $actor,bool $audit=true): array {
        $this->access($actor); $file=$this->file($id); $file['reference']=sprintf('PF-%06d',$id); $file['profile']=json_decode($file['profile_json'],true,32,JSON_THROW_ON_ERROR); unset($file['profile_json']);
        $where=self::canRestricted($actor)?'1=1':'restricted=0';
        $file['records']=$this->query("SELECT * FROM hub_personnel_records WHERE file_id=? AND $where ORDER BY pinned DESC,event_on DESC,id DESC",[$id])->fetchAll();
        foreach($file['records'] as &$record) $record['reference']=sprintf('PF-%06d/E%06d',$id,$record['id']); unset($record);
        $file['documents']=$this->documents($id,$actor);
        $file['activity']=$this->history($id,$actor);
        if ($audit) $this->audit($id,$actor,'viewed','File Opened');
        return $file;
    }
    public function history(int $id,array $actor,int $before=0): array {
        $this->access($actor); $this->file($id); $params=[$id]; $where=self::canRestricted($actor)?'1=1':'a.restricted=0';
        // A previously standard record may have become restricted. Hide its entire history.
        if(!self::canRestricted($actor)) $where.=' AND (a.record_id IS NULL OR r.restricted=0)';
        if($before>0){$where.=' AND a.id<?';$params[]=$before;}
        return $this->query("SELECT a.id,a.action,a.summary,a.details_json,a.created_at,a.record_id,a.actor_name AS actor FROM hub_personnel_activity a LEFT JOIN hub_personnel_records r ON r.id=a.record_id WHERE a.file_id=? AND $where ORDER BY a.id DESC LIMIT 100",$params)->fetchAll();
    }
    public function saveFile(?int $id,array $input,array $actor): array {
        $this->access($actor,true);
        $id=$this->transaction(function()use($id,$input,$actor){
            $old=$id?$this->file($id,true):[]; if($old){$this->revision($old,$input);$this->writable($old);}
            $values=$this->normalFile($input,$old);
            if($values['user_id'] && $this->query('SELECT id FROM hub_personnel_files WHERE user_id=? AND id<>?',[$values['user_id'],$id??0])->fetchColumn()) throw new InvalidArgumentException('This account already has a P-File. Open its existing file.');
            $now=$this->now();
            if($id){$sets=implode(',',array_map(static fn($key)=>"$key=?",array_keys($values)));$this->query("UPDATE hub_personnel_files SET $sets,revision=revision+1,updated_at=? WHERE id=?",[...array_values($values),$now,$id]);}
            else{$this->query('INSERT INTO hub_personnel_files('.implode(',',array_keys($values)).',created_by_user_id,created_at,updated_at) VALUES('.implode(',',array_fill(0,count($values)+3,'?')).')',[...array_values($values),(int)$actor['id'],$now,$now]);$id=(int)$this->db->lastInsertId();}
            $this->audit($id,$actor,$old?'file_updated':'file_created',$old?'Employee Details Updated':'Personal File Opened',['before'=>$old?:null,'after'=>$values]);return $id;
        });return $this->detail($id,$actor,false);
    }
    public function fileAction(int $id,string $action,array $input,array $actor): array {
        $this->access($actor,true);$this->transaction(function()use($id,$action,$input,$actor){$file=$this->file($id,true);$this->revision($file,$input);
            if(!in_array($action,['archive','restore','review'],true))throw new InvalidArgumentException('Choose a valid file action.');
            if($action==='review'){$this->writable($file);$next=$this->date($input['review_on']??'');if(!$next||$next<=date('Y-m-d'))throw new InvalidArgumentException('Set the next review date in the future.');$this->query('UPDATE hub_personnel_files SET review_on=?,revision=revision+1,updated_at=? WHERE id=?',[$next,$this->now(),$id]);}
            else $this->query('UPDATE hub_personnel_files SET archived_at=?,revision=revision+1,updated_at=? WHERE id=?',[$action==='archive'?$this->now():null,$this->now(),$id]);
            $reason=$this->text($input['reason']??'',1000);if($reason==='')throw new InvalidArgumentException('Record a reason for this action.');$this->audit($id,$actor,$action,match($action){'archive'=>'File Archived','restore'=>'File Restored',default=>'File Review Completed'},['reason'=>$reason,'next_review'=>$input['review_on']??null]);
        });return $this->detail($id,$actor,false);
    }
    private function record(int $file,int $id,array $actor,bool $lock=false): array {
        $row=$this->query('SELECT * FROM hub_personnel_records WHERE id=? AND file_id=?'.($lock?' FOR UPDATE':''),[$id,$file])->fetch()?:throw new RuntimeException('Record not found.',404);$this->sensitive($actor,(bool)$row['restricted']);return $row;
    }
    public function saveRecord(int $fileId,?int $id,array $input,array $actor): array {
        $this->access($actor,true);$this->transaction(function()use($fileId,$id,$input,$actor){$file=$this->file($fileId,true);$this->writable($file);$old=$id?$this->record($fileId,$id,$actor,true):[];if($old)$this->revision($old,$input);
            $get=static fn($key,$default='')=>$input[$key]??$old[$key]??$default;
            $section=(string)$get('section_key','employment');if(!isset(self::SECTIONS[$section]))throw new InvalidArgumentException('Choose a record section.');
            $restricted=in_array($section,self::RESTRICTED,true)||filter_var($get('restricted',false),FILTER_VALIDATE_BOOL);$this->sensitive($actor,$restricted);
            // Once restricted, an enclosure and its earlier versions cannot be downgraded.
            if(!empty($old['restricted'])&&!$restricted)throw new InvalidArgumentException('Restricted records must remain restricted.');
            $title=$this->text($get('title'),200);if($title==='')throw new InvalidArgumentException('Enter a record title.');$status=(string)$get('status','open');if(!isset(self::STATUSES[$status]))throw new InvalidArgumentException('Choose a valid record status.');
            $reason=$this->text($input['reason']??'',1000);if($old&&$reason==='')throw new InvalidArgumentException('Explain this amendment.');
            if($file['legal_hold'] && $status==='withdrawn')throw new InvalidArgumentException('This file is on a preservation hold. Records cannot be withdrawn.');
            $values=['section_key'=>$section,'title'=>$title,'body'=>$this->text($get('body'),50000),'event_on'=>$this->date($get('event_on',date('Y-m-d')))??date('Y-m-d'),'due_on'=>$this->date($get('due_on')),'expires_on'=>$this->date($get('expires_on')),'status'=>$status,'restricted'=>(int)$restricted,'pinned'=>(int)filter_var($get('pinned',false),FILTER_VALIDATE_BOOL),'owner_user_id'=>$this->owner($get('owner_user_id',null))];
            $now=$this->now();$revision=$old?(int)$old['revision']+1:1;
            if($id){$sets=implode(',',array_map(static fn($key)=>"$key=?",array_keys($values)));$this->query("UPDATE hub_personnel_records SET $sets,revision=?,updated_at=? WHERE id=?",[...array_values($values),$revision,$now,$id]);}
            else{$this->query('INSERT INTO hub_personnel_records(file_id,'.implode(',',array_keys($values)).',created_by_user_id,created_at,updated_at) VALUES('.implode(',',array_fill(0,count($values)+4,'?')).')',[$fileId,...array_values($values),(int)$actor['id'],$now,$now]);$id=(int)$this->db->lastInsertId();}
            $this->query('INSERT INTO hub_personnel_versions(record_id,revision,snapshot_json,reason,actor_name,actor_user_id,created_at) VALUES(?,?,?,?,?,?,?)',[$id,$revision,$this->json($values),$reason?:'Initial Record',$this->actorName($actor),(int)$actor['id'],$now]);
            $this->audit($fileId,$actor,$old?'record_amended':'record_added',$old?'Record Amended':'Record Added',['record_id'=>$id,'revision'=>$revision,'reason'=>$reason],$restricted,$id);
            $this->query('UPDATE hub_personnel_files SET updated_at=?,revision=revision+1 WHERE id=?',[$now,$fileId]);
        });return $this->detail($fileId,$actor,false);
    }
    public function versions(int $file,int $id,array $actor): array {
        $this->access($actor);$record=$this->record($file,$id,$actor);$this->audit($file,$actor,'versions_viewed','Record Versions Viewed',[],(bool)$record['restricted'],$id);
        return $this->query('SELECT revision,snapshot_json,reason,created_at,actor_name AS actor FROM hub_personnel_versions WHERE record_id=? ORDER BY revision DESC',[$id])->fetchAll();
    }
    public function checklist(int $id,string $template,array $input,array $actor): array {
        $this->access($actor,true);if(!isset(self::TEMPLATES[$template]))throw new InvalidArgumentException('Choose a checklist.');
        $this->transaction(function()use($id,$template,$input,$actor){$file=$this->file($id,true);$this->writable($file);$this->revision($file,$input);$now=$this->now();$count=0;
            foreach(self::TEMPLATES[$template][1]as$index=>[$section,$title]){$restricted=in_array($section,self::RESTRICTED,true);$this->sensitive($actor,$restricted);$key="$template:$index";if($this->query('SELECT id FROM hub_personnel_records WHERE file_id=? AND template_key=?',[$id,$key])->fetchColumn())continue;
                $value=['section_key'=>$section,'title'=>$title,'body'=>'','event_on'=>date('Y-m-d'),'due_on'=>$this->date($input['due_on']??''),'expires_on'=>null,'status'=>'open','restricted'=>(int)$restricted,'pinned'=>0,'owner_user_id'=>$file['owner_user_id']];
                $this->query('INSERT INTO hub_personnel_records(file_id,'.implode(',',array_keys($value)).',template_key,created_by_user_id,created_at,updated_at) VALUES('.implode(',',array_fill(0,count($value)+5,'?')).')',[$id,...array_values($value),$key,(int)$actor['id'],$now,$now]);$record=(int)$this->db->lastInsertId();
                $this->query('INSERT INTO hub_personnel_versions(record_id,revision,snapshot_json,reason,actor_name,actor_user_id,created_at) VALUES(?,1,?,?,?,?,?)',[$record,$this->json($value),'Checklist Created',$this->actorName($actor),(int)$actor['id'],$now]);$this->audit($id,$actor,'record_added','Checklist Item Added',[],$restricted,$record);$count++;
            }if($count)$this->query('UPDATE hub_personnel_files SET revision=revision+1,updated_at=? WHERE id=?',[$now,$id]);
        });return $this->detail($id,$actor,false);
    }
    private function documents(int $id,array $actor): array {
        $where=self::canRestricted($actor)?'1=1':'d.restricted=0 AND (r.id IS NULL OR r.restricted=0)';
        return $this->query("SELECT d.id,d.file_id,d.record_id,d.supersedes_id,d.original_name,d.mime_type,d.byte_size,d.sha256,d.restricted,d.withdrawn_at,d.created_at,u.display_name AS uploaded_by FROM hub_personnel_documents d LEFT JOIN hub_personnel_records r ON r.id=d.record_id LEFT JOIN users u ON u.id=d.uploaded_by_user_id WHERE d.file_id=? AND $where ORDER BY d.id DESC",[$id])->fetchAll();
    }
    public function upload(int $id,array $input,?array $uploads,array $actor): array {
        $this->access($actor,true);$files=AttachmentFile::uploads($uploads);if(count($files)<1||count($files)>10)throw new InvalidArgumentException('Choose between 1 and 10 documents.');$prepared=array_map(static fn($upload)=>AttachmentFile::prepare($upload,20*1048576),$files);$moved=[];
        try{$this->transaction(function()use($id,$input,$actor,$prepared,&$moved){$file=$this->file($id,true);$this->writable($file);$record=(int)($input['record_id']??0);$restricted=filter_var($input['restricted']??false,FILTER_VALIDATE_BOOL);if($record)$restricted=$restricted||(bool)$this->record($id,$record,$actor)['restricted'];$previous=(int)($input['supersedes_id']??0);
            if($previous){if(count($prepared)!==1)throw new InvalidArgumentException('Replace a document with one new version.');$prior=$this->document($id,$previous,$actor);if((int)$prior['record_id']!==$record)throw new InvalidArgumentException('Keep a document version attached to its original record.');$restricted=$restricted||(bool)$prior['restricted'];}
            $this->sensitive($actor,$restricted);AttachmentFile::ensureDirectory($this->storagePath);
            foreach($prepared as$upload){$name=bin2hex(random_bytes(24)).'.bin';$path=AttachmentFile::path($this->storagePath,$name);if(!$path||!move_uploaded_file($upload['temporary_path'],$path))throw new RuntimeException('The document could not be stored.');$moved[]=$path;chmod($path,0600);
                $this->query('INSERT INTO hub_personnel_documents(file_id,record_id,supersedes_id,original_name,storage_name,mime_type,byte_size,sha256,restricted,uploaded_by_user_id,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$id,$record?:null,$previous?:null,$upload['original_name'],$name,$upload['mime_type'],$upload['byte_size'],hash_file('sha256',$path),(int)$restricted,(int)$actor['id'],$this->now()]);
                $this->audit($id,$actor,'document_added',$previous?'Document Version Added':'Document Filed',['document_id'=>(int)$this->db->lastInsertId(),'name'=>$upload['original_name']],$restricted,$record?:null);
            }$this->query('UPDATE hub_personnel_files SET revision=revision+1,updated_at=? WHERE id=?',[$this->now(),$id]);
        });}catch(Throwable $e){foreach($moved as$path)@unlink($path);throw $e;}return $this->detail($id,$actor,false);
    }
    private function document(int $file,int $id,array $actor): array {
        $this->access($actor);$doc=$this->query('SELECT * FROM hub_personnel_documents WHERE id=? AND file_id=?',[$id,$file])->fetch()?:throw new RuntimeException('Document not found.',404);$this->sensitive($actor,(bool)$doc['restricted']);if($doc['record_id'])$this->record($file,(int)$doc['record_id'],$actor);return $doc;
    }
    public function download(int $file,int $id,array $actor): array {
        $doc=$this->document($file,$id,$actor);$path=AttachmentFile::path($this->storagePath,$doc['storage_name']);if(!$path||is_link($path)||!is_file($path))throw new RuntimeException('The stored document is unavailable.',404);if(!hash_equals($doc['sha256'],hash_file('sha256',$path)))throw new RuntimeException('The document integrity check failed.');$this->audit($file,$actor,'document_downloaded','Document Downloaded',['document_id'=>$id],(bool)$doc['restricted'],$doc['record_id']?(int)$doc['record_id']:null);return $doc+['path'=>$path];
    }
    public function withdrawDocument(int $file,int $id,array $input,array $actor): array {
        $this->access($actor,true);$this->transaction(function()use($file,$id,$input,$actor){$profile=$this->file($file,true);$this->writable($profile);if($profile['legal_hold'])throw new InvalidArgumentException('Documents on a preservation hold cannot be withdrawn.');$doc=$this->document($file,$id,$actor);$reason=$this->text($input['reason']??'',1000);if($reason==='')throw new InvalidArgumentException('Record a reason for withdrawal.');$this->query('UPDATE hub_personnel_documents SET withdrawn_at=? WHERE id=?',[$this->now(),$id]);$this->audit($file,$actor,'document_withdrawn','Document Withdrawn',['document_id'=>$id,'reason'=>$reason],(bool)$doc['restricted'],$doc['record_id']?(int)$doc['record_id']:null);});return $this->detail($file,$actor,false);
    }
    public function export(int $file,array $actor,string $kind='export'): array {
        $result=$this->detail($file,$actor,false);foreach($result['records']as&$record)$record['versions']=$this->query('SELECT revision,snapshot_json,reason,actor_name,actor_user_id,created_at FROM hub_personnel_versions WHERE record_id=? ORDER BY revision',[$record['id']])->fetchAll();unset($record);
        $this->audit($file,$actor,$kind,$kind==='printed'?'Printable Dossier Opened':'Dossier Exported',[],self::canRestricted($actor));return $result;
    }
    public function linked(int $id,array $actor): array {
        $this->access($actor);$file=$this->file($id);$user=(int)$file['user_id'];if(!$user)return [];$groups=[];
        if(!empty($actor['can_manage_training']))$groups[]=['title'=>'Reading List','url'=>'/admin/training','rows'=>$this->query("SELECT i.title,a.due_on AS date,COALESCE((SELECT MAX(c.completed_on) FROM hub_training_completions c WHERE c.assignment_id=a.id AND c.voided_at IS NULL),'Not Recorded') AS status FROM hub_training_assignments a JOIN hub_training_items i ON i.id=a.item_id LEFT JOIN hub_training_staff s ON s.id=a.staff_id WHERE (a.user_id=? OR s.user_id=?) ORDER BY a.id DESC LIMIT 100",[$user,$user])->fetchAll()];
        if(!empty($actor['can_manage_appraisals']))$groups[]=['title'=>'Appraisals','url'=>'/resources/appraisals?view=all','rows'=>$this->query("SELECT CONCAT(period_start,' – ',period_end) AS title,period_end AS date,status FROM hub_appraisals WHERE subject_user_id=? AND status IN ('shared','acknowledged','finalised') ORDER BY period_end DESC LIMIT 100",[$user])->fetchAll()];
        if(!empty($actor['can_review_leave']))$groups[]=['title'=>'Leave Requests','url'=>'/admin?tab=leave','rows'=>$this->query("SELECT CONCAT(start_date,' – ',end_date,' · ',requested_days,' Days') AS title,start_date AS date,status FROM hub_leave_requests WHERE user_id=? ORDER BY start_date DESC LIMIT 100",[$user])->fetchAll()];
        if(!empty($actor['can_edit_rota']))$groups[]=['title'=>'Rota Service History','url'=>'/rota','rows'=>$this->query("SELECT CONCAT(display_name,' · ',team_label) AS title,starts_on AS date,COALESCE(ends_on,'Current') AS status FROM rota_staff_assignments WHERE user_id=? ORDER BY starts_on DESC LIMIT 100",[$user])->fetchAll()];
        if(!empty($actor['can_manage_tests']))$groups[]=['title'=>'Test Centre','url'=>'/admin?tab=assignments','rows'=>$this->query("SELECT t.title,a.assigned_at AS date,a.status FROM hub_test_assignments a JOIN hub_tests t ON t.id=a.test_id WHERE a.user_id=? ORDER BY a.id DESC LIMIT 100",[$user])->fetchAll()];
        $this->audit($id,$actor,'linked_viewed','Linked Hub Records Viewed');return $groups;
    }
    public function bundle(int $id,array $actor): string {
        if(!class_exists(\ZipArchive::class))throw new RuntimeException('Document bundles are unavailable on this server. Use Print or the record export.');
        $data=$this->export($id,$actor);if(array_sum(array_column($data['documents'],'byte_size'))>250*1048576)throw new InvalidArgumentException('This file exceeds the 250 MB bundle limit. Download its documents separately.');
        AttachmentFile::ensureDirectory($this->storagePath);$path=$this->storagePath.DIRECTORY_SEPARATOR.bin2hex(random_bytes(24)).'.bin';$zip=new \ZipArchive();
        if($zip->open($path,\ZipArchive::CREATE|\ZipArchive::EXCL)!==true)throw new RuntimeException('The document bundle could not be created.');
        try{$zip->addFromString('00-Personal-File.json',$this->json($data));foreach($data['documents']as$doc){$stored=$this->download($id,(int)$doc['id'],$actor);$zip->addFile($stored['path'],'Documents/'.$doc['id'].'-'.$doc['original_name']);}if(!$zip->close())throw new RuntimeException('The document bundle could not be completed.');chmod($path,0600);return $path;}catch(Throwable $e){@$zip->close();@unlink($path);throw $e;}
    }
}
