<?php

namespace App\Http\Requests\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\TransactionMatchLine;

/**
 * What one flow actually came to in one month. A null amount clears it.
 * Not for a month whose figure comes from approved bank transactions.
 */
class SaveActualRequest extends FinanceRequest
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
            'amount' => ['present', 'nullable', 'numeric', 'min:0', 'max:999999999'],
        ];
    }

    /**
     * A month made up of approved bank transactions takes its figure from
     * them alone: it changes on Transactions.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $flow = $this->route('flow');

                if ($validator->errors()->isNotEmpty() || ! $flow instanceof Flow) {
                    return;
                }

                $isFromTransactions = BankTransaction::query()->where('flow_id', $flow->id)->where('status', 'approved')->whereNull('removed_at')->onlyIn($this->month())->exists()
                    || TransactionMatchLine::query()->where('flow_id', $flow->id)->onlyApprovedIn($this->month())->exists();

                if ($isFromTransactions) {
                    $validator->errors()->add('amount', "This month's figure is the total of its approved bank transactions: change them on Transactions.");
                }
            },
        ];
    }

    /** The month being recorded, as the first of it. */
    public function month(): Carbon
    {
        return Carbon::createFromFormat('!Y-m', $this->validated('month'));
    }
}
