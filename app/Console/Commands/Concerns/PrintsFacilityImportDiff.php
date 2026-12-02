<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Domain\Facility\Models\Facility;

/**
 * Prints what a facility import would change (MasterListImport::diff), for both import commands:
 * new wards, added, changed and deactivated facilities, then the unchanged and skipped counts.
 */
trait PrintsFacilityImportDiff
{
    /** @param  array{add: list<array<string, mixed>>, change: list<array{facility: Facility, row: array<string, mixed>, changes: array<string, array{0: string, 1: string}>}>, unchanged: int, wards: list<array{lga_id: int, lga: string, name: string}>, deactivate: list<Facility>}  $diff */
    private function printDiff(array $diff, int $skipped, string $file): void
    {
        $this->line((string) __('facilities.import.diff_title', ['file' => $file]));
        foreach ($diff['wards'] as $ward) {
            $this->line('  '.__('facilities.import.new_ward', ['ward' => $ward['name'], 'lga' => $ward['lga']]));
        }
        foreach ($diff['add'] as $row) {
            $this->line('  '.__('facilities.import.add', ['code' => (string) $row['code'], 'name' => (string) $row['name'], 'lga' => (string) $row['lga'], 'ward' => (string) $row['ward']]));
        }
        foreach ($diff['change'] as $change) {
            $changes = implode('; ', array_map(fn (string $field, array $pair): string => "{$field}: \"{$pair[0]}\" → \"{$pair[1]}\"", array_keys($change['changes']), $change['changes']));
            $this->line('  '.__('facilities.import.change', ['code' => $change['facility']->code, 'changes' => $changes]));
        }
        foreach ($diff['deactivate'] as $facility) {
            $this->line('  '.__('facilities.import.deactivate', ['code' => $facility->code, 'name' => $facility->name]));
        }
        $this->line('  '.__('facilities.import.unchanged', ['count' => $diff['unchanged']]));
        if ($skipped > 0) {
            $this->line('  '.__('facilities.import.skipped', ['count' => $skipped]));
        }
    }
}
