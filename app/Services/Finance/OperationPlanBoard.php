<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookHolding;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\RealEstatePlan;
use App\Models\Finance\RealEstateStrategy;
use App\Models\Finance\SavingsStrategy;
use App\Models\Finance\Scenario;
use App\Models\Finance\SocialSecurityStrategy;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;

/**
 * Operation Plans: every plan run whole over the same lifetime and set side
 * by side, in today's dollars.
 *
 * The accounts are RetirementEngine's, on the plan's outlook and retirement
 * age, with its claim in place of the Social Security entered and its
 * withdrawal and conversion strategies run together. Two things join them
 * that the retirement tabs leave out:
 *
 *  - Cash and checking, held as a reserve that keeps up with prices and is
 *    spent only once every account is empty (the user's call, 2026-12-23).
 *    What they earn is left out.
 *  - What is owned besides, and what is owed (property and debts), counted
 *    in net worth and never spent. An asset grows at its rate; a loan is paid
 *    down by the payments the year's expenses carry; a card with no payment
 *    set stays at today's balance, its spending being in the expenses.
 *    A balance an outlook pins on one of these holds.
 *
 * Scenarios switched on for a plan change its years (ScenarioEvents). What
 * they cost is kept out of what a year is said to have spent, so that plans
 * with and without them are compared on the same standard of living, and the
 * plan is run without them too, to say what they change.
 *
 * Health insurance from retirement until Medicare is the plan's own premium,
 * raised with inflation, and is kept out of what a year has spent for the same
 * reason. A Marketplace subsidy, which turns on each year's income, is left
 * out, as are a younger spouse's years after the user is 65.
 *
 * A savings strategy says what goes into the accounts while working
 * (SavingsSchedule). What it no longer pays in is spare cash, which the engine
 * saves in the taxable accounts.
 *
 * A real estate strategy buys rentals out of the plan's own taxable savings
 * until retirement (PlanPurchases). What they are worth and owe counts in net
 * worth; their costs, like a scenario's, are kept out of what a year has spent.
 *
 * What heirs keep takes the income tax on inherited traditional money off,
 * and nothing for unsold gains, whose basis steps up.
 */
class OperationPlanBoard
{
    public function __construct(
        private Fleet $fleet,
        private OutlookBoard $outlooks,
        private PlanPurchases $purchases,
        private RetirementEngine $engine,
        private SavingsSchedule $savings,
        private ScenarioEvents $scenarios,
        private SocialSecurityFlows $socialSecurity,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $world = $this->engine->world($user);
        $profile = $world['profile'];
        $plans = OperationPlan::query()->onlyOwnedBy($user)->inDefaultOrder()
            ->with(['outlook.outlookFlows', 'outlook.outlookHoldings', 'socialSecurityStrategy', 'withdrawalStrategy', 'conversionStrategy', 'savingsStrategy.steps', 'realEstateStrategy', 'scenarios.replacesFlow', 'scenarios.lostFlow'])
            ->get();

        return [
            'profile' => [
                'age' => $profile->age,
                'has_birth_date' => $profile->birth_date !== null,
                'retirement_age' => $profile->retirement_age,
                'life_expectancy' => $world['ages']['last'],
                'inflation_rate' => $profile->inflation_rate,
                'has_benefit' => $profile->ss_monthly_benefit > 0 || $profile->spouse_ss_monthly_benefit > 0,
            ],
            // Without traditional money, held or paid in, there is nothing
            // to convert, and the page does not bring conversions up.
            'has_traditional' => $world['balances']['deferred'] > 0 || $world['contributions']['deferred'] > 0,
            // Roth accounts whose contributions are not known, for early draws.
            'unknown_roth' => $world['access']['unknown'],
            'flat_expenses' => $this->flatExpenses($user),
            'max' => (int) config('finance.operation_plans.max'),
            'outlooks' => Outlook::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name'])->values(),
            'social_security_strategies' => SocialSecurityStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name'])->values(),
            'withdrawal_strategies' => WithdrawalStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name'])->values(),
            'conversion_strategies' => ConversionStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->get()
                ->map(fn (ConversionStrategy $strategy): array => ['id' => $strategy->id, 'name' => $strategy->label])->values(),
            'real_estate_strategies' => RealEstateStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->get()
                ->map(fn (RealEstateStrategy $strategy): array => [
                    ...$strategy->only(['id', 'name', 'description']),
                    // It does more than a plan runs: see PlanPurchases.
                    'is_partial' => $strategy->equity_source !== 'none' || $strategy->exchange_trigger !== 'none',
                ])->values(),
            'savings_strategies' => $this->savingsStrategies($user, $world),
            'max_savings_strategies' => (int) config('finance.savings_strategies.max'),
            // What a step can be for, with what goes into each a month today.
            'accounts' => collect($world['accounts'])->map(fn (array $account, int $id): array => [
                'id' => $id,
                'name' => $account['name'],
                'own' => round($account['own'], 2),
                'employer' => round($account['employer'], 2),
                'is_taxable' => $account['bucket'] === 'taxable',
            ])->sortBy('name')->values(),
            'unlinked_benefits' => $this->unlinkedBenefits($user),
            'plans' => $this->runs($user, $plans),
            ...$this->scenarioChoices($user, $plans),
        ];
    }

