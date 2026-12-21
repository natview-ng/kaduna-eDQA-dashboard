<?php

declare(strict_types=1);

namespace App\Domain\Validation\Rules;

use App\Domain\Ingestion\DTOs\ItemResponseData;
use App\Domain\Ingestion\DTOs\ParsedSubmission;
use App\Domain\Scoring\Enums\Dimension;
use App\Domain\Validation\Contracts\ValidationRule;
use App\Domain\Validation\Enums\Severity;
use App\Domain\Validation\Rules\Concerns\BuildsFailures;
use App\Domain\Validation\Support\ItemCoverage;
use App\Domain\Validation\ValidationContext;

/**
 * ITEMS_INCOMPLETE: every dimension × month slot the visit covers (all nine, or a monthly visit's
 * three, D-70) needs at least one item response, and each
 * dimension needs at least one applicable item (a missing dimension cannot be averaged).
 *
 * A legacy form with typed scores and no items lands here too (Q-16): scores are only ever
 * derived from items (hard rule 2), so there is no path that accepts them.
 *
 * The detail names the section, the calendar month and the form's own question numbers, and for an
 * answer the form does not allow what was entered and what is allowed: enough to correct it at the
 * source without opening the record.
 */
final class ItemsIncompleteRule implements ValidationRule
{
    use BuildsFailures;

    /** Up to this many refused answers, each question is quoted in full; beyond it, by number only. */
    private const QUOTE_UP_TO = 3;

    public function code(): string
    {
        return 'ITEMS_INCOMPLETE';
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
        if ($submission->items === [] && $submission->rawNumericScores !== null) {
            return [$this->fail('detail_typed_scores', field: 'items')];
        }

        $parts = [];
        $missing = ItemCoverage::missing($submission->items, $submission->coveredSlots());
        if ($missing !== []) {
            $parts[] = $this->text('detail', ['slots' => implode($this->text('list_separator'), array_map(
                fn (array $slot): string => $this->place($slot[0], $slot[1], $submission, 'slot'), $missing,
            ))]);
        }
        // An answer outside the choice list is a missing answer: one is enough, or it would
        // score as a fail.
        array_push($parts, ...$this->invalidParts($submission));
        // Not for a section with refused answers: those are why it cannot be scored, and are listed above.
        $refused = array_map(fn (ItemResponseData $item): Dimension => $item->dimension, ItemCoverage::invalidItems($submission->items));
        foreach (ItemCoverage::unscorableDimensions($submission->items) as $dimension) {
            if (in_array($dimension, $refused, true)) {
                continue;
            }
            $parts[] = $this->text('detail_all_na', ['dimension' => $dimension->label()]);
        }

        return $parts === [] ? [] : [$this->failWithDetail(implode($this->text('separator'), $parts), 'items')];
    }

    /**
     * One sentence per section, month and kind of question: "Consistency, July 2026: 99 entered for
     * questions 7e, 7f, 7g; 942 entered for question 7a. Allowed: 0 to 3."
     *
     * @return list<string>
     */
    private function invalidParts(ParsedSubmission $submission): array
    {
        $items = ItemCoverage::invalidItems($submission->items);
        usort($items, fn (ItemResponseData $a, ItemResponseData $b): int => $a->monthSlot <=> $b->monthSlot); // stable: the form's order within a month

        $groups = [];
        foreach ($items as $item) {
            $groups[$this->place($item->dimension, $item->monthSlot, $submission)][$item->allows ?? ''][$item->entered ?? ''][] = $item;
        }

        $parts = [];
        foreach ($groups as $place => $byAllowed) {
            foreach ($byAllowed as $allows => $byEntered) {
                $entries = [];
                $quotes = [];
                foreach ($byEntered as $entered => $same) {
                    $numbers = array_map(fn (ItemResponseData $i): string => self::question($i)[0], $same);
                    $entries[] = $this->text($entered === '' ? 'entry_unreadable' : 'entry', [
                        'value' => $entered,
                        'questions' => $this->text(count($numbers) === 1 ? 'question' : 'questions', ['numbers' => implode($this->text('list_separator'), $numbers)]),
                    ]);
                    foreach (count($items) <= self::QUOTE_UP_TO ? $same : [] as $item) {
                        [$number, $wording] = self::question($item);
                        if ($wording !== null) {
                            $quotes[] = ' '.$this->text('quote', ['number' => $number, 'wording' => $wording]);
                        }
                    }
                }
                $parts[] = $this->text('detail_invalid', ['place' => $place, 'entries' => implode($this->text('entry_separator'), $entries)])
                    .(in_array($allows, ItemResponseData::ALLOWS, true) ? ' '.$this->text("allows_{$allows}") : '')
                    .implode('', $quotes);
            }
        }

        return $parts;
    }

    /** The section and calendar month of a slot: "Consistency, September 2026"; "month 3" when the form gives no quarter. */
    private function place(Dimension $dimension, int $slot, ParsedSubmission $submission, string $key = 'place'): string
    {
        $months = __('common.months');
        $quarter = $submission->roundQuarter;
        $month = is_array($months) && $quarter !== null ? ($months[($quarter - 1) * 3 + $slot - 1] ?? null) : null;

        return $this->text($key, [
            'section' => $dimension->label(),
            'month' => is_string($month) ? trim("{$month} {$submission->roundYear}") : $this->text('month_slot', ['slot' => $slot]),
        ]);
    }

    /**
     * The question's number and wording on the form (lang/en/items.php: "9m.How many of…"); its code
     * and no wording when the form's labels are not known.
     *
     * @return array{0: string, 1: ?string}
     */
    private static function question(ItemResponseData $item): array
    {
        $key = "items.{$item->dimension->value}.{$item->itemCode}";
        $label = __($key);
        if (! is_string($label) || $label === $key) {
            return [$item->itemCode, null];
        }

        return preg_match('/^(\d+[a-z]*)\s*[.)]\s*(.+)$/isD', trim($label), $m) === 1 ? [$m[1], $m[2]] : [$item->itemCode, $label];
    }
}
