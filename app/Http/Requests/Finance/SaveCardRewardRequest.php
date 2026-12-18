<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;

/**
 * A credit card's bonus category, created or edited.
 */
class SaveCardRewardRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            // The expense category it pays on, if it matches one: lets the
            // card be suggested for expenses of that kind.
            'flow_category' => ['nullable', 'string', Rule::in(array_keys(config('finance.flow_categories.expense')))],
            'rate' => ['required', 'numeric', 'gt:0', 'max:100'],
            // A cap goes with the period it resets over.
            'cap_amount' => ['nullable', 'required_with:cap_period', 'numeric', 'gt:0', 'max:9999999999'],
            'cap_period' => ['nullable', 'required_with:cap_amount', 'string', Rule::in(array_keys(config('finance.card_reward_periods')))],
        ];
    }

    /**
     * The validated input as the columns to write.
     *
     * @return array<string, mixed>
     */
    public function rewardAttributes(): array
    {
        $validated = $this->validated();

        return [
            'name' => $validated['name'],
            'flow_category' => $validated['flow_category'] ?? null,
            'rate' => $validated['rate'],
            'cap_amount' => $validated['cap_amount'] ?? null,
            'cap_period' => isset($validated['cap_amount']) ? $validated['cap_period'] : null,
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
            'cap_amount.required_with' => 'A cap needs an amount.',
            'cap_period.required_with' => 'Say how often the cap resets.',
        ];
    }
}
