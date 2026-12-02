<?php

declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class RotaStatsRepository
{
    private const SHIFT_FLAGS = ['extra_duty' => 0, 'shift_swap' => 0, 'pattern_changed' => 0];
    private const METRICS = ['day' => 0, 'night' => 0, 'leave' => 0, 'sick' => 0] + self::SHIFT_FLAGS;
    private const ENTRY_SCOPE = <<<'SQL'
        FROM rota_entries e
        JOIN rota_shift_types t ON t.id = e.shift_type_id
        JOIN rota_staff_assignments occupant ON occupant.id = (
            SELECT a.id FROM rota_staff_assignments a
            WHERE a.staff_id = e.staff_id AND a.starts_on <= e.shift_date
              AND (a.ends_on IS NULL OR a.ends_on >= e.shift_date)
            ORDER BY a.starts_on DESC, a.id DESC LIMIT 1
        )
        WHERE e.shift_date BETWEEN ? AND ? AND occupant.user_id IS NOT NULL AND occupant.is_vacant = 0
          AND t.rota_effect <> 'vacancy' AND t.code <> 'BH'
        SQL;
    private readonly DateTimeZone $timezone;

    public function __construct(private readonly PDO $db, private readonly SickLeaveRepository $sickLeave, string $timezone)
    {
        $this->timezone = new DateTimeZone($timezone);
    }

    public static function canView(array $actor): bool
    {
        $position = $actor['position'] ?? '';
        return (int) ($actor['id'] ?? 0) > 0 && $position !== 'Observer'
            && ($position === 'Administrator' || !empty($actor['can_edit_rota']));
    }

    public function overview(array $actor, ?string $asOf = null, ?int $userId = null, ?string $periodStart = null): array
    {
        if (!self::canView($actor)) {
            throw new RuntimeException('Only rota managers can view annual Rota Stats.', 403);
        }
        if (($userId === null) !== ($periodStart === null) || ($userId !== null && $userId < 1)) {
            throw new InvalidArgumentException('Choose a person and a leave period.');
        }

        $today = new DateTimeImmutable($asOf ?? 'today', $this->timezone);
        $todayKey = $today->format('Y-m-d');
        $accountFilter = $userId === null ? '' : ' AND u.id = ?';
        $assignments = $this->db->prepare(
            "SELECT u.id, u.display_name, u.username, u.active, a.starts_on, a.ends_on
             FROM rota_staff_assignments a
             JOIN users u ON u.id = a.user_id
             WHERE a.is_vacant = 0 AND a.starts_on <= ?$accountFilter
             ORDER BY u.active DESC, u.display_name, u.username, u.id"
        );
        $parameters = [$today->modify('+366 days')->format('Y-m-d')];
        if ($userId !== null) $parameters[] = $userId;
        $assignments->execute($parameters);
        $linked = [];
        $earliest = $todayKey;
        foreach ($assignments as $assignment) {
            $linked[(int) $assignment['id']][] = $assignment;
            $earliest = min($earliest, $assignment['starts_on']);
        }
        $linkedIds = array_keys($linked);
        $schedules = $this->sickLeave->renewalSchedules($linkedIds);
        $pastDates = $this->reportableDates($linkedIds, $earliest, $todayKey);
        $people = [];
        $selectedPeriods = [];
        foreach ($linked as $id => $links) {
            $options = $this->availablePeriods($links, $schedules[$id] ?? null, $todayKey, $pastDates[$id] ?? []);
            $period = $periodStart === null ? reset($options) : ($options[$periodStart] ?? null);
            if (!$period) continue;
            $link = $links[0];
            $selectedPeriods[$id] = $period;
            $people[$id] = [
                'id' => $id, 'name' => trim((string) $link['display_name']) ?: $link['username'], 'active' => (bool) $link['active'],
                'period' => $period, 'periods' => array_values($options), 'totals' => self::METRICS,
                'flags' => ['pending_confirmation' => 0], 'shift_types' => [], 'months' => [],
            ];
        }
        if ($people === []) {
            if ($userId !== null) throw new InvalidArgumentException('That leave period is unavailable for this person.');
            return ['today' => $todayKey, 'people' => [], 'rota_key' => []];
        }
        $sickSummaries = $this->sickLeave->summariesForPeriods($selectedPeriods, $todayKey);
        foreach ($people as $id => &$person) {
            $period = $person['period'];
            $sick = $sickSummaries[$id];
            $person['sick_used'] = $sick['used_days'];
            $person['sick_scheduled'] = $sick['scheduled_days'];
            $month = (new DateTimeImmutable($period['start_date'], $this->timezone))->modify('first day of this month');
            while ($month->format('Y-m-d') <= $period['end_date']) {
                $key = $month->format('Y-m');
                $person['months'][$key] = ['month' => $key, 'label' => $month->format('M Y')] + self::METRICS;
                $month = $month->modify('+1 month');
            }
            foreach ($sick['entries'] as $day) {
                $this->countMetric($person, 'sick', $day['date']);
            }
        }
        unset($person);
        $entries = $this->db->prepare(
            "SELECT occupant.user_id, e.shift_date, t.id AS type_id, t.code, t.name, t.color, t.text_color, t.rota_effect,
                    e.extra_duty, e.shift_swap, e.pattern_changed, e.pending_confirmation " . self::ENTRY_SCOPE
        );
        $entries->execute([min(array_column($selectedPeriods, 'start_date')), max(array_column($selectedPeriods, 'end_date'))]);
        $leaveDays = [];
        $recordedTypes = [];
        foreach ($entries as $entry) {
            $id = (int) $entry['user_id'];
            $date = $entry['shift_date'];
            if (!isset($people[$id]) || $date < $people[$id]['period']['start_date'] || $date > $people[$id]['period']['end_date']) {
                continue;
            }
            $person = &$people[$id];
            $effect = $entry['rota_effect'];
            if ($effect === 'day' || $effect === 'night') {
                $this->countMetric($person, $effect, $date);
            } elseif ($effect === 'leave' && !isset($leaveDays[$id][$date])) {
                $leaveDays[$id][$date] = true;
                $this->countMetric($person, 'leave', $date);
            }
            foreach (self::SHIFT_FLAGS as $metric => $_) {
                if ($entry[$metric]) {
                    $this->countMetric($person, $metric, $date);
                }
            }
            $person['flags']['pending_confirmation'] += (int) (bool) $entry['pending_confirmation'];
            $typeId = (int) $entry['type_id'];
            $recordedTypes[$typeId] = true;
            $person['shift_types'][$typeId] ??= array_intersect_key($entry, array_flip(['code', 'name', 'color', 'text_color']))
                + ['id' => $typeId, 'count' => 0];
            $person['shift_types'][$typeId]['count']++;
            $monthTypes = &$person['months'][substr($date, 0, 7)]['shift_types'];
            $monthTypes[$typeId] = ($monthTypes[$typeId] ?? 0) + 1;
            unset($monthTypes);
            unset($person);
        }
        foreach ($people as &$person) {
            $person['months'] = array_values($person['months']);
            $types = array_values($person['shift_types']);
            usort($types, static fn (array $a, array $b): int => ($b['count'] <=> $a['count']) ?: strcasecmp($a['name'], $b['name']));
            $person['shift_types'] = $types;
        }
        unset($person);

        $rotaKey = [];
        $definitions = $this->db->query(
            "SELECT id, code, name, color, text_color, active FROM rota_shift_types
             WHERE rota_effect <> 'vacancy' AND code <> 'BH' ORDER BY name, code"
        );
        foreach ($definitions as $type) {
            $type['id'] = (int) $type['id'];
            $type['active'] = (bool) $type['active'];
            $type['recorded'] = isset($recordedTypes[$type['id']]);
            if ($type['active'] || $type['recorded']) $rotaKey[] = $type;
        }

        return ['today' => $todayKey, 'people' => array_values($people), 'rota_key' => $rotaKey];
    }

    private function reportableDates(array $userIds, string $start, string $end): array
    {
        if (!$userIds) return [];
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $entries = $this->db->prepare('SELECT DISTINCT occupant.user_id, e.shift_date ' . self::ENTRY_SCOPE
            . " AND occupant.user_id IN ($placeholders)");
        $entries->execute([$start, $end, ...$userIds]);
        $dates = [];
        foreach ($entries->fetchAll() as $entry) {
            $dates[(int) $entry['user_id']][] = $entry['shift_date'];
        }
        foreach ($this->sickLeave->countedDays($userIds, $start, $end) as $day) {
            $dates[(int) $day['user_id']][] = $day['shift_date'];
        }
        return $dates;
    }

    private function availablePeriods(array $links, ?array $schedule, string $today, array $dataDates): array
    {
        $earliest = min(array_column($links, 'starts_on'));
        $period = $this->sickLeave->renewalPeriod($schedule, $today);
        $options = [];
        while ($period['end_date'] >= $earliest) {
            $current = $period['end_date'] >= $today;
            foreach ($links as $link) {
                if ($link['starts_on'] <= $period['end_date'] && ($link['ends_on'] === null || $link['ends_on'] >= $period['start_date'])) {
                    if ($current || $this->hasDataInPeriod($period, $dataDates)) {
                        $options[$period['start_date']] = $period + ['current' => $current];
                    }
                    break;
                }
            }
            $before = (new DateTimeImmutable($period['start_date'], $this->timezone))->modify('-1 day')->format('Y-m-d');
            $period = $this->sickLeave->renewalPeriod($schedule, $before);
        }
        return $options;
    }

    private function hasDataInPeriod(array $period, array $dates): bool
    {
        foreach ($dates as $date) {
            if ($date >= $period['start_date'] && $date <= $period['end_date']) return true;
        }
        return false;
    }

    private function countMetric(array &$person, string $metric, string $date): void
    {
        $person['totals'][$metric]++;
        $person['months'][substr($date, 0, 7)][$metric]++;
    }
}
