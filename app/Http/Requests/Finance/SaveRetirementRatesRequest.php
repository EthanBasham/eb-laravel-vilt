<?php

namespace App\Http\Requests\Finance;

/**
 * A retirement tab's own inflation and growth, which every strategy on it is
 * run under. Either may be blank: see ConversionBoard's inflationRate() and
 * growthRate(), and WithdrawalBoard::simulate(), for what a blank follows.
 */
class SaveRetirementRatesRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'inflation_rate' => ['nullable', 'numeric', 'between:-5,15'],
            'growth_rate' => ['nullable', 'numeric', 'between:-10,20'],
        ];
    }
}
