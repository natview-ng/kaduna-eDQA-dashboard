<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Facility\Models\Facility;
use App\Domain\Ingestion\DTOs\ItemResponseData;
use App\Domain\Ingestion\DTOs\ParsedSubmission;
use App\Domain\Ingestion\FieldMap;
use App\Domain\Round\Models\Round;
use App\Domain\Scoring\Enums\Dimension;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Builds a ParsedSubmission that passes every validation rule by default: an active facility,
 * an open round whose window holds the visit, all 3 dimensions × 3 month slots with items scoring
 * 75 (not all perfect), a 45-minute visit and the default form version.
 *
 * The facility and round are created on build() unless given. Each with*() / without*() breaks
 * exactly one thing; nothing else is adjusted to match. withRawStart('FEBRUARY'), for example,
 * changes only the raw string, not startedAt: pair it with withStartedAt(null) to mimic the parser.
 */
final class ParsedSubmissionBuilder
{
    /** Item codes per slot; the default answers are pass, pass, pass, fail (75). */
    public const ITEM_CODES = ['register_present', 'summary_form', 'tally_sheet', 'reporting_rate'];

    public const VISIT_MINUTES = 45;

    private ?Facility $facility = null;

    private ?Round $round = null;

    /** @var array<string, mixed> Overrides of ParsedSubmission fields, applied last. */
    private array $overrides = [];

    /** @var array<string, true> "dimension:slot" pairs to leave out. */
    private array $missingSlots = [];

    /** @var array<string, string> "dimension:slot:item" => value. */
    private array $itemValues = [];

    /** @var list<array{0: Dimension, 1: int, 2: string, 3: list<string>}> questions answered as several checks. */
    private array $checks = [];

    private ?int $visitMinutes = null;

    /** A monthly visit's month (D-102); null follows the round: monthly for a monthly round. */
    private ?int $visitMonth = null;

    private bool $quarterlyVisit = false;

    public static function new(): self
    {
        return new self;
    }

    public function forFacility(Facility $facility): self
    {
        $this->facility = $facility;

        return $this;
    }

    public function inRound(Round $round): self
    {
        $this->round = $round;

        return $this;
    }

    public function withInstanceId(string $instanceId): self
    {
        return $this->set('instanceId', $instanceId);
    }

    public function withDeprecatedId(?string $deprecatedId): self
    {
        return $this->set('deprecatedId', $deprecatedId);
    }

    /**
     * By default formVersionKnown follows the config, as the parser would set it; pass $known
     * to make the parser's answer disagree with the config.
     */
    /** A submission from another source (its key in edqa.sources). */
    public function fromSource(string $key): self
    {
        return $this->set('source', $key);
    }

    public function withFormVersion(string $version, ?bool $known = null): self
    {
        $this->set('formVersion', $version);

        return $this->set('formVersionKnown', $known ?? array_key_exists($version, self::knownVersions()));
    }

    public function withLga(?string $lgaRef): self
    {
        return $this->set('lgaRef', $lgaRef);
    }

    public function withWard(?string $wardRef): self
    {
        return $this->set('wardRef', $wardRef);
    }

    public function withFacilityRef(?string $facilityRef): self
    {
        return $this->set('facilityRef', $facilityRef);
    }

    /**
     * A monthly visit for the month (D-102): it covers that month's one slot, and its form names
     * the month. By default a visit follows its round: monthly in a monthly round.
     */
    public function asMonthlyVisit(int $month): self
    {
        $this->visitMonth = $month;
        $this->quarterlyVisit = false;

        return $this;
    }

    /** A quarterly visit, whatever its round's cadence. */
    public function asQuarterlyVisit(): self
    {
        $this->quarterlyVisit = true;
        $this->visitMonth = null;

        return $this;
    }

    public function withRoundRef(?int $year, ?int $quarter): self
    {
        $this->set('roundYear', $year);

        return $this->set('roundQuarter', $quarter);
    }

    public function withRawStart(string $rawStart): self
    {
        return $this->set('rawStart', $rawStart);
    }

    public function withRawEnd(string $rawEnd): self
    {
        return $this->set('rawEnd', $rawEnd);
    }

    public function withStartedAt(?CarbonImmutable $startedAt): self
    {
        return $this->set('startedAt', $startedAt);
    }

    public function withEndedAt(?CarbonImmutable $endedAt): self
    {
        return $this->set('endedAt', $endedAt);
    }

    /** Visit length; moves endedAt (and rawEnd) only. */
    public function withVisitMinutes(int $minutes): self
    {
        $this->visitMinutes = $minutes;

        return $this;
    }

    public function withAssessor(string $assessorName): self
    {
        return $this->set('assessorName', $assessorName);
    }

    public function withDeviceId(?string $deviceId): self
    {
        return $this->set('deviceId', $deviceId);
    }

    /** @param  array<string, float>|null  $gps */
    public function withGps(?array $gps): self
    {
        return $this->set('gps', $gps);
    }

