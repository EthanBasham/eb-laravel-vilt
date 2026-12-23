<?php

namespace App\Services\Finance;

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
 * It is the conversion tab's model with the conversions taken out, and reads
 * the same household (ConversionBoard::world()), so the two tabs agree:
 *
 *  - Three buckets — taxable savings, traditional, Roth — each growing at
 *    what its own holdings expect under the outlook.
 *  - Each year's income and expenses, loan payments among them, come from
 *    the projection, before tax.
 *    The RMD and anything drawn from traditional are ordinary income, and the
 *    year is taxed whole on tables raised by the outlook's inflation rate.
 *  - While working, the year runs on the projection whatever the rule: its
 *    expenses, tax and the fleet's contributions are met from income, a
 *    shortfall is drawn in the strategy's order and a surplus is saved.
 *  - Once retired, the `projection` rule does the same without the
 *    contributions. The `fixed` and `percent` rules instead take a set amount
 *    from the accounts — the RMD counts towards it, and is taken in full even
 *    when it is more — and what the year leaves to spend is the result.
 *  - Money taken from traditional before 59½ owes the 10% penalty. IRMAA is
 *    charged from 65 on the income of two years before.
 *  - Money moves at mid-year, as in ConversionBoard: the opening balance
 *    grows the whole year, and what is drawn, saved or contributed during
 *    it grows half a year. The RMD is taken at the start.
 *  - Taxable savings are taxed as ConversionBoard taxes them: their
 *    interest and dividends each year, on the balance the year opens with,
 *    and the gain in whatever is sold, against a basis that starts as the
 *    opening balance.
 *  - Social Security is taxed as ConversionBoard taxes it: by the
 *    provisional-income test, each year, on everything else that year
 *    brings in, so a draw from traditional can make more of it taxable.
 *
 * Every figure returned is in today's dollars.
 */
class WithdrawalBoard
{
    /** Medicare, and so IRMAA, begins here. */
    private const MEDICARE_AGE = 65;

    /** A year's premium is set by the income of this many years before. */
    private const IRMAA_LOOKBACK = 2;

    /** The first age, counted as the year turned, free of the early-withdrawal penalty (59½). */
    private const PENALTY_FREE_AGE = 60;

    /** The additional tax on an early withdrawal from a traditional account. */
    private const EARLY_PENALTY = 0.10;

    public function __construct(
        private Fleet $fleet,
        private ConversionBoard $conversions,
        private OutlookBoard $outlooks,
        private SocialSecurityFlows $socialSecurity,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $world = $this->conversions->world($user);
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

            $worlds[$key] = $this->conversions->world($user, $strategy->outlook, $strategy->retirement_age);
            $claiming = $strategy->socialSecurityStrategy;
            $years[$key] = $this->outlooks->yearly(
                $this->outlooks->plan(
                    $claiming === null ? $flows : $this->socialSecurity->claimedUnder($flows, $claiming, $worlds[$key]['profile']),
                    $holdings, $strategy->outlook, $worlds[$key]['profile'],
                ),
                socialSecurityWhole: true,
            );
        }

        $total = (float) array_sum($world['balances']);
        $defaultPercent = (float) config('finance.defaults.withdrawal_percent');

