<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;

/**
 * Brings a connected bank's transactions up to date through Plaid's
 * /transactions/sync, carrying on from the item's cursor.
 *
 *  - Added ones are stored unreviewed and guessed (TransactionGuesser).
 *    A posted transaction that replaces a pending one takes over its guess
 *    or the user's choice, and the pending one goes.
 *  - Everything still unreviewed is guessed again, as an income or expense
 *    added since may be what an earlier one was for.
 *  - Modified ones are updated; an approved one's actual is rewritten, and
 *    one split between expenses whose amount or month changed is up for
 *    review again.
 *  - Removed ones go, except an approved one, which is kept marked removed
 *    (so the review page can say so) and taken out of its actual.
 *
 * Only transactions from the review-from date on are stored: the first of
 * the month the user first connected a bank. Plaid sends ~90 days on the
 * first sync, and older months are not asked about.
 *
 * Every page is fetched before anything is written, and the cursor is only
 * saved with what it covers: when Plaid's data changes mid-way
 * (TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION) it starts over from the
 * saved cursor, as Plaid asks.
 */
class TransactionSync
{
    private const RESTARTS = 3;

    public function __construct(private PlaidClient $client, private TransactionGuesser $guesser, private TransactionReview $review) {}

    /**
     * Syncs one bank's transactions. Throws PlaidException when Plaid
     * refuses; returns how many were added.
     */
    public function sync(PlaidItem $item): int
    {
        $changes = $this->fetch($item);
        $from = $this->reviewFrom($item->user_id);
        $accounts = $item->accounts()->get()->keyBy('account_id');

        DB::transaction(function () use ($item, $changes, $from, $accounts): void {
            foreach ([...$changes['added'], ...$changes['modified']] as $plaid) {
                $this->store($plaid, $accounts, $from);
            }

            $this->remove(array_column($changes['removed'], 'transaction_id'));

            $item->update(['transactions_cursor' => $changes['cursor']]);
        });

        $this->guesser->guess($item->user, BankTransaction::query()->onlyOwnedBy($item->user)->where('status', 'unreviewed')->get());

        return count($changes['added']);
    }

    /**
     * The first day transactions are stored and asked about: the first of
     * the month the user's earliest bank still connected was connected.
     */
    public function reviewFrom(int $userId): Carbon
    {
        $first = PlaidItem::query()->where('user_id', $userId)->min('created_at');

        return Carbon::parse($first ?? now())->startOfMonth();
    }

    /**
     * Every page since the item's cursor.
     *
     * @return array{added: list<array<string, mixed>>, modified: list<array<string, mixed>>, removed: list<array{transaction_id: string}>, cursor: string|null}
     */
    private function fetch(PlaidItem $item): array
    {
        for ($attempt = 0; ; $attempt++) {
            $changes = ['added' => [], 'modified' => [], 'removed' => [], 'cursor' => $item->transactions_cursor];

            try {
                do {
                    $page = $this->client->transactionsSync($item->access_token, $changes['cursor']);

                    array_push($changes['added'], ...$page['added']);
                    array_push($changes['modified'], ...$page['modified']);
                    array_push($changes['removed'], ...$page['removed']);
                    // Not ready yet: nothing to carry on from, so ask again next time.
                    $changes['cursor'] = $page['status'] === 'NOT_READY' ? $changes['cursor'] : $page['next_cursor'];
                } while ($page['has_more']);

                return $changes;
            } catch (PlaidException $e) {
                if ($e->errorCode !== 'TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION' || $attempt >= self::RESTARTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Stores an added or modified transaction.
     *
     * @param  array<string, mixed>  $plaid
     * @param  Collection<string, PlaidAccount>  $accounts
     */
    private function store(array $plaid, Collection $accounts, Carbon $from): void
    {
        $account = $accounts->get($plaid['account_id']);
        $on = Carbon::parse($plaid['authorized_date'] ?? $plaid['date']);

        if ($account === null || $on->lt($from)) {
            return;
        }

        $category = $plaid['personal_finance_category'] ?? [];
        $attributes = [
            'user_id' => $account->user_id,
            'plaid_account_id' => $account->id,
            'pending_transaction_id' => $plaid['pending_transaction_id'] ?? null,
            'on' => $on,
            'posted_on' => Carbon::parse($plaid['date']),
            'amount' => round((float) $plaid['amount'], 2),
            'currency' => $plaid['iso_currency_code'] ?? null,
            'name' => $plaid['name'] ?? $plaid['merchant_name'] ?? 'Unknown',
            'merchant_name' => $plaid['merchant_name'] ?? null,
            'merchant_key' => BankTransaction::keyFor($plaid['merchant_name'] ?? null, $plaid['name'] ?? ''),
            'category' => $category['primary'] ?? null,
            'category_detailed' => $category['detailed'] ?? null,
            'is_pending' => (bool) ($plaid['pending'] ?? false),
        ];

        $transaction = BankTransaction::query()->where('transaction_id', $plaid['transaction_id'])->first();

        if ($transaction !== null) {
            $isMoved = abs($transaction->amount - $attributes['amount']) >= 0.005 || ($transaction->counts_in === null && ! $transaction->on->isSameMonth($on));

            if ($isMoved && $transaction->is_spending && $transaction->transaction_match_id !== null) {
                $this->review->breakSplit($transaction);
            }

            $before = $this->review->snapshot($transaction);
            $transaction->update($attributes);
            $this->review->rewriteAround($before, $transaction);

            return;
        }

        // A posted transaction takes over what was decided about the pending one.
        $pending = $attributes['pending_transaction_id'] === null ? null
            : BankTransaction::query()->where('transaction_id', $attributes['pending_transaction_id'])->first();

        BankTransaction::query()->create([
            ...$attributes,
            'transaction_id' => $plaid['transaction_id'],
            'status' => 'unreviewed',
            'is_user_choice' => false,
            ...($pending?->only(['flow_id', 'counts_in', 'tax_payment_id', 'counter_holding_id', 'guessed_as', 'guess_reason', 'is_user_choice']) ?? []),
        ]);

        $pending?->delete();
    }

    /**
     * Takes out transactions the bank no longer reports.
     *
     * @param  list<string>  $ids
     */
    private function remove(array $ids): void
    {
        BankTransaction::query()->whereIn('transaction_id', $ids)->get()->each(function (BankTransaction $transaction): void {
            if ($transaction->status !== 'approved') {
                $transaction->delete();

                return;
            }

            // What is left of a split no longer adds up: its other charges are to be decided about again.
            if ($transaction->is_spending && $transaction->transaction_match_id !== null) {
                $this->review->breakSplit($transaction);
                $transaction->update(['status' => 'approved', 'guessed_as' => 'expense', 'removed_at' => now()]);

                return;
            }

            $before = $this->review->snapshot($transaction);
            $transaction->update(['removed_at' => now()]);
            $this->review->rewriteAround($before, $transaction);
        });
    }
}
