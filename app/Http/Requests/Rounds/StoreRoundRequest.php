<?php

declare(strict_types=1);

namespace App\Http\Requests\Rounds;

use App\Domain\Round\Enums\RoundCadence;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "Create a round": a quarterly round (year and quarter), or a monthly round (year and month,
 * D-102). The cadence defaults to quarterly, so the original request shape still works.
 */
final class StoreRoundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'cadence' => ['nullable', Rule::enum(RoundCadence::class)],
            'year' => ['required', 'integer', 'between:2000,2100'],
            'quarter' => ['exclude_if:cadence,monthly', 'required', 'integer', 'between:1,4'],
            'month' => ['exclude_unless:cadence,monthly', 'required', 'integer', 'between:1,12'],
            'window_start' => ['required', 'date_format:Y-m-d'],
            'window_end' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function isMonthly(): bool
    {
        return $this->input('cadence') === RoundCadence::Monthly->value;
    }
}
