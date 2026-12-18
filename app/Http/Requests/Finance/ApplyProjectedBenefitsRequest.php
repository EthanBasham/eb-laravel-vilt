<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\Outlook;

/**
 * What the projected benefits were worked out under, so the same figures
 * the page shows are the ones saved to the Retirement Strategizer.
 */
class ApplyProjectedBenefitsRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'outlook' => ['nullable', 'integer', $this->owned(Outlook::class)],
            'wage_growth' => ['nullable', 'numeric', 'between:-5,15'],
        ];
    }
}
