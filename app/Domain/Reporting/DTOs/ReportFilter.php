<?php

declare(strict_types=1);

namespace App\Domain\Reporting\DTOs;

use App\Domain\Facility\Enums\FacilityLevel;
use App\Domain\Facility\Enums\Ownership;
use App\Domain\Reporting\Enums\ReportAudience;
use App\Domain\Reporting\Support\PublicScope;
use App\Domain\Round\Enums\RoundCadence;
use App\Domain\Round\Models\Round;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The dashboard filters (ARCHITECTURE.md §8, §9.1): the Duration, lga (code), level, owner.
 *
 * The Duration (D-102) is a cadence, Quarterly or Monthly, and one period of it: a year and
 * quarter, or a year and month. Monthly and quarterly eDQA are independent exercises with their
 * own rounds, so a period names exactly one round and the two cadences are never combined. A
 * monthly filter also carries its month's quarter, for ordering only.
 *
 * Built from the query string, so any view is a link; toQuery() turns it back into one. The
 * dashboard always shows one period: with none chosen (or one with no round) it opens on the
 * latest round of the cadence, and that default stays out of the link ($defaulted).
 *
 * It also says who the figures are for (ReportAudience, D-77): Public unless stated, so a filter
 * built anywhere without thought shows closed rounds only (PublicScope). The audience is never in
 * the URL, but it is in the cache key.
 */
