<?php

declare(strict_types=1);

use App\Domain\Round\Models\Round;
use App\Domain\Validation\Enums\Severity;
use App\Domain\Validation\Rules\RoundWindowRule;
use Carbon\CarbonImmutable;
use Tests\Support\ParsedSubmissionBuilder;

// ROUND_WINDOW (D-105): a visit counts in the round of the period its form names (the review year
// and quarter, or year and month for a monthly visit), whatever the visit date; that round must
// exist and be open. Only a form that does not name its period is placed by its visit date, in
// the one round of its cadence whose window holds it.

it('is a hard rule that needs the parse', function (): void {
    $rule = app(RoundWindowRule::class);

    expect($rule->code())->toBe('ROUND_WINDOW')
        ->and($rule->severity())->toBe(Severity::Hard)
        ->and($rule->dependsOnParse())->toBeTrue();
});

it('passes a visit whose form names an open round', function (): void {
    expect(checkRule(RoundWindowRule::class, ParsedSubmissionBuilder::new()->build()))->toBe([]);
});

it('passes a visit made after its round\'s window, however late: the form names the round', function (string $date): void {
    $q3 = Round::factory()->create(['year' => 2026, 'quarter' => 3, 'window_start' => '2026-07-01', 'window_end' => '2026-09-30']);
    $submission = ParsedSubmissionBuilder::new()->inRound($q3)->withStartedAt(CarbonImmutable::parse("{$date} 09:00"))->build();

    expect(checkRule(RoundWindowRule::class, $submission))->toBe([]);
})->with(['in December' => '2026-12-02', 'the next year' => '2027-02-20']);

it('fails a visit whose form names a period with no round, never guessing another', function (): void {
    $q2 = Round::factory()->create(['year' => 2026, 'quarter' => 2]);
    // Dated inside Q2's window, but the form says Q3 2026, which has no round.
    $failures = checkRule(RoundWindowRule::class, ParsedSubmissionBuilder::new()->inRound($q2)->withRoundRef(2026, 3)->build());

    expect($failures)->toHaveCount(1)
        ->and($failures[0]->severity)->toBe(Severity::Hard)
        ->and($failures[0]->detail)->toBe('the form says Q3 2026, and there is no round for Q3 2026')
        ->and($failures[0]->field)->toBe('round');
});

it('fails a visit whose form names a closed round', function (): void {
    $q1 = Round::factory()->closed()->create(['year' => 2026, 'quarter' => 1]);

    $failures = checkRule(RoundWindowRule::class, ParsedSubmissionBuilder::new()->inRound($q1)->build());

    expect($failures[0]->detail ?? null)->toBe('the form says Q1 2026, which is closed')
        ->and($failures[0]->field ?? null)->toBe('round');
});

it('follows the form even when the visit date falls in another round\'s window', function (): void {
    Round::factory()->create(['year' => 2026, 'quarter' => 2]);
    $q3 = Round::factory()->create(['year' => 2026, 'quarter' => 3]);
    // Dated 14 April (Q2's window), the form says Q3 2026.
    $submission = ParsedSubmissionBuilder::new()->inRound($q3)->withStartedAt(CarbonImmutable::parse('2026-04-14 09:00'))->build();

    expect(checkRule(RoundWindowRule::class, $submission))->toBe([]);
});

// ---- a form that does not name its period: placed by its visit date

it('places a form that does not name its period by its visit date', function (?int $year, ?int $quarter): void {
    expect(checkRule(RoundWindowRule::class, ParsedSubmissionBuilder::new()->withRoundRef($year, $quarter)->build()))->toBe([]);
})->with([
    'neither' => [null, null],
    'year only' => [2026, null],
]);

it('fails a form without a period whose date no window holds', function (): void {
    $q2 = Round::factory()->create(['year' => 2026, 'quarter' => 2]);
    $submission = ParsedSubmissionBuilder::new()->inRound($q2)->withRoundRef(null, null)->withStartedAt(CarbonImmutable::parse('2026-07-01 09:00'))->build();

    $failures = checkRule(RoundWindowRule::class, $submission);

    expect($failures[0]->detail ?? null)->toBe('the form does not say its period, and visit date 2026-07-01 is not inside any round\'s window')
        ->and($failures[0]->field ?? null)->toBe('started_at');
});

