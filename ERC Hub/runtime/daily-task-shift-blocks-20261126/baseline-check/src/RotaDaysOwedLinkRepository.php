<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;

require_once __DIR__ . '/RotaShiftSwapRepository.php';

final class RotaDaysOwedLinkRepository
{
    private const WORKING_SHIFT = RotaShiftSwapRepository::WORKING_SHIFT . " AND type.code <> 'DO'";

    public function __construct(private readonly PDO $db, private readonly bool $temporaryStaffEnabled = true)
    {
    }

    public static function isWorkingShift(string $code, string $effect): bool
    {
        return $code !== 'DO' && in_array($effect, ['day', 'night'], true);
    }

    /** Include the source link on each DO and the list of referring DOs on each working shift. */
    public function details(array $entries): array
    {
        $doIds = [];
        $workingIds = [];
        foreach ($entries as $entry) {
            if ($entry['type_code'] === 'DO') {
                $doIds[] = $entry['id'];
            } elseif (self::isWorkingShift($entry['type_code'], $entry['rota_effect'])) {
                $workingIds[] = $entry['id'];
            }
        }

        $details = [];
        foreach ($this->related($doIds, false) as $row) {
            $id = (int) $row['source_id'];
            unset($row['source_id']);
            $details[$id]['do_link'] = $row;
        }
        foreach ($this->related($workingIds, true) as $row) {
            $id = (int) $row['source_id'];
            unset($row['source_id']);
            $details[$id]['linked_dos'][] = $row;
        }
        return $details;
    }

    private function related(array $ids, bool $incoming): array
    {
        if (!$ids) return [];

        $source = $incoming ? 'link.linked_entry_id' : 'link.entry_id';
        $partner = $incoming ? 'link.entry_id' : 'link.linked_entry_id';
        $condition = $incoming ? "type.code = 'DO'" : self::WORKING_SHIFT;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $query = $this->db->prepare('SELECT ' . $source . ' AS source_id, ' . RotaShiftSwapRepository::SHIFT_FIELDS
            . ' FROM ' . RotaShiftSwapRepository::ROSTERED_SHIFTS
            . " JOIN rota_days_owed_links link ON $partner = entry.id
                WHERE $condition AND $source IN ($placeholders)
                ORDER BY entry.shift_date, assignment.display_name, entry.id");
        $query->execute([(int) $this->temporaryStaffEnabled, ...$ids]);
        return $query->fetchAll();
    }

    /** Called with the DO entry locked in the same transaction as its save. */
    public function save(int $entryId, ?int $targetId, ?int $expectedTargetId, array $actor): void
    {
        $query = $this->db->prepare('SELECT linked_entry_id FROM rota_days_owed_links WHERE entry_id = ? FOR UPDATE');
        $query->execute([$entryId]);
        $current = $query->fetchColumn();
        $currentId = $current === false ? null : (int) $current;
        if ($currentId === $targetId) return;
        if ($currentId !== $expectedTargetId) {
            throw new InvalidArgumentException('This DO link has changed. Reopen the shift details and try again.');
        }
        if ($targetId !== null) {
            if ($entryId === $targetId) throw new InvalidArgumentException('Choose a different shift to link to this DO.');
            $target = $this->db->prepare('SELECT entry.id FROM ' . RotaShiftSwapRepository::ROSTERED_SHIFTS
                . ' WHERE ' . self::WORKING_SHIFT . ' AND entry.id = ? FOR UPDATE');
            $target->execute([(int) $this->temporaryStaffEnabled, $targetId]);
            if (!$target->fetchColumn()) throw new InvalidArgumentException('The selected working shift is no longer available.');
        }
        if ($currentId !== null) $this->remove($entryId, $currentId, $actor);
        if ($targetId !== null) {
            $this->db->prepare('INSERT INTO rota_days_owed_links (entry_id, linked_entry_id) VALUES (?, ?)')
                ->execute([$entryId, $targetId]);
            $this->audit($entryId, $targetId, 'days_owed_linked', 'DO linked to its working shift', $actor);
        }
    }

    /** The caller supplies a fixed predicate on rota_entries (re) and binds its values. */
    public function unlinkMatching(string $where, array $values, array $actor, bool $keepDo = false, bool $keepWorking = false): void
    {
        $join = match (true) {
            $keepDo => 'link.linked_entry_id = re.id',
            $keepWorking => 'link.entry_id = re.id',
            default => 'link.entry_id = re.id OR link.linked_entry_id = re.id',
        };
        $query = $this->db->prepare('SELECT link.entry_id, link.linked_entry_id FROM rota_entries re
            JOIN rota_days_owed_links link ON (' . $join . ') WHERE ' . $where . ' ORDER BY link.entry_id FOR UPDATE');
        $query->execute($values);
        foreach ($query->fetchAll(PDO::FETCH_KEY_PAIR) as $entryId => $targetId) {
            $this->remove((int) $entryId, (int) $targetId, $actor);
        }
    }

    private function remove(int $entryId, int $targetId, array $actor): void
    {
        $this->db->prepare('DELETE FROM rota_days_owed_links WHERE entry_id = ?')->execute([$entryId]);
        $this->audit($entryId, $targetId, 'days_owed_unlinked', 'DO link removed', $actor);
    }

    private function audit(int $entryId, int $targetId, string $action, string $summary, array $actor): void
    {
        $statement = $this->db->prepare('INSERT INTO rota_audit_log (action, staff_id, shift_date, summary, actor_user_id, actor_username)
            SELECT ?, staff_id, shift_date, ?, ?, ? FROM rota_entries WHERE id IN (?, ?)');
        $statement->execute([$action, $summary, $actor['id'], $actor['username'], $entryId, $targetId]);
    }
}
