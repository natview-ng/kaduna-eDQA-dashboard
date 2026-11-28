<?php

declare(strict_types=1);

namespace App\Domain\Validation\DTOs;

use App\Domain\Round\Enums\RoundCadence;
use App\Domain\Round\Enums\RoundStatus;
use App\Domain\Round\Support\RoundLabel;
use Carbon\CarbonImmutable;

/**
 * A round as the validation context holds it. The window dates are inclusive local days. A
 * monthly round (D-102) carries its month; its quarter is the one the month falls in.
 */
final readonly class RoundSnapshot
{
    public function __construct(
        public int $id,
        public int $year,
        public int $quarter,
        public RoundStatus $status,
        public CarbonImmutable $windowStart,
        public CarbonImmutable $windowEnd,
        public ?int $ruleVersionId = null, // pinned once closed (D-32)
        public RoundCadence $cadence = RoundCadence::Quarterly,
        public ?int $month = null,
    ) {}

    public function isOpen(): bool
    {
        return $this->status === RoundStatus::Open;
    }

    /** @param  CarbonImmutable  $day  a local calendar day (time ignored) */
    public function contains(CarbonImmutable $day): bool
    {
        $date = $day->toDateString();

        return $date >= $this->windowStart->toDateString() && $date <= $this->windowEnd->toDateString();
    }

    /**
     * Orders rounds of one cadence in time: 2025 Q4 < 2026 Q1, or June 2026 < July 2026. Never
     * compare the sequences of two cadences: they are independent exercises.
     */
    public function sequence(): int
    {
        return $this->month === null ? $this->year * 4 + $this->quarter : $this->year * 12 + $this->month;
    }

    /** "Q2 2026" or "July 2026". */
    public function label(): string
    {
        return RoundLabel::of($this->year, $this->quarter, $this->month);
    }
}
