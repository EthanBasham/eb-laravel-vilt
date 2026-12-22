<?php

namespace App\Http\Requests\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;
use App\Models\Finance\BankTransaction;

/**
 * The month a charge counts in: the one it was charged in, the one before or
 * the one after. Not for a deposit, which is recorded nowhere.
 */
class CountInMonthRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'month' => ['required', 'date_format:Y-m'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $transaction = $this->route('transaction');

                if ($validator->errors()->isNotEmpty() || ! $transaction instanceof BankTransaction) {
                    return;
                }

                if (! $transaction->is_counted || $transaction->guessed_as === 'income') {
                    $validator->errors()->add('month', 'Only a charge that counts as spending has a month to count in.');
                } elseif (abs($transaction->on->copy()->startOfMonth()->diffInMonths($this->month())) > 1) {
                    $validator->errors()->add('month', 'It can count a month before or after it was charged, no further.');
                }
            },
        ];
    }

    /** The month chosen, as the first of it. */
    public function month(): Carbon
    {
        return Carbon::createFromFormat('!Y-m', $this->input('month'));
    }
}
