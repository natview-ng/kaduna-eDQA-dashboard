<?php

declare(strict_types=1);

use App\Domain\Reporting\Aggregators\LgaTableAggregator;
use App\Domain\Reporting\Aggregators\OwnerSplitAggregator;
use App\Domain\Reporting\Aggregators\StateSummaryAggregator;
use App\Domain\Reporting\DTOs\LgaRow;
use App\Domain\Reporting\DTOs\ReportFilter;
use App\Domain\Reporting\Enums\ReportAudience;
use App\Domain\Scoring\CurrentRuleVersion;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAssessmentSeeder;
use Database\Seeders\DemoScoringSeeder;
use Database\Seeders\FacilitySeeder;
use Database\Seeders\LgaSeeder;
use Database\Seeders\RoundSeeder;
use Database\Seeders\ScoringRuleVersionSeeder;
use Database\Seeders\Synthetic\SyntheticFacilityList;
use Database\Seeders\WardSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

const THE_23_LGAS = [
    'Birnin Gwari', 'Chikun', 'Giwa', 'Igabi', 'Ikara', 'Jaba', "Jema'a", 'Kachia',
    'Kaduna North', 'Kaduna South', 'Kagarko', 'Kajuru', 'Kaura', 'Kauru', 'Kubau', 'Kudan',
    'Lere', 'Makarfi', 'Sabon Gari', 'Sanga', 'Soba', 'Zangon Kataf', 'Zaria',
];

function runSeedersAs(string $environment, string ...$seeders): void
{
    app()->detectEnvironment(fn (): string => $environment);
    foreach ($seeders as $seeder) {
        // --force, as a real production seed needs: db:seed otherwise asks for confirmation.
        test()->artisan('db:seed', ['--class' => $seeder, '--force' => true])->run();
    }
}

// ---- LGAs (hard rule 9: exactly 23)

it('seeds exactly the 23 LGAs, even when run twice', function (): void {
    $this->seed(LgaSeeder::class);
    $this->seed(LgaSeeder::class);

    expect(DB::table('lgas')->count())->toBe(23)
        ->and(DB::table('lgas')->orderBy('name')->pluck('name')->all())->toBe(THE_23_LGAS)
        ->and(DB::table('lgas')->distinct()->count('code'))->toBe(23);
});

// ---- Every environment seeds the reference data and the master list, never demo data (D-106)

it('seeds the LGAs, rule version 1 and the facility master list, and no demo data, in every environment', function (string $environment): void {
    runSeedersAs($environment, DatabaseSeeder::class);

    expect(DB::table('lgas')->count())->toBe(23)
        ->and(DB::table('scoring_rule_versions')->count())->toBe(1)
        ->and(DB::table('wards')->count())->toBe(257)
        ->and(DB::table('facilities')->count())->toBe(1070)
        ->and(DB::table('facilities')->where('code', 'like', 'SYN-%')->exists())->toBeFalse()
        ->and(DB::table('facilities')->where('code', 'KD-BGW-0001')->value('name'))->toBe('Damari Primary Health Care Center')
        ->and(DB::table('rounds')->count())->toBe(0)
        ->and(DB::table('assessments')->count())->toBe(0)
        ->and(DB::table('users')->count())->toBe(0);
})->with(['production', 'staging', 'local']);

it('refuses to run the demo seeder in production', function (): void {
    expect(fn () => runSeedersAs('production', DemoAssessmentSeeder::class))
        ->toThrow(RuntimeException::class, 'DemoAssessmentSeeder');

    expect(DB::table('assessments')->count())->toBe(0);
});

it('publishes rule version 1 with the default bands, unweighted, and the yes/no/na map', function (): void {
    runSeedersAs('production', DatabaseSeeder::class);

    $version = DB::table('scoring_rule_versions')->sole();
    expect($version->version)->toBe(1)
        ->and($version->published_at)->not->toBeNull()
        ->and($version->created_by)->toBeNull()
        // toEqual, not toBe: jsonb stores object keys in its own order.
        ->and(json_decode($version->config, true))->toEqual([
            'bands' => ['strong' => 90, 'acceptable' => 80, 'review' => 70],
            'item_weights' => [],
            'na_policy' => 'exclude',
            'choice_map' => ['yes' => 'pass', 'no' => 'fail', 'na' => 'na'],
        ]);
});

// ---- The synthetic facility list (replaceable by the real master list)

it('builds about 2,000 public and exactly 219 private synthetic facilities', function (): void {
    $list = new SyntheticFacilityList;
    $facilities = collect($list->facilities());

    expect($facilities->where('ownership', 'public')->count())->toBe(1957)
        ->and($facilities->where('ownership', 'private')->count())->toBe(219)
        ->and($facilities->pluck('code')->unique()->count())->toBe($facilities->count())
        ->and($facilities->pluck('lga')->unique()->sort()->values()->all())->toBe(THE_23_LGAS)
        ->and($facilities->every(fn (array $f): bool => str_starts_with($f['code'], 'SYN-')))->toBeTrue();

    expect(collect($list->wards())->groupBy('lga')->map->count()->unique()->values()->all())->toBe([10]);
});

// ---- The demo seeders: kept for tests and performance runs, called by name, never by default

