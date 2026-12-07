<?php

declare(strict_types=1);

use App\Domain\Assessment\Models\Assessment;
use App\Domain\Round\Enums\RoundStatus;
use App\Domain\Round\Models\Round;
use App\Domain\Scoring\Models\ScoringRuleVersion;
use App\Domain\Validation\Enums\QuarantineResolution;
use App\Domain\Validation\Enums\QuarantineStatus;
use App\Domain\Validation\Models\QuarantinedRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\ParsedSubmissionBuilder;
use Tests\Support\Rows;

const REPROCESS_REASON = 'Rounds are now created from the forms';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-06 10:00', (string) config('app.timezone')));
    ScoringRuleVersion::factory()->published()->create();
    $this->admin = User::factory()->create(['email' => 'admin@example.org']);
});

/**
 * A record held, as on staging before rounds were created from the forms, only because its
 * round did not exist: quarantined in a closed round, which is then removed.
 */
function heldForMissingRound(?ParsedSubmissionBuilder $builder = null): QuarantinedRecord
{
    $round = Round::factory()->closed()->create(['year' => 2026, 'quarter' => 3]);
    $record = quarantineThrough(($builder ?? ParsedSubmissionBuilder::new())->inRound($round)->build());
    DB::table('quarantined_records')->where('round_id', $round->id)->update(['round_id' => null]);
    DB::table('rounds')->where('id', $round->id)->delete();

    return $record;
}

it('accepts the records held only for a missing round, creating the round', function (): void {
    $records = [heldForMissingRound(), heldForMissingRound()];
    expect(collect($records)->pluck('failures')->flatten(1)->pluck('code')->unique()->all())->toBe(['ROUND_WINDOW']);

    $this->artisan('edqa:quarantine:reprocess', ['--rule' => ['ROUND_WINDOW'], '--as' => 'admin@example.org', '--reason' => REPROCESS_REASON])
        ->expectsOutputToContain('Reprocessing 2 open quarantined record(s) (ROUND_WINDOW)')
        ->assertSuccessful();

    $round = Round::query()->sole();
    expect($round->year)->toBe(2026)->and($round->quarter)->toBe(3)->and($round->status)->toBe(RoundStatus::Open)
        ->and(Assessment::query()->where('round_id', $round->id)->count())->toBe(2);
    foreach ($records as $record) {
        $record->refresh();
        expect($record->status)->toBe(QuarantineStatus::Resolved)
            ->and($record->resolution)->toBe(QuarantineResolution::Reprocessed)
            ->and($record->resolved_by)->toBe($this->admin->id)
            ->and($record->resolution_note)->toBe(REPROCESS_REASON);
    }
});

it('leaves a record with another failure open, its failures refreshed', function (): void {
    $record = heldForMissingRound(ParsedSubmissionBuilder::new()->withLga(null));

    $this->artisan('edqa:quarantine:reprocess', ['--rule' => ['ROUND_WINDOW'], '--as' => 'admin@example.org', '--reason' => REPROCESS_REASON])
        ->expectsOutputToContain('failed another rule')
        ->assertSuccessful();

    $record->refresh();
    expect($record->status)->toBe(QuarantineStatus::Open)
        ->and(collect($record->failures)->pluck('code')->all())->toBe(['LGA_UNKNOWN'])
        ->and(Assessment::query()->count())->toBe(0);
});

it('only takes the records failing the rules named', function (): void {
    $lgaOnly = quarantineThrough(ParsedSubmissionBuilder::new()->withLga(null)->build());
    $round = heldForMissingRound();

    $this->artisan('edqa:quarantine:reprocess', ['--rule' => ['round_window'], '--as' => 'admin@example.org', '--reason' => REPROCESS_REASON])
        ->assertSuccessful();

    expect($round->refresh()->status)->toBe(QuarantineStatus::Resolved)
        ->and($lgaOnly->refresh()->status)->toBe(QuarantineStatus::Open)
        ->and($lgaOnly->resolved_by)->toBeNull();
});

it('only takes the records from the source named, and refuses an unknown source', function (): void {
    $record = heldForMissingRound();
    Rows::sourceId('kobo');

    $this->artisan('edqa:quarantine:reprocess', ['--source' => 'kobo', '--as' => 'admin@example.org', '--reason' => REPROCESS_REASON])
        ->expectsOutputToContain('No open quarantined record to reprocess')
        ->assertSuccessful();
    expect($record->refresh()->status)->toBe(QuarantineStatus::Open);

    $this->artisan('edqa:quarantine:reprocess', ['--source' => 'nowhere', '--as' => 'admin@example.org', '--reason' => REPROCESS_REASON])
        ->expectsOutputToContain('Unknown source nowhere')
        ->assertFailed();
});

it('counts and changes nothing on a dry run, needing no administrator', function (): void {
    $record = heldForMissingRound();

    $this->artisan('edqa:quarantine:reprocess', ['--rule' => ['ROUND_WINDOW'], '--dry-run' => true])
        ->expectsOutputToContain('1 open quarantined record(s) would be reprocessed (ROUND_WINDOW). Nothing changed.')
        ->assertSuccessful();

    expect($record->refresh()->status)->toBe(QuarantineStatus::Open)->and(Round::query()->count())->toBe(0);
});

it('needs an active administrator and a reason before changing anything', function (array $options, string $message): void {
    $record = heldForMissingRound();
    User::factory()->create(['email' => 'gone@example.org', 'is_active' => false]);

    $this->artisan('edqa:quarantine:reprocess', ['--rule' => ['ROUND_WINDOW'], ...$options])
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect($record->refresh()->status)->toBe(QuarantineStatus::Open);
})->with([
    'no --as' => [['--reason' => REPROCESS_REASON], 'Name the administrator with --as'],
    'unknown --as' => [['--as' => 'nobody@example.org', '--reason' => REPROCESS_REASON], 'No active administrator with email nobody@example.org'],
    'inactive --as' => [['--as' => 'gone@example.org', '--reason' => REPROCESS_REASON], 'No active administrator with email gone@example.org'],
    'short reason' => [['--as' => 'admin@example.org', '--reason' => 'fix'], 'Give a --reason of at least'],
]);
