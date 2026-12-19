<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;

/**
 * A real estate strategy, created or edited: how it pays for what it buys,
 * and how many it stops at (blank: no limit). A cash strategy keeps no
 * down payment.
 */
class SaveRealEstateStrategyRequest extends FinanceRequest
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
            'financing' => ['required', 'string', Rule::in(array_keys(config('finance.real_estate_strategizer.financing')))],
            'down_percent' => ['nullable', 'required_if:financing,mortgage', 'numeric', 'between:0,100'],
            'max_properties' => ['nullable', 'integer', 'between:0,100'],
        ];
    }

    /**
     * The strategy's attributes, with no down payment kept on a cash one.
     *
     * @return array<string, mixed>
     */
    public function strategyAttributes(): array
    {
        $validated = $this->validated();

        return [...$validated, 'down_percent' => $validated['financing'] === 'cash' ? null : $validated['down_percent']];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'down_percent.required_if' => 'Say how much goes down on each purchase.',
        ];
    }
}
