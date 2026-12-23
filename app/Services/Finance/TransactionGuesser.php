<?php

namespace App\Services\Finance;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\Finance\TaxPayment;
use App\Models\User;

/**
 * Guesses what each unreviewed bank transaction was for, so it counts on At
 * a Glance before the user has looked at it. In order:
 *
 *  1. What the user decided for the same merchant before: the expense or
 *     income it was approved against (followed to the term of its history
 *     running that day, so a price change is kept up with), or a transfer.
 *     A one-time flow is no precedent: it won't come again. Nor is a bill
 *     for a charge nothing like it in amount, nor anything for a check or
 *     cash, which come from anyone.
 *  2. An estimated tax payment the user recorded, by its amount and day.
 *  3. A deposit Plaid only supposes is a transfer (a check, a payment app)
 *     that matches an income as in 6: that income.
 *  4. The expense its merchant is named like ("Belden Reserve").
 *  5. Plaid's category, when it is one that moves money between accounts
 *     (a card or loan payment): a transfer. Money into a bank account only
 *     when it left another of the user's: else it came from outside, and is
 *     a deposit to place.
 *  6. Its amount and day: a charge within 2% (at least $1) of what an
 *     expense lands, within three days of the day it lands on, or of what an
 *     expense with no day lands in the month; a deposit, of what an income
 *     puts in the bank — its take-home, for a paycheck. A one-time income
 *     can take two weeks to be deposited. An amount alone never says what a
 *     charge was for, however exact: Plaid's category has to be one the
 *     expense's fits. A $20.79 grocery run is not the $20.79 Spotify.
 *  7. Plaid's category (config finance.plaid_categories): an expense when
 *     exactly one landing that month fits it; a deposit Plaid
 *     calls wages, when there is exactly one running planned income.
 *
 * A transfer is also given its other end: see destinations().
 *
 * Anything else is left unassigned. A transaction the user has placed
 * (`is_user_choice`) is never guessed over, and nor is a reviewed one.
 */
class TransactionGuesser
{
    /** How far a payment can be from what a loan is due and still be taken for it, as a share. */
    private const LOAN_LEEWAY = 0.1;

    public function __construct(private Fleet $fleet, private TransferPairs $pairs) {}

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
        $others = $this->otherSides($user, $transactions);

        foreach ($transactions as $transaction) {
            $payment = $this->taxPaymentFor($transaction);
            [$as, $flowId, $reason] = match (true) {
                $payment !== null => ['tax_payment', null, 'Matches the estimated tax payment you recorded'],
                default => $this->guessOne($transaction, $leaves, $decisions, $inflationRate, isFromOutside: $this->isMoneyIntoBank($transaction) && ! isset($others[$transaction->id])),
            };

            // Counted in another month, it may be for another term.
            if ($flowId !== null && $transaction->counts_in !== null) {
                $flowId = $this->termFor($leaves->firstWhere('id', $flowId), $transaction, $leaves)->id;
            }

            $transaction->fill(['guessed_as' => $as, 'flow_id' => $flowId, 'tax_payment_id' => $payment?->id, 'guess_reason' => $reason]);
        }

        $destinations = $this->destinations($user, $transactions->where('guessed_as', 'transfer'), $decisions, $others);

