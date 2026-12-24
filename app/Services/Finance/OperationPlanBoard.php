<?php

namespace App\Services\Finance;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\MonteCarloRun;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Outlook;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\Finance\RealEstatePlan;
use App\Models\Finance\RealEstateStrategy;
use App\Models\Finance\SavingsStrategy;
use App\Models\Finance\Scenario;
use App\Models\Finance\SocialSecurityStrategy;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use Closure;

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
 * Someone retiring before 59½ lives on what the accounts give without a
 * penalty until then, and bridge() says how far that goes. The cash reserve is
 * spent after everything else, so it is not in it.
 *
 * What heirs keep takes the income tax on inherited traditional money off,
 * and nothing for unsold gains, whose basis steps up.
 */
class OperationPlanBoard
{
    /** What is saved a month is searched for in steps of this many dollars. */
    private const SAVING_STEP = 25;

    public function __construct(
        private Fleet $fleet,
        private OutlookBoard $outlooks,
        private PlanMarkets $markets,
        private PlanPurchases $purchases,
        private PropertyEvents $properties,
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
        $plans = $this->plans($user);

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
     * The youngest age each plan could retire at and still have its money
     * last, everything else about it left as it is: a year sooner and it runs
     * out. Found by halving, so it takes the longer a plan is worked to last
     * longer. Every age is a run of the plan, so it is the page's to ask for
     * once it has drawn (Inertia::defer).
     *
     * `age` is null when there is none to give, and `status` says why:
     * `retired` already, `never` at any age, or spending a `share` of what is
     * left, which cannot run out. `now` is an age found at once. `bridge` is
     * bridge() of the plan retired at that age, and `odds` how often it lasts
     * then across many markets (PlanMarkets).
     *
     * @return array<int, array{age: int|null, status: string, lacks_premium: bool, bridge: array<string, mixed>|null, odds: array{success_rate: float, typical_short_age: int|null}|null}> By plan.
     */
    public function earliestRetirements(User $user): array
    {
        $flows = $this->fleet->flows($user);
        $realEstate = RealEstatePlan::for($user);
        $settings = MonteCarloRun::for($user);
        // By outlook and claim, which plans share.
        $projections = [];

        return $this->plans($user)->mapWithKeys(function (OperationPlan $plan) use ($user, $flows, $realEstate, $settings, &$projections): array {
            $ages = $this->world($user, $plan, $plan->retirement_age)['ages'];
            $none = fn (string $status): array => [$plan->id => ['age' => null, 'status' => $status, 'lacks_premium' => false, 'bridge' => null, 'odds' => null]];

            if ($ages['retirement'] <= $ages['now']) {
                return $none('retired');
            }

            if ($plan->withdrawalStrategy?->spending_rule === 'percent') {
                return $none('share');
            }

            $projections["{$plan->outlook_id}-{$plan->social_security_strategy_id}"] ??= $this->eitherSideOfRetiring($user, $plan, $flows, $ages);
            $retiringAt = $this->retiringAt($user, $plan, $realEstate, $projections["{$plan->outlook_id}-{$plan->social_security_strategy_id}"]);
            $lasts = fn (int $age): bool => $retiringAt($age)[1]['plan']()['summary']['short_at_age'] === null;
            $found = function (int $age) use ($plan, $ages, $settings, $retiringAt): array {
                [$world, $run] = $retiringAt($age);

                return [$plan->id => [
                    'age' => $age,
                    'status' => $age === $ages['now'] ? 'now' : 'found',
                    'lacks_premium' => $plan->health_premium === null && $age < RetirementEngine::MEDICARE_AGE,
                    'bridge' => $run['plan']()['summary']['bridge'],
                    'odds' => $this->markets->odds($run, $world, $settings, $this->engine->inflationRate($world)),
                ]];
            };

            if ($lasts($ages['now'])) {
                return $found($ages['now']);
            }

            if (! $lasts($ages['last'])) {
                return $none('never');
            }

            return $found(self::least($ages['now'], $ages['last'], $lasts));
        })->all();
    }

    /**
     * The youngest age a plan could retire at and still have its money last in
     * so many markets out of a hundred, not only a steady one. Found by
     * halving, each age tried being a few hundred runs of the plan: for a
     * person to ask for, a plan at a time.
     *
     * `status` is as in earliestRetirements(), and `sooner` the share of
     * markets it lasts in retired a year before, or null if that is past.
     *
     * @return array{percent: int, status: string, age: int|null, success_rate: float|null, sooner: float|null, best: float|null, bridge: array<string, mixed>|null, lacks_premium: bool} `best` is the share it reaches working to the end, where even that is not enough.
     */
    public function earliestLastingIn(User $user, OperationPlan $plan, int $percent): array
    {
        $plan = $this->plans($user)->findOrFail($plan->id);
        $ages = $this->world($user, $plan, $plan->retirement_age)['ages'];
        $result = ['percent' => $percent, 'status' => 'found', 'age' => null, 'success_rate' => null, 'sooner' => null, 'best' => null, 'bridge' => null, 'lacks_premium' => false];

        if ($ages['retirement'] <= $ages['now']) {
            return [...$result, 'status' => 'retired'];
        }

        if ($plan->withdrawalStrategy?->spending_rule === 'percent') {
            return [...$result, 'status' => 'share'];
        }

        $settings = MonteCarloRun::for($user);
        $retiringAt = $this->retiringAt($user, $plan, RealEstatePlan::for($user), $this->eitherSideOfRetiring($user, $plan, $this->fleet->flows($user), $ages));
        $rates = [];
        $rateAt = function (int $age) use ($retiringAt, $settings, &$rates): float {
            [$world, $run] = $retiringAt($age);

            return $rates[$age] ??= $this->markets->odds($run, $world, $settings, $this->engine->inflationRate($world))['success_rate'];
        };

        if ($rateAt($ages['now']) >= $percent) {
            $age = $ages['now'];
        } elseif ($rateAt($ages['last']) < $percent) {
            return [...$result, 'status' => 'never', 'best' => $rates[$ages['last']]];
        } else {
            $age = self::least($ages['now'], $ages['last'], fn (int $age): bool => $rateAt($age) >= $percent);
        }

        return [
            ...$result,
            'status' => $age === $ages['now'] ? 'now' : 'found',
            'age' => $age,
            'success_rate' => $rates[$age],
            'sooner' => $rates[$age - 1] ?? null,
            'bridge' => $retiringAt($age)[1]['plan']()['summary']['bridge'],
            'lacks_premium' => $plan->health_premium === null && $age < RetirementEngine::MEDICARE_AGE,
        ];
    }

    /**
     * A plan's projection working for good, and retired already: any age is
     * the first until it comes and the second from then on.
     *
     * @param  Collection<int, Flow>  $flows
     * @param  array<string, mixed>  $ages
     * @return array{working: Collection<int, array<string, mixed>>, retired: Collection<int, array<string, mixed>>}
     */
    private function eitherSideOfRetiring(User $user, OperationPlan $plan, Collection $flows, array $ages): array
    {
        return array_map(function (int $age) use ($user, $plan, $flows): Collection {
            $profile = $this->world($user, $plan, $age)['profile'];

            return $this->project($plan, $flows, $this->fleet->holdings($user, $profile), $profile);
        }, ['working' => $ages['last'] + 1, 'retired' => $ages['now']]);
    }

    /**
     * Gives a plan's world and runner() retired at an age, without
     * projecting it afresh.
     *
     * @param  array{working: Collection<int, array<string, mixed>>, retired: Collection<int, array<string, mixed>>}  $projections  From eitherSideOfRetiring().
     * @return Closure(int): array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function retiringAt(User $user, OperationPlan $plan, RealEstatePlan $realEstate, array $projections): Closure
    {
        return function (int $age) use ($user, $plan, $realEstate, $projections): array {
            $world = $this->world($user, $plan, $age);
            $rows = self::retiringIn($world['profile']->retirement_year, $projections['working'], $projections['retired']);

            return [$world, $this->runner($plan, $realEstate, $world, $this->fleet->holdings($user, $world['profile']), $rows, withScenarios: true)];
        };
    }

    /**
     * Each plan through many markets, its scenarios with it: see
     * PlanMarkets::spread(). `spends_share` marks one that spends a share of
     * what is left, whose money lasts in any market and whose spending is what
     * gives. A few hundred runs a plan, so for once the page has drawn.
     *
     * @return array<int, array<string, mixed>> By plan.
     */
    public function acrossMarkets(User $user): array
    {
        return $this->plans($user)->mapWithKeys(fn (OperationPlan $plan): array => [$plan->id => [
            ...$this->asPlanned($user, $plan)['markets'],
            'spends_share' => $plan->withdrawalStrategy?->spending_rule === 'percent',
        ]])->all();
    }

    /**
     * What a plan expects from here: today's money and net worth, its years
     * and how far markets may carry it from them. What following one keeps
     * (PlanTracker).
     *
     * `even` is its first year with nothing in it that has a date, neither a
     * scenario nor a one-time amount; `behind` is that with the one-time
     * amounts whose day has gone by.
     *
     * @return array{opening_money: float, opening_net_worth: float, inflation_rate: float, growth_rate: float, even: array<string, mixed>, behind: array<string, mixed>, rows: list<array<string, mixed>>, balances: list<array{age: int, p10: float, p50: float, p90: float}>}
     */
    public function forecast(User $user, OperationPlan $plan): array
    {
        $plan = $this->plans($user)->findOrFail($plan->id);
        ['world' => $world, 'holdings' => $holdings, 'projected' => $projected, 'planned' => $planned, 'markets' => $markets] = $this->asPlanned($user, $plan);
        $realEstate = RealEstatePlan::for($user);
        $oneTime = $this->fleet->flowLeaves($this->fleet->flows($user))->where('frequency', 'once');
        $firstWithout = function (Collection $flows) use ($plan, $realEstate, $world, $holdings, $projected): array {
            $left = $flows->pluck('id')->flip();
            $rows = $projected->map(fn (array $row): array => $left->has($row['id']) || $left->has($row['percent_of_id'] ?? '')
                ? ScenarioEvents::scaled($row, fn (): float => 0.0)
                : $row);

            return $this->run($plan, $realEstate, $world, $holdings, $rows, withScenarios: false)['rows'][0];
        };

        return [
            'opening_money' => array_sum($world['balances']) + $world['reserve'],
            'opening_net_worth' => $this->fleet->totals($holdings)['net_worth'],
            ...Arr::only($planned['assumptions'], ['inflation_rate', 'growth_rate']),
            'even' => $firstWithout($oneTime),
            'behind' => $firstWithout($oneTime->reject(fn (Flow $flow): bool => $flow->starts_on?->lt(today()) ?? false)),
            'rows' => $planned['rows'],
            'balances' => $markets['balances'],
        ];
    }

    /**
     * A plan as it is set, its scenarios with it, run steady and through many
     * markets.
     *
     * @return array{world: array<string, mixed>, holdings: Collection<int, Holding>, projected: Collection<int, array<string, mixed>>, planned: array<string, mixed>, markets: array<string, mixed>}
     */
    private function asPlanned(User $user, OperationPlan $plan): array
    {
        $settings = MonteCarloRun::for($user);
        $world = $this->world($user, $plan, $plan->retirement_age);
        $holdings = $this->fleet->holdings($user, $world['profile']);
        $projected = $this->project($plan, $this->fleet->flows($user), $holdings, $world['profile']);
        $run = $this->runner($plan, RealEstatePlan::for($user), $world, $holdings, $projected, withScenarios: true);
        $steady = $run['market'](['shocks' => [], 'inflation' => []])['rows'];
        $planned = $run['plan']();
        // What a year has to spend beside what is said to be for living on.
        $beside = array_map(fn (array $row, array $year): float => $row['spendable'] - $year['spent'], $steady, $planned['rows']);
        $markets = [
            ...$this->markets->spread($run, $world, $settings, $this->engine->inflationRate($world), $beside),
            'return_volatility' => $settings->return_volatility,
        ];

        return compact('world', 'holdings', 'projected', 'planned', 'markets');
    }

    /**
     * The least whole number that is enough, found by halving between one
     * that is not and one that is.
     *
     * @param  callable(int): bool  $isEnough
     */
    private static function least(int $short, int $enough, callable $isEnough): int
    {
        while ($enough - $short > 1) {
            $middle = intdiv($short + $enough, 2);
            [$short, $enough] = $isEnough($middle) ? [$short, $middle] : [$middle, $enough];
        }

        return $enough;
    }

    /**
     * What it would take for a plan to last, retired at an age: each of three
     * changes on its own, from next January, or null where even the most of it
     * is not enough.
     *
     *  - `save`: this much more a month until then, in today's dollars, after
     *    tax, into taxable savings. No more than the household is paid.
     *  - `spend`: this percentage less on living from next year on.
     *  - `spend_retired`: the same, but only once retired.
     *
     * Living is what is spent day to day: loan payments, rentals, health
     * insurance and scenarios stay as they are, and a plan that buys rentals
     * buys the same ones. Where a withdrawal strategy
     * sets what is taken a retired year, the percentage comes off that.
     *
     * Someone retired already keeps the age they have. `status` is `lasts` if
     * nothing is needed, `share` if a share of what is left is spent, which
     * cannot run out, or `short`.
     *
     * @return array<string, mixed>
     */
    public function reaching(User $user, OperationPlan $plan, int $age): array
    {
        $plan = $this->plans($user)->findOrFail($plan->id);
        $now = $this->world($user, $plan, $plan->retirement_age)['ages'];
        $world = $this->world($user, $plan, $now['retirement'] <= $now['now'] ? $plan->retirement_age : $age);
        $ages = $world['ages'];
        $holdings = $this->fleet->holdings($user, $world['profile']);
        $rows = $this->project($plan, $this->fleet->flows($user), $holdings, $world['profile']);
        $run = $this->runner($plan, RealEstatePlan::for($user), $world, $holdings, $rows, withScenarios: true);
        $try = $run['plan'];
        $lasts = fn (Closure $adjust): bool => $try($adjust)['summary']['short_at_age'] === null;

        $asPlanned = $try();
        $summary = $asPlanned['summary'];
        $isShare = $plan->withdrawalStrategy?->spending_rule === 'percent';
        $working = array_filter($asPlanned['rows'], fn (array $row): bool => ! $row['is_retired'] && $row['year'] > now()->year);
        $result = [
            'age' => $ages['retirement'],
            'status' => $isShare ? 'share' : ($summary['short_at_age'] === null ? 'lasts' : 'short'),
            'short_at_age' => $summary['short_at_age'],
            'bridge' => $summary['bridge'],
            // How often it lasts as it stands, across many markets.
            'odds' => $isShare ? null : $this->markets->odds($run, $world, MonteCarloRun::for($user), $this->engine->inflationRate($world)),
            'lacks_premium' => $plan->health_premium === null && max($ages['now'], $ages['retirement']) < RetirementEngine::MEDICARE_AGE,
            // The years there are left to save more in.
            'working_years' => count($working),
            'save' => null,
            'spend' => null,
            'spend_retired' => null,
        ];

        if ($result['status'] !== 'short') {
            return $result;
        }

        $saving = fn (int $steps): Closure => $this->savingMore($world, $steps * self::SAVING_STEP);
        $most = $working === [] ? 0 : (int) floor(max(array_column($working, 'income')) / 12 / self::SAVING_STEP);

        if ($most > 0 && $lasts($saving($most))) {
            $result['save'] = self::least(0, $most, fn (int $steps): bool => $lasts($saving($steps))) * self::SAVING_STEP;
        }

        foreach (['spend' => $working === [] ? null : false, 'spend_retired' => true] as $key => $retiredOnly) {
            $cuts = [];
            $spending = function (int $percent) use ($plan, $world, $retiredOnly, &$cuts): Closure {
                return $this->spendingLess($plan, $world, $percent / 100, (bool) $retiredOnly, $cuts);
            };

            // With no years left to work, the two are the same.
            if ($retiredOnly === null || ! $lasts($spending(100))) {
                continue;
            }

            $percent = self::least(0, 100, fn (int $percent): bool => $lasts($spending($percent)));
            $try($spending($percent));
            // What it comes to in the first year of it.
            $result[$key] = ['percent' => $percent, 'monthly' => round((array_values($cuts)[0] ?? 0.0) / 12)];
        }

        return $result;
    }

    /**
     * Puts so much more a month, in today's dollars, into savings in each
     * working year from the next: money in hand that is not taxed again.
     *
     * @param  array<string, mixed>  $world
     * @return Closure(array<int, array<string, mixed>>, Collection<int, array<string, mixed>>): array<int, array<string, mixed>>
     */
    private function savingMore(array $world, float $monthly): Closure
    {
        return function (array $years) use ($world, $monthly): array {
            foreach (array_keys($years) as $year) {
                if ($year > now()->year && $year < $world['profile']->retirement_year) {
                    $years[$year]['income'] += 12 * $monthly * $this->pricesIn($year, $world);
                }
            }

            return $years;
        };
    }

    /**
     * Takes a share off what living costs in each year from the next, or in
     * the retired ones alone.
     *
     * @param  array<string, mixed>  $world
     * @param  array<int, float>  $cuts  Filled with what came off each year, in today's dollars.
     * @return Closure(array<int, array<string, mixed>>, Collection<int, array<string, mixed>>): array<int, array<string, mixed>>
     */
    private function spendingLess(OperationPlan $plan, array $world, float $share, bool $retiredOnly, array &$cuts): Closure
    {
        $set = $plan->withdrawalStrategy?->spending_rule === 'fixed' ? $plan->withdrawalStrategy->spending_amount ?? 0.0 : null;

        return function (array $years, Collection $rows) use ($world, $share, $retiredOnly, $set, &$cuts): array {
            $cuts = [];
            $living = $this->livingCosts($rows);

            foreach (array_keys($years) as $year) {
                $isRetired = $year >= $world['profile']->retirement_year;

                if ($year <= now()->year || ($retiredOnly && ! $isRetired)) {
                    continue;
                }

                $prices = $this->pricesIn($year, $world);
                $cut = $share * ($isRetired && $set !== null ? $set * $prices : $living[$year] ?? 0.0);

                if ($isRetired && $set !== null) {
                    // The engine takes the set amount and these on top of it.
                    $years[$year]['extra_costs'] = ($years[$year]['extra_costs'] ?? 0.0) - $cut;
                } else {
                    $years[$year]['expenses'] -= $cut;
                }

                $cuts[$year] = $cut / $prices;
            }

            return $years;
        };
    }

    /**
     * What each year's living costs that could be cut: no loan's payment, no
     * rental's cost and nothing a scenario brings.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, float>
     */
    private function livingCosts(Collection $rows): array
    {
        $rented = self::rentedYears($rows);
        $costs = [];

        foreach ($rows->where('direction', 'expense') as $row) {
            if (($row['is_loan'] ?? false) || $row['category'] === 'scenario') {
                continue;
            }

            foreach ($row['series'] as $point) {
                if (! isset($rented[$row['property'] ?? ''][$point['year']])) {
                    $costs[$point['year']] = ($costs[$point['year']] ?? 0.0) + $point['amount'];
                }
            }
        }

        return $costs;
    }

    /**
     * What a dollar today has become by a year, at the plan's inflation.
     *
     * @param  array<string, mixed>  $world
     */
    private function pricesIn(int $year, array $world): float
    {
        return (1 + $this->engine->inflationRate($world) / 100) ** ($year - now()->year);
    }

    /**
     * A projection with work ending in a year, from one where it never does
     * and one where it has: each year is one or the other.
     *
     * @param  Collection<int, array<string, mixed>>  $working
     * @param  Collection<int, array<string, mixed>>  $retired
     * @return Collection<int, array<string, mixed>>
     */
    private static function retiringIn(int $year, Collection $working, Collection $retired): Collection
    {
        return $working->map(fn (array $row, int $index): array => [
            ...$row,
            'series' => array_map(fn (array $point, array $after): array => $point['year'] < $year ? $point : $after, $row['series'], $retired[$index]['series']),
        ]);
    }

    /** @return Collection<int, OperationPlan> */
    private function plans(User $user): Collection
    {
        return OperationPlan::query()->onlyOwnedBy($user)->inDefaultOrder()
            ->with(['outlook.outlookFlows', 'outlook.outlookHoldings', 'socialSecurityStrategy', 'withdrawalStrategy', 'conversionStrategy', 'savingsStrategy.steps', 'realEstateStrategy', 'scenarios.replacesFlow', 'scenarios.lostFlow'])
            ->get();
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
            $world = $this->world($user, $plan, $plan->retirement_age);
            $holdings = $this->fleet->holdings($user, $world['profile']);
            $projected = $this->project($plan, $flows, $holdings, $world['profile']);
            $without = $this->run($plan, $realEstate, $world, $holdings, $projected, withScenarios: false);
            $settings = [
                ...$plan->props,
                'scenario_ids' => $plan->scenarios->modelKeys(),
                // Retired with no Medicare yet, and nothing said of a premium.
                'needs_premium' => $plan->health_premium === null && max($world['ages']['now'], $world['ages']['retirement']) < RetirementEngine::MEDICARE_AGE,
            ];

            if ($plan->scenarios->every->is_past) {
                return [...$settings, 'without' => null, ...$without];
            }

            return [
                ...$settings,
                'without' => $without['summary'],
                ...$this->run($plan, $realEstate, $world, $holdings, $projected, withScenarios: true),
            ];
        })->values();
    }

    /**
     * The engine's world under a plan's outlook, retiring at an age, with the
     * cash it leaves for last.
     *
     * @return array<string, mixed>
     */
    private function world(User $user, OperationPlan $plan, ?int $retirementAge): array
    {
        $world = $this->engine->world($user, $plan->outlook, $retirementAge);
        $world['reserve'] = (float) $this->fleet->leaves($this->fleet->holdings($user, $world['profile']))->filter(self::isReserve(...))->sum->value;

        return $plan->savingsStrategy === null ? $world : $this->engine->openedBy($world, $this->savings->paidAtTheEnd($world, $plan->savingsStrategy));
    }

    /** Whether a holding is money that could be spent: an account a plan draws on, or its reserve. */
    public static function isMoney(Holding $holding): bool
    {
        return $holding->is_investable || self::isReserve($holding);
    }

    private static function isReserve(Holding $holding): bool
    {
        return $holding->is_asset && ! $holding->is_investable && config("finance.holding_types.{$holding->type}.group") === 'Cash';
    }

    /**
     * What comes in and goes out under a plan's outlook and claim, before its
     * scenarios. From next year, a rent already coming in loses the vacancy
     * its flotilla records, and what is paid as a share of it falls too.
     *
     * @param  Collection<int, Flow>  $flows
     * @param  Collection<int, Holding>  $holdings
     * @return Collection<int, array<string, mixed>>
     */
    private function project(OperationPlan $plan, Collection $flows, Collection $holdings, Profile $profile): Collection
    {
        $claim = $plan->socialSecurityStrategy;
        $rows = $this->outlooks->plan($claim === null ? $flows : $this->socialSecurity->claimedUnder($flows, $claim, $profile), $holdings, $plan->outlook, $profile);
        $vacancies = $this->fleet->leaves($holdings)->filter(fn (Holding $holding): bool => (float) $holding->flotilla?->vacancy_rate > 0)
            ->mapWithKeys(fn (Holding $holding): array => [$holding->property_key => $holding->flotilla->vacancy_rate]);
        $lost = $rows->filter(fn (array $row): bool => ($row['is_rental'] ?? false) && $vacancies->has($row['property']))
            ->mapWithKeys(fn (array $row): array => [$row['id'] => $vacancies[$row['property']] / 100]);

        return $rows->map(function (array $row) use ($lost): array {
            $share = $lost[$row['id']] ?? $lost[$row['percent_of_id'] ?? ''] ?? null;

            return $share === null ? $row : ScenarioEvents::scaled($row, fn (int $year, float $amount): float => $year > now()->year ? $amount * (1 - $share) : $amount);
        });
    }

    /**
     * One run of a plan, with its scenarios or without.
     *
     * @param  array<string, mixed>  $world  From world().
     * @param  Collection<int, Holding>  $holdings
     * @param  Collection<int, array<string, mixed>>  $rows  From project().
     * @return array<string, mixed> As withNetWorth() gives it.
     */
    private function run(OperationPlan $plan, RealEstatePlan $realEstate, array $world, Collection $holdings, Collection $rows, bool $withScenarios): array
    {
        return $this->runner($plan, $realEstate, $world, $holdings, $rows, $withScenarios)['plan']();
    }

    /**
     * A plan ready to run, as often as there are changes to try on it. What
     * it buys is settled before any change: money a change frees is kept, and
     * buys no more rentals.
     *
     * @param  array<string, mixed>  $world  From world().
     * @param  Collection<int, Holding>  $holdings
     * @param  Collection<int, array<string, mixed>>  $rows  From project().
     * @return array{plan: Closure(Closure|null=): array<string, mixed>, market: Closure(array{shocks: array<int, float>, inflation: array<int, float>}): array<string, mixed>, inputs: string} `plan` may be given a change, which turns the plan's years, and the rows behind them, into its own; `market` is given one, and gives the engine's bare run through it in today's dollars; `inputs` is a fingerprint of all that run reads.
     */
    private function runner(OperationPlan $plan, RealEstatePlan $realEstate, array $world, Collection $holdings, Collection $rows, bool $withScenarios): array
    {
        $profile = $world['profile'];
        $leaves = $this->fleet->leaves($holdings);
        $besides = $leaves->reject(fn (Holding $holding): bool => self::isReserve($holding) || $holding->is_investable);
        $health = $this->healthCosts($plan, $world);
        $events = $withScenarios && ! $plan->scenarios->every->is_past ? $this->scenarios->apply($rows, $plan->scenarios, $profile, $leaves, $plan->outlook) : null;
        $rows = $events['rows'] ?? $rows;
        $saving = $plan->savingsStrategy === null ? null : $this->savings->apply($world, $rows, $plan->savingsStrategy, $events['contribution_shares'] ?? []);
        $rows = $saving['rows'] ?? $rows;
        $yearsOf = fn (Collection $rows, ?array $rentals): array => $this->years($rows, $health, $events, $saving['years'] ?? [], $rentals);
        $simulate = fn (array $years, bool $inTodaysDollars, ?array $path = null): array => $this->engine->run($world, $years, $plan->conversionStrategy, $plan->withdrawalStrategy, $path, $inTodaysDollars);
        $rentals = $plan->realEstateStrategy === null ? null : $this->purchases->apply(
            $rows, $plan->realEstateStrategy, $realEstate, $profile, $this->rentalCosts($rows, $leaves), $plan->purchase_cushion ?? 0.0,
            fn (array $rentals): array => array_column($simulate($yearsOf($rentals['rows'], $rentals), false)['rows'], 'taxable', 'year'),
        );
        $rows = $rentals['rows'] ?? $rows;
        $planned = $yearsOf($rows, $rentals);

        return [
            'plan' => function (?Closure $adjust = null) use ($plan, $world, $besides, $health, $leaves, $rows, $planned, $simulate, $events, $rentals): array {
                $years = $adjust === null ? $planned : $adjust($planned, $rows);

                return $this->withNetWorth($simulate($years, true), $world, $besides, $plan->outlook, $health, $this->unearned($rows, $years, $leaves), $events, $rentals);
            },
            'market' => fn (array $path): array => $simulate($planned, true, $path),
            // Everything the engine is given, the tax tables being the profile's.
            'inputs' => hash('sha256', serialize([
                collect($world)->except(['profile', 'federal', 'tax_on'])->all(), $profile->getAttributes(), $planned,
                $plan->conversionStrategy?->getAttributes(), $plan->withdrawalStrategy?->getAttributes(),
            ])),
        ];
    }

    /**
     * What each year's rentals leave once their costs and loans are paid, and
     * what living costs beside them, in that year's dollars: what passive
     * income is read from. Living is as projected, whatever a spending rule
     * would have a retired year spend, with health insurance, scenarios and
     * the premiums a paycheck pays in it.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $years  From years(), of the same rows.
     * @param  Collection<int, Holding>  $holdings
     * @return list<array{year: int, rent: float, living: float}>
     */
    private function unearned(Collection $rows, array $years, Collection $holdings): array
    {
        $costs = $this->rentalCosts($rows, $holdings);
        $rents = [];

        // Dividends or interest entered as an income count with the rents.
        foreach ($rows->filter(fn (array $row): bool => $row['is_rental'] || $row['category'] === 'investment') as $row) {
            foreach ($row['series'] as $point) {
                $rents[$point['year']] = ($rents[$point['year']] ?? 0.0) + $point['amount'];
            }
        }

        return array_map(fn (array $figures, int $year): array => [
            'year' => $year,
            'rent' => ($rents[$year] ?? 0.0) - ($costs[$year] ?? 0.0),
            'living' => $figures['expenses'] + ($figures['payroll_spending'] ?? 0.0) - ($costs[$year] ?? 0.0),
        ], $years, array_keys($years));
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
                'extra_costs' => ($figures['extra_costs'] ?? 0.0) + ($events['costs'][$year] ?? 0.0) + ($events['covered_by_rent'][$year] ?? 0.0),
                'windfall' => $events['windfalls'][$year] ?? [],
                'contribution_share' => $events['contribution_shares'][$year] ?? 1.0,
            ];
        }

        return $years;
    }

    /**
     * What the rentals already owned cost in each year they are rented, their
     * loans' payments included: what a reserve for them is measured by.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Collection<int, Holding>  $holdings
     * @return array<int, float>
     */
    private function rentalCosts(Collection $rows, Collection $holdings): array
    {
        $rented = self::rentedYears($rows);
        $loans = $holdings->reject->is_asset->mapWithKeys(fn (Holding $holding): array => [$holding->id => $holding->property_key]);
        $costs = [];

        foreach ($rows->where('direction', 'expense') as $row) {
            $property = $row['property'] ?? $loans->get($row['holding_id'] ?? '') ?? '';

            foreach ($row['series'] as $point) {
                if (isset($rented[$property][$point['year']])) {
                    $costs[$point['year']] = ($costs[$point['year']] ?? 0.0) + $point['amount'];
                }
            }
        }

        return $costs;
    }

    /**
     * Each rental's years with rent: a home may be rented out later on.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, array<int, true>> By property and year.
     */
    private static function rentedYears(Collection $rows): array
    {
        $rented = [];

        foreach ($rows->where('is_rental', true) as $row) {
            foreach ($row['series'] as $point) {
                if ($point['amount'] > 0) {
                    $rented[$row['property']][$point['year']] = true;
                }
            }
        }

        return $rented;
    }

    /**
     * How far the money that owes no penalty goes toward 59½: what a plan
     * retires with of it, the age it is gone at (null if it gets there), what
     * then has to be taken early, and the penalties on that. Null for a plan
     * with no retired year before then.
     *
     * @param  list<array<string, mixed>>  $retired  The engine's retired rows.
     * @return array{opens_with: float, gone_at_age: int|null, early: float, penalties: float}|null
     */
    private static function bridge(array $retired): ?array
    {
        $before = array_filter($retired, fn (array $row): bool => $row['age'] < RetirementEngine::PENALTY_FREE_AGE);

        if ($before === []) {
            return null;
        }

        $gone = array_filter($before, fn (array $row): bool => $row['early'] > 1 || $row['is_short']);

        return [
            'opens_with' => $before[array_key_first($before)]['accessible'],
            'gone_at_age' => $gone === [] ? null : $gone[array_key_first($gone)]['age'],
            'early' => array_sum(array_column($before, 'early')),
            'penalties' => array_sum(array_column($before, 'penalty')),
        ];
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
            // What can be sold, or rented out if it is not already.
            'properties' => $this->fleet->leaves($this->fleet->holdings($user))->where('type', 'real_estate')->map(fn (Holding $holding): array => [
                'id' => $holding->id,
                'name' => $holding->name,
                // For tax: null when it is not recorded, and has to be asked for.
                'cost' => $holding->flotilla?->cost_basis,
                'is_rented' => $holding->is_rented,
            ])->values(),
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
     * @param  list<array{year: int, rent: float, living: float}>  $unearned  From unearned().
     * @param  array<string, mixed>|null  $events  From ScenarioEvents::apply().
     * @param  array<string, mixed>|null  $rentals  From PlanPurchases::apply().
     * @return array{assumptions: array<string, mixed>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function withNetWorth(array $run, array $world, Collection $besides, ?Outlook $outlook, array $health, array $unearned, ?array $events = null, ?array $rentals = null): array
    {
        $years = array_column($run['rows'], 'year');
        $unearned = array_column($unearned, null, 'year');
        $settings = $outlook?->outlookHoldings->keyBy('holding_id') ?? collect();
        [$assets, $debts] = $besides->partition(fn (Holding $holding): bool => $holding->is_asset);
        $property = $this->properties->yearEnds($assets, $years, $settings);
        $owed = $this->properties->yearEnds($debts, $years, $settings);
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

            $living = round(($unearned[$row['year']]['living'] ?? 0.0) / $prices);
            $passive = round(($unearned[$row['year']]['rent'] ?? 0.0) / $prices) + $row['savings_income'];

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
                // Every rental's rent after its costs and loans, with what taxable
                // savings pay out, before tax; and what living costs beside them.
                'passive' => $passive,
                'living' => $living,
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

        $covered = array_values(array_filter($rows, fn (array $row): bool => $row['passive'] >= $row['living']));
        $first = $covered[0] ?? null;

        return [
            'assumptions' => [
                'inflation_rate' => $run['assumptions']['inflation_rate'],
                'growth_rate' => $run['assumptions']['growth_rate'],
                'retirement_age' => $world['ages']['retirement'],
            ],
            'rows' => $rows,
            // What scenarios sell or rent out, in today's dollars.
            'properties' => array_map(fn (array $event): array => array_map(fn (mixed $figure): mixed => is_float($figure) ? round($figure) : $figure, $event), $events['properties'] ?? []),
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
                'bridge' => self::bridge(array_values(array_filter($run['rows'], fn (array $row): bool => $row['is_retired']))),
                // The first year passive income covers living, and whether every year after does.
                'passive_age' => $first['age'] ?? null,
                'passive_year' => $first['year'] ?? null,
                'passive_holds' => $first !== null && count($covered) === $last['year'] - $first['year'] + 1,
                // The share it covers, as a percentage, in the first retired year.
                'passive_share' => $retired === [] || $retired[0]['living'] <= 0 ? null : max(0.0, round(100 * $retired[0]['passive'] / $retired[0]['living'])),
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
}
