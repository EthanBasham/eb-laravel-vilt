<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\Actual;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use App\Models\Finance\Refinance;
use App\Models\User;

/**
 * Year at a Glance: one calendar year month by month — what comes in and
 * goes out, where net worth is heading, and the dates that matter — with
 * what has actually happened beside the plan, and optionally an outlook's
 * figures beside both.
 *
 * - Income and expenses are when each flow lands (Flow::occurrencesIn), so
 *   an annual bill counts in its month; a flotilla's loan payments are
 *   expenses every month, as Income & expenses counts them, at what each
 *   loan paid that month (a refinance changes it from its first payment).
 *   Cash taken out of a refinance is borrowed, not income: it is listed
 *   among the dates.
 * - Actual income and expenses are the figures recorded per flow per month.
 * - Actual net worth is the latest balance update in each month. The
 *   projection is FleetLedger's from today on; the "planned" line is the
 *   projection kept with the last balance update before the year began (or
 *   its first one), which is what the months are measured against.
 * - An outlook's income and expenses come from its yearly figures, a
 *   twelfth a month; its net worth from FleetLedger month by month.
 */
class YearGlanceBoard
{
    public function __construct(
        private Fleet $fleet,
        private OutlookBoard $outlooks,
        private TaxBoard $taxes,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, int $year, ?Outlook $compare = null): array
    {
        $profile = Profile::for($user);
        $flows = $this->fleet->flows($user);
        $leaves = $this->fleet->flowLeaves($flows);
        $holdings = $this->fleet->holdings($user);
        $flotillas = $this->fleet->flotillas($user, $holdings, $flows);
        $inflationRate = $profile->inflation_rate;
        $retirementYear = $profile->retirement_year;

        $leaves->each->recordExactActuals($inflationRate);

        $months = collect(range(1, 12))->map(fn (int $month): Carbon => Carbon::create($year, $month, 1));

        $planned = $months->mapWithKeys(function (Carbon $month) use ($leaves, $inflationRate, $retirementYear, $flotillas): array {
            $sum = fn (string $direction): float => (float) $leaves->where('direction', $direction)
                ->sum(fn (Flow $flow): float => array_sum(array_column($flow->occurrencesIn($month, $inflationRate, $retirementYear), 'amount')));
            $loanPayments = (float) $flotillas->sum(fn (Flotilla $flotilla): float => $flotilla->loanPaymentsIn($month));

            return [$month->format('Y-m') => ['income' => $sum('income'), 'expenses' => $sum('expense') + $loanPayments]];
        });

        $actuals = $this->actuals($user, $leaves, $year);
        $asEntered = $this->yearTotals($flows, collect(), $profile, $year);
        $compared = $compare ? $this->yearTotals($flows, $compare->outlookFlows, $profile, $year) : null;

        $updates = BalanceUpdate::query()->onlyOwnedBy($user)->whereYear('taken_at', $year)->inDefaultOrder()->get();
        $actualNetWorth = $updates->groupBy(fn (BalanceUpdate $update): string => $update->taken_at->format('Y-m'))
            ->map(fn (Collection $inMonth): float => $inMonth->last()->net_worth);
        $before = BalanceUpdate::query()->onlyOwnedBy($user)->where('taken_at', '<', Carbon::create($year))->latest('taken_at')->latest('id')->first();
        $baseline = $before ?? $updates->first();

        $projected = $year >= now()->year ? $this->outlooks->monthlyNetWorth($user) : [];
        $comparedNetWorth = $compare && $year >= now()->year ? $this->outlooks->monthlyNetWorth($user, $compare) : [];

        $rows = $months->map(function (Carbon $month) use ($planned, $actuals, $compared, $actualNetWorth, $baseline, $projected, $comparedNetWorth): array {
            $key = $month->format('Y-m');

            return [
                'month' => $key,
                'label' => $month->format('M'),
                'income' => round($planned[$key]['income'], 2),
                'expenses' => round($planned[$key]['expenses'], 2),
                'actual_income' => $actuals[$key]['income'] ?? null,
                'actual_expenses' => $actuals[$key]['expenses'] ?? null,
                'compare_income' => $compared ? round($compared['income'] / 12, 2) : null,
                'compare_expenses' => $compared ? round($compared['expenses'] / 12, 2) : null,
                'net_worth' => $actualNetWorth[$key] ?? null,
                'net_worth_projected' => $projected[$key] ?? null,
                'net_worth_planned' => isset($baseline->projection[$key]) ? (float) $baseline->projection[$key] : null,
                'net_worth_compare' => $comparedNetWorth[$key] ?? null,
            ];
        });

        $income = (float) $rows->sum('income');
        $expenses = (float) $rows->sum('expenses');
        $taxes = $asEntered['taxes'] ?? null;
        $net = $income - ($taxes ?? 0.0) - $expenses;
        $current = $this->fleet->totals($holdings)['net_worth'];
        $lastActual = $actualNetWorth->last();

        return [
            'year' => $year,
            'previous' => $year - 1,
            'next' => $year + 1,
            'is_current' => $year === now()->year,
            'current_month' => now()->format('Y-m'),
            'outlooks' => Outlook::query()->onlyOwnedBy($user)->inDefaultOrder()->get(['id', 'name'])->map->only(['id', 'name'])->values(),
            'compare' => $compare?->only(['id', 'name']),
            'summary' => [
                'income' => round($income, 2),
                'expenses' => round($expenses, 2),
                // Tax comes from the outlooks' yearly totals, which start this year.
                'taxes' => $taxes === null ? null : round($taxes, 2),
                'net' => round($net, 2),
                'savings_rate' => $income > 0 ? round($net / $income * 100, 1) : 0.0,
                'actual_income' => $actuals->whereNotNull('income')->isEmpty() ? null : round((float) $actuals->sum('income'), 2),
                'actual_expenses' => $actuals->whereNotNull('expenses')->isEmpty() ? null : round((float) $actuals->sum('expenses'), 2),
                'tracked_months' => $actuals->count(),
                'net_worth_start' => $before?->net_worth ?? $updates->first()?->net_worth,
                'net_worth_now' => $year === now()->year ? $current : null,
                'net_worth_end' => match (true) {
                    $year < now()->year => $lastActual,
                    default => $projected[sprintf('%d-12', $year)] ?? null,
                },
                'compare' => $compared ? [
                    'income' => round($compared['income'], 2),
                    'expenses' => round($compared['expenses'], 2),
                    'taxes' => round($compared['taxes'], 2),
                    'net' => round($compared['net'], 2),
                    'net_worth_end' => $comparedNetWorth[sprintf('%d-12', $year)] ?? null,
                ] : null,
            ],
            'months' => $rows->values()->all(),
            'baseline' => $baseline ? ['taken_on' => $baseline->taken_at->toDateString()] : null,
            'dates' => $this->dates($user, $flows, $year, $inflationRate, $retirementYear),
            // What the flow form offers as "belongs to", for editing a date's flow.
            'holdings' => $this->fleet->flowOwners($user),
        ];
    }