    /**
     * The expenses that go on for good and never rise: held at the same
     * dollars, they shrink against prices every year, and decades on make a
     * plan look better than it is. For the page to say so.
     *
     * @return array{count: int, yearly: float}
     */
    private function flatExpenses(User $user): array
    {
        $flat = $this->fleet->flowLeaves($this->fleet->flows($user))->filter(fn (Flow $flow): bool => $flow->direction === 'expense'
            && ! $flow->is_share && ! $flow->is_inflation_adjusted && $flow->frequency !== 'once'
            && (float) $flow->annual_growth_rate === 0.0 && $flow->ends_on === null);

        return ['count' => $flat->count(), 'yearly' => round($flat->sum(fn (Flow $flow): float => $flow->monthly_amount) * 12)];
    }

    /**
     * The savings strategies, the plans that use each, and where one pays in
     * more than is allowed.
     *
     * @param  array<string, mixed>  $world
     * @return Collection<int, array<string, mixed>>
     */
    private function savingsStrategies(User $user, array $world): Collection
    {
        $plans = OperationPlan::namesBy($user, 'savings_strategy_id');

        return SavingsStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->with('steps')->get()->map(fn (SavingsStrategy $strategy): array => [
            ...$strategy->props,
            'plans' => $plans[$strategy->id] ?? [],
            'over_limit' => $this->savings->overLimit($world, $strategy),
        ])->values();
    }

    /**
     * Employer money on a paycheck that names no account, though its kind is
     * paid into one: it reaches no projection until it does.
     *
     * @return Collection<int, array{label: string, flow_id: int, monthly: float}>
     */
    private function unlinkedBenefits(User $user): Collection
    {
        return PaycheckLine::query()->onlyOwnedBy($user)->whereNull('account_id')->with('flow')->get()
            ->filter(fn (PaycheckLine $line): bool => $line->section === 'benefit' && config("finance.paycheck_line_types.{$line->type}.account") !== null && $line->current_monthly_amount > 0)
            ->map(fn (PaycheckLine $line): array => ['label' => $line->label, 'flow_id' => $line->flow_id, 'monthly' => round($line->current_monthly_amount, 2)])
            ->values();
    }

