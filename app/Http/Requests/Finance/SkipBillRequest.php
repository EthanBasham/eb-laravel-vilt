<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\Flow;

/**
 * A bill not to report as missing: in one month, or with no month, ever.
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
            'flow_id' => ['required', 'integer', $this->owned(Flow::class)->where('direction', 'expense')],
            'month' => ['present', 'nullable', 'date_format:Y-m'],
        ];
    }
}
