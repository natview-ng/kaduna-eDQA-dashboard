<?php

declare(strict_types=1);

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ReportingFixture;

// Visuals (ARCHITECTURE.md §9.2.5): every round of the Duration's cadence (D-102), the LGA
// rankings, and the Overall / Public / Private view. Figures are ReportingFixture's.

beforeEach(function (): void {
    $this->f = ReportingFixture::build();
    $this->admin = User::factory()->create();
});

/** Every prop after the deferred ones load. */
function visualsFor(object $test, string $query = ''): array
{
    $result = null;
    $test->actingAs($test->admin)->get("/visuals{$query}")
        ->assertOk()
        ->assertInertia(function (Assert $page) use (&$result): void {
            $page->component('dashboard/visuals')
                ->has('ownerView')
                ->missing('series'); // deferred: numbers and skeletons paint first
            $initial = $page->toArray()['props'];
            // The deferred reload returns only the deferred props: merge them over the first load.
            $page->loadDeferredProps(function (Assert $reload) use (&$result, $initial): void {
                $result = [...$initial, ...$reload->toArray()['props']];
            });
        });

    return $result;
}

it('gives every quarterly round its three dimensions and overall, and no month breakdown', function (): void {
    $props = visualsFor($this, '?year=2026&quarter=2');

    expect(array_column($props['series'], 'label'))->toBe(['Q1 2026', 'Q2 2026'])
        ->and($props['series'][1]['availability']['value'])->toEqualWithDelta(525 / 7, 1e-6)
        ->and($props['series'][1]['overall']['display'])->toBe('78.7')
        ->and($props)->not->toHaveKey('monthSlots');
});

it('narrows both blocks to one owner type with owner_view, independent of the owner filter', function (): void {
    $props = visualsFor($this, '?year=2026&quarter=2&owner_view=private');

    // F2 (60, 50, 100) and F6 (77, 88, 99): availability 68.5.
    expect($props['ownerView'])->toBe(['value' => 'private', 'locked' => null])
        ->and($props['series'][1]['availability']['display'])->toBe('68.5')
        ->and(array_column(array_filter($props['lgas'], fn (array $l): bool => $l['facilities'] > 0), 'code'))->toBe(['AAA', 'CCC'])
        ->and($props['filters']['owner'])->toBeNull();
});

it('locks the view to the owner filter when one is set, whatever owner_view asks', function (): void {
    $props = visualsFor($this, '?year=2026&quarter=2&owner=public&owner_view=private');

    expect($props['ownerView'])->toBe(['value' => 'public', 'locked' => 'public'])
        ->and($props['series'][1]['availability']['display'])->toBe('77.6'); // F1 F3 F4 F5 F7: 388 / 5
});

it('reads anything else in owner_view as Overall', function (string $value): void {
    expect(visualsFor($this, "?year=2026&quarter=2&owner_view={$value}")['ownerView'])->toBe(['value' => 'all', 'locked' => null]);
})->with(['all', 'everyone', 'PUBLIC%27--']);
