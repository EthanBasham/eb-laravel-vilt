<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;

/**
 * A credit card's statement credit, created or edited.
 */
class SaveCardCreditRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            // What is really used of it, each period.
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'period' => ['required', 'string', Rule::in(array_keys(config('finance.card_reward_periods')))],
        ];
    }
}
