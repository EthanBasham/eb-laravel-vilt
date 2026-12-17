<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Validator;
use App\Models\Finance\Holding;
use App\Models\Finance\Refinance;

/**
 * A loan's refinance, recorded or changed: what the loan was before, what
 * the refinance did, and — for the loan's latest — the new rate, payment,
 * escrow and balance, which become the loan's own.
 */
class SaveRefinanceRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'closed_on' => ['required', 'date', 'before_or_equal:today'],
            'first_payment_on' => ['required', 'date', 'after:closed_on'],
            'old_rate' => ['required', 'numeric', 'between:0,100'],
            'old_payment' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'payoff_amount' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'new_amount' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'term_months' => ['nullable', 'integer', 'between:1,600'],
            'cash_out' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'cash_out_rental_percent' => ['nullable', 'numeric', 'between:0,100'],
            'loan_costs' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'account_id' => ['nullable', 'integer', $this->owned(Holding::class)->where('side', 'asset')],
            'notes' => ['nullable', 'string', 'max:2000'],

            'new_rate' => ['nullable', 'numeric', 'between:0,100'],
            'new_payment' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            // Paid on top of it from the first payment; left out, the loan's
            // escrow stays as it is.
            'new_escrow' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            // What is owed on it today.
            'new_balance' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
        ];
    }

    /**
     * A loan has one refinance a day; points and loan costs are spread over
     * a term, so they need one.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $refinance = $this->route('refinance');
            $loan = $refinance?->holding ?? $this->route('holding');
            $loanId = $loan?->id;

            if ($loan?->closed_on?->gte($this->date('closed_on'))) {
                $validator->errors()->add('closed_on', 'A refinance closes after the loan itself did, on '.$loan->closed_on->format('M j, Y').'.');
            }

            $taken = Refinance::query()->where('holding_id', $loanId)->whereDate('closed_on', $this->date('closed_on'))
                ->when($refinance, fn ($query) => $query->whereKeyNot($refinance->id))->exists();

            if ($taken) {
                $validator->errors()->add('closed_on', 'This loan already has a refinance closing that day.');
            }

            if ((float) $this->input('loan_costs') > 0 && ! $this->filled('term_months')) {
                $validator->errors()->add('term_months', 'Give the new loan\'s term: points and loan costs are deducted over it.');
            }
        }];
    }

    /**
     * The refinance's own columns.
     *
     * @return array<string, mixed>
     */
    public function refinanceAttributes(): array
    {
        return [
            ...collect($this->validated())->except(['new_rate', 'new_payment', 'new_escrow', 'new_balance'])->all(),
            'cash_out' => (float) ($this->validated('cash_out') ?? 0),
            'cash_out_rental_percent' => (float) ($this->validated('cash_out_rental_percent') ?? 100),
            'loan_costs' => (float) ($this->validated('loan_costs') ?? 0),
        ];
    }
}
