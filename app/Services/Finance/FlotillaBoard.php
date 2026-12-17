<?php

namespace App\Services\Finance;

use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Refinance;

/**
 * The page for one flotilla: its asset, the loans against it, the income
 * and expenses hung off them, and what it all comes to.
 */
class FlotillaBoard
{
    /**
     * @return array<string, mixed>
     */
    public function for(Flotilla $flotilla): array
    {
        $flotilla->load(['holdings.refinances.account', 'holdings.escrowFlows', 'holdings.positions', 'holdings.children.positions', 'holdings.flows.holding', 'holdings.flows.account', 'holdings.flows.children', 'holdings.flows.percentOf']);

        // As Fleet::flows() does, so each flow's accessors do not go back to
        // the database for its parent.
        $flotilla->flows->each(fn (Flow $flow) => $flow->setRelation('parent', null));

        $summary = $flotilla->props;

        return [
            'flotilla' => [
                ...$summary,
                // Cash thrown off in a year, after the loans' payments,
                // against what the asset is worth.
                'cash_yield' => $flotilla->value > 0 ? round(($summary['monthly_net'] - $summary['loan_payments']) * 12 / $flotilla->value * 100, 2) : null,
            ],
            'flows' => $flotilla->flows->sortBy([['direction', 'desc'], ['id', 'asc']])->map->props->values(),
            // Each loan's refinances, oldest first, with the terms each
            // brought in: the next one's old terms, or the loan's own today.
            'refinances' => $flotilla->loans->flatMap(fn (Holding $loan): array => $loan->refinances->values()->map(fn (Refinance $refinance, int $position): array => [
                ...$refinance->props,
                'loan_name' => $loan->name,
                'new_rate' => $loan->refinances[$position + 1]->old_rate ?? $loan->annual_rate,
                'new_payment' => round($loan->paymentIn($refinance->first_payment_month), 2),
                'new_escrow' => round($loan->escrowIn($refinance->first_payment_month), 2),
                'is_latest' => $position === $loan->refinances->count() - 1,
            ])->all())->values(),
            // Where cash taken out of a refinance can be paid in.
            'accounts' => Holding::query()->where('user_id', $flotilla->user_id)->onlyAssets()->whereNotIn('type', ['real_estate', 'vehicle', 'business'])
                ->whereDoesntHave('children')->orderBy('name')->get(Holding::NAMING_COLUMNS)
                ->map(fn (Holding $account): array => ['id' => $account->id, 'name' => $account->name])->values(),
            // What a flow can be hung off: any holding in the flotilla.
            'holdings' => $flotilla->holdings->sortBy(fn (Holding $holding): int => $holding->is_asset ? 0 : 1)
                ->map(fn (Holding $holding): array => ['id' => $holding->id, 'name' => $holding->name])->values(),
        ];
    }
}
