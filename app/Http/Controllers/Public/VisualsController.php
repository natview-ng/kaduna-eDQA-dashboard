<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Domain\Facility\Enums\Ownership;
use App\Domain\Reporting\Aggregators\LgaTableAggregator;
use App\Domain\Reporting\Aggregators\QuarterTrendAggregator;
use App\Domain\Reporting\DTOs\ReportFilter;
use App\Http\Controllers\Controller;
use App\Http\Resources\Public\LgaRowResource;
use App\Http\Resources\Public\TrendPointResource;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Visuals (ARCHITECTURE.md §9.2.5): every round of the Duration's cadence with its three
 * dimensions and overall (every quarter, or every month: D-102), and the LGA rankings for the
 * period in view, deferred. ?owner_view=public|private narrows both to one owner type without
 * touching the global owner filter; when that filter is set, the view is locked to it (`locked`).
 */
final class VisualsController extends Controller
{
    public function __invoke(Request $request, ReportFilter $filter, LgaTableAggregator $lgas, QuarterTrendAggregator $rounds): Response
    {
        $asked = $request->query('owner_view');
        $view = $filter->owner ?? Ownership::tryFrom(is_string($asked) ? $asked : '');
        $viewFilter = $filter->withOwner($view);

        return Inertia::render('dashboard/visuals', [
            'ownerView' => ['value' => $view->value ?? 'all', 'locked' => $filter->owner?->value],
            'series' => Inertia::defer(fn () => TrendPointResource::many($rounds->trend($viewFilter->withoutRound()))),
            'lgas' => Inertia::defer(fn () => LgaRowResource::many($lgas->rows($viewFilter))),
        ]);
    }
}
