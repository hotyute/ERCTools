<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Throwable;

require_once __DIR__ . '/RotaTextSizes.php';
require_once __DIR__ . '/PortalSettingsRepository.php';
require_once __DIR__ . '/RotaShiftSwapRepository.php';
require_once __DIR__ . '/RotaDayNoteSchedules.php';

final class RotaRepository
{
    private const ROTA_EFFECTS = ['none', 'day', 'night', 'leave', 'vacancy'];
    public const NOTE_ROW_HEIGHT_MIN = 32;
    public const NOTE_ROW_HEIGHT_MAX = 640;
    private const NOTE_ROW_HEIGHT_KEY = 'rota-note-height:';
    private const NOTE_ROW_LAYOUTS = ['desktop', 'mobile'];

    private readonly DateTimeZone $timezone;
    private readonly array $textSizeLimits;
    private readonly int $customTextMinimumPx;
    private readonly RotaShiftSwapRepository $shiftSwaps;
    private readonly RepeatSchedule $repeatSchedule;
    private readonly RotaDayNoteSchedules $dayNoteSchedules;

    public function __construct(
        private readonly PDO $db,
        string $timezone,
        private readonly bool $temporaryStaffEnabled = true,
        private readonly ?HoursTrackerRepository $hoursTracker = null,
        private readonly ?NotificationRepository $notifications = null,
        array $textSizeLimits = [],
        private readonly bool $customTextScalingEnabled = false,
        int $customTextMinimumPx = RotaTextSizes::FITTED_MINIMUM_DEFAULT,
        private readonly ?EventCalendarRepository $eventCalendar = null,
        private readonly ?SickLeaveRepository $sickLeave = null,
        private readonly ?LeaveRepository $leave = null,
        private readonly ?RotaDaysOwedLinkRepository $daysOwedLinks = null
    ) {
        $this->timezone = new DateTimeZone($timezone);
        $this->textSizeLimits = RotaTextSizes::normalise($textSizeLimits);
        $this->customTextMinimumPx = RotaTextSizes::normaliseFittedMinimum($customTextMinimumPx);
        $this->shiftSwaps = new RotaShiftSwapRepository($db, $temporaryStaffEnabled);
        $this->repeatSchedule = new RepeatSchedule($this->timezone);
        $this->dayNoteSchedules = new RotaDayNoteSchedules($db, $this->repeatSchedule);
    }

    public function month(string $month, ?array $viewer = null): array
    {
        $start = $this->normaliseMonth($month);
        $end = $start->add(new DateInterval('P1M'));
        [$calendarStart, $calendarEnd] = $this->calendarRange($start, $end);
        $monthKey = $start->format('Y-m-d');
        $monthEndKey = $end->sub(new DateInterval('P1D'))->format('Y-m-d');
        // Read the revision before the month data. If a change lands during this
        // request, the live stream will still see a newer revision and reload it.
        $revision = $this->revisionForRange($calendarStart, $calendarEnd);
        $this->seedStaffFromUsers();
        $this->ensureMonth($monthKey);

        $staffStatement = $this->db->prepare(
            "SELECT rs.id, rsa.id AS assignment_id, rsa.user_id, rs.user_id AS linked_user_id,
                    rsa.display_name, rsa.team_label,
                    rs.display_order, rs.is_temporary, rsa.is_vacant, rs.description,
                    CASE WHEN rsa.is_vacant = 1 THEN 'XX' ELSE COALESCE(u.initials, '') END AS initials,
                    CASE WHEN rsa.is_vacant = 1 THEN '' ELSE COALESCE(u.avatar_colour, '') END AS avatar_colour,
                    DATE_FORMAT(rsa.starts_on, '%Y-%m-%d') AS assignment_starts_on,
                    DATE_FORMAT(rsa.ends_on, '%Y-%m-%d') AS assignment_ends_on
             FROM rota_staff rs
             JOIN rota_staff_assignments rsa ON rsa.id = COALESCE(
                 (SELECT rsa_current.id
                  FROM rota_staff_assignments rsa_current
                  WHERE rsa_current.staff_id = rs.id
                    AND rsa_current.starts_on <= ?
                    AND (rsa_current.ends_on IS NULL OR rsa_current.ends_on >= ?)
                  ORDER BY rsa_current.starts_on DESC, rsa_current.id DESC
                  LIMIT 1),
                 (SELECT rsa_first.id
                  FROM rota_staff_assignments rsa_first
                  WHERE rsa_first.staff_id = rs.id
                    AND rsa_first.starts_on > ? AND rsa_first.starts_on <= ?
                  ORDER BY rsa_first.starts_on, rsa_first.id
                  LIMIT 1)
             )
             LEFT JOIN users u ON u.id = rsa.user_id
             WHERE rs.active = 1 AND (rs.is_temporary = 0 OR ? = 1)
             ORDER BY rs.is_temporary, rs.display_order, rsa.display_name"
        );
        // Keep existing headings anchored to day one so moves are dated
        // correctly, but include positions first created later in the month.
        $staffStatement->execute([$monthKey, $monthKey, $monthKey, $monthEndKey, (int) $this->temporaryStaffEnabled]);
        $staff = $staffStatement->fetchAll();
        foreach ($staff as &$member) {
            foreach (['id', 'assignment_id'] as $field) {
                $member[$field] = (int) $member[$field];
            }
            $member['user_id'] = $member['user_id'] === null ? null : (int) $member['user_id'];
            $member['linked_user_id'] = $member['linked_user_id'] === null ? null : (int) $member['linked_user_id'];
            $member['display_order'] = (int) $member['display_order'];
            $member['is_temporary'] = (bool) $member['is_temporary'];
            $member['is_vacant'] = (bool) $member['is_vacant'];
            // Identification notes are for rota managers, not public rota viewers.
            if (empty($viewer['can_edit_rota'])) {
                unset($member['description']);
            }
            $member['assignments'] = [];
        }
        unset($member);

        $assignmentStatement = $this->db->prepare(
            "SELECT rsa.id, rsa.staff_id, rsa.user_id, rsa.display_name, rsa.team_label, rsa.is_vacant,
                    CASE WHEN es.shift_code = 'office' THEN 1 ELSE 0 END AS uses_office_hours,
                    CASE WHEN rsa.is_vacant = 1 THEN 'XX' ELSE COALESCE(u.initials, '') END AS initials,
                    CASE WHEN rsa.is_vacant = 1 THEN '' ELSE COALESCE(u.avatar_colour, '') END AS avatar_colour,
                    DATE_FORMAT(rsa.starts_on, '%Y-%m-%d') AS starts_on,
                    DATE_FORMAT(rsa.ends_on, '%Y-%m-%d') AS ends_on
             FROM rota_staff_assignments rsa
             JOIN rota_staff rs ON rs.id = rsa.staff_id AND rs.active = 1
                 AND (rs.is_temporary = 0 OR ? = 1)
             LEFT JOIN users u ON u.id = rsa.user_id
             LEFT JOIN hub_employee_shifts es ON es.user_id = rsa.user_id
             WHERE rsa.starts_on < ?
               AND (rsa.ends_on IS NULL OR rsa.ends_on >= ?)
             ORDER BY rsa.staff_id, rsa.starts_on, rsa.id"
        );
        $assignmentStatement->execute([
            (int) $this->temporaryStaffEnabled,
            $calendarEnd->format('Y-m-d'),
            // Include the day immediately before the visible calendar so a
            // change on its first day can still name the previous occupant.
            $calendarStart->sub(new DateInterval('P1D'))->format('Y-m-d'),
        ]);
        $assignmentsByStaff = [];
        foreach ($assignmentStatement->fetchAll() as $assignment) {
            foreach (['id', 'staff_id'] as $field) {
                $assignment[$field] = (int) $assignment[$field];
            }
            $assignment['user_id'] = $assignment['user_id'] === null ? null : (int) $assignment['user_id'];
            $assignment['is_vacant'] = (bool) $assignment['is_vacant'];
            $assignment['uses_office_hours'] = (bool) $assignment['uses_office_hours'];
            $assignmentsByStaff[$assignment['staff_id']][] = $assignment;
        }
        foreach ($staff as &$member) {
            $member['assignments'] = $assignmentsByStaff[$member['id']] ?? [];
            $monthEndAssignment = null;
            foreach ($member['assignments'] as $assignment) {
                if (
                    $assignment['starts_on'] <= $monthEndKey
                    && ($assignment['ends_on'] === null || $assignment['ends_on'] >= $monthEndKey)
                ) {
                    $monthEndAssignment = $assignment;
                    break;
                }
            }
            $member['month_end_assignment'] = $monthEndAssignment;
            $member['month_end_is_vacant'] = !$member['is_temporary']
                && ($monthEndAssignment === null || (bool) $monthEndAssignment['is_vacant']);
        }
        unset($member);

        $types = $this->db->query(
            'SELECT id, code, name, category, rota_effect, color, text_color, sort_order
             FROM rota_shift_types WHERE active = 1 ORDER BY sort_order, name'
        )->fetchAll();
        foreach ($types as &$type) {
            $type['id'] = (int) $type['id'];
            $type['sort_order'] = (int) $type['sort_order'];
        }
        unset($type);

        $entryStatement = $this->db->prepare(
            'SELECT re.id, re.staff_id, DATE_FORMAT(re.shift_date, "%Y-%m-%d") AS shift_date,
                    st.code AS type_code, st.name AS type_name, st.rota_effect, st.color, st.text_color,
                    re.display_code, re.text_size_px, re.wrap_text, re.work_start_time, re.work_end_time, re.work_shift_type,
                    COALESCE(re.note, "") AS note, re.confirmed, re.extra_duty,
                    re.shift_swap, re.pattern_changed, re.pending_confirmation,
                    DATE_FORMAT(re.updated_at, "%Y-%m-%dT%H:%i:%sZ") AS updated_at
             FROM rota_entries re
             JOIN rota_shift_types st ON st.id = re.shift_type_id
             JOIN rota_staff rs ON rs.id = re.staff_id AND rs.active = 1
                 AND (rs.is_temporary = 0 OR ? = 1)
             WHERE re.shift_date >= ? AND re.shift_date < ?'
        );
        $entryStatement->execute([(int) $this->temporaryStaffEnabled, $calendarStart->format('Y-m-d'), $calendarEnd->format('Y-m-d')]);
        $entries = [];
        $swapEntryIds = [];
        foreach ($entryStatement->fetchAll() as $entry) {
            $entries[$entry['staff_id'] . ':' . $entry['shift_date']] = $this->normaliseEntry($entry);
            if ($entry['shift_swap'] && in_array($entry['rota_effect'], ['day', 'night'], true)) {
                $swapEntryIds[] = (int) $entry['id'];
            }
        }
        $swapLinks = $this->shiftSwaps->links($swapEntryIds);
        $daysOwedLinks = $this->daysOwedLinks?->details($entries) ?? [];
        foreach ($entries as &$entry) {
            if (isset($swapLinks[$entry['id']])) $entry['swap_link'] = $swapLinks[$entry['id']];
            $entry += $daysOwedLinks[$entry['id']] ?? [];
        }
        unset($entry);

        if ($this->sickLeave && !empty($viewer['can_edit_rota']) && ($viewer['position'] ?? '') !== 'Observer') {
            $sickMarks = $this->sickLeave->marksForRange($calendarStart->format('Y-m-d'), $calendarEnd->format('Y-m-d'));
            foreach ($entries as $key => &$entry) $entry['sick_leave_counted'] = isset($sickMarks[$key]);
            unset($entry);
        }
        if ($this->leave && !empty($viewer['can_edit_rota']) && ($viewer['position'] ?? '') !== 'Observer') {
            $leaveStates = $this->leave->rotaLeaveStates($calendarStart->format('Y-m-d'), $calendarEnd->modify('-1 day')->format('Y-m-d'));
            foreach ($leaveStates as $key => $status) {
                if (isset($entries[$key])) {
                    $entries[$key]['leave_count_state'] = $status;
                }
            }
        }

        $noteStatement = $this->db->prepare(
            'SELECT DATE_FORMAT(shift_date, "%Y-%m-%d") AS shift_date, note,
                    DATE_FORMAT(note_ends_on, "%Y-%m-%d") AS note_ends_on, background_color,
                    note_text_color, note_font_size_px, note_bold, note_italic, note_underline, note_align,
                    DATE_FORMAT(updated_at, "%Y-%m-%dT%H:%i:%sZ") AS updated_at
             FROM rota_day_notes
             WHERE shift_date < ? AND COALESCE(note_ends_on, shift_date) >= ?
             ORDER BY shift_date'
        );
        $noteStatement->execute([$calendarEnd->format('Y-m-d'), $calendarStart->format('Y-m-d')]);
        $notes = [];
        foreach ($noteStatement->fetchAll() as $note) {
            $notes[$note['shift_date']] = $this->normaliseDayNote($note);
        }
        $noteRowsStatement = $this->db->prepare(
            'SELECT id, DATE_FORMAT(month_start, "%Y-%m-%d") AS month_start, display_name, display_order, height_px
             FROM rota_day_note_rows WHERE month_start = ? ORDER BY display_order, id'
        );
        $noteRowsStatement->execute([$monthKey]);
        $noteRows = [];
        foreach ($noteRowsStatement->fetchAll() as $row) {
            $row['id'] = (int) $row['id'];
            $row['display_order'] = (int) $row['display_order'];
            $row['height_px'] = $row['height_px'] === null ? null : (int) $row['height_px'];
            $row['notes'] = [];
            $noteRows[$row['id']] = $row;
        }
        // One query for every supplementary row, not one query per row.
        if ($noteRows) {
            $placeholders = implode(',', array_fill(0, count($noteRows), '?'));
            $extraNotesStatement = $this->db->prepare(
                "SELECT row_id, DATE_FORMAT(shift_date, '%Y-%m-%d') AS shift_date, note,
                        DATE_FORMAT(note_ends_on, '%Y-%m-%d') AS note_ends_on, background_color,
                        note_text_color, note_font_size_px, note_bold, note_italic, note_underline, note_align,
                        DATE_FORMAT(updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at
                 FROM rota_supplementary_day_notes WHERE row_id IN ($placeholders) ORDER BY row_id, shift_date"
            );
            $extraNotesStatement->execute(array_keys($noteRows));
            foreach ($extraNotesStatement->fetchAll() as $note) {
                $rowId = (int) $note['row_id'];
                unset($note['row_id']);
                $noteRows[$rowId]['notes'][$note['shift_date']] = $this->normaliseDayNote($note);
            }
        }
        $repeatSources = $this->dayNoteSchedules->project($notes, $noteRows, $calendarStart, $calendarEnd->modify('-1 day'),
            $start, $this->normaliseDayNote(...));

        $cellNoteStatement = $this->db->prepare(
            'SELECT rcn.id, rcn.staff_id, DATE_FORMAT(rcn.shift_date, "%Y-%m-%d") AS shift_date,
                    rcn.content, rcn.text_color, rcn.font_size_px, rcn.is_bold, rcn.is_italic,
                    rcn.is_underline, rcn.text_align,
                    DATE_FORMAT(rcn.updated_at, "%Y-%m-%dT%H:%i:%sZ") AS updated_at
             FROM rota_cell_notes rcn
             JOIN rota_staff rs ON rs.id = rcn.staff_id AND rs.active = 1
                 AND (rs.is_temporary = 0 OR ? = 1)
             WHERE rcn.shift_date >= ? AND rcn.shift_date < ?'
        );
        $cellNoteStatement->execute([(int) $this->temporaryStaffEnabled, $calendarStart->format('Y-m-d'), $calendarEnd->format('Y-m-d')]);
        $cellNotes = [];
        foreach ($cellNoteStatement->fetchAll() as $cellNote) {
            foreach (['id', 'staff_id'] as $field) {
                $cellNote[$field] = (int) $cellNote[$field];
            }
            $cellNote['font_size_px'] = $cellNote['font_size_px'] === null ? null : (int) $cellNote['font_size_px'];
            foreach (['is_bold', 'is_italic', 'is_underline'] as $field) {
                $cellNote[$field] = (bool) $cellNote[$field];
            }
            $cellNote['kind'] = 'text';
            $cellNotes[$cellNote['staff_id'] . ':' . $cellNote['shift_date']] = $cellNote;
        }

        $privateNotes = [];
        if ($viewer !== null && !empty($viewer['id']) && ($viewer['position'] ?? '') !== 'Observer') {
            $privateSql =
                'SELECT rpn.id, rpn.staff_id, DATE_FORMAT(rpn.shift_date, "%Y-%m-%d") AS shift_date,
                        rpn.content,
                        ' . $this->privateNoteReplyColumns() . ',
                        COALESCE(editor.display_name, editor.username, "Former account") AS updated_by_name,
                        DATE_FORMAT(rpn.updated_at, "%Y-%m-%dT%H:%i:%sZ") AS updated_at
                 FROM rota_private_notes rpn
                 JOIN rota_staff rs ON rs.id = rpn.staff_id AND rs.active = 1
                     AND (rs.is_temporary = 0 OR ? = 1)
                 LEFT JOIN users editor ON editor.id = rpn.updated_by_user_id
                 LEFT JOIN rota_private_note_reads private_read ON private_read.note_id = rpn.id AND private_read.user_id = ?
                 WHERE rpn.shift_date >= ? AND rpn.shift_date < ?';
            $privateParameters = [(int) $viewer['id'], (int) $this->temporaryStaffEnabled, (int) $viewer['id'],
                $calendarStart->format('Y-m-d'), $calendarEnd->format('Y-m-d')];
            if (empty($viewer['can_edit_rota'])) {
                $privateSql .=
                    ' AND EXISTS (
                        SELECT 1 FROM rota_staff_assignments private_assignment
                        WHERE private_assignment.staff_id = rpn.staff_id
                          AND private_assignment.user_id = ?
                          AND private_assignment.starts_on <= rpn.shift_date
                          AND (private_assignment.ends_on IS NULL OR private_assignment.ends_on >= rpn.shift_date)
                    )';
                $privateParameters[] = (int) $viewer['id'];
            }
            $privateStatement = $this->db->prepare($privateSql);
            $privateStatement->execute($privateParameters);
            foreach ($privateStatement->fetchAll() as $privateNote) {
                $privateNote['id'] = (int) $privateNote['id'];
                $privateNote['staff_id'] = (int) $privateNote['staff_id'];
                $privateNote = $this->normalisePrivateReplyCounts($privateNote);
                $privateNotes[$privateNote['staff_id'] . ':' . $privateNote['shift_date']] = $privateNote;
            }
        }

        $holidayStatement = $this->db->prepare(
            'SELECT DATE_FORMAT(holiday_date, "%Y-%m-%d") AS holiday_date, title, source,
                    DATE_FORMAT(updated_at, "%Y-%m-%dT%H:%i:%sZ") AS updated_at
             FROM rota_bank_holidays WHERE holiday_date >= ? AND holiday_date < ?'
        );
        $holidayStatement->execute([$calendarStart->format('Y-m-d'), $calendarEnd->format('Y-m-d')]);
        $holidays = [];
        foreach ($holidayStatement->fetchAll() as $holiday) {
            $holidays[$holiday['holiday_date']] = $holiday;
        }

        $monthStatement = $this->db->prepare(
            'SELECT status, COALESCE(announcement, "") AS announcement, day_note_height_px,
                    DATE_FORMAT(published_at, "%Y-%m-%dT%H:%i:%sZ") AS published_at,
                    DATE_FORMAT(updated_at, "%Y-%m-%dT%H:%i:%sZ") AS updated_at
             FROM rota_months WHERE month_start = ?'
        );
        $monthStatement->execute([$monthKey]);
        $monthRecord = $monthStatement->fetch() ?: ['status' => 'draft', 'announcement' => ''];
        $monthRecord['day_note_height_px'] = isset($monthRecord['day_note_height_px']) ? (int) $monthRecord['day_note_height_px'] : null;

        $days = [];
        for ($day = $start; $day < $end; $day = $day->add(new DateInterval('P1D'))) {
            $date = $day->format('Y-m-d');
            $days[] = [
                'date' => $date,
                'day' => (int) $day->format('j'),
                'weekday' => strtoupper($day->format('D')),
                'weekend' => in_array($day->format('N'), ['6', '7'], true),
                'today' => $date === (new DateTimeImmutable('today', $this->timezone))->format('Y-m-d'),
                'bank_holiday' => isset($holidays[$date]),
                'bank_holiday_title' => $holidays[$date]['title'] ?? '',
            ];
        }

        $calendarDays = [];
        for ($day = $calendarStart; $day < $calendarEnd; $day = $day->add(new DateInterval('P1D'))) {
            $date = $day->format('Y-m-d');
            $calendarDays[] = [
                'date' => $date,
                'day' => (int) $day->format('j'),
                'weekday' => strtoupper($day->format('D')),
                'weekend' => in_array($day->format('N'), ['6', '7'], true),
                'today' => $date === (new DateTimeImmutable('today', $this->timezone))->format('Y-m-d'),
                'bank_holiday' => isset($holidays[$date]),
                'bank_holiday_title' => $holidays[$date]['title'] ?? '',
            ];
        }

        $vacantStaffIds = [];
        foreach ($staff as $member) {
            if ($member['month_end_is_vacant']) {
                $vacantStaffIds[(int) $member['id']] = true;
            }
        }
        $isVacantOn = static function (int $staffId, string $date) use ($assignmentsByStaff): bool {
            foreach ($assignmentsByStaff[$staffId] ?? [] as $assignment) {
                if (
                    $assignment['starts_on'] <= $date
                    && ($assignment['ends_on'] === null || $assignment['ends_on'] >= $date)
                ) {
                    return (bool) $assignment['is_vacant'];
                }
            }
            // No assignment means the position was not yet active on this date.
            return true;
        };
        $counts = ['D' => 0, 'N' => 0, 'L' => 0, 'S' => 0, 'XX' => count($vacantStaffIds), 'total' => 0];
        foreach ($entries as $entry) {
            if ($entry['shift_date'] < $monthKey || $entry['shift_date'] >= $end->format('Y-m-d')) {
                continue;
            }
            // A vacant rota line is one open position, regardless of how many
            // placeholder cells it contains. Vacancies are never working shifts.
            if ($isVacantOn((int) $entry['staff_id'], (string) $entry['shift_date']) || $entry['rota_effect'] === 'vacancy') {
                continue;
            }
            $counts['total']++;
            $countKey = match ($entry['rota_effect']) {
                'day' => 'D',
                'night' => 'N',
                'leave' => 'L',
                default => null,
            };
            if ($countKey !== null) {
                $counts[$countKey]++;
            }
        }

        return [
            'month' => $start->format('Y-m'),
            'label' => $start->format('F Y'),
            'days' => $days,
            'calendar_days' => $calendarDays,
            'staff' => $staff,
            'shift_types' => $types,
            'working_hours_defaults' => (new PortalSettingsRepository($this->db))->rotaWorkingHoursDefaults(),
            'entries' => $entries,
            'cell_notes' => $cellNotes,
            'private_notes' => $privateNotes,
            'day_notes' => $notes,
            'day_note_repeat_sources' => $repeatSources,
            'calendar_events' => $this->eventCalendar && $viewer ? $this->eventCalendar->rotaDays($viewer, $calendarStart->format('Y-m-d'), $calendarEnd->modify('-1 day')->format('Y-m-d')) : [],
            'can_view_event_calendar' => $this->eventCalendar !== null && $viewer !== null && EventCalendarRepository::canView($viewer),
            'can_view_stripped_event_calendar' => $viewer !== null && $this->eventCalendar?->canViewStripped($viewer) === true,
            'day_note_rows' => array_values($noteRows),
            'note_row_height_limits' => ['min' => self::NOTE_ROW_HEIGHT_MIN, 'max' => self::NOTE_ROW_HEIGHT_MAX],
            'bank_holidays' => $holidays,
            'month_record' => $monthRecord,
            'counts' => $counts,
            'temporary_staff_enabled' => $this->temporaryStaffEnabled,
            'text_size_limits' => $this->textSizeLimits,
            'custom_text_scaling_enabled' => $this->customTextScalingEnabled,
            'custom_text_min_px' => $this->customTextMinimumPx,
            'revision' => $revision,
            'server_time' => (new DateTimeImmutable('now', $this->timezone))->format(DATE_ATOM),
        ];
    }

