<?php

declare(strict_types=1);

namespace App\Domain\Validation\Actions;

use App\Domain\Ingestion\Enums\SubmissionStatus;
use App\Domain\Validation\Enums\QuarantineStatus;
use App\Domain\Validation\Models\QuarantinedRecord;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Re-runs open quarantined records through the full pipeline in one go, as "Correct & reprocess"
 * with no correction does for one (edqa:quarantine:reprocess): the record's stored submission, the
 * rules as they are now. A record that now passes is accepted (or flagged); one with any other hard
 * failure stays open, its failures refreshed. Nothing is rejected or deleted. Each record is its
 * own transaction, audited as corrected by the actor with the reason; one that throws is reported
 * through $onError and the rest go on.
 */
final class ReprocessOpenQuarantine
{
    public function __construct(private readonly CorrectAndReprocess $reprocess) {}

    /** @param  list<string>  $rules  rule codes; any open record when empty */
    public function count(array $rules, ?int $sourceId): int
    {
        return $this->records($rules, $sourceId)->count();
    }

    /**
     * @param  list<string>  $rules
     * @param  Closure(): void  $onEach  after each record, e.g. to advance a progress bar
     * @param  Closure(string, Throwable): void  $onError  the record's instance ID and what went wrong
     * @return array{accepted: int, flagged: int, still_quarantined: int, errors: int}
     */
    public function execute(array $rules, ?int $sourceId, User $actor, string $reason, Closure $onEach, Closure $onError): array
    {
        $counts = ['accepted' => 0, 'flagged' => 0, 'still_quarantined' => 0, 'errors' => 0];
        $query = $this->records($rules, $sourceId);

        // By id, a page at a time: a resolved record leaves the query, so never page by offset.
        $lastId = 0;
        while (($records = (clone $query)->where('id', '>', $lastId)->orderBy('id')->limit(100)->get())->isNotEmpty()) {
            foreach ($records as $record) {
                $lastId = $record->id;
                try {
                    $outcome = $this->reprocess->execute($record, [], $actor, $reason);
                    $counts[match ($outcome->status) {
                        SubmissionStatus::Accepted => 'accepted',
                        SubmissionStatus::Flagged => 'flagged',
                        default => 'still_quarantined',
                    }]++;
                } catch (Throwable $e) {
                    $counts['errors']++;
                    $onError($record->instance_id, $e);
                }
                $onEach();
            }
        }

        return $counts;
    }

    /**
     * @param  list<string>  $rules
     * @return Builder<QuarantinedRecord>
     */
    private function records(array $rules, ?int $sourceId): Builder
    {
        return QuarantinedRecord::query()
            ->where('status', QuarantineStatus::Open->value)
            ->when($rules !== [], fn (Builder $q) => $q->where(function (Builder $q) use ($rules): void {
                foreach ($rules as $rule) {
                    $q->orWhereRaw('failures @> ?::jsonb', [(string) json_encode([['code' => $rule]])]);
                }
            }))
            ->when($sourceId !== null, fn (Builder $q) => $q->where('source_id', $sourceId));
    }
}
