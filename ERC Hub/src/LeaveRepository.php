<?php

declare(strict_types=1);

namespace ERCHub;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Throwable;

require_once __DIR__ . '/RotaShiftSwapRepository.php';

final class LeaveRepository
{
    private const BALANCE_ACCOUNT_FILTERS = [
        'active' => 'Active staff',
        'inactive' => 'Inactive accounts',
        'observers' => 'Observers',
    ];

    private readonly DateTimeZone $timezone;

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationRepository $notifications,
        string $timezone,
        private readonly ?HoursTrackerRepository $hoursTracker = null,
        private readonly ?SickLeaveRepository $sickLeave = null,
        private readonly ?EmployeeShiftRepository $employeeShifts = null,
        private readonly ?LiveUpdateRepository $liveUpdates = null,
        private readonly ?RotaDaysOwedLinkRepository $daysOwedLinks = null
    ) {
        $this->timezone = new DateTimeZone($timezone);
    }

    public function overview(int $userId, ?int $year = null): array
    {
        $year ??= (int) (new DateTimeImmutable('today', $this->timezone))->format('Y');
        $this->validateYear($year);
        $this->ensureEntitlement($userId, $year);
        return [
            'year' => $year,
            'years' => $this->supportedYears(),
            'balance' => $this->balance($userId, $year),
            'replenishment' => $this->replenishmentSchedule($userId),
            'sick_leave' => $this->sickLeave?->forUser($userId),
            'employee_shift' => $this->employeeShifts?->forUser($userId),
            'requests' => $this->requestsForUser($userId, 100),
        ];
    }

    /** Resolve approved dates from the request records, even after an edit to a shift note. */
    public function rotaLeaveStates(string $start, string $end, ?int $staffId = null): array
    {
        $query = $this->db->prepare(
            "SELECT entry.staff_id, entry.shift_date,
                CASE
                    WHEN EXISTS (
                        SELECT 1 FROM hub_leave_rota_changes change_record
                        JOIN hub_leave_requests request ON request.id = change_record.leave_request_id
                        WHERE change_record.staff_id = entry.staff_id AND change_record.leave_date = entry.shift_date
                          AND change_record.applied_entry_id = entry.id AND change_record.restored_at IS NULL
                          AND request.status = 'approved'
                    ) OR EXISTS (
                        SELECT 1 FROM hub_leave_request_days day_record
                        JOIN hub_leave_requests request ON request.id = day_record.request_id
                        WHERE day_record.leave_date = entry.shift_date AND request.status = 'approved'
                          AND request.user_id = (
                              SELECT CASE WHEN assignment.is_vacant = 0 THEN assignment.user_id END
                              FROM rota_staff_assignments assignment
                              WHERE assignment.staff_id = entry.staff_id AND assignment.starts_on <= entry.shift_date
                                AND (assignment.ends_on IS NULL OR assignment.ends_on >= entry.shift_date)
                              ORDER BY assignment.starts_on DESC, assignment.id DESC LIMIT 1
                          )
                    ) THEN 'request'
                    WHEN mark.charged_user_id IS NOT NULL THEN 'charged'
                    WHEN mark.counted = 1 THEN 'historical'
                    WHEN mark.counted = 0 THEN 'historical_excluded'
                END AS leave_count_state
             FROM rota_entries entry
             JOIN rota_shift_types shift ON shift.id = entry.shift_type_id AND shift.rota_effect = 'leave'
             LEFT JOIN hub_rota_annual_leave mark ON mark.staff_id = entry.staff_id AND mark.shift_date = entry.shift_date
             WHERE entry.shift_date BETWEEN ? AND ?" . ($staffId === null ? '' : ' AND entry.staff_id = ?')
        );
        $query->execute($staffId === null ? [$start, $end] : [$start, $end, $staffId]);
        $states = [];
        foreach ($query->fetchAll() as $row) {
            $states[$row['staff_id'] . ':' . $row['shift_date']] = $row['leave_count_state'];
        }
        return $states;
    }

    /** Save alongside the Rota entry so an unsuccessful cell edit cannot affect a balance. */
    public function syncRotaLeave(int $staffId, string $date, ?int $userId, bool $isLeave, array $payload, array $actor): void
    {
        $explicit = array_key_exists('leave_counted', $payload);
        $count = $explicit ? $payload['leave_counted'] : false;
        if (!is_bool($count) || ($count && !$isLeave)) {
            throw new InvalidArgumentException('Only a Leave shift can count towards annual leave.');
        }
        if ($isLeave && !$explicit) {
            return; // Quick edits preserve the saved choice. New Leave cells start unchecked.
        }

        $query = $this->db->prepare('SELECT counted, charged_user_id FROM hub_rota_annual_leave WHERE staff_id = ? AND shift_date = ? FOR UPDATE');
        $query->execute([$staffId, $date]);
        $mark = $query->fetch();
        $chargedUserId = (int) ($mark['charged_user_id'] ?? 0);
        if (($explicit || $chargedUserId) && (empty($actor['can_edit_rota']) || ($actor['position'] ?? '') === 'Observer')) {
            throw new InvalidArgumentException('Only rota managers can change counted annual leave.');
        }

        if ($mark && (bool) $mark['counted'] === $count) {
            return;
        }
        if ($mark && !$chargedUserId) {
            // Retain the historical origin on removal so undo cannot debit the balance.
            $this->db->prepare('UPDATE hub_rota_annual_leave SET counted = ? WHERE staff_id = ? AND shift_date = ?')
                ->execute([(int) $count, $staffId, $date]);
            return;
        }
        if (!$count && !$chargedUserId) {
            return;
        }

        $year = (int) substr($date, 0, 4);
        if ($count) {
            if (($this->rotaLeaveStates($date, $date, $staffId)[$staffId . ':' . $date] ?? null) === 'request') {
                return;
            }
            if (!$userId) {
                throw new InvalidArgumentException('Link this rota person to a Hub account before counting their annual leave.');
            }
            $this->validateYear($year);
            $this->ensureEntitlement($userId, $year);
            $balance = $this->balance($userId, $year, true);
            $request = $this->db->prepare(
                "SELECT request.status FROM hub_leave_request_days day_record
                 JOIN hub_leave_requests request ON request.id = day_record.request_id
                 WHERE request.user_id = ? AND day_record.leave_date = ? AND request.status IN ('pending', 'conditional', 'approved')
                 ORDER BY (request.status = 'approved') DESC LIMIT 1 FOR UPDATE"
            );
            $request->execute([$userId, $date]);
            $status = $request->fetchColumn();
            if ($status === 'approved') {
                return;
            }
            if ($status !== false) {
                throw new InvalidArgumentException('This day is covered by a leave request awaiting a decision.');
            }
            $this->assertNoRotaLeaveCharge($userId, [$date]);
            if ((float) $balance['available_days'] < 1.0) {
                throw new InvalidArgumentException('This account has less than one day of leave available.');
            }
            $this->db->prepare('INSERT INTO hub_rota_annual_leave (staff_id, shift_date, charged_user_id) VALUES (?, ?, ?)')
                ->execute([$staffId, $date, $userId]);
            $delta = -1.0;
        } else {
            $userId = $chargedUserId;
            $balance = $this->balance($userId, $year, true);
            $this->db->prepare('DELETE FROM hub_rota_annual_leave WHERE staff_id = ? AND shift_date = ?')
                ->execute([$staffId, $date]);
            $delta = min(1.0, max(0.0, $balance['used_days'] - $balance['advance_used_days']));
        }

        $this->db->prepare('UPDATE hub_leave_entitlements SET used_days = used_days - ?, updated_by_user_id = ? WHERE user_id = ? AND leave_year = ?')
            ->execute([$delta, $actor['id'], $userId, $year]);
        $before = (float) $balance['remaining_days'];
        $this->balanceAudit($userId, $year, $count ? 'rota_leave_counted' : 'rota_leave_returned', $delta, $before, $before + $delta,
            null, (int) $actor['id'], 'Rota leave for ' . $this->friendlyDate($date));
        $this->liveUpdates?->touch('leave');
    }

    private function assertNoRotaLeaveCharge(int $userId, array $dates): void
    {
        if (!$dates) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($dates), '?'));
        $query = $this->db->prepare("SELECT 1 FROM hub_rota_annual_leave
            WHERE charged_user_id = ? AND shift_date IN ($placeholders) LIMIT 1 FOR UPDATE");
        $query->execute([$userId, ...$dates]);
        if ($query->fetchColumn()) {
            throw new InvalidArgumentException('One or more of those days are already counted towards leave on the Rota.');
        }
    }

    private function resetRotaLeaveCharges(int $userId, int $year): void
    {
        $this->db->prepare('UPDATE hub_rota_annual_leave SET charged_user_id = NULL
            WHERE charged_user_id = ? AND shift_date >= ? AND shift_date < ?')
            ->execute([$userId, "$year-01-01", ($year + 1) . '-01-01']);
    }

    public function previewRequest(array $payload, int $userId = 0): array
    {
        $periodData = $this->normaliseRequestPeriods($payload);
        $holidays = $this->bankHolidaysForPeriods($periodData['periods']);
        $profile = $this->employeeShifts && $userId > 0 ? $this->employeeShifts->forUser($userId) : null;
        $profile = $this->withRotaWorkingDates($profile,$userId,$periodData['periods']);
        $holidays = $this->eligibleBankHolidays($holidays, $profile);
        $ordinaryDays = [];
        foreach ($periodData['periods'] as $period) {
            foreach ($this->leaveDays($period['start'], $period['end'], $holidays, [], $profile) as $day) {
                $ordinaryDays[$day] = true;
            }
        }

        $bookedHolidays = $this->selectedBankHolidays($payload, $holidays);
        return [
            'ordinary_leave_days' => count($ordinaryDays),
            'employee_shift' => $profile,
            'allocation' => $userId > 0
                ? $this->requestAllocation($userId, $periodData['year'], count($ordinaryDays) + count($bookedHolidays))
                : null,
            'schedule_token' => $this->shiftScheduleToken($profile,$holidays),
            'date_breakdown' => $this->dateBreakdown($periodData['periods'], $holidays, $profile),
            'bank_holidays' => array_values(array_map(fn (array $holiday): array => [
                'date' => $holiday['date'],
                'title' => $holiday['title'],
                'label' => $this->friendlyDate($holiday['date']),
            ], $holidays)),
        ];
    }

    public function createRequest(int $userId, array $payload): array
    {
        $periodData = $this->normaliseRequestPeriods($payload);
        $periods = $periodData['periods'];
        $year = $periodData['year'];
        $start = $periodData['start'];
        $end = $periodData['end'];
        $profile = $this->employeeShifts?->forUser($userId);
        $profile = $this->withRotaWorkingDates($profile,$userId,$periods);
        if ($profile && isset($payload['shift_revision']) && (int)$payload['shift_revision'] !== $profile['revision']) throw new InvalidArgumentException('Your shift assignment changed. Check the dates again before sending this request.');
        $holidays = $this->eligibleBankHolidays($this->bankHolidaysForPeriods($periods), $profile);
        if(isset($payload['schedule_token'])&&(!is_string($payload['schedule_token'])||!hash_equals($this->shiftScheduleToken($profile,$holidays),$payload['schedule_token'])))throw new InvalidArgumentException('Your shift or Rota changed. Check the dates again before sending this request.');
        $bookedHolidayDates = $this->selectedBankHolidays($payload, $holidays);
        $bookedHolidaySet = array_fill_keys($bookedHolidayDates, true);
        foreach ($periods as $index => &$period) {
            $period['days'] = $this->leaveDays($period['start'], $period['end'], $holidays, $bookedHolidaySet, $profile);
            if ($period['days'] === []) {
                throw new InvalidArgumentException(sprintf(
                    'Date block %d contains no working days or only unbooked Bank Holidays. Remove it or select a working day.',
                    $index + 1
                ));
            }
        }
        unset($period);
        $daySet = [];
        foreach ($periods as $period) {
            foreach ($period['days'] as $day) {
                $daySet[$day] = true;
            }
        }
        $days = array_keys($daySet);
        sort($days, SORT_STRING);
        $reason = trim((string) ($payload['reason'] ?? ''));
        $reason = $reason === '' ? null : mb_substr($reason, 0, 1000);

        $wantsAdvance = ($payload['use_next_year'] ?? false) === true;
        $this->db->beginTransaction();
        try {
            $this->lockLeaveAccount($userId);
            if ($profile && $this->employeeShifts->forUser($userId, true)['revision'] !== $profile['revision']) throw new InvalidArgumentException('Your shift assignment changed. Check the dates again before sending this request.');
            if($profile && $this->withRotaWorkingDates($profile,$userId,$periods,true)!==$profile)throw new InvalidArgumentException('Your Rota changed. Check the dates again before sending this request.');
            $allocation = $this->requestAllocation($userId, $year, count($days), true, $wantsAdvance);
            $this->assertNoRotaLeaveCharge($userId, $days);
            if ($allocation['next_year_days'] > 0.0 && (!$wantsAdvance || !$allocation['can_use_next_year'])) {
                throw new InvalidArgumentException(sprintf(
                    'This request needs %d days, but only %s are currently available.',
                    count($days),
                    $this->number($allocation['year_available_days'])
                ));
            }
            if ($wantsAdvance && (!$allocation['can_use_next_year']
                || !$this->matchesToken($allocation['token'], $payload['allocation_token'] ?? null))) {
                throw new InvalidArgumentException('Your leave balances changed. Check the allocation again before sending the request.');
            }

            $placeholders = implode(',', array_fill(0, count($days), '?'));
            $overlap = $this->db->prepare(
                "SELECT COUNT(*)
                 FROM hub_leave_request_days d
                 JOIN hub_leave_requests r ON r.id = d.request_id
                 WHERE r.user_id = ? AND r.status IN ('pending', 'conditional', 'approved')
                   AND d.leave_date IN ($placeholders)"
            );
            $overlap->execute([$userId, ...$days]);
            if ((int) $overlap->fetchColumn() > 0) {
                throw new InvalidArgumentException('One or more of those days are already covered by another leave request.');
            }

            $insert = $this->db->prepare(
                'INSERT INTO hub_leave_requests
                    (user_id, leave_year, start_date, end_date, requested_days, next_year_days, reason)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([$userId, $year, $start->format('Y-m-d'), $end->format('Y-m-d'), count($days), $allocation['next_year_days'], $reason]);
            $requestId = (int) $this->db->lastInsertId();
            if ($profile) $this->employeeShifts->capture($requestId, $profile);
            $insertPeriod = $this->db->prepare(
                'INSERT INTO hub_leave_request_periods (request_id, sort_order, start_date, end_date)
                 VALUES (?, ?, ?, ?)'
            );
            foreach ($periods as $index => $period) {
                $insertPeriod->execute([
                    $requestId,
                    $index + 1,
                    $period['start']->format('Y-m-d'),
                    $period['end']->format('Y-m-d'),
                ]);
            }
            $insertDay = $this->db->prepare('INSERT INTO hub_leave_request_days (request_id, leave_date, is_bank_holiday) VALUES (?, ?, ?)');
            foreach ($days as $day) {
                $insertDay->execute([$requestId, $day, isset($bookedHolidaySet[$day]) ? 1 : 0]);
            }

            $name = $this->userName($userId);
            $advanceNote = $allocation['next_year_days'] > 0.0
                ? sprintf(' It uses %s days from the %d allowance.', $this->number($allocation['next_year_days']), $year + 1)
                : '';
            foreach ($this->reviewerIds() as $reviewerId) {
                if ($reviewerId === $userId) {
                    continue;
                }
                $this->notifications->create(
                    $reviewerId,
                    'leave_request',
                    'Leave request awaiting review',
                    sprintf('%s requested %d leave day%s.', $name, count($days), count($days) === 1 ? '' : 's') . $advanceNote,
                    '/admin?tab=leave',
                    $userId
                );
            }
            $this->notifications->create(
                $userId,
                'leave_request',
                'Leave request submitted',
                sprintf('Your request for %d leave day%s is awaiting review.', count($days), count($days) === 1 ? '' : 's') . $advanceNote,
                '/leave'
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->request($requestId, $userId);
    }

    public function pendingShiftReview(int $userId,array $actor):array
    {
        if(!EmployeeShiftRepository::canManage($actor))throw new \RuntimeException('You cannot review employee shifts.',403);
        $q=$this->db->prepare("SELECT id FROM hub_leave_requests WHERE user_id=? AND status='pending' ORDER BY start_date,id");$q->execute([$userId]);return array_map(fn($id)=>$this->pendingShiftData((int)$id),$q->fetchAll(PDO::FETCH_COLUMN));
    }

    private function pendingShiftData(int $id,bool $lock=false):array
    {
        $q=$this->db->prepare('SELECT * FROM hub_leave_requests WHERE id=?');$q->execute([$id]);$request=$q->fetch();if(!$request)throw new InvalidArgumentException('Leave request not found.');$profile=$this->employeeShifts->forUser((int)$request['user_id']);
        $q=$this->db->prepare('SELECT leave_date,is_bank_holiday FROM hub_leave_request_days WHERE request_id=? ORDER BY leave_date');$q->execute([$id]);$old=$q->fetchAll();$dates=[];$flags=[];
        foreach($old as$day)$flags[$day['leave_date']]=(bool)$day['is_bank_holiday'];
        $periods=$this->periodsForRequestIds([$id])[$id]??[['start_date'=>$request['start_date'],'end_date'=>$request['end_date']]];
        $range=array_map(static fn($p)=>['start'=>new DateTimeImmutable($p['start_date']),'end'=>new DateTimeImmutable($p['end_date'])],$periods);
        $profile=$this->withRotaWorkingDates($profile,(int)$request['user_id'],$range,$lock);
        // Keep existing charged days only when still eligible; retain BH selections.
        foreach($old as$day)if($this->isScheduledWorkingDate($day['leave_date'],$profile))$dates[$day['leave_date']]=true;
        foreach($range as$p)foreach($this->leaveDays($p['start'],$p['end'],$this->bankHolidaysForPeriods($range),array_filter($flags),$profile)as$date)$dates[$date]=true;
        $dates=array_keys($dates);sort($dates,SORT_STRING);
        return ['id'=>$id,'user_id'=>(int)$request['user_id'],'start_date'=>$request['start_date'],'end_date'=>$request['end_date'],'status'=>$request['status'],'old_days'=>(float)$request['requested_days'],'new_days'=>count($dates),'dates'=>$dates,'holiday_flags'=>$flags,'changed'=>$dates!==array_column($old,'leave_date'),'employee_shift'=>$profile,'preview_token'=>hash('sha256',json_encode([$request['status'],(float)$request['requested_days'],$old,$dates,$profile],JSON_THROW_ON_ERROR))];
    }

    public function recalculatePendingShift(int $id,array $input,array $actor):array
    {
        if(!EmployeeShiftRepository::canManage($actor))throw new \RuntimeException('You cannot recalculate pending leave.',403);
        $this->db->beginTransaction();try{$request=$this->lockedRequest($id);if($request['status']!=='pending')throw new InvalidArgumentException('Only pending requests can be recalculated.');$this->employeeShifts->forUser((int)$request['user_id'],true);$preview=$this->pendingShiftData($id,true);
            if(!is_string($input['preview_token']??null)||!hash_equals($preview['preview_token'],$input['preview_token']))throw new \RuntimeException('The request or shift changed. Review the calculation again.',409);
            if(!$preview['new_days'])throw new InvalidArgumentException('This request has no chargeable days. Withdraw it instead.');
            if ($preview['changed']) {
                $userId = (int) $request['user_id'];
                $year = (int) $request['leave_year'];
                $oldAdvance = (float) $request['next_year_days'];
                $oldYearDays = round($preview['old_days'] - $oldAdvance, 2);
                // Revised dates can release an advance. Increasing it requires a fresh request.
                $newAdvance = round(min($oldAdvance, max(0.0, $preview['new_days'] - $oldYearDays)), 2);
                $newYearDays = round($preview['new_days'] - $newAdvance, 2);
                $this->ensureEntitlement($userId, $year);
                $balance = $this->balance($userId, $year, true);
                if ($newYearDays > round($balance['available_days'] + $oldYearDays, 2)) {
                    throw new InvalidArgumentException('Not enough leave is available for the revised calculation. Ask the employee to submit a new request if more next-year leave is needed.');
                }
                $this->assertNoRotaLeaveCharge((int) $request['user_id'], $preview['dates']);
                $marks=implode(',',array_fill(0,count($preview['dates']),'?'));$q=$this->db->prepare("SELECT COUNT(*) FROM hub_leave_request_days d JOIN hub_leave_requests r ON r.id=d.request_id WHERE r.user_id=? AND r.id<>? AND r.status IN ('pending','conditional','approved') AND d.leave_date IN ($marks)");$q->execute([$request['user_id'],$id,...$preview['dates']]);if((int)$q->fetchColumn())throw new InvalidArgumentException('A revised date overlaps another request.');
                $this->db->prepare('DELETE FROM hub_leave_request_days WHERE request_id=?')->execute([$id]);$q=$this->db->prepare('INSERT INTO hub_leave_request_days(request_id,leave_date,is_bank_holiday) VALUES(?,?,?)');foreach($preview['dates']as$date)$q->execute([$id,$date,(int)($preview['holiday_flags'][$date]??false)]);
                $this->db->prepare('UPDATE hub_leave_requests SET requested_days = ?, next_year_days = ? WHERE id = ?')
                    ->execute([$preview['new_days'], $newAdvance, $id]);
                $this->employeeShifts->audit($userId, 'pending_leave_recalculated',
                    ['request_id' => $id, 'days' => $preview['old_days'], 'next_year_days' => $oldAdvance],
                    ['request_id' => $id, 'days' => $preview['new_days'], 'next_year_days' => $newAdvance, 'dates' => $preview['dates'], 'shift' => $preview['employee_shift']],
                    $actor);
            }$this->employeeShifts->capture($id,$preview['employee_shift']);$this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw$e;}return $this->pendingShiftData($id);
    }

    public function withdraw(int $requestId, int $userId): void
    {
        $this->db->beginTransaction();
        try {
            $this->lockLeaveAccount($userId);
            $statement = $this->db->prepare(
                "UPDATE hub_leave_requests SET status = 'withdrawn'
                 WHERE id = ? AND user_id = ? AND status = 'pending'"
            );
            $statement->execute([$requestId, $userId]);
            if ($statement->rowCount() !== 1) {
                throw new InvalidArgumentException('Only one of your pending requests can be withdrawn.');
            }
            $this->recordClosureBalances($this->lockedRequest($requestId), 'withdrawn', $userId, 'The employee withdrew the request.');
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    public function adminOverview(?int $year = null, string $accountFilter = 'active'): array
    {
        $year ??= (int) (new DateTimeImmutable('today', $this->timezone))->format('Y');
        $this->validateYear($year);
        if (!isset(self::BALANCE_ACCOUNT_FILTERS[$accountFilter])) {
            $accountFilter = 'active';
        }
        $accounts = match ($accountFilter) {
            'inactive' => 'u.active = 0',
            'observers' => "u.position = 'Observer'",
            default => "u.active = 1 AND COALESCE(u.position, '') <> 'Observer'",
        };
        if ($accountFilter !== 'inactive') {
            $this->db->prepare(
                "INSERT IGNORE INTO hub_leave_entitlements (user_id, leave_year, allowance_days)
                 SELECT u.id, ?, 28.00 FROM users u WHERE u.active = 1 AND ($accounts)"
            )->execute([$year]);
        }

        $pendingDays = $this->pendingDaysSql('u.id', 'e.leave_year');
        $users = $this->db->prepare(
            "SELECT u.id, u.username, u.display_name, u.active, COALESCE(u.initials, '') AS initials,
                    COALESCE(u.avatar_colour, '') AS avatar_colour, u.position,
                    e.allowance_days, e.adjustment_days, e.used_days,
                    (e.allowance_days + e.adjustment_days - e.used_days) AS remaining_days,
                    $pendingDays AS pending_days,
                    EXISTS(SELECT 1 FROM rota_staff rs WHERE rs.user_id = u.id AND rs.active = 1) AS rota_linked,
                    schedule.allowance_days AS replenishment_allowance_days,
                    schedule.next_run_at AS replenishment_next_run_at,
                    schedule.carry_over AS replenishment_carry_over,
                    schedule.recurring_annually AS replenishment_recurring_annually,
                    COALESCE(schedule.note, '') AS replenishment_note
             FROM users u
             LEFT JOIN hub_leave_entitlements e ON e.user_id = u.id AND e.leave_year = ?
             LEFT JOIN hub_leave_replenishment_schedules schedule
                    ON schedule.user_id = u.id AND schedule.status = 'active'
             WHERE $accounts
             ORDER BY FIELD(u.position, 'Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'), u.display_name, u.username"
        );
        $users->execute([$year]);
        $balances = $users->fetchAll();
        foreach ($balances as &$balance) {
            $balance['id'] = (int) $balance['id'];
            $balance['active'] = (bool) $balance['active'];
            $balance['rota_linked'] = (bool) $balance['rota_linked'];
            foreach (['allowance_days', 'adjustment_days', 'used_days', 'remaining_days', 'pending_days'] as $field) {
                if ($balance[$field] !== null) {
                    $balance[$field] = (float) $balance[$field];
                }
            }
            $balance['available_days'] = $balance['remaining_days'] === null
                ? null
                : $balance['remaining_days'] - $balance['pending_days'];
            $balance['replenishment'] = $balance['replenishment_next_run_at'] === null
                ? null
                : [
                    'allowance_days' => (float) $balance['replenishment_allowance_days'],
                    'run_at' => $this->utcToLocalInput((string) $balance['replenishment_next_run_at']),
                    'run_at_label' => $this->utcToLocalLabel((string) $balance['replenishment_next_run_at']),
                    'carry_over' => (bool) $balance['replenishment_carry_over'],
                    'recurring_annually' => (bool) $balance['replenishment_recurring_annually'],
                    'note' => (string) $balance['replenishment_note'],
                ];
            unset(
                $balance['replenishment_allowance_days'],
                $balance['replenishment_next_run_at'],
                $balance['replenishment_carry_over'],
                $balance['replenishment_recurring_annually'],
                $balance['replenishment_note']
            );
        }
        unset($balance);

        $sickSummaries = $this->sickLeave?->summaries(array_column($balances, 'id')) ?? [];
        foreach ($balances as &$balance) $balance['sick_leave'] = $sickSummaries[$balance['id']] ?? null;
        unset($balance);

        return [
            'year' => $year,
            'years' => $this->supportedYears(),
            'account_filter' => $accountFilter,
            'account_filters' => self::BALANCE_ACCOUNT_FILTERS,
            'balances' => $balances,
            'requests' => $this->allRequests(150),
        ];
    }

    public function balanceHistory(int $userId, int $year): array
    {
        $this->validateYear($year);
        $userStatement = $this->db->prepare(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position
             FROM users WHERE id = ? LIMIT 1"
        );
        $userStatement->execute([$userId]);
        $account = $userStatement->fetch();
        if (!$account) {
            throw new InvalidArgumentException('That user account could not be found.');
        }
        $account['id'] = (int) $account['id'];

        $statement = $this->db->prepare(
            "SELECT a.id, a.action, a.amount_days, a.balance_before, a.balance_after,
                    a.leave_request_id, COALESCE(a.note, '') AS note,
                    a.actor_user_id, actor.username AS actor_username,
                    actor.display_name AS actor_display_name,
                    DATE_FORMAT(a.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at
             FROM hub_leave_balance_audit a
             LEFT JOIN users actor ON actor.id = a.actor_user_id
             WHERE a.user_id = ? AND a.leave_year = ?
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT 250"
        );
        $statement->execute([$userId, $year]);
        $history = $statement->fetchAll();
        $labels = [
            'leave_approved' => 'Leave approved',
            'leave_cancelled' => 'Approved leave cancelled',
            'leave_advance_approved' => 'Next-year leave used',
            'leave_advance_cancelled' => 'Next-year leave returned',
            'leave_declined' => 'Leave request declined',
            'leave_withdrawn' => 'Leave request withdrawn',
            'rota_leave_counted' => 'Rota leave counted',
            'rota_leave_returned' => 'Rota leave returned',
            'manual_adjustment' => 'Manual adjustment',
            'annual_replenishment' => 'Annual replenishment',
            'scheduled_replenishment' => 'Scheduled replenishment',
        ];
        foreach ($history as &$entry) {
            $entry['id'] = (int) $entry['id'];
            $entry['leave_request_id'] = $entry['leave_request_id'] === null ? null : (int) $entry['leave_request_id'];
            $entry['actor_user_id'] = $entry['actor_user_id'] === null ? null : (int) $entry['actor_user_id'];
            foreach (['amount_days', 'balance_before', 'balance_after'] as $field) {
                $entry[$field] = (float) $entry[$field];
            }
            $entry['action_label'] = $labels[(string) $entry['action']]
                ?? ucwords(str_replace('_', ' ', (string) $entry['action']));
            $entry['actor_name'] = $entry['actor_display_name'] ?: ($entry['actor_username'] ?: 'System');
            unset($entry['actor_display_name']);
        }
        unset($entry);

        return [
            'year' => $year,
            'account' => $account,
            'balance' => $this->balanceIfSet($userId, $year),
            'history' => $history,
        ];
    }

    public function review(int $requestId, string $decision, string $note, array $actor, mixed $advanceToken = null): array
    {
        if (!in_array($decision, ['approved', 'conditional', 'declined'], true)) {
            throw new InvalidArgumentException('Choose approve, approve with conditions, or decline.');
        }
        $note = mb_substr(trim($note), 0, 1000);
        if ($decision === 'conditional' && mb_strlen($note) < 3) {
            throw new InvalidArgumentException('Describe the conditions before sending a conditional approval.');
        }
        $this->db->beginTransaction();
        try {
            $request = $this->lockedRequest($requestId);
            if ($request['status'] !== 'pending') {
                throw new InvalidArgumentException('This request has already been reviewed.');
            }
            if ($decision !== 'declined' && (float) $request['next_year_days'] > 0.0
                && !$this->matchesToken($this->requestAdvanceToken($request), $advanceToken)) {
                throw new InvalidArgumentException('Review and confirm the next-year leave allocation before approving. Refresh the request if it has changed.');
            }

            if ($decision === 'approved') {
                $this->approveLockedRequest($request, $actor, $note ?: 'Leave request approved');
            } elseif ($decision === 'declined') {
                $this->recordClosureBalances($request, 'declined', (int) $actor['id'], $note ?: 'The reviewer declined the request.');
            }

            $update = $this->db->prepare(
                'UPDATE hub_leave_requests
                 SET status = ?, supervisor_note = ?, reviewed_by_user_id = ?, reviewed_at = UTC_TIMESTAMP()
                 WHERE id = ?'
            );
            $update->execute([$decision, $note ?: null, $actor['id'], $requestId]);
            $this->notifications->create(
                (int) $request['user_id'],
                'leave_' . $decision,
                $decision === 'conditional' ? 'Leave approved with conditions' : 'Leave request ' . $decision,
                sprintf(
                    'Your leave for %s has been %s.%s',
                    $this->dateSummaryForRequest($request),
                    $decision === 'conditional' ? 'approved subject to your acceptance of the conditions' : $decision,
                    $note === '' ? '' : ' Note: ' . $note
                ),
                '/leave',
                (int) $actor['id']
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->request($requestId);
    }

    public function respondToConditional(int $requestId, int $userId, string $response, array $actor): array
    {
        if (!in_array($response, ['accept', 'decline'], true)) {
            throw new InvalidArgumentException('Choose whether to accept or decline the conditions.');
        }
        $this->db->beginTransaction();
        try {
            $request = $this->lockedRequest($requestId);
            if ((int) $request['user_id'] !== $userId || $request['status'] !== 'conditional') {
                throw new InvalidArgumentException('That conditional approval is no longer awaiting your response.');
            }
            if ($response === 'accept') {
                $this->approveLockedRequest(
                    $request,
                    $actor,
                    'Conditional approval accepted: ' . trim((string) ($request['supervisor_note'] ?? ''))
                );
                $status = 'approved';
            } else {
                $status = 'withdrawn';
                $this->recordClosureBalances($request, 'withdrawn', $userId, 'The employee declined the conditions.');
            }
            $this->db->prepare(
                'UPDATE hub_leave_requests SET status = ?, condition_responded_at = UTC_TIMESTAMP() WHERE id = ?'
            )->execute([$status, $requestId]);

            $reviewerId = (int) ($request['reviewed_by_user_id'] ?? 0);
            if ($reviewerId > 0 && $reviewerId !== $userId) {
                $name = $this->userName($userId);
                $this->notifications->create(
                    $reviewerId,
                    'leave_condition_response',
                    $response === 'accept' ? 'Leave conditions accepted' : 'Leave conditions declined',
                    sprintf('%s %s the conditions for %s.', $name, $response === 'accept' ? 'accepted' : 'declined', $this->dateSummaryForRequest($request)),
                    '/admin?tab=leave',
                    $userId
                );
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->request($requestId, $userId);
    }

    public function cancelApproved(int $requestId, string $note, array $actor): array
    {
        $note = mb_substr(trim($note), 0, 1000);
        $this->db->beginTransaction();
        try {
            $request = $this->lockedRequest($requestId);
            if ($request['status'] !== 'approved') {
                throw new InvalidArgumentException('Only an approved request can be cancelled and restored.');
            }
            $userId = (int) $request['user_id'];
            $returnedDays = 0.0;
            foreach ($this->requestCharges($request) as $year => $days) {
                $this->ensureEntitlement($userId, $year);
                $balance = $this->balance($userId, $year, true);
                if ($year === (int) $request['leave_year']) {
                    $rotaCharges = $this->db->prepare('SELECT COUNT(*) FROM hub_rota_annual_leave
                        WHERE charged_user_id = ? AND shift_date >= ? AND shift_date < ? FOR UPDATE');
                    $rotaCharges->execute([$userId, "$year-01-01", ($year + 1) . '-01-01']);
                    $refundable = $balance['used_days'] - $balance['advance_used_days'] - (int) $rotaCharges->fetchColumn();
                } else {
                    $refundable = $balance['advance_used_days'];
                }
                $returned = min($days, max(0.0, $refundable));
                $this->changeRequestBalance($request, $year, $balance, $returned, false, (int) $actor['id'], $note ?: 'Approved leave cancelled');
                $returnedDays += $returned;
            }
            $restored = $this->restoreRota($request, $actor);
            $this->db->prepare(
                "UPDATE hub_leave_requests
                 SET status = 'cancelled', supervisor_note = ?, reviewed_by_user_id = ?, reviewed_at = UTC_TIMESTAMP()
                 WHERE id = ?"
            )->execute([$note ?: null, $actor['id'], $requestId]);
            $this->notifications->create(
                (int) $request['user_id'],
                'leave_cancelled',
                'Approved leave cancelled',
                sprintf(
                    'Your approved leave for %s has been cancelled and %s days returned.',
                    $this->dateSummaryForRequest($request),
                    $this->number($returnedDays)
                ),
                '/leave',
                (int) $actor['id']
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        $result = $this->request($requestId);
        $result['restored_rota_cells'] = $restored;
        return $result;
    }

    public function adjustBalance(int $userId, int $year, float $delta, string $note, array $actor): array
    {
        $this->validateYear($year);
        $delta = round($delta, 2);
        if ($delta === 0.0 || abs($delta) > 365) {
            throw new InvalidArgumentException('Enter an adjustment between -365 and 365 days.');
        }
        $note = mb_substr(trim($note), 0, 500);
        $this->db->beginTransaction();
        try {
            $this->assertActiveUser($userId);
            $this->ensureEntitlement($userId, $year);
            $balance = $this->balance($userId, $year, true);
            $before = (float) $balance['remaining_days'];
            if ($before + $delta < 0) {
                throw new InvalidArgumentException('That adjustment would make the remaining balance negative.');
            }
            $this->db->prepare(
                'UPDATE hub_leave_entitlements
                 SET adjustment_days = adjustment_days + ?, updated_by_user_id = ?
                 WHERE user_id = ? AND leave_year = ?'
            )->execute([$delta, $actor['id'], $userId, $year]);
            $this->balanceAudit($userId, $year, 'manual_adjustment', $delta, $before, $before + $delta, null, (int) $actor['id'], $note ?: 'Manual balance adjustment');
            $this->notifications->create(
                $userId,
                'leave_balance',
                'Leave balance updated',
                sprintf('Your %d leave balance was adjusted by %s%s day%s. New balance: %s.', $year, $delta > 0 ? '+' : '', $this->number($delta), abs($delta) === 1.0 ? '' : 's', $this->number($before + $delta)),
                '/leave',
                (int) $actor['id']
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->balance($userId, $year);
    }

    public function saveReplenishmentSchedule(
        int $userId,
        float $allowanceDays,
        string $runAt,
        bool $carryOver,
        bool $recurringAnnually,
        string $note,
        array $actor
    ): array {
        $allowanceDays = round($allowanceDays, 2);
        if ($allowanceDays <= 0 || $allowanceDays > 365) {
            throw new InvalidArgumentException('Enter a replenished allowance between 0.25 and 365 days.');
        }
        $runAtLocal = $this->localDateTime($runAt);
        if ($runAtLocal <= new DateTimeImmutable('now', $this->timezone)) {
            throw new InvalidArgumentException('Choose a replenishment date and time in the future.');
        }
        $this->assertActiveUser($userId);
        $note = mb_substr(trim($note), 0, 500);
        $runAtUtc = $runAtLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->db->prepare(
            "INSERT INTO hub_leave_replenishment_schedules
                (user_id, allowance_days, next_run_at, carry_over, recurring_annually, status,
                 note, created_by_user_id, updated_by_user_id)
             VALUES (?, ?, ?, ?, ?, 'active', ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                allowance_days = VALUES(allowance_days), next_run_at = VALUES(next_run_at),
                carry_over = VALUES(carry_over), recurring_annually = VALUES(recurring_annually),
                status = 'active', note = VALUES(note), updated_by_user_id = VALUES(updated_by_user_id)"
        )->execute([
            $userId,
            $allowanceDays,
            $runAtUtc,
            $carryOver ? 1 : 0,
            $recurringAnnually ? 1 : 0,
            $note === '' ? null : $note,
            (int) $actor['id'],
            (int) $actor['id'],
        ]);

        if ($userId !== (int) $actor['id']) {
            $detail = $carryOver ? ' Unused available days from the previous leave year will carry over.' : '';
            $detail .= $recurringAnnually ? ' This will repeat annually.' : '';
            $this->notifications->create(
                $userId,
                'leave_balance',
                'Leave replenishment scheduled',
                sprintf(
                    'Your allowance will replenish to %s days on %s.%s',
                    $this->number($allowanceDays),
                    $runAtLocal->format('j M Y, H:i'),
                    $detail
                ),
                '/leave',
                (int) $actor['id']
            );
        }

        return $this->replenishmentSchedule($userId)
            ?? throw new InvalidArgumentException('The replenishment schedule could not be saved.');
    }

    public function cancelReplenishmentSchedule(int $userId, array $actor): void
    {
        $this->assertActiveUser($userId);
        $statement = $this->db->prepare(
            "UPDATE hub_leave_replenishment_schedules
             SET status = 'cancelled', updated_by_user_id = ?
             WHERE user_id = ? AND status = 'active'"
        );
        $statement->execute([(int) $actor['id'], $userId]);
        if ($statement->rowCount() !== 1) {
            throw new InvalidArgumentException('That person has no active replenishment schedule.');
        }
        if ($userId !== (int) $actor['id']) {
            $this->notifications->create(
                $userId,
                'leave_balance',
                'Leave replenishment cancelled',
                'Your scheduled leave allowance replenishment has been cancelled.',
                '/leave',
                (int) $actor['id']
            );
        }
    }

    /**
     * Apply due schedules without delaying a normal request when another PHP
     * worker is already processing them. The named database lock also prevents
     * the same replenishment being applied twice by simultaneous live requests.
     */
    public function processDueReplenishments(): int
    {
        $lock = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute(['erc_hub_leave_replenishments']);
        if ((int) $lock->fetchColumn() !== 1) {
            return 0;
        }

        $processed = 0;
        $utc = new DateTimeZone('UTC');
        $nowUtc = new DateTimeImmutable('now', $utc);
        try {
            $due = $this->db->prepare(
                "SELECT user_id
                 FROM hub_leave_replenishment_schedules
                 WHERE status = 'active' AND next_run_at <= ?
                 ORDER BY next_run_at, user_id
                 LIMIT 50"
            );
            $due->execute([$nowUtc->format('Y-m-d H:i:s')]);
            $userIds = array_map('intval', $due->fetchAll(PDO::FETCH_COLUMN));

            foreach ($userIds as $userId) {
                $this->db->beginTransaction();
                try {
                    $scheduleStatement = $this->db->prepare(
                        'SELECT * FROM hub_leave_replenishment_schedules WHERE user_id = ? FOR UPDATE'
                    );
                    $scheduleStatement->execute([$userId]);
                    $schedule = $scheduleStatement->fetch();
                    if (!$schedule
                        || $schedule['status'] !== 'active'
                        || (string) $schedule['next_run_at'] > $nowUtc->format('Y-m-d H:i:s')) {
                        $this->db->commit();
                        continue;
                    }

                    $userStatement = $this->db->prepare(
                        'SELECT id FROM users WHERE id = ? AND active = 1 FOR UPDATE'
                    );
                    $userStatement->execute([$userId]);
                    if (!$userStatement->fetch()) {
                        $this->db->prepare(
                            "UPDATE hub_leave_replenishment_schedules SET status = 'cancelled' WHERE user_id = ?"
                        )->execute([$userId]);
                        $this->db->commit();
                        continue;
                    }

                    $scheduledUtc = new DateTimeImmutable((string) $schedule['next_run_at'], $utc);
                    $scheduledLocal = $scheduledUtc->setTimezone($this->timezone);
                    $leaveYear = (int) $scheduledLocal->format('Y');
                    $allowance = (float) $schedule['allowance_days'];
                    $carry = !empty($schedule['carry_over'])
                        ? $this->previousAvailableBalance($userId, $leaveYear - 1)
                        : 0.0;

                    $this->ensureEntitlement($userId, $leaveYear);
                    $balance = $this->balance($userId, $leaveYear, true);
                    $before = $balance['remaining_days'];
                    $after = $allowance + $carry - $balance['advance_used_days'];
                    $actorId = $schedule['updated_by_user_id'] === null
                        ? ($schedule['created_by_user_id'] === null ? null : (int) $schedule['created_by_user_id'])
                        : (int) $schedule['updated_by_user_id'];
                    $this->db->prepare(
                        'UPDATE hub_leave_entitlements
                         SET allowance_days = ?, adjustment_days = ?, used_days = advance_used_days, updated_by_user_id = ?
                         WHERE user_id = ? AND leave_year = ?'
                    )->execute([$allowance, $carry, $actorId, $userId, $leaveYear]);
                    $this->resetRotaLeaveCharges($userId, $leaveYear);

                    $auditNote = sprintf('Scheduled replenishment to %s days', $this->number($allowance));
                    if ($carry > 0) {
                        $auditNote .= sprintf('; %s unused day%s carried over from %d', $this->number($carry), $carry === 1.0 ? '' : 's', $leaveYear - 1);
                    }
                    $savedNote = trim((string) ($schedule['note'] ?? ''));
                    if ($savedNote !== '') {
                        $auditNote .= '. ' . $savedNote;
                    }
                    if ($balance['advance_used_days'] > 0.0) {
                        $auditNote = sprintf('%s days already used in advance. ', $this->number($balance['advance_used_days'])) . $auditNote;
                    }
                    $this->balanceAudit(
                        $userId,
                        $leaveYear,
                        'scheduled_replenishment',
                        $after - $before,
                        $before,
                        $after,
                        null,
                        $actorId,
                        $auditNote
                    );

                    $message = sprintf('Your %d leave allowance has replenished to %s days.', $leaveYear, $this->number($allowance));
                    if ($carry > 0) {
                        $message .= sprintf(' %s unused day%s carried over.', $this->number($carry), $carry === 1.0 ? '' : 's');
                    }
                    if ($balance['advance_used_days'] > 0.0 || $carry > 0.0) {
                        $message .= sprintf(' You have %s days remaining.', $this->number($after));
                    }
                    $this->notifications->create($userId, 'leave_balance', 'Leave allowance replenished', $message, '/leave', $actorId);

                    $recurring = !empty($schedule['recurring_annually']);
                    $nextRunUtc = $recurring
                        ? $scheduledLocal->add(new DateInterval('P1Y'))->setTimezone($utc)->format('Y-m-d H:i:s')
                        : (string) $schedule['next_run_at'];
                    $this->db->prepare(
                        "UPDATE hub_leave_replenishment_schedules
                         SET status = ?, next_run_at = ?, last_run_at = ?, last_run_leave_year = ?
                         WHERE user_id = ?"
                    )->execute([
                        $recurring ? 'active' : 'completed',
                        $nextRunUtc,
                        $nowUtc->format('Y-m-d H:i:s'),
                        $leaveYear,
                        $userId,
                    ]);
                    $this->db->commit();
                    $processed++;
                } catch (Throwable $throwable) {
                    if ($this->db->inTransaction()) {
                        $this->db->rollBack();
                    }
                    error_log(sprintf('Leave replenishment for user %d failed: %s', $userId, $throwable->getMessage()));
                }
            }
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute(['erc_hub_leave_replenishments']);
        }
        return $processed;
    }

    public function replenishEveryone(int $year, array $actor): int
    {
        $this->validateYear($year);
        $users = $this->db->query('SELECT id FROM users WHERE active = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $this->db->beginTransaction();
        try {
            foreach ($users as $rawUserId) {
                $userId = (int) $rawUserId;
                $this->ensureEntitlement($userId, $year);
                $balance = $this->balance($userId, $year, true);
                $before = $balance['remaining_days'];
                $after = 28.0 - $balance['advance_used_days'];
                $this->db->prepare(
                    'UPDATE hub_leave_entitlements
                     SET allowance_days = 28.00, adjustment_days = 0.00, used_days = advance_used_days, updated_by_user_id = ?
                     WHERE user_id = ? AND leave_year = ?'
                )->execute([$actor['id'], $userId, $year]);
                $this->resetRotaLeaveCharges($userId, $year);
                $replenishmentNote = 'Allowance replenished to 28 days.';
                if ($balance['advance_used_days'] > 0.0) {
                    $replenishmentNote .= sprintf(' %s days already used in advance.', $this->number($balance['advance_used_days']));
                }
                $this->balanceAudit($userId, $year, 'annual_replenishment', $after - $before, $before, $after, null, (int) $actor['id'], $replenishmentNote);
                if ($userId !== (int) $actor['id']) {
                    $message = sprintf('Your %d leave allowance has been replenished to 28 days. You have %s days remaining.', $year, $this->number($after));
                    $this->notifications->create($userId, 'leave_balance', 'Annual leave replenished', $message, '/leave', (int) $actor['id']);
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return count($users);
    }

    private function requestsForUser(int $userId, int $limit): array
    {
        $statement = $this->db->prepare($this->requestSelect() . ' WHERE r.user_id = ? ORDER BY r.created_at DESC LIMIT ' . (int) $limit);
        $statement->execute([$userId]);
        return $this->normaliseRequests($statement->fetchAll());
    }

    private function allRequests(int $limit): array
    {
        $statement = $this->db->query(
            $this->requestSelect() . "
            ORDER BY CASE r.status WHEN 'pending' THEN 1 WHEN 'conditional' THEN 2 WHEN 'approved' THEN 3 ELSE 4 END,
                     decision_at DESC,
                     CASE WHEN r.status NOT IN ('pending', 'conditional') THEN r.id END DESC,
                     r.start_date, r.created_at DESC
            LIMIT " . (int) $limit
        );
        $requests = $this->normaliseRequests($statement->fetchAll());
        $decisionBalances = $this->decisionBalancesForRequests($requests);
        foreach ($requests as &$request) {
            $request['decision_balances'] = $decisionBalances[$request['id']] ?? [];
        }
        unset($request);
        return $requests;
    }

    private function decisionBalancesForRequests(array $requests): array
    {
        $outcomes = [
            'leave_approved' => 'approved',
            'leave_advance_approved' => 'approved',
            'leave_cancelled' => 'cancelled',
            'leave_advance_cancelled' => 'cancelled',
            'leave_declined' => 'declined',
            'leave_withdrawn' => 'withdrawn',
        ];
        $finalStatuses = array_unique($outcomes);
        $decided = array_filter(array_column($requests, 'status', 'id'),
            static fn (string $status): bool => in_array($status, $finalStatuses, true));
        if ($decided === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($decided), '?'));
        $statement = $this->db->prepare(
            "SELECT leave_request_id, leave_year, action, balance_before, balance_after
             FROM hub_leave_balance_audit
             WHERE leave_request_id IN ($placeholders)
             ORDER BY leave_year ASC, id DESC"
        );
        $statement->execute(array_keys($decided));
        $balances = [];
        foreach ($statement->fetchAll() as $row) {
            $id = (int) $row['leave_request_id'];
            $year = (int) $row['leave_year'];
            if (($outcomes[$row['action']] ?? null) === $decided[$id]) {
                $balances[$id][$year] ??= [
                    'before' => (float) $row['balance_before'],
                    'after' => (float) $row['balance_after'],
                ];
            }
        }
        return $balances;
    }

    private function request(int $requestId, ?int $userId = null): array
    {
        $sql = $this->requestSelect() . ' WHERE r.id = ?';
        $params = [$requestId];
        if ($userId !== null) {
            $sql .= ' AND r.user_id = ?';
            $params[] = $userId;
        }
        $statement = $this->db->prepare($sql . ' LIMIT 1');
        $statement->execute($params);
        $request = $statement->fetch();
        if (!$request) {
            throw new InvalidArgumentException('Leave request not found.');
        }
        return $this->normaliseRequests([$request])[0];
    }

    private function requestSelect(): string
    {
        $pendingDays = $this->pendingDaysSql('r.user_id', 'r.leave_year');
        $decisionAt = "CASE r.status
            WHEN 'pending' THEN NULL
            WHEN 'conditional' THEN NULL
            WHEN 'approved' THEN COALESCE(r.condition_responded_at, r.reviewed_at, r.created_at)
            WHEN 'withdrawn' THEN COALESCE(r.condition_responded_at, r.updated_at, r.created_at)
            ELSE COALESCE(r.reviewed_at, r.updated_at, r.created_at)
        END";
        return "SELECT r.id, r.user_id, r.leave_year,
                       DATE_FORMAT(r.start_date, '%Y-%m-%d') AS start_date,
                       DATE_FORMAT(r.end_date, '%Y-%m-%d') AS end_date,
                       r.requested_days, r.next_year_days, COALESCE(r.reason, '') AS reason, r.status,
                       COALESCE(r.supervisor_note, '') AS supervisor_note,
                       r.reviewed_by_user_id, reviewer.display_name AS reviewer_name,
                       COALESCE(entitlement.allowance_days + entitlement.adjustment_days - entitlement.used_days, 28) AS balance_remaining_days,
                       $pendingDays AS balance_pending_days,
                       u.username, u.display_name, COALESCE(u.initials, '') AS initials,
                       COALESCE(u.avatar_colour, '') AS avatar_colour, u.position,
                       EXISTS(SELECT 1 FROM rota_staff rs WHERE rs.user_id = r.user_id AND rs.active = 1) AS rota_linked,
                       DATE_FORMAT(r.reviewed_at, '%Y-%m-%dT%H:%i:%sZ') AS reviewed_at,
                       DATE_FORMAT($decisionAt, '%Y-%m-%dT%H:%i:%sZ') AS decision_at,
                       DATE_FORMAT(r.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at
                FROM hub_leave_requests r
                JOIN users u ON u.id = r.user_id
                LEFT JOIN users reviewer ON reviewer.id = r.reviewed_by_user_id
                LEFT JOIN hub_leave_entitlements entitlement ON entitlement.user_id = r.user_id AND entitlement.leave_year = r.leave_year";
    }

    private function normaliseRequests(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $requestIds = array_map('intval', array_column($requests, 'id'));
        $periodsByRequest = $this->periodsForRequestIds($requestIds);
        $bookedHolidaysByRequest = $this->bookedBankHolidaysForRequestIds($requestIds);
        $rotaPreviewByRequest = $this->rotaPreviewForRequests($requests, $periodsByRequest);
        $shiftSnapshots = $this->employeeShifts?->snapshots($requestIds) ?? [];
        foreach ($requests as &$request) {
            foreach (['id', 'user_id', 'leave_year'] as $field) {
                $request[$field] = (int) $request[$field];
            }
            $request['requested_days'] = (float) $request['requested_days'];
            $request['next_year_days'] = (float) $request['next_year_days'];
            $request['leave_year_days'] = round($request['requested_days'] - $request['next_year_days'], 2);
            $request['advance_token'] = $request['next_year_days'] > 0.0 ? $this->requestAdvanceToken($request) : null;
            $request['balance_remaining_days'] = (float) $request['balance_remaining_days'];
            $request['balance_pending_days'] = (float) $request['balance_pending_days'];
            $request['balance_available_days'] = $request['balance_remaining_days'] - $request['balance_pending_days'];
            $request['rota_linked'] = (bool) $request['rota_linked'];
            $request['periods'] = $periodsByRequest[$request['id']] ?? [[
                'start_date' => $request['start_date'],
                'end_date' => $request['end_date'],
            ]];
            $request['booked_bank_holidays'] = $bookedHolidaysByRequest[$request['id']] ?? [];
            $request['shift_snapshot'] = $shiftSnapshots[$request['id']] ?? null;
            $request['date_summary'] = $this->dateSummary($request['periods']);
            $request['rota_preview'] = $rotaPreviewByRequest[$request['id']] ?? [
                'days' => [],
                'total_calendar_days' => 0,
                'truncated_days' => 0,
            ];
        }
        unset($request);
        return $requests;
    }

    /**
     * Build a deliberately shallow rota snapshot for each request. The cards only
     * carry the first 42 calendar dates, but every requested block contributes to
     * the date total so the UI can clearly disclose anything not shown.
     */
    private function rotaPreviewForRequests(array $requests, array $periodsByRequest): array
    {
        $previewLimit = 42;
        $requestDateMeta = [];
        $uniqueDates = [];
        $userIds = [];

        foreach ($requests as $request) {
            $requestId = (int) $request['id'];
            $userId = (int) $request['user_id'];
            $userIds[$userId] = true;
            $periods = $periodsByRequest[$requestId] ?? [[
                'start_date' => (string) $request['start_date'],
                'end_date' => (string) $request['end_date'],
            ]];
            $days = [];
            $totalCalendarDays = 0;
            foreach ($periods as $periodIndex => $period) {
                $cursor = new DateTimeImmutable((string) $period['start_date'], $this->timezone);
                $end = new DateTimeImmutable((string) $period['end_date'], $this->timezone);
                $firstInBlock = true;
                while ($cursor <= $end) {
                    $date = $cursor->format('Y-m-d');
                    ++$totalCalendarDays;
                    if (count($days) < $previewLimit) {
                        $days[] = [
                            'date' => $date,
                            'block_number' => $periodIndex + 1,
                            'starts_block' => $firstInBlock,
                        ];
                        $uniqueDates[$date] = true;
                    }
                    $firstInBlock = false;
                    $cursor = $cursor->add(new DateInterval('P1D'));
                }
            }
            $requestDateMeta[$requestId] = [
                'user_id' => $userId,
                'days' => $days,
                'total_calendar_days' => $totalCalendarDays,
            ];
        }

        if ($uniqueDates === []) {
            return [];
        }

        $dates = array_keys($uniqueDates);
        sort($dates, SORT_STRING);
        $datePlaceholders = implode(',', array_fill(0, count($dates), '?'));

        $coverageStatement = $this->db->prepare(
            "SELECT DATE_FORMAT(re.shift_date, '%Y-%m-%d') AS shift_date,
                    COUNT(DISTINCT CASE WHEN st.rota_effect = 'day' AND rsa.is_vacant = 0 THEN re.staff_id END) AS days_on_duty,
                    COUNT(DISTINCT CASE WHEN st.rota_effect = 'night' AND rsa.is_vacant = 0 THEN re.staff_id END) AS nights_on_duty
             FROM rota_entries re
             JOIN rota_shift_types st ON st.id = re.shift_type_id
             JOIN rota_staff rs ON rs.id = re.staff_id AND rs.active = 1
             LEFT JOIN rota_staff_assignments rsa
               ON rsa.staff_id = re.staff_id
              AND rsa.starts_on <= re.shift_date
              AND (rsa.ends_on IS NULL OR rsa.ends_on >= re.shift_date)
             WHERE re.shift_date IN ($datePlaceholders)
               AND st.rota_effect IN ('day', 'night')
             GROUP BY re.shift_date"
        );
        $coverageStatement->execute($dates);
        $coverageByDate = [];
        foreach ($coverageStatement->fetchAll() as $coverage) {
            $coverageByDate[(string) $coverage['shift_date']] = [
                'days_on_duty' => (int) $coverage['days_on_duty'],
                'nights_on_duty' => (int) $coverage['nights_on_duty'],
            ];
        }

        $userIds = array_keys($userIds);
        $userPlaceholders = implode(',', array_fill(0, count($userIds), '?'));
        $shiftStatement = $this->db->prepare(
            "SELECT rsa.user_id, DATE_FORMAT(re.shift_date, '%Y-%m-%d') AS shift_date,
                    COALESCE(NULLIF(TRIM(re.display_code), ''), st.code) AS display_code,
                    st.name, st.rota_effect, st.color, st.text_color,
                    COALESCE(re.note, '') AS note, re.confirmed,
                    rsa.starts_on, rsa.id AS assignment_id
             FROM rota_entries re
             JOIN rota_shift_types st ON st.id = re.shift_type_id
             JOIN rota_staff rs ON rs.id = re.staff_id AND rs.active = 1
             JOIN rota_staff_assignments rsa
               ON rsa.staff_id = re.staff_id
              AND rsa.starts_on <= re.shift_date
              AND (rsa.ends_on IS NULL OR rsa.ends_on >= re.shift_date)
              AND rsa.is_vacant = 0
             WHERE rsa.user_id IN ($userPlaceholders)
               AND re.shift_date IN ($datePlaceholders)
             ORDER BY rsa.user_id, re.shift_date, rsa.starts_on DESC, rsa.id DESC"
        );
        $shiftStatement->execute([...$userIds, ...$dates]);
        $shiftByUserDate = [];
        foreach ($shiftStatement->fetchAll() as $shift) {
            $key = (int) $shift['user_id'] . ':' . $shift['shift_date'];
            if (isset($shiftByUserDate[$key])) {
                continue;
            }
            $shiftByUserDate[$key] = [
                'code' => (string) $shift['display_code'],
                'name' => (string) $shift['name'],
                'effect' => (string) $shift['rota_effect'],
                'color' => (string) $shift['color'],
                'text_color' => (string) $shift['text_color'],
                'has_note' => trim((string) $shift['note']) !== '',
                'confirmed' => (bool) $shift['confirmed'],
            ];
        }

        $holidayStatement = $this->db->prepare(
            "SELECT DATE_FORMAT(holiday_date, '%Y-%m-%d') AS holiday_date, title
             FROM rota_bank_holidays
             WHERE holiday_date IN ($datePlaceholders)"
        );
        $holidayStatement->execute($dates);
        $holidaysByDate = [];
        foreach ($holidayStatement->fetchAll() as $holiday) {
            $holidaysByDate[(string) $holiday['holiday_date']] = (string) $holiday['title'];
        }

        $requestedDatesByRequest = $this->requestedLeaveDatesForRequestIds(array_keys($requestDateMeta));
        $previews = [];
        foreach ($requestDateMeta as $requestId => $meta) {
            $previewDays = [];
            foreach ($meta['days'] as $dayMeta) {
                $date = (string) $dayMeta['date'];
                $dateObject = new DateTimeImmutable($date, $this->timezone);
                $coverage = $coverageByDate[$date] ?? ['days_on_duty' => 0, 'nights_on_duty' => 0];
                $requestedDate = $requestedDatesByRequest[$requestId][$date] ?? null;
                $previewDays[] = $dayMeta + [
                    'weekday' => strtoupper($dateObject->format('D')),
                    'day_number' => (int) $dateObject->format('j'),
                    'month' => strtoupper($dateObject->format('M')),
                    'is_weekend' => (int) $dateObject->format('N') >= 6,
                    'is_requested_leave_day' => $requestedDate !== null,
                    'is_booked_bank_holiday' => $requestedDate === true,
                    'bank_holiday_title' => $holidaysByDate[$date] ?? null,
                    'shift' => $shiftByUserDate[$meta['user_id'] . ':' . $date] ?? null,
                    'days_on_duty' => $coverage['days_on_duty'],
                    'nights_on_duty' => $coverage['nights_on_duty'],
                ];
            }
            $previews[$requestId] = [
                'days' => $previewDays,
                'total_calendar_days' => $meta['total_calendar_days'],
                'truncated_days' => max(0, $meta['total_calendar_days'] - count($previewDays)),
            ];
        }

        return $previews;
    }

    private function requestedLeaveDatesForRequestIds(array $requestIds): array
    {
        $requestIds = array_values(array_unique(array_filter(array_map('intval', $requestIds), static fn (int $id): bool => $id > 0)));
        if ($requestIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
        $statement = $this->db->prepare(
            "SELECT request_id, DATE_FORMAT(leave_date, '%Y-%m-%d') AS leave_date, is_bank_holiday
             FROM hub_leave_request_days
             WHERE request_id IN ($placeholders)"
        );
        $statement->execute($requestIds);
        $dates = [];
        foreach ($statement->fetchAll() as $day) {
            $dates[(int) $day['request_id']][(string) $day['leave_date']] = (bool) $day['is_bank_holiday'];
        }
        return $dates;
    }

    private function periodsForRequestIds(array $requestIds): array
    {
        $requestIds = array_values(array_unique(array_filter(array_map('intval', $requestIds), static fn (int $id): bool => $id > 0)));
        if ($requestIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
        $statement = $this->db->prepare(
            "SELECT request_id,
                    DATE_FORMAT(start_date, '%Y-%m-%d') AS start_date,
                    DATE_FORMAT(end_date, '%Y-%m-%d') AS end_date
             FROM hub_leave_request_periods
             WHERE request_id IN ($placeholders)
             ORDER BY request_id, sort_order, start_date"
        );
        $statement->execute($requestIds);
        $periods = [];
        foreach ($statement->fetchAll() as $period) {
            $requestId = (int) $period['request_id'];
            unset($period['request_id']);
            $periods[$requestId][] = $period;
        }
        return $periods;
    }

    private function bookedBankHolidaysForRequestIds(array $requestIds): array
    {
        $requestIds = array_values(array_unique(array_filter(array_map('intval', $requestIds), static fn (int $id): bool => $id > 0)));
        if ($requestIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
        $statement = $this->db->prepare(
            "SELECT d.request_id, DATE_FORMAT(d.leave_date, '%Y-%m-%d') AS holiday_date,
                    COALESCE(h.title, 'Bank Holiday') AS title
             FROM hub_leave_request_days d
             LEFT JOIN rota_bank_holidays h ON h.holiday_date = d.leave_date
             WHERE d.request_id IN ($placeholders)
               AND d.is_bank_holiday = 1
             ORDER BY d.request_id, d.leave_date"
        );
        $statement->execute($requestIds);
        $holidays = [];
        foreach ($statement->fetchAll() as $holiday) {
            $requestId = (int) $holiday['request_id'];
            unset($holiday['request_id']);
            $holidays[$requestId][] = $holiday;
        }
        return $holidays;
    }

    private function dateSummaryForRequest(array $request): string
    {
        $periods = $this->periodsForRequestIds([(int) $request['id']]);
        return $this->dateSummary($periods[(int) $request['id']] ?? [[
            'start_date' => (string) $request['start_date'],
            'end_date' => (string) $request['end_date'],
        ]]);
    }

    private function dateSummary(array $periods): string
    {
        return implode(' · ', array_map(function (array $period): string {
            $start = $this->friendlyDate((string) $period['start_date']);
            $end = $this->friendlyDate((string) $period['end_date']);
            return $start === $end ? $start : $start . ' – ' . $end;
        }, $periods));
    }

    private function lockedRequest(int $requestId): array
    {
        $owner = $this->db->prepare('SELECT user_id FROM hub_leave_requests WHERE id = ?');
        $owner->execute([$requestId]);
        $userId = (int) $owner->fetchColumn();
        if (!$userId) {
            throw new InvalidArgumentException('Leave request not found.');
        }
        $this->lockLeaveAccount($userId);
        $statement = $this->db->prepare('SELECT * FROM hub_leave_requests WHERE id = ? FOR UPDATE');
        $statement->execute([$requestId]);
        $request = $statement->fetch();
        if (!$request) {
            throw new InvalidArgumentException('Leave request not found.');
        }
        return $request;
    }

    private function balance(int $userId, int $year, bool $lock = false): array
    {
        return $this->balanceIfSet($userId, $year, $lock)
            ?? throw new InvalidArgumentException('Leave entitlement could not be found.');
    }

    private function balanceIfSet(int $userId, int $year, bool $lock = false): ?array
    {
        $pendingDays = $this->pendingDaysSql('e.user_id', 'e.leave_year', $lock);
        $statement = $this->db->prepare(
            "SELECT e.allowance_days, e.adjustment_days, e.used_days, e.advance_used_days,
                    (e.allowance_days + e.adjustment_days - e.used_days) AS remaining_days,
                    $pendingDays AS pending_days
             FROM hub_leave_entitlements e WHERE e.user_id = ? AND e.leave_year = ?" . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute([$userId, $year]);
        $balance = $statement->fetch();
        if (!$balance) {
            return null;
        }
        foreach (['allowance_days', 'adjustment_days', 'used_days', 'advance_used_days', 'remaining_days', 'pending_days'] as $field) {
            $balance[$field] = (float) $balance[$field];
        }
        $balance['available_days'] = round($balance['remaining_days'] - $balance['pending_days'], 2);
        return $balance;
    }

    private function pendingDaysSql(string $user, string $year, bool $lock = false): string
    {
        $lockingRead = $lock ? ' FOR UPDATE' : '';
        return "COALESCE((
            SELECT SUM(CASE WHEN reserved.leave_year = $year
                THEN reserved.requested_days - reserved.next_year_days ELSE reserved.next_year_days END)
            FROM hub_leave_requests reserved
            WHERE reserved.user_id = $user AND reserved.leave_year BETWEEN ($year - 1) AND $year
              AND reserved.status IN ('pending', 'conditional')$lockingRead
        ), 0)";
    }

    private function lockLeaveAccount(int $userId): void
    {
        $lock = $this->db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $lock->execute([$userId]);
        if (!$lock->fetchColumn()) {
            throw new InvalidArgumentException('That user account could not be found.');
        }
    }

    private function requestAllocation(int $userId, int $year, int $days, bool $lock = false, bool $useNextYear = false): array
    {
        if ($lock) {
            $this->ensureEntitlement($userId, $year);
        }
        $available = max(0.0, $this->balanceIfSet($userId, $year, $lock)['available_days'] ?? 28.0);
        $yearDays = min((float) $days, $available);
        $advanceDays = round($days - $yearDays, 2);
        $nextYear = $year + 1;
        $nextAvailable = null;
        if ($advanceDays > 0.0 && in_array($nextYear, $this->supportedYears(), true)) {
            if ($lock && $useNextYear) {
                $this->ensureEntitlement($userId, $nextYear);
            }
            $nextBalance = $this->balanceIfSet($userId, $nextYear, $lock && $useNextYear)
                ?? ['remaining_days' => 28.0, 'used_days' => 0.0, 'pending_days' => 0.0];
            $nextAvailable = $this->advanceCapacity($userId, $nextYear, $nextBalance, $nextBalance['pending_days']);
        }
        return [
            'year' => $year,
            'requested_days' => $days,
            'year_available_days' => $available,
            'year_days' => $yearDays,
            'next_year' => $nextYear,
            'next_year_days' => $advanceDays,
            'next_year_available_days' => $nextAvailable,
            'can_use_next_year' => $advanceDays > 0.0 && $nextAvailable !== null && $advanceDays <= $nextAvailable,
            'token' => hash('sha256', implode('|', [$userId, $year, $yearDays, $advanceDays])),
        ];
    }

    private function advanceCapacity(int $userId, int $year, array $balance, float $reservedDays): float
    {
        $available = $balance['remaining_days'] - $reservedDays;
        $schedule = $this->replenishmentSchedule($userId);
        if ($schedule !== null) {
            $scheduledYear = (int) substr($schedule['run_at'], 0, 4);
            if ($scheduledYear === $year || ($schedule['recurring_annually'] && $scheduledYear < $year)) {
                $available = min($available, $schedule['allowance_days'] - $balance['used_days'] - $reservedDays);
            }
        }
        return max(0.0, round($available, 2));
    }

    private function requestAdvanceToken(array $request): string
    {
        return hash('sha256', implode('|', [
            (int) $request['id'],
            (int) $request['leave_year'],
            $this->number((float) $request['requested_days']),
            $this->number((float) $request['next_year_days']),
        ]));
    }

    private function matchesToken(string $expected, mixed $received): bool
    {
        return is_string($received) && hash_equals($expected, $received);
    }

    private function approveLockedRequest(array $request, array $actor, string $auditNote): void
    {
        if($this->employeeShifts&&$request['status']==='pending'){$this->employeeShifts->forUser((int)$request['user_id'],true);if($this->pendingShiftData((int)$request['id'],true)['changed'])throw new InvalidArgumentException('This employee’s shift changes the chargeable days. Review the pending request under Admin → Shifts before approving.');}
        $userId = (int) $request['user_id'];
        $requestId = (int) $request['id'];
        $this->assertNoRotaLeaveCharge($userId, array_keys($this->requestedLeaveDatesForRequestIds([$requestId])[$requestId] ?? []));
        foreach ($this->requestCharges($request) as $year => $days) {
            $this->ensureEntitlement($userId, $year);
            $balance = $this->balance($userId, $year, true);
            $capacity = $year === (int) $request['leave_year']
                ? $balance['remaining_days']
                : $this->advanceCapacity($userId, $year, $balance, 0.0);
            if ($days > $capacity) {
                throw new InvalidArgumentException(sprintf('This account no longer has enough leave remaining in %d for approval.', $year));
            }
            $this->changeRequestBalance($request, $year, $balance, -$days, true, (int) $actor['id'], $auditNote);
        }
        $this->applyToRota($request, $actor);
    }

    private function requestCharges(array $request): array
    {
        $year = (int) $request['leave_year'];
        $advanceDays = (float) $request['next_year_days'];
        $charges = [
            $year => round((float) $request['requested_days'] - $advanceDays, 2),
            $year + 1 => $advanceDays,
        ];
        return array_filter($charges, static fn (float $days): bool => $days > 0.0);
    }

    private function recordClosureBalances(array $request, string $status, int $actorId, string $note): void
    {
        $userId = (int) $request['user_id'];
        foreach (array_keys($this->requestCharges($request)) as $year) {
            $balance = $this->balanceIfSet($userId, $year, true);
            if ($balance !== null) {
                $days = $balance['remaining_days'];
                $this->balanceAudit($userId, $year, 'leave_' . $status, 0.0, $days, $days, (int) $request['id'], $actorId, $note);
            }
        }
    }

    private function changeRequestBalance(array $request, int $year, array $balance, float $amount, bool $approval, int $actorId, string $note): void
    {
        $isAdvance = $year !== (int) $request['leave_year'];
        $userId = (int) $request['user_id'];
        $this->db->prepare(
            'UPDATE hub_leave_entitlements
             SET used_days = used_days - ?, advance_used_days = advance_used_days - ?, updated_by_user_id = ?
             WHERE user_id = ? AND leave_year = ?'
        )->execute([$amount, $isAdvance ? $amount : 0.0, $actorId, $userId, $year]);
        $action = $isAdvance ? 'leave_advance_' : 'leave_';
        $action .= $approval ? 'approved' : 'cancelled';
        if ($isAdvance) {
            $note = sprintf('Advance against the %d allowance for %d leave. ', $year, $request['leave_year']) . $note;
        }
        $this->balanceAudit(
            $userId,
            $year,
            $action,
            $amount,
            $balance['remaining_days'],
            $balance['remaining_days'] + $amount,
            (int) $request['id'],
            $actorId,
            $note
        );
    }

    private function ensureEntitlement(int $userId, int $year): void
    {
        $this->db->prepare(
            'INSERT IGNORE INTO hub_leave_entitlements (user_id, leave_year, allowance_days) VALUES (?, ?, 28.00)'
        )->execute([$userId, $year]);
    }

    /**
     * @return array{periods: array<int, array{start: DateTimeImmutable, end: DateTimeImmutable}>, year: int, start: DateTimeImmutable, end: DateTimeImmutable}
     */
    private function normaliseRequestPeriods(array $payload): array
    {
        $rawPeriods = $payload['periods'] ?? [];
        if ($rawPeriods === []) {
            $rawPeriods = [[
                'start_date' => $payload['start_date'] ?? '',
                'end_date' => $payload['end_date'] ?? '',
            ]];
        }
        if (!is_array($rawPeriods)) {
            throw new InvalidArgumentException('Choose one or more valid date blocks.');
        }
        if (count($rawPeriods) > 12) {
            throw new InvalidArgumentException('A leave request can contain up to 12 date blocks.');
        }

        $today = new DateTimeImmutable('today', $this->timezone);
        $periods = [];
        $year = null;
        foreach (array_values($rawPeriods) as $index => $rawPeriod) {
            if (!is_array($rawPeriod)) {
                throw new InvalidArgumentException('Choose valid dates for every date block.');
            }
            $start = $this->date((string) ($rawPeriod['start_date'] ?? ''));
            $end = $this->date((string) ($rawPeriod['end_date'] ?? ''));
            if ($end < $start) {
                throw new InvalidArgumentException(sprintf('Date block %d ends before it starts.', $index + 1));
            }
            if ($start < $today) {
                throw new InvalidArgumentException('Leave requests cannot include dates in the past.');
            }
            if ($start->format('Y') !== $end->format('Y')) {
                throw new InvalidArgumentException('Each date block must stay within one leave year.');
            }
            $periodYear = (int) $start->format('Y');
            if ($year === null) {
                $year = $periodYear;
            } elseif ($year !== $periodYear) {
                throw new InvalidArgumentException('All date blocks in one request must use the same leave year.');
            }
            $periods[] = ['start' => $start, 'end' => $end];
        }

        usort($periods, static fn (array $left, array $right): int => $left['start'] <=> $right['start']);
        foreach ($periods as $index => $period) {
            if ($index > 0 && $period['start'] <= $periods[$index - 1]['end']) {
                throw new InvalidArgumentException('Date blocks cannot overlap. Combine adjoining dates or move one of the blocks.');
            }
        }
        $start = $periods[0]['start'];
        $end = $periods[count($periods) - 1]['end'];
        if ($end->diff($start)->days > 366) {
            throw new InvalidArgumentException('All date blocks must fit within a single leave year.');
        }
        $this->validateYear((int) $year);
        return ['periods' => $periods, 'year' => (int) $year, 'start' => $start, 'end' => $end];
    }

    /** @return array<string, array{date: string, title: string}> */
    private function bankHolidaysForPeriods(array $periods): array
    {
        $first = $periods[0]['start'];
        $last = $periods[count($periods) - 1]['end'];
        $holidayStatement = $this->db->prepare(
            'SELECT DATE_FORMAT(holiday_date, "%Y-%m-%d") AS holiday_date, title FROM rota_bank_holidays
             WHERE holiday_date BETWEEN ? AND ?'
        );
        $holidayStatement->execute([$first->format('Y-m-d'), $last->format('Y-m-d')]);
        $holidays = [];
        foreach ($holidayStatement->fetchAll() as $holiday) {
            $date = (string) $holiday['holiday_date'];
            foreach ($periods as $period) {
                if ($date >= $period['start']->format('Y-m-d') && $date <= $period['end']->format('Y-m-d')) {
                    $holidays[$date] = ['date' => $date, 'title' => (string) $holiday['title']];
                    break;
                }
            }
        }
        ksort($holidays, SORT_STRING);
        return $holidays;
    }

    /** @return string[] */
    private function selectedBankHolidays(array $payload, array $holidays): array
    {
        $dates = $this->normaliseBankHolidaySelection($payload['bank_holiday_dates'] ?? []);
        foreach ($dates as $date) {
            if (!isset($holidays[$date])) {
                throw new InvalidArgumentException('A selected Bank Holiday is outside the chosen date blocks or is no longer marked as a Bank Holiday.');
            }
        }
        return $dates;
    }

    /** @return string[] */
    private function normaliseBankHolidaySelection(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [];
        }
        if (!is_array($value) || count($value) > 24) {
            throw new InvalidArgumentException('Choose valid Bank Holidays for this request.');
        }
        $dates = [];
        foreach ($value as $date) {
            if (!is_string($date)) {
                throw new InvalidArgumentException('Choose valid Bank Holidays for this request.');
            }
            $normalised = $this->date(trim($date))->format('Y-m-d');
            $dates[$normalised] = true;
        }
        $dates = array_keys($dates);
        sort($dates, SORT_STRING);
        return $dates;
    }

    /** @param array<string, array{date: string, title: string}> $holidays @param array<string, bool> $bookedHolidaySet */
    private function leaveDays(DateTimeImmutable $start, DateTimeImmutable $end, array $holidays, array $bookedHolidaySet, ?array $profile = null): array
    {
        $days = [];
        for ($day = $start; $day <= $end; $day = $day->add(new DateInterval('P1D'))) {
            $date = $day->format('Y-m-d');
            if (!$this->isScheduledWorkingDate($date,$profile)) continue;
            // Office uses weekdays; Shift Work uses actual working Rota entries.
            if (!isset($holidays[$date]) || isset($bookedHolidaySet[$date])) {
                $days[] = $date;
            }
        }
        return $days;
    }

    private function eligibleBankHolidays(array $holidays, ?array $profile): array
    {
        return array_filter($holidays, fn(array $holiday): bool => $this->isScheduledWorkingDate($holiday['date'],$profile));
    }

    private function withRotaWorkingDates(?array $profile,int $userId,array $periods,bool $lock=false):?array
    {
        if(($profile['code']??null)==='shift')$profile['working_dates']=$this->employeeShifts->workingDates($userId,$periods[0]['start']->format('Y-m-d'),$periods[count($periods)-1]['end']->format('Y-m-d'),$lock);
        return $profile;
    }

    private function isScheduledWorkingDate(string $date,?array $profile):bool
    {
        if(($profile['code']??null)==='office')return (int)(new DateTimeImmutable($date))->format('N')<6;
        if(($profile['code']??null)==='shift')return isset($profile['working_dates'][$date]);
        return true;
    }

    private function shiftScheduleToken(?array $profile,array $holidays):string
    {
        return hash('sha256',json_encode([$profile,$holidays],JSON_THROW_ON_ERROR));
    }

    private function dateBreakdown(array $periods, array $holidays, ?array $profile): array
    {
        $days = [];
        foreach ($periods as $period) for ($day=$period['start']; $day<=$period['end']; $day=$day->add(new DateInterval('P1D'))) {
            $date=$day->format('Y-m-d'); $excluded=!$this->isScheduledWorkingDate($date,$profile);
            $days[]=['date'=>$date,'is_working_day'=>!$excluded,'is_bank_holiday'=>isset($holidays[$date]),'minutes'=>$excluded?0:($profile['minutes_per_shift']??null),'reason'=>$excluded?(($profile['code']??'')==='shift'?'No working shift on the Rota — not deducted':'Non-working day — not deducted'):(isset($holidays[$date])?'Bank Holiday — your choice':'Counts as one leave day')];
        }
        return $days;
    }

    private function applyToRota(array $request, array $actor): int
    {
        $staffStatement = $this->db->prepare(
            'SELECT rs.id, rsa.display_name
             FROM rota_staff_assignments rsa
             JOIN rota_staff rs ON rs.id = rsa.staff_id AND rs.active = 1
             WHERE rsa.user_id = ? AND rsa.is_vacant = 0
               AND rsa.starts_on <= ? AND (rsa.ends_on IS NULL OR rsa.ends_on >= ?)
             ORDER BY rsa.starts_on DESC, rsa.id DESC LIMIT 1'
        );
        $leaveType = $this->db->query(
            "SELECT id, code FROM rota_shift_types
             WHERE rota_effect = 'leave' AND active = 1
             ORDER BY sort_order, id LIMIT 1"
        )->fetch();
        if (!$leaveType) {
            throw new InvalidArgumentException('No active rota type is configured for approved leave.');
        }
        $days = $this->db->prepare('SELECT leave_date FROM hub_leave_request_days WHERE request_id = ? ORDER BY leave_date');
        $days->execute([(int) $request['id']]);
        $current = $this->db->prepare(
            'SELECT id, shift_type_id, display_code, text_size_px, wrap_text, work_start_time, work_end_time, work_shift_type, note, confirmed, extra_duty, shift_swap,
                    pattern_changed, pending_confirmation, updated_by_user_id
             FROM rota_entries WHERE staff_id = ? AND shift_date = ? FOR UPDATE'
        );
        $save = $this->db->prepare(
            "INSERT INTO rota_entries
                (staff_id, shift_date, shift_type_id, display_code, note, confirmed, extra_duty,
                 shift_swap, pattern_changed, pending_confirmation, updated_by_user_id)
             VALUES (?, ?, ?, ?, ?, 1, 0, 0, 0, 0, ?)
             ON DUPLICATE KEY UPDATE shift_type_id = VALUES(shift_type_id), display_code = VALUES(display_code),
                 work_start_time = NULL, work_end_time = NULL, work_shift_type = NULL,
                 note = VALUES(note), confirmed = 1, extra_duty = 0, shift_swap = 0,
                 pattern_changed = 0, pending_confirmation = 0, updated_by_user_id = VALUES(updated_by_user_id)"
        );
        $map = $this->db->prepare(
            'INSERT INTO hub_leave_rota_changes
                (leave_request_id, staff_id, leave_date, previous_entry_json, applied_entry_id)
             VALUES (?, ?, ?, ?, ?)'
        );
        $entryId = $this->db->prepare('SELECT id FROM rota_entries WHERE staff_id = ? AND shift_date = ?');
        $audit = $this->db->prepare(
            'INSERT INTO rota_audit_log (action, staff_id, shift_date, summary, actor_user_id, actor_username)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $shiftSwaps = new RotaShiftSwapRepository($this->db);
        $count = 0;
        foreach ($days->fetchAll(PDO::FETCH_COLUMN) as $date) {
            $staffStatement->execute([(int) $request['user_id'], $date, $date]);
            $staff = $staffStatement->fetch();
            if (!$staff) {
                continue;
            }
            $current->execute([(int) $staff['id'], $date]);
            $previous = $current->fetch();
            $snapshot = $previous ? json_encode($previous, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
            $marker = 'Approved leave #' . (int) $request['id'];
            $this->hoursTracker?->cancelRotaHours((int) $staff['id'], $date, $actor);
            if (!empty($previous['shift_swap'])) $shiftSwaps->unlinkEntry((int) $previous['id'], $actor);
            if ($previous) $this->daysOwedLinks?->unlinkMatching('re.id = ?', [(int) $previous['id']], $actor);
            $save->execute([
                (int) $staff['id'], $date, (int) $leaveType['id'], $leaveType['code'],
                $marker, (int) $actor['id'],
            ]);
            $entryId->execute([(int) $staff['id'], $date]);
            $appliedId = (int) $entryId->fetchColumn();
            $map->execute([(int) $request['id'], (int) $staff['id'], $date, $snapshot, $appliedId]);
            $audit->execute(['leave_approved', (int) $staff['id'], $date, $staff['display_name'] . ' set to approved leave', $actor['id'], $actor['username']]);
            $count++;
        }
        return $count;
    }

    private function restoreRota(array $request, array $actor): int
    {
        $changes = $this->db->prepare(
            'SELECT id, staff_id, leave_date, previous_entry_json, applied_entry_id
             FROM hub_leave_rota_changes WHERE leave_request_id = ? AND restored_at IS NULL FOR UPDATE'
        );
        $changes->execute([(int) $request['id']]);
        $current = $this->db->prepare(
            'SELECT id, note FROM rota_entries
             WHERE staff_id = ? AND shift_date = ? FOR UPDATE'
        );
        $delete = $this->db->prepare('DELETE FROM rota_entries WHERE staff_id = ? AND shift_date = ?');
        $restore = $this->db->prepare(
            'INSERT INTO rota_entries
                (staff_id, shift_date, shift_type_id, display_code, text_size_px, wrap_text, work_start_time, work_end_time, work_shift_type, note, confirmed, extra_duty,
                 shift_swap, pattern_changed, pending_confirmation, updated_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE shift_type_id = VALUES(shift_type_id), display_code = VALUES(display_code),
                 text_size_px = VALUES(text_size_px), wrap_text = VALUES(wrap_text),
                 work_start_time = VALUES(work_start_time), work_end_time = VALUES(work_end_time), work_shift_type = VALUES(work_shift_type),
                 note = VALUES(note), confirmed = VALUES(confirmed), extra_duty = VALUES(extra_duty),
                 shift_swap = VALUES(shift_swap), pattern_changed = VALUES(pattern_changed),
                 pending_confirmation = VALUES(pending_confirmation), updated_by_user_id = VALUES(updated_by_user_id)'
        );
        $mark = $this->db->prepare('UPDATE hub_leave_rota_changes SET restored_at = UTC_TIMESTAMP() WHERE id = ?');
        $audit = $this->db->prepare(
            'INSERT INTO rota_audit_log (action, staff_id, shift_date, summary, actor_user_id, actor_username)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $restored = 0;
        foreach ($changes->fetchAll() as $change) {
            $current->execute([(int) $change['staff_id'], $change['leave_date']]);
            $entry = $current->fetch();
            $ownsCell = $entry
                && (int) $entry['id'] === (int) $change['applied_entry_id']
                && $entry['note'] === 'Approved leave #' . (int) $request['id'];
            if ($ownsCell) {
                $previous = $change['previous_entry_json'] === null ? null : json_decode((string) $change['previous_entry_json'], true);
                if (!is_array($previous)) {
                    $delete->execute([(int) $change['staff_id'], $change['leave_date']]);
                } else {
                    $restore->execute([
                        (int) $change['staff_id'], $change['leave_date'], (int) $previous['shift_type_id'],
                        $previous['display_code'], $previous['text_size_px'] ?? null, (int) ($previous['wrap_text'] ?? true),
                        $previous['work_start_time'] ?? null, $previous['work_end_time'] ?? null, $previous['work_shift_type'] ?? null,
                        $previous['note'], (int) $previous['confirmed'],
                        (int) $previous['extra_duty'], (int) $previous['shift_swap'],
                        (int) $previous['pattern_changed'], (int) $previous['pending_confirmation'],
                        $actor['id'],
                    ]);
                }
                $audit->execute(['leave_cancelled', (int) $change['staff_id'], $change['leave_date'], 'Approved leave cancelled; rota cell restored', $actor['id'], $actor['username']]);
                $restored++;
            }
            $mark->execute([(int) $change['id']]);
        }
        return $restored;
    }

    private function balanceAudit(int $userId, int $year, string $action, float $amount, float $before, float $after, ?int $requestId, ?int $actorId, string $note): void
    {
        $this->db->prepare(
            'INSERT INTO hub_leave_balance_audit
                (user_id, leave_year, action, amount_days, balance_before, balance_after, leave_request_id, actor_user_id, note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$userId, $year, $action, $amount, $before, $after, $requestId, $actorId, mb_substr($note, 0, 500)]);
    }

    private function replenishmentSchedule(int $userId): ?array
    {
        $statement = $this->db->prepare(
            "SELECT allowance_days, next_run_at, carry_over, recurring_annually, COALESCE(note, '') AS note
             FROM hub_leave_replenishment_schedules
             WHERE user_id = ? AND status = 'active'
             LIMIT 1"
        );
        $statement->execute([$userId]);
        $schedule = $statement->fetch();
        if (!$schedule) {
            return null;
        }
        return [
            'allowance_days' => (float) $schedule['allowance_days'],
            'run_at' => $this->utcToLocalInput((string) $schedule['next_run_at']),
            'run_at_label' => $this->utcToLocalLabel((string) $schedule['next_run_at']),
            'carry_over' => (bool) $schedule['carry_over'],
            'recurring_annually' => (bool) $schedule['recurring_annually'],
            'note' => (string) $schedule['note'],
        ];
    }

    private function previousAvailableBalance(int $userId, int $year): float
    {
        return max(0.0, $this->balanceIfSet($userId, $year, true)['available_days'] ?? 0.0);
    }

    private function localDateTime(string $value): DateTimeImmutable
    {
        $value = trim($value);
        foreach (['!Y-m-d\TH:i', '!Y-m-d\TH:i:s'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value, $this->timezone);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date
                && (!is_array($errors) || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                && $date->format(str_contains($format, ':s') ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i') === $value) {
                return $date;
            }
        }
        throw new InvalidArgumentException('Choose a valid replenishment date and time.');
    }

    private function utcToLocalInput(string $value): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
            ->setTimezone($this->timezone)
            ->format('Y-m-d\TH:i');
    }

    private function utcToLocalLabel(string $value): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
            ->setTimezone($this->timezone)
            ->format('j M Y, H:i');
    }

    private function reviewerIds(): array
    {
        return array_map('intval', $this->db->query(
            "SELECT DISTINCT u.id
             FROM users u
             WHERE u.active = 1
               AND (
                   u.position = 'Administrator'
                   OR (
                       NOT EXISTS (
                           SELECT 1 FROM hub_user_capabilities denied
                           WHERE denied.user_id = u.id AND denied.capability = 'review_leave' AND denied.effect = 'deny'
                       )
                       AND (
                           EXISTS (
                               SELECT 1 FROM hub_position_capabilities pc
                               WHERE pc.position_name = u.position AND pc.capability = 'review_leave'
                           )
                           OR EXISTS (
                               SELECT 1 FROM hub_user_capabilities granted
                               WHERE granted.user_id = u.id AND granted.capability = 'review_leave' AND granted.effect = 'grant'
                           )
                       )
                   )
               )"
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    private function userName(int $userId): string
    {
        $statement = $this->db->prepare('SELECT COALESCE(NULLIF(display_name, ""), username) FROM users WHERE id = ?');
        $statement->execute([$userId]);
        return (string) ($statement->fetchColumn() ?: 'A team member');
    }

    private function assertActiveUser(int $userId): void
    {
        $statement = $this->db->prepare('SELECT COUNT(*) FROM users WHERE id = ? AND active = 1');
        $statement->execute([$userId]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new InvalidArgumentException('Choose an active user account.');
        }
    }

    private function date(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Choose valid leave dates.');
        }
        return $date;
    }

    private function supportedYears(): array
    {
        $current = (int) (new DateTimeImmutable('today', $this->timezone))->format('Y');
        return range($current - 2, $current + 3);
    }

    private function validateYear(int $year): void
    {
        if (!in_array($year, $this->supportedYears(), true)) {
            throw new InvalidArgumentException('Choose a supported leave year.');
        }
    }

    private function friendlyDate(string $date): string
    {
        return (new DateTimeImmutable($date, $this->timezone))->format('j M Y');
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
