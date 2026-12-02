<?php

declare(strict_types=1);

namespace App\Domain\Round\Support;

use App\Domain\Round\Enums\RoundCadence;
use App\Domain\Round\Exceptions\RoundActionRefused;
use App\Domain\Round\Models\Round;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Facades\DB;

/**
 * The window rules for creating a round or moving its window (ARCHITECTURE.md §3):
 *
 * - it ends on or after the day it starts;
 * - it starts inside its period (the quarter, or the month of a monthly round, D-102) and ends by
 *   the period's last day plus edqa.rounds.window_grace_days (late visits): ending after the
 *   period is allowed, with a warning. A quarterly round named in edqa.rounds.window_exceptions
 *   may end by its own later date instead (D-104: one-off, Q3 2026 to 20 December 2026);
 * - it shares no day with another window of the same cadence (ROUND_WINDOW would refuse to pick
 *   one). A monthly window may share days with a quarterly one: they are independent exercises,
 *   and a visit only ever binds to a round of its own cadence.
 *
 * Call inside the action's transaction: it locks the rounds table against a concurrent create or
 * move, so two overlapping windows can never both pass.
 */
final class RoundWindowCheck
{
    public function __construct(
        #[Config('edqa.rounds.window_grace_days')] private readonly int $graceDays,
    ) {}

    /**
     * @param  int|null  $month  1–12 for a monthly round, null for a quarterly one
     * @return list<array{code: string, message: string}> warnings
     */
    public function check(int $year, int $quarter, CarbonImmutable $start, CarbonImmutable $end, ?int $ignoreRoundId = null, ?int $month = null): array
    {
        $start = $start->startOfDay();
        $end = $end->startOfDay();
        if ($end->lt($start)) {
            throw RoundActionRefused::windowOrder();
        }

        $label = RoundLabel::of($year, $quarter, $month);
        $periodStart = $month === null ? CarbonImmutable::create($year, ($quarter - 1) * 3 + 1, 1) : CarbonImmutable::create($year, $month, 1);
        $periodEnd = $periodStart->addMonths($month === null ? 3 : 1)->subDay();
        $latest = $periodEnd->addDays($this->graceDays);
        $extended = $month === null ? $this->extension($year, $quarter) : null;
        if ($extended !== null && $extended->gt($latest)) {
            $latest = $extended;
        } else {
            $extended = null;
        }
        if ($start->lt($periodStart) || $start->gt($periodEnd) || $end->gt($latest)) {
            if ($extended !== null) {
                throw RoundActionRefused::windowOutsideExtended($label, $periodStart->toDateString(), $periodEnd->toDateString(), $latest->toDateString());
            }
            throw $month === null
                ? RoundActionRefused::windowOutsideQuarter($label, $periodStart->toDateString(), $periodEnd->toDateString(), $latest->toDateString(), $this->graceDays)
                : RoundActionRefused::windowOutsideMonth($label, $periodStart->toDateString(), $periodEnd->toDateString(), $latest->toDateString(), $this->graceDays);
        }

        DB::statement('LOCK TABLE rounds IN SHARE ROW EXCLUSIVE MODE');
        $cadence = $month === null ? RoundCadence::Quarterly : RoundCadence::Monthly;
        $overlapping = Round::query()
            ->where('cadence', $cadence->value)
            ->when($ignoreRoundId !== null, fn ($q) => $q->whereKeyNot($ignoreRoundId))
            ->whereDate('window_start', '<=', $end->toDateString())
            ->whereDate('window_end', '>=', $start->toDateString())
            ->orderBy('window_start')
            ->first();
        if ($overlapping !== null) {
            throw RoundActionRefused::windowOverlap($overlapping->label());
        }

        if ($end->gt($periodEnd)) {
            $days = (string) (int) $periodEnd->diffInDays($end);
            $code = $month === null ? 'window_past_quarter_end' : 'window_past_month_end';

            return [['code' => $code, 'message' => (string) __("rounds.warnings.{$code}", ['days' => $days])]];
        }

        return [];
    }

    /** D-104: the one-off last day a quarterly round's window may end, or null (the rule applies). */
    private function extension(int $year, int $quarter): ?CarbonImmutable
    {
        $exceptions = config('edqa.rounds.window_exceptions', []);
        $date = is_array($exceptions) ? ($exceptions["{$year}-Q{$quarter}"] ?? null) : null;

        return is_string($date) ? CarbonImmutable::parse($date)->startOfDay() : null;
    }
}
