<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Round\Enums\RoundStatus;
use App\Domain\Round\Models\Round;
use App\Domain\Scoring\Models\ScoringRuleVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An open round whose window is its calendar quarter. Pass year and quarter to pick one.
 *
 * @extends Factory<Round>
 */
final class RoundFactory extends Factory
{
    protected $model = Round::class;

    public function definition(): array
    {
        return [
            // Unique (year, quarter) across a test run.
            'year' => fake()->unique()->numberBetween(2100, 9999),
            'quarter' => fake()->numberBetween(1, 4),
            'window_start' => fn (array $a): string => self::quarterStart($a)->toDateString(),
            'window_end' => fn (array $a): string => self::quarterStart($a)->addMonths(3)->subDay()->toDateString(),
            'status' => RoundStatus::Open,
        ];
    }

    /**
     * A monthly round (D-102) whose window is its calendar month. The year still comes from the
     * definition or create(['year' => …]); the quarter is the one the month falls in.
     */
    public function monthly(int $month): self
    {
        return $this->state([
            'cadence' => 'monthly',
            'month' => $month,
            'quarter' => intdiv($month - 1, 3) + 1,
            'window_start' => fn (array $a): string => CarbonImmutable::create((int) $a['year'], $month, 1)->toDateString(),
            'window_end' => fn (array $a): string => CarbonImmutable::create((int) $a['year'], $month, 1)->endOfMonth()->toDateString(),
        ]);
    }

    public function closed(): self
    {
        // Closing pins the version the round was scored with (D-32): the current published one.
        return $this->state([
            'status' => RoundStatus::Closed,
            'closed_at' => now(),
            'rule_version_id' => fn (): int => (int) (ScoringRuleVersion::query()->whereNotNull('published_at')->orderByDesc('version')->value('id')
                ?? ScoringRuleVersion::factory()->published()->create()->id),
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private static function quarterStart(array $attributes): CarbonImmutable
    {
        return CarbonImmutable::create((int) $attributes['year'], 3 * (int) $attributes['quarter'] - 2, 1);
    }
}
