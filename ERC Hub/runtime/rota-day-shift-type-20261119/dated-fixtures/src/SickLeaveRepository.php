<?php

declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/** Sick days are explicitly linked to rota cells, never deducted from annual leave. */
final class SickLeaveRepository
{
    private readonly DateTimeZone $timezone;

    public function __construct(
        private readonly PDO $db,
        string $timezone,
        private readonly ?LiveUpdateRepository $liveUpdates = null
    ) {
        $this->timezone = new DateTimeZone($timezone);
    }

    public static function canView(int $userId, array $actor): bool
    {
        return ($actor['position'] ?? '') !== 'Observer' && (
            $userId === (int) ($actor['id'] ?? 0)
            || ($actor['position'] ?? '') === 'Administrator'
            || !empty($actor['can_manage_leave_balances']) || !empty($actor['can_review_leave'])
        );
    }

    /** Resolve annual boundaries in Hub local time; clamp 29 February without drifting to March. */
    public function renewalPeriod(?array $schedule, ?string $asOf = null): array
    {
        $today = new DateTimeImmutable($asOf ?? 'today', $this->timezone);
        $year = (int) $today->format('Y');
        $configured = $schedule && in_array($schedule['status'], ['active', 'completed'], true);
        $anchor = $configured
            ? (new DateTimeImmutable($schedule['next_run_at'], new DateTimeZone('UTC')))->setTimezone($this->timezone)
            : $today->setDate($year, 1, 1);
        $boundary = static function (int $targetYear) use ($anchor): DateTimeImmutable {
            $first = $anchor->setDate($targetYear, (int) $anchor->format('n'), 1)->setTime(0, 0);
            return $first->setDate($targetYear, (int) $anchor->format('n'), min((int) $anchor->format('j'), (int) $first->format('t')));
        };
        $start = $boundary($year);
        if ($start > $today) $start = $boundary(--$year);
        $next = $boundary($year + 1);
        return [
            'start_date' => $start->format('Y-m-d'),
            'end_date' => $next->modify('-1 day')->format('Y-m-d'),
            'label' => $start->format('j M Y') . ' – ' . $next->modify('-1 day')->format('j M Y'),
            'uses_renewal_date' => (bool) $configured,
        ];
    }

    public function forUser(int $userId): array
    {
        return $this->summaries([$userId])[$userId];
    }

