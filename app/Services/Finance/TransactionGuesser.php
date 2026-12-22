<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Profile;
use App\Models\User;

/**
 * Guesses what each unreviewed bank transaction was for, so it counts on At
 * a Glance before the user has looked at it. In order:
 *
 *  1. What the user decided for the same merchant before: the expense or
 *     income it was approved against (followed to the term of its history
 *     running that day, so a price change is kept up with), or a transfer.
 *     A one-time income is no precedent: it won't be paid again.
 *  2. A deposit Plaid only supposes is a transfer (a check, a payment app)
 *     that matches an income as in 4: that income.
 *  3. Plaid's category, when it is one that moves money between accounts
 *     (a card or loan payment): a transfer.
 *  4. Its amount and day: a charge within 2% (at least $1) of what an
 *     expense lands, within three days of the day it lands on, or of what an
 *     expense with no day lands in the month; a deposit, of what an income
 *     puts in the bank — its take-home, for a paycheck. A one-time income
 *     can take two weeks to be deposited.
 *  5. Plaid's category (config finance.plaid_categories): an expense when
 *     exactly one running expense fits it; a deposit Plaid
 *     calls wages, when there is exactly one running planned income.
 *
 * Anything else is left unassigned. A transaction the user has placed
 * (`is_user_choice`) is never guessed over, and nor is a reviewed one.
 */
class TransactionGuesser
{
    public function __construct(private Fleet $fleet) {}

    /**
     * Guesses each of the user's transactions given, saving what changed.
     *
     * @param  Collection<int, BankTransaction>  $transactions
     */
    public function guess(User $user, Collection $transactions): void
    {
        $transactions = $transactions->filter(fn (BankTransaction $transaction): bool => $transaction->status === 'unreviewed' && ! $transaction->is_user_choice);

        if ($transactions->isEmpty()) {
            return;
        }

        $leaves = $this->leaves($user);
        $inflationRate = Profile::for($user)->inflation_rate;
        $decisions = $this->decisions($user);

        foreach ($transactions as $transaction) {
            [$as, $flowId, $reason] = $this->guessOne($transaction, $leaves, $decisions, $inflationRate);

            $transaction->fill(['guessed_as' => $as, 'flow_id' => $flowId, 'guess_reason' => $reason]);

            if ($transaction->isDirty()) {
                $transaction->save();
            }
        }
    }

    /**
     * The flows a transaction can go against: every income and expense that
     * holds money of its own (not a household expense with items, nor an
     * escrow).
     *
     * @return Collection<int, Flow>
     */
    public function leaves(User $user): Collection
    {
        return $this->fleet->flowLeaves($this->fleet->flows($user))->reject(fn (Flow $flow): bool => $flow->is_escrow || $flow->is_compound)->values();
    }

    /**
     * The running term of a flow's history on a day: the flow itself when it
     * runs then, else the term of its history that does, else the flow.
     *
     * @param  Collection<int, Flow>  $leaves
     */
    public function termOn(Flow $flow, Carbon $on, Collection $leaves): Flow
    {
        if ($this->runsOn($flow, $on)) {
            return $flow;
        }

        return $leaves->first(fn (Flow $term): bool => $term->series_key === $flow->series_key && $this->runsOn($term, $on)) ?? $flow;
    }

    /**
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<string, BankTransaction>  $decisions
     * @return array{0: string|null, 1: int|null, 2: string|null}
     */
    private function guessOne(BankTransaction $transaction, Collection $leaves, Collection $decisions, ?float $inflationRate): array
    {
        $before = $decisions->get($transaction->merchant_key);

        if ($before !== null && $before->status === 'transfer') {
            return ['transfer', null, "You marked {$before->merchant} as a transfer before"];
        }

        if ($before !== null && $before->status === 'ignored') {
            return ['ignored', null, "You ignored {$before->merchant} before"];
        }

        $previous = $before === null ? null : $leaves->firstWhere('id', $before->flow_id);

        if ($previous !== null && ! ($previous->is_income && $previous->frequency === 'once')) {
            $term = $this->termOn($previous, $transaction->on, $leaves);

            return [$term->direction, $term->id, "You approved {$before->merchant} as {$term->name} before"];
        }

        $config = config('finance.plaid_categories');

        // Plaid files any check or app payment as a transfer in, pay included.
        if (! $transaction->is_spending && in_array($transaction->category_detailed, $config['possible_income'], true)) {
            $income = $this->byAmount($transaction, $leaves, $inflationRate);

            if ($income !== null) {
                return ['income', $income[0]->id, $income[1]];
            }
        }

        // Before amounts: a $25 card payment is not the $25 phone bill due that week.
        if (in_array($transaction->category, $config['transfers'], true)) {
            return ['transfer', null, 'Plaid: '.$this->categoryLabel($transaction->category)];
        }

        $byAmount = $this->byAmount($transaction, $leaves, $inflationRate);

        if ($byAmount !== null) {
            return [$byAmount[0]->direction, $byAmount[0]->id, $byAmount[1]];
        }

        $fit = $transaction->is_spending ? $this->byCategory($transaction, $leaves, $config['map']) : $this->incomeByCategory($transaction, $leaves);

        if ($fit !== null) {
            return [$fit->direction, $fit->id, 'Plaid: '.$this->categoryLabel($transaction->category_detailed ?? $transaction->category)];
        }

        return [null, null, null];
    }

