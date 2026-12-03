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
 * ROUND_WINDOW: the visit must count in an open round (D-105).
 *
 * - A form that names its period (the review year and quarter, or year and month for a monthly
 *   visit, D-102) counts in that period's round of its own cadence, whatever the visit date: there
 *   is no late-visit limit. No round for that period, or a closed one, quarantines.
 * - A form that does not name its period is placed by its visit date (start, else submission
 *   time) in the one round of its cadence whose window holds it (D-28). No such round, two of
 *   them, or a closed one quarantines. The nearest round is never guessed (hard rule 12).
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
        $monthly = $submission->cadence() === RoundCadence::Monthly;

        if ($submission->namesPeriod()) {
            $period = $monthly
                ? RoundLabel::month((int) $submission->roundYear, (int) $submission->roundMonth)
                : RoundLabel::of((int) $submission->roundYear, (int) $submission->roundQuarter);
            $round = $context->roundNamed($submission);
            if ($round === null) {
                return [$this->fail($monthly ? 'detail_period_monthly' : 'detail_period', ['period' => $period], 'round')];
            }

            return $round->isOpen() ? [] : [$this->fail('detail_period_closed', ['round' => $round->label()], 'round')];
        }

        $date = $submission->visitDate()->toDateString();
        $field = $submission->startedAt !== null ? 'started_at' : 'submitted_at';
        $rounds = $context->roundsContaining($submission->visitDate(), $submission->cadence());

        if ($rounds === []) {
            return [$this->fail($monthly ? 'detail_monthly' : 'detail', ['date' => $date], $field)];
        }
        if (count($rounds) > 1) {
            $labels = array_map(fn (RoundSnapshot $r): string => $r->label(), $rounds);

            return [$this->fail('detail_ambiguous', ['date' => $date, 'rounds' => implode(', ', $labels)], $field)];
        }

        return $rounds[0]->isOpen() ? [] : [$this->fail('detail_closed', ['date' => $date, 'round' => $rounds[0]->label()], $field)];
    }
}
