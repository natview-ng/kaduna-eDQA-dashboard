<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Support;

use App\Domain\Reporting\DTOs\ReportFilter;
use App\Domain\Reporting\RoundCache;
use App\Domain\Round\Models\Round;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which rounds a filter puts in view, in time order. Cached (rounds change rarely; saving one
 * flushes it). Every aggregator, the facility query and the round_aggregates reads take their
 * rounds from here, so this is where PublicScope holds the public to closed rounds (D-77), and
 * where the two cadences are kept apart (D-102): only rounds of the filter's cadence are ever in
 * view. The scope and the cadence are in every cache key.
 *
 * - current(): what the summaries cover. A year and quarter (or month): that round. A year only
 *   (exports): its rounds of the cadence. No year: the latest round of the cadence. (Q-28: across
 *   several rounds a facility's score is the mean of its assessments in them.)
 * - series(): what the trend covers. As current(), but with no year every round of the cadence;
 *   withoutQuarter: the year's rounds even when a period is chosen.
 */
final class RoundSelection
{
    public function __construct(
        private readonly RoundCache $cache,
    ) {}

    /** @return list<Round> */
    public function current(ReportFilter $filter): array
    {
        if ($filter->year === null) {
            $scope = PublicScope::key($filter->audience);
            $cadence = $filter->cadence->value;

            return $this->load($this->cache->rememberGlobal("rounds:{$scope}:{$cadence}:latest", fn (): array => self::rowsOf(
                self::ofCadence($filter)->orderByDesc('year')->orderByDesc('quarter')->orderByDesc('month')->limit(1),
            )));
        }

        return $this->series($filter);
    }

    /** @return list<Round> */
    public function series(ReportFilter $filter, bool $withoutQuarter = false): array
    {
        $quarter = $withoutQuarter || $filter->isMonthly() ? null : $filter->quarter;
        $month = $withoutQuarter ? null : $filter->month;
        $scope = PublicScope::key($filter->audience);
        $cadence = $filter->cadence->value;

        return $this->load($this->cache->rememberGlobal("rounds:{$scope}:{$cadence}:{$filter->year}:{$quarter}:{$month}", fn (): array => self::rowsOf(
            self::ofCadence($filter)
                ->when($filter->year !== null, fn ($q) => $q->where('year', $filter->year))
                ->when($quarter !== null, fn ($q) => $q->where('quarter', $quarter))
                ->when($month !== null, fn ($q) => $q->where('month', $month))
                ->orderBy('year')->orderBy('quarter')->orderBy('month'),
        )));
    }

    /** @return Builder<Round> */
    private static function ofCadence(ReportFilter $filter): Builder
    {
        return PublicScope::apply(Round::query(), $filter->audience)->where('cadence', $filter->cadence->value);
    }

    /**
     * Only each round's raw column values are cached, never the model: a model never goes through
     * unserialize (RoundCache::SERIALIZABLE), and hydrating needs no query.
     *
     * @param  Builder<Round>  $query
     * @return list<array<string, mixed>>
     */
    private static function rowsOf(Builder $query): array
    {
        return array_values($query->get()->map(fn (Round $round): array => $round->getAttributes())->all());
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<Round>
     */
    private function load(array $rows): array
    {
        return array_values(Round::hydrate($rows)->all());
    }

    /**
     * @param  list<Round>  $rounds
     * @return list<int>
     */
    public static function ids(array $rounds): array
    {
        return array_map(fn (Round $round): int => $round->id, $rounds);
    }
}
