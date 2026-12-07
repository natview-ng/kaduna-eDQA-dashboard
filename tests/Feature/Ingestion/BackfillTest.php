<?php

declare(strict_types=1);

use App\Domain\Assessment\Models\Assessment;
use App\Domain\Ingestion\Actions\BackfillSubmissions;
use App\Domain\Ingestion\Actions\PullSubmissions;
use App\Domain\Ingestion\Aggregators\SourceStatusAggregator;
use App\Domain\Ingestion\BackfillLock;
use App\Domain\Ingestion\Enums\AttachmentStatus;
use App\Domain\Ingestion\Enums\PullOutcome;
use App\Domain\Ingestion\Enums\PullTrigger;
use App\Domain\Ingestion\Enums\SubmissionStatus;
use App\Domain\Ingestion\Jobs\BackfillSubmissionsJob;
use App\Domain\Ingestion\Jobs\FetchAttachmentsJob;
use App\Domain\Ingestion\Models\PullRun;
use App\Domain\Ingestion\Models\SourceSync;
use App\Domain\Ingestion\Models\Submission;
use App\Domain\Ingestion\Models\SubmissionAttachment;
use App\Domain\Ingestion\Queries\BackfillReportQuery;
use App\Domain\Scoring\CurrentRuleVersion;
use App\Domain\Validation\Models\QuarantinedRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSubmissionSource;
use Tests\Support\FixtureWorld;
use Tests\Support\Rows;

// The historical backfill (ARCHITECTURE.md §5.6): the pull's page path from the start of the
// form, checkpointed, throttled, resumable. FixtureWorld gives 2026 Q1 (closed) and Q2 (open);
// today is in Q4 2026, so both are historical.

beforeEach(function (): void {
    FixtureWorld::build();
    CurrentRuleVersion::forget();
    $chikun = (int) DB::table('lgas')->where('code', 'CHK')->value('id');
    $kujama = (int) DB::table('wards')->where('code', 'CHK-KUJ')->value('id');
    foreach (range(1, 12) as $n) {
        Rows::facility(['code' => sprintf('FX-4%03d', $n), 'name' => "Backfill facility {$n}", 'lga_id' => $chikun, 'ward_id' => $kujama]);
    }
    config(['edqa.sources.odk' => [...config('edqa.sources.odk'),
        'url' => 'https://central.example.org', 'email' => 'svc@example.org', 'password' => 'secret-for-tests', 'project_id' => '7', 'form_id' => 'dqa', 'page_size' => 3,
    ]]);
    config(['edqa.sources.odk.backfill_throttle_seconds' => 0]);
    Sleep::fake();
    Storage::fake('attachments');
    Storage::fake('exports');
    $this->source = new FakeSubmissionSource;
    useSource('odk', $this->source);
});

/**
 * Entry $n: facility FX-4nnn, its own assessor, visited on $visit (local), submitted $n minutes
 * after 10:00 on 20 April 2026 (so the feed order is n).
 *
 * @return array<string, mixed>
 */
function bfEntry(int $n, string $visit = '2026-04-14', ?string $version = null, ?string $facility = null): array
{
    $entry = json_decode((string) file_get_contents(base_path('tests/Fixtures/sources/odk/valid/clean-visit.json')), true, flags: JSON_THROW_ON_ERROR);
    $entry['__id'] = $entry['meta']['instanceID'] = "uuid:bf-{$n}";
    $entry['__system']['submissionDate'] = CarbonImmutable::parse('2026-04-20T10:00:00.000Z')->addMinutes($n)->format('Y-m-d\TH:i:s.v\Z');
    $entry['__system']['deviceId'] = "collect:bf{$n}";
    $entry['__system']['formVersion'] = $version ?? '2026.1';
    $entry['start'] = "{$visit}T09:00:00.000+01:00";
    $entry['end'] = "{$visit}T09:45:00.000+01:00";
    [$year, $month] = array_map(intval(...), explode('-', $visit));
    $entry['round_year'] = $year;
    $entry['round_quarter'] = intdiv($month - 1, 3) + 1;
    $entry['assessor_name'] = "Assessor {$n}";
    $entry['facility']['facility_code'] = $facility ?? sprintf('FX-4%03d', $n);

    return $entry;
}