    /** Two bounded queries for all accounts, rather than querying once per balance row. */
    public function summaries(array $userIds, ?string $asOf = null): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if (!$userIds) return [];
        $schedules = $this->renewalSchedules($userIds);
        $today = (new DateTimeImmutable($asOf ?? 'today', $this->timezone))->format('Y-m-d');
        $periods = [];
        foreach ($userIds as $userId) {
            $periods[$userId] = $this->renewalPeriod($schedules[$userId] ?? null, $today);
        }
        return $this->summariesForPeriods($periods, $today);
    }

    public function renewalSchedules(array $userIds): array
    {
        if (!$userIds) return [];
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $schedules = $this->db->prepare("SELECT user_id, next_run_at, status FROM hub_leave_replenishment_schedules WHERE user_id IN ($placeholders)");
        $schedules->execute($userIds);
        $byUser = [];
        foreach ($schedules->fetchAll() as $schedule) $byUser[(int) $schedule['user_id']] = $schedule;
        return $byUser;
    }

    /** Summarise one chosen period per account, classifying scheduled days against today's date. */
    public function summariesForPeriods(array $periods, string $today): array
    {
        if (!$periods) return [];
        $result = array_map(static fn (array $period): array => $period + ['used_days' => 0, 'scheduled_days' => 0, 'entries' => []], $periods);
        $days = $this->countedDays(
            array_keys($periods), min(array_column($periods, 'start_date')), max(array_column($periods, 'end_date'))
        );
        foreach ($days as $day) {
            $userId = (int) $day['user_id'];
            $date = (string) $day['shift_date'];
            if ($date < $result[$userId]['start_date'] || $date > $result[$userId]['end_date']) continue;
            $scheduled = $date > $today;
            $result[$userId][$scheduled ? 'scheduled_days' : 'used_days']++;
            $result[$userId]['entries'][] = [
                'date' => $date, 'scheduled' => $scheduled,
                'rota_url' => '/rota?month=' . substr($date, 0, 7) . '&focus_date=' . $date . '&focus_staff=' . (int) $day['staff_id'],
            ];
        }
        return $result;
    }

    public function countedDays(array $userIds, string $start, string $end): array
    {
        if (!$userIds) return [];
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        // A replacement, cleared cell or approved annual leave can never remain in the sick total.
        // Count a date only once even if the person has two rota positions on that date.
        $days = $this->db->prepare(
            "SELECT sick.user_id, sick.shift_date, MIN(sick.staff_id) AS staff_id
             FROM hub_rota_sick_leave sick
             JOIN rota_entries entry ON entry.staff_id = sick.staff_id AND entry.shift_date = sick.shift_date
             JOIN rota_shift_types shift ON shift.id = entry.shift_type_id AND shift.code = 'S'
             WHERE sick.user_id IN ($placeholders) AND sick.shift_date BETWEEN ? AND ?
             GROUP BY sick.user_id, sick.shift_date ORDER BY sick.shift_date DESC"
        );
        $days->execute([...$userIds, $start, $end]);
        return $days->fetchAll();
    }

    public function marksForRange(string $start, string $end): array
    {
        $query = $this->db->prepare('SELECT sick.staff_id, sick.shift_date FROM hub_rota_sick_leave sick
            JOIN rota_entries entry ON entry.staff_id = sick.staff_id AND entry.shift_date = sick.shift_date
            JOIN rota_shift_types shift ON shift.id = entry.shift_type_id AND shift.code = \'S\'
            WHERE sick.shift_date >= ? AND sick.shift_date < ?');
        $query->execute([$start, $end]);
        $marks = [];
        foreach ($query->fetchAll() as $mark) $marks[$mark['staff_id'] . ':' . $mark['shift_date']] = true;
        return $marks;
    }

    /** Called inside the rota transaction, including bulk changes and undo/redo. */
    public function syncEntry(int $staffId, string $date, string $typeCode, array $payload, array $actor): bool
    {
        $explicit = array_key_exists('sick_leave_counted', $payload);
        $count = $explicit ? filter_var($payload['sick_leave_counted'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) : null;
        if ($explicit && ($count === null || $payload['sick_leave_counted'] === null)) {
            throw new InvalidArgumentException('Choose whether this Sick shift counts towards sick leave.');
        }
        if ($count && $typeCode !== 'S') throw new InvalidArgumentException('Only a Sick (S) shift can count towards sick leave.');
        $query = $this->db->prepare('SELECT user_id FROM hub_rota_sick_leave WHERE staff_id = ? AND shift_date = ? FOR UPDATE');
        $query->execute([$staffId, $date]);
        $previousUser = $query->fetchColumn();
        // Older clients and quick-painting S retain an existing choice; new S cells are opt-in.
        if ($typeCode === 'S' && !$explicit) return $previousUser !== false;
        if (!$count && $previousUser === false) return false;
        if (empty($actor['can_edit_rota']) || ($actor['position'] ?? '') === 'Observer') {
            throw new InvalidArgumentException('Only rota editors can change counted sick leave.');
        }
        if ($count) {
            // Editing notes or a later account unlink must not reattribute an
            // already recorded sick day. Untick/save first to deliberately replace it.
            if ($previousUser !== false) return true;
            $account = $this->db->prepare('SELECT user_id FROM rota_staff_assignments WHERE staff_id = ? AND is_vacant = 0
                AND starts_on <= ? AND (ends_on IS NULL OR ends_on >= ?) ORDER BY starts_on DESC, id DESC LIMIT 1');
            $account->execute([$staffId, $date, $date]);
            $userId = (int) $account->fetchColumn();
            if (!$userId) throw new InvalidArgumentException('Link this rota person to a Hub account before counting their sick leave.');
            $this->db->prepare('INSERT INTO hub_rota_sick_leave (staff_id, shift_date, user_id, updated_by_user_id)
                VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), updated_by_user_id = VALUES(updated_by_user_id)')
                ->execute([$staffId, $date, $userId, (int) $actor['id']]);
        } else {
            $this->db->prepare('DELETE FROM hub_rota_sick_leave WHERE staff_id = ? AND shift_date = ?')->execute([$staffId, $date]);
        }
        $this->db->prepare('INSERT INTO rota_audit_log (action, staff_id, shift_date, summary, actor_user_id, actor_username)
            VALUES (?, ?, ?, ?, ?, ?)')->execute([
                $count ? 'sick_leave_counted' : 'sick_leave_removed', $staffId, $date,
                $count ? 'Sick shift counted as 1 sick-leave day (separate from annual leave)' : 'Sick-leave day removed from the renewal-period total',
                (int) $actor['id'], $actor['username'],
            ]);
        $this->liveUpdates?->touch('leave');
        return (bool) $count;
    }
}
