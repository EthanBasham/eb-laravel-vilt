<?php

namespace App\Services\Finance;

use Illuminate\Support\Arr;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Outlook;
use App\Models\Finance\SocialSecurityStrategy;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;

/**
 * The Retirement Strategizer's withdrawals tab: every saved way of drawing the
 * accounts down, run over the same lifetime so they can be set side by side.
 *
 * A strategy chooses the order the three buckets are emptied in
 * (WithdrawalStrategy::kind), how much a retired year takes (its spending
 * rule), and the outlook it is run on, whose inflation and growth it runs at
 * (the profile's and the holdings' own with none). It can also try a
 * retirement age and a claiming strategy of its own, in place of the
 * profile's age and the Social Security income entered.
 *
 * The figures, and the model's limits, are RetirementEngine's, run with no
 * conversions, so this tab and the conversion tab agree. While working, a
 * year runs on the projection whatever the spending rule: its expenses, tax
 * and the fleet's contributions are met from income, a shortfall is drawn in
 * the strategy's order and a surplus is saved. Once retired, the `fixed` and
 * `percent` rules take a set amount instead — the RMD counts towards it, and
 * is taken in full even when it is more — and what the year leaves to spend
 * is the result.
 *
 * Every figure returned is in today's dollars.
 */
class WithdrawalBoard
{
    /** What a year is shown as, of all the engine gives. */
    private const ROW = [
        'age', 'year', 'is_retired', 'income', 'expenses', 'spendable', 'rmd', 'from_taxable', 'from_roth', 'withdrawn', 'savings_income', 'realised_gain',
        'unmet', 'tax', 'penalty', 'irmaa', 'tax_and_irmaa', 'marginal_rate', 'traditional', 'roth', 'taxable', 'total_balance',
    ];

    /** The same for the whole plan. */
    private const SUMMARY = [
        'withdrawn', 'from_taxable', 'from_traditional', 'from_roth', 'total_rmd', 'spendable', 'least_spendable', 'lifetime_tax', 'penalties', 'irmaa', 'tax_and_irmaa',
        'peak_marginal_rate', 'ending_traditional', 'ending_roth', 'ending_taxable', 'ending_balance', 'short_at_age',
    ];

    public function __construct(
        private Fleet $fleet,
        private RetirementEngine $engine,
        private OutlookBoard $outlooks,
        private SocialSecurityFlows $socialSecurity,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $world = $this->engine->world($user);
        $profile = $world['profile'];
        $flows = $this->fleet->flows($user);
        $holdings = $this->fleet->holdings($user);

        $strategies = WithdrawalStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->with(['outlook.outlookFlows', 'outlook.outlookHoldings', 'socialSecurityStrategy'])->get();

        // Each outlook, retirement age and claiming strategy is worked out
        // once, however many strategies share them.
        $keyOf = fn (WithdrawalStrategy $strategy): string => implode('|', [$strategy->outlook_id, $strategy->retirement_age, $strategy->social_security_strategy_id]);
        $worlds = [];
        $years = [];

        foreach ($strategies as $strategy) {
            $key = $keyOf($strategy);

            if (isset($worlds[$key])) {
                continue;
            }

            $worlds[$key] = $this->engine->world($user, $strategy->outlook, $strategy->retirement_age);
            $claiming = $strategy->socialSecurityStrategy;
            $years[$key] = $this->outlooks->yearly(
                $this->outlooks->plan(
                    $claiming === null ? $flows : $this->socialSecurity->claimedUnder($flows, $claiming, $worlds[$key]['profile']),
                    $holdings, $strategy->outlook, $worlds[$key]['profile'],
                ),
                socialSecurityWhole: true,
            );
        }

        $plans = OperationPlan::namesBy($user, 'withdrawal_strategy_id');
        $total = (float) array_sum($world['balances']);
        $defaultPercent = (float) config('finance.defaults.withdrawal_percent');

        return [
            // Roth accounts whose contributions are not known, for early draws.
            'unknown_roth' => $world['access']['unknown'],
            'profile' => [
                'age' => $profile->age,
                'has_birth_date' => $profile->birth_date !== null,
                'retirement_age' => $profile->retirement_age,
                'rmd_start_age' => $profile->rmd_start_age,
                'life_expectancy' => $world['ages']['last'],
                'inflation_rate' => $profile->inflation_rate,
                'filing_status' => config("finance.tax.filing_statuses.{$world['status']}", $world['status']),
            ],
            'balances' => [...$world['balances'], 'total' => $total],
            'growth_rate' => $world['growth_rate'],
            'tax_year' => (int) config('finance.tax.year'),
            'kinds' => config('finance.withdrawal_strategies'),
            'spending_rules' => config('finance.spending_rules'),
            'fill_rates' => config('finance.conversion_fill_rates'),
            'default_percent' => $defaultPercent,
            // The classic figure on today's balance, to the nearest $100:
            // what a fixed-amount strategy opens on.
            'default_spending_amount' => round($total * $defaultPercent / 100, -2),
            'outlooks' => Outlook::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name'])->values(),
            'social_security_strategies' => SocialSecurityStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name'])->values(),
            // Claiming nothing changes nothing, and the form says so.
            'has_benefit' => $profile->ss_monthly_benefit > 0 || $profile->spouse_ss_monthly_benefit > 0,
            'strategies' => $strategies->map(fn (WithdrawalStrategy $strategy): array => [
                ...$strategy->props,
                // The Operation Plans using it, for a removal to name.
                'plans' => $plans[$strategy->id] ?? [],
                ...$this->simulate($strategy, $worlds[$keyOf($strategy)], $years[$keyOf($strategy)]),
            ])->values(),
        ];
    }

    /**
     * One strategy, year by year, in today's dollars.
     *
     * @param  array<string, mixed>  $world  RetirementEngine::world().
     * @param  array<int, array<string, mixed>>  $years  The projection, keyed by year.
     * @return array{assumptions: array<string, mixed>, rows: list<array<string, float|int|null>>, summary: array<string, float|int|null>}
     */
    public function simulate(WithdrawalStrategy $strategy, array $world, array $years): array
    {
        $run = $this->engine->run($world, $years, withdrawals: $strategy, inTodaysDollars: true);

        return [
            'assumptions' => [
                ...Arr::only($run['assumptions'], ['inflation_rate', 'growth_rate']),
                'outlook_name' => $strategy->outlook?->name,
                // Null when it is the profile's age, or the benefit entered.
                'retirement_age' => $strategy->retirement_age,
                'social_security_name' => $strategy->socialSecurityStrategy?->name,
            ],
            'rows' => array_map(fn (array $row): array => [...Arr::only($row, self::ROW), 'from_traditional' => $row['withdrawal']], $run['rows']),
            'summary' => Arr::only($run['summary'], self::SUMMARY),
        ];
    }
}
