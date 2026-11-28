<?php

declare(strict_types=1);

namespace App\Domain\Round\Actions;

use App\Domain\Round\DTOs\RoundWindowResult;
use App\Domain\Round\Enums\RoundCadence;
use App\Domain\Round\Enums\RoundStatus;
use App\Domain\Round\Exceptions\RoundActionRefused;
use App\Domain\Round\Models\Round;
use App\Domain\Round\Support\RoundLabel;
use App\Domain\Round\Support\RoundWindowCheck;
use App\Models\User;
use App\Support\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Create round" (ARCHITECTURE.md §3): a quarterly round, one per year and quarter, or a monthly
 * round, one per year and month (D-102); open, with a window that passes RoundWindowCheck. No
 * version is pinned until it closes (D-32). One audit entry, with any warning the window raised.
 */
final class CreateRound
{
    public function __construct(
        private readonly RoundWindowCheck $windows,
    ) {}

    public function execute(int $year, int $quarter, CarbonImmutable $start, CarbonImmutable $end, User $actor): RoundWindowResult
    {
        return $this->create($year, $quarter, null, $start, $end, $actor);
    }

    /** A monthly round (D-102): its quarter is the one the month falls in. */
    public function executeMonthly(int $year, int $month, CarbonImmutable $start, CarbonImmutable $end, User $actor): RoundWindowResult
    {
        return $this->create($year, intdiv($month - 1, 3) + 1, $month, $start, $end, $actor);
    }

    private function create(int $year, int $quarter, ?int $month, CarbonImmutable $start, CarbonImmutable $end, User $actor): RoundWindowResult
    {
        return DB::transaction(function () use ($year, $quarter, $month, $start, $end, $actor): RoundWindowResult {
            $exists = $month === null
                ? Round::query()->where(['cadence' => RoundCadence::Quarterly->value, 'year' => $year, 'quarter' => $quarter])->exists()
                : Round::query()->where(['cadence' => RoundCadence::Monthly->value, 'year' => $year, 'month' => $month])->exists();
            if ($exists) {
                throw RoundActionRefused::roundExists(RoundLabel::of($year, $quarter, $month));
            }
            $warnings = $this->windows->check($year, $quarter, $start, $end, month: $month);

            // A quarterly round's entry keeps its original shape; a monthly one names its cadence and month.
            $period = $month === null
                ? ['year' => $year, 'quarter' => $quarter]
                : ['year' => $year, 'quarter' => $quarter, 'cadence' => RoundCadence::Monthly->value, 'month' => $month];
            $attributes = [
                ...$period,
                'window_start' => $start->toDateString(),
                'window_end' => $end->toDateString(),
                'status' => RoundStatus::Open->value,
            ];
            $round = activity()->withoutLogs(fn (): Round => Round::query()->create($attributes));

            AuditLog::record($round, $actor, 'created',
                old: [],
                new: $attributes,
                extra: ['warnings' => array_column($warnings, 'code')],
            );

            return new RoundWindowResult($round, $warnings);
        });
    }
}
