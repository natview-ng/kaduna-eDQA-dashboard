<?php

declare(strict_types=1);

use App\Domain\Round\Actions\CreateRound;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rows;

// edqa:demo:purge (D-106): the master list (database/data/facilities.csv) is the only facility
// list, and the system holds real data only. It removes the demo data the old seeders and the
// mock sources made: the synthetic facilities (SYN-) and wards, every assessment on them, every
// submission read with the fictional contract form versions, the quarantine and attachments of
// those submissions, and the seeded rounds left with nothing in them. Real data and any round an
// administrator created stay. One audit entry with the counts.

beforeEach(function (): void {
    $this->lga = Rows::lga(['code' => 'ZAR', 'name' => 'Zaria']);

    // Demo: a synthetic ward and facility with a scored assessment in a seeded round, and a
    // quarantined mock submission (fictional version 2026.1).
    $this->synWard = Rows::ward(['lga_id' => $this->lga, 'code' => 'SYN-ZARIA-W01', 'name' => 'Synthetic ward']);
    $this->synFacility = Rows::facility(['lga_id' => $this->lga, 'ward_id' => $this->synWard, 'code' => 'SYN-ZARIA-0001', 'is_active' => false]);
    $this->seededRound = Rows::round(['year' => 2026, 'quarter' => 1, 'window_start' => '2026-01-01', 'window_end' => '2026-03-31', 'status' => 'closed']);
    $this->demoAssessment = Rows::assessment(['round_id' => $this->seededRound, 'facility_id' => $this->synFacility]);
    Rows::score(['assessment_id' => $this->demoAssessment]);
    Rows::itemResponse(['assessment_id' => $this->demoAssessment]);
    Rows::planAction(['round_id' => $this->seededRound, 'lga_id' => $this->lga]);
    $this->mockQuarantine = Rows::quarantined(['submission_id' => Rows::submission(['form_version' => '2026.1'])]);
    DB::table('facility_source_refs')->insert(['source_id' => Rows::sourceId('kobo'), 'ref' => 'syn_slug', 'facility_id' => $this->synFacility, 'created_at' => now(), 'updated_at' => now()]);

    // Real: a master-list facility with an ODK assessment on the real form, in a round an
    // administrator created, and an empty round an administrator created.
    $this->ward = Rows::ward(['lga_id' => $this->lga, 'code' => 'ZAR-KUF', 'name' => 'Kufena']);
    $this->facility = Rows::facility(['lga_id' => $this->lga, 'ward_id' => $this->ward, 'code' => 'KD-ZAR-0001']);
    $admin = User::factory()->create();
    $this->realRound = app(CreateRound::class)->execute(2026, 3, CarbonImmutable::parse('2026-07-01'), CarbonImmutable::parse('2026-09-30'), $admin)->round->id;
    $this->emptyAdminRound = app(CreateRound::class)->execute(2026, 4, CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-12-31'), $admin)->round->id;
    $this->realSubmission = Rows::submission(['form_version' => '2026010101']);
    $this->realAssessment = Rows::assessment(['round_id' => $this->realRound, 'facility_id' => $this->facility, 'submission_id' => $this->realSubmission]);
    $this->realQuarantine = Rows::quarantined(['submission_id' => Rows::submission(['form_version' => '2026010101'])]);
});

it('removes every piece of demo data and keeps every piece of real data', function (): void {
    $this->artisan('edqa:demo:purge')->expectsOutputToContain('1 synthetic facility')->assertSuccessful();

    expect(DB::table('facilities')->pluck('code')->all())->toBe(['KD-ZAR-0001'])
        ->and(DB::table('wards')->pluck('code')->all())->toBe(['ZAR-KUF'])
        ->and(DB::table('assessments')->pluck('id')->all())->toBe([$this->realAssessment])
        ->and(DB::table('assessment_scores')->where('assessment_id', $this->demoAssessment)->exists())->toBeFalse()
        ->and(DB::table('item_responses')->where('assessment_id', $this->demoAssessment)->exists())->toBeFalse()
        ->and(DB::table('quarantined_records')->pluck('id')->all())->toBe([$this->realQuarantine])
        ->and(DB::table('submissions')->where('form_version', '2026.1')->exists())->toBeFalse()
        ->and(DB::table('submissions')->where('form_version', '2026010101')->count())->toBe(2)
        ->and(DB::table('facility_source_refs')->where('ref', 'syn_slug')->exists())->toBeFalse()
        ->and(DB::table('rounds')->orderBy('id')->pluck('id')->all())->toBe([$this->realRound, $this->emptyAdminRound])
        ->and(DB::table('plan_actions')->where('round_id', $this->seededRound)->exists())->toBeFalse();
});

it('re-codes a synthetic ward a master-list facility was imported into, keeping it', function (): void {
    // The master-list import reused a synthetic ward of the same name in the same LGA.
    $shared = Rows::ward(['lga_id' => $this->lga, 'code' => 'SYN-ZARIA-W02', 'name' => 'Tudun Wada']);
    Rows::facility(['lga_id' => $this->lga, 'ward_id' => $shared, 'code' => 'KD-ZAR-0002']);
    Rows::facility(['lga_id' => $this->lga, 'ward_id' => $shared, 'code' => 'SYN-ZARIA-0002', 'is_active' => false]);

    $this->artisan('edqa:demo:purge')->assertSuccessful();

    expect(DB::table('wards')->where('id', $shared)->value('code'))->toBe('ZAR-TUDUNWADA')
        ->and(DB::table('facilities')->where('ward_id', $shared)->pluck('code')->all())->toBe(['KD-ZAR-0002'])
        ->and(DB::table('wards')->where('code', 'like', 'SYN-%')->exists())->toBeFalse();
});

it('records one audit entry with what it removed', function (): void {
    $this->artisan('edqa:demo:purge')->assertSuccessful();

    $entry = DB::table('activity_log')->where('event', 'demo_purged')->sole();
    expect(json_decode((string) $entry->properties, true))->toMatchArray([
        'facilities' => 1, 'wards' => 1, 'assessments' => 1, 'submissions' => 2, 'quarantined_records' => 1, 'rounds' => 1, 'source' => 'console',
    ]);
});

it('writes nothing on --dry-run, and nothing on a second run', function (): void {
    $this->artisan('edqa:demo:purge', ['--dry-run' => true])->expectsOutputToContain('--dry-run')->assertSuccessful();
    expect(DB::table('facilities')->count())->toBe(2)
        ->and(DB::table('activity_log')->where('event', 'demo_purged')->exists())->toBeFalse();

    $this->artisan('edqa:demo:purge')->assertSuccessful();
    $this->artisan('edqa:demo:purge')->expectsOutputToContain('No demo data')->assertSuccessful();
    expect(DB::table('activity_log')->where('event', 'demo_purged')->count())->toBe(1);
});