function bfRun(?int $fromPage = null, ?int $throttle = null): PullRun
{
    return app(BackfillSubmissions::class)->execute('odk', $fromPage, $throttle)->run->refresh();
}

function bfSync(): SourceSync
{
    return SourceSync::query()->where('form_ref', '7/dqa')->sole();
}

/** @return Builder<Submission> */
function bfStored(): Builder
{
    return Submission::query()->where('instance_id', 'like', 'uuid:bf-%');
}

it('loads every submission from the start, page by page, checkpointing each page', function (): void {
    $this->source->add(...array_map(fn (int $n): array => bfEntry($n), range(1, 7)));

    $run = bfRun(throttle: 2);

    expect($run->trigger_type)->toBe(PullTrigger::Backfill)
        ->and($run->outcome)->toBe(PullOutcome::Succeeded)
        ->and($run->only(['fetched', 'duplicates', 'accepted', 'flagged', 'quarantined']))->toBe(['fetched' => 7, 'duplicates' => 0, 'accepted' => 7, 'flagged' => 0, 'quarantined' => 0])
        ->and(bfStored()->count())->toBe(7)
        ->and(bfSync()->backfill_checkpoint)->toBe(7)
        ->and(bfSync()->submission_count)->toBe(7)
        // The feed from the start, no filter, by $skip: pages at 0, 3 and 6.
        ->and(array_column($this->source->calls, 'skip'))->toBe([0, 3, 6])
        ->and(array_column($this->source->calls, 'since'))->toBe([null, null, null]);
    // The throttle between pages, not after the last.
    Sleep::assertSleptTimes(2);
    Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(2)->seconds()]);
});

it('throttles by ODK_BACKFILL_THROTTLE when no --throttle is given', function (): void {
    config(['edqa.sources.odk.backfill_throttle_seconds' => 5]);
    $this->source->add(...array_map(fn (int $n): array => bfEntry($n), range(1, 4)));

    bfRun();

    Sleep::assertSequence([Sleep::for(5)->seconds()]);
});

it('resumes at the checkpoint after a crash at page N, with no duplicates', function (): void {
    $this->source->add(...array_map(fn (int $n): array => bfEntry($n), range(1, 7)));
    $crash = true;
    Assessment::creating(function (Assessment $assessment) use (&$crash): void {
        if ($crash && DB::table('facilities')->where('id', $assessment->facility_id)->value('code') === 'FX-4005') {
            throw new RuntimeException('Simulated crash in page 2');
        }
    });

    expect(fn () => bfRun())->toThrow(RuntimeException::class);
    $failed = PullRun::query()->sole();
    expect($failed->outcome)->toBe(PullOutcome::Failed)
        ->and($failed->fetched)->toBe(3)
        ->and(bfSync()->backfill_checkpoint)->toBe(3) // page 1 committed, page 2 rolled back
        ->and(bfStored()->count())->toBe(3);

    $crash = false;
    $this->source->calls = [];
    $run = bfRun();

    expect(array_column($this->source->calls, 'skip'))->toBe([3, 6]) // resumed at page 2
        ->and($run->only(['fetched', 'duplicates', 'accepted']))->toBe(['fetched' => 4, 'duplicates' => 0, 'accepted' => 4])
        ->and(bfStored()->count())->toBe(7)
        ->and(bfStored()->distinct()->count('instance_id'))->toBe(7)
        ->and(bfSync()->backfill_checkpoint)->toBe(7);
});