    /**
     * Each plan's settings with its years and its totals.
     *
     * @param  Collection<int, OperationPlan>  $plans
     * @return Collection<int, array<string, mixed>>
     */
    private function runs(User $user, Collection $plans): Collection
    {
        $flows = $this->fleet->flows($user);
        $realEstate = RealEstatePlan::for($user);

        return $plans->map(function (OperationPlan $plan) use ($user, $flows, $realEstate): array {
            $world = $this->engine->world($user, $plan->outlook, $plan->retirement_age);
            $profile = $world['profile'];
            $holdings = $this->fleet->holdings($user, $profile);
            $claim = $plan->socialSecurityStrategy;

            $projected = $this->outlooks->plan($claim === null ? $flows : $this->socialSecurity->claimedUnder($flows, $claim, $profile), $holdings, $plan->outlook, $profile);

            $leaves = $this->fleet->leaves($holdings);
            $isReserve = fn (Holding $holding): bool => $holding->is_asset && ! $holding->is_investable && config("finance.holding_types.{$holding->type}.group") === 'Cash';
            $world['reserve'] = (float) $leaves->filter($isReserve)->sum->value;

            $health = $this->healthCosts($plan, $world);
            $besides = $leaves->reject(fn (Holding $holding): bool => $isReserve($holding) || $holding->is_investable);
            $run = function (Collection $rows, ?array $events = null) use ($plan, $world, $profile, $leaves, $besides, $health, $realEstate): array {
                $saving = $plan->savingsStrategy === null ? null : $this->savings->apply($world, $rows, $plan->savingsStrategy, $events['contribution_shares'] ?? []);
                $rows = $saving['rows'] ?? $rows;
                $simulate = fn (Collection $rows, ?array $rentals, bool $inTodaysDollars): array => $this->engine->run($world, $this->years($rows, $health, $events, $saving['years'] ?? [], $rentals), $plan->conversionStrategy, $plan->withdrawalStrategy, inTodaysDollars: $inTodaysDollars);
                $rentals = $plan->realEstateStrategy === null ? null : $this->purchases->apply(
                    $rows, $plan->realEstateStrategy, $realEstate, $profile, $this->rentalCosts($rows, $leaves), $plan->purchase_cushion ?? 0.0,
                    fn (array $rentals): array => array_column($simulate($rentals['rows'], $rentals, false)['rows'], 'taxable', 'year'),
                );

                return $this->withNetWorth($simulate($rentals['rows'] ?? $rows, $rentals, true), $world, $besides, $plan->outlook, $health, $events, $rentals);
            };

            $without = $run($projected);
            $settings = [
                ...$plan->props,
                'scenario_ids' => $plan->scenarios->modelKeys(),
                // Retired with no Medicare yet, and nothing said of a premium.
                'needs_premium' => $plan->health_premium === null && max($world['ages']['now'], $world['ages']['retirement']) < RetirementEngine::MEDICARE_AGE,
            ];

            if ($plan->scenarios->every->is_past) {
                return [...$settings, 'without' => null, ...$without];
            }

            $events = $this->scenarios->apply($projected, $plan->scenarios, $profile);

            return [
                ...$settings,
                'without' => $without['summary'],
                ...$run($events['rows'], $events),
            ];
        })->values();
    }

    /**
     * The projection's years, with what the engine has to be told of the
     * scenarios beyond the rows they add, its health insurance, its
     * saving and the rentals it buys.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<int, float>  $health  From healthCosts().
     * @param  array<string, mixed>|null  $events  From ScenarioEvents::apply().
     * @param  array<int, array<string, mixed>>  $saving  From SavingsSchedule::apply(): its `years`.
     * @param  array<string, mixed>|null  $rentals  From PlanPurchases::apply().
     * @return array<int, array<string, mixed>>
     */
    private function years(Collection $rows, array $health, ?array $events, array $saving, ?array $rentals): array
    {
        $years = $this->outlooks->yearly($rows, socialSecurityWhole: true);

        foreach ($saving as $year => $figures) {
            $years[$year] = [...($years[$year] ?? ['income' => 0.0, 'expenses' => 0.0, 'taxed' => []]), ...$figures];
        }

        foreach ($health as $year => $cost) {
            $years[$year] ??= ['income' => 0.0, 'expenses' => 0.0, 'taxed' => []];
            $years[$year]['expenses'] += $cost;
            $years[$year]['extra_costs'] = $cost;
        }

        foreach ($rentals['costs'] ?? [] as $year => $cost) {
            // Its rent and costs are rows already: what it is short of is
            // found on top of an amount set to be spent.
            $years[$year]['extra_costs'] = ($years[$year]['extra_costs'] ?? 0.0) + max(0.0, $cost - $rentals['rent'][$year]);
            $years[$year]['purchase'] = $rentals['cash'][$year] ?? 0.0;
        }

        if ($events === null) {
            return $years;
        }

        foreach ($years as $year => $figures) {
            $years[$year] = [
                ...$figures,
                'extra_costs' => ($figures['extra_costs'] ?? 0.0) + ($events['costs'][$year] ?? 0.0),
                'windfall' => $events['windfalls'][$year] ?? [],
                'contribution_share' => $events['contribution_shares'][$year] ?? 1.0,
            ];
        }

        return $years;
    }

