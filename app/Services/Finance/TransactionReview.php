<?php

namespace App\Services\Finance;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Models\Finance\Actual;
use App\Models\Finance\AskedMerchant;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\Finance\TaxPayment;
use App\Models\Finance\TransactionMatch;
use App\Models\Finance\TransactionMatchLine;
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
 * Charges split between expenses (split()) are kept the same way, but each
 * part counts in its expense's actual like a transaction of its own.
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
    public function __construct(private TransactionGuesser $guesser, private DepositMatcher $matcher, private BillChecker $bills) {}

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

                if ($flow === null && $transaction->guessed_as === 'tax_payment' && $transaction->tax_payment_id !== null && ! $transaction->is_pending) {
                    $transaction->update(['status' => 'tax_payment', 'reviewed_at' => now()]);

                    continue;
                }

                if ($target === null) {
                    $skipped++;

                    continue;
                }

                $this->release($transaction);
                $target = $this->guesser->termFor($target, $transaction, $leaves);
                $before = $this->snapshot($transaction);

                $transaction->fill(['flow_id' => $target->id, 'tax_payment_id' => null, 'counter_holding_id' => null, 'guessed_as' => $target->direction]);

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
     * Approves transactions as what the user decided each to be, all or none
     * of them. DecideTransactionsRequest sees to it that they can be.
     *
     * Each step reads its transactions afresh: approving one re-guesses its
     * merchant's others, which may be decided about in a later step.
     *
     * @param  list<array{id: int, as: string, flow_id?: int|null, holding_id?: int|null, lines?: list<array{flow_id: int, amount: float}>|null, jurisdiction?: string|null, tax_year?: int|null, quarter?: int|null}>  $decisions
     */
    public function decide(User $user, array $decisions): void
    {
        $byKind = collect($decisions)->groupBy('as');
        $of = fn (string $kind): Collection => $byKind->get($kind, collect());
        $read = fn (Collection $decided): Collection => BankTransaction::query()->whereKey($decided->pluck('id'))->get();

        DB::transaction(function () use ($user, $of, $read): void {
            foreach ($of('split') as $decision) {
                $lines = array_map(fn (array $line): array => ['flow_id' => (int) $line['flow_id'], 'amount' => round((float) $line['amount'], 2)], $decision['lines']);
                $this->split($user, $read(collect([$decision])), $lines);
            }

            foreach ($of('flow')->concat($of('refund'))->groupBy('flow_id') as $flowId => $decided) {
                $this->approve($user, $read($decided), Flow::query()->with('children')->findOrFail($flowId));
            }

            foreach ($of('tax_payment') as $decision) {
                $this->payTax($read(collect([$decision]))->first(), Arr::only($decision, ['jurisdiction', 'tax_year', 'quarter']));
            }

            [$said, $unsaid] = $of('transfer')->partition(fn (array $decision): bool => array_key_exists('holding_id', $decision));

            foreach ($said->groupBy('holding_id') as $holdingId => $decided) {
                $this->set($user, $read($decided), 'transfer', Holding::query()->find($holdingId), true);
            }

            // Together, so that a transfer's two sides find each other.
            if ($unsaid->isNotEmpty()) {
                $this->set($user, $read($unsaid), 'transfer');
            }

            if ($of('ignore')->isNotEmpty()) {
                $this->set($user, $read($of('ignore')), 'ignored');
            }
        });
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
                $deposit->update(['transaction_match_id' => $match->id, 'flow_id' => null, 'counter_holding_id' => null, 'guessed_as' => 'income', 'guess_reason' => null, 'status' => 'approved', 'reviewed_at' => now(), 'is_user_choice' => true]);
            }
        });
    }

    /**
     * Approves charges of one month together, split between expenses. The
     * parts add up to the charges: SplitTransactionsRequest sees to it.
     *
     * @param  Collection<int, BankTransaction>  $charges
     * @param  list<array{flow_id: int, amount: float}>  $lines
     */
    public function split(User $user, Collection $charges, array $lines): void
    {
        $leaves = $this->guesser->leaves($user);
        $first = $charges->first();

        DB::transaction(function () use ($user, $charges, $lines, $leaves, $first): void {
            $match = TransactionMatch::query()->create(['user_id' => $user->id]);

            foreach ($lines as $line) {
                $match->lines()->create(['flow_id' => $this->guesser->termFor($leaves->firstWhere('id', $line['flow_id']), $first, $leaves)->id, 'amount' => $line['amount']]);
            }

            foreach ($charges as $charge) {
                $charge->update(['transaction_match_id' => $match->id, 'flow_id' => null, 'tax_payment_id' => null, 'counter_holding_id' => null, 'guessed_as' => 'expense', 'guess_reason' => null, 'status' => 'approved', 'reviewed_at' => now(), 'is_user_choice' => true]);
            }

            foreach ($match->lines()->pluck('flow_id') as $flowId) {
                $this->rewrite($flowId, $first->month);
            }
        });
    }

    /**
     * Marks a charge an estimated tax payment: the one already recorded for
     * it when there is one, or else one recorded now from the charge.
     *
     * @param  array{jurisdiction: string, tax_year: int, quarter?: int|null}  $details
     */
    public function payTax(BankTransaction $charge, array $details): TaxPayment
    {
        return DB::transaction(function () use ($charge, $details): TaxPayment {
            $details = ['jurisdiction' => $details['jurisdiction'], 'tax_year' => (int) $details['tax_year'], 'quarter' => isset($details['quarter']) ? (int) $details['quarter'] : null];
            $payment = $this->guesser->recordedTaxPayments($charge)->where($details)->first()
                ?? TaxPayment::query()->create([...$details, 'user_id' => $charge->user_id, 'paid_on' => $charge->on, 'amount' => $charge->amount]);

            $charge->update(['status' => 'tax_payment', 'guessed_as' => 'tax_payment', 'tax_payment_id' => $payment->id, 'flow_id' => null, 'counter_holding_id' => null, 'reviewed_at' => now(), 'is_user_choice' => true]);

            return $payment;
        });
    }

    /**
     * Makes a one-time expense of a charge nothing planned was for, on its
     * day and paid from its account, and approves the charge against it.
     *
     * @param  array{name: string, category: string, is_essential: bool}  $attributes
     */
    public function makeExpense(User $user, BankTransaction $charge, array $attributes): Flow
    {
        return DB::transaction(function () use ($user, $charge, $attributes): Flow {
            $holding = $charge->account->holding;

            $expense = Flow::query()->create([
                ...$attributes,
                'user_id' => $user->id,
                'direction' => 'expense',
                'amount' => $charge->amount,
                'frequency' => 'once',
                'annual_growth_rate' => 0,
                'starts_on' => $charge->on,
                $holding?->type === 'credit_card' ? 'card_id' : 'account_id' => $holding?->id,
            ]);

            $this->approve($user, collect([$charge]), $expense);

            return $expense;
        });
    }

    /**
     * Records what a bill now costs, from a charge that came to something
     * else than it was due, and approves the charge against it. It is the
     * next term of the expense's history, from the day this charge was due;
     * or when its latest term only started then, that term's price corrected.
     */
    public function recordPrice(User $user, BankTransaction $charge, Flow $flow): Flow
    {
        return DB::transaction(function () use ($user, $charge, $flow): Flow {
            $inflationRate = Profile::for($user)->inflation_rate;
            $from = $this->bills->newPriceFrom($flow, $charge, $inflationRate);

            if ($flow->starts_on !== null && $from->lte($flow->starts_on)) {
                $flow->revise(['amount' => $charge->amount], $inflationRate);
                $term = $flow;
            } else {
                $columns = Arr::except($flow->only($flow->getFillable()), ['user_id', 'series_id', 'exact_from']);
                $term = $flow->continueWith([...$columns, 'amount' => $charge->amount, 'starts_on' => $from->toDateString()], null, $inflationRate);
                $this->followTerm($user, $flow, $term);
            }

            $this->approve($user, collect([$charge->refresh()]), $term);

            return $term;
        });
    }

    /**
     * Moves what was put against a term of an expense's history, and is for
     * the one recorded after it, to that one, with its actuals.
     */
    public function followTerm(User $user, Flow $previous, Flow $next): void
    {
        $leaves = $this->guesser->leaves($user);
        $isForNext = fn (BankTransaction $transaction): bool => $this->guesser->termFor($previous, $transaction, $leaves)->is($next);
        $moved = BankTransaction::query()->where('flow_id', $previous->id)->get()->filter($isForNext);
        $lines = TransactionMatchLine::query()->where('flow_id', $previous->id)->with('transactionMatch.transactions')->get()
            ->filter(fn (TransactionMatchLine $line): bool => $line->transactionMatch->transactions->contains($isForNext));

        $moved->each->update(['flow_id' => $next->id]);
        $lines->each->update(['flow_id' => $next->id]);

        $moved->where('status', 'approved')->map->month
            ->concat($lines->flatMap(fn (TransactionMatchLine $line): Collection => $line->transactionMatch->transactions->map->month))
            ->unique(fn (Carbon $month): string => $month->format('Y-m'))
            ->each(function (Carbon $month) use ($previous, $next): void {
                $this->rewrite($previous->id, $month);
                $this->rewrite($next->id, $month);
            });
    }

    /**
     * Counts a charge in a month other than the one it was charged in, or in
     * that one again. Charges split together move together.
     */
    public function countIn(User $user, BankTransaction $charge, Carbon $month): void
    {
        $leaves = $this->guesser->leaves($user);
        $match = $charge->transactionMatch;
        $charges = $match === null ? collect([$charge]) : $match->transactions;

        DB::transaction(function () use ($charges, $match, $month, $leaves): void {
            $months = $charges->map->month->push($month);

            foreach ($charges as $charge) {
                $before = $this->snapshot($charge);
                $charge->fill(['counts_in' => $month->isSameMonth($charge->on) ? null : $month]);
                $flow = $leaves->firstWhere('id', $charge->flow_id);

                if ($flow !== null) {
                    $charge->fill(['flow_id' => $this->guesser->termFor($flow, $charge, $leaves)->id]);
                }

                $charge->save();
                $this->rewriteAround($before, $charge);
            }

            foreach ($match?->lines ?? [] as $line) {
                $months->each(fn (Carbon $month) => $this->rewrite($line->flow_id, $month));
            }
        });

        $this->guesser->guess($user, $charges);
    }

    /**
     * Has the user decide each of a merchant's charges, or guesses them again.
     */
    public function ask(User $user, string $merchantKey, bool $asks): void
    {
        $merchant = ['user_id' => $user->id, 'merchant_key' => $merchantKey];

        $asks ? AskedMerchant::query()->firstOrCreate($merchant) : AskedMerchant::query()->where($merchant)->delete();

        $this->guesser->guess($user, BankTransaction::query()->onlyOwnedBy($user)->where('merchant_key', $merchantKey)->where('status', 'unreviewed')->get());
    }

    /** Guesses again what is against no income or expense: a tax payment recorded or changed may be one of them. */
    public function guessUnplaced(User $user): void
    {
        $this->guesser->guess($user, BankTransaction::query()->onlyOwnedBy($user)->where('status', 'unreviewed')->whereNull('flow_id')->get());
    }

    /**
     * Undoes the split a charge is in, when what the bank says of it has
     * changed: its parts no longer add up. The charge is up for review again.
     */
    public function breakSplit(BankTransaction $charge): void
    {
        $this->release($charge);
        $charge->update(['status' => 'unreviewed', 'guessed_as' => null, 'reviewed_at' => null, 'is_user_choice' => false]);
    }

    /**
     * Marks each transaction `transfer` or `ignored`. A transfer's other end
     * is `$counter` when the user said (`isSaid`), null being somewhere not
     * tracked; else whatever can be told (TransactionGuesser::destinations()).
     *
     * @param  Collection<int, BankTransaction>  $transactions
     */
    public function set(User $user, Collection $transactions, string $status, ?Holding $counter = null, bool $isSaid = false): void
    {
        $counters = $status !== 'transfer' || $isSaid ? [] : $this->guesser->destinations($user, $transactions);

        DB::transaction(function () use ($transactions, $status, $counter, $counters): void {
            foreach ($transactions as $transaction) {
                $this->release($transaction);
                $before = $this->snapshot($transaction);

                $transaction->fill(['status' => $status, 'guessed_as' => $status, 'flow_id' => null, 'tax_payment_id' => null, 'counter_holding_id' => $counter->id ?? $counters[$transaction->id] ?? null, 'reviewed_at' => now(), 'is_user_choice' => true])->save();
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
     * transactions in it, and its parts of those split between expenses, or
     * clears it when there are none.
     */
    public function rewrite(int $flowId, Carbon $month): void
    {
        $flow = Flow::query()->find($flowId);

        if ($flow === null || $flow->is_income) {
            return;
        }

        $approved = BankTransaction::query()->where('flow_id', $flowId)->where('status', 'approved')->whereNull('removed_at')->onlyIn($month);

        $parts = TransactionMatchLine::query()->where('flow_id', $flowId)->onlyApprovedIn($month);
        $total = $approved->exists() || $parts->exists() ? round((float) $approved->sum('amount') + (float) $parts->sum('amount'), 2) : null;

        Actual::record($flow, $month->copy()->startOfMonth(), $total);
    }

    /**
     * Rewrites the actuals a change to an approved transaction touches: the
     * month and expense it counted in before, and the ones it counts in now.
     *
     * @param  array{status: string, flow_id: int|null, month: Carbon}  $before
     */
    public function rewriteAround(array $before, BankTransaction $transaction): void
    {
        $touched = collect([$before, $this->snapshot($transaction)])
            ->filter(fn (array $state): bool => $state['status'] === 'approved' && $state['flow_id'] !== null)
            ->unique(fn (array $state): string => $state['flow_id'].'@'.$state['month']->format('Y-m'));

        foreach ($touched as $state) {
            $this->rewrite($state['flow_id'], $state['month']);
        }
    }

    /**
     * What decides where a transaction counts, to compare after a change.
     *
     * @return array{status: string, flow_id: int|null, month: Carbon}
     */
    public function snapshot(BankTransaction $transaction): array
    {
        return [
            'status' => $transaction->removed_at === null ? $transaction->status : 'removed',
            'flow_id' => $transaction->flow_id,
            'month' => $transaction->month,
        ];
    }

    /**
     * Takes a transaction out of the match or split it is in, if any. That no
     * longer adds up without it, so it goes, its other transactions are back
     * up for review (those the bank has withdrawn go with it), and a split's
     * parts come out of their expenses' actuals.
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

        $flowIds = TransactionMatchLine::query()->where('transaction_match_id', $matchId)->pluck('flow_id');

        $transaction->update(['transaction_match_id' => null]);
        TransactionMatch::query()->whereKey($matchId)->delete();

        foreach ($flowIds as $flowId) {
            $this->rewrite($flowId, $transaction->month);
        }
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
