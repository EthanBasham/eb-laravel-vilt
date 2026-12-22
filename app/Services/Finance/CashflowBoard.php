<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\Finance\Transfer;
use App\Models\User;

/**
 * Income & expenses: every flow, what they come to a month, and the
 * automated transfers between accounts.
 *
 * A flotilla's flows are listed as one line on each side, under its name —
 * what it brings in, and what it costs with its loans' payments counted in
 * — and itemised on its own page. A loan in no flotilla has a line of its own,
 * linked to the loan. Payments count in the page's expenses, escrow and all,
 * so the lines add up to the totals.
 *
 * Only what is still to come is listed: a past one-time amount, or a flow
 * that has ended, is edited from a month it landed in on Month at a Glance.
 */
class CashflowBoard
{
    public function __construct(
        private Fleet $fleet,
        private TaxCalculator $tax,
        private CardBoard $cards,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $flows = $this->fleet->flows($user);
        $holdings = $this->fleet->holdings($user);
        $loans = $holdings->where('side', 'liability');
        $flotillas = $this->fleet->flotillas($user, $holdings, $flows);
        $inFlotillas = $flotillas->flatMap->flows->pluck('id');
        // Forward-looking: a one-time amount already paid and a flow that has
        // ended are listed on the glance pages instead. Neither counts in a
        // month's run rate anyway. An escrow is in its loan's payment.
        // An expense with a history shows one term, as on Household expenses.
        $hiddenTerms = $this->fleet->hiddenTermIds($this->fleet->flowLeaves($flows));
        $standalone = $flows->whereNotIn('id', $inFlotillas)->whereNotIn('id', $hiddenTerms)->reject(fn (Flow $flow): bool => $flow->is_past || $flow->is_escrow);
        $loanPayments = (float) $loans->sum->payment;

        $cashflow = $this->fleet->cashflow($flows, $holdings, $this->tax->monthlyRunRateTax($this->fleet->flowLeaves($flows), Profile::for($user)));

        $expensesByCategory = $this->byCategory($flows->where('direction', 'expense')->reject->is_escrow);

        if ($loanPayments > 0) {
            $expensesByCategory = $expensesByCategory->push(['label' => 'Loan payments', 'value' => round($loanPayments, 2)])->sortByDesc('value')->values();
        }

        return [
            'income' => $standalone->where('direction', 'income')->map->props->values()
                ->concat($flotillas->map(fn (Flotilla $flotilla): ?array => $this->flotillaLine($flotilla, 'income'))->filter()->values()),
            'expenses' => $standalone->where('direction', 'expense')->map->props->values()
                ->concat($loans->whereNull('flotilla_id')->map(fn (Holding $loan): ?array => $this->fleet->loanLine($loan))->filter()->values())
                ->concat($flotillas->map(fn (Flotilla $flotilla): ?array => $this->flotillaLine($flotilla, 'expense'))->filter()->values()),
            'cashflow' => $cashflow,
            'income_by_category' => $this->byCategory($flows->where('direction', 'income')),
            'expenses_by_category' => $expensesByCategory,
            // What a flow can belong to, a flotilla as one choice.
            'holdings' => $this->fleet->flowOwners($user),
            // Each card's spend and cashback, and expenses that would earn more elsewhere.
            'card_rewards' => $this->cards->summary($user, $flows),
            'transfers' => Transfer::query()->onlyOwnedBy($user)->inDefaultOrder()->with(['from.parent', 'to.parent'])->get()->map->props->values(),
        ];
    }

    /**
     * A flotilla's one line on a side, or null when it has nothing there.
     * Shaped as a flow's props are, as far as the table reads them, and
     * marked `is_flotilla` so the table links it to the flotilla instead of
     * offering to edit it.
     *
     * @return array<string, mixed>|null
     */
    private function flotillaLine(Flotilla $flotilla, string $direction): ?array
    {
        $flows = $flotilla->flows->where('direction', $direction);
        $loans = $direction === 'expense' ? $flotilla->loans->filter(fn (Holding $loan): bool => $loan->payment > 0) : collect();

        if ($flows->isEmpty() && $loans->isEmpty()) {
            return null;
        }

        $current = (float) $flows->sum->current_monthly_amount + (float) $loans->sum->payment;

        return [
            'id' => "flotilla-{$flotilla->id}-{$direction}",
            'is_flotilla' => true,
            'flotilla_id' => $flotilla->id,
            'direction' => $direction,
            'name' => $flotilla->name,
            'category_label' => $flotilla->kind_label,
            'items_count' => $flows->count() + $loans->count(),
            'loan_payments' => round((float) $loans->sum->payment, 2),
            'frequency' => 'monthly',
            'monthly_amount' => round($current, 2),
            'current_monthly_amount' => round($current, 2),
            'is_running' => true,
        ];
    }

    /**
     * What each category comes to a month right now, largest first. A
     * category with nothing running is left out.
     *
     * @param  Collection<int, Flow>  $flows
     * @return Collection<int, array{label: string, value: float}>
     */
    private function byCategory(Collection $flows): Collection
    {
        return $flows->groupBy('category_label')
            ->map(fn (Collection $group, string $label): array => ['label' => $label, 'value' => round((float) $group->sum->current_monthly_amount, 2)])
            ->filter(fn (array $category): bool => $category['value'] > 0)
            ->sortByDesc('value')
            ->values();
    }
}
