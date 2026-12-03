<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Reporting\Aggregators\StateSummaryAggregator;
use App\Domain\Reporting\DTOs\ReportFilter;
use App\Domain\Reporting\Enums\ReportAudience;
use App\Domain\Reporting\Queries\FiguresUpdatedQuery;
use App\Domain\Reporting\Queries\FilterOptionsQuery;
use App\Domain\Reporting\Support\RoundSelection;
use App\Domain\Round\Enums\RoundStatus;
use App\Domain\Round\Models\Round;
use App\Http\Resources\Public\ScoreValueResource;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dashboard pages' shared context (ARCHITECTURE.md §9.1): resolves the ReportFilter once per
 * request and binds it for the controllers; invalid filters fall back to "all" and the browser is
 * sent to the cleaned URL (other parameters, such as page, kept); shares the filters, the filter
 * bar's options, and the summary the shell shows (facilities in view, LGA count, average).
 *
 * Who the page is for (ReportAudience, D-77) is decided here, once per request, and carried by the
 * filter into every aggregator. D-107: a visitor sees every round, open ones too, unless
 * edqa.public.show_open_round is off (closed rounds only, D-77). `unpublished` tells a visitor's page
 * that no round is in view yet; `provisional` that a round in view is still open, so its figures move
 * as submissions arrive.
 */
final class ShareDashboardContext
{
    public function __construct(
        private readonly FilterOptionsQuery $options,
        private readonly StateSummaryAggregator $summary,
        private readonly FiguresUpdatedQuery $figures,
        private readonly RoundSelection $rounds,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $audience = ReportAudience::of($request->user());
        $options = $this->options->get($audience);
        /** @var array<string, mixed> $query */
        $query = $request->query();
        $filter = ReportFilter::resolve($query, $options['rounds'], array_column($options['lgas'], 'code'), $audience);

        // Redirect only when a value changes, never for key order: Inertia reports page URLs with
        // the keys sorted, and its deferred-prop reloads use that URL.
        $clean = [...$filter->toQuery(), ...array_diff_key($query, array_flip(ReportFilter::KEYS))];
        $sorted = function (array $values): string {
            ksort($values);

            return http_build_query($values);
        };
        if ($request->isMethod('GET') && $sorted($query) !== $sorted($clean)) {
            return redirect()->to($request->url().($clean === [] ? '' : '?'.http_build_query($clean)));
        }

        app()->instance(ReportFilter::class, $filter);

        Inertia::share([
            'filters' => $filter->toProps(),
            'filterOptions' => $options,
            'unpublished' => $audience === ReportAudience::Public && $options['rounds'] === [],
            'provisional' => fn (): bool => collect($this->rounds->current($filter))->contains(fn (Round $round): bool => $round->status === RoundStatus::Open),
            // The public footer's "Figures last updated" (D-81).
            'figuresUpdatedAt' => fn (): ?string => $this->figures->at($audience)?->toIso8601String(),
            'summary' => function () use ($filter): array {
                $summary = $this->summary->summary($filter);

                return ['facilities' => $summary->facilitiesVisited, 'lgas' => $summary->lgasCovered, 'overall' => ScoreValueResource::one($summary->overall)];
            },
        ]);

        return $next($request);
    }
}
