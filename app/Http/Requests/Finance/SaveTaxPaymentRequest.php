<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;

/**
 * An estimated tax payment, recorded or changed.
 */
class SaveTaxPaymentRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tax_year' => ['required', 'integer', 'between:2000,2100'],
            'quarter' => ['nullable', 'integer', Rule::in(array_keys(config('finance.estimated_tax_due')))],
            'jurisdiction' => ['required', 'string', Rule::in(array_keys(config('finance.tax_payment_jurisdictions')))],
            'paid_on' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
