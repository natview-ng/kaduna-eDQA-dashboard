<?php

declare(strict_types=1);

namespace App\Domain\Validation\Queries;

use App\Domain\Facility\Models\Lga;
use App\Domain\Validation\Models\QuarantinedRecord;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The Data issues listing (ARCHITECTURE.md §6): quarantined records, flat or grouped by rule,
 * filtered by status, rule, round, LGA and source (its row id). Admin-only; Reporting never reads
 * quarantine.
 *
 * The LGA filter takes an LGA code and matches the submitted lga_ref by that code or the LGA's
 * name, ignoring case and surrounding spaces (the ref is raw, so it may be either).
 */
final class QuarantineQuery
{
    public const PER_PAGE = 50;

    /**
     * @param  array{status?: ?string, rule?: ?string, round?: int|string|null, lga?: ?string}  $filters
     * @return LengthAwarePaginator<int, QuarantinedRecord>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        return $this->filtered($filters)->orderByDesc('id')->paginate(self::PER_PAGE);
    }

    /** Records still waiting for an administrator, counted now. */
    public function openCount(): int
    {
        return QuarantinedRecord::query()->where('status', 'open')->count();
    }

    /** The cache key of openCountCached(). */
    public const OPEN_COUNT_KEY = 'edqa:quarantine:open-count';

    /**
     * The open count for every page (the shell's "N in quarantine", the Data issues badge), cached:
     * FlushOpenQuarantineCount forgets it when a record is quarantined or resolved, and it lapses
     * after 60 s in any case, so a change made another way shows within a minute.
     */
    public function openCountCached(): int
    {
        return (int) Cache::remember(self::OPEN_COUNT_KEY, 60, fn (): int => $this->openCount());
    }

    /** The Deleted at source tab's count (D-62): assessments whose deletion at source is not reviewed yet. */
    public function unreviewedDeletedAssessments(): int
    {
        return DB::table('submissions')->join('assessments', 'assessments.submission_id', '=', 'submissions.id')
            ->whereNotNull('submissions.deleted_at_source')->whereNull('submissions.deletion_reviewed_at')->count();
    }

    /** The cache key of openIssueCountCached(). */
    public const OPEN_ISSUES_KEY = 'edqa:admin:open-issues';

    /**
     * What waits for an administrator (the Data issues badge): open quarantine records
     * plus deletions at source not yet reviewed (D-62). An operational count, never a score.
     */
    public function openIssueCount(): int
    {
        return $this->openCount() + DB::table('submissions')->whereNotNull('deleted_at_source')->whereNull('deletion_reviewed_at')->count();
    }

    /**
     * Cached like openCountCached(): forgotten on SubmissionQuarantined, QuarantineResolved,
     * SourceDeletionDetected and DeletionReviewed, and lapsing after 60 s in any case.
     */
    public function openIssueCountCached(): int
    {
        return (int) Cache::remember(self::OPEN_ISSUES_KEY, 60, fn (): int => $this->openIssueCount());
    }

    public static function forgetOpenCount(): void
    {
        Cache::forget(self::OPEN_COUNT_KEY);
        Cache::forget(self::OPEN_ISSUES_KEY);
    }

    /**
     * Open records per round, for the given rounds (GET /api/odk/status); a round with none is 0.
     *
     * @param  list<int>  $roundIds
     * @return array<int, int> round ID => open records
     */
    public function openCountsByRound(array $roundIds): array
    {
        $counts = array_fill_keys($roundIds, 0);
        if ($roundIds === []) {
            return $counts;
        }
        $rows = QuarantinedRecord::query()->where('status', 'open')->whereIn('round_id', $roundIds)
            ->groupBy('round_id')->selectRaw('round_id, COUNT(*) AS open')->get();
        foreach ($rows as $row) {
            $counts[(int) $row->getAttribute('round_id')] = (int) $row->getAttribute('open');
        }

        return $counts;
    }

