<?php

namespace App\Http\Requests\Finance;

use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;
use App\Models\Finance\Flow;

/**
 * The next term of an expense's history: a new price, a move to another
 * frequency, or a restart after it was stopped. Everything a flow takes,
 * from the day it starts, which comes after the latest term's start; and,
 * for a change recorded after the fact, what the expense cost until then.
 * See Flow::continueWith().
 */
class ContinueExpenseRequest extends SaveFlowRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'direction' => ['required', 'string', 'in:expense'],
            'starts_on' => ['required', 'date'],
            'previous_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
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
            ...parent::after(),
            function (Validator $validator): void {
                $latest = $this->latestTerm();

                if ($validator->errors()->has('starts_on') || $latest?->starts_on === null) {
                    return;
                }

                if ($this->date('starts_on')->lte($latest->starts_on)) {
                    $validator->errors()->add('starts_on', 'Start after the latest term, which began '.$latest->starts_on->format('M j, Y').'.');
                }
            },
        ];
    }

    /** The term the new one follows: the last of the expense's history. */
    public function latestTerm(): ?Flow
    {
        return $this->route('expense')?->terms()->last();
    }

    /**
     * The new term's columns.
     *
     * @return array<string, mixed>
     */
    public function flowAttributes(): array
    {
        return Arr::except(parent::flowAttributes(), ['previous_amount']);
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'starts_on.required' => 'Pick the day it starts.',
            'direction.in' => 'Only an expense keeps a history of terms.',
        ];
    }
}
