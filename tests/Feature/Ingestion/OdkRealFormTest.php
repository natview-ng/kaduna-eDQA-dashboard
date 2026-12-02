<?php

declare(strict_types=1);

use App\Domain\Ingestion\DTOs\ItemResponseData;
use App\Domain\Scoring\CurrentRuleVersion;
use App\Domain\Scoring\ScoreCalculator;
use Database\Seeders\ScoringRuleVersionSeeder;

// The client's ODK Central form (D-103): EDQA_Tool_Updated5.xlsx, form_id
// eDQA_Checklist_updated_tool_final, version 2026010101. It asks the Kobo form's questions with a
// few changes: counts are decimals so ".99" can say "cannot be verified", the L&D counts moved into
// the ANC/PNC group, daily attendance is scored for every month of every quarter, and the facility
// choices carry official IDs. No ODK submission has been seen yet (the client hosts Central), so the
// real Kobo visit is rewritten as the new form and ODK Central's OData would serve it: each answer at
// the new form's path, counts as decimals, groups nested, the geopoint as GeoJSON, Central's __id and
// __system. It must read and score as the form scores itself; ".99" is the one deliberate difference.

/**
 * The real Kobo visit as an OData entry of the ODK form.
 *
 * @param  array<string, mixed>  $kobo
 * @return array<string, mixed>
 */
function asOdkEntry(array $kobo, string $formVersion = '2026010101'): array
{
    // Where the new form keeps each scored answer (the ODK rules' paths, by question name), and
    // which answers are counts (decimals now).
    $pathOf = [];
    $counts = [];
    foreach (config('edqa_item_rules')['odk-2026010101'] as $rule) {
        foreach ($rule['paths'] as $path) {
            $pathOf[substr($path, (int) strrpos($path, '.') + 1)] = $path;
            if ($rule['kind'] === 'match') {
                $counts[$path] = true;
            }
        }
    }

    $entry = [];
    foreach ($kobo as $key => $value) {
        if (str_starts_with($key, '_') || str_starts_with($key, 'formhub/') || str_starts_with($key, 'meta/')) {
            continue;
        }
        $leaf = substr($key, (int) strrpos('/'.$key, '/'));
        $path = $pathOf[$leaf] ?? str_replace('/', '.', $key);
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            $value = isset($counts[$path]) ? (float) $value : (int) $value; // OData types numbers
        }
        if ($path === 'details_ass.location' && is_string($value)) {
            [$lat, $lng, $alt] = array_map('floatval', explode(' ', $value));
            $value = ['type' => 'Point', 'coordinates' => [$lng, $lat, $alt], 'properties' => ['accuracy' => 5.0]];
        }
        data_set($entry, $path, $value);
    }
    // The form's official facility choice for the visit's facility (its matching_review sheet).
    data_set($entry, 'description_facility.healthfacility', '1086_ikara_primary_health_centre_malam_sambo');
    $entry['__id'] = $kobo['meta/instanceID'];
    $entry['meta'] = ['instanceID' => $kobo['meta/instanceID']];
    $entry['__system'] = [
        'submissionDate' => $kobo['_submission_time'].'.000Z',
        'updatedAt' => null,
        'submitterName' => 'fixture',
        'deviceId' => 'collect:fixture',
        'formVersion' => $formVersion,
    ];

    return $entry;
}

/**
 * A visit's validity items, by code.
 *
 * @param  list<ItemResponseData>  $items
 * @return array<string, string>
 */
function validityByCode(array $items): array
{
    $out = [];
    foreach ($items as $item) {
        if ($item->dimension->value === 'validity') {
            $out[$item->itemCode] = $item->value;
        }
    }

    return $out;
}

beforeEach(function (): void {
    $this->seed(ScoringRuleVersionSeeder::class);
    CurrentRuleVersion::forget();
    $this->kobo = json_decode((string) file_get_contents(base_path('tests/Fixtures/sources/kobo/real/monthly-visit-september.json')), true, flags: JSON_THROW_ON_ERROR);
});

