<?php

namespace App\Http\Requests\Finance;

use Illuminate\Validation\Rule;

/**
 * A real estate strategy, created or edited: how it pays for what it buys,
 * how many it stops at (blank: no limit), whether it borrows against what
 * it owns, and when it exchanges a rental. A setting that belongs to a
 * choice not made is not kept.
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
            'equity_source' => ['nullable', 'string', Rule::in(array_keys(config('finance.real_estate_strategizer.equity_sources')))],
            'equity_max_ltv' => ['nullable', 'required_if:equity_source,refinance,second', 'numeric', 'between:1,100'],
            'exchange_trigger' => ['nullable', 'string', Rule::in(array_keys(config('finance.real_estate_strategizer.exchange_triggers')))],
            'exchange_return' => ['nullable', 'required_if:exchange_trigger,return', 'numeric', 'between:0,100'],
            'exchange_hold_years' => ['nullable', 'required_if:exchange_trigger,return', 'integer', 'between:1,40'],
            'exchange_year' => ['nullable', 'required_if:exchange_trigger,year', 'integer', 'between:'.now()->year.','.(now()->year + 40)],
            'exchange_into' => ['nullable', 'required_if:exchange_trigger,return,year', 'string', Rule::in(array_keys(config('finance.real_estate_strategizer.exchange_targets')))],
        ];
    }

    /**
     * The strategy's attributes, with nothing kept that its choices don't use.
     *
     * @return array<string, mixed>
     */
    public function strategyAttributes(): array
    {
        $validated = $this->validated();

        $equity = $validated['equity_source'] ?? 'none';
        $trigger = $validated['exchange_trigger'] ?? 'none';

        return [
            ...$validated,
            'down_percent' => $validated['financing'] === 'cash' ? null : $validated['down_percent'],
            'equity_source' => $equity,
            'equity_max_ltv' => $equity === 'none' ? null : $validated['equity_max_ltv'],
            'exchange_trigger' => $trigger,
            'exchange_return' => $trigger === 'return' ? $validated['exchange_return'] : null,
            'exchange_hold_years' => $trigger === 'return' ? $validated['exchange_hold_years'] : null,
            'exchange_year' => $trigger === 'year' ? $validated['exchange_year'] : null,
            'exchange_into' => $trigger === 'none' ? null : $validated['exchange_into'],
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
            'down_percent.required_if' => 'Say how much goes down on each purchase.',
            'equity_max_ltv.required_if' => 'Say how much of its value a property can owe.',
            'exchange_return.required_if' => 'Say what return on equity is too low to keep.',
            'exchange_hold_years.required_if' => 'Say how long each is held first.',
            'exchange_year.required_if' => 'Say which year to exchange in.',
            'exchange_into.required_if' => 'Say what to exchange into.',
        ];
    }
}
