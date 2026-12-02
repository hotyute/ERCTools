<?php

declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;

final class RotaShiftBlocks
{
    public function __construct(private readonly RotaRepository $rota, private readonly array $lengths) {}

    public static function kind(array $shift): string
    {
        return $shift['rota_effect'] === 'day' && $shift['work_shift_type'] === 'office' ? 'office' : 'shift';
    }

    /** Resolve planned runs ending in the requested window, including runs across month boundaries. */
    public function endingBetween(DateTimeImmutable $firstDate, DateTimeImmutable $lastDate): array
    {
        $lookback = max($this->lengths);
        $lookahead = max(7, $lookback + 1);
        $through = $lastDate->modify("+$lookahead days")->format('Y-m-d');
        $first = $firstDate->format('Y-m-d');
        $last = $lastDate->format('Y-m-d');
        do {
            $from = $firstDate->modify("-$lookback days")->format('Y-m-d');
            $plan = $this->rota->workingShiftPlan($from, $through);
            $byStaff = [];
            foreach ($plan['shifts'] as $shift) {
                $byStaff[$shift['staff_id']][$shift['shift_date']] = $shift;
            }
            $lookback *= 2;
        } while ($this->runStartsBeforeWindow($byStaff, $from, $firstDate));

        $blocks = [];
        foreach ($byStaff as $staffId => $shifts) {
            ksort($shifts);
            $run = [];
            foreach ($shifts as $shift) {
                $previous = end($run);
                if ($previous && !$this->follows($previous, $shift)) {
                    $this->appendBlock($blocks, $run, $first, $last);
                    $run = [];
                }
                $run[] = $shift;
                if (count($run) === $this->lengths[self::kind($shift)]) {
                    $this->appendBlock($blocks, $run, $first, $last);
                    $run = [];
                }
            }
            if ($run) {
                $nextDay = self::nextDay(end($run)['shift_date']);
                $published = isset($plan['published_months'][substr($nextDay, 0, 7) . '-01']);
                if ($published || ($plan['known_through'][$staffId] ?? '') >= $nextDay) {
                    $this->appendBlock($blocks, $run, $first, $last);
                }
            }
        }
        return $blocks;
    }

    private function appendBlock(array &$blocks, array $run, string $first, string $last): void
    {
        $end = end($run);
        // A short Shift Work run is not a full block. Preserve the Office
        // behaviour for shorter working weeks.
        if (self::kind($end) === 'shift' && count($run) !== $this->lengths['shift']) {
            return;
        }
        if ($end['shift_date'] >= $first && $end['shift_date'] <= $last) {
            $blocks[] = ['starts_on' => $run[0]['shift_date'], 'ends_on' => $end['shift_date'], 'last_shift' => $end];
        }
    }

    private function runStartsBeforeWindow(array $byStaff, string $from, DateTimeImmutable $first): bool
    {
        $edge = $first->modify('-1 day')->format('Y-m-d');
        foreach ($byStaff as $shifts) {
            if (!isset($shifts[$from], $shifts[$edge])) {
                continue;
            }
            $previous = $shifts[$from];
            for ($date = self::nextDay($from); $date <= $edge; $date = self::nextDay($date)) {
                if (!isset($shifts[$date]) || !$this->follows($previous, $shifts[$date])) {
                    continue 2;
                }
                $previous = $shifts[$date];
            }
            return true;
        }
        return false;
    }

    private function follows(array $previous, array $next): bool
    {
        return $previous['assignee_user_id'] === $next['assignee_user_id']
            && self::kind($previous) === self::kind($next)
            && self::nextDay($previous['shift_date']) === $next['shift_date'];
    }

    private static function nextDay(string $date): string
    {
        return (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    }
}
