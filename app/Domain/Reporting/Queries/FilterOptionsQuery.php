<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Queries;

use App\Domain\Facility\Enums\FacilityLevel;
use App\Domain\Facility\Enums\Ownership;
use App\Domain\Reporting\Enums\ReportAudience;
use App\Domain\Reporting\RoundCache;
use App\Domain\Reporting\Support\PublicScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the filter bar offers (ARCHITECTURE.md §9.1): the year and quarter of every round the
 * audience can see that has submissions, with its month for a monthly round (null for a quarterly
 * one, D-102), newest first (the public: closed rounds only when so configured, D-77); the 23
 * LGAs by name; the levels and owner types with their labels. Lists, no aggregates; the LGAs are
 * cached until an LGA changes.
 */
final class FilterOptionsQuery
{
    public function __construct(
        private readonly RoundCache $cache,
    ) {}

    /**
     * @return array{
     *     rounds: list<array{year: int, quarter: int, month: ?int}>,
     *     lgas: list<array{code: string, name: string}>,
     *     levels: list<array{value: string, label: string}>,
     *     owners: list<array{value: string, label: string}>,
     * }
     */
    public function get(ReportAudience $audience = ReportAudience::Public): array
    {
        /** @var list<array{code: string, name: string}> $lgas */
        $lgas = $this->cache->rememberGlobal('filter-options:lgas', fn (): array => array_values(DB::table('lgas')->orderBy('name')->get(['code', 'name'])
            ->map(fn (object $l): array => ['code' => (string) $l->code, 'name' => (string) $l->name])->all()));

        return [
            'rounds' => $this->rounds($audience),
            'lgas' => $lgas,
            'levels' => array_map(fn (FacilityLevel $l): array => ['value' => $l->value, 'label' => $l->label()], FacilityLevel::cases()),
            'owners' => array_map(fn (Ownership $o): array => ['value' => $o->value, 'label' => $o->label()], Ownership::cases()),
        ];
    }

    /**
     * The rounds with at least one counted (accepted or flagged) assessment, newest first. A round
     * with no submissions is never offered, so the dashboard opens on the latest round that has
     * figures (ReportFilter::resolve). Not cached: a round's first assessment must show at once,
     * and only that round's cache is flushed then. One small query, an index probe per round.
     *
     * @return list<array{year: int, quarter: int, month: ?int}>
     */
    private function rounds(ReportAudience $audience): array
    {
        return array_values(PublicScope::apply(DB::table('rounds'), $audience)
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('assessments')
                ->whereColumn('assessments.round_id', 'rounds.id')
                ->whereIn('assessments.status', ['accepted', 'flagged']))
            ->orderByDesc('year')->orderByDesc('quarter')->orderByDesc('month')->get(['year', 'quarter', 'month'])
            ->map(fn (object $r): array => ['year' => (int) $r->year, 'quarter' => (int) $r->quarter, 'month' => $r->month === null ? null : (int) $r->month])->all());
    }
}
