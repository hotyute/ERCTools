<?php

declare(strict_types=1);

namespace ERCHub;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

final class RepeatSchedule
{
    public const FIELDS = ['repeat_rule', 'repeat_until', 'repeat_weekend_direction', 'repeat_weekend_weekday',
        'repeat_move_for', 'repeat_missing_date_direction'];

    private const MONTH_INTERVALS = ['monthly' => 1, 'yearly' => 12];
    private const WEEKDAYS = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
    private const BANK_HOLIDAYS = 'bank_holidays';
    private const WEEKENDS_AND_BANK_HOLIDAYS = 'weekends_and_bank_holidays';

    public function __construct(private readonly DateTimeZone $timezone)
    {
    }

    public function date(mixed $value): DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^(?:20|21)\d{2}-\d{2}-\d{2}$/D', $value)) {
            throw new InvalidArgumentException('Choose a valid date between 2000 and 2199.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->timezone);
        if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException('Choose a valid calendar date.');
        return $date;
    }

    public function validate(array $input, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $rule = $input['repeat_rule'] ?? 'none';
        if (!is_string($rule) || !in_array($rule = trim($rule), ['none', 'daily', 'weekly', 'monthly', 'yearly'], true)) {
            throw new InvalidArgumentException('Choose a valid repeat pattern.');
        }

        $schedule = array_fill_keys(self::FIELDS, null);
        $schedule['repeat_rule'] = $rule;
        if ($rule === 'none') return $schedule;

        $until = $this->date($input['repeat_until'] ?? '');
        if ($until < $start || $until > $start->modify('+5 years')) {
            throw new InvalidArgumentException('Choose a repeat end date from the start date up to five years ahead.');
        }
        if ($start->diff($end)->days > 31) throw new InvalidArgumentException('A repeating entry can last up to 31 days.');
        $schedule['repeat_until'] = $until->format('Y-m-d');
        $direction = self::moveDirection($input['repeat_weekend_direction'] ?? null);
        if ($direction !== null) {
            $weekday = $input['repeat_weekend_weekday'] ?? null;
            if ($weekday !== null && ((!is_int($weekday) && !is_string($weekday))
                || !in_array((string) $weekday, ['1', '2', '3', '4', '5'], true))) {
                throw new InvalidArgumentException('Choose a weekday from Monday to Friday.');
            }
            $moveFor = $input['repeat_move_for'] ?? null;
            if (!in_array($moveFor, [null, self::BANK_HOLIDAYS, self::WEEKENDS_AND_BANK_HOLIDAYS], true)) {
                throw new InvalidArgumentException('Choose valid days to avoid.');
            }
            $schedule['repeat_weekend_direction'] = $direction;
            $schedule['repeat_weekend_weekday'] = $weekday === null ? null : (int) $weekday;
            $schedule['repeat_move_for'] = $moveFor;
        }
        if (isset(self::MONTH_INTERVALS[$rule])) {
            $missing = self::moveDirection($input['repeat_missing_date_direction'] ?? null);
            if ($missing !== null) $schedule['repeat_missing_date_direction'] = $direction ?? $missing;
        }
        return $schedule;
    }

