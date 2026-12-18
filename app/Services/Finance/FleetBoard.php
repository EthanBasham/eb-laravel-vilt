<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\User;

/**
 * The Fleet page: every asset and liability, the properties, and a summary
 * of the balance sheet they make — how it has moved since the last balance
 * update, how long the cash would last, what the debt costs, and how fast net
 * worth is growing a month.
 */
class FleetBoard
{
    public function __construct(private Fleet $fleet) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $holdings = $this->fleet->holdings($user);
        $flows = $this->fleet->flows($user);
        // A flotilla's holdings are listed with it, not on their own.
        $standalone = $holdings->whereNull('flotilla_id');
        $totals = $this->fleet->totals($holdings);
        $breakdown = $this->fleet->netWorthBreakdown($holdings);
        $leaves = $this->fleet->leaves($holdings);

        return [
            'assets' => $standalone->where('side', 'asset')->map->props->values(),
            'liabilities' => $standalone->where('side', 'liability')->map->props->values(),
            'flotillas' => $this->fleet->flotillas($user, $holdings, $flows)->map->props->values(),
            'totals' => $totals,
            'breakdown' => $breakdown,
            'credit' => $this->fleet->credit($holdings),
            'summary' => [
                ...$this->sinceLastUpdate($user, $totals),
                'runway' => $this->runway($breakdown['liquid'], $this->fleet->cashflow($flows, $holdings)['expenses']),
                'debt' => $this->debt($leaves->where('side', 'liability')),
                'momentum' => $this->momentum($leaves, Profile::for($user)),
            ],
        ];
    }

    /**
     * When balances were last updated, and how each total has moved since
     * the last update before this month — measured from before this month,
     * as the overview does, so an update made today does not leave the
     * change at nothing.
     *
     * @param  array{assets: float, liabilities: float, net_worth: float}  $totals
     * @return array{updated_on: ?string, since: array{taken_on: string, assets: float, liabilities: float, net_worth: float}|null}
     */
    private function sinceLastUpdate(User $user, array $totals): array
    {
        $updates = BalanceUpdate::query()->onlyOwnedBy($user);
        $latest = (clone $updates)->latest('taken_at')->first();
        $baseline = $updates->where('taken_at', '<', now()->startOfMonth())->latest('taken_at')->first();

        return [
            'updated_on' => $latest?->taken_at->toDateString(),
            'since' => $baseline ? [
                'taken_on' => $baseline->taken_at->toDateString(),
                'assets' => round($totals['assets'] - $baseline->assets, 2),
                'liabilities' => round($totals['liabilities'] - $baseline->liabilities, 2),
                'net_worth' => round($totals['net_worth'] - $baseline->net_worth, 2),
            ] : null,
        ];
    }

    /**
     * How many months the liquid money would cover today's spending: every
     * expense's run rate and every loan payment, before tax, since tax goes
     * with the income. Months is null with nothing spent.
     *
     * @return array{liquid: float, expenses: float, months: ?float}
     */
    private function runway(float $liquid, float $expenses): array
    {
        return [
            'liquid' => $liquid,
            'expenses' => $expenses,
            'months' => $expenses > 0 ? round(max(0.0, $liquid) / $expenses, 1) : null,
        ];
    }

    /**
     * The debts taken together: their rate weighted by what is owed on each,
     * and what is paid on them a month, escrow and all. Null with nothing
     * owed.
     *
     * @param  Collection<int, Holding>  $debts
     * @return array{average_rate: float, payments: float}|null
     */
    private function debt(Collection $debts): ?array
    {
        $owing = $debts->filter(fn (Holding $debt): bool => $debt->value > 0);
        $owed = (float) $owing->sum->value;

        if ($owed <= 0) {
            return null;
        }

        return [
            'average_rate' => round($owing->sum(fn (Holding $debt): float => $debt->value * $debt->expected_rate) / $owed, 2),
            'payments' => round((float) $owing->sum->payment, 2),
        ];
    }

    /**
     * What net worth gains a month, in two parts:
     *
     * - `controlled` — what you put in: each asset's monthly contribution
     *   plus the principal this month's loan payments pay down (the payment
     *   less a month's interest, as FleetProjector charges it);
     * - `growth` — what the assets earn on their own: a month of each one's
     *   expected rate, as FleetProjector grows it. An account that follows
     *   the market grows at the profile's market return (`market_rate`);
     *   every other asset at its own rate.
     *
     * Read off the leaves, so an account inside another counts once.
     *
     * @param  Collection<int, Holding>  $leaves
     * @return array{contributed: float, principal: float, controlled: float, growth: float, market_rate: float}
     */
    private function momentum(Collection $leaves, Profile $profile): array
    {
        $assets = $leaves->where('side', 'asset');

        $contributed = (float) $assets->sum->monthly_contribution;
        $principal = (float) $leaves->where('side', 'liability')
            ->filter(fn (Holding $debt): bool => $debt->value > 0)
            ->sum(fn (Holding $debt): float => min($debt->value, max(0.0, $debt->principal_and_interest - $debt->value * $debt->expected_rate / 100 / 12)));
        $growth = (float) $assets->sum(fn (Holding $asset): float => max(0.0, $asset->value) * Amortization::monthlyGrowth($asset->expected_rate));

        return [
            'contributed' => round($contributed, 2),
            'principal' => round($principal, 2),
            'controlled' => round($contributed + $principal, 2),
            'growth' => round($growth, 2),
            'market_rate' => (float) $profile->market_return_rate,
        ];
    }
}