    public function withoutSlot(Dimension $dimension, int $monthSlot): self
    {
        $this->missingSlots["{$dimension->value}:{$monthSlot}"] = true;

        return $this;
    }

    /** @param  'pass'|'fail'|'na'  $value */
    public function withItemValue(Dimension $dimension, int $monthSlot, string $itemCode, string $value): self
    {
        $this->itemValues["{$dimension->value}:{$monthSlot}:{$itemCode}"] = $value;

        return $this;
    }

    /**
     * An extra question answered as several checks under one code, as the real Kobo form's
     * consistency items are (D-67: "2 of 3 clients" is 2 passes of 3 checks).
     *
     * @param  list<'pass'|'fail'|'na'>  $values
     */
    public function withChecks(Dimension $dimension, int $monthSlot, string $itemCode, array $values): self
    {
        $this->checks[] = [$dimension, $monthSlot, $itemCode, $values];

        return $this;
    }

    /** @param  'pass'|'fail'|'na'  $value */
    public function withAllItems(string $value): self
    {
        foreach (Dimension::cases() as $dimension) {
            foreach ([1, 2, 3] as $slot) {
                foreach (self::ITEM_CODES as $code) {
                    $this->withItemValue($dimension, $slot, $code, $value);
                }
            }
        }

        return $this;
    }

    /** Legacy numeric-entry forms only, keyed "availability_m1" etc. */
    public function withRawNumericScore(string $key, float $score): self
    {
        $scores = $this->overrides['rawNumericScores'] ?? [];
        $scores[$key] = $score;

        return $this->set('rawNumericScores', $scores);
    }

    public function build(): ParsedSubmission
    {
        $facility = $this->facility ??= Facility::factory()->create();
        $round = $this->round ??= Round::factory()->create();
        $facility->loadMissing(['lga', 'ward']);

        // 09:00 on the 14th day of the window, local time.
        $startedAt = CarbonImmutable::parse($round->window_start->toDateString().' 09:00', (string) config('app.timezone'))->addDays(13);
        $endedAt = $startedAt->addMinutes($this->visitMinutes ?? self::VISIT_MINUTES);

        $month = $this->quarterlyVisit ? null : ($this->visitMonth ?? ($round->isMonthly() ? $round->month : null));
        $slot = $month === null ? null : ($month - 1) % 3 + 1;

        $instanceId = 'uuid:'.Str::uuid()->toString();
        $fields = [
            'source' => 'odk',
            'externalId' => $instanceId,
            'instanceId' => $instanceId,
            'deprecatedId' => null,
            'formVersion' => (string) config('edqa_field_maps.current.odk'),
            'formVersionKnown' => true,
            'submittedAt' => $endedAt->addMinutes(5),
            'startedAt' => $startedAt,
            'endedAt' => $endedAt,
            'rawStart' => $startedAt->format('Y-m-d\TH:i:s.vP'),
            'rawEnd' => $endedAt->format('Y-m-d\TH:i:s.vP'),
            'lgaRef' => $facility->lga->code,
            'wardRef' => $facility->ward->code,
            'facilityRef' => $facility->code,
            'roundYear' => $round->year,
            'roundQuarter' => $month === null ? $round->quarter : intdiv($month - 1, 3) + 1,
            'assessorName' => 'Hauwa Ibrahim',
            'deviceId' => 'collect:'.Str::lower(Str::random(16)),
            'gps' => ['lat' => (float) $facility->lat, 'lng' => (float) $facility->lng, 'accuracy' => 5.0],
            'items' => $this->items($slot === null ? [1, 2, 3] : [$slot]),
            'rawNumericScores' => null,
            'monthSlots' => $slot === null ? null : [$slot],
            'roundMonth' => $month,
            ...$this->overrides,
        ];

        return new ParsedSubmission(...$fields);
    }

    /**
     * @param  list<int>  $slots  the month slots the visit covers
     * @return list<ItemResponseData>
     */
    private function items(array $slots): array
    {
        $items = [];
        foreach (Dimension::cases() as $dimension) {
            foreach ($slots as $slot) {
                if (isset($this->missingSlots["{$dimension->value}:{$slot}"])) {
                    continue;
                }
                foreach (self::ITEM_CODES as $i => $code) {
                    $value = $this->itemValues["{$dimension->value}:{$slot}:{$code}"] ?? ($i === 3 ? 'fail' : 'pass');
                    $items[] = new ItemResponseData($dimension, $slot, $code, $value, in_array($value, ['pass', 'fail'], true));
                }
            }
        }
        foreach ($this->checks as [$dimension, $slot, $code, $values]) {
            foreach ($values as $value) {
                $items[] = new ItemResponseData($dimension, $slot, $code, $value, in_array($value, ['pass', 'fail'], true));
            }
        }

        return $items;
    }

    private function set(string $field, mixed $value): self
    {
        $this->overrides[$field] = $value;

        return $this;
    }

    /** @return array<string, mixed> */
    private static function knownVersions(): array
    {
        return array_fill_keys(FieldMap::known()['odk'] ?? [], true);
    }
}
