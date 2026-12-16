<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\Flow;

/**
 * Part of an income moved to another tax year, recorded or changed.
 */
class SaveIncomeShiftRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // One of the user's own taxed incomes.
            'flow_id' => ['required', 'integer', $this->owned(Flow::class)->where('direction', 'income')->whereNotNull('taxation')],
            'from_year' => ['required', 'integer', 'between:2000,2100'],
            'to_year' => ['required', 'integer', 'between:2000,2100', 'different:from_year'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'flow_id.exists' => 'Pick one of your taxed incomes.',
            'to_year.different' => 'Pick a different year to move it to.',
        ];
    }
}
