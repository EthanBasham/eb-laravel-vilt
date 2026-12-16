<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\Holding;

/**
 * Month at a Glance's choices: the accounts its cash chart follows, and the
 * account the estimated tax payments come out of. Both are the user's own
 * assets.
 */
class SaveGlanceSettingsRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'account_ids' => ['present', 'array', 'max:20'],
            'account_ids.*' => ['integer', 'distinct', $this->owned(Holding::class)->where('side', 'asset')],
            'tax_payment_account_id' => ['nullable', 'integer', $this->owned(Holding::class)->where('side', 'asset')],
        ];
    }
}
