<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;
use App\Models\Finance\CardOffer;

/**
 * A credit card's welcome bonus or intro APR, created or edited.
 */
class SaveCardOfferRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(CardOffer::KINDS)],
            'bonus' => ['nullable', 'required_if:kind,welcome_bonus', 'numeric', 'gt:0', 'max:9999999'],
            'spend' => ['nullable', 'required_if:kind,welcome_bonus', 'numeric', 'gt:0', 'max:9999999'],
            'rate' => ['nullable', 'required_if:kind,intro_apr', 'numeric', 'between:0,100'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after:starts_on'],
        ];
    }

    /**
     * The validated input as the columns to write: each kind keeps only its
     * own figures.
     *
     * @return array<string, mixed>
     */
    public function offerAttributes(): array
    {
        $validated = $this->validated();
        $isBonus = $validated['kind'] === 'welcome_bonus';

        return [
            ...$validated,
            'bonus' => $isBonus ? $validated['bonus'] : null,
            'spend' => $isBonus ? $validated['spend'] : null,
            'rate' => $isBonus ? null : $validated['rate'],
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
            'bonus.required_if' => 'Say what the bonus is worth.',
            'spend.required_if' => 'Say how much has to be spent.',
            'rate.required_if' => 'Say what the intro rate is.',
            'ends_on.after' => 'It has to end after it starts.',
        ];
    }
}
