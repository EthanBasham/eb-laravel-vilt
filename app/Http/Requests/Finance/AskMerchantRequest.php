<?php

namespace App\Http\Requests\Finance;

/**
 * Whether the user decides each of a merchant's charges.
 */
class AskMerchantRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'asks' => ['required', 'boolean'],
        ];
    }
}
