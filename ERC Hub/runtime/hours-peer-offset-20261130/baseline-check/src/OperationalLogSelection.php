<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';

use InvalidArgumentException;
use PDO;
use Throwable;

/** Selection validation, locking and recoverable deletion shared by both logs. */
final class OperationalLogSelection
{
    private const LOGS = [
        'calls' => ['hub_call_logs', 'hub_call_log_events', 'call_id', 'can_manage_calls'],
        'faults' => ['hub_it_faults', 'hub_it_fault_events', 'fault_id', 'can_manage_it_faults'],
    ];

    public static function manager(string $kind, array $actor): bool
    {
        return ($actor['position'] ?? '') !== 'Observer' && (int) ($actor['id'] ?? 0) > 0
            && !empty($actor[self::LOGS[$kind][3]]);
    }

    public static function ids(mixed $input): array
    {
        if (is_string($input)) $input = explode(',', $input);
        if (!is_array($input) || !array_is_list($input) || count($input) < 1 || count($input) > 1000) {
            throw new InvalidArgumentException('Select between 1 and 1,000 entries.');
        }
        $ids = [];
        foreach ($input as $value) {
            if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9]\d{0,17}$/D', (string) $value)) {
                throw new InvalidArgumentException('Choose valid log entries.');
            }
            $id = (int) $value;
            if (isset($ids[$id])) throw new InvalidArgumentException('A log entry was selected more than once.');
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    public static function report(array $data, mixed $rawIds, string $kind): array
    {
        if ($rawIds === null) return $data;
        $ids = self::ids($rawIds);
        $key = $kind === 'calls' ? 'calls' : 'faults';
        $data[$key] = array_values(array_filter($data[$key], static fn (array $row): bool => in_array((int) $row['id'], $ids, true)));
        if (count($data[$key]) !== count($ids)) throw new InvalidArgumentException('Some selected entries are no longer available in this month or to your account. Refresh and select them again.');
        if ($kind === 'calls') {
            $data['stats'] = ['total'=>count($ids),'action'=>0,'overdue'=>0,'completed'=>0];
            foreach ($data[$key] as $row) {
                $data['stats']['action'] += $row['status'] !== 'completed' && $row['action_required'] ? 1 : 0;
                $data['stats']['overdue'] += $row['overdue'] ? 1 : 0;
                $data['stats']['completed'] += $row['status'] === 'completed' ? 1 : 0;
            }
        } else {
            $data['stats'] = ['active'=>0,'open'=>0,'investigating'=>0,'waiting'=>0,'resolved'=>0];
            foreach ($data[$key] as $row) {
                $data['stats']['active'] += in_array($row['status'], ['open','investigating','waiting'], true) ? 1 : 0;
                if (isset($data['stats'][$row['status']])) $data['stats'][$row['status']]++;
            }
        }
        $data['selection_only'] = true;
        return $data;
    }

    public function __construct(private readonly PDO $db, private readonly string $kind) {}

    public function apply(array $payload, array $actor, callable $authorizeUpdate, callable $update): array
    {
        if (!ObserverAccess::canWriteModule($actor, $this->kind === 'calls' ? 'call_log' : 'it_faults') || (int) ($actor['id'] ?? 0) < 1) throw new InvalidArgumentException('Your access to this log is read-only.');
        $items = $payload['entries'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items)>1000) throw new InvalidArgumentException('Select up to 1,000 log entries to change.');
        $ids = self::ids(array_map(static fn ($item) => is_array($item) ? ($item['id'] ?? null) : null, $items));
        $versions = [];
        foreach ($items as $item) {
            $rawVersion=$item['revision'] ?? null;
            if (!is_int($rawVersion) && !is_string($rawVersion)) throw new InvalidArgumentException('Choose a valid log revision.');
            $version = filter_var($rawVersion, FILTER_VALIDATE_INT);
            if ($version === false || $version < 1) throw new InvalidArgumentException('Refresh and select the entries again before changing them.');
            $versions[(int) $item['id']] = $version;
        }
        $operation = $payload['action'] ?? '';
        if (!in_array($operation, ['update','delete','restore'], true)) throw new InvalidArgumentException('Choose a valid selection action.');
        if ($operation !== 'update' && !self::manager($this->kind, $actor)) throw new InvalidArgumentException('Deleting and restoring entries requires log management power.');
        $changes = $payload['changes'] ?? [];
        $allowed = $this->kind === 'calls' ? ['status','priority','assigned_to_user_id','action_required','follow_up_at','outcome'] : ['status','priority','resolution_note'];
        if ($operation === 'update') {
            if (!is_array($changes) || !$changes || array_diff(array_keys($changes), $allowed)) throw new InvalidArgumentException('Choose at least one follow-up or progress change.');
            foreach ($changes as $key=>$value) {
                if (!is_scalar($value) && $value !== null) throw new InvalidArgumentException('Choose valid change values.');
                if ($key === 'assigned_to_user_id' && $value !== null && ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9]\d{0,17}$/D',(string)$value))) throw new InvalidArgumentException('Choose a valid owner or Unassigned.');
                if ($key === 'action_required' && !in_array($value,[true,false,0,1,'0','1'],true)) throw new InvalidArgumentException('Choose whether action is required.');
            }
        }
        [$table,$events,$foreignKey] = self::LOGS[$this->kind];
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare("SELECT * FROM $table WHERE id IN (" . implode(',',array_fill(0,count($ids),'?')) . ') ORDER BY id FOR UPDATE');
            $statement->execute($ids);
            $rows = $statement->fetchAll();
            if (count($rows) !== count($ids)) throw new InvalidArgumentException('Some selected entries are no longer available. Refresh the log and select again.');
            foreach ($rows as $row) {
                if ((int) $row['revision'] !== $versions[(int)$row['id']] || ($row['deleted_at'] !== null) !== ($operation === 'restore')) {
                    throw new InvalidArgumentException('A selected entry changed since you selected it. Nothing was changed. Refresh and select again.');
                }
                if ($operation === 'update') $authorizeUpdate($row);
            }
            foreach ($rows as $row) {
                if ($operation === 'update') { $update((int)$row['id'],$changes); continue; }
                $restore = $operation === 'restore';
                $this->db->prepare("UPDATE $table SET deleted_at = " . ($restore ? 'NULL' : 'UTC_TIMESTAMP()')
                    . ', deleted_by_user_id = ?, revision = revision + 1 WHERE id = ?')->execute([$restore ? null : (int)$actor['id'],(int)$row['id']]);
                $this->db->prepare("INSERT INTO $events ($foreignKey,event_type,message,old_value,new_value,actor_user_id) VALUES (?,?,?,?,?,?)")
                    ->execute([(int)$row['id'],$restore?'restored':'deleted',$restore?'Restored to the register.':'Deleted from the register; record and history retained.',null,null,(int)$actor['id']]);
            }
            $this->db->commit();
            return ['count'=>count($rows),'action'=>$operation];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }
}
