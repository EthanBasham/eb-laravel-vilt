<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\User;

/**
 * The user's banks connected through Plaid: connecting one, refreshing what
 * it holds, and removing it. With TransactionSync, which it drives, the
 * only caller of PlaidClient.
 *
 * A refresh stores each account's balance as Plaid last fetched it. It never
 * touches a holding: those balances only fill in the quick balance update,
 * which the user saves (BalanceRecorder::record) as with any other. Then it
 * syncs the bank's transactions; one whose transactions Plaid has not got
 * ready yet (PRODUCT_NOT_READY, just after connecting) waits for the next.
 */
class PlaidConnections
{
    public function __construct(private PlaidClient $client, private TransactionSync $transactions) {}

    /**
     * Whether this install connects banks and ends connections at Plaid,
     * rather than sharing another's (PlaidItemTransfer).
     */
    public function managesItems(): bool
    {
        return (bool) config('services.plaid.manages_connections');
    }

    /**
     * A token opening Link: to connect a bank, or for an item, to sign in to
     * it again.
     */
    public function linkToken(User $user, ?PlaidItem $item = null): string
    {
        return $this->client->linkToken($user, $item?->access_token);
    }

    /**
     * Keeps the bank Link connected, with its accounts and their balances.
     */
    public function connect(User $user, string $publicToken): PlaidItem
    {
        $exchanged = $this->client->exchange($publicToken);

        $item = PlaidItem::query()->create([
            'user_id' => $user->id,
            'item_id' => $exchanged['item_id'],
            'access_token' => $exchanged['access_token'],
        ]);

        $this->refresh($item);

        return $item;
    }

    /**
     * Fetches the item's accounts and balances, then its transactions. An
     * account the bank no longer lists goes, with its match and its
     * transactions. Returns whether it worked; when it
     * didn't, the item's status says why — a bank that wants the user to
     * sign in again is `login_required`.
     */
    public function refresh(PlaidItem $item): bool
    {
        try {
            $fetched = $this->client->accounts($item->access_token);
        } catch (PlaidException $e) {
            $item->update(['status' => $e->needsLogin() ? 'login_required' : 'error', 'error_code' => $e->errorCode]);

            return false;
        }

        DB::transaction(function () use ($item, $fetched): void {
            $now = now();

            foreach ($fetched['accounts'] as $account) {
                PlaidAccount::query()->updateOrCreate(
                    ['account_id' => $account['account_id']],
                    [
                        'user_id' => $item->user_id,
                        'plaid_item_id' => $item->id,
                        'name' => $account['name'],
                        'official_name' => $account['official_name'] ?? null,
                        'mask' => $account['mask'] ?? null,
                        'type' => $account['type'],
                        'subtype' => $account['subtype'] ?? null,
                        'current_balance' => $account['balances']['current'] ?? null,
                        'available_balance' => $account['balances']['available'] ?? null,
                        'currency' => $account['balances']['iso_currency_code'] ?? null,
                        'balance_at' => isset($account['balances']['last_updated_datetime'])
                            ? Carbon::parse($account['balances']['last_updated_datetime'])->setTimezone(config('app.timezone'))
                            : $now,
                    ],
                );
            }

            $item->accounts()->whereNotIn('account_id', array_column($fetched['accounts'], 'account_id'))->delete();

            $item->update([
                'institution_id' => $fetched['item']['institution_id'] ?? $item->institution_id,
                'institution_name' => $fetched['item']['institution_name'] ?? $item->institution_name,
                'status' => 'ok',
                'error_code' => null,
                'refreshed_at' => $now,
            ]);
        });

        try {
            $this->transactions->sync($item);
        } catch (PlaidException $e) {
            if ($e->errorCode === 'PRODUCT_NOT_READY') {
                return true;
            }

            $item->update(['status' => $e->needsLogin() ? 'login_required' : 'error', 'error_code' => $e->errorCode]);

            return false;
        }

        return true;
    }

    /**
     * Ends the item at Plaid, then forgets it and its accounts. One Plaid no
     * longer knows is forgotten all the same. One shared from another install
     * is only forgotten: ending it at Plaid would end it there too.
     */
    public function remove(PlaidItem $item): void
    {
        if ($this->managesItems()) {
            try {
                $this->client->removeItem($item->access_token);
            } catch (PlaidException $e) {
                if (! in_array($e->errorCode, ['ITEM_NOT_FOUND', 'INVALID_ACCESS_TOKEN'], true)) {
                    throw $e;
                }
            }
        }

        $item->delete();
    }

    /**
     * Matches the user's Plaid accounts to holdings, by account id: a
     * holding id, or null for none. Cleared first, so two accounts can
     * swap holdings without tripping over one holding per account.
     *
     * @param  array<int, int|null>  $matches
     */
    public function match(User $user, array $matches): void
    {
        DB::transaction(function () use ($user, $matches): void {
            $accounts = PlaidAccount::query()->onlyOwnedBy($user)->whereKey(array_keys($matches));

            $accounts->clone()->update(['holding_id' => null]);
            // Read after clearing: a model still holding its old match would see no change to save.
            $accounts->get()->each(fn (PlaidAccount $account) => $account->update(['holding_id' => $matches[$account->id]]));
        });
    }
}