it('starts at --from-page instead of the checkpoint', function (): void {
    $this->source->add(...array_map(fn (int $n): array => bfEntry($n), range(1, 7)));

    bfRun(fromPage: 2);

    expect(array_column($this->source->calls, 'skip'))->toBe([6])
        ->and(bfStored()->pluck('instance_id')->all())->toBe(['uuid:bf-7']);
});

it('stores nothing twice when it overlaps the incremental pull, either way round', function (): void {
    $this->source->add(...array_map(fn (int $n): array => bfEntry($n), range(1, 4)));
    app(PullSubmissions::class)->execute('odk', PullTrigger::Scheduled);
    $this->source->add(...array_map(fn (int $n): array => bfEntry($n), range(5, 7)));

    $run = bfRun();

    expect($run->only(['fetched', 'duplicates', 'accepted']))->toBe(['fetched' => 7, 'duplicates' => 4, 'accepted' => 3])
        ->and(bfStored()->count())->toBe(7)
        ->and(Assessment::query()->whereIn('submission_id', bfStored()->select('id'))->count())->toBe(7);

    // The pull after it starts from what the backfill reached: only the boundary row again.
    $pull = app(PullSubmissions::class)->execute('odk', PullTrigger::Scheduled)->refresh();
    expect($pull->only(['fetched', 'duplicates', 'accepted']))->toBe(['fetched' => 1, 'duplicates' => 1, 'accepted' => 0])
        ->and(bfSync()->cursor_at?->equalTo(CarbonImmutable::parse('2026-04-20T10:07:00Z')))->toBeTrue();
});

it('creates the round a visit names when it has none, and quarantines only a visit for a closed round', function (): void {
    $this->source->add(
        bfEntry(1, '2025-08-12'),                 // Q3 2025: no round yet, so one is created
        bfEntry(2, '2026-02-10'),                 // 2026 Q1, closed: its figures are published
        bfEntry(3, '2026-04-14'),                 // 2026 Q2, open
    );

    bfRun();

    $q3 = DB::table('rounds')->where(['cadence' => 'quarterly', 'year' => 2025, 'quarter' => 3])->sole();
    expect(array_column(QuarantinedRecord::query()->where('instance_id', 'uuid:bf-2')->sole()->failures, 'code'))->toBe(['ROUND_WINDOW'])
        ->and(QuarantinedRecord::query()->where('instance_id', 'uuid:bf-1')->exists())->toBeFalse()
        ->and($q3->status)->toBe('open')
        ->and(Assessment::query()->whereIn('submission_id', bfStored()->select('id'))->count())->toBe(2);
});

it('quarantines an unknown form version and never reads it through another map', function (): void {
    $this->source->add(bfEntry(1, version: '2019.9'), bfEntry(2, version: '2025.2'));

    bfRun();

    $record = QuarantinedRecord::query()->where('instance_id', 'uuid:bf-1')->sole();
    expect(array_column($record->failures, 'code'))->toBe(['UNKNOWN_FORM_VERSION'])
        ->and($record->parsed['form_version_known'])->toBeFalse()
        ->and($record->parsed['facility_ref'])->toBeNull()
        ->and($record->parsed['items'])->toBe([])
        ->and(bfStored()->where('instance_id', 'uuid:bf-1')->value('status'))->toBe(SubmissionStatus::Quarantined);
});

it('records attachments without fetching them', function (): void {
    Queue::fake([FetchAttachmentsJob::class]);
    $entry = bfEntry(1);
    $entry['__system']['attachmentsExpected'] = 1;
    $this->source->files['uuid:bf-1'] = ['register.png' => 'not fetched'];
    $this->source->add($entry);

    bfRun();

    expect(SubmissionAttachment::query()->sole()->status)->toBe(AttachmentStatus::Pending)
        ->and($this->source->downloads)->toBe([]);
    Queue::assertNothingPushed();
});