    /**
     * What is still open in each round, for the Rounds page and its close check (step 4): open
     * quarantine records, assessments deleted at source and not yet reviewed (D-62), and open
     * DUPLICATE_ASSESSMENT records that clash with an accepted visit from the other source (§5.8:
     * the same test the backfill report uses). One query per kind, however many rounds; a round
     * with nothing open is all zeros.
     *
     * @param  list<int>  $roundIds
     * @return array<int, array{quarantine: int, deletions: int, cross_source: int}> round ID => counts
     */
    public function issueCountsByRound(array $roundIds): array
    {
        $counts = array_fill_keys($roundIds, ['quarantine' => 0, 'deletions' => 0, 'cross_source' => 0]);
        if ($roundIds === []) {
            return $counts;
        }
        $ids = '{'.implode(',', $roundIds).'}';

        foreach ($this->openCountsByRound($roundIds) as $roundId => $open) {
            $counts[$roundId]['quarantine'] = $open;
        }

        $deletions = DB::select(<<<'SQL'
            SELECT a.round_id, COUNT(*) AS n
            FROM assessments a
            JOIN submissions s ON s.id = a.submission_id
            WHERE a.round_id = ANY(?::bigint[]) AND s.deleted_at_source IS NOT NULL AND s.deletion_reviewed_at IS NULL
            GROUP BY a.round_id
            SQL, [$ids]);
        foreach ($deletions as $row) {
            $counts[(int) $row->round_id]['deletions'] = (int) $row->n;
        }

        $crossSource = DB::select(<<<'SQL'
            SELECT r.round_id, COUNT(DISTINCT r.id) AS n
            FROM quarantined_records r
            WHERE r.round_id = ANY(?::bigint[]) AND r.status = 'open'
                AND r.failures @> '[{"code": "DUPLICATE_ASSESSMENT"}]'::jsonb
                AND EXISTS (
                    SELECT 1 FROM assessments a
                    JOIN facilities f ON f.id = a.facility_id
                    WHERE a.round_id = r.round_id AND a.status IN ('accepted', 'flagged')
                        AND lower(f.code) = lower(trim(r.facility_ref)) AND a.source_id <> r.source_id
                )
            GROUP BY r.round_id
            SQL, [$ids]);
        foreach ($crossSource as $row) {
            $counts[(int) $row->round_id]['cross_source'] = (int) $row->n;
        }

        return $counts;
    }

    /**
     * Records per hard-failure code, most frequent first. A record failing two rules counts in
     * both groups.
     *
     * @param  array{status?: ?string, rule?: ?string, round?: int|string|null, lga?: ?string}  $filters
     * @return list<array{code: string, count: int}>
     */
    public function countsByRule(array $filters): array
    {
        $ids = $this->filtered($filters)->select('id');

        $rows = DB::table('quarantined_records as q')
            ->crossJoin(DB::raw('jsonb_array_elements(q.failures) AS f(failure)'))
            ->whereIn('q.id', $ids)
            ->whereRaw("f.failure->>'severity' = 'hard'")
            ->selectRaw("f.failure->>'code' AS code, count(DISTINCT q.id) AS count")
            ->groupBy('code')
            ->orderByDesc('count')
            ->orderBy('code')
            ->get();

        return array_values($rows->map(fn (object $row): array => ['code' => (string) $row->code, 'count' => (int) $row->count])->all());
    }

    /** The Data issues page's states (D-57): open, or how a record was resolved. */
    public const STATES = ['open', 'resolved', 'rejected', 'superseded'];

    public const ADMIN_PER_PAGE = 25;

    /**
     * The Data issues page's records (D-57): newest first, 25 a page, with each record's
     * submission (received at, form) and round, for the filters below plus `state`.
     *
     * @param  array{state?: ?string, rule?: ?string, round?: int|string|null, lga?: ?string, source_id?: ?int}  $filters
     * @return Paginator<int, QuarantinedRecord>
     */
    public function adminPage(array $filters): Paginator
    {
        return $this->filtered($filters)
            ->with(['submission:id,source_id,external_id,instance_id,form_ref,submitted_at,received_at,status', 'round:id,year,quarter,month'])
            ->orderByDesc('id')
            ->paginate(self::ADMIN_PER_PAGE)
            ->withQueryString();
    }

    /**
     * The master list's name for each facility reference on a page, matched as FACILITY_UNKNOWN
     * matches them (trimmed, any case): by master-list code, else by a source's own reference
     * (facility_source_refs, D-72: ODK's "918_gadan_gayan_primary_health_centre", Kobo's slugs).
     * Without the second, every ODK facility read "not on the master list" though validation had
     * found it. A code wins over a reference equal to it. Two queries.
     *
     * @param  list<?string>  $refs
     * @return array<string, string> lower-cased ref => facility name
     */
    public function facilityNames(array $refs): array
    {
        $keys = array_values(array_unique(array_filter(array_map(fn (?string $ref): string => mb_strtolower(trim((string) $ref)), $refs), fn (string $key): bool => $key !== '')));
        if ($keys === []) {
            return [];
        }

        $names = [];
        foreach (DB::table('facilities')->whereIn(DB::raw('lower(code)'), $keys)->get(['code', 'name']) as $row) {
            $names[mb_strtolower((string) $row->code)] = (string) $row->name;
        }
        $rest = array_values(array_diff($keys, array_keys($names)));
        if ($rest !== []) {
            $rows = DB::table('facility_source_refs as r')->join('facilities as f', 'f.id', '=', 'r.facility_id')
                ->whereIn(DB::raw('lower(r.ref)'), $rest)->get(['r.ref', 'f.name']);
            foreach ($rows as $row) {
                $names[mb_strtolower((string) $row->ref)] ??= (string) $row->name;
            }
        }

        return $names;
    }