it('seeds a demo dataset whose item responses approximate the published means', function (): void {
    runSeedersAs('local', LgaSeeder::class, ScoringRuleVersionSeeder::class, WardSeeder::class, FacilitySeeder::class, RoundSeeder::class, DemoAssessmentSeeder::class, DemoScoringSeeder::class);
    // Thousands of rows inside the test's transaction: give the planner their real size. Without
    // it, statistics autovacuum took from earlier rolled-back tests can say "empty", and the
    // aggregate queries below pick a nested-loop plan that does not finish under parallel load.
    DB::statement('ANALYZE assessments, assessment_scores, facilities, item_responses, rounds');

    expect(DB::table('lgas')->count())->toBe(23)
        ->and(DB::table('facilities')->count())->toBe(2176)
        ->and(DB::table('rounds')->orderBy('year')->orderBy('quarter')->get(['year', 'quarter', 'status'])
            ->map(fn (object $r): string => "{$r->year}-Q{$r->quarter} {$r->status}")->all())
        ->toBe(['2025-Q3 closed', '2025-Q4 closed', '2026-Q1 closed', '2026-Q2 open'])
        ->and(DB::table('assessments')->count())->toBeGreaterThan(1000)
        // Every demo assessment is scored from its items (DemoScoringSeeder), nine slots each.
        ->and(DB::table('assessment_scores')->count())->toBe(DB::table('assessments')->count() * 9);

    // Every facility sits in a ward of its own LGA.
    expect(DB::table('facilities')->join('wards', 'wards.id', '=', 'facilities.ward_id')
        ->whereColumn('wards.lga_id', '<>', 'facilities.lga_id')->count())->toBe(0);

    // Means computed the way the calculator will: pass rate per dimension-month (N/A excluded),
    // mean of the slots per facility, then unweighted mean over facilities.
    $means = collect(DB::select(<<<'SQL'
        with cell as (
            select assessment_id, dimension, month_slot,
                   avg(case when value = 'yes' then 100.0 else 0 end) filter (where is_applicable) as score
            from item_responses group by 1, 2, 3
        ), per_assessment as (
            select a.id, f.ownership, c.dimension, avg(c.score) as score
            from cell c join assessments a on a.id = c.assessment_id join facilities f on f.id = a.facility_id
            group by 1, 2, 3
        )
        select ownership, dimension, avg(score) as mean from per_assessment group by 1, 2
        SQL))->mapWithKeys(fn (object $r): array => ["{$r->ownership}.{$r->dimension}" => (float) $r->mean]);

    $targets = [
        'public.availability' => 92, 'public.consistency' => 79, 'public.validity' => 92,
        'private.availability' => 75, 'private.consistency' => 62, 'private.validity' => 84,
    ];
    foreach ($targets as $key => $target) {
        expect($means[$key])->toBeGreaterThan($target - 2.5, $key)->toBeLessThan($target + 2.5, $key);
    }

    // ---- The scored picture: what the dashboard will show for the open round.
    $v1 = (int) DB::table('scoring_rule_versions')->where('version', 1)->value('id');
    expect(DB::table('rounds')->where('status', 'closed')->pluck('rule_version_id')->unique()->all())->toBe([$v1])
        ->and(DB::table('assessment_scores')->where('rule_version_id', '<>', $v1)->exists())->toBeFalse()
        ->and(DB::table('rescore_runs')->where('status', 'succeeded')->count())->toBe(4)
        ->and(DB::selectOne("select ispopulated from pg_matviews where matviewname = 'round_aggregates'")->ispopulated)->toBeTrue();

    $open = new ReportFilter(year: 2026, quarter: 2, audience: ReportAudience::Admin);
    $owners = app(OwnerSplitAggregator::class)->split($open);
    $published = [
        [$owners->public, [92, 79, 92], 3.0],
        [$owners->private, [75, 62, 84], 5.0], // ~45 private facilities a round: a noisier mean
    ];
    foreach ($published as [$group, $targets, $tolerance]) {
        foreach (['availability', 'consistency', 'validity'] as $i => $dimension) {
            expect($group->{$dimension}->value)->toBeGreaterThan($targets[$i] - $tolerance)->toBeLessThan($targets[$i] + $tolerance);
        }
    }

    $state = app(StateSummaryAggregator::class)->summary($open);
    $lgas = collect(app(LgaTableAggregator::class)->rows($open));
    expect($state->overall->value)->toBeGreaterThan(84.5)->toBeLessThan(87.5)
        ->and($lgas->filter(fn (LgaRow $l): bool => $l->overall->value !== null && $l->overall->value < 80)->count())->toBeGreaterThanOrEqual(2)
        ->and($state->facilitiesWeak)->toBeGreaterThanOrEqual(3);

    // A few of each score-based flag across the four rounds, never a flood.
    foreach (['ALL_PERFECT', 'SCORE_JUMP'] as $flag) {
        expect(DB::table('assessments')->whereJsonContains('flags', $flag)->count())->toBeBetween(2, 40, $flag);
    }
});

it('scores the demo data after a fresh migrate whatever rule version the cache still remembers', function (): void {
    // `make fresh` (or `make e2e-round`) after a rule version was published: the database starts
    // again at v1, but the cache outlives migrate:fresh and still names the old version.
    $this->seed([LgaSeeder::class, ScoringRuleVersionSeeder::class]);
    Cache::put(CurrentRuleVersion::CACHE_KEY, ['id' => 999_999, 'config' => null]);

    runSeedersAs('local', DemoScoringSeeder::class);

    expect(app(CurrentRuleVersion::class)->id())->toBe((int) DB::table('scoring_rule_versions')->where('version', 1)->value('id'));
});

it('never scores demo data in production', function (): void {
    expect(fn () => runSeedersAs('production', DemoScoringSeeder::class))
        ->toThrow(RuntimeException::class, 'DemoScoringSeeder');

    runSeedersAs('production', DatabaseSeeder::class);
    expect(DB::table('assessment_scores')->exists())->toBeFalse()
        ->and(DB::table('rescore_runs')->exists())->toBeFalse();
});
