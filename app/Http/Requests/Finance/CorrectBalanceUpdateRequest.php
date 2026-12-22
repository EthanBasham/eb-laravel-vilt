<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;
use App\Models\Finance\BalanceUpdate;

/**
 * Corrects a kept balance update: a new figure for any of its lines, sent as
 * a list of `{ id, balance }`. A line is named by its own id, not its
 * holding's, so the line of an account deleted since can be corrected too;
 * each has to be one of this update's.
 */
class CorrectBalanceUpdateRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var BalanceUpdate $update */
        $update = $this->route('balanceUpdate');

        return [
            'lines' => ['required', 'array', 'max:500'],
            'lines.*.id' => ['required', 'integer', 'distinct', Rule::exists('fin_balance_update_lines', 'id')->where('balance_update_id', $update->id)],
            'lines.*.balance' => ['required', 'numeric', 'min:0', 'max:999999999999'],
        ];
    }

    /**
     * The corrected figures, by line id.
     *
     * @return array<int, float>
     */
    public function balances(): array
    {
        return collect($this->validated('lines'))
            ->mapWithKeys(fn (array $row): array => [(int) $row['id'] => (float) $row['balance']])
            ->all();
    }
}