    /**
     * What the rentals already owned cost each year, their loans' payments
     * included: what a reserve for them is measured by.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Collection<int, Holding>  $holdings
     * @return array<int, float>
     */
    private function rentalCosts(Collection $rows, Collection $holdings): array
    {
        $rentals = $rows->where('is_rental', true)->pluck('property')->flip();
        $loans = $holdings->filter(fn (Holding $holding): bool => ! $holding->is_asset && $rentals->has("flotilla-{$holding->flotilla_id}"))->pluck('id')->flip();
        $costs = [];

        foreach ($rows->where('direction', 'expense') as $row) {
            if ($rentals->has($row['property'] ?? '') || $loans->has($row['holding_id'] ?? '')) {
                foreach ($row['series'] as $point) {
                    $costs[$point['year']] = ($costs[$point['year']] ?? 0.0) + $point['amount'];
                }
            }
        }

        return $costs;
    }

    /**
     * What a plan's health insurance costs in each year it is paid: the
     * retired years before 65 whole, and the months of that one before the
     * birthday month, when Medicare begins.
     *
     * @param  array<string, mixed>  $world
     * @return array<int, float> By year, in that year's dollars.
     */
    private function healthCosts(OperationPlan $plan, array $world): array
    {
        $ages = $world['ages'];
        $costs = [];

        if (! $plan->health_premium) {
            return $costs;
        }

        for ($age = max($ages['now'], $ages['retirement']); $age <= min($ages['last'], RetirementEngine::MEDICARE_AGE); $age++) {
            $months = $age < RetirementEngine::MEDICARE_AGE ? 12 : ($ages['birth_month'] ?? 1) - 1;

            if ($months > 0) {
                $costs[$ages['birth_year'] + $age] = $plan->health_premium * $months * (1 + $this->engine->inflationRate($world) / 100) ** ($age - $ages['now']);
            }
        }

        return $costs;
    }

    /**
     * The scenarios, the plans each is on, and what the form to add one
     * offers: the kinds, the expenses one can put an end to and the pay it
     * can stop.
     *
     * @param  Collection<int, OperationPlan>  $plans
     * @return array<string, mixed>
     */
    private function scenarioChoices(User $user, Collection $plans): array
    {
        $leaves = $this->fleet->flowLeaves($this->fleet->flows($user));
        $hidden = $this->fleet->hiddenTermIds($leaves);
        $recurring = $leaves->reject(fn (Flow $flow): bool => $flow->frequency === 'once' || $flow->is_past || $flow->is_escrow || $hidden->contains($flow->id));
        $choice = fn (Flow $flow): array => ['id' => $flow->id, 'name' => $flow->full_name];

        return [
            'scenarios' => Scenario::query()->onlyOwnedBy($user)->inDefaultOrder()->with(['lostFlow', 'replacesFlow'])->get()->map(fn (Scenario $scenario): array => [
                ...$scenario->props,
                // The Operation Plans it is on, for a removal to name.
                'plans' => $plans->filter(fn (OperationPlan $plan): bool => $plan->scenarios->contains($scenario))->pluck('name')->values()->all(),
            ])->values(),
            'scenario_kinds' => config('finance.scenario_kinds'),
            'max_scenarios' => (int) config('finance.scenarios.max'),
            'expenses' => $recurring->reject->is_income->map($choice)->sortBy('name')->values(),
            'pay' => $recurring->filter(fn (Flow $flow): bool => $flow->is_income && $flow->is_earned)->map($choice)->sortBy('name')->values(),
        ];
    }

