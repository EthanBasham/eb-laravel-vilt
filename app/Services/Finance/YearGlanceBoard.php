<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\Actual;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use App\Models\User;

/**
 * Year at a Glance: one calendar year month by month — what comes in and
 * goes out, and where net worth is heading — with what has actually happened beside the plan, and optionally an outlook's
 * figures beside both.
 *
 * - Income and expenses are when each flow lands (Flow::occurrencesIn), so
 *   an annual bill counts in its month; a flotilla's loan payments are
 *   expenses every month, as Income & expenses counts them, at what each
 *   loan paid that month (a refinance changes it from its first payment).
 *   Cash taken out of a refinance is borrowed, not income, so it is left out.
 * - Actual income and expenses are the figures recorded per flow per month.
 *   Loan payments are not recorded: those checked against the bank are what
 *   it shows (LoanPayments), and a month with expenses recorded counts any
 *   others as paid as planned.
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
        private LoanPayments $loanPayments,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, int $year, ?Outlook $compare = null): array
    {
        $profile = Profile::for($user);
        $flows = $this->fleet->flows($user);
        // An escrow is in its loan's payment.
        $leaves = $this->fleet->flowLeaves($flows)->reject->is_escrow;
        $holdings = $this->fleet->holdings($user);
        $loans = $holdings->where('side', 'liability');
        $inflationRate = $profile->inflation_rate;
        $retirementYear = $profile->retirement_year;

        $leaves->each->recordExactActuals($inflationRate);

        $months = collect(range(1, 12))->map(fn (int $month): Carbon => Carbon::create($year, $month, 1));
        $paid = $this->loanPayments->between($user, $loans, $months->first(), $months->last());

        $planned = $months->mapWithKeys(function (Carbon $month) use ($leaves, $inflationRate, $retirementYear, $loans, $paid): array {
            $landed = $leaves->mapWithKeys(fn (Flow $flow): array => [$flow->id => array_sum(array_column($flow->occurrencesIn($month, $inflationRate, $retirementYear), 'amount'))]);
            // An unplanned income lands, but was never planned.
            $sum = fn (string $direction): float => (float) $leaves->where('direction', $direction)->reject->is_unplanned->sum(fn (Flow $flow): float => $landed[$flow->id]);
            $loanPayments = (float) $loans->sum(fn (Holding $loan): float => $loan->landingIn($month, $inflationRate)['amount']);

            return [$month->format('Y-m') => [
                'income' => $sum('income'),
                'expenses' => $sum('expense') + $loanPayments,
                'loan_payments' => $loanPayments,
                // Those not checked against the bank, and what it shows of those that are.
                'loans_as_planned' => (float) $loans->reject(fn (Holding $loan): bool => isset($paid["{$loan->id}@{$month->format('Y-m')}"]))->sum(fn (Holding $loan): float => $loan->landingIn($month, $inflationRate)['amount']),
                'loans_paid' => $this->paidIn($paid, $month, 'actual'),
                'loans_unreviewed' => $this->paidIn($paid, $month, 'unreviewed'),
                // Matches Month at a Glance's rows: a line with something planned to land.
                'landed_ids' => $landed->filter(fn (float $amount): bool => round($amount, 2) != 0.0)->keys(),
            ]];
        });

        $recorded = Actual::query()->onlyOwnedBy($user)->whereYear('month', $year)->whereIn('flow_id', $leaves->pluck('id'))->get();
        $actuals = $this->actuals($leaves, $recorded);
        $recordedIds = $recorded->groupBy(fn (Actual $actual): string => $actual->month->format('Y-m'))->map->pluck('flow_id');
        // Bank charges posted but not yet approved, as Month at a Glance counts them.
        $unreviewed = BankTransaction::query()->onlyOwnedBy($user)->onlyReviewable()
            ->onlyCountedBetween(Carbon::create($year), Carbon::create($year + 1))
            ->where(fn ($query) => $query->where('guessed_as', 'expense')->orWhere(fn ($query) => $query->whereNull('guessed_as')->where('amount', '>', 0)))
            ->get(['on', 'counts_in', 'amount'])
            ->groupBy(fn (BankTransaction $transaction): string => $transaction->month->format('Y-m'))
            ->map(fn (Collection $inMonth): float => round((float) $inMonth->sum('amount'), 2));
        // The outlooks cover this year on: its totals and each month's net
        // worth, as entered and, if asked, under an outlook to compare.
        $outlookYear = fn (?Outlook $outlook): array => $year >= now()->year
            ? $this->outlooks->planWithNetWorth($user, $flows, $holdings, $outlook, $profile)
            : ['totals' => [], 'net_worth' => []];
        $asEnteredPlan = $outlookYear(null);
        $comparedPlan = $compare ? $outlookYear($compare) : null;
        $asEntered = collect($asEnteredPlan['totals'])->firstWhere('year', $year);
        $compared = $comparedPlan ? collect($comparedPlan['totals'])->firstWhere('year', $year) : null;

        $updates = BalanceUpdate::query()->onlyOwnedBy($user)->whereYear('taken_at', $year)->inDefaultOrder()->get();
        $actualNetWorth = $updates->groupBy(fn (BalanceUpdate $update): string => $update->taken_at->format('Y-m'))
            ->map(fn (Collection $inMonth): float => $inMonth->last()->net_worth);
        $before = BalanceUpdate::query()->onlyOwnedBy($user)->where('taken_at', '<', Carbon::create($year))->latest('taken_at')->latest('id')->first();
        $baseline = $before ?? $updates->first();

        $projected = $asEnteredPlan['net_worth'];
        $comparedNetWorth = $comparedPlan['net_worth'] ?? [];

        $rows = $months->map(function (Carbon $month) use ($planned, $actuals, $unreviewed, $recordedIds, $compared, $actualNetWorth, $baseline, $projected, $comparedNetWorth): array {
            $key = $month->format('Y-m');
            $isOver = $month->copy()->endOfMonth()->isPast();

            return [
                'month' => $key,
                'label' => $month->format('M'),
                'income' => round($planned[$key]['income'], 2),
                'expenses' => round($planned[$key]['expenses'], 2),
                'actual_income' => $actuals[$key]['income'] ?? null,
                'actual_expenses' => $this->actualExpenses($actuals[$key]['expenses'] ?? null, $unreviewed[$key] ?? null, $planned[$key]),
                'unreviewed_expenses' => ($unreviewed[$key] ?? null) === null && $planned[$key]['loans_unreviewed'] === null ? null : round(($unreviewed[$key] ?? 0.0) + ($planned[$key]['loans_unreviewed'] ?? 0.0), 2),
                // Lines that landed with no actual, once the month is over; null until it is.
                'unrecorded' => $isOver ? $planned[$key]['landed_ids']->diff($recordedIds[$key] ?? [])->count() : null,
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
                'actual_expenses' => $rows->whereNotNull('actual_expenses')->isEmpty() ? null : round((float) $rows->sum('actual_expenses'), 2),
                'unreviewed_expenses' => $unreviewed->isEmpty() ? null : round((float) $unreviewed->sum(), 2),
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
                    // As this page's own: before paycheck deductions that reach no account.
                    'net' => round($compared['net'] + $compared['payroll_spending'], 2),
                    'net_worth_end' => $comparedNetWorth[sprintf('%d-12', $year)] ?? null,
                ] : null,
            ],
            'months' => $rows->values()->all(),
            'baseline' => $baseline ? ['taken_on' => $baseline->taken_at->toDateString()] : null,
        ];
    }

    /**
     * What was recorded in each month of the year, by direction, for the
     * months with anything recorded; null for a direction with nothing.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<int, Actual>  $recorded
     * @return Collection<string, array{income: float|null, expenses: float|null}>
     */
    private function actuals(Collection $leaves, Collection $recorded): Collection
    {
        $directions = $leaves->pluck('direction', 'id');

        return $recorded
            ->groupBy(fn (Actual $actual): string => $actual->month->format('Y-m'))
            ->map(function (Collection $inMonth) use ($directions): array {
                $sum = function (string $direction) use ($inMonth, $directions): ?float {
                    $recorded = $inMonth->filter(fn (Actual $actual): bool => $directions[$actual->flow_id] === $direction);

                    return $recorded->isEmpty() ? null : round((float) $recorded->sum('amount'), 2);
                };

                return [
                    'income' => $sum('income'),
                    'expenses' => $sum('expense'),
                ];
            });
    }

    /**
     * What a month's expenses came to: those recorded, unreviewed bank
     * charges on top, and the loan payments the bank shows. Other loan
     * payments count as planned once either of the first two is there. Null
     * when there is nothing at all.
     *
     * @param  array{loans_as_planned: float, loans_paid: float|null, loans_unreviewed: float|null}  $loans
     */
    private function actualExpenses(?float $recorded, ?float $unreviewed, array $loans): ?float
    {
        $parts = [$recorded, $unreviewed, $loans['loans_paid'], $loans['loans_unreviewed'], $recorded === null && $unreviewed === null ? null : $loans['loans_as_planned']];
        $known = array_filter($parts, fn (?float $part): bool => $part !== null);

        return $known === [] ? null : round(array_sum($known), 2);
    }

    /**
     * What the bank shows was paid on the loans in a month, or null.
     *
     * @param  array<string, array{actual: float|null, unreviewed: float|null, count: int}>  $paid
     */
    private function paidIn(array $paid, Carbon $month, string $key): ?float
    {
        $amounts = collect($paid)->filter(fn (array $loan, string $loanMonth): bool => str_ends_with($loanMonth, "@{$month->format('Y-m')}"))->pluck($key)->whereNotNull();

        return $amounts->isEmpty() ? null : round((float) $amounts->sum(), 2);
    }
}