final readonly class ReportFilter
{
    public const KEYS = ['cadence', 'year', 'quarter', 'month', 'lga', 'level', 'owner'];

    private const LGA_CODES_CACHE = 'edqa:reporting:lga_codes';

    public function __construct(
        public ?int $year = null,
        public ?int $quarter = null,
        public ?string $lga = null,
        public ?FacilityLevel $level = null,
        public ?Ownership $owner = null,
        public ?int $month = null,
        public ReportAudience $audience = ReportAudience::Public,
        public RoundCadence $cadence = RoundCadence::Quarterly,
        public bool $defaulted = false,
    ) {}

    /** The filter for one round's figures: its own period and cadence. */
    public static function forRound(Round $round, ReportAudience $audience = ReportAudience::Admin, ?string $lga = null): self
    {
        return new self(year: $round->year, quarter: $round->quarter, lga: $lga, month: $round->month, audience: $audience, cadence: $round->cadence);
    }

    public function isMonthly(): bool
    {
        return $this->cadence === RoundCadence::Monthly;
    }

    /** The quarter a month falls in. */
    public static function quarterOf(int $month): int
    {
        return intdiv($month - 1, 3) + 1;
    }

    /**
     * The dashboard's reading of a URL. The cadence is Monthly when the link says so or names a
     * month, else Quarterly. The period must be a round the audience can see (for the public a
     * closed one, D-77); otherwise, or when none is given, the view opens on the latest round of
     * the cadence, marked $defaulted so the link stays clean. With no round of the cadence at
     * all, the period stays empty and the pages show nothing. Other filters are kept only if
     * they can be chosen in the filter bar; anything else falls back to "all" rather than
     * erroring (a stale bookmark still opens).
     *
     * @param  array<string, mixed>  $query
     * @param  list<array{year: int, quarter: int, month: ?int}>  $rounds  every round the audience can see, newest first (FilterOptionsQuery)
     * @param  list<string>  $lgaCodes
     */
    public static function resolve(array $query, array $rounds, array $lgaCodes, ReportAudience $audience = ReportAudience::Public): self
    {
        $int = fn (string $key): ?int => is_string($query[$key] ?? null) && ctype_digit($query[$key]) ? (int) $query[$key] : null;
        $string = fn (string $key): ?string => is_string($query[$key] ?? null) ? $query[$key] : null;

        $askedMonth = $int('month');
        $cadence = $string('cadence') === RoundCadence::Monthly->value || $askedMonth !== null ? RoundCadence::Monthly : RoundCadence::Quarterly;
        $monthly = $cadence === RoundCadence::Monthly;
        $ofCadence = array_values(array_filter($rounds, fn (array $r): bool => (($r['month'] ?? null) !== null) === $monthly));

        $year = $int('year');
        $chosen = null;
        foreach ($ofCadence as $round) {
            if ($round['year'] === $year && ($monthly ? $round['month'] === $askedMonth : $round['quarter'] === $int('quarter'))) {
                $chosen = $round;
                break;
            }
        }
        $defaulted = $chosen === null;
        $chosen ??= $ofCadence[0] ?? null;
        $lga = $string('lga');

        return new self(
            year: $chosen['year'] ?? null,
            quarter: $chosen['quarter'] ?? null,
            lga: $lga !== null && in_array($lga, $lgaCodes, true) ? $lga : null,
            level: FacilityLevel::tryFrom((string) $string('level')),
            owner: Ownership::tryFrom((string) $string('owner')),
            month: $chosen['month'] ?? null,
            audience: $audience,
            cadence: $cadence,
            defaulted: $defaulted,
        );
    }

    /** The same filter across every round of its cadence: for trends, which show every round. */
    public function withoutRound(): self
    {
        return new self(lga: $this->lga, level: $this->level, owner: $this->owner, audience: $this->audience, cadence: $this->cadence);
    }

    /** The same filter for every LGA: the LGA view's tiles, so another LGA can always be chosen. */
    public function withoutLga(): self
    {
        return new self($this->year, $this->quarter, null, $this->level, $this->owner, $this->month, $this->audience, $this->cadence, $this->defaulted);
    }

    /** The same filter for one owner type: the Visuals Overall / Public / Private view. */
    public function withOwner(?Ownership $owner): self
    {
        return new self($this->year, $this->quarter, $this->lga, $this->level, $owner, $this->month, $this->audience, $this->cadence, $this->defaulted);
    }

    /**
     * Every filter key, null when not set: the shape the filter bar reads. The period in view is
     * always given, chosen or defaulted, so the bar shows what the page covers.
     *
     * @return array{cadence: string, year: ?int, quarter: ?int, month: ?int, lga: ?string, level: ?string, owner: ?string}
     */
    public function toProps(): array
    {
        return [
            'cadence' => $this->cadence->value,
            'year' => $this->year,
            'quarter' => $this->isMonthly() ? null : $this->quarter,
            'month' => $this->month,
            'lga' => $this->lga,
            'level' => $this->level?->value,
            'owner' => $this->owner?->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $query  request query parameters; unknown keys are ignored
     *
     * @throws ValidationException
     */
    public static function fromArray(array $query, ReportAudience $audience = ReportAudience::Public): self
    {
        $data = Validator::make(array_intersect_key($query, array_flip(self::KEYS)), [
            'cadence' => ['nullable', Rule::enum(RoundCadence::class)],
            'year' => ['nullable', 'integer', 'between:2000,2100', 'required_with:quarter,month'],
            'quarter' => ['nullable', 'integer', 'between:1,4'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'lga' => ['nullable', 'string', Rule::in(self::lgaCodes())],
            'level' => ['nullable', Rule::enum(FacilityLevel::class)],
            'owner' => ['nullable', Rule::enum(Ownership::class)],
        ])->validate();

        $month = isset($data['month']) ? (int) $data['month'] : null;
        $cadence = $month !== null ? RoundCadence::Monthly : RoundCadence::tryFrom((string) ($data['cadence'] ?? '')) ?? RoundCadence::Quarterly;

        return new self(
            year: isset($data['year']) ? (int) $data['year'] : null,
            quarter: $month !== null ? self::quarterOf($month) : ($cadence === RoundCadence::Quarterly && isset($data['quarter']) ? (int) $data['quarter'] : null),
            month: $month,
            lga: isset($data['lga']) ? (string) $data['lga'] : null,
            level: isset($data['level']) ? FacilityLevel::from((string) $data['level']) : null,
            owner: isset($data['owner']) ? Ownership::from((string) $data['owner']) : null,
            audience: $audience,
            cadence: $cadence,
        );
    }

    /**
     * The same filters in any order give the same key. The audience's scope is part of it, so an
     * administrator's preview (open rounds included) is never served to the public (D-77). The
     * period in view is part of it even when defaulted.
     */
    public function cacheKey(): string
    {
        return md5((string) json_encode([...$this->toProps(), 'audience' => $this->audience->value, 'scope' => PublicScope::key($this->audience)], JSON_THROW_ON_ERROR));
    }

    /** @return array{cadence?: string, year?: int, quarter?: int, month?: int, lga?: string, level?: string, owner?: string} */
    public function toQuery(): array
    {
        $period = $this->defaulted ? [] : [
            'year' => $this->year,
            'quarter' => $this->isMonthly() ? null : $this->quarter,
            'month' => $this->month,
        ];

        return array_filter([
            'cadence' => $this->isMonthly() ? $this->cadence->value : null,
            ...$period,
            'lga' => $this->lga,
            'level' => $this->level?->value,
            'owner' => $this->owner?->value,
        ], fn (mixed $value): bool => $value !== null);
    }

    /** The LGA list is fixed at 23 (hard rule 9), so it is read once and cached. */
    public static function forgetLgaCodes(): void
    {
        Cache::forget(self::LGA_CODES_CACHE);
    }

    /** @return list<string> */
    private static function lgaCodes(): array
    {
        /** @var list<string> */
        return Cache::rememberForever(self::LGA_CODES_CACHE, fn (): array => array_values(
            DB::table('lgas')->orderBy('code')->pluck('code')->map(fn (mixed $code): string => (string) $code)->all(),
        ));
    }
}
