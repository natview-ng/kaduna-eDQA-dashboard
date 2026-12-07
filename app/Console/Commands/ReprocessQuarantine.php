<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ingestion\SourceRegistry;
use App\Domain\Validation\Actions\ReprocessOpenQuarantine;
use App\Domain\Validation\Support\Reason;
use App\Models\User;
use Illuminate\Console\Command;
use Throwable;

/**
 * Re-runs open quarantined records through validation in one go (ReprocessOpenQuarantine), for
 * after a rule or a reference changed, e.g. rounds now created from the forms themselves, so the
 * records held only because their round did not exist yet are accepted. Records with any other
 * hard failure stay open; nothing is ever rejected or deleted. Audited as corrected by the
 * administrator named with --as, with the reason.
 *
 *   edqa:quarantine:reprocess --rule=ROUND_WINDOW --as=admin@example.org --reason="Rounds are now created from the forms"
 */
final class ReprocessQuarantine extends Command
{
    protected $signature = 'edqa:quarantine:reprocess
        {--rule=* : Only records failing this rule (e.g. ROUND_WINDOW); repeat for several. Every open record when left out}
        {--source= : Only records from this source (odk, kobo)}
        {--as= : The administrator the audit log names (email)}
        {--reason= : Why, for the audit log (at least 10 characters)}
        {--dry-run : Count the records it would reprocess; change nothing}';

    protected $description = 'Re-run open quarantined records through validation, accepting those that now pass';

    public function handle(ReprocessOpenQuarantine $reprocess, SourceRegistry $sources): int
    {
        $rules = array_values(array_filter(array_map(fn (mixed $r): string => strtoupper(trim((string) $r)), (array) $this->option('rule')), fn (string $r): bool => $r !== ''));
        $source = is_string($this->option('source')) && $this->option('source') !== '' ? $this->option('source') : null;
        $sourceId = $source === null ? null : $sources->idOrNull($source);
        if ($source !== null && $sourceId === null) {
            $this->error("Unknown source {$source}: one of ".implode(', ', $sources->keys()).'.');

            return self::FAILURE;
        }

        $total = $reprocess->count($rules, $sourceId);
        $scope = ($rules === [] ? 'every rule' : implode(', ', $rules)).($source === null ? '' : ", source {$source}");

        if ($this->option('dry-run')) {
            $this->info("{$total} open quarantined record(s) would be reprocessed ({$scope}). Nothing changed.");

            return self::SUCCESS;
        }

        $email = trim((string) $this->option('as'));
        $actor = $email === '' ? null : User::query()->where('email', $email)->first();
        if ($actor === null || ! $actor->is_active) {
            $this->error($email === '' ? 'Name the administrator with --as=<email>: the audit log records who reprocessed.' : "No active administrator with email {$email}.");

            return self::FAILURE;
        }
        $reason = trim((string) $this->option('reason'));
        if (mb_strlen($reason) < Reason::MIN_LENGTH) {
            $this->error('Give a --reason of at least '.Reason::MIN_LENGTH.' characters: it goes in the audit log.');

            return self::FAILURE;
        }

        if ($total === 0) {
            $this->info("No open quarantined record to reprocess ({$scope}).");

            return self::SUCCESS;
        }

        $this->info("Reprocessing {$total} open quarantined record(s) ({$scope})…");
        $bar = $this->output->createProgressBar($total);
        $counts = $reprocess->execute($rules, $sourceId, $actor, $reason,
            onEach: fn () => $bar->advance(),
            onError: function (string $instanceId, Throwable $e): void {
                $this->newLine();
                $this->warn("{$instanceId}: ".class_basename($e).': '.explode("\n", $e->getMessage())[0]);
            },
        );
        $bar->finish();
        $this->newLine(2);

        $this->table(['Accepted', 'Flagged', 'Still quarantined', 'Errors'], [[$counts['accepted'], $counts['flagged'], $counts['still_quarantined'], $counts['errors']]]);
        if ($counts['still_quarantined'] > 0) {
            $this->line('Records still quarantined failed another rule: see Data issues for what each needs.');
        }

        return $counts['errors'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
