<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use App\Models\Finance\Flow;
use App\Models\Finance\IncomeAdjustment;
use App\Models\Finance\IncomeDeferral;
use App\Models\Finance\Profile;
use App\Models\User;

/**
 * A recurring income's page: when it lands in a year, month by month, with
 * what its deferrals hold back and when that is paid; the year's total as it
 * lands beside the run rate; the next payment; the deferrals themselves; and
 * its changes in pay, with how far the lasting ones have moved it.
 */
class IncomeBoard
{
    public function __construct(
        private Fleet $fleet,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Flow $income, int $year): array
    {
        $income = $this->fleet->flows($user)->firstWhere('id', $income->id);
        $profile = Profile::for($user);
        $inflationRate = $profile->inflation_rate;
        $retirementYear = $profile->retirement_year;

        $held = $income->incomeDeferrals->mapWithKeys(fn (IncomeDeferral $deferral): array => [$deferral->id => $income->heldByMonth($deferral, $inflationRate, $retirementYear)]);

        $months = collect(range(1, 12))->map(function (int $number) use ($income, $year, $held, $inflationRate, $retirementYear): array {
            $month = Carbon::create($year, $number, 1);
            $key = $month->format('Y-m');
            $holding = $income->incomeDeferrals->first(fn (IncomeDeferral $deferral): bool => ($held[$deferral->id][$key] ?? 0.0) > 0);
            $landings = $income->occurrencesIn($month, $inflationRate, $retirementYear);

            return [
                'month' => $key,
                'landings' => $landings,
                'landed' => round(array_sum(array_column($landings, 'amount')), 2),
                // What a deferral holds back of this month's pay, and when it is paid.
                'held' => $holding ? round($held[$holding->id][$key], 2) : 0.0,
                'held_until' => $holding?->paid_on->toDateString(),
            ];
        });

        return [
            'income' => $income->props,
            'year' => $year,
            'is_current' => $year === now()->year,
            'months' => $months->all(),
            'summary' => [
                'landed' => round((float) $months->sum('landed'), 2),
                'held' => round((float) $months->sum('held'), 2),
                // The run rate a year, as Income & expenses counts it.
                'run_rate' => round($income->current_monthly_amount * 12, 2),
                'next' => $this->nextLanding($income, $inflationRate, $retirementYear),
            ],
            'adjustments' => $income->incomeAdjustments->map(fn (IncomeAdjustment $adjustment): array => $adjustment->props)->values()->all(),
            'history' => $this->history($income),
            'deferrals' => $income->incomeDeferrals->map(fn (IncomeDeferral $deferral): array => [
                ...$deferral->setRelation('flow', $income)->props,
                'held' => round(array_sum($held[$deferral->id]), 2),
            ])->values()->all(),
            // What it can belong to, for editing it here.
            'holdings' => $this->fleet->flowOwners($user),
        ];
    }

    /**
     * How far the lasting changes in effect have moved its pay: from what it
     * paid before the first to what it pays today, in all and a year.
     * Null with none.
     *
     * @return array{since: string, from: float, to: float, change_percent: float, yearly_percent: float|null, count: int}|null
     */
    private function history(Flow $income): ?array
    {
        $applied = $income->incomeAdjustments->filter(fn (IncomeAdjustment $adjustment): bool => ! $adjustment->is_temporary && $adjustment->applied_at !== null);

        if ($applied->isEmpty()) {
            return null;
        }

        $first = $applied->sortBy('starts_on')->first();
        $total = $applied->reduce(fn (float $product, IncomeAdjustment $adjustment): float => $product * $adjustment->ratio, 1.0);
        $years = $first->starts_on->floatDiffInYears(today());

        return [
            'since' => $first->starts_on->toDateString(),
            'from' => round($income->amount / $total, 2),
            'to' => $income->amount,
            'change_percent' => round(($total - 1) * 100, 2),
            // Over less than a year, a yearly rate says more than happened.
            'yearly_percent' => $years >= 1 ? round(($total ** (1 / $years) - 1) * 100, 2) : null,
            'count' => $applied->count(),
        ];
    }

    /**
     * Its next payment from today, looked for over the next two years:
     * the day (or month, for pay spread over one) and how much.
     *
     * @return array{on: string|null, month: string, amount: float}|null
     */
    private function nextLanding(Flow $income, float $inflationRate, int $retirementYear): ?array
    {
        $today = today();

        for ($month = $today->copy()->startOfMonth(), $i = 0; $i < 24; $month->addMonth(), $i++) {
            foreach ($income->occurrencesIn($month, $inflationRate, $retirementYear) as $landing) {
                if ($landing['amount'] > 0 && ($landing['on'] === null || $landing['on'] >= $today->toDateString())) {
                    return ['on' => $landing['on'], 'month' => $month->format('Y-m'), 'amount' => round($landing['amount'], 2)];
                }
            }
        }

        return null;
    }
}
