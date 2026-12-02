<?php

declare(strict_types=1);

/** Private, explicitly invoked migration of a reviewed legacy workbook. */
final class RotaWorkbookImport
{
    public const MARKER = 'rota_workbook_jan_apr_nat_2026_v1';
    private const SOURCE_SHA = 'eea1f91acd58fbaf58d8100c8e89612f61e59147714c415d0dbe6415021bbe28';
    private const CORE_STAFF = [1, 3, 4, 41, 207, 213, 221, 230, 232, 245];
    // Require the inspected baseline. Never splice through a newly edited timeline.
    private const BASELINES = [
        1 => [1, '1900-01-01', null, 1, 'Sam'],
        4 => [3, '1900-01-01', null, 4, 'James'],
        221 => [50, '2023-11-01', '2026-08-07', null, 'Vacant'],
        230 => [8, '1900-01-01', null, 9, 'Mick'],
        232 => [9, '1900-01-01', '2026-09-11', 7, 'Jon'],
        245 => [10, '1900-01-01', '2026-09-13', null, 'Vacant'],
    ];

    public function __construct(private readonly PDO $db) {}

    public function run(array $manifest, bool $apply): array
    {
        $this->validate($manifest);
        $payloadHash = hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $mysql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $locked = false;
        if ($apply && $mysql) {
            $locked = (int) $this->db->query("SELECT GET_LOCK('erc-rota-workbook-2026-v1', 10)")->fetchColumn() === 1;
            if (!$locked) throw new RuntimeException('Another rota history import is running.');
        }
        try {
            if (!$apply && $mysql) $this->db->exec('SET TRANSACTION READ ONLY');
            $this->db->beginTransaction();
            $lock = $apply && $mysql ? ' FOR UPDATE' : '';
            $selectMarker = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ?' . $lock);
            $selectMarker->execute([self::MARKER]);
            $marker = $selectMarker->fetchColumn();
            if ($marker !== false) {
                $saved = json_decode((string) $marker, true, 32, JSON_THROW_ON_ERROR);
                if (($saved['payload_sha256'] ?? '') !== $payloadHash) {
                    throw new RuntimeException('This import has already run with a different manifest. Review it; do not re-import automatically.');
                }
                $this->db->rollBack();
                return ['mode' => $apply ? 'apply' : 'dry-run', 'already_imported' => true, 'original_result' => $saved['result']];
            }
            $before = $this->protectedFingerprint();
            $staff = $this->indexed($this->db->query('SELECT id, active, is_temporary, merged_into_staff_id FROM rota_staff' . $lock)->fetchAll(), 'id');
            foreach (array_merge(self::CORE_STAFF, [4394]) as $id) {
                if (!isset($staff[$id]) || !(bool) $staff[$id]['active'] || $staff[$id]['merged_into_staff_id'] !== null
                    || (bool) $staff[$id]['is_temporary'] !== ($id === 4394)) {
                    throw new RuntimeException("Reviewed rota position $id is unavailable or has changed.");
                }
            }
            $nat = $this->db->query('SELECT display_name, username FROM users WHERE id = 10')->fetch();
            if (!$nat || strtolower((string) $nat['username']) !== 'natalie') {
                throw new RuntimeException('Nat must still match the reviewed Natalie account.');
            }
            $types = $this->indexed($this->db->query('SELECT id, code, active FROM rota_shift_types' . $lock)->fetchAll(), 'code');
            $existing = $this->db->query("SELECT staff_id, shift_date FROM rota_entries
                WHERE shift_date >= '2026-01-01' AND shift_date < '2026-07-01'" . $lock)->fetchAll();
            $existing = array_merge($existing, $this->db->query("SELECT staff_id, shift_date FROM rota_cell_notes
                WHERE shift_date >= '2026-01-01' AND shift_date < '2026-07-01'" . $lock)->fetchAll());
            $occupied = [];
            foreach ($existing as $row) $occupied[$this->slot($row)] = true;
            $cleared = [];
            foreach ($this->db->query("SELECT DISTINCT staff_id, shift_date FROM rota_audit_log
                WHERE shift_date >= '2026-01-01' AND shift_date < '2026-07-01'
                AND action IN ('cell_cleared', 'entry_cleared')" . $lock)->fetchAll() as $row) {
                $cleared[$this->slot($row)] = true;
            }
            $newCells = [];
            $report = ['mode' => $apply ? 'apply' : 'dry-run', 'already_imported' => false,
                'source_sha256' => $manifest['source_sha256'], 'shifts_added' => 0, 'text_cells_added' => 0,
                'day_notes_added' => 0, 'preserved_existing_cells' => 0, 'preserved_cleared_cells' => 0,
                'preserved_day_notes' => 0, 'history_positions' => 0, 'temporary_periods_added' => 0, 'months' => []];
            foreach ($manifest['cells'] as $cell) {
                $key = $this->slot($cell);
                if (isset($occupied[$key])) { $report['preserved_existing_cells']++; continue; }
                if (isset($cleared[$key])) { $report['preserved_cleared_cells']++; continue; }
                if ($cell['kind'] === 'shift') {
                    $type = $types[$cell['type_code']] ?? null;
                    if (!$type || !(bool) $type['active']) throw new RuntimeException('A source shift type is missing or disabled: ' . $cell['type_code']);
                    $cell['shift_type_id'] = (int) $type['id'];
                }
                $newCells[] = $cell;
                $countKey = $cell['kind'] === 'shift' ? 'shifts_added' : 'text_cells_added';
                $report[$countKey]++;
                $month = substr($cell['shift_date'], 0, 7);
                $report['months'][$month][$cell['kind']] = ($report['months'][$month][$cell['kind']] ?? 0) + 1;
            }
            $existingDays = $this->indexed($this->db->query("SELECT shift_date FROM rota_day_notes
                WHERE shift_date >= '2026-01-01' AND shift_date < '2026-05-01'" . $lock)->fetchAll(), 'shift_date');
            $editedDays = $this->indexed($this->db->query("SELECT DISTINCT shift_date FROM rota_audit_log
                WHERE shift_date >= '2026-01-01' AND shift_date < '2026-05-01' AND action = 'day_settings_saved'" . $lock)->fetchAll(), 'shift_date');
            $newDays = [];
            foreach ($manifest['day_notes'] as $day) {
                if (isset($existingDays[$day['shift_date']]) || isset($editedDays[$day['shift_date']])) {
                    $report['preserved_day_notes']++;
                } else {
                    $newDays[] = $day;
                }
            }
            $report['day_notes_added'] = count($newDays);
            $historyPlans = [];
            foreach ($manifest['histories'] as $history) {
                // The inspected history rows have no entries in this correction
                // window. If somebody has since entered data, stop for review
                // rather than silently attributing their work to a new occupant.
                foreach ($existing as $row) {
                    if ((int) $row['staff_id'] === $history['staff_id'] && $row['shift_date'] >= $history['starts_on']
                        && $row['shift_date'] <= $history['ends_on']) {
                        throw new RuntimeException('A history correction now contains manually entered cells; review position ' . $history['staff_id'] . ' first.');
                    }
                }
                $select = $this->db->prepare('SELECT * FROM rota_staff_assignments WHERE staff_id = ? ORDER BY starts_on, id' . $lock);
                $select->execute([$history['staff_id']]);
                $original = $select->fetchAll();
                $baseline = self::BASELINES[$history['staff_id']];
                $matching = array_values(array_filter($original, static fn (array $row): bool => (int) $row['id'] === $baseline[0]));
                $row = $matching[0] ?? null;
                if (!$row || $row['starts_on'] !== $baseline[1] || $row['ends_on'] !== $baseline[2]
                    || ($row['user_id'] === null ? null : (int) $row['user_id']) !== $baseline[3]
                    || $row['display_name'] !== $baseline[4]) {
                    throw new RuntimeException('A reviewed position timeline has changed: ' . $history['staff_id']);
                }
                $historyPlans[] = ['staff_id' => $history['staff_id'], 'original' => $original,
                    'segments' => self::splice($original, $history)];
            }
            $report['history_positions'] = count($historyPlans);
            $tempPeriods = [];
            $tempSelect = $this->db->prepare('SELECT * FROM rota_staff_assignments WHERE staff_id = ? ORDER BY starts_on, id' . $lock);
            foreach ($manifest['temporary_periods'] as $period) {
                $tempSelect->execute([$period['staff_id']]);
                $periods = $tempSelect->fetchAll();
                foreach ($periods as $existingPeriod) {
                    if ($existingPeriod['display_name'] !== 'Tony') throw new RuntimeException('The temporary record is no longer Tony.');
                    if ($existingPeriod['starts_on'] <= $period['ends_on']
                        && ($existingPeriod['ends_on'] === null || $existingPeriod['ends_on'] >= $period['starts_on'])) {
                        throw new RuntimeException('Tony already has an overlapping January cover period.');
                    }
                }
                $tempPeriods[] = $period;
            }
            $report['temporary_periods_added'] = count($tempPeriods);
            $report['protected_records_sha256'] = $before;
            if (!$apply) {
                $this->db->rollBack();
                return $report;
            }
            $insertAssignment = $this->db->prepare('INSERT INTO rota_staff_assignments
                (staff_id, user_id, display_name, team_label, is_vacant, starts_on, ends_on, changed_by_user_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $updateAssignment = $this->db->prepare('UPDATE rota_staff_assignments SET starts_on = ?, ends_on = ? WHERE id = ? AND staff_id = ?');
            foreach ($historyPlans as $plan) {
                $oldRows = $this->indexed($plan['original'], 'id');
                foreach ($plan['segments'] as $segment) {
                    if ($segment['id'] === null) {
                        $insertAssignment->execute($this->assignmentValues($plan['staff_id'], $segment));
                    } else {
                        $old = $oldRows[$segment['id']];
                        if ($old['starts_on'] !== $segment['starts_on'] || $old['ends_on'] !== $segment['ends_on']) {
                            $updateAssignment->execute([$segment['starts_on'], $segment['ends_on'], $segment['id'], $plan['staff_id']]);
                        }
                    }
                }
                $this->audit($plan['staff_id'], '2026-01-01', 'Legacy workbook: imported bounded historical occupants; current and later position history preserved.');
            }
            foreach ($tempPeriods as $period) {
                $insertAssignment->execute([$period['staff_id'], null, 'Tony', 'Temporary cover', 0,
                    $period['starts_on'], $period['ends_on'], null]);
            }
            $insertShift = $this->db->prepare('INSERT INTO rota_entries
                (staff_id, shift_date, shift_type_id, display_code, note, confirmed, extra_duty,
                 shift_swap, pattern_changed, pending_confirmation, updated_by_user_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)');
            $insertText = $this->db->prepare('INSERT INTO rota_cell_notes (staff_id, shift_date, content) VALUES (?, ?, ?)');
            foreach ($newCells as $cell) {
                if ($cell['kind'] === 'shift') {
                    $insertShift->execute([$cell['staff_id'], $cell['shift_date'], $cell['shift_type_id'], $cell['display_code'],
                        $cell['note'] ?: null, (int) $cell['confirmed'], (int) $cell['extra_duty'],
                        (int) $cell['shift_swap'], (int) $cell['pattern_changed'], (int) $cell['pending_confirmation']]);
                } else {
                    $insertText->execute([$cell['staff_id'], $cell['shift_date'], $cell['content']]);
                }
            }
            $insertDay = $this->db->prepare('INSERT INTO rota_day_notes (shift_date, note) VALUES (?, ?)');
            foreach ($newDays as $day) $insertDay->execute([$day['shift_date'], $day['note']]);
            foreach ($report['months'] as $month => $counts) {
                $this->audit(null, $month . '-01', sprintf('Legacy workbook: %s imported, %d shifts and %d text cells (Jan-Apr plus Nat May-Jun only).',
                    $month, $counts['shift'] ?? 0, $counts['text'] ?? 0));
            }
            // A history import must not trigger modern hours/leave accounting,
            // messages or notifications, nor overwrite later manual records.
            if ($this->protectedFingerprint() !== $before) throw new RuntimeException('Protected records changed; the entire import will roll back.');
            $this->verifyInserted($newCells, $newDays);
            $insertMarker = $this->db->prepare('INSERT INTO hub_portal_settings (setting_key, setting_value) VALUES (?, ?)');
            $insertMarker->execute([self::MARKER, json_encode(['payload_sha256' => $payloadHash, 'result' => $report], JSON_THROW_ON_ERROR)]);
            $this->db->commit();
            $report['committed'] = true;
            return $report;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        } finally {
            if ($locked) $this->db->query("SELECT RELEASE_LOCK('erc-rota-workbook-2026-v1')");
        }
    }

    /** Preserve outside occupants and IDs, merging only new adjacent identical segments. */
    public static function splice(array $original, array $history, bool $allowGaps = false): array
    {
        $start = $history['starts_on']; $end = $history['ends_on'];
        $before = (new DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
        $after = (new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
        $pieces = [];
        foreach ($original as $row) {
            if ($row['starts_on'] > $end || ($row['ends_on'] !== null && $row['ends_on'] < $start)) {
                $pieces[] = $row;
                continue;
            }
            $hasRight = $row['ends_on'] === null || $row['ends_on'] > $end;
            if ($row['starts_on'] < $start) {
                $pieces[] = array_replace($row, ['id' => $hasRight ? null : $row['id'], 'ends_on' => $before]);
            }
            if ($hasRight) $pieces[] = array_replace($row, ['starts_on' => $after]);
        }
        foreach ($history['segments'] as $segment) $pieces[] = array_replace($segment, ['id' => null, 'changed_by_user_id' => null]);
        usort($pieces, static fn (array $a, array $b): int => strcmp($a['starts_on'], $b['starts_on']));
        $result = [];
        foreach ($pieces as $piece) {
            $i = count($result) - 1;
            if ($i >= 0 && $result[$i]['ends_on'] !== null) {
                $next = (new DateTimeImmutable($result[$i]['ends_on']))->modify('+1 day')->format('Y-m-d');
                if ($next > $piece['starts_on'] || (!$allowGaps && $next !== $piece['starts_on'])) throw new RuntimeException('An imported position timeline would have a gap or overlap.');
                if ($next === $piece['starts_on'] && self::identity($result[$i]) === self::identity($piece)
                    && ($result[$i]['id'] === null || $piece['id'] === null)) {
                    $result[$i]['ends_on'] = $piece['ends_on'];
                    if ($piece['id'] !== null) {
                        $result[$i]['id'] = $piece['id'];
                        $result[$i]['changed_by_user_id'] = $piece['changed_by_user_id'];
                    }
                    continue;
                }
            }
            $result[] = $piece;
        }
        $oldIds = array_map('intval', array_column($original, 'id'));
        $newIds = array_map('intval', array_column(array_filter($result, static fn (array $row): bool => $row['id'] !== null), 'id'));
        if (array_diff($oldIds, $newIds)) throw new RuntimeException('An import would discard an existing assignment ID.');
        return $result;
    }

    private static function identity(array $row): string
    {
        return json_encode([$row['user_id'] === null ? null : (int) $row['user_id'], $row['display_name'],
            $row['team_label'], (bool) $row['is_vacant']], JSON_THROW_ON_ERROR);
    }

    private function protectedFingerprint(): string
    {
        $cellOutside = "NOT ((shift_date >= '2026-01-01' AND shift_date < '2026-05-01')
            OR (staff_id = 245 AND shift_date >= '2026-05-01' AND shift_date < '2026-07-01')
            OR (staff_id = 4394 AND shift_date IN ('2026-01-27', '2026-01-28')))";
        $queries = [
            "SELECT * FROM rota_entries WHERE $cellOutside ORDER BY id",
            "SELECT * FROM rota_cell_notes WHERE $cellOutside ORDER BY id",
            "SELECT * FROM rota_day_notes WHERE shift_date < '2026-01-01' OR shift_date >= '2026-05-01' ORDER BY shift_date",
            'SELECT * FROM rota_staff ORDER BY id', 'SELECT * FROM rota_shift_types ORDER BY id',
            'SELECT * FROM rota_private_notes ORDER BY id',
            'SELECT * FROM rota_private_note_replies ORDER BY id',
            'SELECT * FROM rota_private_note_reads ORDER BY note_id, user_id',
            'SELECT * FROM hub_leave_rota_changes ORDER BY id',
            'SELECT * FROM hub_leave_hours_entries ORDER BY id',
            'SELECT * FROM hub_rota_hours_deductions ORDER BY id',
            'SELECT * FROM hub_notifications ORDER BY id',
        ];
        $hash = hash_init('sha256');
        foreach ($queries as $query) {
            hash_update($hash, $query . json_encode($this->db->query($query)->fetchAll(), JSON_THROW_ON_ERROR));
        }
        // Compare occupants at every outside date interval, not bootstrap IDs
        // duplicated by a bounded historical split. Later existing IDs are also
        // retained by splice(), and current staff cache rows are never written.
        foreach ($this->db->query('SELECT * FROM rota_staff_assignments WHERE is_vacant IS NOT NULL ORDER BY staff_id, starts_on, id')->fetchAll() as $row) {
            if ((int) $row['staff_id'] === 4394 && $row['starts_on'] === '2026-01-27' && $row['ends_on'] === '2026-01-28') continue;
            $end = (int) $row['staff_id'] === 245 ? '2026-06-30' : '2026-04-30';
            $outside = [];
            if ($row['starts_on'] < '2026-01-01') $outside[] = [$row['starts_on'], min($row['ends_on'] ?? '9999-12-31', '2025-12-31')];
            if (($row['ends_on'] ?? '9999-12-31') > $end) $outside[] = [max($row['starts_on'], (new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d')), $row['ends_on']];
            foreach ($outside as [$start, $stop]) hash_update($hash, json_encode([(int) $row['staff_id'], $start, $stop, self::identity($row)], JSON_THROW_ON_ERROR));
        }
        return hash_final($hash);
    }

    private function verifyInserted(array $cells, array $days): void
    {
        $shift = $this->db->prepare('SELECT shift_type_id, display_code, note, confirmed, extra_duty, shift_swap, pattern_changed, pending_confirmation FROM rota_entries WHERE staff_id = ? AND shift_date = ?');
        $text = $this->db->prepare('SELECT content FROM rota_cell_notes WHERE staff_id = ? AND shift_date = ?');
        foreach ($cells as $cell) {
            if ($cell['kind'] === 'text') {
                $text->execute([$cell['staff_id'], $cell['shift_date']]);
                if ($text->fetchColumn() !== $cell['content']) throw new RuntimeException('Imported text did not read back correctly.');
                continue;
            }
            $shift->execute([$cell['staff_id'], $cell['shift_date']]);
            $saved = $shift->fetch();
            if (!$saved || (int) $saved['shift_type_id'] !== $cell['shift_type_id'] || $saved['display_code'] !== $cell['display_code']
                || ($saved['note'] ?? '') !== $cell['note']) throw new RuntimeException('An imported shift did not read back correctly.');
            foreach (['confirmed', 'extra_duty', 'shift_swap', 'pattern_changed', 'pending_confirmation'] as $flag) {
                if ((bool) $saved[$flag] !== $cell[$flag]) throw new RuntimeException('An imported shift flag did not read back correctly.');
            }
        }
        $daySelect = $this->db->prepare('SELECT note FROM rota_day_notes WHERE shift_date = ?');
        foreach ($days as $day) {
            $daySelect->execute([$day['shift_date']]);
            if ($daySelect->fetchColumn() !== $day['note']) throw new RuntimeException('A day note did not read back correctly.');
        }
    }

    private function validate(array $manifest): void
    {
        if (($manifest['format'] ?? '') !== 'erc-hub-rota-history-2026-v1'
            || ($manifest['source_sha256'] ?? '') !== self::SOURCE_SHA) throw new RuntimeException('The reviewed rota manifest is missing or has changed.');
        $seen = [];
        foreach ($manifest['cells'] ?? [] as $cell) {
            $id = $cell['staff_id'] ?? 0; $date = $cell['shift_date'] ?? '';
            if (!self::validDate($date) || !((in_array($id, self::CORE_STAFF, true) && $date >= '2026-01-01' && $date <= '2026-04-30')
                || ($id === 245 && $date >= '2026-05-01' && $date <= '2026-06-30')
                || ($id === 4394 && in_array($date, ['2026-01-27', '2026-01-28'], true)))) throw new RuntimeException('A source cell is outside the approved scope.');
            if (isset($seen[$this->slot($cell)])) throw new RuntimeException('Duplicate source cells.');
            $seen[$this->slot($cell)] = true;
            if (($cell['kind'] ?? '') === 'shift') {
                if (trim((string) ($cell['display_code'] ?? '')) === '' || mb_strlen($cell['display_code']) > 12 || mb_strlen($cell['note'] ?? '') > 1000) throw new RuntimeException('Invalid source shift.');
                foreach (['confirmed', 'extra_duty', 'shift_swap', 'pattern_changed', 'pending_confirmation'] as $flag) {
                    if (!is_bool($cell[$flag] ?? null)) throw new RuntimeException('Invalid source flag.');
                }
            } elseif (($cell['kind'] ?? '') !== 'text' || trim((string) ($cell['content'] ?? '')) === '' || mb_strlen($cell['content']) > 500) {
                throw new RuntimeException('Invalid source text.');
            }
        }
        if (count($seen) !== 727) throw new RuntimeException('The reviewed source cell count has changed.');
        $historyIds = [];
        foreach ($manifest['histories'] ?? [] as $history) {
            $id = $history['staff_id'] ?? 0;
            if (!isset(self::BASELINES[$id]) || isset($historyIds[$id]) || $history['starts_on'] !== '2026-01-01'
                || $history['ends_on'] !== ($id === 245 ? '2026-06-30' : '2026-04-30')) throw new RuntimeException('Invalid history scope.');
            $next = $history['starts_on'];
            foreach ($history['segments'] as $segment) {
                if (!self::validDate($segment['starts_on']) || !self::validDate($segment['ends_on'])
                    || $segment['starts_on'] !== $next || $segment['ends_on'] < $next || $segment['ends_on'] > $history['ends_on']
                    || !is_bool($segment['is_vacant']) || trim($segment['display_name']) === '') throw new RuntimeException('Invalid history segment.');
                $next = (new DateTimeImmutable($segment['ends_on']))->modify('+1 day')->format('Y-m-d');
            }
            if ($next !== (new DateTimeImmutable($history['ends_on']))->modify('+1 day')->format('Y-m-d')) throw new RuntimeException('Incomplete source timeline.');
            $historyIds[$id] = true;
        }
        if (count($historyIds) !== 6) throw new RuntimeException('A reviewed position history is missing.');
        if (($manifest['temporary_periods'] ?? []) !== [['staff_id' => 4394, 'starts_on' => '2026-01-27', 'ends_on' => '2026-01-28']]) throw new RuntimeException('Unreviewed temporary periods.');
        $seenDays = [];
        foreach ($manifest['day_notes'] ?? [] as $day) {
            $date = $day['shift_date'];
            if (!self::validDate($date) || $date < '2026-01-01' || $date > '2026-04-30' || isset($seenDays[$date])
                || trim($day['note']) === '' || mb_strlen($day['note']) > 1000) throw new RuntimeException('Invalid day details.');
            $seenDays[$date] = true;
        }
        if (count($seenDays) !== 24) throw new RuntimeException('The reviewed day-note count has changed.');
    }

    private static function validDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function indexed(array $rows, string $field): array
    {
        $result = [];
        foreach ($rows as $row) $result[$row[$field]] = $row;
        return $result;
    }

    private function slot(array $cell): string { return $cell['staff_id'] . '|' . $cell['shift_date']; }

    private function assignmentValues(int $staffId, array $row): array
    {
        return [$staffId, $row['user_id'], $row['display_name'], $row['team_label'], (int) $row['is_vacant'],
            $row['starts_on'], $row['ends_on'], $row['changed_by_user_id'] ?? null];
    }

    private function audit(?int $staffId, string $date, string $summary): void
    {
        $statement = $this->db->prepare("INSERT INTO rota_audit_log (action, staff_id, shift_date, summary, actor_user_id, actor_username)
            VALUES ('legacy_workbook_imported', ?, ?, ?, NULL, 'legacy-import')");
        $statement->execute([$staffId, $date, $summary]);
    }
}
