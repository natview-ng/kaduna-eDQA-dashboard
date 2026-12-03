<?php

declare(strict_types=1);

namespace App\Http\Controllers\Facilities;

use App\Domain\Facility\Models\Facility;
use App\Domain\Facility\Models\Ward;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/facility-options?lga=CODE&q=text (D-57): active facilities for the Data issues correct
 * forms, matching the code or the name. With an LGA, every one of its active facilities (the list
 * to pick from; the largest LGA has about 80), ward by ward; without one, a search across the
 * state, at most LIMIT.
 */
final class FacilityOptionsController extends Controller
{
    public const LIMIT = 50;

    /** A ceiling no real LGA reaches: the list stays a list, not a dump. */
    public const LGA_LIMIT = 500;

    public function __invoke(Request $request): JsonResponse
    {
        $request->validate([
            'lga' => ['nullable', 'string', 'exists:lgas,code'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim((string) $request->query('q', ''));
        $like = '%'.addcslashes($search, '%_\\').'%'; // the search is text, never a pattern
        $lga = $request->query('lga');
        $inLga = is_string($lga) && $lga !== '';

        $facilities = Facility::query()
            ->where('is_active', true)
            ->when($inLga, fn ($q) => $q->whereHas('lga', fn ($l) => $l->where('code', $lga)))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->whereRaw('code ILIKE ?', [$like])->orWhereRaw('name ILIKE ?', [$like])))
            ->with(['ward:id,name'])
            ->orderBy(Ward::query()->select('name')->whereColumn('wards.id', 'facilities.ward_id'))
            ->orderBy('name')
            ->limit($inLga ? self::LGA_LIMIT : self::LIMIT)
            ->get(['id', 'code', 'name', 'ward_id']);

        return response()->json(['data' => $facilities->map(fn (Facility $f): array => [
            'code' => $f->code, 'name' => $f->name, 'ward' => $f->ward?->name,
        ])->values()->all()]);
    }
}