        foreach ($transactions as $transaction) {
            $transaction->fill(['counter_holding_id' => $destinations[$transaction->id] ?? null]);

            if ($transaction->isDirty()) {
                $transaction->save();
            }
        }
    }

    /**
     * The holding at the other end of each transfer, by transaction id, for
     * those it can be told for: the account its other side is in; where the
     * user said this merchant's went before; for cash taken out, the one
     * holding that is cash; for a loan or card payment, the one paid from
     * that account (a loan, about that much); and else the one account at
     * the institution the merchant is named for.
     *
     * @param  Collection<int, BankTransaction>  $transfers
     * @param  Collection<string, Collection<int, BankTransaction>>|null  $decisions
     * @param  array<int, BankTransaction>|null  $others
     * @return array<int, int>
     */
    public function destinations(User $user, Collection $transfers, ?Collection $decisions = null, ?array $others = null): array
    {
        if ($transfers->isEmpty()) {
            return [];
        }

        $decisions ??= $this->decisions($user);
        $others ??= $this->otherSides($user, $transfers);
        $holdings = $this->fleet->leaves($this->fleet->holdings($user));
        $only = fn (Collection $fits): ?int => $fits->count() === 1 ? $fits->first()->id : null;

        return $transfers->toBase()->mapWithKeys(function (BankTransaction $transfer) use ($decisions, $others, $holdings, $only): array {
            $ownId = $transfer->account->holding_id;

            if (isset($others[$transfer->id])) {
                return [$transfer->id => $others[$transfer->id]->account->holding_id];
            }

            $before = $this->isAnonymous($transfer) ? null : $decisions->get($transfer->merchant_key)?->first(fn (BankTransaction $decision): bool => $decision->status === 'transfer' && $decision->counter_holding_id !== null);

            if ($before !== null && $before->counter_holding_id !== $ownId) {
                return [$transfer->id => $before->counter_holding_id];
            }

            if (! $transfer->is_spending) {
                return [$transfer->id => null];
            }

            $paidFromHere = $holdings->where('side', 'liability')->where('payment_account_id', $ownId)->whereNotNull('payment_account_id');

            return [$transfer->id => match (true) {
                $transfer->category_detailed === 'TRANSFER_OUT_WITHDRAWAL' => $only($holdings->where('type', 'cash')),
                $transfer->category_detailed === 'LOAN_PAYMENTS_CREDIT_CARD_PAYMENT' => $only($paidFromHere->filter->has_rewards),
                $transfer->category === 'LOAN_PAYMENTS' => $only($paidFromHere->reject->has_rewards->filter(function (Holding $loan) use ($transfer): bool {
                    $due = $loan->landingIn($transfer->month)['amount'];

                    return $due > 0 && abs($transfer->amount - $due) <= $due * self::LOAN_LEEWAY;
                })),
                default => $only($holdings->filter(fn (Holding $holding): bool => $holding->id !== $ownId && $holding->holds_cash && filled($holding->institution)
                    && str_contains(" {$transfer->merchant_key} ", ' '.BankTransaction::keyFor(null, $holding->institution).' '))),
            }];
        })->filter()->all();
    }

    /**
     * The other side of each transaction that may be a transfer, from what
     * else the user's accounts did within days, by its id.
     *
     * @param  Collection<int, BankTransaction>  $transactions
     * @return array<int, BankTransaction>
     */
    private function otherSides(User $user, Collection $transactions): array
    {
        $sides = BankTransaction::query()->onlyOwnedBy($user)->whereNull('removed_at')->whereIn('status', ['unreviewed', 'transfer'])
            ->where(fn (Builder $query) => $query->whereIn('category', config('finance.plaid_categories.transfers'))->orWhere('guessed_as', 'transfer'))
            ->whereBetween('on', [$transactions->min('on')->copy()->subDays(10), $transactions->max('on')->copy()->addDays(10)])
            ->with('account')->get()->keyBy('id');

        return collect($this->pairs->match($sides))
            ->flatMap(fn (int $inId, int $outId): array => [[$outId, $sides[$inId]], [$inId, $sides[$outId]]])
            ->mapWithKeys(fn (array $side): array => [$side[0] => $side[1]])->all();
    }

    /** Money into a bank account, as against a payment a card or a loan took. */
    private function isMoneyIntoBank(BankTransaction $transaction): bool
    {
        return $transaction->amount < 0 && $transaction->account->type === 'depository';
    }

    /** A check or cash: from or to anyone. */
    private function isAnonymous(BankTransaction $transaction): bool
    {
        return $transaction->merchant_name === null && in_array($transaction->category_detailed, config('finance.plaid_categories.anonymous'), true);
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
     * The term of a flow's history a transaction is for: the one running the
     * day it was charged, or for one counted in another month, the one that
     * lands something in that month.
     *
     * @param  Collection<int, Flow>  $leaves
     */
    public function termFor(Flow $flow, BankTransaction $transaction, Collection $leaves): Flow
    {
        $landing = $transaction->counts_in === null ? null
            : $leaves->first(fn (Flow $term): bool => $term->series_key === $flow->series_key && $term->landedIn($transaction->month) > 0);

        return $landing ?? $this->termOn($flow, $transaction->on, $leaves);
    }

    /**
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<string, Collection<int, BankTransaction>>  $decisions
     * @return array{0: string|null, 1: int|null, 2: string|null}
     */
    private function guessOne(BankTransaction $transaction, Collection $leaves, Collection $decisions, ?float $inflationRate, bool $isFromOutside): array
    {
        $config = config('finance.plaid_categories');
        $before = $this->isAnonymous($transaction) ? null : $decisions->get($transaction->merchant_key, collect())
            ->first(fn (BankTransaction $decision): bool => $this->isPrecedent($decision, $transaction, $leaves, $inflationRate));

        if ($before !== null && $before->status === 'transfer') {
            return ['transfer', null, "You marked {$before->merchant} as a transfer before"];
        }

        if ($before !== null && $before->status === 'ignored') {
            return ['ignored', null, "You ignored {$before->merchant} before"];
        }

        $previous = $before === null ? null : $leaves->firstWhere('id', $before->flow_id);

        if ($previous !== null) {
            $term = $this->termOn($previous, $transaction->on, $leaves);

            return [$term->direction, $term->id, "You approved {$before->merchant} as {$term->name} before"];
        }

        // Plaid files any check or app payment as a transfer in, pay included.
        if (! $transaction->is_spending && in_array($transaction->category_detailed, $config['possible_income'], true)) {
            $income = $this->byAmount($transaction, $leaves, $inflationRate);

            if ($income !== null) {
                return ['income', $income[0]->id, $income[1]];
            }
        }

        $namesake = $transaction->is_spending && $transaction->category !== 'LOAN_PAYMENTS' ? $this->byName($transaction, $leaves, $config['map']) : null;

        if ($namesake !== null) {
            return ['expense', $namesake->id, "Named like {$namesake->name}"];
        }

        // Before amounts: a $25 card payment is not the $25 phone bill due that week.
        if (! $isFromOutside && in_array($transaction->category, $config['transfers'], true)) {
            return ['transfer', null, 'Plaid: '.$this->categoryLabel($transaction->category)];
        }

        $byAmount = $this->byAmount($transaction, $leaves, $inflationRate);

        if ($byAmount !== null) {
            return [$byAmount[0]->direction, $byAmount[0]->id, $byAmount[1]];
        }

        $fit = $transaction->is_spending ? $this->byCategory($transaction, $leaves, $config['map'], $inflationRate) : $this->incomeByCategory($transaction, $leaves);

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
        $map = config('finance.plaid_categories.map');
        // A bill's last payment can post days after the bill ended, and its first be paid days before it starts.
        $lately = $transaction->on->copy()->subDays(3);
        $soon = $transaction->is_spending ? $transaction->on->copy()->addDays(3) : $lately;

        $matches = $leaves
            ->filter(fn (Flow $flow): bool => $flow->is_income === ! $transaction->is_spending && ($flow->is_income || $this->suits($flow, $transaction, $map)) && ($this->runsOn($flow, $transaction->on) || $this->runsOn($flow, $lately) || $this->runsOn($flow, $soon)))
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
     * landings just before it (Sunday the 29th's pay, deposited on the 1st)
     * or an expense's just before or after it (the 1st's rent, paid on the 31st).
     *
     * @return list<array{on: string|null, amount: float}>
     */
    private function landingsAround(Flow $flow, BankTransaction $transaction, int $daysLate, ?float $inflationRate): array
    {
        $landings = $flow->occurrencesIn($transaction->month, $inflationRate);
        $edges = [$transaction->on->copy()->subDays($daysLate), ...($flow->is_income ? [] : [$transaction->on->copy()->addDays($daysLate)])];

        foreach ($edges as $edge) {
            if (! $edge->isSameMonth($transaction->month)) {
                array_push($landings, ...array_filter($flow->occurrencesIn($edge, $inflationRate), fn (array $landing): bool => $landing['on'] !== null));
            }
        }

        return $landings;
    }

    /**
     * The running expense the merchant is named like: one's name is within
     * the other's, as whole words. A name of one word found in a longer
     * merchant's ("Electric") must fit Plaid's category too, and a merchant
     * of one word must be the expense's whole name. The longest name wins.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  array<string, array{categories: list<string>, words?: list<string>}>  $map
     */
    private function byName(BankTransaction $transaction, Collection $leaves, array $map): ?Flow
    {
        $merchant = $transaction->merchant_key;

        $fits = $leaves
            ->filter(fn (Flow $flow): bool => ! $flow->is_income && $flow->frequency !== 'once' && $this->runsOn($flow, $transaction->on))
            ->map(fn (Flow $flow): array => ['flow' => $flow, 'name' => BankTransaction::keyFor(null, $flow->name)])
            ->filter(fn (array $fit): bool => strlen($fit['name']) >= 3 && match (true) {
                $fit['name'] === $merchant => true,
                str_contains(" {$merchant} ", " {$fit['name']} ") => str_contains($fit['name'], ' ') || ! $this->contradicts($fit['flow'], $transaction, $map),
                default => str_contains($merchant, ' ') && str_contains(" {$fit['name']} ", " {$merchant} "),
            });

        $longest = $fits->groupBy(fn (array $fit): int => strlen($fit['name']))->sortKeysDesc()->first();

        return $longest?->count() === 1 ? $longest->first()['flow'] : null;
    }

    /**
     * Whether Plaid's category says a charge is not this expense: it is one
     * the map knows, and the expense's own category is not among its.
     *
     * @param  array<string, array{categories: list<string>, words?: list<string>}>  $map
     */
    private function contradicts(Flow $flow, BankTransaction $transaction, array $map): bool
    {
        $rule = $map[$transaction->category_detailed] ?? $map[$transaction->category] ?? null;

        return $rule !== null && ! in_array($flow->category, $rule['categories'], true);
    }

    /**
     * Whether Plaid's category says a charge can be this expense: it is one
     * the map knows, and the expense's own category is among its. One the map
     * does not know neither suits an expense nor contradicts it.
     *
     * @param  array<string, array{categories: list<string>, words?: list<string>}>  $map
     */
    private function suits(Flow $flow, BankTransaction $transaction, array $map): bool
    {
        $rule = $map[$transaction->category_detailed] ?? $map[$transaction->category] ?? null;

        return $rule !== null && in_array($flow->category, $rule['categories'], true);
    }

    /**
     * Whether a past decision about a merchant says what this transaction is.
     * One about a one-time flow, or a charge split between several, does not.
     * Nor does one about a bill with a day of its own, when this charge is
     * nothing like what the bill, or the charge decided about, came to: $107
     * at the same shop is not the $9 subscription.
     *
     * @param  Collection<int, Flow>  $leaves
     */
    private function isPrecedent(BankTransaction $decision, BankTransaction $transaction, Collection $leaves, ?float $inflationRate): bool
    {
        if ($decision->status !== 'approved') {
            return true;
        }

        $flow = $leaves->firstWhere('id', $decision->flow_id);

        if ($flow === null || $flow->frequency === 'once') {
            return false;
        }

        $landings = $flow->is_income ? [] : array_filter($this->termOn($flow, $transaction->on, $leaves)->occurrencesIn($transaction->month, $inflationRate), fn (array $landing): bool => $landing['on'] !== null);
        $isLike = fn (float $amount): bool => abs($transaction->amount - $amount) <= max(1.0, abs($amount) * 0.25);

        return $landings === [] || $isLike($decision->amount) || collect($landings)->contains(fn (array $landing): bool => $isLike($landing['amount']));
    }

    /**
     * The estimated tax payment the user recorded that a charge is: of its
     * amount, paid within days of it, and not another charge's already.
     */
    private function taxPaymentFor(BankTransaction $transaction): ?TaxPayment
    {
        if (! $transaction->is_spending || $transaction->category_detailed !== 'GOVERNMENT_AND_NON_PROFIT_TAX_PAYMENT') {
            return null;
        }

        return $this->recordedTaxPayments($transaction)->first();
    }

    /**
     * The recorded tax payments a charge can be: the same amount, paid within
     * days of it, and not another charge's already.
     *
     * @return Builder<TaxPayment>
     */
    public function recordedTaxPayments(BankTransaction $transaction): Builder
    {
        return TaxPayment::query()->where('user_id', $transaction->user_id)
            ->whereBetween('amount', [$transaction->amount - 0.005, $transaction->amount + 0.005])
            ->whereDate('paid_on', '>=', $transaction->on->copy()->subDays(10))->whereDate('paid_on', '<=', $transaction->on->copy()->addDays(10))
            ->whereNotIn('id', BankTransaction::query()->whereNotNull('tax_payment_id')->whereKeyNot($transaction->id)->select('tax_payment_id'))
            ->inDefaultOrder();
    }

    /**
     * The one running expense Plaid's category fits, and whose name holds
     * one of its words when it has any: a ride share is not the Gas budget
     * just because Gas is the only travel expense. It has to land something
     * that month: a gym's December day pass is not the membership due in May.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  array<string, array{categories: list<string>, words?: list<string>}>  $map
     */
    private function byCategory(BankTransaction $transaction, Collection $leaves, array $map, ?float $inflationRate): ?Flow
    {
        $rule = $map[$transaction->category_detailed] ?? $map[$transaction->category] ?? null;

        if ($rule === null) {
            return null;
        }

        $fits = $leaves->filter(fn (Flow $flow): bool => ! $flow->is_income && in_array($flow->category, $rule['categories'], true) && $this->runsOn($flow, $transaction->on))->values();

        if (! empty($rule['words'])) {
            $fits = $fits->filter(fn (Flow $flow): bool => str($flow->name)->lower()->contains($rule['words']))->values();
        }

        $fits = $fits->filter(fn (Flow $flow): bool => $flow->landedIn($transaction->month, $inflationRate) > 0)->values();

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
     * What the user decided about each merchant, by merchant key, the latest
     * first and each outcome once.
     *
     * @return Collection<string, Collection<int, BankTransaction>>
     */
    private function decisions(User $user): Collection
    {
        return BankTransaction::query()->onlyOwnedBy($user)
            ->whereIn('status', ['approved', 'transfer', 'ignored'])
            ->orderByDesc('reviewed_at')->orderByDesc('id')
            ->get(['id', 'merchant_key', 'name', 'merchant_name', 'status', 'flow_id', 'counter_holding_id', 'amount'])
            ->groupBy('merchant_key')
            ->map(fn (Collection $decisions): Collection => $decisions->unique(fn (BankTransaction $decision): string => "{$decision->status}@{$decision->flow_id}@{$decision->counter_holding_id}")->values());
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
