<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use Carbon\CarbonImmutable;

/**
 * What the real estate tools read from the fleet to carry a rental forward:
 * a flotilla's rent and costs month by month, its loans and depreciation,
 * and the household around it — the marginal rate its deductions save at,
 * the income the passive loss allowance phases out on, and the tax on a
 * sale. The Real Estate Projector and the Real Estate Strategizer both
 * read the fleet through here, so they always agree.
 *
 * Amounts are carried forward as entered where an amount has a yearly
 * change of its own (Fixed, or following inflation); a Static one — the
 * default for a new flow — is taken to rise with inflation, since thirty
 * years of flat property tax would flatter any rental. Escrow rises with
 * inflation as everywhere. Upkeep entered as a share of the property's
 * value follows the projected value.
 */
class RentalInputs
{
    public function __construct(
        private OutlookBoard $outlooks,
        private TaxCalculator $tax,
    ) {}

    /**
     * Everything a RentalUnit needs for a flotilla, from `$start` for
     * `$months` months.
     *
     * @return array{value: float, loans: list<array{balance: float, rate: float, payment: float, rental_share: float}>, rent: list<float>, costs: array<string, list<float>>, value_percents: array<string, float>, depreciation: array{basis: float, from: CarbonImmutable, years: float}|null}
     */
    public function forFlotilla(Flotilla $flotilla, CarbonImmutable $start, int $months, float $inflation, ?float $rentGrowth, float $vacancy): array
    {
        $rent = $this->rentSeries($flotilla, $start, $months, $inflation, $rentGrowth);

        return [
            'value' => $flotilla->asset->value,
            'loans' => $this->loans($flotilla),
            'rent' => $rent['total'],
            ...$this->costs($flotilla, $start, $months, $inflation, $rent['by_flow'], $vacancy),
            'depreciation' => $this->depreciation($flotilla),
        ];
    }

    /**
     * Its loans that are still owed, as they stand.
     *
     * @return list<array{balance: float, rate: float, payment: float, rental_share: float}>
     */
    public function loans(Flotilla $flotilla): array
    {
        return $flotilla->loans->filter(fn (Holding $loan): bool => $loan->value > 0)->map(fn (Holding $loan): array => [
            'balance' => $loan->value,
            'rate' => $loan->annual_rate,
            'payment' => $loan->principal_and_interest,
            'rental_share' => collect($loan->rentalShares())->last() ?? 1.0,
        ])->values()->all();
    }

    /** Whether it is rented out: a flotilla with an income. */
    public function isRental(Flotilla $flotilla): bool
    {
        return $flotilla->flows->contains(fn (Flow $flow): bool => $flow->is_income);
    }

    /**
     * Its depreciation schedule, as a rental: none without a basis and a
     * date in service, or with no rent.
     *
     * @return array{basis: float, from: CarbonImmutable, years: float}|null
     */
    public function depreciation(Flotilla $flotilla): ?array
    {
        $basis = $this->isRental($flotilla) ? $flotilla->depreciable_basis : null;
        $inService = $flotilla->in_service_on;

        return $basis !== null && $inService !== null
            ? ['basis' => $basis, 'from' => CarbonImmutable::instance($inService), 'years' => (float) config('finance.real_estate.depreciation_years')]
            : null;
    }

    /**
     * The household's marginal rate each year (a percentage), its income,
     * which the passive loss allowance phases out on (modified AGI,
     * roughly), and the tax a sale would add in a year — all from
     * `$flows`, which should be every flow but the rentals' own. A rate
     * given is used every year. Under an outlook, pass the profile under it
     * too (Profile::under()).
     *
     * `sale_tax` takes the year, the depreciation recaptured, the rest of
     * the gain and any suspended losses the sale frees, and returns what
     * the household's tax rises by (less than nothing when the freed
     * losses save more). Recapture is ordinary income, capped at 25%
     * federally; the gain goes on the capital gains brackets.
     *
     * @param  Collection<int, Flow>  $flows
     * @return array{marginal_rates: array<int, float>, incomes: array<int, float>, sale_tax: \Closure(int, float, float, float): float}
     */
    public function household(Collection $flows, Profile $profile, int $firstYear, int $lastYear, ?float $givenRate = null, ?Outlook $outlook = null): array
    {
        $years = $this->outlooks->yearly($this->outlooks->rows($flows, $outlook?->outlookFlows ?? collect(), $profile));
        $taxOn = $this->tax->flowTaxFor($profile);
        $inflation = 1 + $profile->inflation_rate / 100;
        $rates = [];
        $incomes = [];
        $plans = [];
        $last = null;

        for ($year = $firstYear; $year <= $lastYear; $year++) {
            $plan = $years[$year] ?? $last;
            $last = $plan;
            $plans[$year] = $plan;

            if ($plan === null) {
                $rates[$year] = $givenRate ?? 0.0;
                $incomes[$year] = 0.0;

                continue;
            }

            $taxed = $plan['taxed'];
            $incomes[$year] = (float) array_sum(array_diff_key($taxed, [TaxCalculator::PAYROLL_ONLY => true]));

            if ($givenRate !== null) {
                $rates[$year] = $givenRate;

                continue;
            }

            $index = $inflation ** ($year - now()->year);
            $age = $plan['age'] + ($year - $plan['year']);
            $before = $taxOn($taxed, $index, $age, $plan['kinds'])['total'];
            $after = $taxOn([...$taxed, 'income_only' => ($taxed['income_only'] ?? 0.0) + 1000], $index, $age, $plan['kinds'])['total'];
            $rates[$year] = round(($after - $before) / 10, 2);
        }

        $saleTax = function (int $year, float $recapture, float $gain, float $freedLosses) use ($plans, $taxOn, $inflation, $lastYear): float {
            $plan = $plans[min($year, $lastYear)] ?? null;
            $taxed = $plan['taxed'] ?? [];
            $index = $inflation ** ($year - now()->year);
            $age = $plan === null ? null : $plan['age'] + ($year - $plan['year']);
            $kinds = $plan['kinds'] ?? [];

            $before = $taxOn($taxed, $index, $age, $kinds);
            $after = $taxOn([
                ...$taxed,
                'income_only' => ($taxed['income_only'] ?? 0.0) + $recapture - $freedLosses,
                'capital_gains' => ($taxed['capital_gains'] ?? 0.0) + max(0.0, $gain),
            ], $index, $age, $kinds);

            // Recaptured depreciation is taxed as ordinary income, but at no
            // more than 25% federally.
            $federalOnRecapture = $after['income'] - $before['income'];
            $overCap = max(0.0, $federalOnRecapture - 0.25 * $recapture);

            return $after['total'] - $before['total'] - $overCap;
        };

        return ['marginal_rates' => $rates, 'incomes' => $incomes, 'sale_tax' => $saleTax];
    }

