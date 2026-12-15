<?php

namespace App\Http\Requests\Finance;

class SaveOutlookRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:200'],
            'inflation_rate' => ['required', 'numeric', 'between:-5,30'],
            'market_return_rate' => ['required', 'numeric', 'between:-50,50'],
        ];
    }
}
