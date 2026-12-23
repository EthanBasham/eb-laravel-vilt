<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\BankTransaction;
use App\Models\User;

/**
 * Finds the two sides of one transfer: money out of one of the user's
 * connected accounts and the same amount into another within days.
 */
class TransferPairs
{
    /** How many days a transfer can take to arrive. */
    private const DAYS = 5;

    /**
     * The pairs still up for review, neither side thought to be an expense or
     * income: the incoming side's id by the outgoing one's.
     *
     * @param  Collection<int, BankTransaction>  $transactions
     * @return array<int, int>
     */
    public function in(Collection $transactions): array
    {
        return $this->match($transactions->filter(fn (BankTransaction $transaction): bool => $transaction->status === 'unreviewed' && $transaction->guessed_as === 'transfer' && ! $transaction->is_pending));
    }

    /**
     * How many rows the user has left to review, whichever tab they are in: a
     * transfer seen from both accounts is one. Pending ones aren't counted.
     */
    public function countToReview(User $user): int
    {
        $transactions = BankTransaction::query()->onlyOwnedBy($user)->onlyReviewable()->get(['id', 'plaid_account_id', 'on', 'amount', 'status', 'guessed_as', 'is_pending']);

        return $transactions->count() - count($this->in($transactions));
    }

    /**
     * The incoming side's id by the outgoing one's, among transactions that
     * may be transfers.
     *
     * @param  Collection<int, BankTransaction>  $sides
     * @return array<int, int>
     */
    public function match(Collection $sides): array
    {
        $arrivals = $sides->toBase()->reject->is_spending->keyBy('id');
        $pairs = [];

        foreach ($sides->filter->is_spending->sortBy([['on', 'asc'], ['id', 'asc']]) as $sent) {
            $apart = fn (BankTransaction $arrival): int => (int) abs($arrival->on->diffInDays($sent->on, false));
            $arrival = $arrivals
                ->filter(fn (BankTransaction $arrival): bool => $arrival->plaid_account_id !== $sent->plaid_account_id && abs($arrival->amount + $sent->amount) < 0.005 && $apart($arrival) <= self::DAYS)
                ->sortBy($apart)->first();

            if ($arrival !== null) {
                $pairs[$sent->id] = $arrival->id;
                $arrivals->forget($arrival->id);
            }
        }

        return $pairs;
    }
}
