<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Aggregators;

use App\Domain\Reporting\DTOs\ReportFilter;
use App\Domain\Reporting\DTOs\TrendPoint;
use App\Domain\Reporting\RoundCache;
use App\Domain\Reporting\Support\FacilityScoresSql;
use App\Domain\Reporting\Support\RoundAggregatesView;
use App\Domain\Reporting\Support\RoundSelection;
use App\Domain\Reporting\Support\Scores;
use App\Domain\Reporting\Support\Weighting;
use App\Domain\Round\Models\Round;
use App\Domain\Scoring\DTOs\ScoreValue;
use App\Domain\Scoring\Presentation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Quality score by quarter" (§9.2.1): overall, public and private per round, for the year in
 * view (every round with no year; the quarter filter is ignored, a trend needs more than one
 * point). Each round is read and banded under its own rule version (D-32). Each point is one
 * round_aggregates row per owner type, so the view answers whenever it is usable; SQL otherwise.
 */
final class QuarterTrendAggregator
{
    public function __construct(
        private readonly RoundSelection $rounds,
        private readonly FacilityScoresSql $sql,
        private readonly RoundAggregatesView $view,
        private readonly RoundCache $cache,
    ) {}

    /** @return list<TrendPoint> */
    public function trend(ReportFilter $filter): array
    {
        Weighting::assertSupported();
        $rounds = $this->rounds->series($filter, withoutQuarter: true);

        return $this->cache->remember(RoundSelection::ids($rounds), self::class.':'.$filter->cacheKey(), function () use ($rounds, $filter): array {
            $byRound = $rounds === [] ? collect() : ($this->view->usable() ? $this->fromView($rounds, $filter) : $this->fromSql($rounds, $filter));

            $points = [];
            foreach ($rounds as $round) {
                $rules = $this->sql->configFor($round);
                $row = $byRound->get($round->id);
                $points[] = new TrendPoint(
                    roundId: $round->id,
                    year: $round->year,
                    quarter: $round->quarter,
                    label: $round->label(),
                    overall: Scores::of($row?->overall, $rules),
                    public: Scores::of($row?->public, $rules),
                    private: Scores::of($row?->private, $rules),
                    availability: Scores::of($row?->availability, $rules),
                    consistency: Scores::of($row?->consistency, $rules),
                    validity: Scores::of($row?->validity, $rules),
                );
            }

            return $points;
        });
    }

    /**
     * The chart's takeaway in words (ACCESSIBILITY: every figure states its point): the latest
     * round with data, and how far it moved from the round before it with data. The change is
     * worked out at full precision and shown as rounded for display; null when no round has data.
     *
     * @param  list<TrendPoint>  $points
     */
    public function takeaway(array $points): ?string
    {
        $scored = array_values(array_filter($points, fn (TrendPoint $p): bool => $p->overall->value !== null));
        $latest = end($scored);
        if ($latest === false) {
            return null;
        }
        $previous = $scored[count($scored) - 2] ?? null;
        if ($previous === null || $previous->overall->value === null || $latest->overall->value === null) {
            return (string) __('reporting.trend.takeaway_single', ['round' => $latest->label, 'score' => $latest->overall->display]);
        }

        $change = Presentation::round(abs($latest->overall->value - $previous->overall->value), 1);
        $key = $change === 0.0 ? 'unchanged' : ($latest->overall->value > $previous->overall->value ? 'up' : 'down');

        return (string) __("reporting.trend.takeaway_{$key}", [
            'round' => $latest->label,
            'score' => $latest->overall->display,
            'change' => ScoreValue::format($change, 1),
            'previous' => $previous->label,
        ]);
    }

    /**
     * @param  non-empty-list<Round>  $rounds
     * @return Collection<array-key, object>
     */
    private function fromView(array $rounds, ReportFilter $filter): Collection
    {
        [$scope, $scopeId, $scopeBindings] = RoundAggregatesView::scope($filter);
        $owner = RoundAggregatesView::ownerType($filter);

        return collect(DB::select(<<<SQL
            SELECT round_id,
                max(overall) FILTER (WHERE owner_type = ?) AS overall,
                max(availability) FILTER (WHERE owner_type = ?) AS availability,
                max(consistency) FILTER (WHERE owner_type = ?) AS consistency,
                max(validity) FILTER (WHERE owner_type = ?) AS validity,
                max(overall) FILTER (WHERE owner_type = 'public' AND ? IN ('all', 'public')) AS public,
                max(overall) FILTER (WHERE owner_type = 'private' AND ? IN ('all', 'private')) AS private
            FROM round_aggregates
            WHERE round_id = ANY(?::bigint[]) AND scope_type = ? AND scope_id = {$scopeId} AND level = ?
            GROUP BY round_id
            SQL, [$owner, $owner, $owner, $owner, $owner, $owner, '{'.implode(',', RoundSelection::ids($rounds)).'}', $scope, ...$scopeBindings, RoundAggregatesView::level($filter)]))->keyBy('round_id');
    }

    /**
     * @param  non-empty-list<Round>  $rounds
     * @return Collection<array-key, object>
     */
    private function fromSql(array $rounds, ReportFilter $filter): Collection
    {
        [$cte, $bindings] = $this->sql->cte($rounds, $filter, perRound: true);

        return collect(DB::select(<<<SQL
            {$cte}
            SELECT round_id, avg(overall) AS overall,
                avg(availability) AS availability, avg(consistency) AS consistency, avg(validity) AS validity,
                avg(overall) FILTER (WHERE ownership = 'public') AS public,
                avg(overall) FILTER (WHERE ownership = 'private') AS private
            FROM facility_scores
            GROUP BY round_id
            SQL, $bindings))->keyBy('round_id');
    }
}
