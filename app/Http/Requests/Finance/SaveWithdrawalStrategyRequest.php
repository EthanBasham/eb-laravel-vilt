<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use App\Models\Finance\SocialSecurityStrategy;

/**
 * A withdrawal strategy, created or edited. A blank retirement age or
 * claiming strategy is as entered: the profile's age, the income's benefit.
 */
class SaveWithdrawalStrategyRequest extends FinanceRequest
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
            'kind' => ['required', 'string', Rule::in(array_keys(config('finance.withdrawal_strategies')))],
            // Only one of the user's own outlooks can be built on.
            'outlook_id' => ['nullable', 'integer', $this->owned(Outlook::class)],
            // Null fills whichever bracket the year's income is already in.
            'fill_rate' => ['nullable', 'numeric', Rule::in(config('finance.conversion_fill_rates'))],
            'spending_rule' => ['required', 'string', Rule::in(array_keys(config('finance.spending_rules')))],
            // A year's withdrawal in today's dollars, or as a share of the
            // balance, by the rule. The projection rule reads neither.
            'spending_amount' => ['nullable', 'required_if:spending_rule,fixed', 'numeric', 'min:0', 'max:999999999'],
            'spending_percent' => ['nullable', 'required_if:spending_rule,percent', 'numeric', 'between:0,100'],
            // To try, in this strategy's run alone. The plan needs a year after it.
            'retirement_age' => ['nullable', 'integer', 'min:30', 'max:'.min(90, Profile::for($this->user())->life_expectancy - 1)],
            'social_security_strategy_id' => ['nullable', 'integer', $this->owned(SocialSecurityStrategy::class)],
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
            'spending_amount.required_if' => 'Say how much to take each year.',
            'spending_percent.required_if' => 'Say what share of the balance to take each year.',
        ];
    }
}
