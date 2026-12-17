<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Validator;

/**
 * A loan's escrow over time: each amount and the month it was first paid.
 */
class SaveEscrowRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'entries' => ['present', 'array', 'max:100'],
            // Blank is an amount paid since before anything is known.
            'entries.*.from' => ['nullable', 'date_format:Y-m'],
            'entries.*.amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ];
    }

    /**
     * One amount a month, the open-ended first one included.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $months = collect($this->input('entries'))->map(fn (array $entry): string => $entry['from'] ?? '');

            if ($months->unique()->count() < $months->count()) {
                $validator->errors()->add('entries', 'Give each month one amount, and leave only one start blank.');
            }
        }];
    }
}
