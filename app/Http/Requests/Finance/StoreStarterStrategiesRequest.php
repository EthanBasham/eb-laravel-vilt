<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\Outlook;

/**
 * One conversion strategy of each kind, made in one go: for a single
 * outlook, or for every outlook the user has.
 */
class StoreStarterStrategiesRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // The outlook to build on. Null, or left out, is the income
            // and expenses as entered.
            'outlook_id' => ['nullable', 'integer', $this->owned(Outlook::class)],
            // One set for each saved outlook instead; `outlook_id` is
            // then not read.
            'every_outlook' => ['sometimes', 'boolean'],
        ];
    }
}