it('needs no round created first: it creates the round of each quarter its forms name', function (): void {
    // The fixture world has 2026 Q1 and Q2 only; these forms name Q3 2026.
    $this->source->add(bfEntry(1, '2026-08-14'), bfEntry(2, '2026-09-02'));

    $run = bfRun();

    $q3 = DB::table('rounds')->where(['cadence' => 'quarterly', 'year' => 2026, 'quarter' => 3])->sole();
    expect($run->outcome)->toBe(PullOutcome::Succeeded)
        ->and($run->only(['accepted', 'quarantined']))->toBe(['accepted' => 2, 'quarantined' => 0])
        ->and([$q3->status, $q3->window_start, $q3->window_end])->toBe(['open', '2026-07-01', '2026-09-30'])
        ->and(Assessment::query()->where('round_id', $q3->id)->count())->toBe(2);
});

it('refuses a second backfill while one runs', function (): void {
    $held = Cache::lock(BackfillLock::NAME, 60);
    expect($held->get())->toBeTrue();

    $this->artisan('edqa:backfill', ['source' => 'odk'])->expectsOutputToContain(__('backfill.refused.already_running'))->assertFailed();
    $held->release();
});

it('surveys submissions per quarter and form version without writing anything', function (): void {
    $this->source->add(bfEntry(1, '2025-08-12', '2025.2'), bfEntry(2, '2025-08-20', '2025.2'), bfEntry(3, '2026-02-10'), bfEntry(4, '2026-04-14'), bfEntry(5, '2026-04-15', '2019.9'));
    $before = DB::table('submissions')->count();

    $this->artisan('edqa:backfill', ['source' => 'odk', '--survey' => true])
        ->expectsOutputToContain('Survey: 5 submission(s)')
        ->expectsTable(['Quarter', 'Form version', 'Field map', 'Round', 'Visit dates', 'Submissions'], [
            ['2025 Q3', '2025.2', 'yes', 'none', '2025-08-12 to 2025-08-20', 2],
            ['2026 Q1', '2026.1', 'yes', 'closed', '2026-02-10', 1],
            ['2026 Q2', '2019.9', 'NO', 'open', '2026-04-20', 1], // no map, so no start: the submission day
            ['2026 Q2', '2026.1', 'yes', 'open', '2026-04-14', 1],
        ])
        ->expectsOutputToContain('No round yet for these quarters (submissions in each): 2025 Q3 (2).')
        ->expectsOutputToContain('closed, so their visits would quarantine')
        ->expectsOutputToContain('No field map for 2019.9')
        ->assertSuccessful();

    expect(DB::table('submissions')->count())->toBe($before)
        ->and(PullRun::query()->count())->toBe(0)
        ->and(SourceSync::query()->count())->toBe(0);
});

it('surveys by the quarter a visit declares it reviews, and warns when a round\'s window misses its visits', function (): void {
    // Reviewed after the quarter ends (the real Kobo form, D-71): the visits belong to the quarter
    // they review, so that is the round they need, and its window must cover when they were made.
    $late = bfEntry(1, '2026-07-03');
    [$late['round_year'], $late['round_quarter']] = [2026, 2];
    $alsoLate = bfEntry(2, '2026-07-09');
    [$alsoLate['round_year'], $alsoLate['round_quarter']] = [2026, 2];
    $this->source->add($late, $alsoLate, bfEntry(3, '2026-05-02'));

    $this->artisan('edqa:backfill', ['source' => 'odk', '--survey' => true])
        ->expectsTable(['Quarter', 'Form version', 'Field map', 'Round', 'Visit dates', 'Submissions'], [
            ['2026 Q2', '2026.1', 'yes', 'open', '2026-05-02 to 2026-07-09', 3],
        ])
        ->expectsOutputToContain('2026 Q2 (window 2026-04-01 to 2026-06-30): 2 of 3 visit(s) fall outside it')
        ->assertSuccessful();
});

