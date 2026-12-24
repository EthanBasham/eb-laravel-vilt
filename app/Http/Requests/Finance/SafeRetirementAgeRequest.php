<?php

namespace App\Http\Requests\Finance;

/**
 * How many markets out of a hundred an Operation Plan has to last in.
 */
class SafeRetirementAgeRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'percent' => ['required', 'integer', 'between:50,99'],
        ];
    }
}