    /**
     * For each DUPLICATE_ASSESSMENT record on a page, the assessment it repeats: the one in its
     * round for the facility its reference names (matched as FACILITY_UNKNOWN matches, trimmed,
     * any case), with the source and IDs of the submission it was built from. Records whose
     * original is gone (withdrawn, or the reference since corrected) are left out. One query.
     *
     * @param  list<QuarantinedRecord>  $records
     * @return array<int, array{assessment_id: int, facility_id: int, source_id: int, instance_id: string, external_id: ?string, submitted_at: ?string, assessor: ?string}> record ID => original
     */
    public function duplicateOriginals(array $records): array
    {
        $wanted = [];
        foreach ($records as $record) {
            $ref = mb_strtolower(trim((string) $record->facility_ref));
            if ($record->round_id !== null && $ref !== '' && in_array('DUPLICATE_ASSESSMENT', array_column($record->failures, 'code'), true)) {
                $wanted[$record->id] = [$record->round_id, $ref];
            }
        }
        if ($wanted === []) {
            return [];
        }

        $found = [];
        $rows = DB::table('assessments as a')
            ->join('facilities as f', 'f.id', '=', 'a.facility_id')
            ->join('submissions as s', 's.id', '=', 'a.submission_id')
            ->whereIn('a.round_id', array_values(array_unique(array_column($wanted, 0))))
            ->whereIn(DB::raw('lower(f.code)'), array_values(array_unique(array_column($wanted, 1))))
            ->whereIn('a.status', ['accepted', 'flagged'])
            ->get(['a.id', 'a.round_id', 'a.facility_id', 'a.assessor_name', 'f.code', 's.source_id', 's.instance_id', 's.external_id', 's.submitted_at']);
        foreach ($rows as $row) {
            $found[$row->round_id.'|'.mb_strtolower((string) $row->code)] = [
                'assessment_id' => (int) $row->id,
                'facility_id' => (int) $row->facility_id,
                'source_id' => (int) $row->source_id,
                'instance_id' => (string) $row->instance_id,
                'external_id' => is_string($row->external_id) ? $row->external_id : null,
                'submitted_at' => is_string($row->submitted_at) ? CarbonImmutable::parse($row->submitted_at)->toIso8601String() : null,
                'assessor' => is_string($row->assessor_name) ? $row->assessor_name : null,
            ];
        }

        $originals = [];
        foreach ($wanted as $id => [$round, $ref]) {
            if (isset($found[$round.'|'.$ref])) {
                $originals[$id] = $found[$round.'|'.$ref];
            }
        }

        return $originals;
    }

    /**
     * The round report's data quality note (D-101): records of a round kept out of
     * its figures (still open, or rejected), by hard-failure code and by source. Counts only:
     * never a facility, an assessor or an ID. A record failing two rules counts under both rules
     * and once in the total and by source.
     *
     * @return array{total: int, rules: list<array{code: string, count: int}>, sources: array<int, int>}
     */
    public function heldBackCounts(int $roundId): array
    {
        $held = fn (): Builder => QuarantinedRecord::query()->where('round_id', $roundId)
            ->where(fn (Builder $q): Builder => $q->where('status', 'open')->orWhere('resolution', 'rejected'));

        $rules = DB::table('quarantined_records as q')
            ->crossJoin(DB::raw('jsonb_array_elements(q.failures) AS f(failure)'))
            ->whereIn('q.id', $held()->select('id'))
            ->whereRaw("f.failure->>'severity' = 'hard'")
            ->selectRaw("f.failure->>'code' AS code, count(DISTINCT q.id) AS count")
            ->groupBy('code')
            ->orderByDesc('count')
            ->orderBy('code')
            ->get();

        $sources = [];
        foreach ($held()->groupBy('source_id')->orderBy('source_id')->selectRaw('source_id, COUNT(*) AS n')->get() as $row) {
            $sources[(int) $row->getAttribute('source_id')] = (int) $row->getAttribute('n');
        }

        return [
            'total' => $held()->count(),
            'rules' => array_values($rules->map(fn (object $row): array => ['code' => (string) $row->code, 'count' => (int) $row->count])->all()),
            'sources' => $sources,
        ];
    }