it('dry-runs the whole history without writing anything', function (): void {
    $this->source->add(...array_map(fn (int $n): array => bfEntry($n), range(1, 5)));
    $this->source->add(bfEntry(6, '2025-08-12'));
    $before = [DB::table('submissions')->count(), DB::table('assessments')->count(), DB::table('quarantined_records')->count()];

    $this->artisan('edqa:backfill', ['source' => 'odk', '--dry-run' => true])
        ->expectsOutputToContain('Fetched 6; 0 already stored; of the rest 5 would be accepted, 0 flagged and 1 quarantined.')
        ->assertSuccessful();

    expect([DB::table('submissions')->count(), DB::table('assessments')->count(), DB::table('quarantined_records')->count()])->toBe($before)
        ->and(PullRun::query()->count())->toBe(0);
});

it('runs on the low queue in chunks, each carrying on the same run from the checkpoint', function (): void {
    config(['edqa.backfill.job_seconds' => 0]); // one page a job
    $this->source->add(...array_map(fn (int $n): array => bfEntry($n), range(1, 7)));

    $job = new BackfillSubmissionsJob('odk');
    expect($job->queue)->toBe('low');
    BackfillSubmissionsJob::dispatchSync('odk'); // the sync queue runs each next chunk at once

    $run = PullRun::query()->sole();
    expect($run->outcome)->toBe(PullOutcome::Succeeded)
        ->and($run->fetched)->toBe(7)
        ->and(bfStored()->count())->toBe(7)
        ->and(array_column($this->source->calls, 'skip'))->toBe([0, 3, 6]);
});

it('queues the next chunk with its run when the time is up', function (): void {
    config(['edqa.backfill.job_seconds' => 0]);
    Queue::fake([BackfillSubmissionsJob::class]);
    $this->source->add(...array_map(fn (int $n): array => bfEntry($n), range(1, 7)));

    (new BackfillSubmissionsJob('odk', throttle: 3))->handle(app(BackfillSubmissions::class), app(BackfillLock::class));

    $run = PullRun::query()->sole();
    expect($run->outcome)->toBeNull()
        ->and(bfSync()->backfill_checkpoint)->toBe(3);
    Queue::assertPushed(BackfillSubmissionsJob::class, fn (BackfillSubmissionsJob $next): bool => $next->runId === $run->id && $next->fromPage === null && $next->throttle === 3);
});

it('keeps the status bar on the incremental pull: a backfill run is not "the last pull"', function (): void {
    Rows::pullRun(['trigger_type' => 'scheduled', 'outcome' => 'succeeded', 'started_at' => now()->subMinutes(6), 'finished_at' => now()->subMinutes(5)]);
    Rows::pullRun(['trigger_type' => 'backfill', 'outcome' => 'failed', 'started_at' => now()->subMinutes(2), 'finished_at' => now()->subMinute(), 'error' => 'RuntimeException: boom']);

    $status = app(SourceStatusAggregator::class)->source('odk');

    expect($status['state'])->toBe('healthy')
        ->and($status['lastError'])->toBeNull()
        ->and($status['minutesSinceSuccess'])->toBe(5);
});

