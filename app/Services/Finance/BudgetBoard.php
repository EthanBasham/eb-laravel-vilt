<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\Actual;
use App\Models\Finance\Flow;
use App\Models\Finance\Profile;
use App\Models\User;

/**
 * The Monthly Budget: every flow's planned amount for one month, beside what
 * it actually came to. Household expenses are set up on their own page
 * (HouseholdBoard); here their items are lines like any other.
 */
class BudgetBoard
{
    public function __construct(private Fleet $fleet) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Carbon $month): array
    {
        $month = $month->copy()->startOfMonth();

        $flows = $this->fleet->flows($user);
        // What a flow that follows inflation rises by, for a month in a later year.
        $inflationRate = Profile::for($user)->inflation_rate;

        // Exact expenses fill in their months up to this one before any are read.
        $this->fleet->flowLeaves($flows)->each->recordExactActuals($inflationRate);

        $actuals = Actual::query()->onlyOwnedBy($user)->whereDate('month', $month)->pluck('amount', 'flow_id');

        $row = function (Flow $flow) use ($month, $actuals, $inflationRate): array {
            $planned = round($flow->plannedFor($month, $inflationRate), 2);
            $actual = $actuals->has($flow->id) ? (float) $actuals[$flow->id] : null;

            return [
                'id' => $flow->id,
                'parent_id' => $flow->parent_id,
                'name' => $flow->name,
                'holding_name' => $flow->holding?->name,
                'direction' => $flow->direction,
                'category' => $flow->category,
                'category_label' => $flow->category_label,
                'is_essential' => $flow->is_essential,
                'planned' => $planned,
                'actual' => $actual,
                /*
                 * Signed so that positive is always good news: more income
                 * than planned, or less spending. The page colours by the
                 * sign and never has to know which direction a row is.
                 */
                'variance' => $actual === null ? null : round($flow->is_income ? $actual - $planned : $planned - $actual, 2),
            ];
        };

        // Every line that carries an amount of its own: an itemised
        // household expense is its items, never itself.
        $rows = $this->fleet->flowLeaves($flows)->map($row)
            // A flow that neither applies this month nor has anything recorded
            // against it is noise — a pension that starts in 2040.
            ->filter(fn (array $row): bool => $row['planned'] != 0.0 || $row['actual'] !== null)
            ->values();

        $income = $rows->where('direction', 'income');
        $expenses = $rows->where('direction', 'expense');
        $plannedIncome = (float) $income->sum('planned');
        $plannedExpenses = (float) $expenses->sum('planned');

        // Needs before wants, and the largest planned amount first within each.
        $inSpendingOrder = fn (Collection $rows): Collection => $rows
            ->sortBy([['is_essential', 'desc'], ['planned', 'desc'], ['name', 'asc']])
            ->values();

        return [
            'month' => $month->format('Y-m'),
            'label' => $month->format('F Y'),
            'previous' => $month->copy()->subMonth()->format('Y-m'),
            'next' => $month->copy()->addMonth()->format('Y-m'),
            'income' => $income->values()->all(),
            'expenses' => $inSpendingOrder($expenses)->all(),
            'totals' => [
                'planned_income' => round($plannedIncome, 2),
                'planned_expenses' => round($plannedExpenses, 2),
                'planned_net' => round($plannedIncome - $plannedExpenses, 2),
                'actual_income' => round((float) $income->sum('actual'), 2),
                'actual_expenses' => round((float) $expenses->sum('actual'), 2),
                'tracked' => $rows->whereNotNull('actual')->count(),
                'rows' => $rows->count(),
            ],
        ];
    }
}
