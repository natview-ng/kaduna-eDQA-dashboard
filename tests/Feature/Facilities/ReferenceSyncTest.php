<?php

declare(strict_types=1);

use App\Domain\Facility\Models\Facility;
use App\Domain\Facility\Models\Lga;
use App\Domain\Facility\Models\Ward;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rows;

// edqa:reference:sync, run by the migrate role on every deploy (docker/entrypoint.sh): the 23 LGAs,
// scoring rule version 1, the sources, the facility list (database/data/facilities.csv) and each
// source's form facility references (database/data/kobo_facility_refs.csv: the Kobo form's slugs;
// odk_facility_refs.csv: the ODK form's official-ID choices, D-103). Reference data only (hard
// rule 1, D-19). Idempotent: a second run writes nothing.

const FACILITY_CSV_HEADER = "code,name,lga,ward,level,ownership\n";

function referenceCsv(string $body): string
{
    $path = tempnam(sys_get_temp_dir(), 'ref').'.csv';
    file_put_contents($path, $body);

    return $path;
}

/**
 * A directory of {source}_facility_refs.csv files.
 *
 * @param  array<string, string>  $files  source => body
 */
function refsDir(array $files): string
{
    $dir = sys_get_temp_dir().'/refs_'.uniqid();
    mkdir($dir);
    foreach ($files as $source => $body) {
        file_put_contents("{$dir}/{$source}_facility_refs.csv", $body);
    }

    return $dir;
}

function smallList(): string
{
    return referenceCsv(FACILITY_CSV_HEADER
        ."KD-BGW-0001,Damari Primary Health Care Center,Birnin Gwari,Damari,primary,public\n"
        ."KD-ZAR-0001,\"Tudun Wada, Primary Health Care Centre\",Zaria,Tudun Wada,primary,public\n");
}

/** The facility name a source's ref resolves to. */
function resolvedName(string $source, string $ref): ?string
{
    $row = DB::table('facility_source_refs as r')->join('facilities as f', 'f.id', '=', 'r.facility_id')
        ->where('r.source_id', Rows::sourceId($source))->where('r.ref', $ref)->first(['f.name']);

    return $row?->name;
}

it('loads the shipped facility list and each source\'s form references into an empty database', function (): void {
    $this->artisan('edqa:reference:sync')->assertSuccessful();

    expect(Lga::query()->count())->toBe(23)
        ->and(Facility::query()->where('is_active', true)->count())->toBe(1070)
        ->and(Facility::query()->where('level', 'primary')->where('ownership', 'public')->count())->toBe(1070)
        ->and(DB::table('facility_source_refs')->where('source_id', Rows::sourceId('odk'))->count())->toBe(1070)
        ->and(DB::table('facility_source_refs')->where('source_id', Rows::sourceId('kobo'))->count())->toBe(1070)
        ->and(DB::table('scoring_rule_versions')->count())->toBeGreaterThan(0)
        // The same facility, by the official name, from the Kobo slug and the ODK official-ID choice.
        ->and(resolvedName('kobo', 'ikara_ikara_197'))->toBe('Ikara Primary Health Centre (Malam Sambo)')
        ->and(resolvedName('odk', '1086_ikara_primary_health_centre_malam_sambo'))->toBe('Ikara Primary Health Centre (Malam Sambo)')
        // One of the 20 the official list could not match: the ODK form keeps its old slug.
        ->and(resolvedName('odk', 'chikun_kunai_58'))->toBe('Rimi Primary Health Care Clinic')
        ->and(resolvedName('odk', 'ikara_ikara_197'))->toBeNull();
});

it('writes nothing on a second run', function (): void {
    $this->artisan('edqa:reference:sync')->assertSuccessful();
    $audit = DB::table('activity_log')->count();

    $this->artisan('edqa:reference:sync')->expectsOutputToContain('up to date')->assertSuccessful();

    expect(DB::table('activity_log')->count())->toBe($audit);
});

it('applies a changed row on the next run, audited, and keeps the other codes', function (): void {
    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs-dir' => 'none'])->assertSuccessful();

    $changed = referenceCsv(FACILITY_CSV_HEADER
        ."KD-BGW-0001,Damari Comprehensive Health Centre,Birnin Gwari,Damari,primary,public\n"
        ."KD-ZAR-0001,\"Tudun Wada, Primary Health Care Centre\",Zaria,Tudun Wada,primary,public\n"
        ."KD-ZAR-0002,Kufena Clinic,Zaria,Kufena,primary,private\n");
    $this->artisan('edqa:reference:sync', ['--facilities' => $changed, '--refs-dir' => 'none'])->assertSuccessful();

    expect(Facility::query()->where('code', 'KD-BGW-0001')->sole()->name)->toBe('Damari Comprehensive Health Centre')
        ->and(Facility::query()->where('code', 'KD-ZAR-0001')->sole()->name)->toBe('Tudun Wada, Primary Health Care Centre')
        ->and(Facility::query()->where('code', 'KD-ZAR-0002')->sole()->ownership->value)->toBe('private')
        ->and(DB::table('activity_log')->where('event', 'facility_updated')->where('properties->reason', 'reference sync '.basename($changed))->count())->toBe(1);
});

