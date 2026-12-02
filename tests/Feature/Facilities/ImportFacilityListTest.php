<?php

declare(strict_types=1);

use App\Domain\Facility\Models\Facility;
use App\Domain\Facility\Models\Lga;
use App\Domain\Facility\Models\Ward;
use Database\Seeders\LgaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\XlsxFixture;

// edqa:facilities:import-list: the client's plain facility list (LGA, ward, name; no codes), as
// "List of All HFs PHCs and HCs.xlsx". Reference data, console only (hard rule 1, D-19). Codes
// are assigned here (KD-{LGA}-{NNNN}) and kept on every later import.

const LIST_HEADER = ['LGAs', 'Wards', 'No.', 'Primary Health Care Facilities'];

/** @param  list<list<string|int>>  $rows */
function facilityList(array $rows, string $name = 'facility_list'): string
{
    return XlsxFixture::write(sys_get_temp_dir().'/'.$name.'_'.uniqid().'.xlsx', ['Sheet1' => [LIST_HEADER, [], ...$rows]]);
}

function clientList(): string
{
    return facilityList([
        ['Birnin Gwari', 'Damari', 1, 'Damari Primary Health Care Center'],
        ['Birnin Gwari', 'Damari', 2, 'Gwanda Primary Health Care Clinic'],
        ['Zaria', 'Tudun Wada', 3, 'Tudun Wada  Primary Health Care Centre '],
    ]);
}

beforeEach(function (): void {
    $this->seed(LgaSeeder::class);
});

it('imports every row with an assigned code, the given level and ownership, creating wards, audited with the file name', function (): void {
    $file = clientList();

    $this->artisan('edqa:facilities:import-list', ['path' => $file])
        ->expectsOutputToContain('+ KD-BGW-0001  Damari Primary Health Care Center (Birnin Gwari / Damari)')
        ->assertSuccessful();

    $facilities = Facility::query()->orderBy('code')->get();
    expect($facilities->pluck('code')->all())->toBe(['KD-BGW-0001', 'KD-BGW-0002', 'KD-ZAR-0001'])
        ->and($facilities->every(fn (Facility $f): bool => $f->level->value === 'primary' && $f->ownership->value === 'public' && $f->is_active))->toBeTrue()
        ->and(Facility::query()->where('code', 'KD-ZAR-0001')->sole()->name)->toBe('Tudun Wada Primary Health Care Centre')
        ->and(Ward::query()->count())->toBe(2);

    $reason = 'facility list import '.basename($file);
    expect(DB::table('activity_log')->where('event', 'facility_imported')->where('properties->reason', $reason)->count())->toBe(3)
        ->and(DB::table('activity_log')->where('event', 'ward_created')->where('properties->reason', $reason)->count())->toBe(2);
});

it('keeps every code on a later import, and numbers a new facility after the last one', function (): void {
    $this->artisan('edqa:facilities:import-list', ['path' => clientList()])->assertSuccessful();

    $this->artisan('edqa:facilities:import-list', ['path' => clientList()])
        ->expectsOutputToContain('Nothing to change')
        ->assertSuccessful();

    // A new facility listed first, and an existing name written in another case: codes hold.
    $this->artisan('edqa:facilities:import-list', ['path' => facilityList([
        ['Birnin Gwari', 'Damari', 1, 'Kakangi Primary Health Care Clinic'],
        ['Birnin Gwari', 'Damari', 2, 'damari primary health care center'],
        ['Birnin Gwari', 'Damari', 3, 'Gwanda Primary Health Care Clinic'],
        ['Zaria', 'Tudun Wada', 4, 'Tudun Wada Primary Health Care Centre'],
    ])])->assertSuccessful();

    expect(Facility::query()->where('name', 'Kakangi Primary Health Care Clinic')->sole()->code)->toBe('KD-BGW-0003')
        ->and(Facility::query()->where('code', 'KD-BGW-0001')->sole()->name)->toBe('damari primary health care center')
        ->and(Facility::query()->count())->toBe(4);
});

