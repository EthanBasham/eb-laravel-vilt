<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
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
 * exchange a rental for others (RealEstatePortfolio). The stress tests run
 * them all again on a worse market.
 *
 * Inflation is the outlook's the plan is run on, or with none the profile's.
 * A blank appreciation follows each owned property's own expected rate (or
 * the outlook's for it), and the real estate type's for what is bought; a
 * blank rent growth inflation for what is bought, and each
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
        ['profile' => $profile, 'plan' => $plan, 'flotillas' => $flotillas, 'included' => $included, 'accounts' => $accounts, 'drawn' => $drawn, 'run' => $run] = $start = $this->start($user);
        $strategies = $this->strategies($user);
        $results = $this->results($start, $strategies);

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
                'start' => $run['start']->format('Y-m'),
                'appreciation' => round($run['appreciation'], 2),
                'default_appreciation' => (float) config('finance.holding_types.real_estate.rate'),
                'rent_growth' => round($run['rent_growth'], 2),
                'inflation' => round($run['inflation'], 2),
                'outlook_name' => $plan->outlook?->name,
                'opening_cash' => round($run['cash'], 2),
                'rental_losses' => config("finance.real_estate.loss_treatments.{$profile->rental_losses}.label"),
                'first_marginal_rate' => $run['marginal_rates'][$run['start']->year] ?? null,
            ],
            'outlooks' => Outlook::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name', 'inflation_rate'])->values(),
            'profile_inflation' => Profile::for($user)->inflation_rate,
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
            'strategies' => $strategies->map(fn (RealEstateStrategy $strategy): array => [...$strategy->props, ...$results[$strategy->id]])->all(),
        ];
    }

    /**
     * Every strategy run again on a worse market: prices rising more slowly,
     * new loans costing more, some of the rent never collected, and all
     * three at once. The first test is the plan as it is, to measure the
     * rest against. How hard each pushes is the plan's.
     *
     * Loans already owed keep their rate. The household's money put in, its
     * taxes and what everything costs to run stay as planned.
     *
     * @return array{tests: list<array{key: string, label: string, detail: string}>, results: array<int, array<string, array<string, mixed>>>}
     */
    public function stressTests(User $user): array
    {
        $start = $this->start($user);
        $strategies = $this->strategies($user);
        $plan = $start['plan'];
        $slower = ['appreciation' => $plan->stress_appreciation];
        $dearer = ['rates' => $plan->stress_rates];
        $emptier = ['rent' => $plan->stress_rent];
        $points = fn (float $value): string => ($value + 0).($value === 1.0 ? ' point' : ' points');

        $tests = [
            ['key' => 'planned', 'label' => 'As planned', 'detail' => 'The plan as it is', 'stress' => []],
            ['key' => 'appreciation', 'label' => 'Prices rise more slowly', 'detail' => "{$points($plan->stress_appreciation)} a year less", 'stress' => $slower],
            ['key' => 'rates', 'label' => 'New loans cost more', 'detail' => "Rates {$points($plan->stress_rates)} higher", 'stress' => $dearer],
            ['key' => 'rent', 'label' => 'Less rent comes in', 'detail' => ($plan->stress_rent + 0).'% less collected', 'stress' => $emptier],
            ['key' => 'all', 'label' => 'All three at once', 'detail' => 'For the whole run', 'stress' => [...$slower, ...$dearer, ...$emptier]],
        ];
        $results = $strategies->mapWithKeys(fn (RealEstateStrategy $strategy): array => [$strategy->id => []])->all();

        foreach ($strategies->isEmpty() ? [] : $tests as $test) {
            foreach ($this->results($start, $strategies, $test['stress']) as $id => $result) {
                $results[$id][$test['key']] = collect($result['summary'])->only(['net_worth', 'net_worth_sold', 'after_tax_cash_flow', 'covered_total', 'short_on', 'bought'])->all();
            }
        }

        return [
            'tests' => array_map(fn (array $test): array => collect($test)->except('stress')->all(), $tests),
            'results' => $results,
        ];
    }

    /**
     * What every run starts from: the plan, what it takes from the fleet,
     * and the portfolio's plan but for the strategy's own rules.
     *
     * @return array{profile: Profile, plan: RealEstatePlan, flotillas: Collection<int, Flotilla>, included: Collection<int, Flotilla>, accounts: Collection<int, Holding>, drawn: Collection<int, Holding>, run: array<string, mixed>}
     */
    private function start(User $user): array
    {
        $plan = RealEstatePlan::for($user)->loadMissing(['outlook.outlookFlows', 'outlook.outlookHoldings']);
        $profile = Profile::for($user)->under($plan->outlook);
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
        $inflation = $profile->inflation_rate;
        $appreciation = $plan->appreciation ?? (float) config('finance.holding_types.real_estate.rate');
        $rentGrowth = $plan->rent_growth ?? $inflation;
        $openingCash = $plan->starting_cash + (float) $drawn->sum(fn (Holding $holding): float => $holding->value);

        // The rest of the household: what the rentals' deductions come off.
        $keys = $included->map(fn (Flotilla $flotilla): string => "flotilla-{$flotilla->id}")->all();
        $household = $this->inputs->household($flows->reject(fn (Flow $flow): bool => in_array($flow->property_key, $keys, true)), $profile, $start->year, $lastYear, outlook: $plan->outlook);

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

        return compact('profile', 'plan', 'flotillas', 'included', 'accounts', 'drawn', 'run');
    }

    /**
     * @return Collection<int, RealEstateStrategy>
     */
    private function strategies(User $user): Collection
    {
        return RealEstateStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->get();
    }

    /**
     * Each strategy run from the same start, by its id. `$stress` makes the
     * market worse: `appreciation` points a year off every property's
     * growth, `rates` points on every new loan, and `rent` percent of the
     * rent lost, as vacancy is, so a manager paid on it is paid less too.
     *
     * @param  array{plan: RealEstatePlan, included: Collection<int, Flotilla>, run: array<string, mixed>, ...}  $start
     * @param  Collection<int, RealEstateStrategy>  $strategies
     * @param  array{appreciation?: float, rates?: float, rent?: float}  $stress
     * @return array<int, array<string, mixed>>
     */
    private function results(array $start, Collection $strategies, array $stress = []): array
    {
        ['plan' => $plan, 'run' => $run] = $start;
        $slower = $stress['appreciation'] ?? 0.0;
        $dearer = $stress['rates'] ?? 0.0;
        $vacancy = fn (float $planned): float => 100 - (100 - $planned) * (1 - ($stress['rent'] ?? 0.0) / 100);

        $run['appreciation'] -= $slower;
        $run['property']['mortgage_rate'] += $dearer;
        $run['lending']['second_rate'] += $dearer;
        $run['property']['vacancy'] = $vacancy($run['property']['vacancy']);

        $assetRates = $plan->outlook?->outlookHoldings->pluck('annual_rate', 'holding_id') ?? collect();

        $ownedInputs = $start['included']->map(function (Flotilla $flotilla) use ($plan, $run, $slower, $vacancy, $assetRates): array {
            $vacant = $vacancy((float) $flotilla->vacancy_rate);

            return [
                'flotilla' => $flotilla,
                'vacancy' => $vacant,
                'appreciation' => ($plan->appreciation ?? $assetRates->get($flotilla->asset->id) ?? $flotilla->asset->expected_rate) - $slower,
                ...$this->inputs->forFlotilla($flotilla, $run['start'], $run['months'], $run['inflation'], $plan->rent_growth, $vacant),
            ];
        });

        return $strategies->mapWithKeys(function (RealEstateStrategy $strategy) use ($run, $ownedInputs): array {
            $result = $this->portfolio->run([
                ...$run,
                // Fresh rentals for each run: a RentalUnit is carried forward in place.
                'owned' => $ownedInputs->map(fn (array $owned): array => $this->ownedUnit($owned))->values()->all(),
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

            return [$strategy->id => [...$result, 'summary' => $this->summary($result)]];
        })->all();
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
     * @param  array<string, mixed>  $owned  The flotilla, its vacancy and appreciation, and RentalInputs::forFlotilla() for it.
     * @return array{name: string, unit: RentalUnit, cost_basis: float, cash_invested: float|null, is_rental: bool, held_since: CarbonImmutable|null}
     */
    private function ownedUnit(array $owned): array
    {
        $flotilla = $owned['flotilla'];

        return [
            'name' => $flotilla->name,
            'unit' => new RentalUnit(
                value: $owned['value'],
                appreciation: $owned['appreciation'],
                loans: $owned['loans'],
                rent: $owned['rent'],
                vacancy: $owned['vacancy'],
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
