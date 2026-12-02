<?php

declare(strict_types=1);

namespace App\Domain\Round\Support;

use App\Domain\Round\Exceptions\RoundActionRefused;
use Carbon\CarbonImmutable;

/**
 * The window rules for creating a round or moving its window (ARCHITECTURE.md §3, D-105):
 *
 * - it ends on or after the day it starts;
 * - it starts inside its period (the quarter, or the month of a monthly round, D-102);
 * - it may end any time after: a visit counts in the round of the period its form names, whatever
 *   its date, so there is no late-visit limit. Ending after the period gives a warning.
 *
 * Windows may share days, of either cadence: they place only a visit whose form does not name its
 * period, and ROUND_WINDOW quarantines such a visit when two windows hold its date.
 */
final class RoundWindowCheck
{
    /**
     * @param  int|null  $month  1–12 for a monthly round, null for a quarterly one
     * @return list<array{code: string, message: string}> warnings
     */
    public function check(int $year, int $quarter, CarbonImmutable $start, CarbonImmutable $end, ?int $month = null): array
    {
        $start = $start->startOfDay();
        $end = $end->startOfDay();
        if ($end->lt($start)) {
            throw RoundActionRefused::windowOrder();
        }

        $label = RoundLabel::of($year, $quarter, $month);
        $periodStart = $month === null ? CarbonImmutable::create($year, ($quarter - 1) * 3 + 1, 1) : CarbonImmutable::create($year, $month, 1);
        $periodEnd = $periodStart->addMonths($month === null ? 3 : 1)->subDay();
        if ($start->lt($periodStart) || $start->gt($periodEnd)) {
            throw $month === null
                ? RoundActionRefused::windowOutsideQuarter($label, $periodStart->toDateString(), $periodEnd->toDateString())
                : RoundActionRefused::windowOutsideMonth($label, $periodStart->toDateString(), $periodEnd->toDateString());
        }

        if ($end->gt($periodEnd)) {
            $days = (string) (int) $periodEnd->diffInDays($end);
            $code = $month === null ? 'window_past_quarter_end' : 'window_past_month_end';

            return [['code' => $code, 'message' => (string) __("rounds.warnings.{$code}", ['days' => $days])]];
        }

        return [];
    }
}
