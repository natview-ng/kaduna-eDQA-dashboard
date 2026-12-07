<?php

declare(strict_types=1);

namespace App\Domain\Round\Actions;

use App\Domain\Ingestion\DTOs\ParsedSubmission;
use App\Domain\Round\Enums\RoundCadence;
use App\Domain\Round\Enums\RoundStatus;
use App\Domain\Round\Models\Round;
use App\Support\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Rounds come from the submissions themselves: before a batch is validated, every period its
 * submissions belong to gets a round if it has none yet, so a form that says "Q4 2026" counts in
 * Q4 2026 without an administrator creating that round first.
 *
 * - A form that names its period (the review year and quarter, or year and month for a monthly
 *   visit, D-102/D-105) gets that period's round of its own cadence.
 * - A form that does not name its period gets the round of the quarter (or month) its visit date
 *   falls in, but only when no round of its cadence already holds that date: an administrator's
 *   window, such as Q3 2026's to 20 December (D-104), still places it.
 *
 * A created round is open, its window the whole period, audited as created by the system. A period
 * outside MIN_YEAR to next year, or a quarter or month out of range, gets no round (a typo or an
 * unreadable date, 1970), so ROUND_WINDOW still quarantines it. A closed round is never reopened:
 * its published figures are a snapshot (D-32), and ROUND_WINDOW holds a visit for it.
 *
 * Writes, so never from a dry run. Two workers creating the same round at once is harmless: the
 * unique indexes refuse the second, which then finds the first.
 */
final class EnsureRoundsForSubmissions
{
    /** The earliest year a round is created for; earlier is a typo or an unreadable date. */
    public const MIN_YEAR = 2020;

    /**
     * @param  list<ParsedSubmission>  $submissions
     * @return list<Round> the rounds created
     */
    public function execute(array $submissions): array
    {
        if ($submissions === []) {
            return [];
        }
        // Every round once: a 500-row page costs one query, not two a row.
        $rounds = Round::query()->get(['cadence', 'year', 'quarter', 'month', 'window_start', 'window_end'])
            ->map(fn (Round $r): array => [
                'cadence' => $r->cadence->value, 'year' => (int) $r->year, 'quarter' => (int) $r->quarter, 'month' => (int) ($r->month ?? 0),
                'start' => $r->window_start->toDateString(), 'end' => $r->window_end->toDateString(),
            ])->all();

        $periods = [];
        foreach ($submissions as $submission) {
            $period = $this->periodOf($submission, $rounds);
            if ($period !== null) {
                $periods[implode(':', $period)] = $period;
            }
        }

        $created = [];
        foreach ($periods as [$cadence, $year, $quarter, $month]) {
            $round = $this->create(RoundCadence::from($cadence), $year, $quarter, $month === 0 ? null : $month);
            if ($round !== null) {
                $created[] = $round;
            }
        }

        return $created;
    }

    /**
     * The period a submission's round must exist for, when it has none yet: [cadence, year,
     * quarter, month or 0]; null when its round exists, or no round should be created.
     *
     * @param  list<array{cadence: string, year: int, quarter: int, month: int, start: string, end: string}>  $rounds
     * @return array{0: string, 1: int, 2: int, 3: int}|null
     */
    private function periodOf(ParsedSubmission $submission, array $rounds): ?array
    {
        $cadence = $submission->cadence();
        $monthly = $cadence === RoundCadence::Monthly;

        if ($submission->namesPeriod()) {
            $year = (int) $submission->roundYear;
            $month = $monthly ? (int) $submission->roundMonth : 0;
            $quarter = $monthly ? intdiv($month - 1, 3) + 1 : (int) $submission->roundQuarter;
        } else {
            $day = $submission->visitDate();
            $date = $day->toDateString();
            if (array_filter($rounds, fn (array $r): bool => $r['cadence'] === $cadence->value && $r['start'] <= $date && $r['end'] >= $date) !== []) {
                return null;
            }
            $year = $day->year;
            $month = $monthly ? $day->month : 0;
            $quarter = $day->quarter;
        }

        if ($year < self::MIN_YEAR || $year > CarbonImmutable::now()->year + 1 || $quarter < 1 || $quarter > 4 || ($monthly && ($month < 1 || $month > 12))) {
            return null;
        }
        $exists = array_filter($rounds, fn (array $r): bool => $r['cadence'] === $cadence->value && $r['year'] === $year
            && ($monthly ? $r['month'] === $month : $r['quarter'] === $quarter));

        return $exists === [] ? [$cadence->value, $year, $quarter, $month] : null;
    }

    private function create(RoundCadence $cadence, int $year, int $quarter, ?int $month): ?Round
    {
        $start = $month === null ? CarbonImmutable::create($year, ($quarter - 1) * 3 + 1, 1) : CarbonImmutable::create($year, $month, 1);
        $end = $start->addMonths($month === null ? 3 : 1)->subDay();
        $attributes = [
            'year' => $year,
            'quarter' => $quarter,
            ...($month === null ? [] : ['cadence' => RoundCadence::Monthly->value, 'month' => $month]),
            'window_start' => $start->toDateString(),
            'window_end' => $end->toDateString(),
            'status' => RoundStatus::Open->value,
        ];

        try {
            // A savepoint inside a caller's transaction: a refused insert rolls back only itself.
            return DB::transaction(function () use ($attributes): Round {
                $round = activity()->withoutLogs(fn (): Round => Round::query()->create($attributes));
                AuditLog::record($round, null, 'created', old: [], new: $attributes, extra: ['automatic' => true]);

                return $round;
            });
        } catch (UniqueConstraintViolationException) {
            return null; // another worker created it first
        }
    }
}
