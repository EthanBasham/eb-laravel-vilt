<?php

namespace App\Services\Finance;

use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;

/**
 * The page for one flotilla: its asset, the loans against it, the income
 * and expenses hung off them, and what it all comes to.
 */
class FlotillaBoard
{
    public function __construct(
        private LoanHistory $history,
    ) {}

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
            // What has changed about its loans, newest first.
            'history' => $flotilla->loans->flatMap(fn (Holding $loan): array => $this->history->for($loan))->sortByDesc('on')->values(),
            // What a flow can be hung off: any holding in the flotilla.
            'holdings' => $flotilla->holdings->sortBy(fn (Holding $holding): int => $holding->is_asset ? 0 : 1)
                ->map(fn (Holding $holding): array => ['id' => $holding->id, 'name' => $holding->name])->values(),
        ];
    }
}