    /**
     * What was recorded in each month of the year, by direction, for the
     * months with anything recorded; null for a direction with nothing.
     *
     * @param  Collection<int, Flow>  $leaves
     * @return Collection<string, array{income: float|null, expenses: float|null}>
     */
    private function actuals(User $user, Collection $leaves, int $year): Collection
    {
        $directions = $leaves->pluck('direction', 'id');

        return Actual::query()->onlyOwnedBy($user)->whereYear('month', $year)->whereIn('flow_id', $directions->keys())->get()
            ->groupBy(fn (Actual $actual): string => $actual->month->format('Y-m'))
            ->map(function (Collection $inMonth) use ($directions): array {
                $sum = function (string $direction) use ($inMonth, $directions): ?float {
                    $recorded = $inMonth->filter(fn (Actual $actual): bool => $directions[$actual->flow_id] === $direction);

                    return $recorded->isEmpty() ? null : round((float) $recorded->sum('amount'), 2);
                };

                return ['income' => $sum('income'), 'expenses' => $sum('expense')];
            });
    }

    /**
     * The year's income, tax, expenses and net as the outlooks total them,
     * or null for a year before this one, which they do not cover.
     *
     * @param  Collection<int, Flow>  $flows
     * @return array<string, float>|null
     */
    private function yearTotals(Collection $flows, Collection $settings, Profile $profile, int $year): ?array
    {
        if ($year < now()->year) {
            return null;
        }

        return collect($this->outlooks->totals($this->outlooks->rows($flows, $settings, $profile), $profile))->firstWhere('year', $year);
    }

