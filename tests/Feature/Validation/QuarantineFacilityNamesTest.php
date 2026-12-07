<?php

declare(strict_types=1);

use App\Domain\Facility\Models\Facility;
use App\Domain\Validation\Queries\QuarantineQuery;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rows;

it('names a facility from its master-list code or from a source reference mapped to it (D-72)', function (): void {
    $coded = Facility::factory()->create(['code' => 'KD-IGB-0005', 'name' => 'Gadan Gayan PHC']);
    $mapped = Facility::factory()->create(['name' => 'Damau PHC']);
    DB::table('facility_source_refs')->insert([
        'source_id' => Rows::sourceId('odk'), 'ref' => '3384_damau_primary_health_centre', 'facility_id' => $mapped->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $names = app(QuarantineQuery::class)->facilityNames([' kd-igb-0005 ', '3384_DAMAU_primary_health_centre', 'nowhere_phc', null]);

    expect($names)->toBe([
        'kd-igb-0005' => $coded->name,
        '3384_damau_primary_health_centre' => 'Damau PHC',
    ]);
});
