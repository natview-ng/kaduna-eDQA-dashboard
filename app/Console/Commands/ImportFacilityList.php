<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PrintsFacilityImportDiff;
use App\Domain\Facility\Enums\FacilityLevel;
use App\Domain\Facility\Enums\Ownership;
use App\Domain\Facility\Import\FacilityListImport;
use App\Domain\Facility\Import\MasterListImport;
use App\Domain\Facility\Models\Facility;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Loads the client's plain facility list (LGA, ward, facility name; no codes), e.g.
 * docs/"List of All HFs PHCs and HCs.xlsx" (FacilityListImport). Reference data, not assessment
 * data (hard rule 1, D-19): no upload route, the file is read from the server's disk.
 *
 * Every row gets --level and --ownership (default primary, public). Codes are assigned
 * (KD-{LGA}-{NNNN}) and kept on later imports. It prints what would change first; --dry-run stops
 * there. Any bad row refuses the whole file. Outside local, replacing the synthetic list needs
 * --force. Every change is audited with the reason "facility list import {filename}".
 */
final class ImportFacilityList extends Command
{
    use PrintsFacilityImportDiff;

    protected $signature = 'edqa:facilities:import-list
        {path : The facility list (.xlsx): columns LGA, Ward and the facility name}
        {--level=primary : The level recorded for every facility (primary, secondary or tertiary)}
        {--ownership=public : The ownership recorded for every facility (public or private)}
        {--dry-run : Print what would change; write nothing}
        {--force : Replace the synthetic facility list outside local}';

    protected $description = 'Load the facility list (LGA, ward, name) from a workbook, assigning codes (console only)';

    public function handle(FacilityListImport $list, MasterListImport $import): int
    {
        $level = mb_strtolower((string) $this->option('level'));
        $ownership = mb_strtolower((string) $this->option('ownership'));
        foreach (['level' => [$level, FacilityLevel::class], 'ownership' => [$ownership, Ownership::class]] as $option => [$value, $enum]) {
            if ($enum::tryFrom($value) === null) {
                $allowed = implode(', ', array_map(fn ($case): string => $case->value, $enum::cases()));
                $this->error((string) __('facilities.import.list_bad_option', ['option' => "--{$option}", 'value' => $value, 'allowed' => $allowed]));

                return self::FAILURE;
            }
        }

        $path = (string) $this->argument('path');
        $file = basename($path);
        if (! is_file($path)) {
            $this->error((string) __('facilities.import.no_file', ['file' => $path]));

            return self::FAILURE;
        }

        try {
            $read = $list->read($path, $level, $ownership);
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

        $this->printDiff($diff, 0, $file);
        if ($diff['add'] === [] && $diff['change'] === [] && $diff['deactivate'] === [] && $diff['wards'] === []) {
            $this->info((string) __('facilities.import.nothing', ['file' => $file]));

            return self::SUCCESS;
        }
        if ((bool) $this->option('dry-run')) {
            $this->warn((string) __('facilities.import.dry_run'));

            return self::SUCCESS;
        }

        $reason = (string) __('facilities.import.list_reason', ['file' => $file]);
        $import->apply($diff, $reason);
        $this->info((string) __('facilities.import.done', [
            'added' => count($diff['add']), 'changed' => count($diff['change']), 'deactivated' => count($diff['deactivate']), 'wards' => count($diff['wards']), 'reason' => $reason,
        ]));

        return self::SUCCESS;
    }
}
