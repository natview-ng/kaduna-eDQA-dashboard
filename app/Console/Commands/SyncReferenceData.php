<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Facility\Import\FacilityCsv;
use App\Domain\Facility\Import\MasterListImport;
use App\Domain\Facility\Import\SourceRefsFile;
use App\Domain\Facility\Models\Facility;
use App\Domain\Ingestion\Models\SubmissionSource;
use Database\Seeders\LgaSeeder;
use Database\Seeders\ScoringRuleVersionSeeder;
use Database\Seeders\SubmissionSourceSeeder;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Brings the reference data the app ships into the database, on every deploy (the migrate role,
 * docker/entrypoint.sh), so nobody loads it by hand:
 *   1. the 23 LGAs, scoring rule version 1 and the sources (the idempotent production seeders);
 *   2. the facility master list, database/data/facilities.csv (FacilityCsv): new facilities and
 *      wards created, changed ones updated, by code, every change audited "reference sync {file}";
 *   3. the Kobo form's facility references, database/data/kobo_facility_refs.csv, replaced only
 *      when the file differs from what is loaded (audited).
 * Reference data only, never assessment data (hard rule 1, D-19). Idempotent: a second run writes
 * nothing. A broken file stops the sync with every problem listed and fails, so the deploy shows
 * it. Outside local and production the synthetic demo list is kept unless --force.
 */
final class SyncReferenceData extends Command
{
    protected $signature = 'edqa:reference:sync
        {--facilities= : The facility list CSV (default database/data/facilities.csv)}
        {--refs= : The Kobo references CSV (default database/data/kobo_facility_refs.csv; "none" to skip)}
        {--force : Replace the synthetic demo facility list outside local and production}';

    protected $description = 'Load the shipped reference data: LGAs, sources, the facility list and the Kobo facility references';

    public function handle(FacilityCsv $csv, MasterListImport $import, SourceRefsFile $refs): int
    {
        foreach ([LgaSeeder::class, ScoringRuleVersionSeeder::class, SubmissionSourceSeeder::class] as $seeder) {
            $this->callSilently('db:seed', ['--class' => $seeder, '--force' => true]);
        }
        $this->line((string) __('facilities.import.sync_seeded'));

        $facilitiesPath = (string) ($this->option('facilities') ?: database_path('data/facilities.csv'));
        $facilities = $this->facilities($csv, $import, $facilitiesPath);
        if ($facilities === self::FAILURE) {
            return self::FAILURE;
        }

        $refsPath = (string) ($this->option('refs') ?: database_path('data/kobo_facility_refs.csv'));
        if ($refsPath === 'none' || $facilities === 'skipped') {
            $this->line((string) __('facilities.import.sync_refs_off'));

            return self::SUCCESS;
        }

        return $this->koboRefs($refs, $refsPath);
    }

    /** @return int|'done'|'skipped' FAILURE when the file is broken */
    private function facilities(FacilityCsv $csv, MasterListImport $import, string $path): int|string
    {
        $file = basename($path);
        try {
            $read = $csv->read($path);
        } catch (RuntimeException $e) {
            return $this->refuse([$e->getMessage()]);
        }
        if ($read['problems'] !== []) {
            return $this->refuse($read['problems']);
        }

        $diff = $import->diff($read['rows']);
        $synthetic = Facility::query()->where('is_active', true)->where('code', 'like', MasterListImport::SYNTHETIC_PREFIX.'%')->exists();
        if ($synthetic && ! app()->environment(['local', 'production']) && ! (bool) $this->option('force')) {
            $this->warn((string) __('facilities.import.sync_synthetic', ['file' => $file, 'env' => app()->environment()]));

            return 'skipped';
        }

        if ($diff['add'] === [] && $diff['change'] === [] && $diff['deactivate'] === [] && $diff['wards'] === []) {
            $this->line((string) __('facilities.import.sync_facilities_same', ['file' => $file, 'count' => count($read['rows'])]));

            return 'done';
        }

        $import->apply($diff, (string) __('facilities.import.sync_reason', ['file' => $file]));
        $this->info((string) __('facilities.import.sync_facilities', [
            'file' => $file, 'added' => count($diff['add']), 'changed' => count($diff['change']), 'deactivated' => count($diff['deactivate']), 'wards' => count($diff['wards']),
        ]));

        return 'done';
    }

    private function koboRefs(SourceRefsFile $refs, string $path): int
    {
        $file = basename($path);
        $source = SubmissionSource::query()->where('key', 'kobo')->first();
        if ($source === null) {
            $this->line((string) __('facilities.import.sync_refs_off'));

            return self::SUCCESS;
        }
        try {
            $read = $refs->read($path);
        } catch (RuntimeException $e) {
            return $this->refuse([$e->getMessage()]);
        }
        if ($read['problems'] !== []) {
            return $this->refuse($read['problems']);
        }

        if ($refs->isLoaded($source, $read['rows'], $read['ids'])) {
            $this->line((string) __('facilities.import.sync_refs_same', ['file' => $file, 'count' => count($read['rows'])]));

            return self::SUCCESS;
        }
        $refs->replace($source, $read['rows'], $read['ids']);
        $this->info((string) __('facilities.import.sync_refs', ['file' => $file, 'count' => count($read['rows'])]));

        return self::SUCCESS;
    }

    /** @param  list<string>  $problems */
    private function refuse(array $problems): int
    {
        foreach ($problems as $problem) {
            $this->error($problem);
        }
        $this->error((string) __('facilities.import.sync_failed'));

        return self::FAILURE;
    }
}