    /** Each result contains the displayed dates, the original scheduled dates and any replacement fields. */
    public function occurrences(array $schedule, DateTimeImmutable $anchor, DateTimeImmutable $anchorEnd,
        DateTimeImmutable $from, DateTimeImmutable $to, array $bankHolidays = [], array $exceptions = []): array
    {
        $duration = new DateInterval('P' . $anchor->diff($anchorEnd)->days . 'D');
        $rule = $schedule['repeat_rule'];
        $monthStep = self::MONTH_INTERVALS[$rule] ?? null;
        $anchorMonth = $monthStep === null ? null : $anchor->modify('first day of this month');
        $anchorDay = (int) $anchor->format('j');
        $missingDirection = $schedule['repeat_missing_date_direction'] ?? null;
        $until = $rule === 'none' ? $anchor->format('Y-m-d') : $schedule['repeat_until'];
        $direction = $rule === 'none' ? null : ($schedule['repeat_weekend_direction'] ?? null);
        $weekday = $schedule['repeat_weekend_weekday'] ?? null;
        // A null mode is the original weekend-only setting.
        $holidays = ($schedule['repeat_move_for'] ?? null) === null ? [] : $bankHolidays;
        $lastCandidate = $direction === 'backward' ? self::eligibleWeekday($to, true, $weekday, $holidays) : $to;
        $lastOriginal = $lastCandidate->format('Y-m-d');
        $windowStart = $from->format('Y-m-d');
        $windowEnd = $to->format('Y-m-d');
        foreach ($exceptions as $original => $exception) {
            if ($exception['fields'] !== null && $exception['starts_on'] <= $windowEnd && $exception['ends_on'] >= $windowStart) {
                $lastOriginal = max($lastOriginal, $original);
            }
        }
        $lastOriginal = min($lastOriginal, $until);
        $result = [];
        for ($index = 0; $index <= 1830; $index++) {
            if ($rule === 'none' && $index > 0) break;
            if ($anchorMonth !== null) {
                $base = $anchorMonth->modify('+' . ($monthStep * $index) . ' months');
                $lastDay = (int) $base->format('t');
                $missing = $anchorDay > $lastDay;
                // Repeat Through counts a missing date at the end of its original month.
                $repeatDate = $base->setDate((int) $base->format('Y'), (int) $base->format('n'), min($anchorDay, $lastDay));
                if ($repeatDate->format('Y-m-d') > $lastOriginal) break;
                if ($missing && $missingDirection === null) continue;
                $start = $missing && $missingDirection === 'forward' ? $repeatDate->modify('+1 day') : $repeatDate;
            } else {
                $repeatDate = $start = $index === 0 ? $anchor : $anchor->modify('+' . ($rule === 'weekly' ? 7 * $index : $index) . ' days');
            }
            $original = $repeatDate->format('Y-m-d');
            if ($original > $lastOriginal) break;
            $replacement = null;
            if ($rule !== 'none' && array_key_exists($original, $exceptions)) {
                $exception = $exceptions[$original];
                if ($exception['fields'] === null) continue;
                $start = $this->date($exception['starts_on']);
                $end = $this->date($exception['ends_on']);
                $replacement = $exception['fields'];
            } else {
                if ($direction !== null) $start = self::adjustedStart($start, $schedule, $holidays);
                $end = $start->add($duration);
            }
            $startDate = $start->format('Y-m-d');
            if ($start > $to || $end < $from || $startDate < '2000-01-01' || $startDate > '2199-12-31') continue;
            $key = $replacement === null ? $startDate : "$startDate:$original";
            if (isset($result[$key])) {
                $result[$key][2][] = $original;
            } else {
                $result[$key] = [$start, $end, [$original], $replacement];
            }
        }
        ksort($result);
        return array_values($result);
    }

    public function findOccurrence(array $schedule, DateTimeImmutable $anchor, DateTimeImmutable $anchorEnd,
        mixed $original, array $holidays, array $exceptions): ?array
    {
        if ($schedule['repeat_rule'] === 'none') return null;
        $original = $this->date($original)->format('Y-m-d');
        foreach ($this->occurrences($schedule, $anchor, $anchorEnd, $this->date('2000-01-01'), $this->date('2199-12-31'),
            $holidays, $exceptions) as $occurrence) {
            if (in_array($original, $occurrence[2], true)) return $occurrence;
        }
        return null;
    }

    public static function adjustedStart(DateTimeImmutable $start, array $schedule, array $holidays): DateTimeImmutable
    {
        $weekend = (int) $start->format('N') >= 6 && ($schedule['repeat_move_for'] ?? null) !== self::BANK_HOLIDAYS;
        if (!$weekend && !isset($holidays[$start->format('Y-m-d')])) return $start;

        return self::eligibleWeekday($start, $schedule['repeat_weekend_direction'] === 'forward',
            $schedule['repeat_weekend_weekday'] ?? null, $holidays);
    }

    public static function eligibleWeekday(DateTimeImmutable $date, bool $forward, ?int $weekday, array $holidays): DateTimeImmutable
    {
        if ($weekday === null) {
            $increment = $forward ? '+1 day' : '-1 day';
            $date = $date->modify($increment);
        } else {
            $increment = $forward ? '+1 week' : '-1 week';
            $date = $date->modify(($forward ? 'next ' : 'last ') . self::WEEKDAYS[$weekday]);
        }
        while ((int) $date->format('N') >= 6 || isset($holidays[$date->format('Y-m-d')])) {
            $date = $date->modify($increment);
        }
        return $date;
    }

    /** Include anchors that could move into the requested dates, even for blocks. */
    public static function queryBounds(DateTimeImmutable $from, DateTimeImmutable $to, int $span, array $holidays): array
    {
        $firstStart = $from->modify('-' . $span . ' days');
        $earliest = $firstStart;
        $latest = $to;
        foreach (array_keys(self::WEEKDAYS) as $weekday) {
            $earliest = min($earliest, self::eligibleWeekday($firstStart, false, $weekday, $holidays));
            $latest = max($latest, self::eligibleWeekday($to, true, $weekday, $holidays));
        }
        return [$earliest->format('Y-m-d'), $latest->format('Y-m-d')];
    }

    public static function bankHolidays(PDO $db): array
    {
        return array_fill_keys($db->query('SELECT holiday_date FROM rota_bank_holidays')->fetchAll(PDO::FETCH_COLUMN), true);
    }

    private static function moveDirection(mixed $value): ?string
    {
        if (!in_array($value, [null, 'forward', 'backward'], true)) {
            throw new InvalidArgumentException('Choose Forward or Backward for moved occurrences.');
        }
        return $value;
    }
}
