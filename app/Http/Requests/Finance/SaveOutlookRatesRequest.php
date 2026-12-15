<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;

/**
 * One rate for every income, or for every expense, in an outlook.
 */
class SaveOutlookRatesRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'direction' => ['required', 'string', Rule::in(['income', 'expense'])],
            'annual_growth_rate' => ['required', 'numeric', 'between:-50,50'],
        ];
    }
}
