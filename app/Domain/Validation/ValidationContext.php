<?php

declare(strict_types=1);

namespace App\Domain\Validation;

use App\Domain\Ingestion\DTOs\ParsedSubmission;
use App\Domain\Round\Enums\RoundCadence;
use App\Domain\Scoring\DTOs\RuleConfig;
use App\Domain\Validation\DTOs\FacilitySnapshot;
use App\Domain\Validation\DTOs\LgaSnapshot;
use App\Domain\Validation\DTOs\RoundSnapshot;
use App\Domain\Validation\Exceptions\SubmissionNotResolvable;
use App\Support\Text\Normalise;
use Carbon\CarbonImmutable;

/**
 * Everything the rules need about the world, loaded once per batch by ValidationContextFactory
 * and answered from memory (no queries per rule or per submission).
 *
 * It also tracks the batch itself: registerAccepted() records each submission the pipeline
 * accepts, so a second visit to the same facility in the same round, or an assessor's seventh
 * facility of the day, is caught even when both arrive in one batch.
 */
final class ValidationContext
{
    /**
     * @param  array<string, LgaSnapshot>  $lgas  keyed by normalised code and normalised name
     * @param  array<string, FacilitySnapshot>  $facilities  keyed by exact code
     * @param  list<RoundSnapshot>  $rounds
     * @param  array<string, list<string>>  $acceptedInstances  "round:facility" => instance IDs
     * @param  array<string, string>  $acceptedSources  instance ID => the key of its source
     * @param  array<int, list<array{sequence: int, cadence: RoundCadence, overall: float}>>  $priorScores  per facility, latest first
     * @param  array<string, array<int, true>>  $assessorDays  "assessor|Y-m-d" => facility IDs
     * @param  array<string, true>  $knownFormVersions  "source|version" => true
     */
    public function __construct(
        private readonly array $lgas,
        private readonly array $facilities,
        private readonly array $rounds,
        private array $acceptedInstances,
        private readonly array $priorScores,
        private array $assessorDays,
        private readonly array $knownFormVersions,
        private readonly ?RuleConfig $ruleConfig,
        private readonly ?int $ruleVersionId,
        private array $acceptedSources = [],
    ) {}

    /** By code first, then by name, ignoring case, spacing and punctuation. */
    public function lga(?string $ref): ?LgaSnapshot
    {
        $key = Normalise::matchKey($ref);

        return $key === null ? null : ($this->lgas["code:{$key}"] ?? $this->lgas["name:{$key}"] ?? null);
    }

    public function lgaById(int $id): ?LgaSnapshot
    {
        foreach ($this->lgas as $lga) {
            if ($lga->id === $id) {
                return $lga;
            }
        }

        return null;
    }

    /** By exact code (surrounding spaces ignored), active or not. */
    public function facility(?string $ref): ?FacilitySnapshot
    {
        $code = Normalise::nullIfBlank($ref);

        return $code === null ? null : ($this->facilities[$code] ?? null);
    }

    public function activeFacility(?string $ref): ?FacilitySnapshot
    {
        $facility = $this->facility($ref);

        return $facility?->isActive === true ? $facility : null;
    }

    /** The quarterly round for a year and quarter. */
    public function round(int $year, int $quarter): ?RoundSnapshot
    {
        foreach ($this->rounds as $round) {
            if ($round->cadence === RoundCadence::Quarterly && $round->year === $year && $round->quarter === $quarter) {
                return $round;
            }
        }

        return null;
    }

    /**
     * Every round, open or closed, whose window holds the local day, in time order; only rounds
     * of one cadence when given (D-102). Windows of one cadence should never overlap (§3), so
     * more than one of a cadence means bad round setup.
     *
     * @return list<RoundSnapshot>
     */
    public function roundsContaining(CarbonImmutable $day, ?RoundCadence $cadence = null): array
    {
        return array_values(array_filter(
            $this->rounds,
            fn (RoundSnapshot $r): bool => ($cadence === null || $r->cadence === $cadence) && $r->contains($day),
        ));
    }

    /**
     * The round a visit counts in, open or closed, of its own cadence (D-102: a monthly visit only
     * ever binds to a monthly round, a quarterly visit to a quarterly one):
     *
     * - the round of the period its form names (D-105), whatever the visit date; null when that
     *   period has no round;
     * - for a form that does not name its period, the one round whose window holds the visit date
     *   (D-28); null when none does or more than one does: never guessed (hard rule 12).
     */
    public function roundFor(ParsedSubmission $submission): ?RoundSnapshot
    {
        if ($submission->namesPeriod()) {
            return $this->roundNamed($submission);
        }
        $matches = $this->roundsContaining($submission->visitDate(), $submission->cadence());

        return count($matches) === 1 ? $matches[0] : null;
    }