    /**
     * The flow whose landing this transaction's amount and day match, when
     * exactly one does, with the reason.
     *
     * @param  Collection<int, Flow>  $leaves
     * @return array{0: Flow, 1: string}|null
     */
    private function byAmount(BankTransaction $transaction, Collection $leaves, ?float $inflationRate): ?array
    {
        $amount = abs($transaction->amount);
        $isClose = fn (float $expected): bool => $expected > 0 && abs($amount - $expected) <= max(1.0, $expected * 0.02);

        $matches = $leaves
            ->filter(fn (Flow $flow): bool => $flow->is_income === ! $transaction->is_spending && $this->runsOn($flow, $transaction->on))
            ->map(function (Flow $flow) use ($transaction, $inflationRate, $isClose): ?array {
                $share = $flow->is_income ? $flow->take_home_share : 1.0;

                $daysLate = $flow->is_income && $flow->frequency === 'once' ? DepositMatcher::DAYS_LATE : 3;

                foreach ($this->landingsAround($flow, $transaction, $daysLate, $inflationRate) as $landing) {
                    $expected = round($landing['amount'] * $share, 2);
                    $daysAfter = $landing['on'] === null ? 0 : (int) Carbon::parse($landing['on'])->diffInDays($transaction->on, false);
                    $isNear = $daysAfter >= -3 && $daysAfter <= $daysLate;

                    if ($isNear && $isClose($expected)) {
                        $when = $landing['on'] === null ? 'this month' : 'on '.(Carbon::parse($landing['on'])->isSameMonth($transaction->on) ? 'the '.Carbon::parse($landing['on'])->format('jS') : Carbon::parse($landing['on'])->format('M j'));

                        return [$flow, "Matches {$flow->name}, \$".number_format($expected, 2)." {$when}"];
                    }
                }

                return null;
            })
            ->filter()
            ->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * What a flow lands in the transaction's month, with an income's dated
     * landings just before it: Sunday the 29th's pay, deposited on the 1st.
     *
     * @return list<array{on: string|null, amount: float}>
     */
    private function landingsAround(Flow $flow, BankTransaction $transaction, int $daysLate, ?float $inflationRate): array
    {
        $landings = $flow->occurrencesIn($transaction->month, $inflationRate);
        $from = $transaction->on->copy()->subDays($daysLate);

        if (! $flow->is_income || $from->isSameMonth($transaction->on)) {
            return $landings;
        }

        $before = array_filter($flow->occurrencesIn($from, $inflationRate), fn (array $landing): bool => $landing['on'] !== null);

        return [...array_values($before), ...$landings];
    }

    /**
     * The one running expense Plaid's category fits, and whose name holds
     * one of its words when it has any: a ride share is not the Gas budget
     * just because Gas is the only travel expense.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  array<string, array{categories: list<string>, words?: list<string>}>  $map
     */
    private function byCategory(BankTransaction $transaction, Collection $leaves, array $map): ?Flow
    {
        $rule = $map[$transaction->category_detailed] ?? $map[$transaction->category] ?? null;

        if ($rule === null) {
            return null;
        }

        $fits = $leaves->filter(fn (Flow $flow): bool => ! $flow->is_income && in_array($flow->category, $rule['categories'], true) && $this->runsOn($flow, $transaction->on))->values();

        if (! empty($rule['words'])) {
            $fits = $fits->filter(fn (Flow $flow): bool => str($flow->name)->lower()->contains($rule['words']))->values();
        }

        return $fits->count() === 1 ? $fits->first() : null;
    }

    /**
     * The one running planned income a deposit Plaid calls wages can be
     * (not interest or dividends, which it also calls income).
     *
     * @param  Collection<int, Flow>  $leaves
     */
    private function incomeByCategory(BankTransaction $transaction, Collection $leaves): ?Flow
    {
        if ($transaction->category_detailed !== 'INCOME_WAGES') {
            return null;
        }

        $fits = $leaves->filter(fn (Flow $flow): bool => $flow->is_income && ! $flow->is_unplanned && $this->runsOn($flow, $transaction->on))->values();

        return $fits->count() === 1 ? $fits->first() : null;
    }

    /**
     * What an income was expected to put in the bank for a deposit: its
     * landing nearest the deposit's day that month (what it lands in the
     * month, for one with no day), less its paycheck's taxes and deductions.
     */
    public function expectedFor(Flow $income, BankTransaction $deposit, ?float $inflationRate): ?float
    {
        $landings = collect($income->occurrencesIn($deposit->month, $inflationRate));

        if ($landings->isEmpty()) {
            return null;
        }

        $nearest = $landings->sortBy(fn (array $landing): int => $landing['on'] === null ? 0 : (int) abs(Carbon::parse($landing['on'])->diffInDays($deposit->on, false)))->first();
        $amount = $nearest['on'] === null ? $landings->whereNull('on')->sum('amount') : $nearest['amount'];

        return round($amount * $income->take_home_share, 2);
    }

    /**
     * The latest decision the user made about each merchant, by merchant key.
     *
     * @return Collection<string, BankTransaction>
     */
    private function decisions(User $user): Collection
    {
        return BankTransaction::query()->onlyOwnedBy($user)
            ->whereIn('status', ['approved', 'transfer', 'ignored'])
            ->orderByDesc('reviewed_at')->orderByDesc('id')
            ->get(['id', 'merchant_key', 'name', 'merchant_name', 'status', 'flow_id'])
            ->unique('merchant_key')
            ->keyBy('merchant_key');
    }

    private function runsOn(Flow $flow, Carbon $on): bool
    {
        return ($flow->starts_on === null || $flow->starts_on->lte($on)) && ($flow->ends_on === null || $flow->ends_on->gte($on));
    }

    private function categoryLabel(?string $category): string
    {
        return str($category ?? 'Uncategorized')->replace('_', ' ')->lower()->ucfirst()->toString();
    }
}
