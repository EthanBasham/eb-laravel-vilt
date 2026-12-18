<?php

namespace App\Http\Requests\Finance;

/**
 * Each person's monthly benefit at full retirement age. Saved on the
 * profile, since they are facts about the people, not about any one
 * strategy. Whether there is a spouse, and their dates, are set in Profile
 * & settings (SaveProfileRequest).
 */
class SaveSocialSecurityBenefitsRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ss_monthly_benefit' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'spouse_ss_monthly_benefit' => ['nullable', 'numeric', 'min:0', 'max:99999'],
        ];
    }
}
