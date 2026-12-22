<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Models\Finance\Actual;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Profile;
use App\Models\Finance\TransactionMatch;
use App\Models\User;

/**
 * What the user decides about bank transactions, and what follows from it.
 *
 * Approving a charge against an expense makes it official: the expense's
 * actual for the month it was charged becomes the total of its approved
 * transactions that month, replacing any figure typed or filled in for it.
 * Undoing the last one clears the month. A deposit approved against an
 * income is only confirmed: nothing is recorded to incomes.
 *
 * Deposits that only add up together are confirmed together (match()), and
 * undone together: deciding again about any one of them frees the others.
 *
 * A pending charge cannot be approved — its amount can still change — so
 * placing one only records the choice (`is_user_choice`), which carries
 * over to the posted transaction that replaces it.
 *
 * Deciding about one merchant re-guesses that merchant's other unreviewed
 * transactions (never a reviewed one, or one the user has placed).
 */
class TransactionReview
{
    public function __construct(private TransactionGuesser $guesser, private DepositMatcher $matcher) {}

    /**
     * Approves each transaction as it was guessed, or against `$flow` when
     * one is given (which also moves it). Returns how many could not be,
     * having no expense or income to go against.
     *
     * @param  Collection<int, BankTransaction>  $transactions
     */
    public function approve(User $user, Collection $transactions, ?Flow $flow = null): int
    {
        $leaves = $this->guesser->leaves($user);
        $skipped = 0;

        DB::transaction(function () use ($transactions, $flow, $leaves, &$skipped): void {
            foreach ($transactions as $transaction) {
                $target = $flow ?? $leaves->firstWhere('id', $transaction->flow_id);

                if ($target === null) {
                    $skipped++;

                    continue;
                }

                $this->release($transaction);
                $target = $this->guesser->termOn($target, $transaction->on, $leaves);
                $before = $this->snapshot($transaction);

                $transaction->fill(['flow_id' => $target->id, 'guessed_as' => $target->direction]);

                if ($transaction->is_pending) {
                    $transaction->fill(['is_user_choice' => true, 'guess_reason' => 'Your choice'])->save();

                    continue;
                }

                $transaction->fill(['status' => 'approved', 'reviewed_at' => now(), 'is_user_choice' => $flow !== null || $transaction->is_user_choice])->save();
                $this->rewriteAround($before, $transaction);
            }
        });

        $this->reguessLike($user, $transactions);

        return $skipped;
    }

    /**
     * Confirms deposits together against the incomes they paid between them,
     * each put down for what it was due around the deposits. One
     * deposit against one income is an ordinary approval.
     *
     * @param  Collection<int, BankTransaction>  $deposits
     * @param  Collection<int, Flow>  $incomes
     */
    public function match(User $user, Collection $deposits, Collection $incomes): void
    {
        if ($deposits->count() === 1 && $incomes->count() === 1) {
            $this->approve($user, $deposits, $incomes->first());

            return;
        }

        $days = $deposits->pluck('on');
        $inflationRate = Profile::for($user)->inflation_rate;
        $leaves = $this->guesser->leaves($user);

        DB::transaction(function () use ($user, $deposits, $incomes, $days, $inflationRate, $leaves): void {
            $match = TransactionMatch::query()->create(['user_id' => $user->id]);

            foreach ($leaves->whereIn('id', $incomes->pluck('id')) as $income) {
                $match->lines()->create(['flow_id' => $income->id, 'amount' => $this->matcher->due($income, $days, $inflationRate)]);
            }

            foreach ($deposits as $deposit) {
                $deposit->update(['transaction_match_id' => $match->id, 'flow_id' => null, 'guessed_as' => 'income', 'guess_reason' => null, 'status' => 'approved', 'reviewed_at' => now(), 'is_user_choice' => true]);
            }
        });
    }

    /**
     * Marks each transaction `transfer` or `ignored`.
     *
     * @param  Collection<int, BankTransaction>  $transactions
     */
    public function set(User $user, Collection $transactions, string $status): void
    {
        DB::transaction(function () use ($transactions, $status): void {
            foreach ($transactions as $transaction) {
                $this->release($transaction);
                $before = $this->snapshot($transaction);

                $transaction->fill(['status' => $status, 'guessed_as' => $status, 'flow_id' => null, 'reviewed_at' => now(), 'is_user_choice' => true])->save();
                $this->rewriteAround($before, $transaction);
            }
        });

        $this->reguessLike($user, $transactions);
    }

