<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\Flotilla;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Services\Finance\RealEstateStrategizerBoard;

/**
 * The Real Estate Strategizer's plan, saved whole: where every strategy
 * starts, the cash put towards it, the property it buys and the market.
 * A blank appreciation or rent growth follows the fleet and inflation; a null
 * `outlook_id` is as entered, and a null `flotilla_ids` means every rental.
 */
class SaveRealEstatePlanRequest extends FinanceRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $money = ['required', 'numeric', 'min:0', 'max:999999999'];
        $percent = ['required', 'numeric', 'between:0,100'];

        return [
            'outlook_id' => ['present', 'nullable', 'integer', $this->owned(Outlook::class)],
            'years' => ['required', 'integer', 'between:1,40'],
            'flotilla_ids' => ['present', 'nullable', 'array'],
            'flotilla_ids.*' => ['integer', $this->owned(Flotilla::class)->where('kind', 'real_estate')],
            'account_ids' => ['present', 'array'],
            'account_ids.*' => ['integer', $this->owned(Holding::class)->whereIn('type', RealEstateStrategizerBoard::ACCOUNT_TYPES)->whereNull('flotilla_id')],
            'starting_cash' => $money,
            'monthly_contribution' => $money,
            'cash_yield' => ['required', 'numeric', 'between:0,20'],
            'reserve_months' => ['required', 'integer', 'between:0,36'],
            'price' => ['required', 'numeric', 'min:1000', 'max:999999999'],
            'monthly_rent' => $money,
            'property_tax' => $money,
            'insurance' => $money,
            'monthly_hoa' => $money,
            'maintenance_percent' => ['required', 'numeric', 'between:0,20'],
            'management_percent' => ['required', 'numeric', 'between:0,50'],
            'vacancy_rate' => $percent,
            'closing_percent' => ['required', 'numeric', 'between:0,15'],
            'mortgage_rate' => ['required', 'numeric', 'between:0,25'],
            'term_years' => ['required', 'integer', 'between:1,40'],
            'refinance_percent' => ['required', 'numeric', 'between:0,15'],
            'second_rate' => ['required', 'numeric', 'between:0,25'],
            'second_term_years' => ['required', 'integer', 'between:1,40'],
            'minimum_dscr' => ['nullable', 'numeric', 'between:0.1,5'],
            'selling_percent' => ['required', 'numeric', 'between:0,15'],
            'appreciation' => ['nullable', 'numeric', 'between:-20,20'],
            'rent_growth' => ['nullable', 'numeric', 'between:-20,20'],
            'stress_appreciation' => ['required', 'numeric', 'between:0,20'],
            'stress_rates' => ['required', 'numeric', 'between:0,20'],
            'stress_rent' => $percent,
        ];
    }

    /**
     * The plan's attributes, ids as plain lists.
     *
     * @return array<string, mixed>
     */
    public function planAttributes(): array
    {
        $validated = $this->validated();

        return [
            ...$validated,
            'flotilla_ids' => $validated['flotilla_ids'] === null ? null : array_values(array_map('intval', $validated['flotilla_ids'])),
            'account_ids' => array_values(array_map('intval', $validated['account_ids'])),
        ];
    }
}
