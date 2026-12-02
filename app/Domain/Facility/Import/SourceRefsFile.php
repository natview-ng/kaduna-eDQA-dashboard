<?php

declare(strict_types=1);

namespace App\Domain\Facility\Import;

use App\Domain\Ingestion\Models\SubmissionSource;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A source's own facility references (D-72) from a CSV with the header `ref,facility_code`: read
 * and checked (a blank, a ref twice, a code not on the master list), then loaded all or nothing,
 * replacing every ref the source had, audited with the counts. Used by
 * `edqa:facilities:source-refs` and `edqa:reference:sync`.
 */
final class SourceRefsFile
{
    /**
     * @return array{rows: array<string, string>, ids: array<string, int>, problems: list<string>} ref => code, code => facility id
     *
     * @throws RuntimeException when the file is missing or its header is not ref,facility_code
     */
    public function read(string $file): array
    {
        $handle = is_file($file) ? fopen($file, 'r') : false;
        if ($handle === false) {
            throw new RuntimeException((string) __('sources.refs.no_file', ['file' => $file]));
        }

        $header = fgetcsv($handle, escape: '\\');
        if (! is_array($header) || array_map(fn (mixed $h): string => strtolower(trim((string) $h)), $header) !== ['ref', 'facility_code']) {
            fclose($handle);
            throw new RuntimeException((string) __('sources.refs.header'));
        }
        $rows = [];
        $problems = [];
        for ($line = 2; ($cells = fgetcsv($handle, escape: '\\')) !== false; $line++) {
            if ($cells === [null]) {
                continue; // a blank line
            }
            $ref = trim((string) ($cells[0] ?? ''));
            $code = trim((string) ($cells[1] ?? ''));
            if ($ref === '' || $code === '') {
                $problems[] = (string) __('sources.refs.blank', ['line' => $line]);
            } elseif (isset($rows[$ref])) {
                $problems[] = (string) __('sources.refs.twice', ['line' => $line, 'ref' => $ref]);
            } else {
                $rows[$ref] = $code;
            }
        }
        fclose($handle);

        /** @var array<string, int> $ids */
        $ids = DB::table('facilities')->whereIn('code', array_values(array_unique($rows)))->pluck('id', 'code')->map(fn (mixed $id): int => (int) $id)->all();
        foreach ($rows as $ref => $code) {
            if (! isset($ids[$code])) {
                $problems[] = (string) __('sources.refs.unknown_code', ['ref' => $ref, 'code' => $code]);
            }
        }

        return ['rows' => $rows, 'ids' => $ids, 'problems' => $problems];
    }

    /**
     * Whether the source already has exactly these references.
     *
     * @param  array<string, string>  $rows  ref => code
     * @param  array<string, int>  $ids  code => facility id
     */
    public function isLoaded(SubmissionSource $source, array $rows, array $ids): bool
    {
        $loaded = DB::table('facility_source_refs')->where('source_id', $source->id)->pluck('facility_id', 'ref')->map(fn (mixed $id): int => (int) $id)->all();
        $wanted = array_map(fn (string $code): int => $ids[$code], $rows);
        ksort($loaded);
        ksort($wanted);

        return $loaded === $wanted;
    }

    /**
     * Replaces every reference the source had, in one transaction, audited with the counts.
     *
     * @param  array<string, string>  $rows  ref => code
     * @param  array<string, int>  $ids  code => facility id
     */
    public function replace(SubmissionSource $source, array $rows, array $ids): void
    {
        DB::transaction(function () use ($source, $rows, $ids): void {
            $before = DB::table('facility_source_refs')->where('source_id', $source->id)->count();
            DB::table('facility_source_refs')->where('source_id', $source->id)->delete();
            $now = now();
            foreach (array_chunk($rows, 500, preserve_keys: true) as $chunk) {
                DB::table('facility_source_refs')->insert(array_map(fn (string $ref, string $code): array => [
                    'source_id' => $source->id, 'ref' => $ref, 'facility_id' => $ids[$code], 'created_at' => $now, 'updated_at' => $now,
                ], array_keys($chunk), $chunk));
            }
            AuditLog::record($source, null, 'facility_source_refs_loaded', old: ['count' => $before], new: ['count' => count($rows)]);
        });
    }
}
