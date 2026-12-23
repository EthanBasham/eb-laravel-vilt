<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookHolding;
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
 * What heirs keep takes the income tax on inherited traditional money off,
 * and nothing for unsold gains, whose basis steps up.
 */
class OperationPlanBoard
{
    public function __construct(
        private Fleet $fleet,
        private OutlookBoard $outlooks,
        private RetirementEngine $engine,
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
            ->with(['outlook.outlookFlows', 'outlook.outlookHoldings', 'socialSecurityStrategy', 'withdrawalStrategy', 'conversionStrategy'])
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
            'flat_expenses' => $this->flatExpenses($user),
            'max' => (int) config('finance.operation_plans.max'),
            'outlooks' => Outlook::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name'])->values(),
            'social_security_strategies' => SocialSecurityStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name'])->values(),
            'withdrawal_strategies' => WithdrawalStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name'])->values(),
            'conversion_strategies' => ConversionStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->get()
                ->map(fn (ConversionStrategy $strategy): array => ['id' => $strategy->id, 'name' => $strategy->label])->values(),
            'plans' => $this->runs($user, $plans),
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
     * Each plan's settings with its years and its totals.
     *
     * @param  Collection<int, OperationPlan>  $plans
     * @return Collection<int, array<string, mixed>>
     */
    private function runs(User $user, Collection $plans): Collection
    {
        $flows = $this->fleet->flows($user);

        return $plans->map(function (OperationPlan $plan) use ($user, $flows): array {
            $world = $this->engine->world($user, $plan->outlook, $plan->retirement_age);
            $profile = $world['profile'];
            $holdings = $this->fleet->holdings($user, $profile);
            $claim = $plan->socialSecurityStrategy;

            $years = $this->outlooks->yearly(
                $this->outlooks->plan($claim === null ? $flows : $this->socialSecurity->claimedUnder($flows, $claim, $profile), $holdings, $plan->outlook, $profile),
                socialSecurityWhole: true,
            );

            $leaves = $this->fleet->leaves($holdings);
            $isReserve = fn (Holding $holding): bool => $holding->is_asset && ! $holding->is_investable && config("finance.holding_types.{$holding->type}.group") === 'Cash';
            $world['reserve'] = (float) $leaves->filter($isReserve)->sum->value;

            $run = $this->engine->run($world, $years, $plan->conversionStrategy, $plan->withdrawalStrategy, inTodaysDollars: true);
            $besides = $leaves->reject(fn (Holding $holding): bool => $isReserve($holding) || $holding->is_investable);

            return [...$plan->props, ...$this->withNetWorth($run, $world, $besides, $plan->outlook)];
        })->values();
    }

    /**
     * The run with property and debts beside the accounts, and the figures
     * plans are compared on.
     *
     * @param  array{assumptions: array<string, mixed>, rows: list<array<string, mixed>>, summary: array<string, mixed>}  $run
     * @param  array<string, mixed>  $world
     * @param  Collection<int, Holding>  $besides  Everything that is neither an account nor the reserve.
     * @return array{assumptions: array<string, mixed>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function withNetWorth(array $run, array $world, Collection $besides, ?Outlook $outlook): array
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
            // Balances are a year's end, so in the prices of the next.
            $prices *= $inflation;
            $spendable = $row['total_balance'] + $row['reserve'];

            $rows[] = [
                'age' => $row['age'],
                'year' => $row['year'],
                'is_retired' => $row['is_retired'],
                'income' => $row['income'],
                'expenses' => $row['expenses'],
                'spent' => $row['spendable'],
                'unmet' => $row['unmet'],
                'withdrawn' => $row['withdrawn'] + $row['from_reserve'],
                'conversion' => $row['conversion'],
                'tax' => $row['tax'],
                'irmaa' => $row['irmaa'],
                'traditional' => $row['traditional'],
                'roth' => $row['roth'],
                'taxable' => $row['taxable'],
                'cash' => $row['reserve'],
                // What could be spent: every account and the cash.
                'money' => $spendable,
                'property' => round($property[$row['year']] / $prices),
                'debts' => round($owed[$row['year']] / $prices),
                'net_worth' => $spendable + round($property[$row['year']] / $prices) - round($owed[$row['year']] / $prices),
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
            'summary' => [
                'short_at_age' => $run['summary']['short_at_age'],
                // A retired year's, on average and at its leanest.
                'yearly_spending' => $retired === [] ? null : round(array_sum(array_column($retired, 'spent')) / count($retired)),
                'leanest_year' => $run['summary']['least_spendable'],
                'tax_and_irmaa' => $run['summary']['tax_and_irmaa'],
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