    /** The round of the period the form names, of the visit's cadence (D-105); null when none. */
    public function roundNamed(ParsedSubmission $submission): ?RoundSnapshot
    {
        $monthly = $submission->cadence() === RoundCadence::Monthly;
        foreach ($this->rounds as $round) {
            if ($round->cadence !== $submission->cadence() || $round->year !== $submission->roundYear) {
                continue;
            }
            if ($monthly ? $round->month === $submission->roundMonth : $round->quarter === $submission->roundQuarter) {
                return $round;
            }
        }

        return null;
    }

    /** The highest published scoring rule version's config; null when none is published. */
    public function ruleConfig(): ?RuleConfig
    {
        return $this->ruleConfig;
    }

    /** That version's ID, recorded on every score it produces; null when none is published. */
    public function ruleVersionId(): ?int
    {
        return $this->ruleVersionId;
    }

    /**
     * The instance ID of an accepted assessment (in the database or earlier in this batch) for
     * the same round and facility, or null. The submission's own instance and the one it
     * supersedes (ODK deprecatedID) are not duplicates.
     */
    public function duplicateOf(ParsedSubmission $submission, int $roundId, int $facilityId): ?string
    {
        $own = array_filter([$submission->instanceId, $submission->deprecatedId]);

        foreach ($this->acceptedInstances["{$roundId}:{$facilityId}"] ?? [] as $instanceId) {
            if (! in_array($instanceId, $own, true)) {
                return $instanceId;
            }
        }

        return null;
    }

    /**
     * The facility's overall score in its latest earlier round of the same cadence (D-102), under
     * the current published rule version; null if it has none.
     */
    public function priorOverallScore(int $facilityId, RoundSnapshot $round): ?float
    {
        foreach ($this->priorScores[$facilityId] ?? [] as $score) {
            if ($score['cadence'] === $round->cadence && $score['sequence'] < $round->sequence()) {
                return $score['overall'];
            }
        }

        return null;
    }

    /**
     * Distinct facilities the assessor visited that local day: accepted assessments plus this
     * batch's accepted submissions. Only the batch's visit dates are loaded.
     *
     * An assessor is a name plus, when present, a device ID: two people with the same name on
     * different phones are counted apart (D-29). Pass $includingFacilityId to count the visit
     * being checked as well; a facility already counted is not counted twice.
     */
    public function assessorVisitCount(string $assessorName, ?string $deviceId, CarbonImmutable $day, ?int $includingFacilityId = null): int
    {
        $facilities = $this->assessorDays[self::assessorDayKey($assessorName, $deviceId, $day)] ?? [];
        if ($includingFacilityId !== null) {
            $facilities[$includingFacilityId] = true;
        }

        return count($facilities);
    }

    /** The key of the source an accepted instance (in the database or this batch) came from. */
    public function acceptedSource(string $instanceId): ?string
    {
        return $this->acceptedSources[$instanceId] ?? null;
    }

    public function isKnownFormVersion(string $source, string $version): bool
    {
        return isset($this->knownFormVersions["{$source}|{$version}"]);
    }

    /** Records a submission the pipeline accepted, for the in-batch checks above. */
    public function registerAccepted(ParsedSubmission $submission): void
    {
        $facility = $this->facility($submission->facilityRef);
        $round = $this->roundFor($submission);

        if ($facility === null || $round === null) {
            throw SubmissionNotResolvable::forAcceptance($submission->instanceId);
        }

        $this->acceptedInstances["{$round->id}:{$facility->id}"][] = $submission->instanceId;
        $this->acceptedSources[$submission->instanceId] = $submission->source;
        $this->assessorDays[self::assessorDayKey($submission->assessorName, $submission->deviceId, $submission->visitDate())][$facility->id] = true;
    }

    /**
     * "name|device|Y-m-d": the name ignoring case and spacing, the device ID trimmed (empty when
     * absent), the local calendar day.
     */
    public static function assessorDayKey(string $assessorName, ?string $deviceId, CarbonImmutable|string $day): string
    {
        $date = is_string($day) ? $day : $day->setTimezone((string) config('app.timezone'))->toDateString();
        $device = Normalise::nullIfBlank($deviceId) ?? '';

        return Normalise::name($assessorName)."|{$device}|{$date}";
    }
}
