<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;

/**
 * What the Real Estate Strategizer judges its strategies on: one saved
 * choice, kept on the plan.
 */
class SaveRealEstateMetricRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'metric' => ['required', 'string', Rule::in(array_keys(config('finance.real_estate_strategizer.metrics')))],
        ];
    }
}
