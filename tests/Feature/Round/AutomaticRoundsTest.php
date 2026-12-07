<?php

declare(strict_types=1);

use App\Domain\Round\Actions\EnsureRoundsForSubmissions;
use App\Domain\Round\Models\Round;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\ParsedSubmissionBuilder;

// Rounds come from the submissions (EnsureRoundsForSubmissions): a form that says Q4 2026 gets a
// Q4 2026 round without an administrator creating it first.

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-06T10:00:00Z'));
});

/** @return list<array{cadence: string, year: int, quarter: int, month: ?int, window_start: string, window_end: string, status: string}> */
function autoRounds(int $year): array
{
    return DB::table('rounds')->where('year', $year)->orderBy('quarter')->orderBy('month')
        ->get(['cadence', 'year', 'quarter', 'month', 'window_start', 'window_end', 'status'])
        ->map(fn (object $r): array => (array) $r)->all();
}

it('creates the open round of the quarter a form names, its window the whole quarter, audited as automatic', function (): void {
    $created = app(EnsureRoundsForSubmissions::class)->execute([
        ParsedSubmissionBuilder::new()->asQuarterlyVisit()->withRoundRef(2026, 4)->build(),
        ParsedSubmissionBuilder::new()->asQuarterlyVisit()->withRoundRef(2026, 4)->build(), // the same period once
    ]);

    expect($created)->toHaveCount(1)
        ->and(autoRounds(2026))->toBe([
            ['cadence' => 'quarterly', 'year' => 2026, 'quarter' => 4, 'month' => null, 'window_start' => '2026-10-01', 'window_end' => '2026-12-31', 'status' => 'open'],
        ]);
    $audit = Activity::query()->where('subject_type', $created[0]->getMorphClass())->where('subject_id', $created[0]->id)->sole();
    expect($audit->event)->toBe('created')
        ->and($audit->causer_id)->toBeNull()
        ->and($audit->properties['automatic'] ?? null)->toBeTrue();
});

it('creates the monthly round of the month a monthly visit names', function (): void {
    app(EnsureRoundsForSubmissions::class)->execute([ParsedSubmissionBuilder::new()->asMonthlyVisit(11)->withRoundRef(2026, null)->build()]);

    expect(autoRounds(2026))->toBe([
        ['cadence' => 'monthly', 'year' => 2026, 'quarter' => 4, 'month' => 11, 'window_start' => '2026-11-01', 'window_end' => '2026-11-30', 'status' => 'open'],
    ]);
});

it('creates nothing when the round exists, open or closed, and never reopens a closed one', function (): void {
    Round::factory()->create(['year' => 2026, 'quarter' => 4]);
    Round::factory()->closed()->create(['year' => 2026, 'quarter' => 3]);

    $created = app(EnsureRoundsForSubmissions::class)->execute([
        ParsedSubmissionBuilder::new()->asQuarterlyVisit()->withRoundRef(2026, 4)->build(),
        ParsedSubmissionBuilder::new()->asQuarterlyVisit()->withRoundRef(2026, 3)->build(),
    ]);

    expect($created)->toBe([])
        ->and(Round::query()->where(['year' => 2026, 'quarter' => 3])->sole()->status->value)->toBe('closed');
});

it('places a form that names no period by its visit date: an existing window first, else that quarter\'s new round', function (): void {
    // Q3 2026's window runs to 20 December (D-104): a 10 December visit stays in it.
    Round::factory()->create(['year' => 2026, 'quarter' => 3, 'window_start' => '2026-07-01', 'window_end' => '2026-12-20']);
    $on = fn (string $day) => ParsedSubmissionBuilder::new()->asQuarterlyVisit()->withRoundRef(null, null)
        ->withStartedAt(CarbonImmutable::parse("{$day} 09:00", 'Africa/Lagos'))->withEndedAt(CarbonImmutable::parse("{$day} 09:45", 'Africa/Lagos'))->build();

    app(EnsureRoundsForSubmissions::class)->execute([$on('2026-12-10')]);
    expect(Round::query()->where(['year' => 2026, 'quarter' => 4])->exists())->toBeFalse();

    app(EnsureRoundsForSubmissions::class)->execute([$on('2026-12-23')]);
    expect(Round::query()->where(['year' => 2026, 'quarter' => 4])->sole()->window_start->toDateString())->toBe('2026-10-01');
});

it('creates no round for a typo or an unreadable date: ROUND_WINDOW still holds those', function (int $year): void {
    $created = app(EnsureRoundsForSubmissions::class)->execute([ParsedSubmissionBuilder::new()->asQuarterlyVisit()->withRoundRef($year, 2)->build()]);

    expect($created)->toBe([])
        ->and(Round::query()->where('year', $year)->exists())->toBeFalse();
})->with(['before 2020' => [1970], 'past next year' => [2062]]);
