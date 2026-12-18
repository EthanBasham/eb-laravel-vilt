<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use App\Models\Finance\Flow;
use App\Models\Finance\IncomeDeferral;
use App\Models\Finance\Profile;
use App\Models\User;

/**
 * A recurring income's page: when it lands in a year, month by month, with
 * what its deferrals hold back and when that is paid; the year's total as it
 * lands beside the run rate; the next payment; and the deferrals themselves.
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
            'deferrals' => $income->incomeDeferrals->map(fn (IncomeDeferral $deferral): array => [
                ...$deferral->setRelation('flow', $income)->props,
                'held' => round(array_sum($held[$deferral->id]), 2),
            ])->values()->all(),
            // What it can belong to, for editing it here.
            'holdings' => $this->fleet->flowOwners($user),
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