    /**
     * The dates that matter in the year, in order:
     *
     * - estimated tax payments due in it (the last quarter of the year
     *   before falls in January) and the filing deadline;
     * - one-time income and expenses, which can be edited from here once
     *   Income & expenses has stopped listing them;
     * - annual and quarterly flows, in their months (on their day when they
     *   have one);
     * - flows that start or end in it.
     *
     * @param  Collection<int, Flow>  $flows
     * @return list<array<string, mixed>>
     */
    private function dates(User $user, Collection $flows, int $year, float $inflationRate, int $retirementYear): array
    {
        $dates = collect();

        // What each payment comes to is known for this tax year only, from
        // the Taxes page's schedule; it is asked for only when one falls here.
        $schedule = in_array($year, [now()->year, now()->year + 1], true)
            ? collect($this->taxes->for($user)['schedule'])->keyBy('due_on')
            : collect();

        foreach (config('finance.estimated_tax_due') as $quarter => $due) {
            $taxYear = $year - $due['year_offset'];
            $on = Carbon::create($year, $due['month'], $due['day'])->toDateString();
            $payment = $schedule->get($on);

            $dates->push([
                'on' => $on,
                'kind' => 'tax',
                'title' => "Estimated tax, Q{$quarter} {$taxYear}",
                'amount' => $payment ? round($payment['federal']['due'] + $payment['state_local']['due'], 2) : null,
                'direction' => 'expense',
            ]);
        }

        $dates->push(['on' => Carbon::create($year, 4, 15)->toDateString(), 'kind' => 'filing', 'title' => 'Tax return due for '.($year - 1)]);

        $refinances = Refinance::query()->onlyOwnedBy($user)->whereYear('closed_on', $year)->with('holding')->get();

        foreach ($refinances as $refinance) {
            $dates->push([
                'on' => $refinance->closed_on->toDateString(),
                'kind' => 'refinance',
                'title' => $refinance->cash_out > 0 ? "{$refinance->holding->name} refinanced, cash out" : "{$refinance->holding->name} refinanced",
                'amount' => $refinance->cash_out > 0 ? round($refinance->cash_out, 2) : null,
                'direction' => 'income',
            ]);
        }

        $flat = $flows->flatMap(fn (Flow $flow): Collection => $flow->is_compound ? $flow->children : collect([$flow]));

        foreach ($flat as $flow) {
            $line = ['direction' => $flow->direction, 'title' => $flow->name, 'flow' => $flow->props];

            if ($flow->frequency === 'once') {
                $on = $flow->starts_on ?? now();

                if ($on->year === $year) {
                    $dates->push([...$line, 'on' => $on->toDateString(), 'kind' => 'once', 'amount' => round($flow->amount, 2)]);
                }

                continue;
            }

            // An annual flow with no month has no date to show: it is a twelfth a month.
            if ($flow->frequency === 'quarterly' || ($flow->frequency === 'annual' && isset($flow->schedule['month']))) {
                foreach (range(1, 12) as $month) {
                    foreach ($flow->occurrencesIn(Carbon::create($year, $month), $inflationRate, $retirementYear) as $occurrence) {
                        $dates->push([
                            ...$line,
                            'on' => $occurrence['on'] ?? Carbon::create($year, $month)->toDateString(),
                            // With no day of its own it lands some time in the month.
                            'is_month' => $occurrence['on'] === null,
                            'kind' => $flow->frequency,
                            'amount' => round($occurrence['amount'], 2),
                        ]);
                    }
                }
            }

            if ($flow->starts_on?->year === $year) {
                $dates->push([...$line, 'on' => $flow->starts_on->toDateString(), 'kind' => 'starts']);
            }

            if ($flow->ends_on?->year === $year) {
                $dates->push([...$line, 'on' => $flow->ends_on->toDateString(), 'kind' => 'ends']);
            }
        }

        return $dates->sortBy([['on', 'asc'], ['title', 'asc']])->values()->all();
    }
}
