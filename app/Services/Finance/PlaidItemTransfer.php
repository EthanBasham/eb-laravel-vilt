<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Models\Finance\PlaidItem;
use App\Models\User;
use RuntimeException;

/**
 * Shares connected banks between two installs, so one bank login serves both
 * and takes one of Plaid's limited Items. The install that manages the
 * connections exports them; the other imports them and only reads.
 *
 * The access tokens leave here decrypted, since each install encrypts with
 * its own APP_KEY: only ever pipe an export into an import. Matches, balances
 * and the transactions cursor stay behind. The importing install fetches its
 * own, from the start, and its later imports leave them alone.
 */
class PlaidItemTransfer
{
    public function __construct(private PlaidConnections $connections) {}

    /**
     * @return array{env: string, items: list<array{user_email: string, item_id: string, access_token: string, institution_id: string|null, institution_name: string|null, connected_at: string}>}
     */
    public function export(): array
    {
        return [
            'env' => config('services.plaid.env'),
            'items' => PlaidItem::query()->with('user')->orderBy('id')->get()->map(fn (PlaidItem $item): array => [
                'user_email' => $item->user->email,
                'item_id' => $item->item_id,
                'access_token' => $item->access_token,
                'institution_id' => $item->institution_id,
                'institution_name' => $item->institution_name,
                'connected_at' => $item->created_at->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * Keeps every exported bank, or none when one of them can't be. Each
     * goes to the user with the same email, or all to `$owner` when given.
     *
     * @param  array<string, mixed>  $export
     * @return Collection<int, PlaidItem>
     */
    public function import(array $export, ?User $owner = null): Collection
    {
        if ($this->connections->managesItems()) {
            throw new RuntimeException('This install manages its own bank connections, so disconnecting a shared bank here would end it everywhere. Set PLAID_MANAGES_CONNECTIONS=false first.');
        }

        if (! is_string($export['env'] ?? null) || ! is_array($export['items'] ?? null)) {
            throw new RuntimeException('That is not an export from finance:plaid-export.');
        }

        if ($export['env'] !== config('services.plaid.env')) {
            throw new RuntimeException("The export is from Plaid's {$export['env']} environment, and this install uses ".config('services.plaid.env').'. Set PLAID_ENV and PLAID_SECRET to match.');
        }

        return DB::transaction(fn (): Collection => collect($export['items'])->map(fn (array $exported): PlaidItem => $this->keep($exported, $owner)));
    }

    /**
     * @param  array<string, mixed>  $exported
     */
    private function keep(array $exported, ?User $owner): PlaidItem
    {
        $user = $owner ?? User::query()->firstWhere('email', $exported['user_email']);

        if ($user === null) {
            throw new RuntimeException("No user here has the email {$exported['user_email']}. Give the user's id with --user.");
        }

        $item = PlaidItem::query()->firstOrNew(['item_id' => $exported['item_id']]);

        if ($item->exists && $item->user_id !== $user->id) {
            throw new RuntimeException("{$exported['institution_name']} is already connected here for another user.");
        }

        // Connected when it was there, so both review the same transactions.
        $item->forceFill([
            'user_id' => $user->id,
            'access_token' => $exported['access_token'],
            'institution_id' => $exported['institution_id'],
            'institution_name' => $exported['institution_name'],
            'status' => 'ok',
            'error_code' => null,
            'created_at' => Carbon::parse($exported['connected_at'])->setTimezone(config('app.timezone')),
        ])->save();

        return $item;
    }
}
