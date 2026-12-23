<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\Flow;
use App\Models\Finance\Holding;

/**
 * A bill, or a loan's payment, not to report as missing: in one month, or with no month, ever.
 */
class SkipBillRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'flow_id' => ['required_without:holding_id', 'nullable', 'integer', $this->owned(Flow::class)->where('direction', 'expense')],
            'holding_id' => ['nullable', 'prohibits:flow_id', 'integer', $this->owned(Holding::class)->where('side', 'liability')],
            'month' => ['present', 'nullable', 'date_format:Y-m'],
        ];
    }
}
