<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Validator;
use App\Models\Finance\Flow;

/**
 * The day an expense stops: the end of the latest term of its history, on
 * or after the day that term began.
 */
class StopExpenseRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ends_on' => ['required', 'date'],
        ];
    }

    /**
     * The rules that need the expense's history to judge.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $latest = $this->latestTerm();

                if ($validator->errors()->has('ends_on') || $latest?->starts_on === null) {
                    return;
                }

                if ($this->date('ends_on')->lt($latest->starts_on)) {
                    $validator->errors()->add('ends_on', 'Its latest term begins '.$latest->starts_on->format('M j, Y').'. Stop it on or after that day, or remove that term.');
                }
            },
        ];
    }

    /** The term that stops: the last of the expense's history. */
    public function latestTerm(): ?Flow
    {
        return $this->route('expense')?->terms()->last();
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ends_on.required' => 'Pick the day it stops.',
        ];
    }
}
