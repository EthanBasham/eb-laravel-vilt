<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Outlook;

/**
 * One strategy, put in the Roth report on the outlooks named.
 */
class AddToReportRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'strategy_id' => ['required', 'integer', $this->owned(ConversionStrategy::class)],
            // Null is the income and expenses as entered.
            'outlooks' => ['required', 'array', 'min:1'],
            'outlooks.*' => ['nullable', 'integer', 'distinct', $this->owned(Outlook::class)],
        ];
    }
}
