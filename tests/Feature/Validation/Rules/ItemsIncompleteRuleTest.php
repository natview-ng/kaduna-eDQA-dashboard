<?php

declare(strict_types=1);

use App\Domain\Ingestion\DTOs\ItemResponseData;
use App\Domain\Ingestion\DTOs\ParsedSubmission;
use App\Domain\Scoring\Enums\Dimension;
use App\Domain\Validation\Enums\Severity;
use App\Domain\Validation\Rules\ItemsIncompleteRule;
use Tests\Support\ParsedSubmissionBuilder;

/** A visit whose form says Q2 2026, so its month slots are April, May and June. */
function q2Visit(): ParsedSubmissionBuilder
{
    return ParsedSubmissionBuilder::new()->withRoundRef(2026, 2);
}

it('is a hard rule that needs the parse', function (): void {
    $rule = app(ItemsIncompleteRule::class);

    expect($rule->code())->toBe('ITEMS_INCOMPLETE')
        ->and($rule->severity())->toBe(Severity::Hard)
        ->and($rule->dependsOnParse())->toBeTrue();
});

it('passes items in all nine dimension-month slots', function (): void {
    expect(checkRule(ItemsIncompleteRule::class, q2Visit()->build()))->toBe([]);
});

it('lists every missing slot', function (): void {
    $submission = q2Visit()
        ->withoutSlot(Dimension::Validity, 3)->withoutSlot(Dimension::Consistency, 2)->build();

    $failures = checkRule(ItemsIncompleteRule::class, $submission);

    expect($failures)->toHaveCount(1)
        ->and($failures[0]->severity)->toBe(Severity::Hard)
        ->and($failures[0]->detail)->toBe('No answers for Consistency in May 2026, Validity in June 2026.')
        ->and($failures[0]->field)->toBe('items');
});

it('counts an all-N/A slot as present: the calculator excludes it', function (): void {
    $builder = q2Visit();
    foreach (ParsedSubmissionBuilder::ITEM_CODES as $code) {
        $builder->withItemValue(Dimension::Availability, 2, $code, 'na');
    }

    expect(checkRule(ItemsIncompleteRule::class, $builder->build()))->toBe([]);
});

it('fails a dimension that is all N/A in every month', function (): void {
    $builder = q2Visit();
    foreach ([1, 2, 3] as $month) {
        foreach (ParsedSubmissionBuilder::ITEM_CODES as $code) {
            $builder->withItemValue(Dimension::Consistency, $month, $code, 'na');
        }
    }

    expect(checkRule(ItemsIncompleteRule::class, $builder->build())[0]->detail ?? null)
        ->toBe('Consistency has no applicable item in any month.');
});

it('reports missing slots and an all-N/A dimension together', function (): void {
    $builder = q2Visit()->withoutSlot(Dimension::Availability, 1)->withoutSlot(Dimension::Availability, 2);
    foreach (ParsedSubmissionBuilder::ITEM_CODES as $code) {
        $builder->withItemValue(Dimension::Availability, 3, $code, 'na');
    }

    expect(checkRule(ItemsIncompleteRule::class, $builder->build())[0]->detail ?? null)
        ->toBe("No answers for Availability in April 2026, Availability in May 2026.\nAvailability has no applicable item in any month.");
});

it('quarantines a legacy form with typed scores and no items (Q-16)', function (): void {
    $builder = q2Visit()->withRawNumericScore('availability_m1', 92.5);
    foreach (Dimension::cases() as $dimension) {
        foreach ([1, 2, 3] as $month) {
            $builder->withoutSlot($dimension, $month);
        }
    }

    $failures = checkRule(ItemsIncompleteRule::class, $builder->build());

    expect($failures)->toHaveCount(1)
        ->and($failures[0]->detail)->toBe('no item responses: this form recorded typed scores, which the portal never accepts as scores');
});

// An answer the form does not allow (the parser's 'invalid') is a missing answer. One
// among valid answers still fails: otherwise it would silently score as a fail.
it('treats an answer the form does not allow as missing, even among valid answers', function (): void {
    $submission = q2Visit()->withItemValue(Dimension::Availability, 1, 'tally_sheet', 'invalid')->build();

    $failures = checkRule(ItemsIncompleteRule::class, $submission);

    expect($failures)->toHaveCount(1)
        ->and($failures[0]->detail)->toBe('Availability, April 2026: an unreadable answer for question tally_sheet.');
});

it('reports a slot answered only with invalid answers as missing too', function (): void {
    $builder = q2Visit();
    foreach (ParsedSubmissionBuilder::ITEM_CODES as $code) {
        $builder->withItemValue(Dimension::Validity, 2, $code, 'invalid');
    }

    $failures = checkRule(ItemsIncompleteRule::class, $builder->build());

    expect($failures[0]->detail)->toStartWith("No answers for Validity in May 2026.\nValidity, May 2026: an unreadable answer for questions register_present, summary_form");
});

