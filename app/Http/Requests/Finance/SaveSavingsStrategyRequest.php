<?php

namespace App\Http\Requests\Finance;

use Illuminate\Contracts\Validation\Validator;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\Finance\SavingsStrategy;

/**
 * A savings strategy and its steps, created or edited: the steps sent are
 * all it has.
 */
class SaveSavingsStrategyRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $profile = Profile::for($this->user());
        $lastMonth = ($profile->birth_year + $profile->life_expectancy).'-12';

        return [
            'name' => ['required', 'string', 'max:80'],
            'steps' => ['required', 'array', 'list', 'min:1', 'max:'.config('finance.savings_strategies.steps')],
            'steps.*.holding_id' => ['required', 'integer', $this->owned(Holding::class)->where('side', 'asset')],
            // One may have begun already: it is kept as time passes it.
            'steps.*.starts_on' => ['required', 'date_format:Y-m', 'after_or_equal:2000-01', "before_or_equal:{$lastMonth}"],
            'steps.*.ends_on' => ['nullable', 'date_format:Y-m', 'after_or_equal:steps.*.starts_on', "before_or_equal:{$lastMonth}"],
            'steps.*.monthly_amount' => ['required', 'numeric', 'min:0', 'max:999999'],
            'steps.*.employer_amount' => ['nullable', 'numeric', 'min:0', 'max:999999'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'steps.*.holding_id' => 'account',
            'steps.*.starts_on' => 'first month',
            'steps.*.ends_on' => 'last month',
            'steps.*.monthly_amount' => 'amount',
            'steps.*.employer_amount' => 'employer amount',
        ];
    }

    /**
     * Each account has to be one the plans invest in, with a balance of its
     * own, and can have only one step in any month.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->isMethod('post') && ! SavingsStrategy::hasRoomFor($this->user())) {
                $validator->errors()->add('name', 'You have as many savings strategies as can be kept. Remove one first.');
            }

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $steps = $this->input('steps');
            $accounts = Holding::query()->onlyOwnedBy($this->user())->with(['parent', 'children'])->findMany(array_column($steps, 'holding_id'))->keyBy('id');

            foreach ($steps as $index => $step) {
                $account = $accounts->get($step['holding_id']);

                if (! $account->is_investable || $account->children->isNotEmpty()) {
                    $validator->errors()->add("steps.{$index}.holding_id", 'Pick an investment or retirement account with a balance of its own.');
                }

                foreach (array_slice($steps, 0, $index) as $earlier) {
                    $isSameAccount = (int) $earlier['holding_id'] === (int) $step['holding_id'];

                    if ($isSameAccount && $step['starts_on'] <= ($earlier['ends_on'] ?? '9999-12') && $earlier['starts_on'] <= ($step['ends_on'] ?? '9999-12')) {
                        $validator->errors()->add("steps.{$index}.starts_on", "This overlaps another step for {$account->name}.");
                    }
                }
            }
        }];
    }

    /**
     * The steps as they are saved, each month as its first day.
     *
     * @return list<array<string, mixed>>
     */
    public function steps(): array
    {
        return array_map(fn (array $step): array => [
            ...$step,
            'starts_on' => "{$step['starts_on']}-01",
            'ends_on' => isset($step['ends_on']) ? "{$step['ends_on']}-01" : null,
        ], $this->validated('steps'));
    }
}
