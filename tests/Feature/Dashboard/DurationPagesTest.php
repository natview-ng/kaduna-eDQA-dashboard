<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ReportingFixture;
use Tests\Support\Rows;

// The Duration filter on the pages (D-102): Quarterly or Monthly, independent exercises, then one
// period. Numbers from ReportingFixture (Q1 and Q2 2026), plus May 2026, a monthly round in which
// F1 scores 50 / 60 / 70 (overall 60) and F4 100 throughout. Also the all-facilities overall on
// Monitor.

beforeEach(function (): void {
    $this->f = ReportingFixture::build();
    $this->admin = User::factory()->create();
    $may = Rows::round(['year' => 2026, 'quarter' => 2, 'cadence' => 'monthly', 'month' => 5, 'window_start' => '2026-05-01', 'window_end' => '2026-05-31']);
    foreach (['F1' => [50, 60, 70], 'F4' => [100, 100, 100]] as $name => [$a, $c, $v]) {
        $id = Rows::assessment(['round_id' => $may, 'facility_id' => $this->f->facilities[$name], 'started_at' => '2026-05-12 09:00:00+01', 'ended_at' => '2026-05-12 10:00:00+01']);
        DB::table('assessment_scores')->insert(collect(['availability' => $a, 'consistency' => $c, 'validity' => $v])->map(fn (int $score, string $dimension): array => [
            'assessment_id' => $id, 'dimension' => $dimension, 'month_slot' => 2, 'score' => $score, 'rule_version_id' => $this->f->v2, 'computed_at' => now(),
        ])->values()->all());
    }
});

it('opens a month on the monthly round alone', function (): void {
    $this->actingAs($this->admin)->get('/?cadence=monthly&year=2026&month=5')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.cadence', 'monthly')
            ->where('filters.month', 5)
            ->where('filters.quarter', null)
            ->where('hero.facilitiesVisited', 2)
            ->where('hero.overall.display', '80.0'));
});

it('opens Monthly on the latest monthly round when no month is chosen', function (): void {
    $this->actingAs($this->admin)->get('/?cadence=monthly')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('filters.month', 5)->where('filters.year', 2026));
});

it('keeps the quarter clear of the monthly round', function (): void {
    $this->actingAs($this->admin)->get('/?year=2026&quarter=2')
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.cadence', 'quarterly')
            ->where('hero.facilitiesVisited', 7)
            ->where('hero.overall.display', '78.7'));
});

it('lists every round with its month, quarterly rounds with none, for the Duration selects', function (): void {
    $this->actingAs($this->admin)->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('filterOptions.rounds', [
            ['year' => 2026, 'quarter' => 2, 'month' => null],
            ['year' => 2026, 'quarter' => 2, 'month' => 5],
            ['year' => 2026, 'quarter' => 1, 'month' => null],
        ]));
});

it('has no month-by-month breakdown on Home, and draws the trend over the chosen cadence', function (string $query, array $labels): void {
    $this->actingAs($this->admin)->get("/{$query}")
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload
            ->missing('months')
            ->where('trend.points', fn ($points): bool => collect($points)->pluck('label')->all() === $labels)));
})->with([
    'quarterly' => ['?year=2026&quarter=2', ['Q1 2026', 'Q2 2026']],
    'monthly' => ['?cadence=monthly', ['May 2026']],
]);

it('gives Visuals every round of the chosen cadence, with its three dimensions and overall', function (): void {
    $this->actingAs($this->admin)->get('/visuals?year=2026&quarter=2')
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload
            ->missing('monthSlots')
            ->has('series', 2)
            ->where('series.1.label', 'Q2 2026')
            ->where('series.1.availability.display', '75.0')
            ->where('series.1.overall.display', '78.7')));

    $this->actingAs($this->admin)->get('/visuals?cadence=monthly')
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload
            ->has('series', 1)
            ->where('series.0.label', 'May 2026')
            ->where('series.0.overall.display', '80.0')));
});

it('shows Monitor an overall for all facilities, public and private together, narrowed by the Owner filter', function (string $query, int $facilities, string $overall): void {
    $this->actingAs($this->admin)->get("/monitor?year=2026&quarter=2{$query}")
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload
            ->where('overall.summary.facilitiesVisited', $facilities)
            ->where('overall.summary.overall.display', $overall)
            ->has('overall.dimensions.availability')));
})->with([
    'public and private' => ['', 7, '78.7'],
    'private only' => ['&owner=private', 2, '79.0'], // F2 70, F6 88
]);
