<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Facility\Import\SourceRefsFile;
use App\Domain\Ingestion\Exceptions\SourceRefused;
use App\Domain\Ingestion\SourceRegistry;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Loads a source's facility references (D-72): the KoboToolbox form's own slugs, each matched to a
 * master-list facility code, from a client-signed CSV with the header `ref,facility_code`.
 * Reference data, not assessment data (hard rule 1, as D-19).
 *
 * All or nothing: any row that is wrong (an unknown code, a ref twice, a blank) refuses the whole
 * file and changes nothing. A good file replaces every ref the source had, in one transaction,
 * audited with the counts. --dry-run checks the file and loads nothing. The form references the
 * app ships (database/data/{kobo,odk}_facility_refs.csv) are loaded by edqa:reference:sync instead.
 */
final class LoadFacilitySourceRefs extends Command
{
    protected $signature = 'edqa:facilities:source-refs
        {source : The source the references belong to (kobo)}
        {file : A CSV with the header ref,facility_code}
        {--dry-run : Check the file; load nothing}';

    protected $description = 'Load a source\'s own facility references (e.g. the Kobo form\'s slugs) matched to master-list codes';

    public function handle(SourceRegistry $sources, SourceRefsFile $refs): int
    {
        $key = (string) $this->argument('source');
        try {
            $source = $sources->model($key);
        } catch (SourceRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        try {
            $read = $refs->read((string) $this->argument('file'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($read['problems'] !== []) {
            foreach ($read['problems'] as $problem) {
                $this->error($problem);
            }
            $this->error((string) __('sources.refs.refused'));

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            $this->info((string) __('sources.refs.checked', ['count' => count($read['rows']), 'source' => $key]));

            return self::SUCCESS;
        }

        $refs->replace($source, $read['rows'], $read['ids']);
        $this->info((string) __('sources.refs.loaded', ['count' => count($read['rows']), 'source' => $key]));

        return self::SUCCESS;
    }
}
