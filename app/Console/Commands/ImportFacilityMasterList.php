<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PrintsFacilityImportDiff;
use App\Domain\Facility\Import\MasterListImport;
use App\Domain\Facility\Models\Facility;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Loads the facility master list from the client's signed-off reconciliation workbook (D-91):
 * reference data, not assessment data, so it does not conflict with source-only ingestion
 * (hard rule 1). There is no upload route: the file is read from the server's disk.
 *
 * It prints what would change first (added, changed, synthetic facilities deactivated, wards
 * created); --dry-run stops there and writes nothing. Any bad row refuses the whole workbook with
 * its sheet and line. Outside local, replacing the synthetic list needs --force. Every change is
 * audited with the reason "master list import {filename}".
 */
final class ImportFacilityMasterList extends Command
{
    use PrintsFacilityImportDiff;

    protected $signature = 'edqa:facilities:import-master-list
        {path : The signed-off reconciliation workbook (.xlsx, facility_reconcile.py\'s output)}
        {--dry-run : Print what would change; write nothing}
        {--force : Replace the synthetic facility list outside local}';

    protected $description = 'Load the facility master list from the signed-off reconciliation workbook (console only)';

    public function handle(MasterListImport $import): int
    {
        $path = (string) $this->argument('path');
        $file = basename($path);
        if (! is_file($path)) {
            $this->error((string) __('facilities.import.no_file', ['file' => $path]));

            return self::FAILURE;
        }

        try {
            $read = $import->read($path);
        } catch (RuntimeException $e) {
            $message = str_starts_with($e->getMessage(), 'Not a readable') || str_starts_with($e->getMessage(), 'Unreadable')
                ? (string) __('facilities.import.not_xlsx', ['file' => $file])
                : $e->getMessage();
            $this->error($message);

            return self::FAILURE;
        }

        if ($read['problems'] !== []) {
            foreach ($read['problems'] as $problem) {
                $this->line("  {$problem}");
            }
            $this->error((string) __('facilities.import.refused'));

            return self::FAILURE;
        }

        $diff = $import->diff($read['rows']);
        $synthetic = Facility::query()->where('is_active', true)->where('code', 'like', MasterListImport::SYNTHETIC_PREFIX.'%')->exists();
        if ($synthetic && ! app()->environment('local') && ! (bool) $this->option('force') && ! (bool) $this->option('dry-run')) {
            $this->error((string) __('facilities.import.synthetic_needs_force', ['env' => app()->environment()]));

            return self::FAILURE;
        }

        $this->printDiff($diff, $read['skipped'], $file);
        if ($diff['add'] === [] && $diff['change'] === [] && $diff['deactivate'] === [] && $diff['wards'] === []) {
            $this->info((string) __('facilities.import.nothing', ['file' => $file]));

            return self::SUCCESS;
        }
        if ((bool) $this->option('dry-run')) {
            $this->warn((string) __('facilities.import.dry_run'));

            return self::SUCCESS;
        }

        $reason = (string) __('facilities.import.reason', ['file' => $file]);
        $import->apply($diff, $reason);
        $this->info((string) __('facilities.import.done', [
            'added' => count($diff['add']), 'changed' => count($diff['change']), 'deactivated' => count($diff['deactivate']), 'wards' => count($diff['wards']), 'reason' => $reason,
        ]));

        return self::SUCCESS;
    }
}
