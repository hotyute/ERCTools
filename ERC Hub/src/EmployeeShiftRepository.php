<?php
declare(strict_types=1);
namespace ERCHub;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/PortalSettingsRepository.php';

/** A person's working arrangement for Leave, the Rota and tracked hours. */
final class EmployeeShiftRepository
{
    public const TYPES = [
        'office' => ['label'=>'Office','minutes_per_shift'=>540,'includes_weekends'=>false,'description'=>'9-hour working day · Monday to Friday'],
        'shift' => ['label'=>'Shift Work','minutes_per_shift'=>720,'includes_weekends'=>true,'description'=>'12-hour shift · Working days on the Rota, including weekends'],
    ];
    public function __construct(private readonly PDO $db) {}
    public static function canManage(array $actor):bool { return (int)($actor['id']??0)>0 && ($actor['position']??'')!=='Observer' && (($actor['position']??'')==='Administrator'||!empty($actor['can_manage_employee_shifts'])); }
    private function access(array $actor):void { if(!self::canManage($actor))throw new RuntimeException('You do not have permission to manage employee shifts.',403); }
    private function query(string $sql,array $values=[]):\PDOStatement { $statement=$this->db->prepare($sql);$statement->execute($values);return $statement; }
    public static function profile(?string $code,int $revision=0):array {
        $code=$code?:null;
        return ['code'=>$code,'revision'=>$revision]+(self::TYPES[$code??'']??['label'=>'Not Assigned','minutes_per_shift'=>null,'includes_weekends'=>true,'description'=>'Existing booking rules apply until a shift is assigned']);
    }
    public function forUser(int $userId,bool $lock=false):array {
        if($lock&&!$this->query('SELECT id FROM users WHERE id=? FOR UPDATE',[$userId])->fetchColumn())throw new InvalidArgumentException('Account not found.');
        $row=$this->query('SELECT shift_code,revision FROM hub_employee_shifts WHERE user_id=?',[$userId])->fetch();
        return self::profile($row['shift_code']??null,(int)($row['revision']??0));
    }

    /** @return array<int, int> Minutes per assigned shift, keyed by account ID. */
    public function minutesPerShiftForUsers(array $userIds): array
    {
        if ($userIds === []) return [];
        $placeholders = implode(', ', array_fill(0, count($userIds), '?'));
        $rows = $this->query("SELECT user_id, shift_code FROM hub_employee_shifts WHERE user_id IN ($placeholders)", $userIds)->fetchAll();
        $minutesByUser = [];
        foreach ($rows as $row) {
            $minutes = self::TYPES[$row['shift_code']]['minutes_per_shift'] ?? null;
            if ($minutes !== null) $minutesByUser[(int) $row['user_id']] = $minutes;
        }
        return $minutesByUser;
    }

    public function overview(array $actor):array {
        $this->access($actor);
        $people=$this->query("SELECT u.id,u.username,u.display_name,u.position,u.active,u.initials,u.avatar_colour,s.shift_code,COALESCE(s.revision,0) AS revision,s.updated_at,
            (SELECT COUNT(*) FROM hub_leave_requests r WHERE r.user_id=u.id AND r.status='pending') AS pending_requests
            FROM users u LEFT JOIN hub_employee_shifts s ON s.user_id=u.id ORDER BY u.active DESC,u.display_name,u.username")->fetchAll();
        foreach($people as&$person)$person['shift']=self::profile($person['shift_code'],(int)$person['revision']);unset($person);
        return [
            'people' => $people,
            'types' => self::TYPES,
            'working_hours_defaults' => (new PortalSettingsRepository($this->db))->rotaWorkingHoursDefaults(),
        ];
    }
    public function save(int $userId,array $input,array $actor):array {
        // Only the employee's shift type is assigned here; no rotation is generated.
        $this->access($actor);$code=$input['shift_code']??null;
        if(!is_string($code)||($code!==''&&!isset(self::TYPES[$code])))throw new InvalidArgumentException('Choose Office, Shift Work or Not Assigned.');
        $this->db->beginTransaction();
        try{$old=$this->forUser($userId,true);if(!isset($input['revision'])||(int)$input['revision']!==$old['revision'])throw new RuntimeException('This assignment changed. Refresh the list before saving.',409);
            if(($old['code']??'')!==$code){$revision=$old['revision']+1;$now=gmdate('Y-m-d H:i:s');
                if($old['revision'])$this->query('UPDATE hub_employee_shifts SET shift_code=?,revision=?,updated_by_user_id=?,updated_at=? WHERE user_id=?',[$code,$revision,(int)$actor['id'],$now,$userId]);
                else $this->query('INSERT INTO hub_employee_shifts(user_id,shift_code,revision,updated_by_user_id,updated_at) VALUES(?,?,?,?,?)',[$userId,$code,$revision,(int)$actor['id'],$now]);
                $new=self::profile($code?:null,$revision);$this->audit($userId,'shift_assigned',$old,$new,$actor);
            }$this->db->commit();
        }catch(Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
        return $this->forUser($userId);
    }
    public function audit(int $userId,string $action,array $old,array $new,array $actor):void {
        $this->query('INSERT INTO hub_employee_shift_audit(user_id,action,previous_json,current_json,actor_user_id,actor_name,created_at) VALUES(?,?,?,?,?,?,?)',[$userId,$action,json_encode($old,JSON_THROW_ON_ERROR),json_encode($new,JSON_THROW_ON_ERROR),(int)$actor['id'],mb_substr((string)($actor['display_name']??$actor['username']??'Administrator'),0,160),gmdate('Y-m-d H:i:s')]);
    }
    public function history(int $userId,array $actor):array {
        $this->access($actor);return $this->query('SELECT id,action,previous_json,current_json,actor_name,created_at FROM hub_employee_shift_audit WHERE user_id=? ORDER BY id DESC LIMIT 100',[$userId])->fetchAll();
    }
    public function workingDates(int $userId,string $start,string $end,bool $lock=false):array {
        $rows=$this->query("SELECT e.shift_date FROM rota_entries e
            JOIN rota_shift_types t ON t.id=e.shift_type_id
            JOIN rota_staff s ON s.id=e.staff_id AND s.active=1
            JOIN rota_staff_assignments a ON a.staff_id=s.id AND a.user_id=? AND a.is_vacant=0
                AND a.starts_on<=e.shift_date AND (a.ends_on IS NULL OR a.ends_on>=e.shift_date)
            WHERE e.shift_date BETWEEN ? AND ? AND t.rota_effect IN ('day','night')
            ORDER BY e.shift_date,e.id".($lock?' FOR UPDATE':''),[$userId,$start,$end])->fetchAll(PDO::FETCH_COLUMN);
        return array_fill_keys($rows,true);
    }
    public function capture(int $requestId,array $profile):void {
        $this->query('DELETE FROM hub_leave_shift_snapshots WHERE request_id=?',[$requestId]);
        $this->query('INSERT INTO hub_leave_shift_snapshots(request_id,shift_code,minutes_per_shift,includes_weekends,shift_revision,captured_at) VALUES(?,?,?,?,?,?)',[$requestId,$profile['code'],$profile['minutes_per_shift'],(int)$profile['includes_weekends'],$profile['revision'],gmdate('Y-m-d H:i:s')]);
    }
    public function snapshots(array $ids):array {
        if(!$ids)return [];$rows=$this->query('SELECT * FROM hub_leave_shift_snapshots WHERE request_id IN ('.implode(',',array_fill(0,count($ids),'?')).')',array_values($ids))->fetchAll();$result=[];foreach($rows as$row)$result[(int)$row['request_id']]=$row;return $result;
    }
}
