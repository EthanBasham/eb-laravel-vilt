<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Models\Finance\BankTransaction;

/**
 * A one-time expense made from a charge nothing planned was for. Its amount,
 * day and account are the charge's.
 */
class SaveTransactionExpenseRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $categories = collect(config('finance.flow_categories.expense'))->reject(fn (array $category): bool => $category['itemized'] ?? false);

        return [
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', Rule::in($categories->keys())],
            'is_essential' => ['required', 'boolean'],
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

                if ($transaction instanceof BankTransaction && ! $transaction->is_open_charge) {
                    $validator->errors()->add('name', 'Only a posted charge still up for review can be made an expense.');
                }
            },
        ];
    }
}
