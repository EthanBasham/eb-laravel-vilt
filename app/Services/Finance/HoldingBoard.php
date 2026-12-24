<?php

namespace App\Services\Finance;

use App\Models\Finance\Holding;
use App\Models\Finance\PaycheckLine;
use App\Models\User;

/**
 * The page for one holding: what is inside it, what it earns and costs, and
 * what is owed against it.
 */
class HoldingBoard
{
    public function __construct(
        private LoanHistory $history,
        private CardBoard $cards,
        private BalanceHistoryBoard $balances,
        private CashAccountBoard $cash,
        private LoanBoard $loans,
        private ContributionBoard $contributions,
    ) {}

    /**
     * @param  array<string, mixed>  $input  What the page's own tools are asked, from its address (LoanBoard).
     * @return array<string, mixed>
     */
    public function for(User $user, Holding $holding, array $input = []): array
    {
        $holding->load(['positions', 'parent', 'children.positions', 'flows.holding', 'flows.account', 'flows.children', 'flotilla', 'escrowFlows', 'loanRecords.account', 'securedBy', 'securedDebts.escrowFlows', 'securedDebts.loanRecords', 'securedDebts.positions', 'securedDebts.children.positions']);
        $holding->loadExists('paycheckLines as set_by_payroll');

        // As Fleet::holdings() does: each account inside is handed its parent
        // and an empty set of children, which its accessors would otherwise
        // go back to the database for, one account at a time.
        $holding->children->each(fn (Holding $child) => $child
            ->setRelation('parent', $holding)
            ->setRelation('children', $holding->newCollection()));

        // A loan's escrow is part of its payment, not listed with its costs.
        $holding->setRelation('flows', $holding->flows->reject->is_escrow->values());

        $debt = (float) $holding->securedDebts->sum->value;
        $income = (float) $holding->flows->where('direction', 'income')->sum->current_monthly_amount;
        $expenses = (float) $holding->flows->where('direction', 'expense')->sum->current_monthly_amount;

        $months = $this->balances->forHolding($holding);

        return [
            'holding' => $holding->props,
            'parent' => $holding->parent?->only(['id', 'name', 'type']),
            'flotilla' => $holding->flotilla?->only(['id', 'name', 'kind']),
            // The accounts inside a compound holding, largest first.
            'children' => $holding->children->sortByDesc->value->map->props->values(),
            'positions' => $holding->positions->sortByDesc('value')->map->props->values(),
            'flows' => $holding->flows->map->props->values(),
            // The paycheck lines paid into it, which set its contribution.
            'payroll' => $holding->paycheckLines()->with('flow.paycheckLines')->get()
                ->map(fn (PaycheckLine $line): array => [...$line->props, 'job' => $line->flow->name])->values(),
            // What has changed about a loan, newest first.
            'history' => $holding->is_asset ? [] : $this->history->for($holding),
            // Its balance at each balance update, by month.
            'balance_history' => $months,
            // How far its balance has moved this year.
            'change' => $this->changeThisYear($holding, $months),
            // A credit card's rewards, charges and statements.
            'card' => $holding->has_rewards ? $this->cards->for($user, $holding) : null,
            // What goes into and out of a cash account, and its days ahead.
            'cash' => $this->cash->appliesTo($holding) ? $this->cash->for($user, $holding) : null,
            // A loan's next payment, progress and what paying more would do.
            'loan' => $this->loans->appliesTo($holding) ? $this->loans->for($user, $holding, $input) : null,
            // What goes into a retirement account or HSA, against its limit.
            'contributions' => $this->contributions->appliesTo($holding) ? $this->contributions->for($user, $holding) : null,
            'secured_by' => $holding->securedBy?->only(['id', 'name']),
            'secured_debts' => $holding->securedDebts->map->props->values(),
            'summary' => [
                'equity' => round($holding->value - $debt, 2),
                'debt' => round($debt, 2),
                'monthly_income' => round($income, 2),
                'monthly_expenses' => round($expenses, 2),
                'monthly_net' => round($income - $expenses, 2),
                // What an asset losing value costs to have: what it costs to
                // run, its loans' interest, and the value it loses.
                'monthly_cost' => $holding->is_asset && $holding->expected_rate < 0
                    ? round($expenses + (float) $holding->securedDebts->sum(fn (Holding $debt): float => $debt->value * $debt->expected_rate / 100 / 12) - $holding->value * $holding->expected_rate / 100 / 12, 2)
                    : null,
                // Cash thrown off in a year against what the holding is worth.
                'cash_yield' => $holding->value > 0 ? round(($income - $expenses) * 12 / $holding->value * 100, 2) : null,
            ],
            // What a debt can be secured against: the user's other assets.
            // Names only, so the fleet is not loaded for it.
            'assets' => Holding::query()->onlyOwnedBy($user)->onlyTopLevel()->onlyAssets()->whereKeyNot($holding->id)
                ->inDefaultOrder()->get(Holding::NAMING_COLUMNS)->map->only(['id', 'name'])->values(),
        ];
    }

    /**
     * How far its balance is from the last recorded before this year, or
     * with none, the earliest this year. Null with nothing to measure from.
     *
     * @param  list<array<string, mixed>>  $months  BalanceHistoryBoard::forHolding(), newest first.
     * @return array{amount: float, since: string}|null
     */
    private function changeThisYear(Holding $holding, array $months): ?array
    {
        $months = collect($months);
        $from = $months->first(fn (array $month): bool => $month['month'] < now()->format('Y').'-01') ?? $months->last();

        if ($from === null || $from['month'] === now()->format('Y-m')) {
            return null;
        }

        return ['amount' => round($holding->value - $from['balance'], 2), 'since' => $from['updates'][0]['taken_at']];
    }
}
