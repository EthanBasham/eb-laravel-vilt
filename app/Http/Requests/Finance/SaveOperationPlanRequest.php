<?php

namespace App\Http\Requests\Finance;

use Illuminate\Contracts\Validation\Validator;
use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use App\Models\Finance\RealEstateStrategy;
use App\Models\Finance\SavingsStrategy;
use App\Models\Finance\SocialSecurityStrategy;
use App\Models\Finance\WithdrawalStrategy;

/**
 * An Operation Plan, created or edited. Only a name is needed: whatever is
 * left blank is as entered.
 */
class SaveOperationPlanRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'outlook_id' => ['nullable', 'integer', $this->owned(Outlook::class)],
            // The plan needs a year after it.
            'retirement_age' => ['nullable', 'integer', 'min:30', 'max:'.min(90, Profile::for($this->user())->life_expectancy - 1)],
            'health_premium' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'social_security_strategy_id' => ['nullable', 'integer', $this->owned(SocialSecurityStrategy::class)],
            'withdrawal_strategy_id' => ['nullable', 'integer', $this->owned(WithdrawalStrategy::class)],
            'conversion_strategy_id' => ['nullable', 'integer', $this->owned(ConversionStrategy::class)],
            'savings_strategy_id' => ['nullable', 'integer', $this->owned(SavingsStrategy::class)],
            'real_estate_strategy_id' => ['nullable', 'integer', $this->owned(RealEstateStrategy::class)],
            'purchase_cushion' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->isMethod('post') && ! OperationPlan::hasRoomFor($this->user())) {
                $validator->errors()->add('name', 'You have as many plans as can be compared. Remove one first.');
            }
        }];
    }
}
