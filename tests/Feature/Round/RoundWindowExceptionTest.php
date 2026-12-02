<?php

declare(strict_types=1);

use App\Domain\Round\Actions\CreateRound;
use App\Domain\Round\Actions\UpdateRoundWindow;
use App\Domain\Round\Exceptions\RoundActionRefused;
use App\Domain\Round\Models\Round;
use App\Models\User;
use Carbon\CarbonImmutable;

// D-104: a one-off exception to the 45-day late-visit limit. The Q3 2026 quarterly round may keep
// its window open to 20 December 2026, for the visits made late in that quarter's exercise. Every
// other round, before and after, keeps the rule (edqa.rounds.window_grace_days).

beforeEach(function (): void {
    $this->admin = User::factory()->create();
});

function on(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date);
}

it('lets the Q3 2026 quarterly window stay open to 20 December 2026', function (): void {
    $result = app(CreateRound::class)->execute(2026, 3, on('2026-07-01'), on('2026-12-20'), $this->admin);

    expect($result->round->window_end->toDateString())->toBe('2026-12-20');
});

it('refuses a Q3 2026 window past 20 December, naming the exception\'s date', function (): void {
    expect(fn () => app(CreateRound::class)->execute(2026, 3, on('2026-07-01'), on('2026-12-21'), $this->admin))
        ->toThrow(RoundActionRefused::class, '2026-12-20');
});

it('lets the Q3 2026 window be moved within the exception, and no further', function (): void {
    $round = app(CreateRound::class)->execute(2026, 3, on('2026-07-01'), on('2026-11-14'), $this->admin)->round;

    app(UpdateRoundWindow::class)->execute($round, on('2026-07-01'), on('2026-12-20'), $this->admin, 'one-off late visits (D-104)');
    expect($round->refresh()->window_end->toDateString())->toBe('2026-12-20');

    expect(fn () => app(UpdateRoundWindow::class)->execute($round, on('2026-07-01'), on('2026-12-31'), $this->admin, 'too far'))
        ->toThrow(RoundActionRefused::class);
});

it('keeps the 45-day rule for every other round', function (): void {
    // Q4 2026: 45 days after 31 December is 14 February 2027.
    expect(fn () => app(CreateRound::class)->execute(2026, 4, on('2026-12-21'), on('2027-02-15'), $this->admin))->toThrow(RoundActionRefused::class, '45');
    // Q3 2027: the same quarter a year later.
    expect(fn () => app(CreateRound::class)->execute(2027, 3, on('2027-07-01'), on('2027-12-20'), $this->admin))->toThrow(RoundActionRefused::class, '45');
    // September 2026, a monthly round inside Q3 2026: the exception is for the quarterly round only.
    expect(fn () => app(CreateRound::class)->executeMonthly(2026, 9, on('2026-09-01'), on('2026-12-20'), $this->admin))->toThrow(RoundActionRefused::class, '45');

    expect(Round::query()->count())->toBe(0);
});
