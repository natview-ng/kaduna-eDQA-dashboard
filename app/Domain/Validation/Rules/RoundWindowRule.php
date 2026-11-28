<?php

declare(strict_types=1);

namespace App\Domain\Validation\Rules;

use App\Domain\Ingestion\DTOs\ParsedSubmission;
use App\Domain\Round\Enums\RoundCadence;
use App\Domain\Round\Support\RoundLabel;
use App\Domain\Validation\Contracts\ValidationRule;
use App\Domain\Validation\DTOs\RoundSnapshot;
use App\Domain\Validation\Enums\Severity;
use App\Domain\Validation\Rules\Concerns\BuildsFailures;
use App\Domain\Validation\ValidationContext;

/**
 * ROUND_WINDOW: the visit date (start, else submission time) must fall inside exactly one window
 * among the rounds of the visit's own cadence (D-102: a monthly visit only binds to a monthly
 * round, a quarterly visit to a quarterly one), that round must be open, and when the form names
 * its period it must be that round's (D-28): year and quarter for a quarterly visit, year and
 * month for a monthly one. The nearest round is never guessed: no round, two overlapping rounds,
 * a closed round and a disagreeing form each quarantine with their own detail.
 */
final class RoundWindowRule implements ValidationRule
{
    use BuildsFailures;

    public function code(): string
    {
        return 'ROUND_WINDOW';
    }

    public function severity(): Severity
    {
        return Severity::Hard;
    }

    public function dependsOnParse(): bool
    {
        return true;
    }

    public function check(ParsedSubmission $submission, ValidationContext $context): array
    {
        $date = $submission->visitDate()->toDateString();
        $field = $submission->startedAt !== null ? 'started_at' : 'submitted_at';
        $monthly = $submission->cadence() === RoundCadence::Monthly;
        $rounds = $context->roundsContaining($submission->visitDate(), $submission->cadence());

        if ($rounds === []) {
            return [$this->fail($monthly ? 'detail_monthly' : 'detail', ['date' => $date], $field)];
        }
        if (count($rounds) > 1) {
            $labels = array_map(fn (RoundSnapshot $r): string => $r->label(), $rounds);

            return [$this->fail('detail_ambiguous', ['date' => $date, 'rounds' => implode(', ', $labels)], $field)];
        }

        $round = $rounds[0];
        $label = $round->label();
        $failures = [];

        if (! $round->isOpen()) {
            $failures[] = $this->fail('detail_closed', ['date' => $date, 'round' => $label], $field);
        }

        $declared = $this->declaredPeriod($submission, $round, $monthly);
        if ($declared !== null) {
            $failures[] = $this->fail('detail_declared', ['declared' => $declared, 'date' => $date, 'round' => $label], 'round');
        }

        return $failures;
    }

    /** The period the form names, when it names one in full and it is not the round's; else null. */
    private function declaredPeriod(ParsedSubmission $submission, RoundSnapshot $round, bool $monthly): ?string
    {
        $year = $submission->roundYear;
        if ($year === null) {
            return null;
        }
        if ($monthly) {
            $month = $submission->roundMonth;

            return $month !== null && ($year !== $round->year || $month !== $round->month) ? RoundLabel::month($year, $month) : null;
        }
        $quarter = $submission->roundQuarter;

        return $quarter !== null && ($year !== $round->year || $quarter !== $round->quarter) ? RoundLabel::of($year, $quarter) : null;
    }
}
