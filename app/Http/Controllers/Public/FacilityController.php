<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Domain\Reporting\Aggregators\FacilityScoresQuery;
use App\Domain\Reporting\DTOs\FacilitySort;
use App\Domain\Reporting\DTOs\ReportFilter;
use App\Domain\Reporting\Enums\Metric;
use App\Http\Controllers\Controller;
use App\Http\Resources\Public\FacilityPageResource;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Facility view (ARCHITECTURE.md §9.2.2): the facilities in view, 50 a page, sorted on the server.
 * ?metric= picks the measure (default overall), ?sort= one of FacilitySort::COLUMNS and ?dir=
 * asc|desc (default: weakest first by the metric). Anything else falls back to that default:
 * request text never reaches SQL, and the page size is not the caller's to choose.
 *
 * One deferred prop, so a partial reload (only: ['facilities']) brings everything the table
 * needs: the page, and the sort and metric actually applied. Public output
 * (D-83): the page goes through FacilityPageResource.
 */
final class FacilityController extends Controller
{
    public function __invoke(Request $request, ReportFilter $filter, FacilityScoresQuery $facilities): Response
    {
        [$sort, $page] = self::sortAndPage($request);

        return Inertia::render('dashboard/facility', [
            'facilities' => Inertia::defer(fn (): array => [
                'page' => FacilityPageResource::one($facilities->paginate($filter, $sort, $page)),
                'metric' => $sort->metric->value,
                'sort' => ['column' => $sort->column, 'direction' => $sort->direction],
            ]),
        ]);
    }

    /**
     * The sort and page a request asks for, the defaults where it asks for nothing valid. Shared
     * with GET /api/public/facilities.
     *
     * @return array{0: FacilitySort, 1: int}
     */
    public static function sortAndPage(Request $request): array
    {
        $metric = Metric::tryFrom(self::param($request, 'metric')) ?? Metric::Overall;
        $column = self::param($request, 'sort');
        $direction = self::param($request, 'dir');
        $sort = in_array($column, FacilitySort::COLUMNS, true)
            ? new FacilitySort($metric, $column, in_array($direction, ['asc', 'desc'], true) ? $direction : 'asc')
            : FacilitySort::default($metric);

        return [$sort, max(1, (int) self::param($request, 'page'))];
    }

    private static function param(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : '';
    }
}
