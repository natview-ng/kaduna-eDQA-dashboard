<?php

declare(strict_types=1);

use App\Domain\Reporting\Aggregators\DimensionAggregator;
use App\Domain\Reporting\Aggregators\LgaTableAggregator;
use App\Domain\Reporting\Aggregators\QuarterTrendAggregator;
use App\Domain\Reporting\Aggregators\StateSummaryAggregator;
use App\Domain\Reporting\DTOs\ReportFilter;
use App\Domain\Reporting\Enums\ReportAudience;
use App\Domain\Round\Enums\RoundCadence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\ReportingFixture;
use Tests\Support\Rows;

// The Duration filter (D-102): Quarterly or Monthly, then exactly one period, a quarter or a month.
// Monthly and quarterly eDQA are independent exercises with their own rounds, so a monthly view
// reads the monthly round only and a quarterly view never sees it. ReportingFixture holds Q1 and
// Q2 2026; on top of it, May 2026 is a monthly round where F1 scores 50 / 60 / 70 (overall 60) and
// F4 scores 100 throughout, each in its one month slot.

const MONTH_DELTA = 0.0001;

beforeEach(function (): void {
    $this->f = ReportingFixture::build();
    $this->may = Rows::round(['year' => 2026, 'quarter' => 2, 'cadence' => 'monthly', 'month' => 5, 'window_start' => '2026-05-01', 'window_end' => '2026-05-31']);
    foreach (['F1' => [50, 60, 70], 'F4' => [100, 100, 100]] as $name => [$a, $c, $v]) {
        $id = Rows::assessment(['round_id' => $this->may, 'facility_id' => $this->f->facilities[$name], 'started_at' => '2026-05-12 09:00:00+01', 'ended_at' => '2026-05-12 10:00:00+01']);
        DB::table('assessment_scores')->insert(collect(['availability' => $a, 'consistency' => $c, 'validity' => $v])->map(fn (int $score, string $dimension): array => [
            'assessment_id' => $id, 'dimension' => $dimension, 'month_slot' => 2, 'score' => $score, 'rule_version_id' => $this->f->v2, 'computed_at' => now(),
        ])->values()->all());
    }
    DB::select('select refresh_round_aggregates()');
});

/** Every round as FilterOptionsQuery lists it, newest first. */
function durationRounds(): array
{
    return [
        ['year' => 2026, 'quarter' => 2, 'month' => 5],
        ['year' => 2026, 'quarter' => 2, 'month' => null],
        ['year' => 2026, 'quarter' => 1, 'month' => null],
    ];
}

it('opens on the latest quarter, and on the latest month when Monthly is chosen, without putting the default in the link', function (): void {
    $quarterly = ReportFilter::resolve([], durationRounds(), []);
    $monthly = ReportFilter::resolve(['cadence' => 'monthly'], durationRounds(), []);

    expect([$quarterly->cadence, $quarterly->year, $quarterly->quarter, $quarterly->month])->toBe([RoundCadence::Quarterly, 2026, 2, null])
        ->and($quarterly->toQuery())->toBe([])
        ->and([$monthly->cadence, $monthly->year, $monthly->quarter, $monthly->month])->toBe([RoundCadence::Monthly, 2026, 2, 5])
        ->and($monthly->toQuery())->toBe(['cadence' => 'monthly'])
        ->and($monthly->toProps())->toMatchArray(['cadence' => 'monthly', 'year' => 2026, 'month' => 5, 'quarter' => null]);
});

it('reads a chosen quarter or month, a month meaning Monthly, and links back to exactly that period', function (): void {
    $q1 = ReportFilter::resolve(['year' => '2026', 'quarter' => '1'], durationRounds(), []);
    $may = ReportFilter::resolve(['year' => '2026', 'month' => '5'], durationRounds(), []);

    expect($q1->toQuery())->toBe(['year' => 2026, 'quarter' => 1])
        ->and([$may->cadence, $may->month])->toBe([RoundCadence::Monthly, 5])
        ->and($may->toQuery())->toBe(['cadence' => 'monthly', 'year' => 2026, 'month' => 5])
        ->and($may->cacheKey())->not->toBe($q1->cacheKey());
});

