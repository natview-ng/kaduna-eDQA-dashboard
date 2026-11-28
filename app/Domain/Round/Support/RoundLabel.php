<?php

declare(strict_types=1);

namespace App\Domain\Round\Support;

/**
 * The one way to name a round: "Q2 2026" for a quarterly round (reporting.round_label), or
 * "July 2026" for a monthly one (reporting.month_label, D-102).
 */
final class RoundLabel
{
    public static function of(int $year, int $quarter, ?int $month = null): string
    {
        if ($month !== null) {
            return self::month($year, $month);
        }

        return (string) __('reporting.round_label', ['quarter' => (string) $quarter, 'year' => (string) $year]);
    }

    /** "July 2026". */
    public static function month(int $year, int $month): string
    {
        return (string) __('reporting.month_label', ['month' => (string) __("reporting.months.{$month}"), 'year' => (string) $year]);
    }
}