/** @param  list<array{0: string, 1: int, 2: mixed, 3: string}>  $answers  code, month slot, what was entered, what is allowed */
function refused(array $answers, ?int $quarter = 3): string
{
    $submission = ParsedSubmissionBuilder::new()->withRoundRef(2026, $quarter)->build();
    $items = array_map(fn (array $a): ItemResponseData => ItemResponseData::invalid(Dimension::Consistency, $a[1], $a[0], $a[2], $a[3]), $answers);
    $submission = new ParsedSubmission(...[...get_object_vars($submission), 'items' => [...$submission->items, ...$items]]);

    return checkRule(ItemsIncompleteRule::class, $submission)[0]->detail;
}

it('says what was entered, in which section, month and question, and what is allowed', function (): void {
    expect(refused([['q__9m_28', 3, 8, 'count3']]))->toBe(
        'Consistency, September 2026: 8 entered for question 9m. Allowed: 0 to 3. '
        .'9m: "How many of the three clients had their bio-data (age & sex) information correctly transferred from the daily general attendance register into the Tuberculosis clinic suspect register?"'
    );
});

it('groups many refused answers by month and by what was entered, without quoting each question', function (): void {
    expect(refused([
        ['q__7a_21', 1, 942, 'count3'], ['q__8a_21', 2, 966, 'count3'],
        ['q__7e_23', 1, 80, 'count3'], ['q__7f_23', 1, 80, 'count3'],
    ]))->toBe("Consistency, July 2026: 942 entered for question 7a; 80 entered for questions 7e, 7f. Allowed: 0 to 3.\n"
        .'Consistency, August 2026: 966 entered for question 8a. Allowed: 0 to 3.');
});

it('does not also call a section with refused answers all N/A', function (): void {
    $builder = q2Visit();
    foreach ([1, 2, 3] as $month) {
        foreach (ParsedSubmissionBuilder::ITEM_CODES as $i => $code) {
            $builder->withItemValue(Dimension::Consistency, $month, $code, $month === 1 && $i === 0 ? 'invalid' : 'na');
        }
    }

    expect(checkRule(ItemsIncompleteRule::class, $builder->build())[0]->detail)
        ->toStartWith('Consistency, April 2026: ')->not->toContain('no applicable item');
});

it('names the month by its place in the quarter when the form gives no quarter', function (): void {
    expect(refused([['unlabelled', 2, 'abc', 'number']], quarter: null))->toBe('Consistency, month 2: abc entered for question unlabelled. Allowed: a number.');
});

it('keeps what was entered through the stored snapshot', function (): void {
    $item = ItemResponseData::invalid(Dimension::Consistency, 3, 'q__9m_28', 99, 'count3');

    expect(ItemResponseData::fromArray($item->toArray()))->toEqual($item)
        ->and(ItemResponseData::invalid(Dimension::Consistency, 3, 'x', str_repeat('a', 90), null)->entered)->toHaveLength(40)
        ->and(ItemResponseData::invalid(Dimension::Consistency, 3, 'x', ['a'], null)->entered)->toBeNull();
});

// ---- A monthly visit (D-70): it covers the one slot of its month

/** A full submission cut down to the slots of a visit that covers only $slots. */
function onlySlots(array $slots, ?ParsedSubmission $submission = null): ParsedSubmission
{
    $submission ??= q2Visit()->build();

    return new ParsedSubmission(...[...get_object_vars($submission),
        'items' => array_values(array_filter($submission->items, fn (ItemResponseData $i): bool => in_array($i->monthSlot, $slots, true))),
        'monthSlots' => $slots,
    ]);
}

it('passes a monthly visit whose one slot has items in every dimension', function (): void {
    expect(checkRule(ItemsIncompleteRule::class, onlySlots([2])))->toBe([]);
});

it('requires a monthly visit\'s own slot in every dimension, and nothing else', function (): void {
    $submission = onlySlots([2]);
    $submission = new ParsedSubmission(...[...get_object_vars($submission),
        'items' => array_values(array_filter($submission->items, fn (ItemResponseData $i): bool => $i->dimension !== Dimension::Validity)),
    ]);

    expect(checkRule(ItemsIncompleteRule::class, $submission)[0]->detail)->toBe('No answers for Validity in May 2026.');
});

it('still fails a monthly visit whose one slot is all N/A in a dimension: nothing to score', function (): void {
    $submission = onlySlots([1]);
    $submission = new ParsedSubmission(...[...get_object_vars($submission),
        'items' => array_map(fn (ItemResponseData $i): ItemResponseData => $i->dimension === Dimension::Consistency
            ? new ItemResponseData($i->dimension, $i->monthSlot, $i->itemCode, 'na', false) : $i, $submission->items),
    ]);

    expect(checkRule(ItemsIncompleteRule::class, $submission)[0]->detail)->toContain('Consistency');
});

it('still requires all nine slots of a visit that does not say otherwise (every ODK form)', function (): void {
    $submission = onlySlots([2]);
    $submission = new ParsedSubmission(...[...get_object_vars($submission), 'monthSlots' => null]);

    expect(checkRule(ItemsIncompleteRule::class, $submission)[0]->detail)->toContain('Availability in April 2026')->toContain('Validity in June 2026');
});