it('fails a form without a period whose date is in a closed round', function (): void {
    $q1 = Round::factory()->closed()->create(['year' => 2026, 'quarter' => 1]);
    $submission = ParsedSubmissionBuilder::new()->inRound($q1)->withRoundRef(null, null)->build();

    expect(checkRule(RoundWindowRule::class, $submission)[0]->detail ?? null)
        ->toBe('the form does not say its period, and visit date 2026-01-14 falls in Q1 2026, which is closed');
});

it('fails a form without a period whose date is inside two windows rather than pick one', function (): void {
    $q2 = Round::factory()->create(['year' => 2026, 'quarter' => 2]);
    Round::factory()->create(['year' => 2026, 'quarter' => 3, 'window_start' => '2026-06-20', 'window_end' => '2026-09-30']);
    $submission = ParsedSubmissionBuilder::new()->inRound($q2)->withRoundRef(null, null)
        ->withStartedAt(CarbonImmutable::parse('2026-06-25 09:00'))->build();

    expect(checkRule(RoundWindowRule::class, $submission)[0]->detail ?? null)
        ->toBe('the form does not say its period, and visit date 2026-06-25 falls inside more than one round\'s window (Q2 2026, Q3 2026)');
});

it('uses the submission time when the start did not parse', function (): void {
    $q2 = Round::factory()->create(['year' => 2026, 'quarter' => 2]);
    $submission = ParsedSubmissionBuilder::new()->inRound($q2)->withRoundRef(null, null)->withStartedAt(null)->build();

    expect(checkRule(RoundWindowRule::class, $submission))->toBe([]);
});

// ---- cadence (D-102): monthly and quarterly eDQA are independent exercises with their own rounds

it('binds a monthly visit to the monthly round of the month its form names', function (): void {
    Round::factory()->create(['year' => 2026, 'quarter' => 3]);
    $july = Round::factory()->monthly(7)->create(['year' => 2026]);

    expect(checkRule(RoundWindowRule::class, ParsedSubmissionBuilder::new()->inRound($july)->build()))->toBe([]);
});

it('binds a quarterly visit to its quarterly round, never to a monthly one', function (): void {
    $q3 = Round::factory()->create(['year' => 2026, 'quarter' => 3]);
    Round::factory()->monthly(7)->create(['year' => 2026]);

    expect(checkRule(RoundWindowRule::class, ParsedSubmissionBuilder::new()->inRound($q3)->build()))->toBe([]);
});

it('fails a monthly visit when only a quarterly round exists for its period', function (): void {
    $q3 = Round::factory()->create(['year' => 2026, 'quarter' => 3]);
    $submission = ParsedSubmissionBuilder::new()->inRound($q3)->asMonthlyVisit(7)->build();

    expect(checkRule(RoundWindowRule::class, $submission)[0]->detail ?? null)
        ->toBe('the form says July 2026, and there is no monthly round for July 2026');
});

it('fails a quarterly visit when only a monthly round exists for its period', function (): void {
    $july = Round::factory()->monthly(7)->create(['year' => 2026]);
    $submission = ParsedSubmissionBuilder::new()->inRound($july)->asQuarterlyVisit()->build();

    expect(checkRule(RoundWindowRule::class, $submission)[0]->detail ?? null)
        ->toBe('the form says Q3 2026, and there is no round for Q3 2026');
});

it('binds a monthly visit to the month its form names, whatever its date', function (): void {
    Round::factory()->monthly(7)->create(['year' => 2026]);
    $august = Round::factory()->monthly(8)->create(['year' => 2026]);
    $submission = ParsedSubmissionBuilder::new()->inRound($august)->withStartedAt(CarbonImmutable::parse('2026-07-14 09:00'))->build();

    expect(checkRule(RoundWindowRule::class, $submission))->toBe([]);
});

it('fails a monthly visit whose form names a closed monthly round, naming the month', function (): void {
    $july = Round::factory()->monthly(7)->closed()->create(['year' => 2026]);

    expect(checkRule(RoundWindowRule::class, ParsedSubmissionBuilder::new()->inRound($july)->build())[0]->detail ?? null)
        ->toBe('the form says July 2026, which is closed');
});
