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
 * An account with no match is offered a suggestion: an unmatched holding of
 * the type its Plaid type points to (an account inside another goes by the
 * outer one's type, a 401(k) by its plan), the bank's own first, then one
 * whose name carries the account's last four digits.
 */
class PlaidConnectionsBoard
{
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
                'accounts' => $item->accounts->map(fn (PlaidAccount $account): array => [
                    ...$account->props,
                    'suggested_holding_id' => $account->holding_id === null ? $this->suggestion($account, $item, $choices, $taken) : null,
                ])->values()->all(),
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
     * @param  Collection<int, Holding>  $choices
     * @param  Collection<int, int>  $taken  Grows by the suggestion made.
     */
    private function suggestion(PlaidAccount $account, PlaidItem $item, Collection $choices, Collection $taken): ?int
    {
        $type = $account->suggested_type;

        if ($type === null) {
            return null;
        }

        $candidates = $choices
            ->reject(fn (Holding $holding): bool => $taken->contains($holding->id))
            ->filter(fn (Holding $holding): bool => ($holding->parent?->type ?? $holding->type) === $type);

        $bank = str($item->institution_name ?? '')->lower()->squish()->toString();
        $isAtBank = function (Holding $holding) use ($bank): bool {
            $institution = str($holding->institution ?? $holding->parent?->institution ?? '')->lower()->squish()->toString();

            return $bank !== '' && $institution !== '' && (str_contains($bank, $institution) || str_contains($institution, $bank));
        };
        $carriesMask = fn (Holding $holding): bool => $account->mask !== null && str_contains($holding->full_name, $account->mask);

        $suggested = ($candidates->first(fn (Holding $holding): bool => $isAtBank($holding) && $carriesMask($holding))
            ?? $candidates->first($isAtBank)
            ?? $candidates->first($carriesMask))?->id;

        if ($suggested !== null) {
            $taken->push($suggested);
        }

        return $suggested;
    }
}
