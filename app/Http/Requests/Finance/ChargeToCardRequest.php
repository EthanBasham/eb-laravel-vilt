<?php

namespace App\Http\Requests\Finance;

use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Validator;
use App\Models\Finance\Flow;

/**
 * An expense to charge to a credit card: one of the user's own that carries
 * an amount itself, so not a household expense holding items, nor an escrow,
 * which is paid with its loan.
 */
class ChargeToCardRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'flow_id' => ['required', 'integer', $this->owned(Flow::class)->where('direction', 'expense')->where(fn (Builder $query) => $query->where('is_escrow', false))],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     *
     * @return list<callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && Flow::query()->findOrFail($this->input('flow_id'))->is_compound) {
                    $validator->errors()->add('flow_id', 'Charge its items to the card one at a time.');
                }
            },
        ];
    }
}
