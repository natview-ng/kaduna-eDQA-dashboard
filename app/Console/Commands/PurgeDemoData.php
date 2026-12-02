<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ingestion\Actions\PurgeDemoData as Purge;
use Illuminate\Console\Command;

/**
 * Removes the demo data (D-106, PurgeDemoData): synthetic facilities and wards, every assessment
 * on them, the mock and demo submissions with their quarantine, and the seeded rounds left empty.
 * Real data and administrator-created rounds are never touched. Prints what it removes first;
 * --dry-run stops there. Audited.
 */
final class PurgeDemoData extends Command
{
    protected $signature = 'edqa:demo:purge
        {--dry-run : Print what would be removed; remove nothing}';

    protected $description = 'Remove the demo data (synthetic facilities, demo assessments and submissions, seeded rounds); real data stays';

    public function handle(Purge $purge): int
    {
        $counts = $purge->plan();
        if (array_sum($counts) === 0) {
            $this->info('No demo data: nothing to remove.');

            return self::SUCCESS;
        }

        $this->line('Demo data to remove:');
        $this->line("  {$counts['facilities']} synthetic facility(ies) and {$counts['wards']} synthetic ward(s); {$counts['wards_recoded']} shared ward(s) re-coded, keeping their master-list facilities");
        $this->line("  {$counts['assessments']} demo assessment(s), with their scores and item responses");
        $this->line("  {$counts['submissions']} demo submission(s), with {$counts['quarantined_records']} quarantined record(s) and their attachments");
        $this->line("  {$counts['rounds']} seeded round(s) left with nothing in them, with their plan rows");
        $this->line('Real submissions, their assessments and every round an administrator created stay.');

        if ((bool) $this->option('dry-run')) {
            $this->warn('--dry-run: nothing was removed.');

            return self::SUCCESS;
        }

        $purge->execute();
        $this->info('Removed. The audit log has one "demo_purged" entry with these counts.');

        return self::SUCCESS;
    }
}
