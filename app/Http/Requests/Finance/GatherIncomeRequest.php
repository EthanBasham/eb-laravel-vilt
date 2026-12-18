<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\Flow;

/**
 * One-time incomes to move into a bucket. Each has to be one of the user's
 * own one-time incomes standing on its own: Flow::canJoinBucket().
 */
class GatherIncomeRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'flow_ids' => ['required', 'array', 'min:1'],
            'flow_ids.*' => [
                'integer',
                'distinct',
                $this->owned(Flow::class)->where('direction', 'income')->where('frequency', 'once')->whereNull('parent_id')->whereNull('percent_of_id'),
            ],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'flow_ids.required' => 'Pick at least one income to move in.',
            'flow_ids.*.exists' => 'Only one-time incomes standing on their own can go into a bucket.',
        ];
    }
}