    /**
     * How many records the data issues export holds: the page's filters, plus
     * any of a set of rounds (`rounds`, the export's year and quarter).
     *
     * @param  array{status?: ?string, state?: ?string, rule?: ?string, round?: int|string|null, rounds?: list<int>, lga?: ?string, source_id?: ?int}  $filters
     */
    public function exportCount(array $filters): int
    {
        return $this->filtered($filters)->count();
    }

    /**
     * The data issues export's rows, newest first like the page, a chunk at a time, as plain
     * values: rule codes, names and details as the page shows them, never the payload.
     *
     * @param  array{status?: ?string, state?: ?string, rule?: ?string, round?: int|string|null, rounds?: list<int>, lga?: ?string, source_id?: ?int}  $filters
     * @return iterable<list<array{id: int, instance_id: string, source_id: int, round_id: ?int, facility_ref: ?string, lga_ref: ?string, status: string, resolution: ?string, codes: list<string>, names: list<string>, details: list<string>, received_at: ?string, resolved_at: ?string}>>
     */
    public function exportRows(array $filters, int $chunk = 1000): iterable
    {
        $after = PHP_INT_MAX;
        do {
            $records = $this->filtered($filters)->where('id', '<', $after)->orderByDesc('id')->limit($chunk)
                ->get(['id', 'instance_id', 'source_id', 'round_id', 'facility_ref', 'lga_ref', 'status', 'resolution', 'failures', 'created_at', 'resolved_at']);
            if ($records->isEmpty()) {
                return;
            }
            $after = (int) $records->last()->id;

            yield array_values($records->map(fn (QuarantinedRecord $record): array => [
                'id' => (int) $record->id,
                'instance_id' => (string) $record->instance_id,
                'source_id' => (int) $record->source_id,
                'round_id' => $record->round_id === null ? null : (int) $record->round_id,
                'facility_ref' => $record->facility_ref,
                'lga_ref' => $record->lga_ref,
                'status' => $record->status->value,
                'resolution' => $record->resolution?->value,
                'codes' => array_map(fn (array $f): string => (string) $f['code'], $record->failures),
                'names' => array_map(fn (array $f): string => (string) __('validation_rules.'.$f['code'].'.name'), $record->failures),
                'details' => array_map(fn (array $f): string => (string) ($f['detail'] ?? ''), $record->failures),
                'received_at' => $record->created_at?->toIso8601String(),
                'resolved_at' => $record->resolved_at?->toIso8601String(),
            ])->all());
        } while ($records->count() === $chunk);
    }

    /**
     * @param  array{status?: ?string, state?: ?string, rule?: ?string, round?: int|string|null, rounds?: list<int>, lga?: ?string, source_id?: ?int}  $filters
     * @return Builder<QuarantinedRecord>
     */
    private function filtered(array $filters): Builder
    {
        $query = QuarantinedRecord::query();

        match ($filters['state'] ?? null) {
            'open' => $query->where('status', 'open'),
            'resolved' => $query->where('status', 'resolved')->where('resolution', 'reprocessed'),
            'rejected' => $query->where('resolution', 'rejected'),
            'superseded' => $query->where('resolution', 'superseded'),
            default => null,
        };

        if (($filters['status'] ?? null) !== null) {
            $query->where('status', $filters['status']);
        }
        if (($filters['rule'] ?? null) !== null) {
            // Uses the GIN index on failures.
            $query->whereRaw('failures @> ?::jsonb', [json_encode([['code' => $filters['rule']]], JSON_THROW_ON_ERROR)]);
        }
        if (($filters['round'] ?? null) !== null) {
            $query->where('round_id', (int) $filters['round']);
        }
        if (isset($filters['rounds'])) {
            $query->whereIn('round_id', $filters['rounds']);
        }
        if (($filters['source_id'] ?? null) !== null) {
            $query->where('source_id', $filters['source_id']);
        }
        if (($filters['lga'] ?? null) !== null) {
            $lga = Lga::query()->where('code', $filters['lga'])->first(['code', 'name']);
            $names = $lga === null ? [] : [mb_strtolower($lga->code), mb_strtolower($lga->name)];
            $query->whereIn(DB::raw('lower(btrim(lga_ref))'), $names);
        }

        return $query;
    }
}