it('writes a backfill report whose numbers reconcile with the tables', function (string $format): void {
    // A mix: accepted, flagged (12-minute visit), outside every round, unknown version, closed
    // round, a second visit to a facility (duplicate), and an edit that supersedes one.
    $short = bfEntry(3);
    $short['end'] = '2026-04-14T09:12:00.000+01:00';
    $original = bfEntry(8);
    // 2019 is before any round is created from the forms, so that visit still has no round.
    $this->source->add(bfEntry(1), bfEntry(2), $short, bfEntry(4, '2019-08-12'), bfEntry(5, version: '2019.9'), bfEntry(6, '2026-02-10'),
        bfEntry(7, facility: 'FX-4001'), $original);
    bfRun();
    $edit = $original;
    $edit['meta'] = ['instanceID' => 'uuid:bf-8-v2', 'deprecatedID' => 'uuid:bf-8'];
    $edit['__system']['updatedAt'] = '2026-05-01T08:00:00.000Z';
    $this->source->add($edit);
    app(PullSubmissions::class)->execute('odk', PullTrigger::Scheduled);

    $report = app(BackfillReportQuery::class)->build();
    $total = collect($report->rounds)->firstWhere('total', true);
    $q2 = (int) DB::table('rounds')->where(['year' => 2026, 'quarter' => 2])->value('id');
    $roundRow = collect($report->rounds)->firstWhere('round_id', $q2);
    $noRound = collect($report->rounds)->first(fn (array $r): bool => ! $r['total'] && $r['round_id'] === null);
    $status = fn (string $s): int => Submission::query()->where('status', $s)->count();

    expect($report->submissions)->toBe(Submission::query()->count())
        ->and($report->superseded)->toBe($status('superseded'))->toBe(1)
        ->and($total['pulled'] + $report->superseded)->toBe($report->submissions)
        ->and($total['accepted'])->toBe($status('accepted'))
        ->and($total['flagged'])->toBe($status('flagged'))
        ->and($total['quarantined'])->toBe($status('quarantined'))
        // Every Q2 assessment is in Q2's row (FixtureWorld's own have unprocessed stand-in submissions).
        ->and($roundRow['accepted'] + $roundRow['flagged'] + $roundRow['unprocessed'])->toBe(Assessment::query()->where('round_id', $q2)->count())
        ->and($roundRow['accepted'] + $roundRow['flagged'])->toBe(Assessment::query()->where('round_id', $q2)->whereHas('submission', fn ($q) => $q->whereIn('status', ['accepted', 'flagged']))->count())
        ->and($roundRow['quarantined'])->toBe(QuarantinedRecord::query()->where('round_id', $q2)->where('status', 'open')->count())
        // Only the 2019 visit has no round; the unknown version is placed by its submission date (Q2).
        ->and($noRound['quarantined'])->toBe(1);
    foreach ($report->byVersion as $row) {
        $records = QuarantinedRecord::query()->where('status', 'open')
            ->whereHas('submission', fn ($q) => $q->where('form_version', $row['version']))
            ->whereJsonContains('failures', [['code' => $row['code']]])->count();
        expect($row['records'])->toBe($records);
    }
    expect(collect($report->byYear)->where('code', 'ROUND_WINDOW')->pluck('records', 'year')->all())->toBe([2019 => 1, 2026 => 1])
        ->and(collect($report->byVersion)->firstWhere('code', 'UNKNOWN_FORM_VERSION'))->toMatchArray(['version' => '2019.9', 'records' => 1])
        ->and(collect($report->examples)->where('code', 'ROUND_WINDOW')->count())->toBeGreaterThanOrEqual(1);

    $this->artisan('edqa:backfill-report', ['--format' => $format])->expectsOutputToContain('Backfill report written to')->assertSuccessful();
    $files = Storage::disk('exports')->files();
    expect($files)->toHaveCount(1)->and($files[0])->toEndWith(".{$format}");
    $body = Storage::disk('exports')->get($files[0]);
    if ($format === 'md') {
        expect($body)->toContain('# Backfill report')->toContain('| Q2 2026 |')->toContain('ROUND_WINDOW')->toContain('UNKNOWN_FORM_VERSION');
    } else {
        expect(str_getcsv(strtok((string) $body, "\n"), escape: ''))->toBe(['section', 'source', 'rule', 'round', 'year', 'version', 'measure', 'value', 'detail'])
            ->and($body)->toContain('by_round,,,total,,,pulled,'.$total['pulled']);
    }
})->with(['md', 'csv']);

it('refuses a report format it cannot write', function (): void {
    // xlsx is a format too (D-98).
    $this->artisan('edqa:backfill-report', ['--format' => 'pdf'])->expectsOutputToContain('Give --format as one of: md, csv, xlsx.')->assertFailed();
    expect(Storage::disk('exports')->files())->toBe([]);
});
