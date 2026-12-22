<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Validator;
use App\Models\Finance\Flow;

/**
 * Other expenses to put into one's history as earlier or later terms of it.
 * Each has to be one of the user's own ordinary expenses (not one holding
 * items, nor a loan's escrow), and no two terms
 * may share a day: see Flow::overlaps().
 */
class JoinExpenseTermsRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'flow_ids' => ['required', 'array', 'min:1'],
            'flow_ids.*' => [
                'integer',
                'distinct',
                $this->owned(Flow::class)->where('direction', 'expense'),
            ],
        ];
    }

    /**
     * The rules that need the flows themselves to judge.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $expense = $this->route('expense');

                if ($validator->errors()->isNotEmpty() || $expense === null) {
                    return;
                }

                $joining = Flow::query()->whereKey($this->input('flow_ids'))->get()
                    ->flatMap(fn (Flow $flow): iterable => $flow->terms())
                    ->reject(fn (Flow $flow): bool => $flow->series_key === $expense->series_key)
                    ->unique('id')->values();

                if ($joining->contains(fn (Flow $flow): bool => $flow->is_itemized || $flow->is_escrow || $flow->children()->exists())) {
                    $validator->errors()->add('flow_ids', 'A household expense or a loan\'s escrow cannot be a term of another.');

                    return;
                }

                $terms = $expense->terms()->concat($joining);

                foreach ($terms as $index => $term) {
                    $clash = $terms->slice($index + 1)->first(fn (Flow $other): bool => $term->overlaps($other));

                    if ($clash !== null) {
                        $validator->errors()->add('flow_ids', "{$term->name} and {$clash->name} run at the same time. A term starts after the one before it ends.");

                        return;
                    }
                }
            },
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
            'flow_ids.required' => 'Pick at least one expense to add to its history.',
            'flow_ids.*.exists' => 'Only your own expenses can be added to its history.',
        ];
    }
}
