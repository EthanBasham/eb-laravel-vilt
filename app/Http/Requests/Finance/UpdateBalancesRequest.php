<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Validator;
use App\Models\Finance\Holding;

/**
 * The quick balance update: a new balance for many holdings at once, sent as
 * a list of `{ id, balance }`.
 *
 * Only a holding that is worth its own balance can be given one. A compound
 * account is worth the accounts inside it, and an itemised one its
 * positions, so a balance sent for either would be stored and never read.
 */
class UpdateBalancesRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'balances' => ['required', 'array', 'max:500'],
            'balances.*.id' => ['required', 'integer', 'distinct', $this->owned(Holding::class)],
            'balances.*.balance' => ['required', 'numeric', 'min:0', 'max:999999999999'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $valuedByContents = Holding::query()
                    ->whereKey(collect($this->input('balances'))->pluck('id'))
                    ->where(fn ($query) => $query->has('children')->orHas('positions'))
                    ->get()
                    ->pluck('name');

                if ($valuedByContents->isNotEmpty()) {
                    $validator->errors()->add('balances', 'These are valued by what is inside them, not a balance of their own: '.$valuedByContents->join(', ').'.');
                }
            },
        ];
    }

    /**
     * The new balances, by holding id.
     *
     * @return array<int, float>
     */
    public function balances(): array
    {
        return collect($this->validated('balances'))
            ->mapWithKeys(fn (array $row): array => [(int) $row['id'] => (float) $row['balance']])
            ->all();
    }
}