    /**
     * The run with property and debts beside the accounts, and the figures
     * plans are compared on.
     *
     * @param  array{assumptions: array<string, mixed>, rows: list<array<string, mixed>>, summary: array<string, mixed>}  $run
     * @param  array<string, mixed>  $world
     * @param  Collection<int, Holding>  $besides  Everything that is neither an account nor the reserve.
     * @param  array<int, float>  $health  From healthCosts().
     * @param  array<string, mixed>|null  $events  From ScenarioEvents::apply().
     * @param  array<string, mixed>|null  $rentals  From PlanPurchases::apply().
     * @return array{assumptions: array<string, mixed>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function withNetWorth(array $run, array $world, Collection $besides, ?Outlook $outlook, array $health, ?array $events = null, ?array $rentals = null): array
    {
        $years = array_column($run['rows'], 'year');
        $settings = $outlook?->outlookHoldings->keyBy('holding_id') ?? collect();
        [$assets, $debts] = $besides->partition(fn (Holding $holding): bool => $holding->is_asset);
        $property = $this->yearEnds($assets, $years, $settings);
        $owed = $this->yearEnds($debts, $years, $settings);
        $inflation = 1 + $this->engine->inflationRate($world) / 100;
        $prices = 1.0;
        $rows = [];

        foreach ($run['rows'] as $row) {
            // A year's own flows are in its own prices.
            $scenarios = round(($events['costs'][$row['year']] ?? 0.0) / $prices);
            $premiums = round(($health[$row['year']] ?? 0.0) / $prices);
            $rentalCosts = round(($rentals['costs'][$row['year']] ?? 0.0) / $prices);
            $owned = $property[$row['year']] + ($events['property'][$row['year']] ?? 0.0) + ($rentals['property'][$row['year']] ?? 0.0);
            $debt = $owed[$row['year']] + ($events['debts'][$row['year']] ?? 0.0) + ($rentals['debts'][$row['year']] ?? 0.0);
            $spentOnRentals = round(($rentals['cash'][$row['year']] ?? 0.0) / $prices);
            $rentLeft = round(($rentals['rent'][$row['year']] ?? 0.0) / $prices) - $rentalCosts;

            // Balances are a year's end, so in the prices of the next.
            $prices *= $inflation;
            $spendable = $row['total_balance'] + $row['reserve'];

            $rows[] = [
                'age' => $row['age'],
                'year' => $row['year'],
                'is_retired' => $row['is_retired'],
                'income' => $row['income'],
                'expenses' => $row['expenses'],
                'paid_in' => $row['paid_in'],
                'employer_paid_in' => $row['employer_paid_in'],
                // For living on: what the scenarios, health insurance and rentals bought cost is beside it.
                'spent' => max(0.0, $row['spendable'] - $scenarios - $premiums - $rentalCosts),
                // The rentals the plan has bought: how many, the cash put into any
                // that year, and what their rent leaves after every cost, before tax.
                'doors' => $rentals['doors'][$row['year']] ?? 0,
                'spent_on_rentals' => $spentOnRentals,
                'rent_left' => $rentLeft,
                'health' => $premiums,
                'scenarios' => $scenarios,
                'unmet' => $row['unmet'],
                'withdrawn' => $row['withdrawn'] + $row['from_reserve'],
                'conversion' => $row['conversion'],
                'tax' => $row['tax'],
                'irmaa' => $row['irmaa'],
                // Counted in the tax.
                'penalty' => $row['penalty'],
                'traditional' => $row['traditional'],
                'roth' => $row['roth'],
                'taxable' => $row['taxable'],
                'cash' => $row['reserve'],
                // What could be spent: every account and the cash.
                'money' => $spendable,
                'property' => round($owned / $prices),
                'debts' => round($debt / $prices),
                'net_worth' => $spendable + round($owned / $prices) - round($debt / $prices),
            ];
        }

        $last = $rows[array_key_last($rows)];
        $retired = array_values(array_filter($rows, fn (array $row): bool => $row['is_retired']));
        $working = array_values(array_filter($rows, fn (array $row): bool => ! $row['is_retired']));

        return [
            'assumptions' => [
                'inflation_rate' => $run['assumptions']['inflation_rate'],
                'growth_rate' => $run['assumptions']['growth_rate'],
                'retirement_age' => $world['ages']['retirement'],
            ],
            'rows' => $rows,
            'purchases' => $rentals === null ? null : [
                'years' => array_column($rentals['bought'], 'year'),
                // A lender's minimum it did not meet, though the cash was there.
                'refused_in' => $rentals['refused_in'],
                // What a first purchase takes, reserve and cushion included, in today's dollars.
                'first_needs' => $rentals['first_needs'] === null ? null : round($rentals['first_needs']),
                'monthly_today' => round($rentals['monthly_today']),
            ],
            'summary' => [
                'bought' => $rentals === null ? null : count($rentals['bought']),
                'rent_at_retirement' => $rentals === null || $retired === [] ? null : $retired[0]['rent_left'],
                'short_at_age' => $run['summary']['short_at_age'],
                // Short for a time, with money again by the end.
                'recovers' => $run['summary']['short_at_age'] !== null && $last['unmet'] <= 1 && $last['money'] > 0,
                // A retired year's, on average and at its leanest.
                'yearly_spending' => $retired === [] ? null : round(array_sum(array_column($retired, 'spent')) / count($retired)),
                'leanest_year' => $retired === [] ? null : min(array_column($retired, 'spent')),
                'tax_and_irmaa' => $run['summary']['tax_and_irmaa'],
                'penalties' => $run['summary']['penalties'],
                'health' => array_sum(array_column($rows, 'health')),
                'paid_in' => array_sum(array_column($rows, 'paid_in')),
                'employer_paid_in' => array_sum(array_column($rows, 'employer_paid_in')),
                // As work ends, or today for someone already retired.
                'net_worth_at_retirement' => $working === []
                    ? round(array_sum($world['balances']) + $world['reserve'] + (float) $assets->sum->value - (float) $debts->sum->value)
                    : $working[array_key_last($working)]['net_worth'],
                'net_worth_at_end' => $last['net_worth'],
                'heirs_keep' => $last['net_worth'] - $run['summary']['heir_tax'],
            ],
        ];
    }

    /**
     * What these holdings come to between them at the end of each year, in
     * that year's dollars.
     *
     * @param  Collection<int, Holding>  $holdings
     * @param  list<int>  $years
     * @param  Collection<int, OutlookHolding>  $settings  The outlook's, by holding.
     * @return array<int, float>
     */
    private function yearEnds(Collection $holdings, array $years, Collection $settings): array
    {
        $totals = array_fill_keys($years, 0.0);

        foreach ($holdings as $holding) {
            $setting = $settings->get($holding->id)?->only(['annual_rate', 'monthly_contribution', 'overrides']) ?? [];
            $value = $holding->value;
            $isHeld = $holding->type === 'credit_card' && ($setting['monthly_contribution'] ?? $holding->contribution) <= 0;
            $owed = $holding->is_asset || $isHeld ? [] : $holding->balancesByYear(max($years), $setting);
            $growth = $isHeld ? 1.0 : 1 + ($setting['annual_rate'] ?? $holding->expected_rate) / 100;

            foreach ($years as $year) {
                $value = $owed[$year] ?? (float) ($setting['overrides'][$year] ?? $value * $growth);
                $totals[$year] += $value;
            }
        }

        return $totals;
    }
}