    /**
     * How much of a rental loss can come off other income each year: all of
     * it for a real estate professional, none for a passive investor (it is
     * carried forward), and the special allowance phased out by income for
     * one who actively manages it.
     *
     * @param  array<int, float>  $incomes
     * @return array<int, float>
     */
    public function allowances(string $losses, array $incomes): array
    {
        return array_map(fn (float $income): float => TaxCalculator::rentalLossAllowance($losses, $income), $incomes);
    }

    /**
     * Each month's rent, in all and by income.
     *
     * @return array{total: list<float>, by_flow: array<int, list<float>>}
     */
    public function rentSeries(Flotilla $flotilla, CarbonImmutable $start, int $months, float $inflation, ?float $growth): array
    {
        $byFlow = [];

        foreach ($flotilla->flows->where('direction', 'income') as $flow) {
            $byFlow[$flow->id] = array_map(fn (int $index): float => $this->monthly($flow, $start->addMonths($index), $inflation, $growth), range(0, $months - 1));
        }

        return [
            'total' => array_map(fn (int $index): float => (float) array_sum(array_column($byFlow, $index)), range(0, $months - 1)),
            'by_flow' => $byFlow,
        ];
    }

    /**
     * Each month's costs by kind, and the shares of the property's value
     * that are upkeep (or anything else) a year.
     *
     * A cost that is a percentage of one of its rents follows that rent as
     * projected, less vacancy: a manager is paid on rent collected.
     *
     * @param  array<int, list<float>>  $rentByFlow
     * @return array{costs: array<string, list<float>>, value_percents: array<string, float>}
     */
    public function costs(Flotilla $flotilla, CarbonImmutable $start, int $months, float $inflation, array $rentByFlow, float $vacancy): array
    {
        $kinds = ['taxes' => 'taxes_insurance', 'insurance' => 'taxes_insurance', 'hoa' => 'hoa', 'management' => 'management', 'maintenance' => 'maintenance'];
        $costs = array_fill_keys(RentalUnit::COST_KINDS, array_fill(0, $months, 0.0));
        $valuePercents = [];

        foreach ($flotilla->flows->where('direction', 'expense') as $flow) {
            $kind = $kinds[$flow->category] ?? 'other_costs';

            if ($flow->is_value_share) {
                $valuePercents[$kind] = ($valuePercents[$kind] ?? 0.0) + $flow->percent;

                continue;
            }

            for ($index = 0; $index < $months; $index++) {
                $costs[$kind][$index] += $flow->is_share && isset($rentByFlow[$flow->percent_of_id])
                    ? $rentByFlow[$flow->percent_of_id][$index] * $flow->percent / 100 * (1 - $vacancy / 100)
                    : $this->monthly($flow, $start->addMonths($index), $inflation, null);
            }
        }

        // Escrow is property tax and insurance, paid with the loan.
        foreach ($flotilla->loans as $loan) {
            for ($index = 0; $index < $months; $index++) {
                $costs['taxes_insurance'][$index] += $loan->escrowIn($start->addMonths($index), $inflation);
            }
        }

        return ['costs' => $costs, 'value_percents' => $valuePercents];
    }

    /**
     * What a flow comes to in a month. One with a yearly change of its own
     * (Fixed) keeps it, unless `$growth` is given; anything Static, or
     * following inflation, rises with `$inflation`. One-time, compound and
     * share flows are as planned.
     */
    private function monthly(Flow $flow, CarbonImmutable $month, float $inflation, ?float $growth): float
    {
        $planned = $flow->plannedFor($month, $inflation);

        if ($flow->frequency === 'once' || $flow->is_compound || $flow->is_share || $planned == 0) {
            return $planned;
        }

        $rate = $growth ?? ($flow->growth_mode === 'fixed' ? $flow->annual_growth_rate : $inflation);

        return $flow->monthly_amount * (1 + $rate / 100) ** max(0, $month->year - now()->year);
    }
}
