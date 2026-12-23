<?php

namespace App\Services\Finance;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\AskedMerchant;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\BillSkip;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidItem;
use App\Models\Finance\Profile;
use App\Models\Finance\TaxPayment;
use App\Models\User;

/**
 * The Transactions page: the user's bank transactions in four tabs.
 *
 *  - `review`: unreviewed money out, and refunds guessed to an expense. A
 *    transfer seen from both accounts names its other side (`pair_id`), and
 *    a bill that came to more than it was due may have a `split` suggested;
 *  - `deposits`: money in that is not a refund, unreviewed or confirmed
 *    against an income, each checked against what that income was
 *    expected to put in the bank (its take-home, for a paycheck). Nothing
 *    is recorded to incomes. Those confirmed together carry their `match`,
 *    and `suggestions` are deposits that add up to several incomes' pay;
 *  - `approved`: what counts in an expense's actuals, and any the bank has
 *    since withdrawn;
 *  - `other`: transfers, ignored ones and estimated tax payments.
 *
 * Each lists the newest first, optionally one month's, with the expenses and
 * incomes a transaction can be put against.
 */
class TransactionsBoard
{
    public const TABS = ['review', 'deposits', 'approved', 'other'];

    private const LIMIT = 500;

    public function __construct(private TransactionGuesser $guesser, private TransactionSync $sync, private DepositMatcher $matcher, private TransferPairs $pairs, private SplitSuggester $splits, private BillChecker $bills, private LoanPayments $loans, private Fleet $fleet) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, string $tab, ?Carbon $month): array
    {
        $from = $this->sync->reviewFrom($user->id);
        $leaves = $this->guesser->leaves($user)->reject(fn (Flow $flow): bool => $flow->ends_on !== null && $flow->ends_on->lt($from));
        $names = $leaves->mapWithKeys(fn (Flow $flow): array => [$flow->id => $flow->full_name]);

        $inflationRate = Profile::for($user)->inflation_rate;
        $transactions = $this->inTab(BankTransaction::query()->onlyOwnedBy($user), $tab)
            ->when($month !== null, fn (Builder $query) => $query->onlyIn($month))
            ->with(['account.item', 'flow.parent', 'taxPayment', 'transactionMatch.lines.flow.parent', 'transactionMatch.transactions'])
            ->inDefaultOrder()->limit(self::LIMIT)->get();

        $pairs = $tab === 'review' ? $this->pairs->in($transactions) : [];
        $splits = $tab === 'review' ? $this->splits->for($transactions, $leaves, $inflationRate) : [];

        $holdings = $this->fleet->leaves($this->fleet->holdings($user));
        $asked = AskedMerchant::query()->onlyOwnedBy($user)->pluck('merchant_key');
        $months = BankTransaction::query()->onlyOwnedBy($user)->get(['on', 'counts_in'])
            ->map(fn (BankTransaction $transaction): string => $transaction->month->format('Y-m'))->unique()->sortDesc()->values();

        return [
            'tab' => $tab,
            'month' => $month?->format('Y-m'),
            'months' => $months->map(fn (string $key): array => ['value' => $key, 'label' => Carbon::createFromFormat('!Y-m', $key)->format('F Y')])->all(),
            'counts' => collect(self::TABS)->mapWithKeys(fn (string $tab): array => [$tab => $this->inTab(BankTransaction::query()->onlyOwnedBy($user), $tab)->count()])->all(),
            'removed' => BankTransaction::query()->onlyOwnedBy($user)->whereNotNull('removed_at')->count(),
            'has_banks' => PlaidItem::query()->onlyOwnedBy($user)->exists(),
            'review_from' => $from->toDateString(),
            'transactions' => $transactions->map(fn (BankTransaction $transaction): array => [
                ...$transaction->props,
                'holding_id' => $transaction->account->holding_id,
                'account_id' => $transaction->plaid_account_id,
                // As the fleet names it; the bank's own name until it is matched.
                'account' => $holdings->firstWhere('id', $transaction->account->holding_id)->full_name ?? $transaction->account->source,
                'flow_name' => $transaction->flow === null ? null : ($names[$transaction->flow_id] ?? $transaction->flow->full_name),
                'match' => $transaction->transactionMatch?->props,
                'pair_id' => $pairs[$transaction->id] ?? null,
                'split' => $splits[$transaction->id] ?? null,
                'tax_payment' => $transaction->taxPayment?->props,
                // Guessed from what the user decided about the merchant before.
                'is_remembered' => $transaction->flow_id !== null && str_starts_with($transaction->guess_reason ?? '', 'You approved'),
                // What the loan a payment went to was due, when it came to something else.
                'loan' => $this->loans->check($transaction, $holdings, $inflationRate),
                // A transfer whose other end nobody knows, nor has been asked about before.
                'needs_end' => $transaction->status === 'unreviewed' && $transaction->guessed_as === 'transfer' && $transaction->counter_holding_id === null && ! in_array($transaction->id, [...array_keys($pairs), ...$pairs], true) && ! str_starts_with($transaction->guess_reason ?? '', 'You marked'),
                'is_asked' => $asked->contains($transaction->merchant_key),
                ...$this->check($transaction, $leaves, $inflationRate),
            ])->all(),
            'expenses' => $this->choices($leaves->reject->is_income, $names),
            'incomes' => $this->choices($leaves->filter->is_income, $names),
            'dues' => $this->matcher->dues($user, $leaves, $transactions->filter(fn (BankTransaction $transaction): bool => $transaction->amount < 0 && $transaction->status === 'unreviewed')->map(fn (BankTransaction $transaction): string => $transaction->on->toDateString()), $inflationRate),
            // What each bill was due, to check its charges against; and those with no charge, not even part of one a split is suggested for.
            'bills' => in_array($tab, ['review', 'approved'], true) ? (object) $this->bills->bills($user, $leaves, $transactions, $inflationRate) : (object) [],
            'missing' => $tab !== 'review' ? [] : collect($this->bills->missing($user, $leaves->whereNotIn('id', collect($splits)->flatten(1)->pluck('flow_id')), $from, $month, $inflationRate))
                ->concat($this->loans->missing($user, $holdings, $month, $inflationRate))->sortBy('on')->values()->all(),
            // What a transfer can be to or from.
            'accounts' => $holdings->filter(fn (Holding $holding): bool => $holding->holds_cash || ! $holding->is_asset)->map(fn (Holding $holding): array => ['id' => $holding->id, 'name' => $holding->full_name])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
            // Recorded on the Taxes page with no charge yet, and who one can be to.
            'tax_payments' => $tab !== 'review' ? [] : TaxPayment::query()->onlyOwnedBy($user)
                ->whereNotIn('id', BankTransaction::query()->onlyOwnedBy($user)->whereNotNull('tax_payment_id')->select('tax_payment_id'))
                ->inDefaultOrder()->get()->map->props->all(),
            'jurisdictions' => array_map(fn (array $jurisdiction): string => $jurisdiction['label'], config('finance.tax_payment_jurisdictions')),
            'skips' => BillSkip::query()->onlyOwnedBy($user)->whereNull('month')->count(),
            'suggestions' => $tab === 'deposits' ? $this->matcher->suggestions($user, $leaves, $transactions, $inflationRate) : [],
        ];
    }

    /**
     * A deposit set against an income, checked against what the income was
     * expected to put in the bank: `expected`, and whether it `differs` by
     * more than a dollar.
     *
     * @param  Collection<int, Flow>  $leaves
     * @return array{expected?: float|null, differs?: bool}
     */
    private function check(BankTransaction $transaction, Collection $leaves, ?float $inflationRate): array
    {
        $income = $leaves->firstWhere('id', $transaction->flow_id);

        if ($transaction->amount >= 0 || $income === null || ! $income->is_income) {
            return [];
        }

        $expected = $this->guesser->expectedFor($income, $transaction, $inflationRate);

        return ['expected' => $expected, 'differs' => $expected !== null && abs(-$transaction->amount - $expected) > 1.0];
    }

    /**
     * Narrows a query to one tab's transactions.
     *
     * @param  Builder<BankTransaction>  $query
     * @return Builder<BankTransaction>
     */
    private function inTab(Builder $query, string $tab): Builder
    {
        $isDeposit = fn (Builder $query) => $query->where('amount', '<', 0)->where(fn (Builder $query) => $query->whereNull('guessed_as')->orWhere('guessed_as', 'income'));

        return match ($tab) {
            'review' => $query->where('status', 'unreviewed')->whereNull('removed_at')->whereNot($isDeposit),
            'deposits' => $query->whereIn('status', ['unreviewed', 'approved'])->whereNull('removed_at')->where($isDeposit),
            'approved' => $query->where('status', 'approved')->where('guessed_as', 'expense'),
            'other' => $query->whereIn('status', ['transfer', 'ignored', 'tax_payment']),
        };
    }

    /**
     * @param  Collection<int, Flow>  $flows
     * @param  Collection<int, string>  $names
     * @return list<array{id: int, name: string, category_label: string, on?: string|null, is_essential?: bool}> `on` is a one-time income's day; `is_essential` an expense's being a need, not a want.
     */
    private function choices(Collection $flows, Collection $names): array
    {
        return $flows->map(fn (Flow $flow): array => ['id' => $flow->id, 'name' => $names[$flow->id], 'category_label' => $flow->category_label, ...($flow->is_income ? ['on' => $flow->frequency === 'once' ? $flow->starts_on?->toDateString() : null] : ['is_essential' => $flow->is_essential])])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }
}