it('refuses a broken facility file and writes no facility', function (): void {
    $broken = referenceCsv(FACILITY_CSV_HEADER
        ."KD-BGW-0001,Damari Primary Health Care Center,Birnin Gwari,Damari,primary,public\n"
        ."KD-XXX-0001,Nowhere Clinic,Kaduna East,Barnawa,primary,public\n"
        ."KD-BGW-0001,Again,Birnin Gwari,Damari,primary,public\n"
        ."KD-BGW-0002,Bad Level,Birnin Gwari,Damari,hospital,public\n");

    $this->artisan('edqa:reference:sync', ['--facilities' => $broken, '--refs-dir' => 'none'])
        ->expectsOutputToContain('line 3')
        ->expectsOutputToContain('line 4')
        ->expectsOutputToContain('line 5')
        ->assertFailed();

    expect(Facility::query()->count())->toBe(0)
        ->and(Ward::query()->count())->toBe(0);
});

it('leaves the synthetic demo list alone outside local and production unless forced', function (): void {
    $this->artisan('edqa:reference:sync', ['--facilities' => referenceCsv(FACILITY_CSV_HEADER), '--refs-dir' => 'none'])->assertSuccessful();
    $lga = (int) Lga::query()->where('code', 'ZAR')->value('id');
    $ward = Ward::query()->create(['lga_id' => $lga, 'name' => 'Synthetic ward', 'code' => 'SYN-ZARIA-W01']);
    Facility::factory()->create(['code' => 'SYN-ZARIA-0001', 'ward_id' => $ward->id, 'lga_id' => $lga]);

    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs-dir' => 'none'])
        ->expectsOutputToContain('--force')
        ->assertSuccessful();
    expect(Facility::query()->where('code', 'like', 'KD-%')->count())->toBe(0);

    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs-dir' => 'none', '--force' => true])->assertSuccessful();
    expect(Facility::query()->where('code', 'SYN-ZARIA-0001')->sole()->is_active)->toBeFalse()
        ->and(Facility::query()->where('code', 'like', 'KD-%')->count())->toBe(2);
});

it('refuses references that name a facility not on the list, loading none for any source', function (): void {
    $dir = refsDir([
        'kobo' => "ref,facility_code\nbirnin_gwari_damari_1,KD-BGW-0001\n",
        'odk' => "ref,facility_code\n36_damari_primary_health_centre,KD-BGW-0001\n9_nowhere,KD-ZAR-0999\n",
    ]);

    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs-dir' => $dir])
        ->expectsOutputToContain('odk_facility_refs.csv: 9_nowhere: no facility on the master list has the code KD-ZAR-0999')
        ->assertFailed();

    expect(DB::table('facility_source_refs')->count())->toBe(0);
});

it('loads each source its own file, and replaces it only when that file changes', function (): void {
    $dir = refsDir([
        'kobo' => "ref,facility_code\nbirnin_gwari_damari_1,KD-BGW-0001\n",
        'odk' => "ref,facility_code\n36_damari_primary_health_centre,KD-BGW-0001\n",
    ]);
    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs-dir' => $dir])->assertSuccessful();
    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs-dir' => $dir])->assertSuccessful();

    expect(resolvedName('kobo', 'birnin_gwari_damari_1'))->toBe('Damari Primary Health Care Center')
        ->and(resolvedName('odk', '36_damari_primary_health_centre'))->toBe('Damari Primary Health Care Center')
        ->and(resolvedName('odk', 'birnin_gwari_damari_1'))->toBeNull()
        ->and(DB::table('activity_log')->where('event', 'facility_source_refs_loaded')->count())->toBe(2);

    file_put_contents("{$dir}/odk_facility_refs.csv", "ref,facility_code\n36_damari_primary_health_centre,KD-BGW-0001\n77_tudun_wada_phc,KD-ZAR-0001\n");
    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs-dir' => $dir])->assertSuccessful();

    expect(DB::table('facility_source_refs')->where('source_id', Rows::sourceId('odk'))->count())->toBe(2)
        ->and(DB::table('activity_log')->where('event', 'facility_source_refs_loaded')->count())->toBe(3);
});

it('leaves a source\'s references alone when it has no file', function (): void {
    $dir = refsDir(['kobo' => "ref,facility_code\nbirnin_gwari_damari_1,KD-BGW-0001\n"]);

    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs-dir' => $dir])
        ->expectsOutputToContain('no odk_facility_refs.csv')
        ->assertSuccessful();

    expect(DB::table('facility_source_refs')->where('source_id', Rows::sourceId('odk'))->count())->toBe(0);
});