it('falls back to the latest period of the cadence for a period with no round, never to "all"', function (): void {
    $june = ReportFilter::resolve(['year' => '2026', 'month' => '6'], durationRounds(), []);
    $q3 = ReportFilter::resolve(['year' => '2026', 'quarter' => '3'], durationRounds(), []);

    expect([$june->cadence, $june->month, $june->toQuery()])->toBe([RoundCadence::Monthly, 5, ['cadence' => 'monthly']])
        ->and([$q3->cadence, $q3->quarter, $q3->toQuery()])->toBe([RoundCadence::Quarterly, 2, []]);
});

it('shows Monthly with no period at all when no monthly round can be seen', function (): void {
    $monthly = ReportFilter::resolve(['cadence' => 'monthly'], [['year' => 2026, 'quarter' => 2, 'month' => null]], []);

    expect([$monthly->cadence, $monthly->year, $monthly->month])->toBe([RoundCadence::Monthly, null, null])
        ->and(app(StateSummaryAggregator::class)->summary($monthly)->facilitiesVisited)->toBe(0);
});

it('validates the API form: a month implies Monthly, and needs a year', function (): void {
    expect(ReportFilter::fromArray(['year' => '2026', 'month' => '5'], ReportAudience::Admin)->cadence)->toBe(RoundCadence::Monthly)
        ->and(ReportFilter::fromArray(['year' => '2026', 'quarter' => '2'], ReportAudience::Admin)->cadence)->toBe(RoundCadence::Quarterly);

    expect(fn () => ReportFilter::fromArray(['month' => '5'], ReportAudience::Admin))->toThrow(ValidationException::class)
        ->and(fn () => ReportFilter::fromArray(['cadence' => 'weekly'], ReportAudience::Admin))->toThrow(ValidationException::class)
        ->and(fn () => ReportFilter::fromArray(['year' => '2026', 'month' => '13'], ReportAudience::Admin))->toThrow(ValidationException::class);
});

it('reads a month from the monthly round only: May', function (): void {
    $may = ReportFilter::fromArray(['year' => '2026', 'month' => '5'], ReportAudience::Admin);
    $summary = app(StateSummaryAggregator::class)->summary($may);

    expect($summary->facilitiesVisited)->toBe(2)
        ->and($summary->overall->value)->toEqualWithDelta((60 + 100) / 2, MONTH_DELTA)
        ->and(app(DimensionAggregator::class)->dimensions($may)->availability->value)->toEqualWithDelta((50 + 100) / 2, MONTH_DELTA)
        ->and(collect(app(LgaTableAggregator::class)->rows($may))->firstWhere('name', 'Alpha')->overall->value)->toEqualWithDelta(60, MONTH_DELTA);
});

it('never lets the monthly round into a quarter: Q2 is as before', function (): void {
    $q2 = ReportFilter::fromArray(['year' => '2026', 'quarter' => '2'], ReportAudience::Admin);
    $summary = app(StateSummaryAggregator::class)->summary($q2);

    expect($summary->facilitiesVisited)->toBe(7)
        ->and($summary->overall->value)->toEqualWithDelta(550.666667 / 7, MONTH_DELTA)
        ->and(app(DimensionAggregator::class)->dimensions($q2)->availability->value)->toEqualWithDelta(525 / 7, MONTH_DELTA);
});

it('draws the trend over the rounds of the chosen cadence only', function (): void {
    $trend = app(QuarterTrendAggregator::class);
    $monthly = $trend->trend(ReportFilter::fromArray(['year' => '2026', 'month' => '5'], ReportAudience::Admin)->withoutRound());
    $quarterly = $trend->trend(ReportFilter::fromArray(['year' => '2026', 'quarter' => '2'], ReportAudience::Admin)->withoutRound());

    expect(array_map(fn ($p): string => $p->label, $monthly))->toBe(['May 2026'])
        ->and($monthly[0]->overall->value)->toEqualWithDelta(80, MONTH_DELTA)
        ->and(array_map(fn ($p): string => $p->label, $quarterly))->toBe(['Q1 2026', 'Q2 2026']);
});

it('keeps a visitor to closed monthly rounds, like quarterly ones', function (): void {
    $may = ReportFilter::fromArray(['year' => '2026', 'month' => '5'], ReportAudience::Public);

    expect(app(StateSummaryAggregator::class)->summary($may)->facilitiesVisited)->toBe(0);
});
