<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/RepeatSchedule.php';
require_once __DIR__ . '/RepeatExceptions.php';

use DateTimeImmutable;
use PDO;

final class RotaDayNoteSchedules
{
    private const NOTE_FIELDS = ['note', 'note_ends_on', 'background_color', 'note_text_color', 'note_font_size_px',
        'note_bold', 'note_italic', 'note_underline', 'note_align', 'updated_at'];

    private readonly RepeatExceptions $exceptions;

    public function __construct(private readonly PDO $db, private readonly RepeatSchedule $repeat)
    {
        $this->exceptions = new RepeatExceptions($db, RepeatExceptions::ROTA_DAY_NOTES);
    }

    public function locked(int $rowId, string $date): ?array
    {
        $query = $this->db->prepare('SELECT ' . implode(', ', RepeatSchedule::FIELDS)
            . ' FROM rota_day_note_repeats WHERE row_id = ? AND shift_date = ? FOR UPDATE');
        $query->execute([$rowId, $date]);
        $schedule = $query->fetch();
        $query->closeCursor();
        return $schedule ? self::scheduleFields($schedule) : null;
    }

    public function save(int $rowId, string $date, ?array $schedule): void
    {
        if ($schedule === null) {
            $this->exceptions->remove($rowId, $date);
            $this->db->prepare('DELETE FROM rota_day_note_repeats WHERE row_id = ? AND shift_date = ?')->execute([$rowId, $date]);
            return;
        }
        $fields = RepeatSchedule::FIELDS;
        $columns = implode(', ', $fields);
        $updates = implode(', ', array_map(static fn (string $field): string => "$field = VALUES($field)", $fields));
        $statement = $this->db->prepare("INSERT INTO rota_day_note_repeats (row_id, shift_date, $columns)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE $updates");
        $statement->execute([$rowId, $date, ...array_values(self::scheduleFields($schedule))]);
    }

    public function removeRow(int $rowId): void
    {
        $this->exceptions->remove($rowId);
        $this->db->prepare('DELETE FROM rota_day_note_repeats WHERE row_id = ?')->execute([$rowId]);
    }

    public function selectedOccurrence(int $id, string $anchor, array $schedule, mixed $original): ?array
    {
        $statement = $this->db->prepare('SELECT note_ends_on, note_font_size_px FROM '
            . ($id ? 'rota_supplementary_day_notes WHERE shift_date = ? AND row_id = ?' : 'rota_day_notes WHERE shift_date = ?'));
        $statement->execute($id ? [$anchor, $id] : [$anchor]);
        $note = $statement->fetch();
        $statement->closeCursor();
        if (!$note) return null;
        $occurrence = $this->repeat->findOccurrence($schedule, $this->repeat->date($anchor),
            $this->repeat->date($note['note_ends_on'] ?? $anchor), $original, RepeatSchedule::bankHolidays($this->db), $this->exceptions->forOne($id, $anchor));
        if ($occurrence === null) return null;
        [$start, $end, $dates, $replacement] = $occurrence;
        $size = $replacement === null ? $note['note_font_size_px'] : ($replacement['note_font_size_px'] ?? null);
        return [$start, $end, $dates, $size === null ? null : (int) $size];
    }

    public function replaceOccurrence(int $rowId, string $anchor, array $dates, string $start, string $end, ?array $fields): void
    {
        $this->exceptions->replace($rowId, $anchor, $dates, $start, $end, $fields);
    }

    public function rowAppearsInMonth(int $rowId, DateTimeImmutable $month): bool
    {
        $last = $month->modify('last day of this month');
        $holidays = RepeatSchedule::bankHolidays($this->db);
        foreach ($this->records($month, $last, $holidays, $rowId) as $source) {
            if ($this->occurrences($source, $month, $last, $holidays, $this->exceptions->forOne($rowId, $source['shift_date'])) !== []) return true;
        }
        return false;
    }

