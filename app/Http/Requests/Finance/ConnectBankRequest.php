<?php

namespace App\Http\Requests\Finance;

/**
 * What Plaid's Link hands back once a bank is connected: a public token,
 * good for half an hour, to trade for the item's access token.
 */
class ConnectBankRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'public_token' => ['required', 'string', 'max:200'],
        ];
    }
}
