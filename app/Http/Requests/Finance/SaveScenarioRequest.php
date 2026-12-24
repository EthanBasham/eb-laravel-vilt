<?php

namespace App\Http\Requests\Finance;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\Finance\Scenario;

/**
 * A scenario, created or edited. Only what its kind asks for is checked or
 * kept (`finance.scenario_kinds`).
 */
class SaveScenarioRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $profile = Profile::for($this->user());
        $money = ['numeric', 'min:0', 'max:999999999'];
        $hasLoan = (float) $this->input('down_percent') < 100;
        $isJob = $this->input('kind') === 'job';

        return [
            'name' => ['required', 'string', 'max:80'],
            'kind' => ['required', Rule::in(array_keys(config('finance.scenario_kinds')))],
            'starts_on' => ['required', 'date_format:Y-m', 'after_or_equal:'.now()->format('Y-m'), 'before_or_equal:'.($profile->birth_year + $profile->life_expectancy).'-12'],
            ...array_intersect_key([
                'price' => ['required', ...$money, 'gt:0'],
                'down_percent' => ['required', 'numeric', 'between:0,100'],
                'loan_rate' => [Rule::requiredIf($hasLoan), 'nullable', 'numeric', 'between:0,40'],
                'loan_months' => [Rule::requiredIf($hasLoan), 'nullable', 'integer', 'between:1,600'],
                'value_growth_rate' => ['required', 'numeric', 'between:-50,30'],
                'upfront_cost' => ['nullable', ...$money],
                'monthly_cost' => ['nullable', ...$money],
                'months' => [$isJob ? 'required' : 'nullable', 'integer', 'between:1,900'],
                'replaces_flow_id' => ['nullable', 'integer', $this->owned(Flow::class)->where('direction', 'expense')],
                'lost_flow_id' => ['nullable', 'integer', $this->owned(Flow::class)->where('direction', 'income')],
                'interim_monthly_income' => ['nullable', ...$money],
                'pay_after_percent' => ['required', 'numeric', 'between:0,300'],
                'windfall_amount' => ['required', ...$money, 'gt:0'],
                'holding_id' => ['required', 'integer', $this->owned(Holding::class)->where('type', 'real_estate')],
                'selling_percent' => ['required', 'numeric', 'between:0,30'],
                'cost_basis' => ['nullable', ...$money],
                'is_own_home' => ['nullable', 'boolean'],
                'monthly_rent' => ['required', ...$money, 'gt:0'],
                'vacancy_percent' => ['nullable', 'numeric', 'between:0,100'],
                'windfall_taxation' => ['nullable', Rule::in(['income_only', 'capital_gains'])],
            ], array_flip($this->kindFields())),
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->isMethod('post') && ! Scenario::hasRoomFor($this->user())) {
                $validator->errors()->add('name', 'You have as many scenarios as can be kept. Remove one first.');
            }

            if ($this->input('kind') === 'other' && ! $this->input('upfront_cost') && ! $this->input('monthly_cost')) {
                $validator->errors()->add('upfront_cost', 'Give a one-time cost, a monthly one, or both.');
            }

            if (! in_array('holding_id', $this->kindFields(), true) || $validator->errors()->has('holding_id')) {
                return;
            }

            $property = Holding::query()->with('flotilla')->find($this->input('holding_id'));

            if ($this->input('cost_basis') === null && $property->flotilla?->cost_basis === null) {
                $validator->errors()->add('cost_basis', 'What it cost is not recorded, so give it here: tax is worked out from it.');
            }

            if ($this->input('kind') === 'rent_out' && $property->is_rented) {
                $validator->errors()->add('holding_id', 'It is rented out already.');
            }
        }];
    }

    /**
     * What to save: the kind's own fields, and null for every other kind's,
     * so that changing the kind leaves nothing of the old one behind.
     *
     * @return array<string, mixed>
     */
    public function scenarioAttributes(): array
    {
        $validated = $this->validated();
        $blank = array_fill_keys(array_unique(array_merge(...array_column(config('finance.scenario_kinds'), 'fields'))), null);
        $attributes = [...$blank, ...$validated, 'starts_on' => "{$validated['starts_on']}-01"];

        if ($attributes['down_percent'] !== null && (float) $attributes['down_percent'] >= 100) {
            $attributes['loan_rate'] = null;
            $attributes['loan_months'] = null;
        }

        return [...$attributes, 'loses_all_pay' => $attributes['kind'] === 'job' && $attributes['lost_flow_id'] === null];
    }

    /**
     * @return list<string>
     */
    private function kindFields(): array
    {
        $kind = $this->input('kind');

        return is_string($kind) ? config("finance.scenario_kinds.{$kind}.fields", []) : [];
    }
}
