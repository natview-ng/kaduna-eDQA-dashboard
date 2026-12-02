<?php

declare(strict_types=1);

use App\Domain\Facility\Models\Facility;
use App\Domain\Facility\Models\Lga;
use App\Domain\Facility\Models\Ward;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rows;

// edqa:reference:sync, run by the migrate role on every deploy (docker/entrypoint.sh): the 23 LGAs,
// scoring rule version 1, the sources, the facility list (database/data/facilities.csv) and the
// Kobo form's facility references (database/data/kobo_facility_refs.csv). Reference data only
// (hard rule 1, D-19). Idempotent: a second run writes nothing.

const FACILITY_CSV_HEADER = "code,name,lga,ward,level,ownership\n";

function referenceCsv(string $body): string
{
    $path = tempnam(sys_get_temp_dir(), 'ref').'.csv';
    file_put_contents($path, $body);

    return $path;
}

function smallList(): string
{
    return referenceCsv(FACILITY_CSV_HEADER
        ."KD-BGW-0001,Damari Primary Health Care Center,Birnin Gwari,Damari,primary,public\n"
        ."KD-ZAR-0001,\"Tudun Wada, Primary Health Care Centre\",Zaria,Tudun Wada,primary,public\n");
}

it('loads the shipped facility list and Kobo references into an empty database', function (): void {
    Rows::sourceId('kobo');

    $this->artisan('edqa:reference:sync')->assertSuccessful();

    expect(Lga::query()->count())->toBe(23)
        ->and(Facility::query()->where('is_active', true)->count())->toBe(1070)
        ->and(Facility::query()->where('level', 'primary')->where('ownership', 'public')->count())->toBe(1070)
        ->and(DB::table('facility_source_refs')->count())->toBe(1070)
        ->and(DB::table('scoring_rule_versions')->count())->toBeGreaterThan(0);

    $ref = DB::table('facility_source_refs as r')->join('facilities as f', 'f.id', '=', 'r.facility_id')->where('r.ref', 'ikara_ikara_197')->first(['f.name']);
    expect($ref?->name)->toBe('Ikara Primary Health Care Center');
});

it('writes nothing on a second run', function (): void {
    Rows::sourceId('kobo');
    $this->artisan('edqa:reference:sync')->assertSuccessful();
    $audit = DB::table('activity_log')->count();

    $this->artisan('edqa:reference:sync')->expectsOutputToContain('up to date')->assertSuccessful();

    expect(DB::table('activity_log')->count())->toBe($audit);
});

it('applies a changed row on the next run, audited, and keeps the other codes', function (): void {
    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs' => 'none'])->assertSuccessful();

    $changed = referenceCsv(FACILITY_CSV_HEADER
        ."KD-BGW-0001,Damari Comprehensive Health Centre,Birnin Gwari,Damari,primary,public\n"
        ."KD-ZAR-0001,\"Tudun Wada, Primary Health Care Centre\",Zaria,Tudun Wada,primary,public\n"
        ."KD-ZAR-0002,Kufena Clinic,Zaria,Kufena,primary,private\n");
    $this->artisan('edqa:reference:sync', ['--facilities' => $changed, '--refs' => 'none'])->assertSuccessful();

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

    $this->artisan('edqa:reference:sync', ['--facilities' => $broken, '--refs' => 'none'])
        ->expectsOutputToContain('line 3')
        ->expectsOutputToContain('line 4')
        ->expectsOutputToContain('line 5')
        ->assertFailed();

    expect(Facility::query()->count())->toBe(0)
        ->and(Ward::query()->count())->toBe(0);
});

it('leaves the synthetic demo list alone outside local and production unless forced', function (): void {
    $this->artisan('edqa:reference:sync', ['--facilities' => referenceCsv(FACILITY_CSV_HEADER), '--refs' => 'none'])->assertSuccessful();
    $lga = (int) Lga::query()->where('code', 'ZAR')->value('id');
    $ward = Ward::query()->create(['lga_id' => $lga, 'name' => 'Synthetic ward', 'code' => 'SYN-ZARIA-W01']);
    Facility::factory()->create(['code' => 'SYN-ZARIA-0001', 'ward_id' => $ward->id, 'lga_id' => $lga]);

    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs' => 'none'])
        ->expectsOutputToContain('--force')
        ->assertSuccessful();
    expect(Facility::query()->where('code', 'like', 'KD-%')->count())->toBe(0);

    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs' => 'none', '--force' => true])->assertSuccessful();
    expect(Facility::query()->where('code', 'SYN-ZARIA-0001')->sole()->is_active)->toBeFalse()
        ->and(Facility::query()->where('code', 'like', 'KD-%')->count())->toBe(2);
});

it('refuses Kobo references that name a facility not on the list, loading none of them', function (): void {
    $refs = referenceCsv("ref,facility_code\nbirnin_gwari_damari_1,KD-BGW-0001\nzaria_nowhere_9,KD-ZAR-0999\n");

    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs' => $refs])
        ->expectsOutputToContain('KD-ZAR-0999')
        ->assertFailed();

    expect(DB::table('facility_source_refs')->count())->toBe(0);
});

it('replaces the Kobo references only when the file differs from what is loaded', function (): void {
    $refs = referenceCsv("ref,facility_code\nbirnin_gwari_damari_1,KD-BGW-0001\n");
    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs' => $refs])->assertSuccessful();
    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs' => $refs])->assertSuccessful();

    expect(DB::table('activity_log')->where('event', 'facility_source_refs_loaded')->count())->toBe(1);

    $more = referenceCsv("ref,facility_code\nbirnin_gwari_damari_1,KD-BGW-0001\nzaria_tudun_wada_2,KD-ZAR-0001\n");
    $this->artisan('edqa:reference:sync', ['--facilities' => smallList(), '--refs' => $more])->assertSuccessful();

    expect(DB::table('facility_source_refs')->count())->toBe(2)
        ->and(DB::table('activity_log')->where('event', 'facility_source_refs_loaded')->count())->toBe(2);
});
