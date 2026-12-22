<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Validator;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Profile;
use App\Services\Finance\BillChecker;

/**
 * A bill whose price changed, as a charge shows: the expense it is for, which
 * has a price of its own, was due that month, and is the latest of its history.
 */
class RecordPriceRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'flow_id' => ['required', 'integer', $this->owned(Flow::class)->where('direction', 'expense')],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $charge = $this->route('transaction');

                if ($validator->errors()->isNotEmpty() || ! $charge instanceof BankTransaction) {
                    return;
                }

                $bills = app(BillChecker::class);

                if (! $charge->is_spending || ! $charge->is_counted || $charge->is_pending || $charge->transaction_match_id !== null) {
                    $validator->errors()->add('flow_id', 'Only a posted charge that is all for one expense can set its price.');
                } elseif (! $bills->canChange($this->flow()) || $bills->newPriceFrom($this->flow(), $charge, Profile::for($this->user())->inflation_rate) === null) {
                    $validator->errors()->add('flow_id', "A new price for {$this->flow()->name} can't be recorded from this charge. Change it on its own page.");
                }
            },
        ];
    }

    public function flow(): Flow
    {
        return Flow::query()->with('children')->findOrFail($this->input('flow_id'));
    }
}
