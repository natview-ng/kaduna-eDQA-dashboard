<?php

declare(strict_types=1);

use App\Domain\Round\Enums\RoundStatus;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rows;

it('accepts every RoundStatus the app defines', function (RoundStatus $status): void {
    expect(Rows::round(['status' => $status->value]))->toBeInt();
})->with(fn (): array => RoundStatus::cases());

it('accepts quarters 1 to 4', function (int $quarter): void {
    expect(Rows::round(['quarter' => $quarter]))->toBeInt();
})->with([1, 2, 3, 4]);

it('rejects a quarter outside 1 to 4', function (int $quarter): void {
    expectCheckViolation(fn () => Rows::round(['quarter' => $quarter]), 'quarter_valid');
})->with([0, 5, -1]);

it('rejects a window that ends before it starts', function (): void {
    expectCheckViolation(
        fn () => Rows::round(['window_start' => '2026-04-01', 'window_end' => '2026-03-31']),
        'window_ordered',
    );
});

it('accepts a one-day window', function (): void {
    expect(Rows::round(['window_start' => '2026-04-01', 'window_end' => '2026-04-01']))->toBeInt();
});

it('rejects a status other than open or closed', function (): void {
    // "Published" is not a separate state in v1 (ARCHITECTURE.md D-07).
    expectCheckViolation(fn () => Rows::round(['status' => 'published']), 'status_valid');
});

it('rejects a second round for the same year and quarter', function (): void {
    Rows::round(['year' => 2026, 'quarter' => 2]);

    expectUniqueViolation(fn () => Rows::round(['year' => 2026, 'quarter' => 2]), 'rounds_year_quarter_unique');
});

// ---- cadence (D-102): a quarterly round or a monthly round, independent exercises

it('makes an existing-style round quarterly, with no month', function (): void {
    $id = Rows::round();

    expect(DB::table('rounds')->where('id', $id)->first(['cadence', 'month']))
        ->toEqual((object) ['cadence' => 'quarterly', 'month' => null]);
});

it('accepts a monthly round for a month of its quarter', function (int $month, int $quarter): void {
    expect(Rows::round(['cadence' => 'monthly', 'month' => $month, 'quarter' => $quarter]))->toBeInt();
})->with([
    'January' => [1, 1],
    'April' => [4, 2],
    'September' => [9, 3],
    'December' => [12, 4],
]);

it('rejects a cadence other than quarterly or monthly', function (): void {
    expectCheckViolation(fn () => Rows::round(['cadence' => 'weekly']), 'rounds_cadence_valid');
});

it('rejects a monthly round without a month, a quarterly round with one, and a month outside its quarter', function (array $row): void {
    expectCheckViolation(fn () => Rows::round($row), 'rounds_cadence_month_valid');
})->with([
    'monthly, no month' => [['cadence' => 'monthly', 'month' => null]],
    'quarterly with a month' => [['cadence' => 'quarterly', 'month' => 2, 'quarter' => 1]],
    'month 13' => [['cadence' => 'monthly', 'month' => 13, 'quarter' => 4]],
    'April in Q1' => [['cadence' => 'monthly', 'month' => 4, 'quarter' => 1]],
]);

it('allows a quarterly round and its monthly rounds side by side', function (): void {
    Rows::round(['year' => 2030, 'quarter' => 3]);

    expect(Rows::round(['year' => 2030, 'quarter' => 3, 'cadence' => 'monthly', 'month' => 7]))->toBeInt()
        ->and(Rows::round(['year' => 2030, 'quarter' => 3, 'cadence' => 'monthly', 'month' => 8]))->toBeInt();
});

it('rejects a second monthly round for the same year and month', function (): void {
    Rows::round(['year' => 2030, 'quarter' => 3, 'cadence' => 'monthly', 'month' => 7]);

    expectUniqueViolation(fn () => Rows::round(['year' => 2030, 'quarter' => 3, 'cadence' => 'monthly', 'month' => 7]), 'rounds_monthly_year_month_unique');
});

it('keeps closed_by for a closed round only (step 4)', function (): void {
    $admin = Rows::user();
    expect(Rows::round(['year' => 2031, 'quarter' => 1, 'status' => 'closed', 'closed_by' => $admin]))->toBeInt();

    expectCheckViolation(fn () => Rows::round(['year' => 2031, 'quarter' => 2, 'status' => 'open', 'closed_by' => $admin]), 'closed_by_only_when_closed');
});
