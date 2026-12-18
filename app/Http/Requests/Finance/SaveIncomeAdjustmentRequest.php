<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\Flow;

/**
 * A change in what an income pays — a raise, a rent increase, hours cut for
 * a while — recorded or changed.
 */
class SaveIncomeAdjustmentRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $buckets = collect(config('finance.flow_categories.income'))->filter(fn (array $category): bool => $category['itemized'] ?? false)->keys()->all();

        return [
            // One of the user's own recurring incomes, as for a deferral.
            'flow_id' => ['required', 'integer', $this->owned(Flow::class)->where('direction', 'income')->whereNot('frequency', 'once')->whereNotIn('category', $buckets)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            // Before is divided by, so never nothing; after can be nothing
            // only for a while — a lasting cut to nothing is the income ending.
            'previous_amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'amount' => ['required', 'numeric', 'max:999999999', $this->filled('ends_on') ? 'min:0' : 'gt:0', 'different:previous_amount'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * What is saved.
     *
     * @return array{starts_on: string, ends_on: string|null, previous_amount: float, amount: float, notes: string|null}
     */
    public function adjustmentAttributes(): array
    {
        return [
            'starts_on' => $this->input('starts_on'),
            'ends_on' => $this->input('ends_on') ?: null,
            'previous_amount' => (float) $this->input('previous_amount'),
            'amount' => (float) $this->input('amount'),
            'notes' => $this->input('notes'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'flow_id.exists' => 'Pick one of your recurring incomes.',
            'ends_on.after_or_equal' => 'End on or after the day it starts.',
            'amount.gt' => 'A lasting change to nothing is the income ending: set its end date instead.',
            'amount.different' => 'The pay after should differ from the pay before.',
        ];
    }
}
