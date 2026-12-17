<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Validator;
use App\Models\Finance\Holding;

/**
 * One loan record: a refinance, new or changed, or the original loan. Only a
 * refinance has a payoff and cash out, and has to have its dates and amount.
 *
 * `balance` and `escrow` are not the record's: what is owed today and paid in
 * escrow from its first payment, taken for the latest refinance alone.
 */
class SaveLoanRecordRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $shared = [
            ...$this->loanRules(),
            'annual_rate' => ['required', 'numeric', 'between:0,100'],
            'payment' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'loan_costs' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];

        if (! $this->isRefinance()) {
            return $shared;
        }

        return [
            ...$shared,
            'closed_on' => ['required', 'date', 'before_or_equal:today'],
            'first_payment_on' => ['required', 'date', 'after:closed_on'],
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'payoff_amount' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'cash_out' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'cash_out_rental_percent' => ['nullable', 'numeric', 'between:0,100'],
            'account_id' => ['nullable', 'integer', $this->owned(Holding::class)->where('side', 'asset')],
            'balance' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'escrow' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ];
    }

    /**
     * The closing has to fit among the loan's others, and points and loan
     * costs are spread over a term, so they need one.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $record = $this->route('loanRecord');

            $this->validateClosing($validator, $record?->holding ?? $this->route('holding'), $record);

            if ((float) $this->input('loan_costs') > 0 && ! $this->filled('term_months')) {
                $validator->errors()->add('term_months', 'Give the loan\'s term: points and loan costs are deducted over it.');
            }
        }];
    }

    /**
     * The record's own columns.
     *
     * @return array<string, mixed>
     */
    public function recordAttributes(): array
    {
        $attributes = [
            ...collect($this->validated())->except(['balance', 'escrow'])->all(),
            'loan_costs' => (float) ($this->validated('loan_costs') ?? 0),
        ];

        if (! $this->isRefinance()) {
            return $attributes;
        }

        return [
            ...$attributes,
            'cash_out' => (float) ($this->validated('cash_out') ?? 0),
            'cash_out_rental_percent' => (float) ($this->validated('cash_out_rental_percent') ?? 100),
        ];
    }

    /** Whether it is a refinance: any record but a loan's first. */
    private function isRefinance(): bool
    {
        $record = $this->route('loanRecord');

        return $record === null || $record->previous() !== null;
    }
}