it('reads an ODK submission on form version 2026010101 as the same visit from Kobo', function (): void {
    $odk = odkParse(asOdkEntry($this->kobo));
    $kobo = koboParse($this->kobo);

    expect($odk->formVersionKnown)->toBeTrue()
        ->and($odk->formVersion)->toBe('2026010101')
        ->and($odk->source)->toBe('odk')
        ->and([$odk->roundYear, $odk->roundQuarter, $odk->monthSlots])->toBe([2026, 3, [3]])
        ->and($odk->facilityRef)->toBe('1086_ikara_primary_health_centre_malam_sambo')
        ->and($odk->lgaRef)->toBe($kobo->lgaRef)
        ->and($odk->assessorName)->toBe($kobo->assessorName)
        ->and($odk->outOfScope)->toBeNull()
        ->and($odk->gps)->toBe($kobo->gps)
        ->and(collect($odk->items)->where('value', ItemResponseData::INVALID))->toBeEmpty()
        ->and(count($odk->items))->toBe(count($kobo->items));
});

it('scores the ODK submission exactly as the form scored itself', function (): void {
    $parsed = odkParse(asOdkEntry($this->kobo));
    $card = app(ScoreCalculator::class)->calculate($parsed->items, app(CurrentRuleVersion::class)->config());

    expect(round($card->dimensions['availability'], 2))->toBe((float) $this->kobo['availability_score_pct'])
        ->and(round($card->dimensions['consistency'], 2))->toBe((float) $this->kobo['consistency_score_pct'])
        ->and(round($card->dimensions['validity'], 2))->toBe((float) $this->kobo['validity_score_pct'])
        ->and(round($card->overall, 2))->toBe((float) $this->kobo['overall_dqa_score_pct']);
});

it('fails a validity item when any count is .99, "cannot be verified", even when all three say .99', function (): void {
    $entry = asOdkEntry($this->kobo);
    $before = validityByCode(odkParse($entry)->items);

    data_set($entry, 'monthly_section.m_health_fac_att.m_dhis_1', 0.99);
    data_set($entry, 'monthly_section.m_health_fac_att.m_msf_1', 0.99);
    data_set($entry, 'monthly_section.m_health_fac_att.m_register_1', 0.99);
    data_set($entry, 'monthly_section.m_anc_pnc.m_register_21', 0.99);
    $after = validityByCode(odkParse($entry)->items);

    expect($after['m_dhis_1_m_msf_1_m_register_1'])->toBe('fail')
        ->and($after['m_dhis_21_m_msf_21_m_register_21'])->toBe('fail');
    unset($after['m_dhis_1_m_msf_1_m_register_1'], $after['m_dhis_21_m_msf_21_m_register_21'], $before['m_dhis_1_m_msf_1_m_register_1'], $before['m_dhis_21_m_msf_21_m_register_21']);
    expect($after)->toBe($before); // nothing else moves
});

it('keeps .99 an ordinary number on the Kobo form, which has no such code', function (): void {
    $raw = $this->kobo;
    foreach (['m_dhis_1', 'm_msf_1', 'm_register_1'] as $name) {
        $raw["monthly_section/m_health_fac_att/{$name}"] = '0.99';
    }

    expect(validityByCode(koboParse($raw)->items)['m_dhis_1_m_msf_1_m_register_1'])->toBe('pass');
});

it('scores a quarterly visit\'s daily attendance in each month of its own quarter', function (): void {
    $entry = asOdkEntry($this->kobo);
    $entry['period_visit'] = 'quarterly_dqa';
    $entry['review_quarter'] = 'q2';
    $parsed = odkParse($entry);

    $attendance = collect($parsed->items)->filter(fn (ItemResponseData $i): bool => preg_match('/^q__[0-9]+_[defg]$/', $i->itemCode) === 1);
    expect($attendance->pluck('itemCode')->unique()->sort()->values()->all())
        ->toBe(['q__4_d', 'q__4_e', 'q__4_f', 'q__4_g', 'q__5_d', 'q__5_e', 'q__5_f', 'q__5_g', 'q__6_d', 'q__6_e', 'q__6_f', 'q__6_g'])
        ->and($attendance->pluck('monthSlot')->unique()->sort()->values()->all())->toBe([1, 2, 3]);
});

it('holds an ODK submission on any other form version: never read with another map (hard rule 12)', function (): void {
    foreach (['2024010101', '2026010102'] as $version) {
        $parsed = odkParse(asOdkEntry($this->kobo, formVersion: $version));

        expect($parsed->formVersionKnown)->toBeFalse()
            ->and($parsed->formVersion)->toBe($version);
    }
});
