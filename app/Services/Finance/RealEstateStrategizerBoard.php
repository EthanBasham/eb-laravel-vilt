<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\Finance\RealEstatePlan;
use App\Models\Finance\RealEstateStrategy;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The Real Estate Strategizer: ways of building a rental portfolio, each
 * run on the same plan (RealEstatePlan) from the same start, and set side
 * by side.
 *
 * The start is the fleet: the rental flotillas the plan includes (all of
 * them unless it says otherwise), carried forward as the Real Estate
 * Projector carries one (RentalInputs), and the accounts it draws its
 * opening cash from. A strategy then buys more of the plan's property as
 * its rules allow, and may borrow against what it owns to do it or
 * exchange a rental for others (RealEstatePortfolio).
 *
 * A blank appreciation follows each owned property's own expected rate,
 * and the real estate type's for what is bought; a blank inflation the
 * profile's; a blank rent growth inflation for what is bought, and each
 * rent's own yearly change for what is owned. The monthly contribution is
 * in today's dollars and rises with inflation.
 */
class RealEstateStrategizerBoard
{
    /** The holding types whose balance can be put towards the plan. */
    public const ACCOUNT_TYPES = ['checking', 'cash', 'savings', 'brokerage'];

    public function __construct(
        private Fleet $fleet,
        private RentalInputs $inputs,
        private RealEstatePortfolio $portfolio,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $profile = Profile::for($user);
        $plan = RealEstatePlan::for($user);
        $holdings = $this->fleet->holdings($user, $profile);
        $flows = $this->fleet->flows($user);
        $flotillas = $this->fleet->flotillas($user, $holdings, $flows)
            ->where('kind', 'real_estate')
            ->filter(fn (Flotilla $flotilla): bool => $flotilla->asset !== null)
            ->values();
        $included = $this->included($plan, $flotillas);
        $accounts = $holdings->filter(fn (Holding $holding): bool => in_array($holding->type, self::ACCOUNT_TYPES, true) && $holding->flotilla_id === null)->values();
        $drawn = $accounts->whereIn('id', $plan->account_ids ?? []);

        $start = CarbonImmutable::now()->startOfMonth()->addMonth();
        $months = $plan->years * 12;
        $lastYear = $start->addMonths($months - 1)->year;
        $inflation = $plan->inflation_rate ?? $profile->inflation_rate;
        $appreciation = $plan->appreciation ?? (float) config('finance.holding_types.real_estate.rate');
        $rentGrowth = $plan->rent_growth ?? $inflation;
        $openingCash = $plan->starting_cash + (float) $drawn->sum(fn (Holding $holding): float => $holding->value);

        // The rest of the household: what the rentals' deductions come off.
        $keys = $included->map(fn (Flotilla $flotilla): string => "flotilla-{$flotilla->id}")->all();
        $household = $this->inputs->household($flows->reject(fn (Flow $flow): bool => in_array($flow->property_key, $keys, true)), $profile, $start->year, $lastYear);
        $ownedInputs = $included->map(fn (Flotilla $flotilla): array => [
            'flotilla' => $flotilla,
            ...$this->inputs->forFlotilla($flotilla, $start, $months, $inflation, $plan->rent_growth, (float) $flotilla->vacancy_rate),
        ]);

        $run = [
            'start' => $start,
            'months' => $months,
            'cash' => $openingCash,
            'contributions' => array_map(
                fn (int $index): float => $plan->monthly_contribution * (1 + $inflation / 100) ** max(0, $start->addMonths($index)->year - now()->year),
                range(0, $months - 1),
            ),
            'cash_yield' => $plan->cash_yield,
            'reserve_months' => $plan->reserve_months,
            'selling_percent' => $plan->selling_percent,
            'lending' => [
                'refinance_percent' => $plan->refinance_percent,
                'second_rate' => $plan->second_rate,
                'second_term_months' => $plan->second_term_years * 12,
                'minimum_dscr' => $plan->minimum_dscr,
                'seasoning_months' => (int) config('finance.real_estate_strategizer.seasoning_months'),
            ],
            'property' => [
                'price' => $plan->price,
                'rent' => $plan->monthly_rent,
                'property_tax' => $plan->property_tax,
                'insurance' => $plan->insurance,
                'hoa' => $plan->monthly_hoa,
                'maintenance_percent' => $plan->maintenance_percent,
                'management_percent' => $plan->management_percent,
                'vacancy' => $plan->vacancy_rate,
                'closing_percent' => $plan->closing_percent,
                'mortgage_rate' => $plan->mortgage_rate,
                'term_months' => $plan->term_years * 12,
                'land_percent' => (float) config('finance.real_estate.land_percent'),
                'depreciation_years' => (float) config('finance.real_estate.depreciation_years'),
            ],
            'appreciation' => $appreciation,
            'rent_growth' => $rentGrowth,
            'inflation' => $inflation,
            'base_year' => now()->year,
            'marginal_rates' => $household['marginal_rates'],
            'allowances' => $this->inputs->allowances($profile->rental_losses, $household['incomes']),
            'sale_tax' => $household['sale_tax'],
        ];

        $strategies = RealEstateStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->get()
            ->map(function (RealEstateStrategy $strategy) use ($run, $ownedInputs, $plan): array {
                $result = $this->portfolio->run([
                    ...$run,
                    // Fresh rentals for each run: a RentalUnit is carried forward in place.
                    'owned' => $ownedInputs->map(fn (array $owned): array => $this->ownedUnit($owned, $plan->appreciation))->values()->all(),
                    'buy' => ['financing' => $strategy->financing, 'down_percent' => $strategy->down_percent, 'max' => $strategy->max_properties],
                    'equity' => ['source' => $strategy->equity_source, 'max_ltv' => $strategy->equity_max_ltv],
                    'exchange' => [
                        'trigger' => $strategy->exchange_trigger,
                        'return' => $strategy->exchange_return,
                        'hold_years' => $strategy->exchange_hold_years,
                        'year' => $strategy->exchange_year,
                        'into' => $strategy->exchange_into,
                    ],
                ]);

                return [...$strategy->props, ...$result, 'summary' => $this->summary($result)];
            })->all();

        return [
            'plan' => $plan->props,
            'defaults' => config('finance.real_estate_strategizer.plan'),
            'metrics' => config('finance.real_estate_strategizer.metrics'),
            'financing' => config('finance.real_estate_strategizer.financing'),
            'equity_sources' => config('finance.real_estate_strategizer.equity_sources'),
            'exchange_triggers' => config('finance.real_estate_strategizer.exchange_triggers'),
            'exchange_targets' => config('finance.real_estate_strategizer.exchange_targets'),
            'max_strategies' => (int) config('finance.real_estate_strategizer.max_strategies'),
            'assumptions' => [
                'start' => $start->format('Y-m'),
                'appreciation' => round($appreciation, 2),
                'default_appreciation' => (float) config('finance.holding_types.real_estate.rate'),
                'rent_growth' => round($rentGrowth, 2),
                'inflation' => round($inflation, 2),
                'profile_inflation' => $profile->inflation_rate,
                'opening_cash' => round($openingCash, 2),
                'rental_losses' => config("finance.real_estate.loss_treatments.{$profile->rental_losses}.label"),
                'first_marginal_rate' => $household['marginal_rates'][$start->year] ?? null,
            ],
            'fleet' => [
                'flotillas' => $flotillas->map(fn (Flotilla $flotilla): array => [
                    'id' => $flotilla->id,
                    'name' => $flotilla->name,
                    'value' => round($flotilla->value, 2),
                    'equity' => round($flotilla->equity, 2),
                    'monthly_rent' => round($flotilla->monthly_income, 2),
                    'is_rental' => $this->inputs->isRental($flotilla),
                    'is_included' => $included->contains('id', $flotilla->id),
                ])->all(),
                'accounts' => $accounts->map(fn (Holding $holding): array => [
                    'id' => $holding->id,
                    'name' => $holding->name,
                    'type_label' => $holding->type_label,
                    'value' => round($holding->value, 2),
                    'is_included' => $drawn->contains('id', $holding->id),
                ])->all(),
                'owned_equity' => round((float) $included->sum(fn (Flotilla $flotilla): float => $flotilla->equity), 2),
            ],
            'strategies' => $strategies,
        ];
    }