it('refuses the whole file for an unknown LGA, a blank ward or name, or a facility listed twice, writing nothing', function (): void {
    $this->artisan('edqa:facilities:import-list', ['path' => facilityList([
        ['Birnin Gwari', 'Damari', 1, 'Damari Primary Health Care Center'],
        ['Kaduna East', 'Barnawa', 2, 'Barnawa Clinic'],
        ['Zaria', '', 3, 'Kufena Clinic'],
        ['Zaria', 'Kufena', 4, ''],
        ['Birnin Gwari', 'Damari', 5, 'DAMARI Primary Health Care Center'],
    ])])
        ->expectsOutputToContain('Sheet1 line 4: the LGA "Kaduna East" is not one of the 23')
        ->expectsOutputToContain('Sheet1 line 5: no ward')
        ->expectsOutputToContain('Sheet1 line 6: no facility name')
        ->expectsOutputToContain('Sheet1 line 7: listed twice in Birnin Gwari (also line 3)')
        ->assertFailed();

    expect(Facility::query()->count())->toBe(0)
        ->and(Ward::query()->count())->toBe(0)
        ->and(DB::table('activity_log')->count())->toBe(0);
});

it('writes nothing on --dry-run', function (): void {
    $this->artisan('edqa:facilities:import-list', ['path' => clientList(), '--dry-run' => true])
        ->expectsOutputToContain('+ KD-BGW-0001')
        ->expectsOutputToContain('--dry-run')
        ->assertSuccessful();

    expect(Facility::query()->count())->toBe(0)
        ->and(DB::table('activity_log')->count())->toBe(0);
});

it('records another level or ownership when told to, and refuses one that is not allowed', function (): void {
    $this->artisan('edqa:facilities:import-list', ['path' => clientList(), '--level' => 'hospital'])->assertFailed();
    $this->artisan('edqa:facilities:import-list', ['path' => clientList(), '--ownership' => 'ngo'])->assertFailed();
    expect(Facility::query()->count())->toBe(0);

    $this->artisan('edqa:facilities:import-list', ['path' => clientList(), '--level' => 'secondary', '--ownership' => 'private'])->assertSuccessful();
    expect(Facility::query()->where('level', 'secondary')->where('ownership', 'private')->count())->toBe(3);
});

it('needs --force to replace the synthetic list outside local, then deactivates it, never deleting', function (): void {
    $lga = (int) Lga::query()->where('code', 'ZAR')->value('id');
    $ward = Ward::query()->create(['lga_id' => $lga, 'name' => 'Synthetic ward', 'code' => 'SYN-ZARIA-W01']);
    Facility::factory()->create(['code' => 'SYN-ZARIA-0001', 'ward_id' => $ward->id, 'lga_id' => $lga]);

    $this->artisan('edqa:facilities:import-list', ['path' => clientList()])
        ->expectsOutputToContain('--force')
        ->assertFailed();
    expect(Facility::query()->count())->toBe(1);

    $this->artisan('edqa:facilities:import-list', ['path' => clientList(), '--force' => true])
        ->expectsOutputToContain('- SYN-ZARIA-0001')
        ->assertSuccessful();

    expect(Facility::query()->where('code', 'SYN-ZARIA-0001')->sole()->is_active)->toBeFalse()
        ->and(Facility::query()->where('is_active', true)->count())->toBe(3);
});

it('refuses a workbook without the LGA, ward and facility columns', function (): void {
    $file = XlsxFixture::write(sys_get_temp_dir().'/wrong_'.uniqid().'.xlsx', ['Sheet1' => [['Name', 'Phone'], ['A', '1']]]);

    $this->artisan('edqa:facilities:import-list', ['path' => $file])
        ->expectsOutputToContain('no LGA column')
        ->assertFailed();
});
