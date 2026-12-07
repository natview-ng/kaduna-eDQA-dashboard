<?php

declare(strict_types=1);

use App\Domain\Reporting\Enums\ReportAudience;
use App\Domain\Reporting\Queries\FilterOptionsQuery;
use App\Domain\Round\Models\Round;
use Database\Seeders\LgaSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ReportingFixture;

// The filter bar offers only rounds with submissions, so the dashboard opens on the latest round
// that has figures. The fixture: 2026 Q1 closed (one facility), 2026 Q2 open (all seven).

beforeEach(function (): void {
    $this->f = ReportingFixture::build();
    config(['edqa.public.show_open_round' => true]);
    // The newest round, created from a form or by hand, with nothing in it yet.
    Round::factory()->create(['year' => 2026, 'quarter' => 3]);
});

it('never offers a round with no submissions', function (): void {
    expect(app(FilterOptionsQuery::class)->get(ReportAudience::Public)['rounds'])
        ->toBe([['year' => 2026, 'quarter' => 2, 'month' => null], ['year' => 2026, 'quarter' => 1, 'month' => null]]);
});

it('opens the dashboard on the latest round with submissions, not the newest round', function (): void {
    $this->seed(LgaSeeder::class);

    $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('filters.year', 2026)
        ->where('filters.quarter', 2)
        ->where('filterOptions.rounds.0', ['year' => 2026, 'quarter' => 2, 'month' => null]));
});

it('drops a round whose assessments are all withdrawn, at once (the list is not cached)', function (): void {
    $before = app(FilterOptionsQuery::class)->get(ReportAudience::Public)['rounds'];
    DB::table('assessments')->where('round_id', $this->f->q1)->update(['status' => 'withdrawn']);

    expect($before)->toHaveCount(2)
        ->and(app(FilterOptionsQuery::class)->get(ReportAudience::Public)['rounds'])->toBe([['year' => 2026, 'quarter' => 2, 'month' => null]]);
});