    /**
     * The flotillas a plan starts from: every rental unless it names some,
     * and then only those of the user's that are still there.
     *
     * @param  Collection<int, Flotilla>  $flotillas
     * @return Collection<int, Flotilla>
     */
    private function included(RealEstatePlan $plan, Collection $flotillas): Collection
    {
        if ($plan->flotilla_ids === null) {
            return $flotillas->filter(fn (Flotilla $flotilla): bool => $this->inputs->isRental($flotilla))->values();
        }

        return $flotillas->whereIn('id', $plan->flotilla_ids)->values();
    }

    /**
     * A property already owned, ready to run.
     *
     * @param  array<string, mixed>  $owned  The flotilla and RentalInputs::forFlotilla() for it.
     * @return array{name: string, unit: RentalUnit, cost_basis: float, cash_invested: float|null, is_rental: bool, held_since: CarbonImmutable|null}
     */
    private function ownedUnit(array $owned, ?float $appreciation): array
    {
        $flotilla = $owned['flotilla'];

        return [
            'name' => $flotilla->name,
            'unit' => new RentalUnit(
                value: $owned['value'],
                appreciation: $appreciation ?? $flotilla->asset->expected_rate,
                loans: $owned['loans'],
                rent: $owned['rent'],
                vacancy: (float) $flotilla->vacancy_rate,
                costs: $owned['costs'],
                valuePercents: $owned['value_percents'],
                depreciation: $owned['depreciation'],
            ),
            // With no price recorded, what it is worth now: no gain counted on what came before.
            'cost_basis' => $flotilla->purchase_price !== null
                ? $flotilla->purchase_price + (float) $flotilla->closing_costs + (float) $flotilla->improvements
                : $owned['value'],
            'cash_invested' => $flotilla->cash_invested,
            'is_rental' => $this->inputs->isRental($flotilla),
            'held_since' => $flotilla->purchased_on === null ? null : CarbonImmutable::instance($flotilla->purchased_on),
        ];
    }