        return [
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
                ...$this->simulate($strategy, $worlds[$keyOf($strategy)], $years[$keyOf($strategy)]),
            ])->values(),
        ];
    }

    /**
     * One strategy, year by year.
     *
     * @param  array<string, mixed>  $world  ConversionBoard::world().
     * @param  array<int, array{year: int, age: int, income: float, expenses: float, taxed: array<string, float>}>  $years  The projection, keyed by year.
     * @return array{assumptions: array<string, mixed>, rows: list<array<string, float|int|null>>, summary: array<string, float|int|null>}
     */
    public function simulate(WithdrawalStrategy $strategy, array $world, array $years): array
    {
        ['status' => $status, 'ages' => $ages, 'federal' => $federal, 'tax_on' => $taxOn, 'divisors' => $divisors] = $world;

        $inflationRate = $this->conversions->inflationRate($world);
        $growthRates = $world['growth_rates'];
        $growth = array_map(fn (float $rate): float => 1 + max(-95.0, $rate) / 100, $growthRates);
        // Half a year's growth, for money that moves during the year.
        $halfGrowth = array_map(sqrt(...), $growth);
        // What taxable savings pay out a year, taxed as it arrives; the
        // balance a year opens with grows by its price alone.
        $yields = $this->conversions->taxableYields($world, $growthRates['taxable']);
        $priceGrowth = 1 + max(ConversionBoard::WORST_RETURN, $growthRates['taxable'] - $yields['interest'] - $yields['dividends']) / 100;
        $kind = config("finance.withdrawal_strategies.{$strategy->kind}") ?? config('finance.withdrawal_strategies.conventional');
        $taxations = config('finance.flow_taxations');
        $oldestDivisor = array_key_last($divisors);
        $contributions = $world['contributions'];

        $balances = $world['balances'];
        // What was paid into taxable savings, against what they have grown
        // to. The opening balance is all basis, as in ConversionBoard.
        $basis = $balances['taxable'];

        $rows = [];
        $magi = [];
        $openingMagi = null;
        $shortAtAge = null;
        $index = 1.0;

        for ($age = $ages['now']; $age <= $ages['last']; $age++) {
            $year = $ages['birth_year'] + $age;
            $isRetired = $age >= $ages['retirement'];
            $isPenalised = $age < self::PENALTY_FREE_AGE;

            ['income' => $cashIncome, 'expenses' => $expenses, 'taxed' => $taxed] = $years[$year] ?? ['income' => 0.0, 'expenses' => 0.0, 'taxed' => []];

            // Premiums and the like, gone from a paycheck before it arrives.
            $expenses += $years[$year]['payroll_spending'] ?? 0.0;

            // The year's interest and dividends, income like any other.
            $interest = $balances['taxable'] * $yields['interest'] / 100;
            $dividends = $balances['taxable'] * $yields['dividends'] / 100;
            $cashIncome += $interest + $dividends;
            $taxed['income_only'] = ($taxed['income_only'] ?? 0.0) + $interest;
            $taxed['capital_gains'] = ($taxed['capital_gains'] ?? 0.0) + $dividends;

            // The share of what is sold from taxable savings, at mid-year,
            // that is gain.
            $midTaxable = $balances['taxable'] * sqrt($priceGrowth);
            $gainShare = $midTaxable > 0 ? max(0.0, 1 - $basis / $midTaxable) : 0.0;

            $gains = 0.0;
            $ordinary = 0.0;

            foreach ($taxed as $taxation => $amount) {
                // Taxed for payroll alone: no part of the year's income.
                if ($taxation === TaxCalculator::PAYROLL_ONLY) {
                    continue;
                }

                if (($taxations[$taxation]['schedule'] ?? null) === 'capital_gains') {
                    $gains += $amount;
                } else {
                    $ordinary += $amount;
                }
            }

            // Social Security in full, and how much of it is taxed once
            // `$extra` more ordinary income and `$realised` more gain are
            // added to the year's: see ConversionBoard::taxedSocialSecurity().
            $benefit = $years[$year]['social_security'] ?? 0.0;
            $taxedBenefit = fn (float $extra, float $realised): float => $this->conversions->taxedSocialSecurity($benefit, $ordinary + $gains + $extra + $realised, $world);

            $opening = array_sum($balances);

            // The RMD is worked on the balance the year opened with.
            $rmd = 0.0;

            if ($age >= $ages['rmd_start'] && $balances['deferred'] > 0) {
                $rmd = $balances['deferred'] / $divisors[min($age, $oldestDivisor)];
            }

            $balances['deferred'] -= $rmd;

            // As ConversionBoard: the years before the plan are taken to
            // have looked like its first, RMD included.
            $openingMagi ??= ($ordinary + $gains + $rmd + $taxedBenefit($rmd, 0.0)) / $index;

            // This year's premium was set by the income of two years ago,
            // against this year's tiers. See ConversionBoard for the detail.
            $irmaa = 0.0;

            if ($age >= self::MEDICARE_AGE) {
                $lookback = isset($magi[$year - self::IRMAA_LOOKBACK]) ? $magi[$year - self::IRMAA_LOOKBACK] / $index : $openingMagi;
                $months = $age === self::MEDICARE_AGE && $ages['birth_month'] !== null ? 13 - $ages['birth_month'] : 12;
                $irmaa = $this->conversions->irmaaSurcharge($this->conversions->irmaaTier($lookback, $world['irmaa']), $world) * $index * $months / 12;
            }

            // Everything from the retirement accounts is ordinary income, and
            // traditional money taken before 59½ owes the penalty besides.
            // What is sold from taxable savings realises its share of gain.
            // Everything from traditional is retirement income, which a
            // state may exclude some of, as it may Social Security — whose
            // taxed part moves with the rest.
            $kinds = $years[$year]['kinds'] ?? ['social_security' => 0.0, 'retirement' => 0.0];
            $taxWith = function (array $draw) use ($taxOn, $taxed, $kinds, $taxedBenefit, $rmd, $gainShare, $index, $age, $isPenalised): float {
                $fromBenefit = $taxedBenefit($rmd + $draw['deferred'], $draw['taxable'] * $gainShare);

                return $taxOn([
                    ...$taxed,
                    'income_only' => ($taxed['income_only'] ?? 0.0) + $rmd + $draw['deferred'] + $fromBenefit,
                    'capital_gains' => ($taxed['capital_gains'] ?? 0.0) + $draw['taxable'] * $gainShare,
                ], $index, $age, [...$kinds, 'social_security' => $kinds['social_security'] + $fromBenefit, 'retirement' => $kinds['retirement'] + $rmd + $draw['deferred']])['total'] + ($isPenalised ? $draw['deferred'] * self::EARLY_PENALTY : 0.0);
            };

            // How much traditional money still fits under the top of the
            // bracket a bracket-filling order draws up to, counting the
            // Social Security each dollar drawn makes taxable. Read before
            // anything is sold from taxable savings, whose gain is left out.
            $room = INF;

            if ($kind['fills'] ?? false) {
                $benefitTaxed = $taxedBenefit($rmd, 0.0);
                $rate = $strategy->fill_rate ?? $federal->marginalRate($ordinary + $rmd + $benefitTaxed, $status, $index, $age);
                $top = $federal->grossCeiling($rate, $status, $index, $age);
                $room = $top === null ? INF : $this->conversions->fitUnder($balances['deferred'], $top - $ordinary - $rmd - $benefitTaxed, $benefit, $ordinary + $gains + $rmd, $world);
            }

            $saving = $isRetired ? 0.0 : array_sum($contributions) - $world['employer_contributions'];
            $rule = $isRetired ? $strategy->spending_rule : 'projection';
            $saved = 0.0;
            $shortfall = 0.0;

            if ($rule === 'projection') {
                /*
                 * What has to be found depends on the tax, and the tax on how
                 * much of it is found from traditional and from taxable
                 * savings. Settled by going round until both draws stop
                 * moving.
                 */
                $draw = ['taxable' => 0.0, 'deferred' => 0.0, 'free' => 0.0, 'unmet' => 0.0];

                for ($pass = 0; $pass < 25; $pass++) {
                    $need = $expenses + $taxWith($draw) + $irmaa + $saving - $cashIncome - $rmd;
                    $next = $this->allocate(max(0.0, $need), $balances, $kind, $room);

                    if (abs($next['deferred'] - $draw['deferred']) < 0.5 && abs($next['taxable'] - $draw['taxable']) < 0.5) {
                        $draw = $next;

                        break;
                    }

                    $draw = $next;
                }

                $tax = $taxWith($draw);
                $need = $expenses + $tax + $irmaa + $saving - $cashIncome - $rmd;
                $spendable = $expenses - $draw['unmet'];

                // A year with money to spare saves it.
                $saved = max(0.0, -$need);
            } else {
                $target = $rule === 'percent'
                    ? $opening * ($strategy->spending_percent ?? 0.0) / 100
                    : ($strategy->spending_amount ?? 0.0) * $index;

                // The RMD is taken whatever the rule says, and counts
                // towards it.
                $draw = $this->allocate(max(0.0, $target - $rmd), $balances, $kind, $room);
                // Expenses are not this rule's measure, so none go unmet;
                // but a target the accounts can no longer supply has run out.
                $shortfall = $draw['unmet'];
                $draw['unmet'] = 0.0;
                $tax = $taxWith($draw);
                $spendable = $cashIncome + $rmd + $draw['taxable'] + $draw['deferred'] + $draw['free'] - $tax - $irmaa;
            }

            if (($draw['unmet'] > 1 || $shortfall > 1) && $shortAtAge === null) {
                $shortAtAge = $age;
            }

            // What moves during the year, at mid-year: draws, what is saved,
            // and a working year's contributions.
            $moved = [
                'taxable' => $saved - $draw['taxable'],
                'deferred' => -$draw['deferred'],
                'free' => -$draw['free'],
            ];

            if (! $isRetired) {
                foreach ($contributions as $bucket => $contribution) {
                    $moved[$bucket] += $contribution;
                }
            }

            $realised = $draw['taxable'] * $gainShare;

            // Money sold takes its share of the basis with it; money saved
            // or contributed is basis in full.
            if ($midTaxable > 0) {
                $basis *= max(0.0, 1 - $draw['taxable'] / $midTaxable);
            }

            $basis += $saved + ($isRetired ? 0.0 : $contributions['taxable']);

            foreach ($balances as $bucket => $balance) {
                // Taxable savings' opening balance paid its yield out.
                $openingGrowth = $bucket === 'taxable' ? $priceGrowth : $growth[$bucket];
                $balances[$bucket] = max(0.0, $balance * $openingGrowth + $moved[$bucket] * $halfGrowth[$bucket]);
            }

            $bracketIncome = $ordinary + $rmd + $draw['deferred'] + $taxedBenefit($rmd + $draw['deferred'], $realised);
            $magi[$year] = $bracketIncome + $gains + $realised;

            // Year-end balances are deflated by the *next* year's index,
            // since that is the price level they will be spent at.
            $endIndex = $index * (1 + $inflationRate / 100);

            $rows[] = [
                'age' => $age,
                'year' => $year,
                'is_retired' => $isRetired,
                'income' => round($cashIncome / $index),
                'expenses' => round($expenses / $index),
                // What the year had to spend: the projection's expenses as
                // far as they were met, or what a set withdrawal left.
                'spendable' => round($spendable / $index),
                'rmd' => round($rmd / $index),
                'from_taxable' => round($draw['taxable'] / $index),
                'from_traditional' => round($draw['deferred'] / $index),
                'from_roth' => round($draw['free'] / $index),
                'withdrawn' => round(($rmd + $draw['taxable'] + $draw['deferred'] + $draw['free']) / $index),
                // Interest and dividends paid by taxable savings, counted in
                // `income`, and the gain realised by selling them.
                'savings_income' => round(($interest + $dividends) / $index),
                'realised_gain' => round($realised / $index),
                'unmet' => round($draw['unmet'] / $index),
                'tax' => round($tax / $index),
                'irmaa' => round($irmaa / $index),
                'tax_and_irmaa' => round($tax / $index) + round($irmaa / $index),
                'marginal_rate' => $federal->marginalRate(max(0.0, $bracketIncome - 1), $status, $index, $age),
                'traditional' => round($balances['deferred'] / $endIndex),
                'roth' => round($balances['free'] / $endIndex),
                'taxable' => round($balances['taxable'] / $endIndex),
                'total_balance' => round($balances['deferred'] / $endIndex) + round($balances['free'] / $endIndex) + round($balances['taxable'] / $endIndex),
            ];

            $index = $endIndex;
        }

        $last = $rows[array_key_last($rows)];
        $retired = array_values(array_filter($rows, fn (array $row): bool => $row['is_retired']));
        $lifetimeTax = array_sum(array_column($rows, 'tax'));
        $lifetimeIrmaa = array_sum(array_column($rows, 'irmaa'));

        return [
            // The settings as they were resolved, blanks filled in.
            'assumptions' => [
                'inflation_rate' => $inflationRate,
                'growth_rate' => $this->conversions->growthRate($world),
                'outlook_name' => $strategy->outlook?->name,
                // Null when it is the profile's age, or the benefit entered.
                'retirement_age' => $strategy->retirement_age,
                'social_security_name' => $strategy->socialSecurityStrategy?->name,
            ],
            'rows' => $rows,
            'summary' => [
                'withdrawn' => array_sum(array_column($retired, 'withdrawn')),
                'from_taxable' => array_sum(array_column($retired, 'from_taxable')),
                'from_traditional' => array_sum(array_column($retired, 'from_traditional')) + array_sum(array_column($retired, 'rmd')),
                'from_roth' => array_sum(array_column($retired, 'from_roth')),
                'total_rmd' => array_sum(array_column($rows, 'rmd')),
                'spendable' => array_sum(array_column($retired, 'spendable')),
                // The leanest retired year: what a set withdrawal can drop to.
                'least_spendable' => $retired === [] ? null : min(array_column($retired, 'spendable')),
                'lifetime_tax' => $lifetimeTax,
                'irmaa' => $lifetimeIrmaa,
                'tax_and_irmaa' => $lifetimeTax + $lifetimeIrmaa,
                'peak_marginal_rate' => max(array_column($rows, 'marginal_rate')),
                'ending_traditional' => $last['traditional'],
                'ending_roth' => $last['roth'],
                'ending_taxable' => $last['taxable'],
                'ending_balance' => $last['total_balance'],
                'short_at_age' => $shortAtAge,
            ],
        ];
    }

    /**
     * Where an amount is taken from, by the strategy's order.
     *
     * @param  array{deferred: float, free: float, taxable: float}  $balances
     * @param  array<string, mixed>  $kind  A row of config `finance.withdrawal_strategies`.
     * @param  float  $room  The traditional money a bracket-filling order may take first; INF otherwise.
     * @return array{taxable: float, deferred: float, free: float, unmet: float}
     */
    private function allocate(float $need, array $balances, array $kind, float $room): array
    {
        $draw = ['taxable' => 0.0, 'deferred' => 0.0, 'free' => 0.0];

        if ($need <= 0) {
            return [...$draw, 'unmet' => 0.0];
        }

        $available = array_map(fn (float $balance): float => max(0.0, $balance), $balances);

        // A share of each, by what it holds. Nothing is left to take in
        // order afterwards except when the whole of it falls short.
        if ($kind['proportional'] ?? false) {
            $total = array_sum($available);

            foreach ($available as $bucket => $balance) {
                $draw[$bucket] = $total > 0 ? min($balance, $need * $balance / $total) : 0.0;
            }

            return [...$draw, 'unmet' => max(0.0, $need - array_sum($draw))];
        }

        // Traditional money up to the top of the bracket comes first.
        if ($kind['fills'] ?? false) {
            $draw['deferred'] = min($need, $available['deferred'], $room);
            $need -= $draw['deferred'];
        }

        foreach ($kind['order'] as $bucket) {
            $taken = min($need, $available[$bucket] - $draw[$bucket]);

            $draw[$bucket] += $taken;
            $need -= $taken;
        }

        return [...$draw, 'unmet' => max(0.0, $need)];
    }
}
