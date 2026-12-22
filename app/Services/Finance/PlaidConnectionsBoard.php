<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\User;

/**
 * The Bank connections page: each bank connected through Plaid, its
 * accounts with their balances and the holding each is matched to, and the
 * holdings an account can be matched to — those worth a balance of their
 * own (not one valued by the accounts or positions inside it).
 *
 * Each account comes with the holdings it could stand for, best first
 * (PlaidHoldingMatcher), for the page to recommend those not taken. One with
 * no match is offered a suggestion: the best of them still free, if its bank
 * or last four digits agree too.
 */
class PlaidConnectionsBoard
{
    public function __construct(private PlaidHoldingMatcher $matcher) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $items = PlaidItem::query()->onlyOwnedBy($user)->with(['accounts' => fn ($query) => $query->orderBy('type')->orderBy('name')])->orderBy('institution_name')->get();
        $choices = $this->choices($user);
        // Taken by a match, or by a suggestion already made: none is offered twice.
        $taken = $items->flatMap->accounts->pluck('holding_id')->filter()->values();

        return [
            'is_configured' => filled(config('services.plaid.client_id')) && filled(config('services.plaid.secret')),
            'environment' => config('services.plaid.env'),
            'manages_connections' => (bool) config('services.plaid.manages_connections'),
            'items' => $items->map(fn (PlaidItem $item): array => [
                ...$item->props,
                'accounts' => $item->accounts->map(function (PlaidAccount $account) use ($item, $choices, $taken): array {
                    $ranked = $this->matcher->rank($account, $item, $choices);

                    return [
                        ...$account->props,
                        'suggested_holding_id' => $account->holding_id === null ? $this->suggestion($ranked, $taken) : null,
                        'ranked_holding_ids' => $ranked->pluck('holding_id')->all(),
                    ];
                })->values()->all(),
            ])->values()->all(),
            'holdings' => $choices->map(fn (Holding $holding): array => [
                'id' => $holding->id,
                'name' => $holding->full_name,
                'type_label' => $holding->type_label,
                'side' => $holding->side,
                'institution' => $holding->institution ?? $holding->parent?->institution,
            ])->values()->all(),
        ];
    }

    /**
     * Every holding that takes a balance of its own, in the Fleet's order.
     *
     * @return Collection<int, Holding>
     */
    private function choices(User $user): Collection
    {
        return Holding::query()->onlyOwnedBy($user)
            ->with('parent')->withCount(['children', 'positions'])
            ->get()
            ->filter(fn (Holding $holding): bool => $holding->children_count === 0 && $holding->positions_count === 0)
            ->sortBy([['side', 'asc'], fn (Holding $a, Holding $b): int => strcmp($a->full_name, $b->full_name)])
            ->values();
    }

    /**
     * @param  Collection<int, array{holding_id: int, is_likely: bool}>  $ranked
     * @param  Collection<int, int>  $taken  Grows by the suggestion made.
     */
    private function suggestion(Collection $ranked, Collection $taken): ?int
    {
        $suggested = $ranked->first(fn (array $match): bool => $match['is_likely'] && ! $taken->contains($match['holding_id']))['holding_id'] ?? null;

        if ($suggested !== null) {
            $taken->push($suggested);
        }

        return $suggested;
    }
}