    /**
     * A strategy in the figures it is compared on: where it ends, how it
     * got there, and how hard it leaned on debt and the cash on the way.
     * The cash flow is the last year's, as a full year.
     *
     * @param  array{years: list<array<string, mixed>>, events: list<array<string, mixed>>}  $result
     * @return array<string, mixed>
     */
    private function summary(array $result): array
    {
        $years = collect($result['years']);
        $last = $years->last();
        $events = collect($result['events']);

        return [
            ...collect($last)->only(['doors', 'value', 'debt', 'equity', 'cash', 'net_worth', 'net_worth_sold', 'sale_tax', 'selling_costs', 'contributed_total', 'covered_total', 'borrowed_total', 'tax_deferred_total'])->all(),
            'after_tax_cash_flow' => round($last['after_tax_cash_flow'] * 12 / max(1, $last['months']), 2),
            'cash_flow' => round($last['cash_flow'] * 12 / max(1, $last['months']), 2),
            'bought' => (int) $years->sum('bought'),
            'exchanged' => (int) $years->sum('exchanged'),
            'first_purchase' => $events->firstWhere('kind', 'bought')['month'] ?? null,
            'short_on' => $events->firstWhere('kind', 'short')['month'] ?? null,
            'peak_ltv' => $years->max('ltv'),
            'lowest_dscr' => $years->whereNotNull('dscr')->min('dscr'),
            'lowest_cash' => $years->min('cash'),
        ];
    }
}