    /** Overlay occurrences on rows for the visible period and return the editable originals. */
    public function project(array &$mainNotes, array &$rows, DateTimeImmutable $first, DateTimeImmutable $last,
        DateTimeImmutable $month, callable $normaliseNote): array
    {
        if (!$this->db->query('SELECT 1 FROM rota_day_note_repeats LIMIT 1')->fetchColumn()) return [];
        $holidays = RepeatSchedule::bankHolidays($this->db);
        $records = $this->records($first, $last, $holidays);
        $exceptions = $this->exceptions->forSeries(array_map(static fn (array $source): array => [(int) $source['row_id'], $source['shift_date']], $records));
        $sources = [];
        foreach ($records as $source) {
            $rowId = (int) $source['row_id'];
            $date = $source['shift_date'];
            if ($rowId === 0) unset($mainNotes[$date]);
            elseif (isset($rows[$rowId])) unset($rows[$rowId]['notes'][$date]);
            $sources["$rowId:$date"] = $normaliseNote(array_intersect_key($source, array_flip(['shift_date', ...self::NOTE_FIELDS])))
                + ['repeat_schedule' => self::scheduleFields($source)];
        }

        $occupied = [0 => self::occupiedDates($mainNotes)];
        foreach ($rows as $rowId => $row) $occupied[$rowId] = self::occupiedDates($row['notes']);
        $monthEnd = $month->modify('last day of this month');
        foreach ($records as $source) {
            $rowId = (int) $source['row_id'];
            $key = $rowId . ':' . $source['shift_date'];
            $from = $rowId ? $month : $first;
            $to = $rowId ? $monthEnd : $last;
            $dates = $this->occurrences($source, $from, $to, $holidays, $exceptions[$key] ?? []);
            if ($dates === []) continue;
            if ($rowId && !isset($rows[$rowId])) {
                $rows[$rowId] = ['id' => $rowId, 'month_start' => $source['row_month'], 'display_name' => $source['display_name'],
                    'display_order' => (int) $source['display_order'], 'height_px' => $source['height_px'] === null ? null : (int) $source['height_px'],
                    'repeat_only' => true, 'notes' => []];
                $occupied[$rowId] = [];
            }
            $note = $sources[$key];
            unset($note['repeat_schedule']);
            $note['repeat_source'] = $key;
            // Place a customised block before another occurrence from the same series can occupy its dates.
            usort($dates, static fn (array $a, array $b): int => [$a[3] === null, $a[0]] <=> [$b[3] === null, $b[0]]);
            foreach ($dates as [$start, $end, $originals, $replacement]) {
                $fields = $replacement === null ? $note : array_replace($note, $replacement);
                foreach (self::availableSpans(max($start, $from), min($end, $to), $occupied[$rowId]) as [$startDate, $endDate]) {
                    $occurrence = array_replace($fields, ['shift_date' => $startDate, 'note_ends_on' => $fields['note'] === '' ? null : $endDate,
                        'occurrence_date' => $originals[0], 'occurrence_start' => $start->format('Y-m-d'), 'occurrence_end' => $end->format('Y-m-d'),
                        'occurrence_changed' => $replacement !== null, 'occurrence_background_color' => $fields['background_color']]);
                    if ($rowId === 0 && $startDate !== $start->format('Y-m-d')) $occurrence['background_color'] = null;
                    if ($rowId === 0) $mainNotes[$startDate] = $occurrence;
                    else $rows[$rowId]['notes'][$startDate] = $occurrence;
                }
            }
        }
        return $sources;
    }

    private function records(DateTimeImmutable $from, DateTimeImmutable $to, array $holidays, ?int $rowId = null): array
    {
        [$earliest, $latest] = RepeatSchedule::queryBounds($from, $to, 31, $holidays);
        $noteFields = implode(', ', array_map(static fn (string $field): string => "COALESCE(primary_note.$field, extra.$field) AS $field", self::NOTE_FIELDS));
        $scope = $rowId === null ? '' : ' AND s.row_id = ?';
        $query = $this->db->prepare("SELECT s.*, $noteFields, r.month_start AS row_month, r.display_name, r.display_order, r.height_px
            FROM rota_day_note_repeats s
            LEFT JOIN rota_day_notes primary_note ON s.row_id = 0 AND primary_note.shift_date = s.shift_date
            LEFT JOIN rota_day_note_rows r ON r.id = s.row_id
            LEFT JOIN rota_supplementary_day_notes extra ON extra.row_id = r.id AND extra.shift_date = s.shift_date
            WHERE ((s.shift_date <= ? AND s.repeat_until >= ?) OR EXISTS (SELECT 1 FROM hub_repeat_exceptions e
                WHERE e.scope_key = 'rota_day_notes' AND e.series_id = s.row_id AND e.series_anchor = s.shift_date
                AND e.starts_on <= ? AND e.ends_on >= ?))$scope
              AND (primary_note.shift_date IS NOT NULL OR extra.shift_date IS NOT NULL)
            ORDER BY s.shift_date, s.row_id");
        $params = [$latest, $earliest, $to->format('Y-m-d'), $from->format('Y-m-d')];
        if ($rowId !== null) $params[] = $rowId;
        $query->execute($params);
        return $query->fetchAll();
    }

    private function occurrences(array $source, DateTimeImmutable $from, DateTimeImmutable $to, array $holidays, array $exceptions): array
    {
        return $this->repeat->occurrences(self::scheduleFields($source), $this->repeat->date($source['shift_date']),
            $this->repeat->date($source['note_ends_on'] ?? $source['shift_date']), $from, $to, $holidays, $exceptions);
    }

    private static function scheduleFields(array $source): array
    {
        $schedule = array_replace(array_fill_keys(RepeatSchedule::FIELDS, null), array_intersect_key($source, array_flip(RepeatSchedule::FIELDS)));
        if ($schedule['repeat_weekend_weekday'] !== null) $schedule['repeat_weekend_weekday'] = (int) $schedule['repeat_weekend_weekday'];
        return $schedule;
    }

    private static function occupiedDates(array $notes): array
    {
        $dates = [];
        foreach ($notes as $note) {
            $end = $note['note_ends_on'] ?? $note['shift_date'];
            for ($date = new DateTimeImmutable($note['shift_date']); $date->format('Y-m-d') <= $end; $date = $date->modify('+1 day')) {
                $dates[$date->format('Y-m-d')] = true;
            }
        }
        return $dates;
    }

    /** Preserve existing entries by splitting a repeated block around occupied dates. */
    private static function availableSpans(DateTimeImmutable $first, DateTimeImmutable $last, array &$occupied): array
    {
        $spans = [];
        $lastIndex = null;
        for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            if (isset($occupied[$date])) {
                $lastIndex = null;
                continue;
            }
            $occupied[$date] = true;
            if ($lastIndex === null) {
                $spans[] = [$date, $date];
                $lastIndex = array_key_last($spans);
            } else {
                $spans[$lastIndex][1] = $date;
            }
        }
        return $spans;
    }
}
