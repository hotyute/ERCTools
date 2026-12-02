<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;

final class RotaShiftSwapRepository
{
    public const SHIFT_FIELDS =
        'entry.id, entry.staff_id, entry.shift_date, entry.display_code, assignment.display_name';
    public const ROSTERED_SHIFTS =
        'rota_entries entry
         JOIN rota_shift_types type ON type.id = entry.shift_type_id
         JOIN rota_staff staff ON staff.id = entry.staff_id AND staff.active = 1
             AND (staff.is_temporary = 0 OR ? = 1)
         JOIN rota_staff_assignments assignment ON assignment.id = (
             SELECT current_assignment.id FROM rota_staff_assignments current_assignment
             WHERE current_assignment.staff_id = entry.staff_id AND current_assignment.starts_on <= entry.shift_date
               AND (current_assignment.ends_on IS NULL OR current_assignment.ends_on >= entry.shift_date)
             ORDER BY current_assignment.starts_on DESC, current_assignment.id DESC LIMIT 1
         )';
    public const WORKING_SHIFT = "type.rota_effect IN ('day', 'night') AND assignment.is_vacant = 0";

    public function __construct(private readonly PDO $db, private readonly bool $temporaryStaffEnabled = true)
    {
    }

    public function options(string $date): array
    {
        $select = $this->db->prepare(
            'SELECT ' . self::SHIFT_FIELDS . ', type.code AS type_code, swap.linked_entry_id
             FROM ' . self::ROSTERED_SHIFTS . '
             LEFT JOIN rota_shift_swap_links swap ON swap.entry_id = entry.id
             WHERE ' . self::WORKING_SHIFT . ' AND entry.shift_date = ?
             ORDER BY staff.display_order, assignment.display_name, entry.id'
        );
        $select->execute([(int) $this->temporaryStaffEnabled, $date]);
        return $select->fetchAll();
    }

    public function links(array $entryIds): array
    {
        if (!$entryIds) return [];

        $placeholders = implode(',', array_fill(0, count($entryIds), '?'));
        $select = $this->db->prepare(
            'SELECT swap.entry_id AS source_id, ' . self::SHIFT_FIELDS . '
             FROM ' . self::ROSTERED_SHIFTS . '
             JOIN rota_shift_swap_links swap ON swap.linked_entry_id = entry.id
             WHERE ' . self::WORKING_SHIFT . ' AND entry.shift_swap = 1 AND swap.entry_id IN (' . $placeholders . ')'
        );
        $select->execute([(int) $this->temporaryStaffEnabled, ...$entryIds]);
        $links = [];
        foreach ($select->fetchAll() as $row) {
            $sourceId = (int) $row['source_id'];
            unset($row['source_id']);
            $links[$sourceId] = $row;
        }
        return $links;
    }

    // Called in the transaction that saves the source shift and locks its row.
    public function save(int $entryId, ?int $linkedId, ?int $expectedId, array $actor): void
    {
        $currentId = $this->lockedPartnerId($entryId);
        if ($currentId === $linkedId) return;
        if ($currentId !== $expectedId) {
            throw new InvalidArgumentException('This swap link has changed. Reopen the shift details and try again.');
        }
        if ($linkedId === null) {
            $this->remove($entryId, $currentId, $actor);
            return;
        }
        if ($entryId === $linkedId) throw new InvalidArgumentException('Choose a different shift to link.');

        $check = $this->db->prepare('SELECT entry.id FROM ' . self::ROSTERED_SHIFTS
            . ' WHERE ' . self::WORKING_SHIFT . ' AND entry.id = ? FOR UPDATE');
        $check->execute([(int) $this->temporaryStaffEnabled, $linkedId]);
        if (!$check->fetchColumn()) throw new InvalidArgumentException('The selected working shift is no longer available.');
        if ($this->lockedPartnerId($linkedId) !== null) {
            throw new InvalidArgumentException('The selected shift is already linked to another swap.');
        }

        if ($currentId !== null) $this->remove($entryId, $currentId, $actor);
        $insert = $this->db->prepare('INSERT INTO rota_shift_swap_links (entry_id, linked_entry_id) VALUES (?, ?), (?, ?)');
        $insert->execute([$entryId, $linkedId, $linkedId, $entryId]);
        $mark = $this->db->prepare('UPDATE rota_entries SET shift_swap = 1, updated_by_user_id = ? WHERE id = ? AND shift_swap = 0');
        $mark->execute([$actor['id'], $linkedId]);
        $this->audit($entryId, $linkedId, 'shift_swap_linked', 'Shift swap linked', $actor);
    }

    public function unlinkCell(int $staffId, string $date, array $actor): void
    {
        $select = $this->db->prepare('SELECT id FROM rota_entries WHERE staff_id = ? AND shift_date = ? AND shift_swap = 1 FOR UPDATE');
        $select->execute([$staffId, $date]);
        $id = $select->fetchColumn();
        if ($id !== false) $this->unlinkEntry((int) $id, $actor);
    }

    public function unlinkEntry(int $entryId, array $actor): void
    {
        $linkedId = $this->lockedPartnerId($entryId);
        if ($linkedId !== null) $this->remove($entryId, $linkedId, $actor);
    }

    private function lockedPartnerId(int $entryId): ?int
    {
        $select = $this->db->prepare('SELECT linked_entry_id FROM rota_shift_swap_links WHERE entry_id = ? FOR UPDATE');
        $select->execute([$entryId]);
        $linkedId = $select->fetchColumn();
        return $linkedId === false ? null : (int) $linkedId;
    }

    private function remove(int $entryId, int $linkedId, array $actor): void
    {
        $delete = $this->db->prepare('DELETE FROM rota_shift_swap_links WHERE entry_id IN (?, ?)');
        $delete->execute([$entryId, $linkedId]);
        $this->audit($entryId, $linkedId, 'shift_swap_unlinked', 'Shift swap link removed', $actor);
    }

    private function audit(int $entryId, int $linkedId, string $action, string $summary, array $actor): void
    {
        $audit = $this->db->prepare(
            'INSERT INTO rota_audit_log (action, staff_id, shift_date, summary, actor_user_id, actor_username)
             SELECT ?, staff_id, shift_date, ?, ?, ? FROM rota_entries WHERE id IN (?, ?)'
        );
        $audit->execute([$action, $summary, $actor['id'], $actor['username'], $entryId, $linkedId]);
    }
}
