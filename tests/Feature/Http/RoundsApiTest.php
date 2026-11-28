<?php

declare(strict_types=1);

use App\Domain\Round\Models\Round;
use App\Domain\Scoring\Models\ScoringRuleVersion;
use App\Models\User;
use Database\Seeders\ScoringRuleVersionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(ScoringRuleVersionSeeder::class);
    $this->admin = User::factory()->create();
    $this->v1 = ScoringRuleVersion::query()->where('version', 1)->sole()->id;
});

it('refuses every rounds endpoint to an unauthenticated user', function (string $method, string $uri): void {
    $this->json($method, $uri)->assertUnauthorized();
})->with([
    ['GET', '/admin/api/rounds'],
    ['POST', '/admin/api/rounds'],
    ['PATCH', '/admin/api/rounds/1'],
    ['POST', '/admin/api/rounds/1/close'],
    ['POST', '/admin/api/rounds/1/reopen'],
]);

it('lists rounds, newest first, with status, window and pinned version', function (): void {
    Round::factory()->closed()->create(['year' => 2027, 'quarter' => 1]);
    Round::factory()->create(['year' => 2027, 'quarter' => 2]);

    $this->actingAs($this->admin)->getJson('/admin/api/rounds')
        ->assertOk()
        ->assertJsonPath('data.0.label', 'Q2 2027')
        ->assertJsonPath('data.0.status', 'open')
        ->assertJsonPath('data.0.window_start', '2027-04-01')
        ->assertJsonPath('data.0.rule_version_id', null)
        ->assertJsonPath('data.0.reads_rule_version_id', $this->v1)
        ->assertJsonPath('data.1.label', 'Q1 2027')
        ->assertJsonPath('data.1.status', 'closed')
        ->assertJsonPath('data.1.rule_version_id', $this->v1);
});

it('creates a round, returning any warning', function (): void {
    $this->actingAs($this->admin)
        ->postJson('/admin/api/rounds', ['year' => 2027, 'quarter' => 2, 'window_start' => '2027-04-01', 'window_end' => '2027-07-31'])
        ->assertCreated()
        ->assertJsonPath('data.label', 'Q2 2027')
        ->assertJsonPath('data.window_end', '2027-07-31')
        ->assertJsonPath('warnings.0.code', 'window_past_quarter_end');
});

it('validates the create request and refuses domain conflicts with 409', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/api/rounds', ['year' => 2027, 'quarter' => 5, 'window_start' => 'soon'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['quarter', 'window_start', 'window_end']);

    Round::factory()->create(['year' => 2027, 'quarter' => 2]);
    $this->actingAs($this->admin)
        ->postJson('/admin/api/rounds', ['year' => 2027, 'quarter' => 2, 'window_start' => '2027-04-01', 'window_end' => '2027-06-30'])
        ->assertConflict()
        ->assertJsonPath('code', 'round_exists');
});

it('moves a window with PATCH', function (): void {
    $round = Round::factory()->create(['year' => 2027, 'quarter' => 2]);

    $this->actingAs($this->admin)->patchJson("/admin/api/rounds/{$round->id}", ['window_start' => '2027-04-03', 'window_end' => '2027-06-30'])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->actingAs($this->admin)->patchJson("/admin/api/rounds/{$round->id}", ['window_start' => '2027-04-03', 'window_end' => '2027-06-30', 'reason' => 'Field teams started late'])
        ->assertOk()
        ->assertJsonPath('data.window_start', '2027-04-03')
        ->assertJsonPath('warnings', []);
});

it('closes and reopens through the API, with a reason required for both (step 4)', function (): void {
    $round = Round::factory()->create(['year' => 2027, 'quarter' => 2]);

    $this->actingAs($this->admin)->postJson("/admin/api/rounds/{$round->id}/close")
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->actingAs($this->admin)->postJson("/admin/api/rounds/{$round->id}/close", ['reason' => 'All returns are in for Q2'])
        ->assertOk()
        ->assertJsonPath('data.status', 'closed')
        ->assertJsonPath('data.rule_version_id', $this->v1);
    $this->actingAs($this->admin)->postJson("/admin/api/rounds/{$round->id}/close", ['reason' => 'All returns are in for Q2'])
        ->assertConflict()->assertJsonPath('code', 'already_closed');

    $this->actingAs($this->admin)->postJson("/admin/api/rounds/{$round->id}/reopen", ['reason' => 'short'])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->actingAs($this->admin)->postJson("/admin/api/rounds/{$round->id}/reopen", ['reason' => 'Late returns from two LGAs', 'rescore' => true])
        ->assertOk()
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.reopened_reason', 'Late returns from two LGAs')
        ->assertJsonPath('rescore.round_id', $round->id);

    expect(DB::table('activity_log')->where('subject_id', $round->id)->where('subject_type', $round->getMorphClass())->whereIn('event', ['closed', 'reopened'])->where('causer_id', $this->admin->id)->count())
        ->toBe(2);
});

it('answers 404 for an unknown round', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/api/rounds/999999/close', ['reason' => 'All returns are in for Q2'])->assertNotFound();
});

// ---- monthly rounds (D-102)

it('creates a monthly round for a month, named by the month', function (): void {
    $this->actingAs($this->admin)
        ->postJson('/admin/api/rounds', ['cadence' => 'monthly', 'year' => 2027, 'month' => 7, 'window_start' => '2027-07-01', 'window_end' => '2027-07-31'])
        ->assertCreated()
        ->assertJsonPath('data.label', 'July 2027')
        ->assertJsonPath('data.cadence', 'monthly')
        ->assertJsonPath('data.month', 7)
        ->assertJsonPath('data.quarter', 3);
});

it('needs a month for a monthly round and a quarter for a quarterly one', function (array $body, string $missing): void {
    $this->actingAs($this->admin)->postJson('/admin/api/rounds', [...$body, 'year' => 2027, 'window_start' => '2027-07-01', 'window_end' => '2027-07-31'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$missing]);
})->with([
    'monthly, no month' => [['cadence' => 'monthly'], 'month'],
    'monthly, month 13' => [['cadence' => 'monthly', 'month' => 13], 'month'],
    'quarterly, no quarter' => [['cadence' => 'quarterly'], 'quarter'],
    'unknown cadence' => [['cadence' => 'weekly', 'quarter' => 3], 'cadence'],
]);

it('lists a monthly round beside the quarter, newest first, with its cadence and month', function (): void {
    Round::factory()->create(['year' => 2027, 'quarter' => 3]);
    Round::factory()->monthly(7)->create(['year' => 2027]);
    Round::factory()->monthly(8)->create(['year' => 2027]);

    $this->actingAs($this->admin)->getJson('/admin/api/rounds')
        ->assertOk()
        ->assertJsonPath('data.0.label', 'Q3 2027')
        ->assertJsonPath('data.0.cadence', 'quarterly')
        ->assertJsonPath('data.1.label', 'August 2027')
        ->assertJsonPath('data.2.label', 'July 2027')
        ->assertJsonPath('data.2.month', 7);
});