    public function revision(string $month): int
    {
        $start = $this->normaliseMonth($month);
        $end = $start->add(new DateInterval('P1M'));
        [$calendarStart, $calendarEnd] = $this->calendarRange($start, $end);
        return $this->revisionForRange($calendarStart, $calendarEnd);
    }

    public function settingsChanged(array $actor, string $summary = 'Rota site settings updated'): void
    {
        $this->audit('rota_settings_updated', null, null, $summary, $actor);
    }

    public function saveEntry(array $payload, array $actor): array
    {
        return $this->saveEntryInternal($payload, $actor);
    }

    public function shiftSwapOptions(string $date): array
    {
        if ($this->normaliseDate($date) === null) throw new InvalidArgumentException('Choose a valid swap date.');
        $this->normaliseMonth(substr($date, 0, 7));
        return $this->shiftSwaps->options($date);
    }

    public function saveCell(array $payload, array $actor): array
    {
        return $this->saveCellInternal($payload, $actor);
    }

    /** @return list<array<string, mixed>> */
    public function saveCells(array $payloads, array $actor): array
    {
        if ($payloads === [] || count($payloads) > 500) {
            throw new InvalidArgumentException('Choose between 1 and 500 rota cells.');
        }
        foreach ($payloads as $payload) {
            if (!is_array($payload)) {
                throw new InvalidArgumentException('Every rota cell must contain valid details.');
            }
        }

        $this->db->beginTransaction();
        try {
            $saved = [];
            foreach ($payloads as $payload) {
                $saved[] = $this->saveCellInternal($payload, $actor, false);
            }
            $this->db->commit();
            return $saved;
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    /** @return list<array<string, mixed>> */
    public function saveEntries(array $payloads, array $actor): array
    {
        if ($payloads === [] || count($payloads) > 500) {
            throw new InvalidArgumentException('Choose between 1 and 500 rota cells.');
        }
        foreach ($payloads as $payload) {
            if (!is_array($payload)) {
                throw new InvalidArgumentException('Every rota cell must contain valid shift details.');
            }
        }

        $this->db->beginTransaction();
        try {
            $saved = [];
            foreach ($payloads as $payload) {
                $saved[] = $this->saveEntryInternal($payload, $actor, false);
            }
            $this->db->commit();
            return $saved;
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    public function savePrivateNote(array $payload, array $actor): array
    {
        $staffId = filter_var($payload['staff_id'] ?? null, FILTER_VALIDATE_INT);
        $date = $this->normaliseDate((string) ($payload['date'] ?? ''));
        if (!$staffId || $date === null) {
            throw new InvalidArgumentException('Choose a valid rota position and date.');
        }
        $person = $this->assertPrivateNoteAccess((int) $staffId, $date, $actor);
        $content = trim((string) ($payload['content'] ?? ''));
        if (mb_strlen($content) > 4000) {
            throw new InvalidArgumentException('Keep the private note to 4,000 characters or fewer.');
        }

        $this->db->beginTransaction();
        try {
            if ((bool) $person['is_temporary']) $this->lockTemporarySlot((int) $staffId, $date);
            if ($content === '') {
                $delete = $this->db->prepare('DELETE FROM rota_private_notes WHERE staff_id = ? AND shift_date = ?');
                $delete->execute([$staffId, $date]);
                if ($delete->rowCount() > 0) {
                    $this->audit('private_note_deleted', (int) $staffId, $date, 'Private rota note deleted', $actor);
                }
                $this->db->commit();
                return [
                    'deleted' => true,
                    'staff_id' => (int) $staffId,
                    'shift_date' => $date,
                    'person_name' => $person['display_name'],
                ];
            }

            $statement = $this->db->prepare(
                'INSERT INTO rota_private_notes
                    (staff_id, shift_date, content, created_by_user_id, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE content = VALUES(content), updated_by_user_id = VALUES(updated_by_user_id)'
            );
            $statement->execute([$staffId, $date, $content, $actor['id'], $actor['id']]);
            $this->audit('private_note_saved', (int) $staffId, $date, 'Private rota note updated', $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        $saved = $this->db->prepare(
            'SELECT rpn.id, rpn.staff_id, DATE_FORMAT(rpn.shift_date, "%Y-%m-%d") AS shift_date,
                    rpn.content, COALESCE(u.display_name, u.username, "Former account") AS updated_by_name,
                    ' . $this->privateNoteReplyColumns() . ',
                    DATE_FORMAT(rpn.updated_at, "%Y-%m-%dT%H:%i:%sZ") AS updated_at
             FROM rota_private_notes rpn
             LEFT JOIN users u ON u.id = rpn.updated_by_user_id
             LEFT JOIN rota_private_note_reads private_read ON private_read.note_id = rpn.id AND private_read.user_id = ?
             WHERE rpn.staff_id = ? AND rpn.shift_date = ?'
        );
        $saved->execute([(int) $actor['id'], (int) $actor['id'], $staffId, $date]);
        $note = $saved->fetch();
        if (!$note) {
            throw new InvalidArgumentException('The private note could not be loaded after saving.');
        }
        $note['id'] = (int) $note['id'];
        $note['staff_id'] = (int) $note['staff_id'];
        return $this->normalisePrivateReplyCounts($note);
    }

    public function privateNoteReplies(array $payload, array $actor): array
    {
        $note = $this->privateNoteForDiscussion($payload, $actor);
        return $this->privateNoteDiscussion((int) $note['id'], (int) $actor['id']);
    }

    public function replyToPrivateNote(array $payload, array $actor): array
    {
        $content = trim((string) ($payload['content'] ?? ''));
        if ($content === '' || mb_strlen($content) > 4000) {
            throw new InvalidArgumentException('Write a reply of between 1 and 4,000 characters.');
        }
        $this->db->beginTransaction();
        try {
            // Lock the parent so a deletion cannot detach this reply, and never
            // attach a stale composer to a different note on the same date.
            $note = $this->privateNoteForDiscussion($payload, $actor, true);
            $insert = $this->db->prepare('INSERT INTO rota_private_note_replies (note_id, user_id, content) VALUES (?, ?, ?)');
            $insert->execute([(int) $note['id'], (int) $actor['id'], $content]);
            $this->audit('private_note_reply_added', (int) $note['staff_id'], $note['shift_date'], 'Private rota note reply added', $actor);
            $this->notifyPrivateNoteReply($note, $actor);
            $discussion = $this->privateNoteDiscussion((int) $note['id'], (int) $actor['id']);
            $this->db->commit();
            return $discussion;
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    public function markPrivateNoteRepliesRead(array $payload, array $actor): array
    {
        $throughId = filter_var($payload['through_reply_id'] ?? null, FILTER_VALIDATE_INT);
        if ($throughId === false || $throughId === null || $throughId < 0) {
            throw new InvalidArgumentException('Choose the last displayed private reply to mark as read.');
        }
        $this->db->beginTransaction();
        try {
            $note = $this->privateNoteForDiscussion($payload, $actor, true);
            $noteId = (int) $note['id'];
            $userId = (int) $actor['id'];
            if ($throughId > 0) {
                $reply = $this->db->prepare('SELECT id FROM rota_private_note_replies WHERE note_id = ? AND id = ?');
                $reply->execute([$noteId, $throughId]);
                if (!$reply->fetchColumn()) {
                    throw new InvalidArgumentException('That reply does not belong to this private note.');
                }
            }
            $previous = $this->db->prepare('SELECT last_read_reply_id FROM rota_private_note_reads WHERE note_id = ? AND user_id = ?');
            $previous->execute([$noteId, $userId]);
            if ($throughId > (int) $previous->fetchColumn()) {
                $read = $this->db->prepare(
                    'INSERT INTO rota_private_note_reads (note_id, user_id, last_read_reply_id)
                     VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE last_read_reply_id = GREATEST(last_read_reply_id, VALUES(last_read_reply_id)),
                                             read_at = CURRENT_TIMESTAMP'
                );
                $read->execute([$noteId, $userId, $throughId]);
                $this->audit('private_note_replies_read', (int) $note['staff_id'], $note['shift_date'], 'Private rota replies read', $actor);
            }
            $counts = $this->db->prepare(
                'SELECT rpn.id AS note_id, ' . $this->privateNoteReplyColumns() . '
                 FROM rota_private_notes rpn
                 LEFT JOIN rota_private_note_reads private_read ON private_read.note_id = rpn.id AND private_read.user_id = ?
                 WHERE rpn.id = ?'
            );
            $counts->execute([$userId, $userId, $noteId]);
            $result = $this->normalisePrivateReplyCounts($counts->fetch());
            $result['note_id'] = (int) $result['note_id'];
            $this->db->commit();
            return $result;
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    // Shared by the month payload, saved notes and read acknowledgements.
    // The caller supplies the viewer ID for the author exclusion and read join.
    private function privateNoteReplyColumns(): string
    {
        return '(SELECT COUNT(*) FROM rota_private_note_replies reply WHERE reply.note_id = rpn.id) AS reply_count,
                (SELECT COALESCE(MAX(reply.id), 0) FROM rota_private_note_replies reply WHERE reply.note_id = rpn.id) AS last_reply_id,
                COALESCE(private_read.last_read_reply_id, 0) AS last_read_reply_id,
                (SELECT COUNT(*) FROM rota_private_note_replies reply
                 WHERE reply.note_id = rpn.id AND reply.id > COALESCE(private_read.last_read_reply_id, 0)
                   AND (reply.user_id IS NULL OR reply.user_id <> ?)) AS unread_reply_count';
    }

    private function normalisePrivateReplyCounts(array $note): array
    {
        foreach (['reply_count', 'last_reply_id', 'last_read_reply_id', 'unread_reply_count'] as $field) {
            $note[$field] = (int) $note[$field];
        }
        return $note;
    }

    private function privateNoteForDiscussion(array $payload, array $actor, bool $lock = false): array
    {
        $staffId = filter_var($payload['staff_id'] ?? null, FILTER_VALIDATE_INT);
        $noteId = filter_var($payload['note_id'] ?? null, FILTER_VALIDATE_INT);
        $date = $this->normaliseDate((string) ($payload['date'] ?? ''));
        if (!$staffId || $staffId < 1 || !$noteId || $noteId < 1 || $date === null) {
            throw new InvalidArgumentException('Choose a saved private rota note to open its replies.');
        }
        $person = $this->assertPrivateNoteAccess((int) $staffId, $date, $actor);
        if ($lock && (bool) $person['is_temporary']) $this->lockTemporarySlot((int) $staffId, $date);
        $statement = $this->db->prepare(
            'SELECT id, staff_id, created_by_user_id, updated_by_user_id, DATE_FORMAT(shift_date, "%Y-%m-%d") AS shift_date
             FROM rota_private_notes WHERE id = ? AND staff_id = ? AND shift_date = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute([$noteId, $staffId, $date]);
        $note = $statement->fetch();
        if (!$note) {
            throw new InvalidArgumentException('This private note was deleted or replaced. Close it and reopen the current note before replying.');
        }
        $note['person_name'] = $person['display_name'];
        $note['occupant_user_id'] = $person['occupant_user_id'];
        return $note;
    }

    private function notifyPrivateNoteReply(array $note, array $actor): void
    {
        if ($this->notifications === null) {
            return;
        }
        // Notify only people directly involved, not every rota editor. Recheck
        // their current permissions so former occupants/managers get no alert.
        $targets = $this->db->prepare(
            'SELECT u.id, u.username, u.display_name, u.position
             FROM users u WHERE u.active = 1 AND u.position <> "Observer" AND u.id <> ?
               AND (u.id = ? OR u.id = ? OR u.id = ? OR EXISTS (
                   SELECT 1 FROM rota_private_note_replies reply WHERE reply.note_id = ? AND reply.user_id = u.id
               ))'
        );
        $targets->execute([(int) $actor['id'], $note['occupant_user_id'], $note['created_by_user_id'],
            $note['updated_by_user_id'], (int) $note['id']]);
        $permissions = new PermissionRepository($this->db);
        $dateLabel = (new DateTimeImmutable($note['shift_date'], $this->timezone))->format('j M Y');
        $author = trim((string) ($actor['display_name'] ?? '')) ?: (string) $actor['username'];
        $link = '/rota?' . http_build_query([
            'month' => substr($note['shift_date'], 0, 7),
            'focus_date' => $note['shift_date'],
            'focus_staff' => (int) $note['staff_id'],
            'private_note' => (int) $note['id'],
        ]);
        foreach ($targets->fetchAll() as $target) {
            $targetId = (int) $target['id'];
            $flags = $permissions->flagsFor($target);
            if ($targetId !== (int) ($note['occupant_user_id'] ?? 0) && empty($flags['can_edit_rota'])) {
                continue;
            }
            $this->notifications->create(
                $targetId,
                'rota_private_note_reply',
                'New private rota reply',
                $author . ' replied to the private rota note for ' . $note['person_name'] . ' on ' . $dateLabel . '.',
                $link,
                (int) $actor['id']
            );
        }
    }

    private function privateNoteDiscussion(int $noteId, int $userId): array
    {
        $statement = $this->db->prepare(
            'SELECT reply.id, reply.user_id, reply.content,
                    COALESCE(u.display_name, u.username, "Former account") AS author_name,
                    COALESCE(u.initials, "") AS author_initials, u.avatar_colour AS author_avatar_colour,
                    DATE_FORMAT(reply.created_at, "%Y-%m-%dT%H:%i:%sZ") AS created_at
             FROM rota_private_note_replies reply
             LEFT JOIN users u ON u.id = reply.user_id
             WHERE reply.note_id = ? ORDER BY reply.id'
        );
        $statement->execute([$noteId]);
        $replies = $statement->fetchAll();
        foreach ($replies as &$reply) {
            $reply['id'] = (int) $reply['id'];
            $reply['user_id'] = $reply['user_id'] === null ? null : (int) $reply['user_id'];
        }
        unset($reply);
        $read = $this->db->prepare('SELECT last_read_reply_id FROM rota_private_note_reads WHERE note_id = ? AND user_id = ?');
        $read->execute([$noteId, $userId]);
        $lastReadId = (int) $read->fetchColumn();
        return [
            'note_id' => $noteId,
            'reply_count' => count($replies),
            'last_reply_id' => $replies ? $replies[array_key_last($replies)]['id'] : 0,
            'last_read_reply_id' => $lastReadId,
            'unread_reply_count' => count(array_filter($replies, static fn (array $reply): bool =>
                $reply['id'] > $lastReadId && $reply['user_id'] !== $userId)),
            'replies' => $replies,
        ];
    }

    private function validateTextSize(mixed $value, string $kind, ?int $staffId, string $date, ?int $noteRowId = null): ?int
    {
        $size = filter_var($value, FILTER_VALIDATE_INT);
        $range = $this->textSizeLimits[$kind];
        $existing = null;
        // Narrowing the limits must not prevent an unchanged historical size
        // from being saved when someone edits the note, flags or other details.
        if ($value !== null && $value !== '' && $size !== false && ($size < $range['min'] || $size > $range['max'])) {
            [$table, $field] = match ($kind) {
                'shift' => ['rota_entries', 'text_size_px'],
                'cell' => ['rota_cell_notes', 'font_size_px'],
                'day' => [$noteRowId === null ? 'rota_day_notes' : 'rota_supplementary_day_notes', 'note_font_size_px'],
            };
            $statement = $this->db->prepare("SELECT $field FROM $table WHERE shift_date = ?"
                . ($kind === 'day' ? ($noteRowId === null ? '' : ' AND row_id = ?') : ' AND staff_id = ?'));
            $statement->execute($kind === 'day' ? ($noteRowId === null ? [$date] : [$date, $noteRowId]) : [$date, $staffId]);
            $storedSize = $statement->fetchColumn();
            $existing = $storedSize === false || $storedSize === null ? null : (int) $storedSize;
        }
        return RotaTextSizes::validate($value, $kind, $this->textSizeLimits, $existing);
    }

    private function saveCellInternal(array $payload, array $actor, bool $manageTransaction = true): array
    {
        $kind = strtolower(trim((string) ($payload['kind'] ?? 'shift')));
        if ($kind === 'text') {
            return $this->saveCellNoteInternal($payload, $actor, $manageTransaction);
        }
        if ($kind === 'clear') {
            $payload['type_code'] = '';
        }
        $entry = $this->saveEntryInternal($payload, $actor, $manageTransaction);
        return ($entry['deleted'] ?? false)
            ? ['kind' => 'clear'] + $entry
            : ['kind' => 'shift'] + $entry;
    }

    private function saveCellNoteInternal(array $payload, array $actor, bool $manageTransaction = true): array
    {
        $staffId = filter_var($payload['staff_id'] ?? null, FILTER_VALIDATE_INT);
        $date = $this->normaliseDate((string) ($payload['date'] ?? ''));
        if (!$staffId || $date === null) {
            throw new InvalidArgumentException('Choose a valid rota position and date.');
        }

        $staffStatement = $this->db->prepare('SELECT display_name, is_temporary FROM rota_staff WHERE id = ? AND active = 1');
        $staffStatement->execute([$staffId]);
        $staff = $staffStatement->fetch();
        if (!$staff) {
            throw new InvalidArgumentException('That rota position is no longer available.');
        }
        if (!$this->assignmentForSlot((int) $staffId, $date)) {
            throw new InvalidArgumentException('This rota position is not active on that date.');
        }
        if ((bool) $staff['is_temporary']) {
            if (!$this->temporaryStaffEnabled) {
                throw new InvalidArgumentException('Temporary rota staff are disabled in Site Settings.');
            }
        }

        $content = trim((string) ($payload['text'] ?? $payload['content'] ?? ''));
        $content = $content === '' ? '' : mb_substr($content, 0, 500);
        $textColorValue = trim((string) ($payload['text_color'] ?? ''));
        $textColor = $textColorValue === '' ? null : $this->normaliseColour($textColorValue, 'text');
        $fontSizeValue = $payload['font_size_px'] ?? null;
        $fontSize = $this->validateTextSize($fontSizeValue, 'cell', (int) $staffId, $date);
        $align = strtolower(trim((string) ($payload['text_align'] ?? 'center')));
        if (!in_array($align, ['left', 'center', 'right'], true)) {
            throw new InvalidArgumentException('Choose a valid text alignment.');
        }
        $bold = filter_var($payload['is_bold'] ?? false, FILTER_VALIDATE_BOOL) ? 1 : 0;
        $italic = filter_var($payload['is_italic'] ?? false, FILTER_VALIDATE_BOOL) ? 1 : 0;
        $underline = filter_var($payload['is_underline'] ?? false, FILTER_VALIDATE_BOOL) ? 1 : 0;

        if ($manageTransaction) {
            $this->db->beginTransaction();
        }
        try {
            if ((bool) $staff['is_temporary']) $this->lockTemporarySlot((int) $staffId, $date);
            if ($content === '') {
                $this->clearRotaCellContents((int) $staffId, $date, $payload, $actor);
                $this->audit('cell_cleared', (int) $staffId, $date, $staff['display_name'] . ' cell cleared', $actor);
                if ($manageTransaction) {
                    $this->db->commit();
                }
                return ['kind' => 'clear', 'deleted' => true, 'staff_id' => (int) $staffId, 'shift_date' => $date];
            }

            $this->hoursTracker?->cancelRotaHours((int) $staffId, $date, $actor);
            $this->sickLeave?->syncEntry((int) $staffId, $date, '', [], $actor);
            $this->leave?->syncRotaLeave($staffId, $date, null, false, $payload, $actor);
            $this->shiftSwaps->unlinkCell((int) $staffId, $date, $actor);
            $this->daysOwedLinks?->unlinkMatching('re.staff_id = ? AND re.shift_date = ?', [$staffId, $date], $actor);
            $this->db->prepare('DELETE FROM rota_entries WHERE staff_id = ? AND shift_date = ?')->execute([$staffId, $date]);
            $statement = $this->db->prepare(
                'INSERT INTO rota_cell_notes
                    (staff_id, shift_date, content, text_color, font_size_px, is_bold, is_italic,
                     is_underline, text_align, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE content = VALUES(content), text_color = VALUES(text_color),
                    font_size_px = VALUES(font_size_px), is_bold = VALUES(is_bold),
                    is_italic = VALUES(is_italic), is_underline = VALUES(is_underline),
                    text_align = VALUES(text_align), updated_by_user_id = VALUES(updated_by_user_id)'
            );
            $statement->execute([
                $staffId, $date, $content, $textColor, $fontSize, $bold, $italic,
                $underline, $align, $actor['id'],
            ]);
            $this->audit('cell_note_saved', (int) $staffId, $date, $staff['display_name'] . ' text note saved', $actor);
            if ($manageTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $throwable) {
            if ($manageTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        $statement = $this->db->prepare(
            'SELECT id, staff_id, DATE_FORMAT(shift_date, "%Y-%m-%d") AS shift_date,
                    content, text_color, font_size_px, is_bold, is_italic, is_underline, text_align,
                    DATE_FORMAT(updated_at, "%Y-%m-%dT%H:%i:%sZ") AS updated_at
             FROM rota_cell_notes WHERE staff_id = ? AND shift_date = ?'
        );
        $statement->execute([$staffId, $date]);
        $cellNote = $statement->fetch();
        $cellNote['id'] = (int) $cellNote['id'];
        $cellNote['staff_id'] = (int) $cellNote['staff_id'];
        $cellNote['font_size_px'] = $cellNote['font_size_px'] === null ? null : (int) $cellNote['font_size_px'];
        foreach (['is_bold', 'is_italic', 'is_underline'] as $field) {
            $cellNote[$field] = (bool) $cellNote[$field];
        }
        $cellNote['kind'] = 'text';
        return $cellNote;
    }

    /** Clear a dated cell and reconcile the records it is linked to within the caller's transaction. */
    private function clearRotaCellContents(int $staffId, string $date, array $payload, array $actor): void
    {
        $this->hoursTracker?->cancelRotaHours($staffId, $date, $actor);
        $this->sickLeave?->syncEntry($staffId, $date, '', [], $actor);
        $this->leave?->syncRotaLeave($staffId, $date, null, false, $payload, $actor);
        $this->shiftSwaps->unlinkCell($staffId, $date, $actor);
        $this->daysOwedLinks?->unlinkMatching('re.staff_id = ? AND re.shift_date = ?', [$staffId, $date], $actor);
        $this->db->prepare('DELETE FROM rota_entries WHERE staff_id = ? AND shift_date = ?')->execute([$staffId, $date]);
        $this->db->prepare('DELETE FROM rota_cell_notes WHERE staff_id = ? AND shift_date = ?')->execute([$staffId, $date]);
    }

    private function saveEntryInternal(array $payload, array $actor, bool $manageTransaction = true): array
    {
        $staffId = filter_var($payload['staff_id'] ?? null, FILTER_VALIDATE_INT);
        $date = $this->normaliseDate((string) ($payload['date'] ?? ''));
        $typeCode = strtoupper(trim((string) ($payload['type_code'] ?? '')));
        if (!$staffId || $date === null) {
            throw new InvalidArgumentException('Choose a valid team member and date.');
        }

        $staffStatement = $this->db->prepare(
            'SELECT rsa.display_name, rsa.is_vacant, rs.is_temporary
             FROM rota_staff rs
             JOIN rota_staff_assignments rsa ON rsa.id = (
                 SELECT rsa_current.id FROM rota_staff_assignments rsa_current
                 WHERE rsa_current.staff_id = rs.id
                   AND rsa_current.starts_on <= ?
                   AND (rsa_current.ends_on IS NULL OR rsa_current.ends_on >= ?)
                 ORDER BY rsa_current.starts_on DESC, rsa_current.id DESC LIMIT 1
             )
             WHERE rs.id = ? AND rs.active = 1'
        );
        $staffStatement->execute([$date, $date, $staffId]);
        $staff = $staffStatement->fetch();
        if (!$staff) {
            throw new InvalidArgumentException('That team member is no longer on the rota.');
        }
        if ((bool) $staff['is_temporary'] && !$this->temporaryStaffEnabled) {
            throw new InvalidArgumentException('Temporary rota staff are disabled in Site Settings.');
        }

        if ($manageTransaction) {
            $this->db->beginTransaction();
        }
        try {
            if ((bool) $staff['is_temporary']) $this->lockTemporarySlot((int) $staffId, $date);
            if ($typeCode === '') {
                $this->clearRotaCellContents((int) $staffId, $date, $payload, $actor);
                $this->audit('entry_cleared', $staffId, $date, $staff['display_name'] . ' cell cleared', $actor);
                if ($manageTransaction) {
                    $this->db->commit();
                }
                return ['deleted' => true, 'staff_id' => $staffId, 'shift_date' => $date];
            }

            $flags = [];
            foreach (['confirmed', 'extra_duty', 'shift_swap', 'pattern_changed', 'pending_confirmation'] as $flag) {
                $flags[$flag] = filter_var($payload[$flag] ?? false, FILTER_VALIDATE_BOOL) ? 1 : 0;
            }
            if ($this->hoursTracker) {
                $this->hoursTracker->cancelRotaHours((int) $staffId, $date, $actor,
                    HoursTrackerRepository::rotaHoursKindsForEntry($payload), (bool) $flags['pending_confirmation']);
            }
            $typeStatement = $this->db->prepare(
                'SELECT id, code, name, rota_effect, color, text_color FROM rota_shift_types WHERE code = ? AND active = 1'
            );
            $typeStatement->execute([$typeCode]);
            $type = $typeStatement->fetch();
            if (!$type) {
                throw new InvalidArgumentException('Choose one of the available shift types.');
            }
            if ((bool) $staff['is_vacant'] && in_array($type['rota_effect'], ['day', 'night'], true)) {
                throw new InvalidArgumentException('Fill this vacant position before assigning a working day or night shift.');
            }
            $workingHours = $this->workingHoursChange($payload, $type['rota_effect']);
            [$workStart, $workEnd] = $workingHours ?? [null, null];
            $workShiftType = $payload['work_shift_type'] ?? null;
            if ($workShiftType !== null && ($type['rota_effect'] !== 'day'
                || !is_string($workShiftType) || !isset(EmployeeShiftRepository::TYPES[$workShiftType]))) {
                throw new InvalidArgumentException('Choose Office or Shift Work for a Day shift.');
            }

            $displayCode = strtoupper(trim((string) ($payload['display_code'] ?? '')));
            $defaultDisplayCode = $typeCode === 'XXN' ? 'XX' : $typeCode;
            $displayCode = $displayCode === '' ? $defaultDisplayCode : mb_substr($displayCode, 0, 12);
            $textSizeValue = $payload['text_size_px'] ?? null;
            $textSize = $this->validateTextSize($textSizeValue, 'shift', (int) $staffId, $date);
            $note = trim((string) ($payload['note'] ?? ''));
            $note = $note === '' ? null : mb_substr($note, 0, 1000);
            $wrapText = null;
            if (isset($payload['wrap_text'])) {
                $wrapText = filter_var($payload['wrap_text'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
                if ($wrapText === null) throw new InvalidArgumentException('Choose whether the displayed code should wrap.');
                $wrapText = $wrapText ? 1 : 0;
            }
            $linkableShift = $flags['shift_swap'] && in_array($type['rota_effect'], ['day', 'night'], true);
            $linkedId = self::shiftLinkId($payload['swap_link_id'] ?? null);
            $expectedLinkId = self::shiftLinkId($payload['previous_swap_link_id'] ?? null);
            if ($linkedId !== null && !$linkableShift) {
                throw new InvalidArgumentException('Mark this working shift as a shift swap before linking it.');
            }
            if (!$linkableShift) $this->shiftSwaps->unlinkCell($staffId, $date, $actor);

            $doTargetId = self::shiftLinkId($payload['do_link_id'] ?? null);
            $expectedDoId = self::shiftLinkId($payload['previous_do_link_id'] ?? null);
            $isDo = $typeCode === 'DO';
            if ($doTargetId !== null && !$isDo) {
                throw new InvalidArgumentException('Choose Days Owed (DO) before linking the shift it is for.');
            }
            if ($this->daysOwedLinks) {
                $this->daysOwedLinks->unlinkMatching('re.staff_id = ? AND re.shift_date = ?', [$staffId, $date], $actor,
                    keepDo: $isDo, keepWorking: RotaDaysOwedLinkRepository::isWorkingShift($typeCode, $type['rota_effect']));
            }

            $isLeave = $type['rota_effect'] === 'leave';
            if ($this->leave) {
                $assignment = $isLeave && ($payload['leave_counted'] ?? false) === true
                    ? $this->assignmentForSlot($staffId, $date, true) : false;
                $leaveUserId = $assignment && !$assignment['is_vacant'] ? $assignment['user_id'] : null;
                $this->leave->syncRotaLeave($staffId, $date, $leaveUserId, $isLeave, $payload, $actor);
            }
            $this->db->prepare('DELETE FROM rota_cell_notes WHERE staff_id = ? AND shift_date = ?')->execute([$staffId, $date]);
            $save = $this->db->prepare(
                'INSERT INTO rota_entries
                    (staff_id, shift_date, shift_type_id, display_code, text_size_px, wrap_text, work_start_time, work_end_time, work_shift_type,
                     note, confirmed, extra_duty, shift_swap, pattern_changed, pending_confirmation, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    work_start_time = CASE WHEN ? = 1 OR shift_type_id <> VALUES(shift_type_id)
                        THEN VALUES(work_start_time) ELSE work_start_time END,
                    work_end_time = CASE WHEN ? = 1 OR shift_type_id <> VALUES(shift_type_id)
                        THEN VALUES(work_end_time) ELSE work_end_time END,
                    work_shift_type = CASE WHEN ? = 1 OR shift_type_id <> VALUES(shift_type_id)
                        THEN VALUES(work_shift_type) ELSE work_shift_type END,
                    shift_type_id = VALUES(shift_type_id), display_code = VALUES(display_code),
                    text_size_px = VALUES(text_size_px), note = VALUES(note),
                    wrap_text = COALESCE(?, wrap_text),
                    confirmed = VALUES(confirmed), extra_duty = VALUES(extra_duty), shift_swap = VALUES(shift_swap),
                    pattern_changed = VALUES(pattern_changed), pending_confirmation = VALUES(pending_confirmation),
                    updated_by_user_id = VALUES(updated_by_user_id)'
            );
            $save->execute([
                $staffId, $date, (int) $type['id'], $displayCode, $textSize, $wrapText ?? 1, $workStart, $workEnd, $workShiftType, $note, $flags['confirmed'],
                $flags['extra_duty'], $flags['shift_swap'], $flags['pattern_changed'],
                $flags['pending_confirmation'], $actor['id'], (int) ($workingHours !== null), (int) ($workingHours !== null),
                (int) array_key_exists('work_shift_type', $payload), $wrapText,
            ]);
            $entry = $this->savedEntry($staffId, $date);
            if ($this->leave && $isLeave && !empty($actor['can_edit_rota']) && ($actor['position'] ?? '') !== 'Observer') {
                $entry['leave_count_state'] = $this->leave->rotaLeaveStates($date, $date, $staffId)[$staffId . ':' . $date] ?? null;
            }
            if ($linkableShift) {
                if (array_key_exists('swap_link_id', $payload)) {
                    $this->shiftSwaps->save($entry['id'], $linkedId, $expectedLinkId, $actor);
                }
                $links = $this->shiftSwaps->links([$entry['id']]);
                if (isset($links[$entry['id']])) $entry['swap_link'] = $links[$entry['id']];
            }
            if ($this->daysOwedLinks) {
                if ($isDo && array_key_exists('do_link_id', $payload)) {
                    $this->daysOwedLinks->save($entry['id'], $doTargetId, $expectedDoId, $actor);
                }
                $entry += $this->daysOwedLinks->details([$entry])[$entry['id']] ?? [];
            }
            $sickCounted = $this->sickLeave?->syncEntry((int) $staffId, $date, $typeCode, $payload, $actor) ?? false;
            $this->audit(
                'entry_saved',
                $staffId,
                $date,
                sprintf('%s set to %s', $staff['display_name'], $displayCode),
                $actor
            );
            if ($manageTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $throwable) {
            if ($manageTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $entry + ['sick_leave_counted' => $sickCounted];
    }

    private static function shiftLinkId(mixed $value): ?int
    {
        if ($value === null) return null;
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || is_bool($value) || is_float($value)) throw new InvalidArgumentException('Choose a valid shift to link.');
        return $id;
    }

    private function savedEntry(int $staffId, string $date): array
    {
        $entryStatement = $this->db->prepare(
            'SELECT re.id, re.staff_id, DATE_FORMAT(re.shift_date, "%Y-%m-%d") AS shift_date,
                    st.code AS type_code, st.name AS type_name, st.rota_effect, st.color, st.text_color,
                    re.display_code, re.text_size_px, re.wrap_text, re.work_start_time, re.work_end_time, re.work_shift_type,
                    COALESCE(re.note, "") AS note, re.confirmed, re.extra_duty,
                    re.shift_swap, re.pattern_changed, re.pending_confirmation,
                    DATE_FORMAT(re.updated_at, "%Y-%m-%dT%H:%i:%sZ") AS updated_at
             FROM rota_entries re JOIN rota_shift_types st ON st.id = re.shift_type_id
             WHERE re.staff_id = ? AND re.shift_date = ?'
        );
        $entryStatement->execute([$staffId, $date]);
        return $this->normaliseEntry($entryStatement->fetch());
    }

    private function normaliseEntry(array $entry): array
    {
        $entry['id'] = (int) $entry['id'];
        $entry['staff_id'] = (int) $entry['staff_id'];
        $entry['text_size_px'] = $entry['text_size_px'] === null ? null : (int) $entry['text_size_px'];
        foreach (['wrap_text', 'confirmed', 'extra_duty', 'shift_swap', 'pattern_changed', 'pending_confirmation'] as $flag) {
            $entry[$flag] = (bool) $entry[$flag];
        }
        $isWorking = in_array($entry['rota_effect'], ['day', 'night'], true);
        foreach (['work_start_time', 'work_end_time'] as $field) {
            $entry[$field] = $isWorking && $entry[$field] !== null ? substr((string) $entry[$field], 0, 5) : null;
        }
        if ($entry['rota_effect'] !== 'day') {
            $entry['work_shift_type'] = null;
        }
        return $entry;
    }

    private function workingHoursChange(array $payload, string $effect): ?array
    {
        $hasStart = array_key_exists('work_start_time', $payload);
        $hasEnd = array_key_exists('work_end_time', $payload);
        if (!$hasStart && !$hasEnd) {
            return null;
        }
        $start = $payload['work_start_time'] ?? null;
        $end = $payload['work_end_time'] ?? null;
        if ($hasStart && $hasEnd && $start === null && $end === null) {
            return [null, null];
        }
        if (!in_array($effect, ['day', 'night'], true)) {
            throw new InvalidArgumentException('Only Day and Night shifts can have working hours.');
        }
        return PortalSettingsRepository::validateRotaWorkingHours($start, $end);
    }

    public function saveShiftType(?int $shiftTypeId, array $payload, array $actor): array
    {
        $code = strtoupper(trim((string) ($payload['code'] ?? '')));
        $name = trim((string) ($payload['name'] ?? ''));
        $effect = strtolower(trim((string) ($payload['rota_effect'] ?? 'none')));
        $color = $this->normaliseColour((string) ($payload['color'] ?? ''), 'background');
        $textColor = $this->normaliseColour((string) ($payload['text_color'] ?? ''), 'text');
        $sortOrder = filter_var($payload['sort_order'] ?? null, FILTER_VALIDATE_INT);

        if (!preg_match('/^[A-Z0-9]{1,12}$/', $code)) {
            throw new InvalidArgumentException('Enter a code using 1–12 letters or numbers.');
        }
        if ($code === 'CLEAR') {
            throw new InvalidArgumentException('CLEAR is a protected system action and cannot be used as a shift code.');
        }
        if ($name === '') {
            throw new InvalidArgumentException('Enter a name for this shift type.');
        }
        $name = mb_substr($name, 0, 80);
        if (!in_array($effect, self::ROTA_EFFECTS, true)) {
            throw new InvalidArgumentException('Choose a valid rota effect.');
        }
        if ($sortOrder === false || $sortOrder < 0 || $sortOrder > 32000) {
            throw new InvalidArgumentException('Choose an order between 0 and 32000.');
        }
        $category = match ($effect) {
            'day', 'night' => 'working',
            'leave' => 'leave',
            'vacancy' => 'vacancy',
            default => 'other',
        };

        $this->db->beginTransaction();
        try {
            $existing = null;
            if ($shiftTypeId !== null) {
                $existing = $this->findShiftType($shiftTypeId, true);
                if (!$existing || !(bool) $existing['active']) {
                    throw new InvalidArgumentException('That shift type is no longer available.');
                }
            }

            $duplicate = $this->db->prepare(
                'SELECT id, active FROM rota_shift_types WHERE code = ? AND (? IS NULL OR id <> ?) FOR UPDATE'
            );
            $duplicate->execute([$code, $shiftTypeId, $shiftTypeId]);
            $codeMatch = $duplicate->fetch();

            if ($shiftTypeId === null && $codeMatch && !(bool) $codeMatch['active']) {
                $shiftTypeId = (int) $codeMatch['id'];
                $existing = $this->findShiftType($shiftTypeId, true);
            } elseif ($codeMatch) {
                throw new InvalidArgumentException('That shift code is already in use.');
            }

            if ($existing && $existing['rota_effect'] === 'leave' && $effect !== 'leave') {
                $this->assertAnotherLeaveType((int) $existing['id']);
            }

            if ($existing) {
                $oldCode = (string) $existing['code'];
                if (in_array($existing['rota_effect'], ['day', 'night'], true) && !in_array($effect, ['day', 'night'], true)) {
                    $this->unlinkSwapsMatching('re.shift_type_id = ?', [$shiftTypeId], $actor);
                }
                if ($this->daysOwedLinks && (($oldCode === 'DO' && $code !== 'DO')
                    || (RotaDaysOwedLinkRepository::isWorkingShift($oldCode, $existing['rota_effect'])
                        && !RotaDaysOwedLinkRepository::isWorkingShift($code, $effect)))) {
                    $this->daysOwedLinks->unlinkMatching('re.shift_type_id = ?', [$shiftTypeId], $actor);
                }
                $update = $this->db->prepare(
                    'UPDATE rota_shift_types
                     SET code = ?, name = ?, category = ?, rota_effect = ?, color = ?, text_color = ?,
                         sort_order = ?, active = 1
                     WHERE id = ?'
                );
                $update->execute([$code, $name, $category, $effect, $color, $textColor, $sortOrder, $shiftTypeId]);

                if ($oldCode !== $code) {
                    $oldDisplayCode = $oldCode === 'XXN' ? 'XX' : $oldCode;
                    $newDisplayCode = $code === 'XXN' ? 'XX' : $code;
                    $updateEntries = $this->db->prepare(
                        'UPDATE rota_entries
                         SET display_code = CASE
                             WHEN display_code = ? THEN ?
                             ELSE CONCAT(?, SUBSTRING(display_code, CHAR_LENGTH(?) + 1))
                         END
                         WHERE shift_type_id = ?
                           AND (display_code = ? OR display_code LIKE CONCAT(?, "/%"))'
                    );
                    $updateEntries->execute([
                        $oldDisplayCode, $newDisplayCode, $newDisplayCode, $oldDisplayCode,
                        $shiftTypeId, $oldDisplayCode, $oldDisplayCode,
                    ]);
                }
                $action = (bool) $existing['active'] ? 'shift_type_updated' : 'shift_type_created';
                $summary = sprintf('%s (%s) %s', $name, $code, $action === 'shift_type_updated' ? 'updated' : 'restored');
            } else {
                $insert = $this->db->prepare(
                    'INSERT INTO rota_shift_types
                        (code, name, category, rota_effect, color, text_color, sort_order, active)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
                );
                $insert->execute([$code, $name, $category, $effect, $color, $textColor, $sortOrder]);
                $shiftTypeId = (int) $this->db->lastInsertId();
                $action = 'shift_type_created';
                $summary = sprintf('%s (%s) added', $name, $code);
            }

            $this->audit($action, null, null, $summary, $actor);
            $saved = $this->findShiftType((int) $shiftTypeId);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->normaliseShiftType($saved);
    }

    public function archiveShiftType(int $shiftTypeId, array $actor): void
    {
        $this->db->beginTransaction();
        try {
            $type = $this->findShiftType($shiftTypeId, true);
            if (!$type || !(bool) $type['active']) {
                throw new InvalidArgumentException('That shift type is no longer available.');
            }
            if ($type['rota_effect'] === 'leave') {
                $this->assertAnotherLeaveType($shiftTypeId);
            }
            $statement = $this->db->prepare('UPDATE rota_shift_types SET active = 0 WHERE id = ?');
            $statement->execute([$shiftTypeId]);
            $this->audit(
                'shift_type_archived',
                null,
                null,
                sprintf('%s (%s) removed from the Rota Key', $type['name'], $type['code']),
                $actor
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    private function normaliseDayNote(array $note): array
    {
        $note['note_font_size_px'] = $note['note_font_size_px'] === null ? null : (int) $note['note_font_size_px'];
        foreach (['note_bold', 'note_italic', 'note_underline'] as $field) $note[$field] = (bool) $note[$field];
        return $note;
    }

    private function assertDayNoteManager(array $actor): void
    {
        if (empty($actor['can_edit_rota']) || !ObserverAccess::canWriteModule($actor, 'rota')) {
            throw new InvalidArgumentException('You do not have permission to edit rota day details.');
        }
    }

    private function dayNoteRow(int $rowId, ?string $date = null, bool $lock = false): array
    {
        $statement = $this->db->prepare(
            'SELECT id, month_start, display_name, display_order FROM rota_day_note_rows WHERE id = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute([$rowId]);
        $row = $statement->fetch();
        if (!$row) throw new InvalidArgumentException('This additional day-details row is no longer available.');
        if ($date !== null && substr($date, 0, 7) !== substr((string) $row['month_start'], 0, 7)) {
            throw new InvalidArgumentException('Keep additional day details within the row’s month.');
        }
        $row['id'] = (int) $row['id'];
        $row['display_order'] = (int) $row['display_order'];
        return $row;
    }

    public function addDayNoteRow(array $payload, array $actor): array
    {
        $this->assertDayNoteManager($actor);
        $month = $this->normaliseMonth((string) ($payload['month'] ?? ''))->format('Y-m-d');
        $this->ensureMonth($month);
        $this->db->beginTransaction();
        try {
            // Serialize additions so simultaneous clicks cannot create the same row number.
            $lock = $this->db->prepare('SELECT month_start FROM rota_months WHERE month_start = ? FOR UPDATE');
            $lock->execute([$month]);
            $next = $this->db->prepare('SELECT COALESCE(MAX(display_order), 0) + 1 FROM rota_day_note_rows WHERE month_start = ?');
            $next->execute([$month]);
            $order = (int) $next->fetchColumn();
            $label = 'Additional notes ' . $order;
            $this->db->prepare(
                'INSERT INTO rota_day_note_rows (month_start, display_name, display_order, created_by_user_id) VALUES (?, ?, ?, ?)'
            )->execute([$month, $label, $order, $actor['id']]);
            $rowId = (int) $this->db->lastInsertId();
            $this->audit('day_note_row_added', null, $month, $label . ' added', $actor);
            $this->db->commit();
            return ['id' => $rowId, 'month_start' => $month, 'display_name' => $label, 'display_order' => $order, 'notes' => []];
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $throwable;
        }
    }

    public function renameDayNoteRow(int $rowId, array $payload, array $actor): array
    {
        $this->assertDayNoteManager($actor);
        $month = $this->normaliseMonth((string) ($payload['month'] ?? ''))->format('Y-m-d');
        if ($rowId <= 0) throw new InvalidArgumentException('Choose a valid additional notes row.');
        $name = is_string($payload['display_name'] ?? null)
            ? trim(preg_replace('/\s+/u', ' ', $payload['display_name']) ?? '') : '';
        if ($name === '' || mb_strlen($name) > 80 || preg_match('/[\x00-\x1f\x7f]/u', $name)) {
            throw new InvalidArgumentException('Enter a notes row name between 1 and 80 characters.');
        }
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare('SELECT month_start FROM rota_months WHERE month_start = ? FOR UPDATE');
            $lock->execute([$month]);
            $row = $this->dayNoteRow($rowId, $month, true);
            if (array_key_exists('previous_name', $payload) && $payload['previous_name'] !== $row['display_name']) {
                throw new InvalidArgumentException('This row was renamed by another editor. Cancel editing to see the latest name.');
            }
            if ($name !== $row['display_name']) {
                $this->db->prepare('UPDATE rota_day_note_rows SET display_name = ? WHERE id = ?')->execute([$name, $rowId]);
                $this->audit('day_note_row_renamed', null, $month, $row['display_name'] . ' renamed to ' . $name, $actor);
            }
            $this->db->commit();
            return ['row_id' => $rowId, 'display_name' => $name, 'month' => substr($month, 0, 7)];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    public function noteRowHeights(string $month, int $userId): array
    {
        $prefix = self::NOTE_ROW_HEIGHT_KEY . $this->normaliseMonth($month)->format('Y-m') . ':';
        $statement = $this->db->prepare(
            'SELECT preference_key, preference_value FROM hub_user_preferences WHERE user_id = ? AND preference_key LIKE ?'
        );
        $statement->execute([$userId, $prefix . '%']);
        $heights = array_fill_keys(self::NOTE_ROW_LAYOUTS, []);
        foreach ($statement->fetchAll(PDO::FETCH_KEY_PAIR) as $key => $value) {
            [$layout, $rowId] = explode(':', substr($key, strlen($prefix)), 2) + [null, null];
            if (!isset($heights[$layout]) || $rowId === null || !ctype_digit($rowId)) continue;
            $height = filter_var($value, FILTER_VALIDATE_INT, ['options' => [
                'min_range' => self::NOTE_ROW_HEIGHT_MIN, 'max_range' => self::NOTE_ROW_HEIGHT_MAX,
            ]]);
            if ($value === 'auto' || $height !== false) $heights[$layout][(int) $rowId] = $value === 'auto' ? null : $height;
        }
        return $heights;
    }

    private static function noteRowHeightKey(string $month, string $layout, int $rowId): string
    {
        return self::NOTE_ROW_HEIGHT_KEY . $month . ':' . $layout . ':' . $rowId;
    }

    private function dayNoteRowHeightChange(array $payload): array
    {
        $month = $payload['month'] ?? null;
        if (!is_string($month) || !preg_match('/^\d{4}-\d{2}$/D', $month)) throw new InvalidArgumentException('Choose a valid month.');
        $month = $this->normaliseMonth($month)->format('Y-m');
        $rowId = filter_var($payload['row_id'] ?? null, FILTER_VALIDATE_INT);
        if ($rowId === false || $rowId < 0) throw new InvalidArgumentException('Choose a valid day-details row.');
        if (!array_key_exists('height_px', $payload)) throw new InvalidArgumentException('Choose a row height or reset it to automatic.');
        $height = $payload['height_px'] === null ? null : filter_var($payload['height_px'], FILTER_VALIDATE_INT);
        if ($height === false || $height !== null && ($height < self::NOTE_ROW_HEIGHT_MIN || $height > self::NOTE_ROW_HEIGHT_MAX)) {
            throw new InvalidArgumentException('Notes row heights must be between ' . self::NOTE_ROW_HEIGHT_MIN . ' and ' . self::NOTE_ROW_HEIGHT_MAX . ' pixels.');
        }
        return [$month, $rowId, $height];
    }

    private function lockDayNoteHeightRow(string $monthStart, int $rowId): string
    {
        if ($rowId > 0) {
            $row = $this->dayNoteRow($rowId, lock: true);
            if ($row['month_start'] !== $monthStart && !$this->dayNoteSchedules->rowAppearsInMonth($rowId, $this->repeatSchedule->date($monthStart))) {
                throw new InvalidArgumentException('Keep additional day details within the row’s month.');
            }
            return $row['display_name'];
        }
        $lock = $this->db->prepare('SELECT month_start FROM rota_months WHERE month_start = ? FOR UPDATE');
        $lock->execute([$monthStart]);
        $lock->closeCursor();
        return 'Day Details';
    }

    private function clearPersonalNoteRowHeights(string $month, int $rowId): void
    {
        $keys = array_map(static fn (string $layout): string => self::noteRowHeightKey($month, $layout, $rowId), self::NOTE_ROW_LAYOUTS);
        $this->db->prepare('DELETE FROM hub_user_preferences WHERE preference_key IN (?, ?)')->execute($keys);
    }

    public function resizeDayNoteRow(array $payload, array $actor): array
    {
        $userId = (int) ($actor['id'] ?? 0);
        if ($userId < 1 || in_array('rota', $actor['disabled_modules'] ?? [], true) || !ObserverAccess::allows($actor, '/rota', 'GET')) {
            throw new InvalidArgumentException('You do not have permission to view the rota.');
        }
        [$month, $rowId, $height] = $this->dayNoteRowHeightChange($payload);
        $layout = $payload['layout'] ?? null;
        if (!in_array($layout, self::NOTE_ROW_LAYOUTS, true)) throw new InvalidArgumentException('Refresh the Rota to save a mobile or desktop row height.');
        $this->db->beginTransaction();
        try {
            $this->lockDayNoteHeightRow($month . '-01', $rowId);
            $this->db->prepare(
                'INSERT INTO hub_user_preferences (user_id, preference_key, preference_value) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE preference_value = VALUES(preference_value)'
            )->execute([$userId, self::noteRowHeightKey($month, $layout, $rowId), $height === null ? 'auto' : (string) $height]);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return ['row_id' => $rowId, 'height_px' => $height, 'month' => $month, 'layout' => $layout];
    }

    public function resizeSharedDayNoteRow(array $payload, array $actor): array
    {
        $this->assertDayNoteManager($actor);
        [$month, $rowId, $height] = $this->dayNoteRowHeightChange($payload);
        $monthStart = $month . '-01';
        $this->db->beginTransaction();
        try {
            if ($rowId === 0) $this->ensureMonth($monthStart);
            // Serialise the replacement with personal saves on the same row.
            $label = $this->lockDayNoteHeightRow($monthStart, $rowId);
            if ($rowId === 0) {
                $this->db->prepare('UPDATE rota_months SET day_note_height_px = ? WHERE month_start = ?')->execute([$height, $monthStart]);
            } else {
                $this->db->prepare('UPDATE rota_day_note_rows SET height_px = ? WHERE id = ?')->execute([$height, $rowId]);
            }
            $this->clearPersonalNoteRowHeights($month, $rowId);
            $change = $height === null ? 'reset to automatic' : 'set to ' . $height . 'px';
            $this->audit('day_note_row_resized', null, $monthStart, $label . ' height ' . $change . ' for everyone', $actor);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return ['row_id' => $rowId, 'height_px' => $height, 'month' => $month];
    }

    public function removeDayNoteRow(int $rowId, array $actor): void
    {
        $this->assertDayNoteManager($actor);
        $this->db->beginTransaction();
        try {
            $row = $this->dayNoteRow($rowId, lock: true);
            $this->clearPersonalNoteRowHeights(substr((string) $row['month_start'], 0, 7), $rowId);
            $this->dayNoteSchedules->removeRow($rowId);
            $this->db->prepare('DELETE FROM rota_supplementary_day_notes WHERE row_id = ?')->execute([$rowId]);
            $this->db->prepare('DELETE FROM rota_day_note_rows WHERE id = ?')->execute([$rowId]);
            $this->audit('day_note_row_removed', null, (string) $row['month_start'], $row['display_name'] . ' removed', $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $throwable;
        }
    }

    public function saveDaySettings(array $payload, array $actor): array
    {
        $this->assertDayNoteManager($actor);
        $date = $this->normaliseDate((string) ($payload['date'] ?? ''));
        if ($date === null) {
            throw new InvalidArgumentException('Choose a valid date.');
        }
        $rowIdValue = $payload['row_id'] ?? null;
        $rowId = null;
        if ($rowIdValue !== null && $rowIdValue !== '') {
            $rowId = filter_var($rowIdValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($rowId === false) throw new InvalidArgumentException('Choose a valid additional day-details row.');
            $this->dayNoteRow($rowId, $date);
        }
        if (array_key_exists('occurrence_date', $payload)) {
            return $this->saveDayNoteOccurrence($date, $rowId, $payload, $actor);
        }
        $notesTable = $rowId === null ? 'rota_day_notes' : 'rota_supplementary_day_notes';
        $rowWhere = $rowId === null ? '' : ' AND row_id = ?';
        $rowParams = $rowId === null ? [] : [$rowId];
        $fields = $this->dayNoteContent($payload, $date, $rowId);
        $note = $fields['note'];
        $noteEndDate = $fields['note_ends_on'];
        $backgroundColor = $fields['background_color'];
        $requestedSchedule = null;
        if (array_key_exists('repeat_schedule', $payload)) {
            if (!is_array($payload['repeat_schedule'])) throw new InvalidArgumentException('Choose a valid repeat schedule.');
            // A one-off accepts the same date range as before.
            if (($payload['repeat_schedule']['repeat_rule'] ?? 'none') === 'none') {
                $requestedSchedule = ['repeat_rule' => 'none'];
            } else {
                $requestedSchedule = $this->repeatSchedule->validate($payload['repeat_schedule'], $this->repeatSchedule->date($date),
                    $this->repeatSchedule->date($noteEndDate ?? $date));
                if ($requestedSchedule['repeat_rule'] !== 'none' && $note === '' && $backgroundColor === null) {
                    throw new InvalidArgumentException('Enter a note or choose a colour to repeat.');
                }
            }
        }
        $holidayProvided = $rowId === null && array_key_exists('bank_holiday', $payload);
        $isBankHoliday = $rowId === null && filter_var($payload['bank_holiday'] ?? false, FILTER_VALIDATE_BOOL);
        $holidayTitle = trim((string) ($payload['bank_holiday_title'] ?? ''));
        $holidayTitle = $holidayTitle === '' ? 'Bank holiday' : mb_substr($holidayTitle, 0, 160);
        $holidaySource = 'manual';
        if ($rowId === null && !$holidayProvided) {
            $existingHoliday = $this->db->prepare(
                'SELECT title, source FROM rota_bank_holidays WHERE holiday_date = ?'
            );
            $existingHoliday->execute([$date]);
            $holiday = $existingHoliday->fetch();
            $isBankHoliday = (bool) $holiday;
            if ($holiday) {
                $holidayTitle = $holiday['title'];
                $holidaySource = $holiday['source'];
            }
        }

        $this->db->beginTransaction();
        try {
            if ($rowId !== null) $this->dayNoteRow($rowId, $date, lock: true);
            $previousSchedule = $this->dayNoteSchedules->locked($rowId ?? 0, $date);
            if (array_key_exists('editing_repeat', $payload) && (bool) $payload['editing_repeat'] !== ($previousSchedule !== null)) {
                throw new InvalidArgumentException('The repeat schedule changed while this popup was open. Reopen the day details to see the latest entry.');
            }
            $schedule = $requestedSchedule ?? $previousSchedule;
            $repeating = ($schedule['repeat_rule'] ?? 'none') !== 'none' && ($note !== '' || $backgroundColor !== null);
            $absorbedDayNotes = [];
            if ($note !== '' && !$repeating) {
                $overlapStatement = $this->db->prepare(
                    "SELECT DATE_FORMAT(shift_date, '%Y-%m-%d') AS shift_date, note,
                            DATE_FORMAT(COALESCE(note_ends_on, shift_date), '%Y-%m-%d') AS note_ends_on,
                            background_color
                     FROM $notesTable
                     WHERE shift_date <> ? AND TRIM(note) <> ''
                       AND shift_date <= ? AND COALESCE(note_ends_on, shift_date) >= ?
                       $rowWhere
                       AND NOT EXISTS (SELECT 1 FROM rota_day_note_repeats rs WHERE rs.row_id = ? AND rs.shift_date = $notesTable.shift_date)
                     ORDER BY shift_date
                     FOR UPDATE"
                );
                $overlapStatement->execute([$date, $noteEndDate, $date, ...$rowParams, $rowId ?? 0]);
                foreach ($overlapStatement->fetchAll() as $overlap) {
                    $containedMatchingNote = $overlap['shift_date'] > $date
                        && $overlap['note_ends_on'] <= $noteEndDate
                        && trim((string) $overlap['note']) === $note;
                    if (!$containedMatchingNote) {
                        $overlapLabel = (new DateTimeImmutable($overlap['shift_date'], $this->timezone))->format('j F');
                        throw new InvalidArgumentException(
                            sprintf('A different Day Details entry already covers %s. Shorten this block or clear that entry first.', $overlapLabel)
                        );
                    }

                    if ($overlap['background_color'] === null) {
                        $this->db->prepare("DELETE FROM $notesTable WHERE shift_date = ?$rowWhere")->execute([$overlap['shift_date'], ...$rowParams]);
                        $absorbedDayNotes[] = [
                            'shift_date' => $overlap['shift_date'],
                            'note' => '',
                            'note_ends_on' => null,
                            'background_color' => null,
                            'deleted' => true,
                        ];
                    } else {
                        $this->db->prepare(
                            "UPDATE $notesTable
                             SET note = '', note_ends_on = NULL, note_text_color = NULL,
                                 note_font_size_px = NULL, note_bold = 0, note_italic = 0,
                                 note_underline = 0, note_align = 'center', updated_by_user_id = ?
                             WHERE shift_date = ?$rowWhere"
                        )->execute([$actor['id'], $overlap['shift_date'], ...$rowParams]);
                        $absorbedDayNotes[] = [
                            'shift_date' => $overlap['shift_date'],
                            'note' => '',
                            'note_ends_on' => null,
                            'background_color' => $overlap['background_color'],
                            'note_text_color' => null,
                            'note_font_size_px' => null,
                            'note_bold' => false,
                            'note_italic' => false,
                            'note_underline' => false,
                            'note_align' => 'center',
                        ];
                    }
                }
            }

            if ($note === '' && $backgroundColor === null) {
                $this->db->prepare("DELETE FROM $notesTable WHERE shift_date = ?$rowWhere")->execute([$date, ...$rowParams]);
            } else {
                $rowColumn = $rowId === null ? '' : ', row_id';
                $rowPlaceholder = $rowId === null ? '' : ', ?';
                $statement = $this->db->prepare(
                    "INSERT INTO $notesTable
                        (shift_date, note, note_ends_on, background_color, note_text_color, note_font_size_px,
                         note_bold, note_italic, note_underline, note_align, updated_by_user_id$rowColumn)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?$rowPlaceholder)
                     ON DUPLICATE KEY UPDATE note = VALUES(note), note_ends_on = VALUES(note_ends_on),
                         background_color = VALUES(background_color),
                         note_text_color = VALUES(note_text_color), note_font_size_px = VALUES(note_font_size_px),
                         note_bold = VALUES(note_bold), note_italic = VALUES(note_italic),
                         note_underline = VALUES(note_underline), note_align = VALUES(note_align),
                         updated_by_user_id = VALUES(updated_by_user_id)"
                );
                $values = array_map(static fn (mixed $value): mixed => is_bool($value) ? (int) $value : $value, $fields);
                $statement->execute([$date, ...array_values($values), $actor['id'], ...$rowParams]);
            }
            if ($repeating || $previousSchedule !== null) {
                $this->dayNoteSchedules->save($rowId ?? 0, $date, $repeating ? $schedule : null);
            }

            $holidayChanged = false;
            if ($holidayProvided) {
                $previous = $this->db->prepare('SELECT 1 FROM rota_bank_holidays WHERE holiday_date = ? FOR UPDATE');
                $previous->execute([$date]);
                $wasBankHoliday = (bool) $previous->fetchColumn();
                if ($isBankHoliday) {
                    $statement = $this->db->prepare(
                        'INSERT INTO rota_bank_holidays (holiday_date, title, source, updated_by_user_id)
                         VALUES (?, ?, "manual", ?)
                         ON DUPLICATE KEY UPDATE title = VALUES(title), source = "manual",
                             updated_by_user_id = VALUES(updated_by_user_id)'
                    );
                    $statement->execute([$date, $holidayTitle, $actor['id']]);
                } else {
                    $this->db->prepare('DELETE FROM rota_bank_holidays WHERE holiday_date = ?')->execute([$date]);
                }
                $holidayChanged = $wasBankHoliday !== $isBankHoliday;
                if ($holidayChanged) {
                    $this->eventCalendar?->rotaBankHolidaysChanged($actor);
                }
            }

            $summaryParts = $isBankHoliday ? [$holidayTitle] : [];
            if ($backgroundColor !== null) {
                $summaryParts[] = 'custom colour ' . $backgroundColor;
            }
            if ($note !== '' && $noteEndDate !== $date) {
                $summaryParts[] = sprintf('note block through %s', $noteEndDate);
            }
            if ($repeating) $summaryParts[] = $schedule['repeat_rule'] . ' repeat through ' . $schedule['repeat_until'];
            elseif ($previousSchedule !== null) $summaryParts[] = 'repeat schedule removed';
            $summary = ($rowId === null ? 'Day settings' : 'Additional day details, row ' . $rowId) . ' updated'
                . ($summaryParts === [] ? '' : ': ' . implode(', ', $summaryParts));
            $repeatChanged = $repeating || $previousSchedule !== null;
            $this->audit($repeatChanged || $holidayChanged ? 'day_note_schedule_saved' : 'day_settings_saved', null, $date, $summary, $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return [
            'row_id' => $rowId,
            'repeat_changed' => $repeatChanged,
            'day_note' => $note === '' && $backgroundColor === null
                ? ['shift_date' => $date, 'note' => '', 'note_ends_on' => null, 'background_color' => null, 'deleted' => true]
                : ['shift_date' => $date] + $fields,
            'absorbed_day_notes' => $absorbedDayNotes,
            'bank_holiday' => $rowId !== null ? null : ($isBankHoliday
                ? ['holiday_date' => $date, 'title' => $holidayTitle, 'source' => $holidaySource]
                : ['holiday_date' => $date, 'deleted' => true]),
        ];
    }

    private function dayNoteContent(array $payload, string $date, ?int $rowId, bool $occurrence = false, ?int $priorSize = null): array
    {
        $note = mb_substr(trim((string) ($payload['note'] ?? '')), 0, 1000);
        $end = null;
        if ($note !== '') {
            $end = $this->normaliseDate((string) ($payload['note_ends_on'] ?? $date));
            if ($end === null) throw new InvalidArgumentException('Choose a valid end date for the Day Details block.');
            if ($end < $date) throw new InvalidArgumentException('The Day Details block cannot end before it starts.');
            if ($occurrence) {
                if ($this->repeatSchedule->date($date)->diff($this->repeatSchedule->date($end))->days > 31) {
                    throw new InvalidArgumentException('A repeating entry can last up to 31 days.');
                }
            } elseif (substr($end, 0, 7) !== substr($date, 0, 7)) {
                throw new InvalidArgumentException('Keep a Day Details block within one calendar month.');
            }
        }
        $background = trim((string) ($payload['background_color'] ?? ''));
        $textColour = trim((string) ($payload['note_text_color'] ?? ''));
        $size = $payload['note_font_size_px'] ?? null;
        $align = strtolower(trim((string) ($payload['note_align'] ?? 'center')));
        if (!in_array($align, ['left', 'center', 'right'], true)) throw new InvalidArgumentException('Choose a valid daily-note alignment.');

        return [
            'note' => $note,
            'note_ends_on' => $end,
            'background_color' => $background === '' ? null : $this->normaliseColour($background, 'day'),
            'note_text_color' => $note === '' || $textColour === '' ? null : $this->normaliseColour($textColour, 'note text'),
            'note_font_size_px' => $note === '' ? null : ($occurrence ? RotaTextSizes::validate($size, 'day', $this->textSizeLimits, $priorSize)
                : $this->validateTextSize($size, 'day', null, $date, $rowId)),
            'note_bold' => $note !== '' && filter_var($payload['note_bold'] ?? false, FILTER_VALIDATE_BOOL),
            'note_italic' => $note !== '' && filter_var($payload['note_italic'] ?? false, FILTER_VALIDATE_BOOL),
            'note_underline' => $note !== '' && filter_var($payload['note_underline'] ?? false, FILTER_VALIDATE_BOOL),
            'note_align' => $note === '' ? 'center' : $align,
        ];
    }

    private function saveDayNoteOccurrence(string $anchor, ?int $rowId, array $payload, array $actor): array
    {
        $this->db->beginTransaction();
        try {
            if ($rowId !== null) $this->dayNoteRow($rowId, $anchor, lock: true);
            $schedule = $this->dayNoteSchedules->locked($rowId ?? 0, $anchor);
            $occurrence = $schedule === null ? null : $this->dayNoteSchedules->selectedOccurrence($rowId ?? 0, $anchor, $schedule, $payload['occurrence_date']);
            if ($occurrence === null || (isset($payload['occurrence_start']) && $occurrence[0]->format('Y-m-d') !== $payload['occurrence_start'])) {
                throw new InvalidArgumentException('This occurrence has changed. Reopen the entry and choose it again.');
            }
            [$start, , $dates, $priorSize] = $occurrence;
            $date = $start->format('Y-m-d');
            $remove = ($payload['remove_occurrence'] ?? false) === true;
            $fields = $remove ? null : $this->dayNoteContent($payload, $date, $rowId, true, $priorSize);
            if ($fields !== null && $fields['note'] === '' && $fields['background_color'] === null) {
                throw new InvalidArgumentException('Enter a note or choose a colour, or use Delete occurrence.');
            }
            $end = $fields['note_ends_on'] ?? $date;
            $this->dayNoteSchedules->replaceOccurrence($rowId ?? 0, $anchor, $dates, $date, $end, $fields);
            $this->audit('day_note_schedule_saved', null, $date, ($rowId ? 'Additional note' : 'Day Details')
                . ($remove ? ' occurrence deleted' : ' occurrence updated'), $actor);
            $this->db->commit();
            return ['row_id' => $rowId, 'repeat_changed' => true,
                'day_note' => ['shift_date' => $date, 'note_ends_on' => $end, 'deleted' => $remove] + ($fields ?? [])];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    public function saveMonth(array $payload, array $actor): array
    {
        $start = $this->normaliseMonth((string) ($payload['month'] ?? ''));
        $status = ($payload['status'] ?? '') === 'published' ? 'published' : 'draft';
        $announcement = trim((string) ($payload['announcement'] ?? ''));
        $announcement = $announcement === '' ? null : mb_substr($announcement, 0, 1000);
        $statement = $this->db->prepare(
            'INSERT INTO rota_months (month_start, status, announcement, published_at, published_by_user_id)
             VALUES (?, ?, ?, IF(? = "published", UTC_TIMESTAMP(), NULL), IF(? = "published", ?, NULL))
             ON DUPLICATE KEY UPDATE status = VALUES(status), announcement = VALUES(announcement),
                 published_at = IF(VALUES(status) = "published", COALESCE(published_at, UTC_TIMESTAMP()), NULL),
                 published_by_user_id = IF(VALUES(status) = "published", VALUES(published_by_user_id), NULL)'
        );
        $statement->execute([
            $start->format('Y-m-d'), $status, $announcement, $status, $status, $actor['id'],
        ]);
        $this->audit('month_' . $status, null, $start->format('Y-m-d'), ucfirst($status) . ' rota', $actor);
        return ['month' => $start->format('Y-m'), 'status' => $status, 'announcement' => $announcement ?? ''];
    }

    /** Previous temporary identities are independent of the month being viewed. */
    public function temporaryStaff(array $actor): array
    {
        $this->assertTemporaryStaffManager($actor);
        $staff = $this->db->query(
            'SELECT id, display_name, team_label, description, active, display_order
             FROM rota_staff WHERE is_temporary = 1 AND merged_into_staff_id IS NULL
             ORDER BY display_name, id'
        )->fetchAll();
        $periods = $this->db->query(
            'SELECT rsa.id, rsa.staff_id, rsa.display_name, rsa.team_label, rsa.starts_on, rsa.ends_on
             FROM rota_staff_assignments rsa
             JOIN rota_staff rs ON rs.id = rsa.staff_id
             WHERE rs.is_temporary = 1 AND rs.merged_into_staff_id IS NULL
             ORDER BY rsa.starts_on, rsa.id'
        )->fetchAll();
        $byStaff = [];
        foreach ($periods as $period) {
            $period['id'] = (int) $period['id'];
            $period['staff_id'] = (int) $period['staff_id'];
            $period['user_id'] = null;
            $period['is_vacant'] = false;
            $byStaff[$period['staff_id']][] = $period;
        }
        foreach ($staff as &$member) {
            $member['id'] = (int) $member['id'];
            $member['active'] = (bool) $member['active'];
            $member['is_temporary'] = true;
            $member['is_vacant'] = false;
            $member['user_id'] = null;
            $member['display_order'] = (int) $member['display_order'];
            $member['assignments'] = $byStaff[$member['id']] ?? [];
        }
        unset($member);
        return $staff;
    }

    public function addTemporaryStaff(array $payload, array $actor): array
    {
        $this->assertTemporaryStaffManager($actor);
        $reuseStaffId = $this->temporaryStaffId($payload['reuse_staff_id'] ?? null);
        $name = trim((string) ($payload['display_name'] ?? ''));
        $teamLabel = trim((string) ($payload['team_label'] ?? 'Temporary cover')) ?: 'Temporary cover';
        $description = $this->temporaryDescription($payload['description'] ?? '');
        if ($name === '' && $reuseStaffId === null) {
            throw new InvalidArgumentException('Enter a name for the temporary team member.');
        }
        [$start, $end, $span] = $this->temporaryCoverDates($payload);
        if (array_key_exists('month', $payload)) {
            $this->assertTemporaryCoverWithinMonth($start, $end, $this->temporaryCoverMonthBounds($payload['month']));
        }
        $selections = $payload['shifts'] ?? null;
        if (!is_array($selections) || $selections === [] || count($selections) > $span) {
            throw new InvalidArgumentException('Choose at least one temporary day or night shift within the period.');
        }
        $shifts = [];
        foreach ($selections as $selection) {
            if (!is_array($selection)) {
                throw new InvalidArgumentException('Each temporary shift needs a date and day or night choice.');
            }
            $date = $this->normaliseDate((string) ($selection['date'] ?? ''));
            $effect = (string) ($selection['effect'] ?? '');
            if ($date === null || $date < $start || $date > $end || !in_array($effect, ['day', 'night'], true)) {
                throw new InvalidArgumentException('Temporary shifts must be days or nights within the selected period.');
            }
            if (isset($shifts[$date])) {
                throw new InvalidArgumentException('Choose only one shift per date for temporary cover.');
            }
            $shifts[$date] = $effect;
        }
        ksort($shifts);

        $types = $this->db->query(
            "SELECT id, code, rota_effect FROM rota_shift_types
             WHERE active = 1 AND rota_effect IN ('day', 'night')
             ORDER BY CASE WHEN (rota_effect = 'day' AND code = 'D')
                           OR (rota_effect = 'night' AND code = 'N') THEN 0 ELSE 1 END,
                      sort_order, id"
        )->fetchAll();
        $byEffect = [];
        foreach ($types as $type) {
            $byEffect[$type['rota_effect']] ??= $type;
        }
        foreach (array_unique(array_values($shifts)) as $effect) {
            if (!isset($byEffect[$effect])) {
                throw new InvalidArgumentException('Add an active ' . $effect . ' shift type to the Rota Key first.');
            }
        }

        $name = mb_substr($name, 0, 255);
        $teamLabel = mb_substr($teamLabel, 0, 100);
        $this->db->beginTransaction();
        try {
            if ($reuseStaffId !== null) {
                $member = $this->temporaryStaffMember($reuseStaffId, true);
                $staffId = $reuseStaffId;
                $name = (string) $member['display_name'];
                $teamLabel = (string) $member['team_label'];
                $description = (string) $member['description'];
                if ($this->temporaryCoverOverlaps($staffId, $start, $end)) {
                    throw new InvalidArgumentException('This person already has a temporary cover period on these dates. Edit their existing shifts or choose a separate period.');
                }
                $existingEntry = $this->db->prepare(
                    'SELECT id FROM rota_entries WHERE staff_id = ? AND shift_date >= ? AND shift_date <= ? LIMIT 1 FOR UPDATE'
                );
                $existingEntry->execute([$staffId, $start, $end]);
                if ($existingEntry->fetchColumn() !== false) {
                    throw new InvalidArgumentException('This person already has rota entries on these dates. Their shifts have not been changed.');
                }
                $this->db->prepare('UPDATE rota_staff SET active = 1 WHERE id = ?')->execute([$staffId]);
            } else {
                $duplicate = $this->db->prepare(
                    'SELECT id FROM rota_staff WHERE is_temporary = 1 AND merged_into_staff_id IS NULL
                     AND LOWER(TRIM(display_name)) = LOWER(?) LIMIT 1 FOR UPDATE'
                );
                $duplicate->execute([$name]);
                if ($duplicate->fetchColumn() !== false) {
                    if (!filter_var($payload['different_person'] ?? false, FILTER_VALIDATE_BOOL)) {
                        throw new InvalidArgumentException('Temporary staff with this name already exist. Choose them from “Reuse previous staff”, or identify this as a different person.');
                    }
                    if ($description === '') {
                        throw new InvalidArgumentException('Add a description to distinguish this person from other temporary staff with the same name.');
                    }
                }
                $order = (int) $this->db->query('SELECT COALESCE(MAX(display_order), 0) + 10 FROM rota_staff')->fetchColumn();
                $insertStaff = $this->db->prepare(
                    'INSERT INTO rota_staff (display_name, team_label, description, display_order, is_temporary) VALUES (?, ?, ?, ?, 1)'
                );
                $insertStaff->execute([$name, $teamLabel, $description, $order]);
                $staffId = (int) $this->db->lastInsertId();
            }
            $assignment = $this->db->prepare(
                'INSERT INTO rota_staff_assignments
                    (staff_id, display_name, team_label, is_vacant, starts_on, ends_on, changed_by_user_id)
                 VALUES (?, ?, ?, 0, ?, ?, ?)'
            );
            $assignment->execute([$staffId, $name, $teamLabel, $start, $end, (int) $actor['id']]);
            $periodId = (int) $this->db->lastInsertId();
            $entry = $this->db->prepare(
                'INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($shifts as $date => $effect) {
                $type = $byEffect[$effect];
                $entry->execute([$staffId, $date, (int) $type['id'], $type['code'], (int) $actor['id']]);
            }
            $this->audit(
                $reuseStaffId !== null ? 'temporary_staff_reused' : 'temporary_staff_added', $staffId, null,
                sprintf('%s %s, %s to %s (%d shifts)', $name, $reuseStaffId !== null ? 'reused for temporary cover' : 'added as temporary cover', $start, $end, count($shifts)),
                $actor
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return [
            'id' => $staffId,
            'display_name' => $name,
            'team_label' => $teamLabel,
            'description' => $description,
            'is_temporary' => true,
            'reused' => $reuseStaffId !== null,
            'starts_on' => $start,
            'ends_on' => $end,
            'period_id' => $periodId,
            'shift_count' => count($shifts),
        ];
    }

    public function updateTemporaryCoverDates(int $staffId, int $periodId, array $payload, array $actor): array
    {
        $this->assertTemporaryStaffManager($actor, requirePrivateNoteAccess: true);
        $bounds = $this->temporaryCoverMonthBounds($payload['month'] ?? null);
        [$start, $end] = $this->temporaryCoverDates($payload);
        $this->assertTemporaryCoverWithinMonth($start, $end, $bounds);
        $this->db->beginTransaction();
        try {
            $member = $this->temporaryStaffMember($staffId, true);
            $period = $this->assignmentByIdForSlot($staffId, $periodId, true);
            if (!$period) {
                throw new InvalidArgumentException('This cover period has changed. Reopen Edit to load the current dates.');
            }
            $previousStart = max($period['starts_on'], $bounds[0]);
            $previousEnd = min($period['ends_on'] ?? $bounds[1], $bounds[1]);
            if ($previousStart > $previousEnd) {
                throw new InvalidArgumentException('This cover period is outside the selected rota month.');
            }
            if ($previousStart !== ($payload['previous_starts_on'] ?? null) || $previousEnd !== ($payload['previous_ends_on'] ?? null)) {
                throw new InvalidArgumentException('This cover period has changed. Reopen Edit to load the current dates.');
            }
            if ($start !== $previousStart || $end !== $previousEnd) {
                if ($this->temporaryCoverOverlaps($staffId, $start, $end, $periodId)) {
                    throw new InvalidArgumentException('These dates overlap another cover period for this person.');
                }
                if ($start > $previousStart || $end < $previousEnd) {
                    $contents = $this->temporaryCoverContents($staffId, $previousStart, $previousEnd, true);
                    foreach ($contents as $rows) {
                        foreach ($rows as $row) {
                            if ($row['shift_date'] < $start || $row['shift_date'] > $end) {
                                $on = (new DateTimeImmutable($row['shift_date'], $this->timezone))->format('j M Y');
                                throw new InvalidArgumentException("The rota has a shift or note on $on. Keep that date in the cover period, or clear the entry on the rota first.");
                            }
                        }
                    }
                }
                $this->setTemporaryCoverInMonth($staffId, $period, $bounds, (int) $actor['id'], [$start, $end]);
                $this->audit('temporary_cover_dates_updated', $staffId, null,
                    "{$member['display_name']} cover changed to $start through $end (previously $previousStart through $previousEnd)", $actor);
            }
            $this->db->commit();
            return array_replace($period, ['starts_on' => $start, 'ends_on' => $end]);
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $throwable;
        }
    }

    public function temporaryCoverRemovalPreview(int $staffId, string $month, array $actor, ?int $periodId = null): array
    {
        $this->assertTemporaryStaffManager($actor, requirePrivateNoteAccess: true);
        $bounds = $this->temporaryCoverMonthBounds($month);
        [$preview] = $this->temporaryCoverRemovalState($this->temporaryStaffMember($staffId), $bounds, $periodId);
        return $preview;
    }

    public function removeTemporaryCoverMonth(int $staffId, array $payload, array $actor, ?int $periodId = null): array
    {
        $this->assertTemporaryStaffManager($actor, requirePrivateNoteAccess: true);
        $bounds = $this->temporaryCoverMonthBounds($payload['month'] ?? null);
        $this->db->beginTransaction();
        try {
            $member = $this->temporaryStaffMember($staffId, true);
            [$preview, $periods, $contents] = $this->temporaryCoverRemovalState($member, $bounds, $periodId, lock: true);
            if ($preview['revision'] !== ($payload['revision'] ?? null)) {
                throw new InvalidArgumentException('The temporary cover or its entries changed. Open the removal confirmation again to review the latest dates and entries.');
            }
            $dates = array_unique([...array_column($contents['shifts'], 'shift_date'), ...array_column($contents['text_notes'], 'shift_date')]);
            foreach ($dates as $date) {
                $this->clearRotaCellContents($staffId, $date, [], $actor);
            }
            $this->db->prepare('DELETE FROM rota_private_notes WHERE staff_id = ? AND shift_date BETWEEN ? AND ?')
                ->execute([$staffId, $preview['starts_on'], $preview['ends_on']]);
            foreach ($periods as $period) {
                $this->setTemporaryCoverInMonth($staffId, $period, $bounds, (int) $actor['id']);
            }
            $scope = $periodId === null ? $preview['month'] : $preview['starts_on'] . ' through ' . $preview['ends_on'];
            $this->audit($periodId === null ? 'temporary_cover_month_removed' : 'temporary_cover_period_removed', $staffId, null,
                sprintf('%s cover removed for %s (%d shifts, %d text notes, %d private notes)', $member['display_name'], $scope,
                    $preview['shifts'], $preview['text_notes'], $preview['private_notes']), $actor);
            $this->db->commit();
            return $preview;
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $throwable;
        }
    }

    public function addStaff(array $payload, array $actor): array
    {
        if (empty($actor['can_edit_rota'])) {
            throw new InvalidArgumentException('You do not have permission to edit the rota.');
        }
        $vacant = filter_var($payload['is_vacant'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($vacant === null) {
            throw new InvalidArgumentException('Choose a valid position type.');
        }
        if ($vacant && !empty($payload['user_id'])) {
            throw new InvalidArgumentException('A vacant position cannot be linked to an account.');
        }
        $userId = filter_var($payload['user_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $name = $vacant ? 'Vacant' : trim((string) ($payload['display_name'] ?? ''));
        $teamLabel = trim((string) ($payload['team_label'] ?? 'ERC team')) ?: 'ERC team';
        $requestedStart = trim((string) ($payload['starts_on'] ?? ''));
        // Accept the former payload shape from a page that was already open
        // when this form was deployed, while new forms always send a date.
        $effectiveDate = $requestedStart === ''
            ? ($vacant ? null : (new DateTimeImmutable('first day of this month', $this->timezone))->format('Y-m-d'))
            : $this->normaliseDate($requestedStart);
        if ($effectiveDate === null) {
            throw new InvalidArgumentException('Choose a valid position start date.');
        }
        $this->normaliseMonth(substr($effectiveDate, 0, 7));
        if ($userId !== null) {
            $userStatement = $this->db->prepare('SELECT display_name FROM users WHERE id = ? AND active = 1');
            $userStatement->execute([$userId]);
            $account = $userStatement->fetch();
            if (!$account) {
                throw new InvalidArgumentException('Choose an active ERC account.');
            }
            $name = $name !== '' ? $name : $account['display_name'];
        }
        if ($name === '') {
            throw new InvalidArgumentException('Enter a display name.');
        }
        $name = mb_substr($name, 0, 255);
        $teamLabel = mb_substr($teamLabel, 0, 100);
        $this->db->beginTransaction();
        try {
            $order = (int) $this->db->query('SELECT COALESCE(MAX(display_order), 0) + 10 FROM rota_staff')->fetchColumn();
            if ($userId !== null) {
                $existing = $this->db->prepare('SELECT id, active FROM rota_staff WHERE user_id = ? FOR UPDATE');
                $existing->execute([$userId]);
                $row = $existing->fetch();
                if ($row) {
                    if ((bool) $row['active']) {
                        throw new InvalidArgumentException('This account already has a rota position. Edit that position instead.');
                    }
                    // A previously removed line retains its historical
                    // assignments; the new position gets a distinct start.
                    $this->db->prepare('UPDATE rota_staff SET user_id = NULL WHERE id = ?')
                        ->execute([(int) $row['id']]);
                }
                $overlap = $this->db->prepare(
                    'SELECT rsa.id FROM rota_staff_assignments rsa
                     JOIN rota_staff rs ON rs.id = rsa.staff_id AND rs.active = 1
                     WHERE rsa.user_id = ? AND (rsa.ends_on IS NULL OR rsa.ends_on >= ?)
                     LIMIT 1'
                );
                $overlap->execute([$userId, $effectiveDate]);
                if ($overlap->fetchColumn() !== false) {
                    throw new InvalidArgumentException('This account is already scheduled on another rota position.');
                }
            }
            $statement = $this->db->prepare(
                'INSERT INTO rota_staff (user_id, display_name, team_label, display_order) VALUES (?, ?, ?, ?)'
            );
            $statement->execute([$userId, $name, $teamLabel, $order]);
            $id = (int) $this->db->lastInsertId();

            $this->setSlotAssignment($id, $effectiveDate, $userId, $name, $teamLabel, $vacant, (int) $actor['id']);
            $this->syncCurrentStaffAssignments();
            $this->audit($vacant ? 'position_added' : 'staff_added', $id, null,
                ($vacant ? 'Vacant position (' . $teamLabel . ') created' : $name . ' added to rota') . ' from ' . $effectiveDate, $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return ['id' => $id, 'user_id' => $userId, 'display_name' => $name, 'team_label' => $teamLabel, 'display_order' => $order, 'is_vacant' => $vacant, 'starts_on' => $effectiveDate];
    }

    public function updateStaff(int $staffId, array $payload, array $actor): array
    {
        $linkTemporaryStaffId = $this->temporaryStaffId($payload['link_temporary_staff_id'] ?? null);
        $name = trim((string) ($payload['display_name'] ?? ''));
        $teamLabel = trim((string) ($payload['team_label'] ?? 'ERC team')) ?: 'ERC team';
        $active = !array_key_exists('active', $payload) || filter_var($payload['active'], FILTER_VALIDATE_BOOL);
        $userIdProvided = array_key_exists('user_id', $payload);
        $replaceExistingLink = filter_var($payload['replace_existing_link'] ?? false, FILTER_VALIDATE_BOOL);
        $assignmentId = filter_var(
            $payload['assignment_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        ) ?: null;
        $requestedUserId = null;
        if ($userIdProvided && $payload['user_id'] !== null && $payload['user_id'] !== '') {
            $validatedUserId = filter_var($payload['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($validatedUserId === false) {
                throw new InvalidArgumentException('Choose a valid ERC account or leave the person as rota only.');
            }
            $requestedUserId = (int) $validatedUserId;
        }
        if ($name === '') {
            throw new InvalidArgumentException('Enter a display name.');
        }
        $name = mb_substr($name, 0, 255);
        $teamLabel = mb_substr($teamLabel, 0, 100);
        $today = (new DateTimeImmutable('today', $this->timezone))->format('Y-m-d');
        $effectiveDate = (new DateTimeImmutable('first day of this month', $this->timezone))->format('Y-m-d');
        $this->db->beginTransaction();
        try {
            if ($linkTemporaryStaffId !== null) {
                // Consistent identity-lock order also serialises linking against reuse.
                $locks = $this->db->prepare('SELECT id FROM rota_staff WHERE id IN (?, ?) ORDER BY id FOR UPDATE');
                $locks->execute([$staffId, $linkTemporaryStaffId]);
                $locks->fetchAll();
            }
            $existing = $this->db->prepare('SELECT id, user_id, display_name, team_label, active, is_temporary, description, merged_into_staff_id FROM rota_staff WHERE id = ? FOR UPDATE');
            $existing->execute([$staffId]);
            $staff = $existing->fetch();
            if (!$staff) {
                throw new InvalidArgumentException('That team member no longer exists.');
            }
            if ((bool) $staff['is_temporary'] && !$this->temporaryStaffEnabled) {
                throw new InvalidArgumentException('Temporary rota staff are disabled in Site Settings.');
            }
            if ($staff['merged_into_staff_id'] !== null) {
                throw new InvalidArgumentException('This temporary record has already been linked to another person. Refresh the rota to edit the retained record.');
            }
            if ($linkTemporaryStaffId !== null && (!(bool) $staff['is_temporary'] || !$active)) {
                throw new InvalidArgumentException('Only temporary rota staff can be linked to another temporary staff record.');
            }
            if ($active && (bool) $staff['is_temporary']) {
                $this->assertTemporaryStaffManager($actor);
                if ($requestedUserId !== null) {
                    throw new InvalidArgumentException('Temporary rota cover is rota-only and cannot be linked to an account.');
                }
                if ($linkTemporaryStaffId !== null) {
                    $linked = $this->linkTemporaryStaff($staffId, $linkTemporaryStaffId, $actor);
                    $this->db->commit();
                    return $linked;
                }
                $description = array_key_exists('description', $payload)
                    ? $this->temporaryDescription($payload['description']) : (string) $staff['description'];
                $this->db->prepare('UPDATE rota_staff SET display_name = ?, team_label = ?, description = ? WHERE id = ?')
                    ->execute([$name, $teamLabel, $description, $staffId]);
                if ($name !== (string) $staff['display_name'] || $teamLabel !== (string) $staff['team_label']) {
                    $this->db->prepare(
                        'UPDATE rota_staff_assignments SET display_name = ?, team_label = ?, changed_by_user_id = ?
                         WHERE staff_id = ?'
                    )->execute([$name, $teamLabel, (int) $actor['id'], $staffId]);
                }
                $this->audit('temporary_staff_updated', $staffId, null, $name . ' temporary cover updated', $actor);
                $this->db->commit();
                return [
                    'id' => $staffId, 'user_id' => null, 'display_name' => $name,
                    'team_label' => $teamLabel, 'description' => $description, 'active' => (bool) $staff['active'], 'is_temporary' => true,
                ];
            }
            $currentUserId = $staff['user_id'] === null ? null : (int) $staff['user_id'];
            $assignment = $assignmentId !== null
                ? $this->assignmentByIdForSlot($staffId, $assignmentId, true)
                : $this->assignmentForSlot($staffId, $today, true);
            if ($assignmentId !== null && !$assignment) {
                throw new InvalidArgumentException('That rota occupant has changed. Refresh the rota and try again.');
            }
            if ($active && $assignment && (bool) $assignment['is_vacant']) {
                throw new InvalidArgumentException('Choose a person rather than a vacant period before editing their details.');
            }
            $assignmentChain = $active && $assignmentId !== null && $assignment
                ? $this->occupantAssignmentChain($assignment)
                : [];
            $previousLinkedUserId = $assignment && $assignmentId !== null
                ? ($assignment['user_id'] === null ? null : (int) $assignment['user_id'])
                : $currentUserId;
            $linkedUserId = $userIdProvided ? $requestedUserId : $previousLinkedUserId;
            $linkedAccountName = '';
            $movedLinkFrom = '';
            if ($active && $linkedUserId !== null) {
                $accountStatement = $this->db->prepare(
                    "SELECT id, COALESCE(NULLIF(display_name, ''), username) AS display_name
                     FROM users WHERE id = ? AND active = 1 LIMIT 1 FOR UPDATE"
                );
                $accountStatement->execute([$linkedUserId]);
                $account = $accountStatement->fetch();
                if (!$account) {
                    throw new InvalidArgumentException('Choose an active ERC account.');
                }
                $linkedAccountName = (string) $account['display_name'];

                $otherLinkStatement = $this->db->prepare(
                    'SELECT id, display_name, active FROM rota_staff
                     WHERE user_id = ? AND id <> ? LIMIT 1 FOR UPDATE'
                );
                $otherLinkStatement->execute([$linkedUserId, $staffId]);
                $otherLink = $otherLinkStatement->fetch();
                $chainStaffIds = array_values(array_unique(array_map(
                    static fn (array $chainAssignment): int => (int) $chainAssignment['staff_id'],
                    $assignmentChain
                )));
                $linkAlreadyFollowsPerson = $otherLink
                    && (bool) $otherLink['active']
                    && in_array((int) $otherLink['id'], $chainStaffIds, true);
                if ($otherLink && (bool) $otherLink['active'] && !$linkAlreadyFollowsPerson) {
                    if (!$replaceExistingLink) {
                        throw new InvalidArgumentException(
                            $linkedAccountName . ' is already linked to ' . (string) $otherLink['display_name']
                            . '. Confirm that you want to move the account link.'
                        );
                    }
                    $movedLinkFrom = (string) $otherLink['display_name'];
                    $otherAssignment = $this->assignmentForSlot((int) $otherLink['id'], $today, true);
                    if ($otherAssignment && !$otherAssignment['is_vacant']
                        && ($otherAssignment['user_id'] === null ? null : (int) $otherAssignment['user_id']) === $linkedUserId) {
                        $releaseAssignment = $this->db->prepare(
                            'UPDATE rota_staff_assignments SET user_id = NULL, changed_by_user_id = ? WHERE id = ?'
                        );
                        $releaseAssignment->execute([(int) $actor['id'], (int) $otherAssignment['id']]);
                    }
                }
                if ($otherLink && !$linkAlreadyFollowsPerson) {
                    $releaseArchived = $this->db->prepare('UPDATE rota_staff SET user_id = NULL WHERE id = ?');
                    $releaseArchived->execute([(int) $otherLink['id']]);
                }
            }
            $statement = $this->db->prepare(
                'UPDATE rota_staff SET display_name = ?, team_label = ?, active = ? WHERE id = ?'
            );
            $statement->execute([$name, $teamLabel, $active ? 1 : 0, $staffId]);
            if ($active) {
                if ($assignmentChain !== []) {
                    $chainIds = array_map(static fn (array $item): int => (int) $item['id'], $assignmentChain);
                    $placeholders = implode(',', array_fill(0, count($chainIds), '?'));
                    $updateChain = $this->db->prepare(
                        "UPDATE rota_staff_assignments
                         SET user_id = ?, display_name = ?, team_label = ?, changed_by_user_id = ?
                         WHERE id IN ($placeholders)"
                    );
                    $updateChain->execute([
                        $linkedUserId,
                        $name,
                        $teamLabel,
                        (int) $actor['id'],
                        ...$chainIds,
                    ]);
                } else {
                    $profileChanged = !$assignment
                        || (string) $assignment['display_name'] !== $name
                        || (string) $assignment['team_label'] !== $teamLabel;
                    if ($profileChanged) {
                        $profileEffectiveDate = $assignment && (string) $assignment['starts_on'] > $effectiveDate
                            ? (string) $assignment['starts_on']
                            : $effectiveDate;
                        $this->setSlotAssignment(
                            $staffId,
                            $profileEffectiveDate,
                            $linkedUserId,
                            $name,
                            $teamLabel,
                            false,
                            (int) $actor['id']
                        );
                    } elseif (($assignment['user_id'] === null ? null : (int) $assignment['user_id']) !== $linkedUserId) {
                        // Account linkage is identity metadata, not a rota-position move.
                        // Update the active segment in place so linking does not draw a
                        // misleading position-change marker on the schedule.
                        $linkStatement = $this->db->prepare(
                            'UPDATE rota_staff_assignments SET user_id = ?, changed_by_user_id = ? WHERE id = ?'
                        );
                        $linkStatement->execute([$linkedUserId, (int) $actor['id'], (int) $assignment['id']]);
                    }
                }
                $this->syncCurrentStaffAssignments();
            }
            $linkSummary = '';
            if ($active && $userIdProvided && $previousLinkedUserId !== $linkedUserId) {
                $linkSummary = $linkedUserId === null
                    ? ' · ERC account unlinked'
                    : ' · linked to ' . $linkedAccountName
                        . ($movedLinkFrom !== '' ? ' (moved from ' . $movedLinkFrom . ')' : '');
            }
            $this->audit(
                $active ? 'staff_updated' : 'staff_archived',
                $staffId,
                null,
                $name . ($active ? ' updated' . $linkSummary : ' removed from rota'),
                $actor
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return [
            'id' => $staffId,
            'user_id' => $active ? $linkedUserId : $currentUserId,
            'display_name' => $name,
            'team_label' => $teamLabel,
            'active' => $active,
        ];
    }

    private function assertTemporaryStaffManager(array $actor, bool $requirePrivateNoteAccess = false): void
    {
        if (empty($actor['can_edit_rota']) || ($requirePrivateNoteAccess && ($actor['position'] ?? '') === 'Observer')) {
            throw new InvalidArgumentException('You do not have permission to manage temporary rota staff.');
        }
        if (!$this->temporaryStaffEnabled) {
            throw new InvalidArgumentException('Temporary rota staff are disabled in Site Settings.');
        }
    }

    private function temporaryStaffId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('Choose a valid previous temporary staff record.');
        }
        return (int) $id;
    }

    private function temporaryDescription(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Enter a text description for the temporary person.');
        }
        $description = trim($value);
        if (mb_strlen($description) > 1000) {
            throw new InvalidArgumentException('Temporary staff descriptions can contain up to 1,000 characters.');
        }
        return $description;
    }

    private function temporaryCoverDates(array $payload): array
    {
        $start = $this->normaliseDate(is_string($payload['starts_on'] ?? null) ? $payload['starts_on'] : '');
        $end = $this->normaliseDate(is_string($payload['ends_on'] ?? null) ? $payload['ends_on'] : '');
        if ($start === null || $end === null || $end < $start) {
            throw new InvalidArgumentException('Choose a valid start and end date for the temporary period.');
        }
        $this->normaliseMonth(substr($start, 0, 7));
        $this->normaliseMonth(substr($end, 0, 7));
        $span = (new DateTimeImmutable($start, $this->timezone))->diff(new DateTimeImmutable($end, $this->timezone))->days + 1;
        if ($span > 366) {
            throw new InvalidArgumentException('A temporary rota period can cover up to 366 days.');
        }
        return [$start, $end, $span];
    }

    private function temporaryCoverOverlaps(int $staffId, string $start, string $end, int $excludePeriod = 0): bool
    {
        $overlap = $this->db->prepare('SELECT id FROM rota_staff_assignments
            WHERE staff_id = ? AND starts_on <= ? AND (ends_on IS NULL OR ends_on >= ?) AND id <> ? LIMIT 1 FOR UPDATE');
        $overlap->execute([$staffId, $end, $start, $excludePeriod]);
        return $overlap->fetchColumn() !== false;
    }

    private function temporaryCoverMonthBounds(mixed $month): array
    {
        if (!is_string($month) || !preg_match('/^\d{4}-\d{2}$/D', $month)) throw new InvalidArgumentException('Choose a valid rota month.');
        $first = $this->normaliseMonth($month);
        return [$first->format('Y-m-d'), $first->modify('last day of this month')->format('Y-m-d')];
    }

    private function assertTemporaryCoverWithinMonth(string $start, string $end, array $bounds): void
    {
        if ($start < $bounds[0] || $end > $bounds[1]) {
            throw new InvalidArgumentException('Choose From and Through dates within the selected rota month.');
        }
    }

    private function temporaryCoverContents(int $staffId, string $start, string $end, bool $lock): array
    {
        $contents = [];
        foreach (['shifts' => 'rota_entries', 'text_notes' => 'rota_cell_notes', 'private_notes' => 'rota_private_notes'] as $key => $table) {
            $replyFields = $key === 'private_notes' ? ', (SELECT COUNT(*) FROM rota_private_note_replies r WHERE r.note_id = cell.id) AS replies,
                (SELECT MAX(r.id) FROM rota_private_note_replies r WHERE r.note_id = cell.id) AS last_reply_id' : '';
            $query = $this->db->prepare("SELECT cell.id, cell.shift_date, cell.updated_at$replyFields FROM $table cell
                WHERE cell.staff_id = ? AND cell.shift_date BETWEEN ? AND ? ORDER BY cell.shift_date, cell.id" . ($lock ? ' FOR UPDATE' : ''));
            $query->execute([$staffId, $start, $end]);
            $contents[$key] = $query->fetchAll();
        }
        return $contents;
    }

    private function temporaryCoverRemovalState(array $member, array $bounds, ?int $periodId, bool $lock = false): array
    {
        [$from, $through] = $bounds;
        $staffId = (int) $member['id'];
        $query = $this->db->prepare('SELECT id, user_id, display_name, team_label, is_vacant, starts_on, ends_on
            FROM rota_staff_assignments WHERE staff_id = ? AND starts_on <= ? AND (ends_on IS NULL OR ends_on >= ?)
            ORDER BY starts_on, id' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$staffId, $through, $from]);
        $periods = $query->fetchAll();
        if (!(bool) $member['active'] || !$periods) {
            throw new InvalidArgumentException('This person has no temporary cover in that month.');
        }
        if ($periodId !== null) {
            $selected = array_column($periods, null, 'id')[$periodId] ?? null;
            if (!$selected) {
                throw new InvalidArgumentException('This cover period is no longer available in the selected month.');
            }
            $from = max($from, $selected['starts_on']);
            $through = min($through, $selected['ends_on'] ?? $through);
            // Shifts belong to a person and date, so overlapping cover cannot identify which period owns them.
            foreach ($periods as $period) {
                if ((int) $period['id'] !== $periodId && $period['starts_on'] <= $through
                    && ($period['ends_on'] === null || $period['ends_on'] >= $from)) {
                    throw new InvalidArgumentException('The dates overlap another cover period. Resolve the overlap before removing this period separately.');
                }
            }
            $periods = [$selected];
        }
        $contents = $this->temporaryCoverContents($staffId, $from, $through, $lock);
        $latestAudit = $this->db->prepare("SELECT MAX(id) FROM rota_audit_log WHERE staff_id = ? AND shift_date BETWEEN ? AND ?
            AND action <> 'private_note_replies_read'");
        $latestAudit->execute([$staffId, $from, $through]);
        $preview = [
            'month' => substr($from, 0, 7), 'display_name' => $member['display_name'],
            'period_id' => $periodId, 'starts_on' => $from, 'ends_on' => $through,
            'shifts' => count($contents['shifts']), 'text_notes' => count($contents['text_notes']),
            'private_notes' => count($contents['private_notes']), 'replies' => array_sum(array_column($contents['private_notes'], 'replies')),
            'revision' => hash('sha256', json_encode([
                $staffId, $member['display_name'], $from, $through, $periodId, $periods, $contents, $latestAudit->fetchColumn(),
            ], JSON_THROW_ON_ERROR)),
        ];
        return [$preview, $periods, $contents];
    }

    /** Retain cover on either side of the month, joining it to the edited dates where they touch. */
    private function setTemporaryCoverInMonth(int $staffId, array $period, array $bounds, int $actorId, ?array $replacement = null): void
    {
        [$from, $through] = $bounds;
        $ranges = [];
        if ($period['starts_on'] < $from) {
            if (($replacement[0] ?? null) === $from) {
                $replacement[0] = $period['starts_on'];
            } else {
                $before = (new DateTimeImmutable($from, $this->timezone))->modify('-1 day')->format('Y-m-d');
                $ranges[] = [$period['starts_on'], $before];
            }
        }
        if ($period['ends_on'] === null || $period['ends_on'] > $through) {
            if (($replacement[1] ?? null) === $through) {
                $replacement[1] = $period['ends_on'];
            } else {
                $after = (new DateTimeImmutable($through, $this->timezone))->modify('+1 day')->format('Y-m-d');
                $ranges[] = [$after, $period['ends_on']];
            }
        }
        // The edited dates keep their row ID so an open editor can save them again.
        if ($replacement !== null) array_unshift($ranges, $replacement);
        if (!$ranges) {
            $this->db->prepare('DELETE FROM rota_staff_assignments WHERE id = ?')->execute([$period['id']]);
            return;
        }
        $update = $this->db->prepare('UPDATE rota_staff_assignments SET starts_on = ?, ends_on = ?, changed_by_user_id = ? WHERE id = ?');
        $update->execute([...array_shift($ranges), $actorId, $period['id']]);
        if (!$ranges) return;
        $insert = $this->db->prepare('INSERT INTO rota_staff_assignments
            (staff_id, user_id, display_name, team_label, is_vacant, starts_on, ends_on, changed_by_user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($ranges as [$start, $end]) {
            $insert->execute([$staffId, $period['user_id'], $period['display_name'], $period['team_label'], $period['is_vacant'], $start, $end, $actorId]);
        }
    }

    /** Lock the temporary identity before changing its dated data. */
    private function temporaryStaffMember(int $staffId, bool $lock = false): array
    {
        $statement = $this->db->prepare(
            'SELECT id, user_id, display_name, team_label, description, active, is_temporary, merged_into_staff_id
             FROM rota_staff WHERE id = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute([$staffId]);
        $member = $statement->fetch();
        if (!$member || !(bool) $member['is_temporary'] || $member['user_id'] !== null) {
            throw new InvalidArgumentException('Choose an existing temporary rota person, not a permanent position or an account.');
        }
        if ($member['merged_into_staff_id'] !== null) {
            throw new InvalidArgumentException('That temporary record has already been linked. Refresh the list and choose the retained person.');
        }
        return $member;
    }

    private function lockTemporarySlot(int $staffId, string $date): void
    {
        $member = $this->temporaryStaffMember($staffId, true);
        if (!(bool) $member['active'] || !$this->assignmentForSlot($staffId, $date, true)) {
            throw new InvalidArgumentException('This temporary cover is no longer active on that date.');
        }
    }

    private function linkTemporaryStaff(int $sourceId, int $targetId, array $actor): array
    {
        if ($sourceId === $targetId) {
            throw new InvalidArgumentException('Choose a different temporary staff record to link to.');
        }
        $source = $this->temporaryStaffMember($sourceId, true);
        $target = $this->temporaryStaffMember($targetId, true);
        $invalidPeriod = $this->db->prepare(
            'SELECT id FROM rota_staff_assignments WHERE staff_id IN (?, ?)
             AND (ends_on IS NULL OR ends_on < starts_on OR user_id IS NOT NULL OR is_vacant = 1) LIMIT 1 FOR UPDATE'
        );
        $invalidPeriod->execute([$sourceId, $targetId]);
        if ($invalidPeriod->fetchColumn() !== false) {
            throw new InvalidArgumentException('These records contain an invalid temporary period. Their history has not been changed.');
        }
        $overlap = $this->db->prepare(
            'SELECT source.id FROM rota_staff_assignments source
             JOIN rota_staff_assignments target ON target.staff_id = ?
                 AND source.starts_on <= target.ends_on AND source.ends_on >= target.starts_on
             WHERE source.staff_id = ? LIMIT 1 FOR UPDATE'
        );
        $overlap->execute([$targetId, $sourceId]);
        if ($overlap->fetchColumn() !== false) {
            throw new InvalidArgumentException('These temporary staff records have overlapping cover periods. Resolve those dates before linking; no shifts have been changed.');
        }
        foreach (['rota_entries', 'rota_cell_notes', 'rota_private_notes'] as $table) {
            $conflict = $this->db->prepare(
                "SELECT source.id FROM $table source JOIN $table target
                 ON target.staff_id = ? AND target.shift_date = source.shift_date
                 WHERE source.staff_id = ? LIMIT 1 FOR UPDATE"
            );
            $conflict->execute([$targetId, $sourceId]);
            if ($conflict->fetchColumn() !== false) {
                throw new InvalidArgumentException('Both records have a shift or note on the same date. Linking would overwrite history, so nothing has been changed.');
            }
        }
        // Move rows, not copies: shift/note/assignment IDs and their original dates
        // remain intact. Keep the old identity and its audit trail for traceability.
        foreach (['rota_staff_assignments', 'rota_entries', 'rota_cell_notes', 'rota_private_notes', 'hub_leave_rota_changes'] as $table) {
            $this->db->prepare("UPDATE $table SET staff_id = ? WHERE staff_id = ?")->execute([$targetId, $sourceId]);
        }
        $this->db->prepare('UPDATE hub_custom_notification_schedules SET source_staff_id = ? WHERE source_staff_id = ?')
            ->execute([$targetId, $sourceId]);
        $this->db->prepare('UPDATE rota_staff SET active = 0, merged_into_staff_id = ? WHERE id = ?')
            ->execute([$targetId, $sourceId]);
        $this->db->prepare('UPDATE rota_staff SET active = 1 WHERE id = ?')->execute([$targetId]);
        $this->audit('temporary_staff_linked', $targetId, null,
            sprintf('%s (#%d) linked to %s (#%d); temporary cover history retained', $source['display_name'], $sourceId, $target['display_name'], $targetId), $actor);
        return [
            'id' => $targetId, 'user_id' => null, 'display_name' => $target['display_name'],
            'team_label' => $target['team_label'], 'description' => $target['description'],
            'active' => true, 'is_temporary' => true, 'linked_from_staff_id' => $sourceId,
        ];
    }

    public function vacatePosition(int $staffId, array $payload, array $actor): array
    {
        if (empty($actor['can_edit_rota'])) {
            throw new InvalidArgumentException('You do not have permission to edit the rota.');
        }
        $effectiveDate = $this->effectivePositionDate(
            (string) ($payload['effective_date'] ?? ''),
            (string) ($payload['effective_month'] ?? '')
        );
        $until = trim((string) ($payload['vacant_until'] ?? ''));
        $until = $until === '' ? null : $this->effectivePositionDate($until);
        if ($until !== null && $until < $effectiveDate) {
            throw new InvalidArgumentException('The vacancy end date must be on or after its start date.');
        }
        $this->db->beginTransaction();
        try {
            $this->repairActiveStaffAssignmentTimelines();
            $this->assertPermanentPositions([$staffId]);
            $assignment = $this->assignmentForSlot($staffId, $effectiveDate, true);
            if (!$assignment) {
                throw new InvalidArgumentException('That rota position is not active on the chosen date.');
            }
            if ((bool) $assignment['is_vacant']) {
                throw new InvalidArgumentException('That rota position is already vacant.');
            }
            if ($until !== null && $assignment['ends_on'] !== null && $until > $assignment['ends_on']) {
                throw new InvalidArgumentException('End the vacancy before the next scheduled position change. Later occupants cannot be overwritten.');
            }

            $personName = (string) $assignment['display_name'];
            if ($until !== null) {
                $resumeDate = (new DateTimeImmutable($until, $this->timezone))->add(new DateInterval('P1D'))->format('Y-m-d');
                if ($assignment['ends_on'] === null || $resumeDate <= $assignment['ends_on']) {
                    // Split off the unchanged remainder first. The vacancy then
                    // stops here, leaving all later entries and occupants intact.
                    $this->setSlotAssignment($staffId, $resumeDate, $assignment['user_id'],
                        $personName, (string) $assignment['team_label'], false, (int) $actor['id']);
                }
            }
            $segmentEnd = $this->setSlotAssignment(
                $staffId,
                $effectiveDate,
                null,
                'Vacant',
                'Vacant rota position',
                true,
                (int) $actor['id']
            );
            $converted = $this->convertEntriesToVacancy($staffId, $effectiveDate, $segmentEnd, $actor);
            $this->syncCurrentStaffAssignments();
            $this->audit(
                'position_vacated',
                $staffId,
                null,
                sprintf(
                    '%s position made vacant from %s%s',
                    $personName,
                    (new DateTimeImmutable($effectiveDate, $this->timezone))->format('j M Y'),
                    $segmentEnd === null ? '' : ' until ' . (new DateTimeImmutable($segmentEnd, $this->timezone))->format('j M Y')
                ),
                $actor
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return [
            'staff_id' => $staffId,
            'previous_person' => $personName,
            'effective_date' => $effectiveDate,
            'effective_month' => substr($effectiveDate, 0, 7),
            'vacant_until' => $segmentEnd,
            'converted_entries' => $converted,
        ];
    }

    public function fillPosition(int $targetStaffId, array $payload, array $actor): array
    {
        if (empty($actor['can_edit_rota'])) {
            throw new InvalidArgumentException('You do not have permission to edit the rota.');
        }
        $sourceType = $payload['source_type'] ?? 'rota';
        if (!in_array($sourceType, ['rota', 'account'], true)) {
            throw new InvalidArgumentException('Choose Rota Staff or Accounts.');
        }
        $sourceStaffId = $sourceType === 'rota'
            ? filter_var($payload['source_staff_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : null;
        $accountId = $sourceType === 'account'
            ? filter_var($payload['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : null;
        if ($sourceType === 'rota' && (!$sourceStaffId || $sourceStaffId === $targetStaffId)) {
            throw new InvalidArgumentException('Choose a person from another occupied rota position.');
        }
        if ($sourceType === 'account' && !$accountId) {
            throw new InvalidArgumentException('Choose an active ERC account.');
        }
        $effectiveDate = $this->effectivePositionDate(
            (string) ($payload['effective_date'] ?? ''),
            (string) ($payload['effective_month'] ?? '')
        );
        $makeLive = filter_var($payload['make_live'] ?? false, FILTER_VALIDATE_BOOL);

        $this->db->beginTransaction();
        try {
            // Timeline repair, account resolution and filling are one atomic
            // operation; failures must not leave an extra line or partial link.
            $this->repairActiveStaffAssignmentTimelines();
            $account = null;
            if ($accountId !== null) {
                $accountQuery = $this->db->prepare('SELECT id, display_name, username FROM users WHERE id = ? AND active = 1 FOR UPDATE');
                $accountQuery->execute([$accountId]);
                $account = $accountQuery->fetch();
                if (!$account) throw new InvalidArgumentException('Choose an active ERC account.');
                $sourceQuery = $this->db->prepare(
                    'SELECT DISTINCT rsa.staff_id FROM rota_staff_assignments rsa
                     JOIN rota_staff rs ON rs.id = rsa.staff_id AND rs.active = 1 AND rs.is_temporary = 0
                     WHERE rsa.user_id = ? AND rsa.is_vacant = 0 AND rsa.starts_on <= ?
                       AND (rsa.ends_on IS NULL OR rsa.ends_on >= ?) ORDER BY rsa.staff_id FOR UPDATE'
                );
                $sourceQuery->execute([$accountId, $effectiveDate, $effectiveDate]);
                $existingPositions = $sourceQuery->fetchAll(PDO::FETCH_COLUMN);
                if (count($existingPositions) > 1) throw new InvalidArgumentException('This account occupies more than one rota position on that date. Resolve those positions first.');
                $sourceStaffId = $existingPositions ? (int) $existingPositions[0] : null;
                if ($sourceStaffId === $targetStaffId) throw new InvalidArgumentException('This account already occupies the destination position.');
            }
            $slotIds = $sourceStaffId === null ? [$targetStaffId] : [(int) $sourceStaffId, $targetStaffId];
            $this->assertPermanentPositions($slotIds);
            $activeSlots = $this->db->prepare('SELECT id FROM rota_staff WHERE active = 1 AND id IN ('
                . implode(',', array_fill(0, count($slotIds), '?')) . ') ORDER BY id FOR UPDATE');
            $activeSlots->execute($slotIds);
            if (count($activeSlots->fetchAll(PDO::FETCH_COLUMN)) !== count($slotIds)) {
                throw new InvalidArgumentException('Choose an active vacant rota position.');
            }
            // Lock in a predictable order so two rota managers cannot deadlock
            // while moving different positions at the same time.
            $locked = [];
            sort($slotIds, SORT_NUMERIC);
            foreach ($slotIds as $id) {
                $locked[$id] = $this->assignmentForSlot((int) $id, $effectiveDate, true);
            }
            $source = $sourceStaffId === null ? false : ($locked[$sourceStaffId] ?? false);
            $target = $locked[$targetStaffId] ?? false;
            if ($sourceStaffId !== null && (!$source || (bool) $source['is_vacant'])) {
                throw new InvalidArgumentException('The person you selected is no longer in that position on the chosen date.');
            }
            if (!$target || !(bool) $target['is_vacant']) {
                throw new InvalidArgumentException('The destination position is no longer vacant on the chosen date.');
            }

            $personName = $source ? (string) $source['display_name'] : (string) ($account['display_name'] ?: $account['username']);
            if ($source && $this->isInversePositionMove($source, $target, $effectiveDate)) {
                $cancelled = $this->cancelPositionChangeInternal(
                    (int) $sourceStaffId,
                    $effectiveDate,
                    $actor
                );
                $this->syncCurrentStaffAssignments();
                $this->audit(
                    'position_change_cancelled',
                    $targetStaffId,
                    $effectiveDate,
                    sprintf(
                        '%s position move from %s cancelled by returning them to their original position',
                        $personName,
                        (new DateTimeImmutable($effectiveDate, $this->timezone))->format('j M Y')
                    ),
                    $actor
                );
                $this->db->commit();
                return [
                    'target_staff_id' => $targetStaffId,
                    'source_staff_id' => (int) $sourceStaffId,
                    'person' => $personName,
                    'effective_date' => $effectiveDate,
                    'effective_month' => substr($effectiveDate, 0, 7),
                    'cancelled' => true,
                    'cancelled_staff_ids' => $cancelled['staff_ids'],
                    'restored_entries' => $cancelled['restored_entries'],
                ];
            }

            $sourceEnd = $source ? $this->setSlotAssignment(
                (int) $sourceStaffId, $effectiveDate, null, 'Vacant', 'Vacant rota position', true, (int) $actor['id']
            ) : null;
            $occupantUserId = $source ? ($source['user_id'] === null ? null : (int) $source['user_id']) : (int) $accountId;
            $targetEnd = $this->setSlotAssignment(
                $targetStaffId,
                $effectiveDate,
                $occupantUserId,
                $personName,
                $source ? (string) $source['team_label'] : 'ERC team',
                false,
                (int) $actor['id']
            );

            if ($occupantUserId !== null) {
                // After vacating the source segment, check the entire new
                // period, including later scheduled returns to that old line.
                $overlap = $this->db->prepare(
                    'SELECT rsa.id FROM rota_staff_assignments rsa
                     JOIN rota_staff rs ON rs.id = rsa.staff_id AND rs.active = 1
                     WHERE rsa.user_id = ? AND rsa.staff_id <> ? AND rsa.is_vacant = 0
                       AND (rsa.ends_on IS NULL OR rsa.ends_on >= ?)'
                    . ($targetEnd === null ? '' : ' AND rsa.starts_on <= ?') . ' LIMIT 1 FOR UPDATE'
                );
                $overlap->execute($targetEnd === null
                    ? [$occupantUserId, $targetStaffId, $effectiveDate]
                    : [$occupantUserId, $targetStaffId, $effectiveDate, $targetEnd]);
                if ($overlap->fetchColumn() !== false) throw new InvalidArgumentException('This account is already scheduled on another rota position during this period. Choose a different start date or resolve that scheduled position first.');
            }
            if (!$source) {
                // Dated assignments are authoritative. Release a cached link
                // on a removed or not-yet-started line before rebuilding the
                // current links below; all historical/future owners remain.
                $this->db->prepare('UPDATE rota_staff SET user_id = NULL WHERE user_id = ? AND id <> ?')
                    ->execute([$accountId, $targetStaffId]);
            }
            $sourceConverted = $source
                ? $this->convertEntriesToVacancy((int) $sourceStaffId, $effectiveDate, $sourceEnd, $actor)
                : 0;
            $targetConverted = $makeLive
                ? $this->convertEntriesToLive($targetStaffId, $effectiveDate, $targetEnd, (int) $actor['id'])
                : 0;
            $this->syncCurrentStaffAssignments();
            $this->audit(
                'position_filled',
                $targetStaffId,
                null,
                sprintf(
                    $source ? '%s moved into vacant position from %s%s' : '%s account linked to vacant rota position from %s%s',
                    $personName,
                    (new DateTimeImmutable($effectiveDate, $this->timezone))->format('j M Y'),
                    $makeLive ? ' and vacancy shifts made live' : ''
                ),
                $actor
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return [
            'target_staff_id' => $targetStaffId,
            'source_staff_id' => $sourceStaffId === null ? null : (int) $sourceStaffId,
            'linked_staff_id' => $targetStaffId,
            'account_user_id' => $accountId,
            'account_added' => !$source,
            'person' => $personName,
            'effective_date' => $effectiveDate,
            'effective_month' => substr($effectiveDate, 0, 7),
            'made_live' => $makeLive,
            'source_entries_vacated' => $sourceConverted,
            'target_entries_activated' => $targetConverted,
            'cancelled' => false,
        ];
    }

    public function cancelPositionChange(int $staffId, array $payload, array $actor): array
    {
        if (empty($actor['can_edit_rota'])) {
            throw new InvalidArgumentException('You do not have permission to edit the rota.');
        }
        $effectiveDate = $this->effectivePositionDate(
            (string) ($payload['effective_date'] ?? ''),
            (string) ($payload['effective_month'] ?? '')
        );

        $this->db->beginTransaction();
        try {
            $this->repairActiveStaffAssignmentTimelines();
            $cancelled = $this->cancelPositionChangeInternal(
                $staffId,
                $effectiveDate,
                $actor
            );
            $this->syncCurrentStaffAssignments();
            $this->audit(
                'position_change_cancelled',
                $staffId,
                $effectiveDate,
                sprintf(
                    '%s position move from %s cancelled',
                    $cancelled['person'],
                    (new DateTimeImmutable($effectiveDate, $this->timezone))->format('j M Y')
                ),
                $actor
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return [
            'staff_id' => $staffId,
            'person' => $cancelled['person'],
            'effective_date' => $effectiveDate,
            'effective_month' => substr($effectiveDate, 0, 7),
            'cancelled' => true,
            'cancelled_staff_ids' => $cancelled['staff_ids'],
            'restored_entries' => $cancelled['restored_entries'],
        ];
    }

    public function reorderStaff(array $ids, array $actor): void
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            throw new InvalidArgumentException('No team members were supplied.');
        }
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('UPDATE rota_staff SET display_order = ? WHERE id = ? AND active = 1');
            foreach ($cleanIds as $index => $id) {
                $statement->execute([($index + 1) * 10, $id]);
            }
            $this->audit('staff_reordered', null, null, 'Rota team order changed', $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            $this->db->rollBack();
            throw $throwable;
        }
    }

    public function team(): array
    {
        $this->seedStaffFromUsers();
        $accounts = $this->db->query(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position, active,
                    EXISTS (
                        SELECT 1 FROM rota_staff linked_staff
                        WHERE linked_staff.user_id = users.id AND linked_staff.active = 1
                    ) AS on_rota,
                    DATE_FORMAT(last_login_at, '%Y-%m-%dT%H:%i:%sZ') AS last_login_at
             FROM users ORDER BY active DESC, FIELD(position, 'Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'), display_name"
        )->fetchAll();
        foreach ($accounts as &$account) {
            $account['id'] = (int) $account['id'];
            $account['active'] = (bool) $account['active'];
            $account['on_rota'] = (bool) $account['on_rota'];
        }
        unset($account);
        return $accounts;
    }

    public function recentChanges(array $viewer, int $limit = 8): array
    {
        $canSeeAll = ($viewer['position'] ?? '') === 'Administrator' || !empty($viewer['can_edit_rota']);
        $sql = 'SELECT ral.action, ral.summary, ral.actor_username,
                       DATE_FORMAT(ral.shift_date, "%Y-%m-%d") AS shift_date,
                       DATE_FORMAT(ral.created_at, "%Y-%m-%dT%H:%i:%sZ") AS created_at
                FROM rota_audit_log ral
                WHERE ral.action NOT LIKE "private_note_%"';
        if (in_array('event_calendar', $viewer['disabled_modules'] ?? [], true)) {
            $sql .= ' AND ral.action <> "calendar_event_updated"';
        }
        if (!$canSeeAll) {
            // A rota position can have different occupants over time. Match a
            // dated edit to its occupant on that date; for undated team edits,
            // only use the occupant at the time of the edit. Global edits have
            // no staff_id and therefore cannot appear in a personal trail.
            $sql .= ' AND EXISTS (
                SELECT 1 FROM rota_staff_assignments rsa
                WHERE rsa.staff_id = ral.staff_id AND rsa.user_id = ?
                  AND rsa.starts_on <= COALESCE(ral.shift_date, DATE(ral.created_at))
                  AND (rsa.ends_on IS NULL OR rsa.ends_on >= COALESCE(ral.shift_date, DATE(ral.created_at)))
            )';
        }
        $sql .= ' ORDER BY ral.created_at DESC, ral.id DESC LIMIT ?';
        $statement = $this->db->prepare($sql);
        $parameter = 1;
        if (!$canSeeAll) {
            $statement->bindValue($parameter++, (int) $viewer['id'], PDO::PARAM_INT);
        }
        $statement->bindValue($parameter, max(1, min(50, $limit)), PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll();
    }

    public function todaysShifts(): array
    {
        $this->seedStaffFromUsers();
        $today = (new DateTimeImmutable('today', $this->timezone))->format('Y-m-d');
        $statement = $this->db->prepare(
            "SELECT rsa.user_id, rsa.display_name, rsa.team_label, COALESCE(u.initials, '') AS initials,
                     COALESCE(u.avatar_colour, '') AS avatar_colour,
                     re.display_code, st.name AS shift_name,
                     st.color, st.text_color, re.confirmed
             FROM rota_staff rs
             JOIN rota_staff_assignments rsa ON rsa.id = (
                 SELECT rsa_current.id
                 FROM rota_staff_assignments rsa_current
                 WHERE rsa_current.staff_id = rs.id
                   AND rsa_current.starts_on <= ?
                   AND (rsa_current.ends_on IS NULL OR rsa_current.ends_on >= ?)
                 ORDER BY rsa_current.starts_on DESC, rsa_current.id DESC
                 LIMIT 1
             )
             LEFT JOIN users u ON u.id = rsa.user_id
             LEFT JOIN rota_entries re ON re.staff_id = rs.id AND re.shift_date = ?
             LEFT JOIN rota_shift_types st ON st.id = re.shift_type_id
             WHERE rs.active = 1 AND (rs.is_temporary = 0 OR ? = 1)
               AND rsa.is_vacant = 0 AND re.id IS NOT NULL
               AND st.rota_effect <> 'vacancy'
             ORDER BY rs.is_temporary, rs.display_order, rsa.display_name"
        );
        $statement->execute([$today, $today, $today, (int) $this->temporaryStaffEnabled]);
        $shifts = $statement->fetchAll();
        foreach ($shifts as &$shift) {
            $shift['confirmed'] = (bool) $shift['confirmed'];
        }
        unset($shift);
        return $shifts;
    }

    /** Accounts with a current or upcoming Rota assignment. */
    public function linkedAccountsFrom(string $date): array
    {
        $statement = $this->db->prepare(
            "SELECT DISTINCT u.id, u.display_name
             FROM rota_staff_assignments a
             JOIN rota_staff rs ON rs.id = a.staff_id AND rs.active = 1 AND rs.merged_into_staff_id IS NULL
             JOIN users u ON u.id = a.user_id AND u.active = 1 AND u.position <> 'Observer'
             WHERE a.is_vacant = 0 AND (a.ends_on IS NULL OR a.ends_on >= ?)
               AND (rs.is_temporary = 0 OR ? = 1)
             ORDER BY u.display_name, u.id"
        );
        $statement->execute([$date, (int) $this->temporaryStaffEnabled]);
        return $statement->fetchAll();
    }

    /** Working slots for linked accounts, using the occupant on the shift date. */
    public function workingShiftsOn(string $date, ?int $userId = null, ?int $staffId = null, bool $lock = false): array
    {
        if (!$lock) {
            return $this->workingShiftsBetween($date, $date, $userId, $staffId);
        }
        $lock = $lock && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $locking = $lock ? ' FOR UPDATE' : '';
        $account = $this->db->prepare(
            'SELECT u.id, es.shift_code AS employee_shift_code
             FROM users u LEFT JOIN hub_employee_shifts es ON es.user_id = u.id
             WHERE u.id = ? AND u.active = 1' . $locking
        );
        $shifts = [];
        foreach ($this->workingEntries($date, $date, $staffId, $locking) as $row) {
            $occupant = $this->assignmentForSlot((int) $row['staff_id'], $date, $lock);
            if (!$occupant || $occupant['is_vacant'] || $occupant['user_id'] === null
                || ($userId !== null && $occupant['user_id'] !== $userId)) {
                continue;
            }
            $account->execute([$occupant['user_id']]);
            $profile = $account->fetch();
            if (!$profile) {
                continue;
            }
            $shifts[] = $this->linkedWorkingShift($row, $occupant + $profile);
        }
        return $shifts;
    }

    /** Read a date range in two queries without loading or initialising a Rota month. */
    public function workingShiftsBetween(string $start, string $end, ?int $userId = null, ?int $staffId = null): array
    {
        $entries = $this->workingEntries($start, $end, $staffId);
        if (!$entries) {
            return [];
        }
        $statement = $this->db->prepare(
            'SELECT a.staff_id, a.user_id, a.display_name, a.is_vacant, a.starts_on, a.ends_on, u.active AS account_active,
                    es.shift_code AS employee_shift_code
             FROM rota_staff_assignments a LEFT JOIN users u ON u.id = a.user_id
             LEFT JOIN hub_employee_shifts es ON es.user_id = a.user_id
             WHERE a.starts_on <= ? AND (a.ends_on IS NULL OR a.ends_on >= ?)
             ORDER BY a.staff_id, a.starts_on DESC, a.id DESC'
        );
        $statement->execute([$end, $start]);
        $assignments = [];
        foreach ($statement->fetchAll() as $assignment) {
            $assignments[$assignment['staff_id']][] = $assignment;
        }
        $shifts = [];
        foreach ($entries as $entry) {
            $date = $entry['shift_date'];
            foreach ($assignments[$entry['staff_id']] ?? [] as $occupant) {
                if ($occupant['starts_on'] > $date || ($occupant['ends_on'] !== null && $occupant['ends_on'] < $date)) {
                    continue;
                }
                // Match assignmentForSlot: the latest dated occupant wins even
                // when that occupant is vacant, unlinked or inactive.
                if (!$occupant['is_vacant'] && (int) $occupant['account_active'] === 1
                    && ($userId === null || (int) $occupant['user_id'] === $userId)) {
                    $shifts[] = $this->linkedWorkingShift($entry, $occupant);
                }
                break;
            }
        }
        return $shifts;
    }

    private function workingEntries(string $start, string $end, ?int $staffId, string $locking = ''): array
    {
        $staffFilter = $staffId === null ? '' : ' AND re.staff_id = ?';
        $statement = $this->db->prepare(
            "SELECT re.staff_id, re.shift_date, re.display_code AS shift_code, re.shift_type_id, re.work_shift_type,
                    st.code AS shift_type_code, st.name AS shift_name, st.rota_effect,
                    st.color AS shift_color, st.text_color AS shift_text_color
             FROM rota_entries re
             JOIN rota_shift_types st ON st.id = re.shift_type_id
             JOIN rota_staff rs ON rs.id = re.staff_id AND rs.active = 1 AND rs.merged_into_staff_id IS NULL
             WHERE re.shift_date BETWEEN ? AND ? AND st.rota_effect IN ('day', 'night') AND (rs.is_temporary = 0 OR ? = 1)
             $staffFilter
             ORDER BY re.shift_date, rs.display_order, re.staff_id" . $locking
        );
        $parameters = [$start, $end, (int) $this->temporaryStaffEnabled];
        if ($staffId !== null) {
            $parameters[] = $staffId;
        }
        $statement->execute($parameters);
        return $statement->fetchAll();
    }

    private function linkedWorkingShift(array $entry, array $occupant): array
    {
        $workShiftType = null;
        if ($entry['rota_effect'] === 'day') {
            $defaultType = $occupant['employee_shift_code'] === 'office' ? 'office' : 'shift';
            $workShiftType = $entry['work_shift_type'] ?? $defaultType;
        }
        return array_replace($entry, [
            'staff_id' => (int) $entry['staff_id'],
            'shift_type_id' => (int) $entry['shift_type_id'],
            'work_shift_type' => $workShiftType,
            'assignee_user_id' => (int) $occupant['user_id'],
            'assignee_name' => $occupant['display_name'],
        ]);
    }

    private function assertPrivateNoteAccess(int $staffId, string $date, array $actor): array
    {
        if (empty($actor['id']) || ($actor['position'] ?? '') === 'Observer') {
            throw new InvalidArgumentException('Private notes are not available to this account.');
        }
        $statement = $this->db->prepare(
            'SELECT rs.id, rs.is_temporary,
                    COALESCE(rsa.display_name, rs.display_name) AS display_name,
                    rsa.user_id AS occupant_user_id
             FROM rota_staff rs
             LEFT JOIN rota_staff_assignments rsa ON rsa.id = (
                 SELECT current_assignment.id FROM rota_staff_assignments current_assignment
                 WHERE current_assignment.staff_id = rs.id
                   AND current_assignment.starts_on <= ?
                   AND (current_assignment.ends_on IS NULL OR current_assignment.ends_on >= ?)
                 ORDER BY current_assignment.starts_on DESC, current_assignment.id DESC LIMIT 1
             )
             WHERE rs.id = ? AND rs.active = 1'
        );
        $statement->execute([$date, $date, $staffId]);
        $person = $statement->fetch();
        if (!$person) {
            throw new InvalidArgumentException('That rota position is no longer available.');
        }
        if ((bool) $person['is_temporary'] && !$this->temporaryStaffEnabled) {
            throw new InvalidArgumentException('Temporary rota staff are disabled in Site Settings.');
        }
        if (!$this->assignmentForSlot($staffId, $date)) {
            throw new InvalidArgumentException('This rota position is not active on that date.');
        }
        $isRotaManager = !empty($actor['can_edit_rota']);
        $isOwnPosition = $person['occupant_user_id'] !== null
            && (int) $person['occupant_user_id'] === (int) ($actor['id'] ?? 0);
        if (!$isRotaManager && !$isOwnPosition) {
            throw new InvalidArgumentException('Private notes are available only to the person on this rota position and rota managers.');
        }
        return $person;
    }

    private function seedStaffFromUsers(): void
    {
        // Seed a fresh installation once. Newly created accounts should be
        // placed on the rota explicitly, with a chosen position start date.
        if ($this->db->query('SELECT id FROM rota_staff LIMIT 1')->fetchColumn() === false) {
            $this->db->exec(
                "INSERT IGNORE INTO rota_staff (user_id, display_name, team_label, display_order)
                 SELECT id, display_name, 'ERC team', CAST(id AS SIGNED) * 10
                 FROM users WHERE active = 1 AND position <> 'Observer'"
            );
        }
        $this->ensureStaffAssignments();
        $this->repairActiveStaffAssignmentTimelines();
        $this->syncCurrentStaffAssignments();
    }

    private function ensureStaffAssignments(): void
    {
        // Temporary identities appear on the rota only for their explicit cover periods.
        $startsOn = (new DateTimeImmutable('first day of this month', $this->timezone))->format('Y-m-d');
        $statement = $this->db->prepare(
            "INSERT INTO rota_staff_assignments
                (staff_id, user_id, display_name, team_label, is_vacant, starts_on)
             SELECT rs.id,
                    CASE
                        WHEN UPPER(TRIM(rs.display_name)) IN ('XX', 'VACANT', 'POSITION TO FILL')
                          OR LOWER(TRIM(rs.display_name)) LIKE '%position to fill%'
                        THEN NULL ELSE rs.user_id
                    END,
                    CASE
                        WHEN UPPER(TRIM(rs.display_name)) IN ('XX', 'VACANT', 'POSITION TO FILL')
                          OR LOWER(TRIM(rs.display_name)) LIKE '%position to fill%'
                        THEN 'Vacant' ELSE rs.display_name
                    END,
                    CASE
                        WHEN UPPER(TRIM(rs.display_name)) IN ('XX', 'VACANT', 'POSITION TO FILL')
                          OR LOWER(TRIM(rs.display_name)) LIKE '%position to fill%'
                        THEN 'Vacant rota position' ELSE rs.team_label
                    END,
                    CASE
                        WHEN UPPER(TRIM(rs.display_name)) IN ('XX', 'VACANT', 'POSITION TO FILL')
                          OR LOWER(TRIM(rs.display_name)) LIKE '%position to fill%'
                        THEN 1 ELSE 0
                    END,
                    ?
             FROM rota_staff rs
             WHERE rs.is_temporary = 0 AND rs.merged_into_staff_id IS NULL AND NOT EXISTS (
                 SELECT 1 FROM rota_staff_assignments rsa WHERE rsa.staff_id = rs.id
             )"
        );
        $statement->execute([$startsOn]);
    }

    /**
     * A rota position is a continuous line once it has been created. Effective
     * dated assignments describe who occupies that line; they are not a way of
     * switching the line itself off. Keep those segments contiguous so a
     * partially edited SQL record cannot leave the manager with a misleading
     * "Position not active" gap.
     */
    private function repairActiveStaffAssignmentTimelines(): void
    {
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }

        try {
            $staffIds = $this->db->query(
                'SELECT id FROM rota_staff WHERE active = 1 AND is_temporary = 0 ORDER BY id FOR UPDATE'
            )->fetchAll(PDO::FETCH_COLUMN);
            $select = $this->db->prepare(
                'SELECT id, DATE_FORMAT(starts_on, "%Y-%m-%d") AS starts_on,
                        DATE_FORMAT(ends_on, "%Y-%m-%d") AS ends_on
                 FROM rota_staff_assignments
                 WHERE staff_id = ?
                 ORDER BY starts_on, id
                 FOR UPDATE'
            );
            $delete = $this->db->prepare('DELETE FROM rota_staff_assignments WHERE id = ?');
            $update = $this->db->prepare('UPDATE rota_staff_assignments SET ends_on = ? WHERE id = ?');

            foreach ($staffIds as $staffId) {
                $select->execute([(int) $staffId]);
                $byStartDate = [];
                foreach ($select->fetchAll() as $assignment) {
                    $assignment['id'] = (int) $assignment['id'];
                    $startsOn = (string) $assignment['starts_on'];
                    if (isset($byStartDate[$startsOn])) {
                        // Runtime lookups already prefer the newest same-day
                        // row. Retain that same row and remove the unreachable
                        // duplicate left by a manual repair or interrupted edit.
                        $delete->execute([(int) $byStartDate[$startsOn]['id']]);
                    }
                    $byStartDate[$startsOn] = $assignment;
                }

                if ($byStartDate === []) {
                    continue;
                }
                ksort($byStartDate);
                $assignments = array_values($byStartDate);
                $lastIndex = count($assignments) - 1;
                foreach ($assignments as $index => $assignment) {
                    $expectedEnd = $index === $lastIndex
                        ? null
                        : (new DateTimeImmutable((string) $assignments[$index + 1]['starts_on'], $this->timezone))
                            ->sub(new DateInterval('P1D'))
                            ->format('Y-m-d');
                    $actualEnd = $assignment['ends_on'] === null ? null : (string) $assignment['ends_on'];
                    if ($actualEnd !== $expectedEnd) {
                        $update->execute([$expectedEnd, (int) $assignment['id']]);
                    }
                }
            }

            if ($ownsTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $throwable) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    private function syncCurrentStaffAssignments(): void
    {
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            $today = (new DateTimeImmutable('today', $this->timezone))->format('Y-m-d');
            $statement = $this->db->prepare(
                "SELECT rs.id, rs.user_id AS current_user_id, rs.display_name AS current_name,
                        rs.team_label AS current_team_label, rsa.user_id AS desired_user_id,
                        rsa.display_name AS desired_name, rsa.team_label AS desired_team_label
                 FROM rota_staff rs
                 JOIN rota_staff_assignments rsa ON rsa.id = (
                     SELECT rsa_current.id
                     FROM rota_staff_assignments rsa_current
                     WHERE rsa_current.staff_id = rs.id
                       AND rsa_current.starts_on <= ?
                       AND (rsa_current.ends_on IS NULL OR rsa_current.ends_on >= ?)
                     ORDER BY rsa_current.starts_on DESC, rsa_current.id DESC
                     LIMIT 1
                 )
                 WHERE rs.active = 1 AND rs.is_temporary = 0
                 FOR UPDATE"
            );
            $statement->execute([$today, $today]);
            $changes = [];
            foreach ($statement->fetchAll() as $row) {
                $currentUserId = $row['current_user_id'] === null ? null : (int) $row['current_user_id'];
                $desiredUserId = $row['desired_user_id'] === null ? null : (int) $row['desired_user_id'];
                if (
                    $currentUserId !== $desiredUserId
                    || (string) $row['current_name'] !== (string) $row['desired_name']
                    || (string) $row['current_team_label'] !== (string) $row['desired_team_label']
                ) {
                    $changes[] = [
                        'id' => (int) $row['id'],
                        'user_id' => $desiredUserId,
                        'display_name' => (string) $row['desired_name'],
                        'team_label' => (string) $row['desired_team_label'],
                    ];
                }
            }

            if ($changes !== []) {
                $ids = array_column($changes, 'id');
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $releaseUsers = $this->db->prepare("UPDATE rota_staff SET user_id = NULL WHERE id IN ($placeholders)");
                $releaseUsers->execute($ids);
                $update = $this->db->prepare(
                    'UPDATE rota_staff SET user_id = ?, display_name = ?, team_label = ? WHERE id = ?'
                );
                foreach ($changes as $change) {
                    $update->execute([
                        $change['user_id'],
                        $change['display_name'],
                        $change['team_label'],
                        $change['id'],
                    ]);
                }
            }
            if ($ownsTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $throwable) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    private function assignmentForSlot(int $staffId, string $date, bool $lock = false): array|false
    {
        $statement = $this->db->prepare(
            'SELECT id, staff_id, user_id, display_name, team_label, is_vacant,
                    DATE_FORMAT(starts_on, "%Y-%m-%d") AS starts_on,
                    DATE_FORMAT(ends_on, "%Y-%m-%d") AS ends_on
             FROM rota_staff_assignments
             WHERE staff_id = ? AND starts_on <= ? AND (ends_on IS NULL OR ends_on >= ?)
             ORDER BY starts_on DESC, id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute([$staffId, $date, $date]);
        $assignment = $statement->fetch();
        if (!$assignment) {
            return false;
        }
        $assignment['id'] = (int) $assignment['id'];
        $assignment['staff_id'] = (int) $assignment['staff_id'];
        $assignment['user_id'] = $assignment['user_id'] === null ? null : (int) $assignment['user_id'];
        $assignment['is_vacant'] = (bool) $assignment['is_vacant'];
        return $assignment;
    }

    private function assignmentByIdForSlot(int $staffId, int $assignmentId, bool $lock = false): array|false
    {
        $statement = $this->db->prepare(
            'SELECT id, staff_id, user_id, display_name, team_label, is_vacant,
                    DATE_FORMAT(starts_on, "%Y-%m-%d") AS starts_on,
                    DATE_FORMAT(ends_on, "%Y-%m-%d") AS ends_on
             FROM rota_staff_assignments
             WHERE id = ? AND staff_id = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute([$assignmentId, $staffId]);
        $assignment = $statement->fetch();
        if (!$assignment) {
            return false;
        }
        $assignment['id'] = (int) $assignment['id'];
        $assignment['staff_id'] = (int) $assignment['staff_id'];
        $assignment['user_id'] = $assignment['user_id'] === null ? null : (int) $assignment['user_id'];
        $assignment['is_vacant'] = (bool) $assignment['is_vacant'];
        return $assignment;
    }

    /**
     * Follow one occupant across effective-dated position moves. A move closes
     * one occupied segment the day before the matching destination segment
     * begins, so an account link can travel with the person without rewriting
     * either rota line's historical position.
     *
     * @return array<int, array<string, mixed>>
     */
    private function occupantAssignmentChain(array $seed): array
    {
        $statement = $this->db->prepare(
            'SELECT rsa.id, rsa.staff_id, rsa.user_id, rsa.display_name, rsa.team_label, rsa.is_vacant,
                    DATE_FORMAT(rsa.starts_on, "%Y-%m-%d") AS starts_on,
                    DATE_FORMAT(rsa.ends_on, "%Y-%m-%d") AS ends_on
             FROM rota_staff_assignments rsa
             JOIN rota_staff rs ON rs.id = rsa.staff_id AND rs.is_temporary = 0
             WHERE rsa.is_vacant = 0 AND rsa.display_name = ? AND rsa.team_label = ?
             ORDER BY rsa.starts_on, rsa.id FOR UPDATE'
        );
        $statement->execute([(string) $seed['display_name'], (string) $seed['team_label']]);
        $candidates = [];
        foreach ($statement->fetchAll() as $candidate) {
            $candidate['id'] = (int) $candidate['id'];
            $candidate['staff_id'] = (int) $candidate['staff_id'];
            $candidate['user_id'] = $candidate['user_id'] === null ? null : (int) $candidate['user_id'];
            $candidate['is_vacant'] = (bool) $candidate['is_vacant'];
            $candidates[$candidate['id']] = $candidate;
        }

        $chain = [(int) $seed['id'] => $candidates[(int) $seed['id']] ?? $seed];
        do {
            $added = false;
            foreach ($candidates as $candidateId => $candidate) {
                if (isset($chain[$candidateId])) {
                    continue;
                }
                foreach ($chain as $linked) {
                    if ($this->assignmentsAreAdjacent($candidate, $linked)) {
                        $chain[$candidateId] = $candidate;
                        $added = true;
                        break;
                    }
                }
            }
        } while ($added);

        uasort(
            $chain,
            static fn (array $left, array $right): int =>
                [$left['starts_on'], $left['id']] <=> [$right['starts_on'], $right['id']]
        );
        return array_values($chain);
    }

    private function assignmentsAreAdjacent(array $left, array $right): bool
    {
        foreach ([[$left, $right], [$right, $left]] as [$before, $after]) {
            if ($before['ends_on'] === null || $before['ends_on'] === '') {
                continue;
            }
            $nextDay = (new DateTimeImmutable((string) $before['ends_on'], $this->timezone))
                ->add(new DateInterval('P1D'))
                ->format('Y-m-d');
            if ($nextDay === (string) $after['starts_on']) {
                return true;
            }
        }
        return false;
    }

    private function assignmentStartingOn(int $staffId, string $date, bool $lock = false): array|false
    {
        $statement = $this->db->prepare(
            'SELECT id, staff_id, user_id, display_name, team_label, is_vacant,
                    DATE_FORMAT(starts_on, "%Y-%m-%d") AS starts_on,
                    DATE_FORMAT(ends_on, "%Y-%m-%d") AS ends_on
             FROM rota_staff_assignments
             WHERE staff_id = ? AND starts_on = ?
             ORDER BY id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute([$staffId, $date]);
        return $this->normaliseAssignmentRow($statement->fetch());
    }

    private function assignmentImmediatelyBefore(int $staffId, string $date, bool $lock = false): array|false
    {
        $statement = $this->db->prepare(
            'SELECT id, staff_id, user_id, display_name, team_label, is_vacant,
                    DATE_FORMAT(starts_on, "%Y-%m-%d") AS starts_on,
                    DATE_FORMAT(ends_on, "%Y-%m-%d") AS ends_on
             FROM rota_staff_assignments
             WHERE staff_id = ? AND starts_on < ?
             ORDER BY starts_on DESC, id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute([$staffId, $date]);
        return $this->normaliseAssignmentRow($statement->fetch());
    }

    /** @return array{previous: array<string, mixed>, current: array<string, mixed>}|false */
    private function positionTransitionForSlot(int $staffId, string $date, bool $lock = false): array|false
    {
        $current = $this->assignmentStartingOn($staffId, $date, $lock);
        $previous = $this->assignmentImmediatelyBefore($staffId, $date, $lock);
        if (!$current || !$previous) {
            return false;
        }
        return ['previous' => $previous, 'current' => $current];
    }

    private function normaliseAssignmentRow(array|false $assignment): array|false
    {
        if (!$assignment) {
            return false;
        }
        $assignment['id'] = (int) $assignment['id'];
        $assignment['staff_id'] = (int) $assignment['staff_id'];
        $assignment['user_id'] = $assignment['user_id'] === null ? null : (int) $assignment['user_id'];
        $assignment['is_vacant'] = (bool) $assignment['is_vacant'];
        return $assignment;
    }

    private function assignmentsHaveSameOccupant(array $left, array $right): bool
    {
        if ((bool) $left['is_vacant'] || (bool) $right['is_vacant']) {
            return false;
        }
        if ($left['user_id'] !== null && $right['user_id'] !== null) {
            return (int) $left['user_id'] === (int) $right['user_id'];
        }
        return mb_strtolower(trim((string) $left['display_name']))
                === mb_strtolower(trim((string) $right['display_name']))
            && mb_strtolower(trim((string) $left['team_label']))
                === mb_strtolower(trim((string) $right['team_label']));
    }

    private function positionTransitionsAreCounterparts(array $left, array $right): bool
    {
        $leftPreviousVacant = (bool) $left['previous']['is_vacant'];
        $leftCurrentVacant = (bool) $left['current']['is_vacant'];
        $rightPreviousVacant = (bool) $right['previous']['is_vacant'];
        $rightCurrentVacant = (bool) $right['current']['is_vacant'];

        if (!$leftPreviousVacant && $leftCurrentVacant && $rightPreviousVacant && !$rightCurrentVacant) {
            return $this->assignmentsHaveSameOccupant($left['previous'], $right['current']);
        }
        if ($leftPreviousVacant && !$leftCurrentVacant && !$rightPreviousVacant && $rightCurrentVacant) {
            return $this->assignmentsHaveSameOccupant($left['current'], $right['previous']);
        }
        return false;
    }

    private function isInversePositionMove(array $source, array $target, string $effectiveDate): bool
    {
        if ((string) $source['starts_on'] !== $effectiveDate || (string) $target['starts_on'] !== $effectiveDate) {
            return false;
        }
        $sourceTransition = $this->positionTransitionForSlot((int) $source['staff_id'], $effectiveDate, true);
        $targetTransition = $this->positionTransitionForSlot((int) $target['staff_id'], $effectiveDate, true);
        return $sourceTransition !== false
            && $targetTransition !== false
            && $this->positionTransitionsAreCounterparts($sourceTransition, $targetTransition);
    }

    /**
     * Remove one effective-date boundary and, when it is one half of a move,
     * remove the matching boundary on the other rota line too.
     *
     * @return array{person: string, staff_ids: list<int>, restored_entries: int}
     */
    private function cancelPositionChangeInternal(int $staffId, string $date, array $actor): array
    {
        $actorId = (int) $actor['id'];
        $primary = $this->positionTransitionForSlot($staffId, $date, true);
        if (!$primary || (bool) $primary['previous']['is_vacant'] === (bool) $primary['current']['is_vacant']) {
            throw new InvalidArgumentException('There is no position move to cancel on that date.');
        }

        $transitions = [$staffId => $primary];
        $candidateStatement = $this->db->prepare(
            'SELECT DISTINCT rsa.staff_id
             FROM rota_staff_assignments rsa
             JOIN rota_staff rs ON rs.id = rsa.staff_id AND rs.active = 1
             WHERE rsa.starts_on = ? AND rsa.staff_id <> ?
             ORDER BY rsa.staff_id'
        );
        $candidateStatement->execute([$date, $staffId]);
        foreach ($candidateStatement->fetchAll(PDO::FETCH_COLUMN) as $candidateStaffId) {
            $candidate = $this->positionTransitionForSlot((int) $candidateStaffId, $date, true);
            if ($candidate && $this->positionTransitionsAreCounterparts($primary, $candidate)) {
                $transitions[(int) $candidateStaffId] = $candidate;
                break;
            }
        }

        $occupied = (bool) $primary['previous']['is_vacant']
            ? $primary['current']
            : $primary['previous'];
        $person = (string) $occupied['display_name'];
        $delete = $this->db->prepare('DELETE FROM rota_staff_assignments WHERE id = ?');
        $restorePrevious = $this->db->prepare(
            'UPDATE rota_staff_assignments SET ends_on = ?, changed_by_user_id = ? WHERE id = ?'
        );
        $restoredEntries = 0;
        $staffIds = array_keys($transitions);
        sort($staffIds, SORT_NUMERIC);
        foreach ($staffIds as $transitionStaffId) {
            $transition = $transitions[$transitionStaffId];
            $segmentEnd = $transition['current']['ends_on'] === null
                ? null
                : (string) $transition['current']['ends_on'];
            $delete->execute([(int) $transition['current']['id']]);
            $restorePrevious->execute([
                $segmentEnd,
                $actorId,
                (int) $transition['previous']['id'],
            ]);
            $restoredEntries += (bool) $transition['previous']['is_vacant']
                ? $this->convertEntriesToVacancy((int) $transitionStaffId, $date, $segmentEnd, $actor)
                : $this->convertEntriesToLive((int) $transitionStaffId, $date, $segmentEnd, $actorId);
        }

        return [
            'person' => $person,
            'staff_ids' => array_map('intval', $staffIds),
            'restored_entries' => $restoredEntries,
        ];
    }

    private function setSlotAssignment(
        int $staffId,
        string $effectiveDate,
        ?int $userId,
        string $displayName,
        string $teamLabel,
        bool $vacant,
        int $actorId
    ): ?string {
        $current = $this->assignmentForSlot($staffId, $effectiveDate, true);
        $nextStatement = $this->db->prepare(
            'SELECT DATE_FORMAT(starts_on, "%Y-%m-%d")
             FROM rota_staff_assignments
             WHERE staff_id = ? AND starts_on > ?
             ORDER BY starts_on, id LIMIT 1 FOR UPDATE'
        );
        $nextStatement->execute([$staffId, $effectiveDate]);
        $nextStart = $nextStatement->fetchColumn();
        $segmentEnd = $nextStart === false
            ? null
            : (new DateTimeImmutable((string) $nextStart, $this->timezone))->sub(new DateInterval('P1D'))->format('Y-m-d');
        $displayName = mb_substr(trim($displayName), 0, 255);
        $teamLabel = mb_substr(trim($teamLabel) ?: 'ERC team', 0, 100);
        $userId = $vacant ? null : $userId;

        if ($current && $current['starts_on'] === $effectiveDate) {
            $update = $this->db->prepare(
                'UPDATE rota_staff_assignments
                 SET user_id = ?, display_name = ?, team_label = ?, is_vacant = ?, ends_on = ?, changed_by_user_id = ?
                 WHERE id = ?'
            );
            $update->execute([$userId, $displayName, $teamLabel, $vacant ? 1 : 0, $segmentEnd, $actorId, $current['id']]);
            return $segmentEnd;
        }

        if ($current) {
            $previousEnd = (new DateTimeImmutable($effectiveDate, $this->timezone))
                ->sub(new DateInterval('P1D'))
                ->format('Y-m-d');
            $close = $this->db->prepare('UPDATE rota_staff_assignments SET ends_on = ? WHERE id = ?');
            $close->execute([$previousEnd, $current['id']]);
        }
        $insert = $this->db->prepare(
            'INSERT INTO rota_staff_assignments
                (staff_id, user_id, display_name, team_label, is_vacant, starts_on, ends_on, changed_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([$staffId, $userId, $displayName, $teamLabel, $vacant ? 1 : 0, $effectiveDate, $segmentEnd, $actorId]);
        return $segmentEnd;
    }

    private function effectivePositionDate(string $date, string $monthFallback = ''): string
    {
        $date = trim($date);
        if ($date !== '') {
            $normalised = $this->normaliseDate($date);
            if ($normalised === null) {
                throw new InvalidArgumentException('Choose a valid effective date.');
            }
            // Reuse the supported rota range validation for exact dates too.
            $this->normaliseMonth(substr($normalised, 0, 7));
            $effective = new DateTimeImmutable($normalised, $this->timezone);
        } else {
            // Keep accepting the old month field while any already-open page is
            // refreshed during deployment.
            $month = trim($monthFallback) ?: (new DateTimeImmutable('now', $this->timezone))->format('Y-m');
            $effective = $this->normaliseMonth($month);
        }
        return $effective->format('Y-m-d');
    }

    private function preferredShiftType(string $effect, string $preferredCode): array
    {
        $statement = $this->db->prepare(
            'SELECT id, code FROM rota_shift_types
             WHERE active = 1 AND rota_effect = ?
             ORDER BY (code = ?) DESC, sort_order, id LIMIT 1'
        );
        $statement->execute([$effect, $preferredCode]);
        $type = $statement->fetch();
        if (!$type) {
            throw new InvalidArgumentException(sprintf('Keep an active %s shift type before changing rota positions.', $effect));
        }
        return ['id' => (int) $type['id'], 'code' => (string) $type['code']];
    }

    private function unlinkSwapsMatching(string $where, array $parameters, array $actor): void
    {
        $select = $this->db->prepare(
            'SELECT re.id FROM rota_entries re JOIN rota_shift_swap_links swap ON swap.entry_id = re.id
             WHERE ' . $where . ' ORDER BY re.id FOR UPDATE'
        );
        $select->execute($parameters);
        foreach ($select->fetchAll(PDO::FETCH_COLUMN) as $id) $this->shiftSwaps->unlinkEntry((int) $id, $actor);
    }

    private function convertEntriesToVacancy(int $staffId, string $start, ?string $end, array $actor): int
    {
        $where = 're.staff_id = ? AND re.shift_date >= ?';
        $parameters = [$staffId, $start];
        if ($end !== null) {
            $where .= ' AND re.shift_date <= ?';
            $parameters[] = $end;
        }
        $this->unlinkSwapsMatching($where, $parameters, $actor);
        $this->daysOwedLinks?->unlinkMatching($where, $parameters, $actor);
        $actorId = (int) $actor['id'];
        $dayVacancy = $this->preferredShiftType('vacancy', 'XX');
        try {
            $nightVacancy = $this->preferredShiftType('vacancy', 'XXN');
        } catch (InvalidArgumentException) {
            $nightVacancy = $dayVacancy;
        }
        return $this->rewriteEntries($staffId, $start, $end, 'day', null, $dayVacancy, $actorId)
            + $this->rewriteEntries($staffId, $start, $end, 'night', null, $nightVacancy, $actorId);
    }

    private function convertEntriesToLive(int $staffId, string $start, ?string $end, int $actorId): int
    {
        $dayType = $this->preferredShiftType('day', 'D');
        $nightType = $this->preferredShiftType('night', 'N');
        // XXN carries the night pattern even though its cell label is simply XX.
        $changed = $this->rewriteEntries($staffId, $start, $end, 'vacancy', 'XXN', $nightType, $actorId);
        return $changed + $this->rewriteEntries($staffId, $start, $end, 'vacancy', null, $dayType, $actorId);
    }

    private function rewriteEntries(
        int $staffId,
        string $start,
        ?string $end,
        string $fromEffect,
        ?string $fromCode,
        array $toType,
        int $actorId
    ): int {
        $sql = 'UPDATE rota_entries re
                JOIN rota_shift_types current_type ON current_type.id = re.shift_type_id
                SET re.shift_type_id = ?, re.display_code = ?, re.updated_by_user_id = ?
                WHERE re.staff_id = ? AND re.shift_date >= ? AND current_type.rota_effect = ?';
        $parameters = [
            $toType['id'],
            $toType['code'] === 'XXN' ? 'XX' : $toType['code'],
            $actorId,
            $staffId,
            $start,
            $fromEffect,
        ];
        if ($fromCode !== null) {
            $sql .= ' AND current_type.code = ?';
            $parameters[] = $fromCode;
        }
        if ($end !== null) {
            $sql .= ' AND re.shift_date <= ?';
            $parameters[] = $end;
        }
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        return $statement->rowCount();
    }

    private function ensureMonth(string $monthStart): void
    {
        $statement = $this->db->prepare('INSERT IGNORE INTO rota_months (month_start) VALUES (?)');
        $statement->execute([$monthStart]);
    }

    private function assertPermanentPositions(array $staffIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $staffIds)));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->db->prepare(
            "SELECT COUNT(*) FROM rota_staff WHERE is_temporary = 1 AND id IN ($placeholders)"
        );
        $statement->execute($ids);
        if ((int) $statement->fetchColumn() > 0) {
            throw new InvalidArgumentException('Temporary cover cannot be moved into or turned into a permanent vacant position.');
        }
    }

    private function normaliseMonth(string $month): DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = (new DateTimeImmutable('now', $this->timezone))->format('Y-m');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', $this->timezone);
        if (!$date || $date->format('Y-m') !== $month) {
            throw new InvalidArgumentException('Choose a valid month.');
        }
        $minimum = new DateTimeImmutable('-3 years', $this->timezone);
        $maximum = new DateTimeImmutable('+5 years', $this->timezone);
        if ($date < $minimum->modify('first day of this month') || $date > $maximum->modify('first day of this month')) {
            throw new InvalidArgumentException('That month is outside the supported rota range.');
        }
        return $date;
    }

    private function normaliseDate(string $date): ?string
    {
        $value = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->timezone);
        return $value && $value->format('Y-m-d') === $date ? $date : null;
    }

    /** @return array{0: DateTimeImmutable, 1: DateTimeImmutable} */
    private function calendarRange(DateTimeImmutable $monthStart, DateTimeImmutable $monthEnd): array
    {
        $calendarStart = $monthStart->sub(new DateInterval('P' . ((int) $monthStart->format('N') - 1) . 'D'));
        $lastDay = $monthEnd->sub(new DateInterval('P1D'));
        $lastWeekStart = $lastDay->sub(new DateInterval('P' . ((int) $lastDay->format('N') - 1) . 'D'));
        return [$calendarStart, $lastWeekStart->add(new DateInterval('P7D'))];
    }

    private function revisionForRange(DateTimeImmutable $start, DateTimeImmutable $end): int
    {
        $statement = $this->db->prepare(
            "SELECT COALESCE(MAX(id), 0)
             FROM rota_audit_log
             WHERE shift_date IS NULL OR (shift_date >= ? AND shift_date < ?)
                OR action IN ('day_note_schedule_saved', 'day_note_row_renamed', 'day_note_row_removed', 'day_note_row_resized')"
        );
        $statement->execute([$start->format('Y-m-d'), $end->format('Y-m-d')]);
        return (int) $statement->fetchColumn();
    }

    private function findShiftType(int $shiftTypeId, bool $lock = false): array|false
    {
        $statement = $this->db->prepare(
            'SELECT id, code, name, category, rota_effect, color, text_color, sort_order, active
             FROM rota_shift_types WHERE id = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute([$shiftTypeId]);
        return $statement->fetch();
    }

    private function normaliseShiftType(array $type): array
    {
        $type['id'] = (int) $type['id'];
        $type['sort_order'] = (int) $type['sort_order'];
        $type['active'] = (bool) $type['active'];
        return $type;
    }

    private function assertAnotherLeaveType(int $excludedId): void
    {
        $statement = $this->db->prepare(
            'SELECT COUNT(*) FROM rota_shift_types
             WHERE active = 1 AND rota_effect = "leave" AND id <> ?'
        );
        $statement->execute([$excludedId]);
        if ((int) $statement->fetchColumn() < 1) {
            throw new InvalidArgumentException(
                'Keep at least one active Leave type so approved leave requests can update the rota.'
            );
        }
    }

    private function normaliseColour(string $value, string $label): string
    {
        $value = strtoupper(trim($value));
        if (!preg_match('/^#[0-9A-F]{6}$/', $value)) {
            throw new InvalidArgumentException(sprintf('Choose a valid %s colour.', $label));
        }
        return $value;
    }

    private function audit(string $action, ?int $staffId, ?string $date, string $summary, array $actor): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO rota_audit_log (action, staff_id, shift_date, summary, actor_user_id, actor_username)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([$action, $staffId, $date, mb_substr($summary, 0, 500), $actor['id'], $actor['username']]);
    }
}
