<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/**
 * The same in every environment (D-106): the 23 LGAs, scoring rule version 1, the configured
 * sources, and the facility master list with its form references (edqa:reference:sync, from
 * database/data). No synthetic facilities, rounds or demo assessments: rounds come from
 * administrators and assessments from ODK Central and KoboToolbox. No accounts are seeded:
 * administrators are created by `edqa:admin:create`.
 *
 * The synthetic and demo seeders (WardSeeder, FacilitySeeder, RoundSeeder, DemoAssessmentSeeder,
 * DemoScoringSeeder) are kept for tests and performance runs that call them by name; nothing
 * runs them by default.
 */
final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([LgaSeeder::class, ScoringRuleVersionSeeder::class, SubmissionSourceSeeder::class]);

        Artisan::call('edqa:reference:sync', ['--no-interaction' => true]);
    }
}