    /**
     * Puts each transaction back up for review, guessed afresh.
     *
     * @param  Collection<int, BankTransaction>  $transactions
     */
    public function undo(User $user, Collection $transactions): void
    {
        $matchIds = $transactions->pluck('transaction_match_id')->filter()->unique();
        $transactions = $transactions->merge(BankTransaction::query()->whereIn('transaction_match_id', $matchIds)->whereNull('removed_at')->get())->unique('id')->values();

        DB::transaction(function () use ($transactions): void {
            foreach ($transactions as $transaction) {
                $this->release($transaction);
                $before = $this->snapshot($transaction);

                $transaction->fill(['status' => 'unreviewed', 'reviewed_at' => null, 'is_user_choice' => false])->save();
                $this->rewriteAround($before, $transaction);
            }
        });

        $this->guesser->guess($user, $transactions->each->refresh());
    }

    /**
     * Sets an expense's actual for a month to the total of its approved
     * transactions in it, or clears it when there are none.
     */
    public function rewrite(int $flowId, Carbon $month): void
    {
        $flow = Flow::query()->find($flowId);

        if ($flow === null || $flow->is_income) {
            return;
        }

        $approved = BankTransaction::query()->where('flow_id', $flowId)->where('status', 'approved')->whereNull('removed_at')->onlyIn($month);

        Actual::record($flow, $month->copy()->startOfMonth(), $approved->exists() ? round((float) $approved->sum('amount'), 2) : null);
    }

    /**
     * Rewrites the actuals a change to an approved transaction touches: the
     * month and expense it counted in before, and the ones it counts in now.
     *
     * @param  array{status: string, flow_id: int|null, on: Carbon}  $before
     */
    public function rewriteAround(array $before, BankTransaction $transaction): void
    {
        $touched = collect([$before, $this->snapshot($transaction)])
            ->filter(fn (array $state): bool => $state['status'] === 'approved' && $state['flow_id'] !== null)
            ->unique(fn (array $state): string => $state['flow_id'].'@'.$state['on']->format('Y-m'));

        foreach ($touched as $state) {
            $this->rewrite($state['flow_id'], $state['on']);
        }
    }

    /**
     * What decides where a transaction counts, to compare after a change.
     *
     * @return array{status: string, flow_id: int|null, on: Carbon}
     */
    public function snapshot(BankTransaction $transaction): array
    {
        return [
            'status' => $transaction->removed_at === null ? $transaction->status : 'removed',
            'flow_id' => $transaction->flow_id,
            'on' => $transaction->on->copy(),
        ];
    }

    /**
     * Takes a deposit out of the match it was confirmed in, if any. The match
     * no longer adds up without it, so it goes, and its other deposits are
     * back up for review (those the bank has withdrawn go with it).
     */
    private function release(BankTransaction $transaction): void
    {
        $matchId = $transaction->transaction_match_id;

        if ($matchId === null) {
            return;
        }

        $others = BankTransaction::query()->where('transaction_match_id', $matchId)->whereKeyNot($transaction->id);

        (clone $others)->whereNotNull('removed_at')->delete();
        $others->update(['transaction_match_id' => null, 'status' => 'unreviewed', 'guessed_as' => null, 'reviewed_at' => null, 'is_user_choice' => false]);

        $transaction->update(['transaction_match_id' => null]);
        TransactionMatch::query()->whereKey($matchId)->delete();
    }

    /**
     * Re-guesses the other unreviewed transactions at the merchants just
     * decided about.
     *
     * @param  Collection<int, BankTransaction>  $decided
     */
    private function reguessLike(User $user, Collection $decided): void
    {
        $others = BankTransaction::query()->onlyOwnedBy($user)
            ->whereIn('merchant_key', $decided->pluck('merchant_key')->unique())
            ->whereNotIn('id', $decided->pluck('id'))
            ->where('status', 'unreviewed')->where('is_user_choice', false)
            ->get();

        $this->guesser->guess($user, $others);
    }
}
