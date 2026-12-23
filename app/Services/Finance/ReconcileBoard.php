<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BalanceUpdateLine;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\User;

/**
 * Whether each account adds up over a month: the balance it started with,
 * what the bank's transactions did to it, and so what it should hold, beside
 * what it does (Plaid's balance this month, a balance update's in one gone
 * by).
 *
 * It starts from the latest balance recorded by the end of the month before,
 * and counts what posted after that day. An account with no transactions of
 * its own (cash, or an investment account, whose Plaid balance is all that is
 * asked for) counts the transfers other accounts made with it; an investment
 * account's difference is then its contributions and change in value. A loan's
 * payments are part interest and escrow, worked out from its rate.
 *
 * Reads only: no balance is ever set from here.
 */
class ReconcileBoard
{
    public function __construct(private Fleet $fleet, private TransactionSync $sync) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Carbon $month): array
    {
        $month = $month->copy()->startOfMonth();
        $first = $this->sync->reviewFrom($user->id);
        $holdings = $this->fleet->leaves($this->fleet->holdings($user))->filter(fn (Holding $holding): bool => $holding->holds_cash || ! $holding->is_asset);
        $plaid = PlaidAccount::query()->onlyOwnedBy($user)->whereNotNull('holding_id')->with('item')->get()->keyBy('holding_id');
        $transactions = BankTransaction::query()->onlyOwnedBy($user)->whereNull('removed_at')->with('account')->get();
        $balances = BalanceUpdateLine::query()->whereIn('holding_id', $holdings->pluck('id'))
            ->whereHas('balanceUpdate', fn ($query) => $query->onlyOwnedBy($user))->with('balanceUpdate')->get()
            ->map(fn (BalanceUpdateLine $line): array => ['holding_id' => $line->holding_id, 'on' => $line->balanceUpdate->taken_at->toDateString(), 'at' => $line->balanceUpdate->taken_at->timestamp, 'amount' => $line->balance])
            ->concat($holdings->whereNotNull('balance_on')->map(fn (Holding $holding): array => ['holding_id' => $holding->id, 'on' => $holding->balance_on->toDateString(), 'at' => PHP_INT_MAX, 'amount' => $holding->value]))
            ->sortBy([['on', 'asc'], ['at', 'asc']])->groupBy('holding_id');

        $accounts = $holdings
            ->filter(fn (Holding $holding): bool => $plaid->has($holding->id) || $transactions->contains('counter_holding_id', $holding->id))
            ->map(fn (Holding $holding): array => $this->account($holding, $plaid->get($holding->id), $transactions, $balances->get($holding->id, collect()), $month, $first))
            ->values();
        $states = $accounts->countBy('state');

        return [
            'month' => $month->format('Y-m'),
            'months' => collect(range(0, (int) $first->diffInMonths(now()->startOfMonth())))
                ->map(fn (int $by): Carbon => now()->startOfMonth()->subMonths($by))
                ->map(fn (Carbon $month): array => ['value' => $month->format('Y-m'), 'label' => $month->format('F Y')])->all(),
            'review_from' => $first->toDateString(),
            'accounts' => $accounts->all(),
            'reconciled' => $states['reconciled'] ?? 0,
            'checkable' => ($states['reconciled'] ?? 0) + ($states['off'] ?? 0),
        ];
    }

    /**
     * One account's month. `state` is `reconciled`, `off`, `value` (an
     * investment account, where the difference is no error), or `unknown`:
     * no balance to start from or to end on.
     *
     * @param  Collection<int, BankTransaction>  $all
     * @param  Collection<int, array{on: string, amount: float}>  $balances
     * @return array<string, mixed>
     */
    private function account(Holding $holding, ?PlaidAccount $account, Collection $all, Collection $balances, Carbon $month, Carbon $first): array
    {
        $isCurrent = $month->isSameMonth(now());
        $monthEnd = $month->copy()->endOfMonth()->toDateString();
        $start = $balances->last(fn (array $balance): bool => $balance['on'] < $month->toDateString());
        // One from before transactions are brought in leaves some unseen.
        $start = $start !== null && $start['on'] >= $first->copy()->subDay()->toDateString() ? $start : null;
        $end = match (true) {
            $isCurrent && $account?->current_balance !== null => ['on' => $account->balance_at->toDateString(), 'amount' => $account->current_balance, 'is_bank' => true],
            default => ($known = $balances->last(fn (array $balance): bool => $balance['on'] >= $month->toDateString() && $balance['on'] <= $monthEnd)) === null ? null : ['on' => $known['on'], 'amount' => $known['amount'], 'is_bank' => false],
        };

        $own = $account === null ? collect() : $all->toBase()->where('plaid_account_id', $account->id);
        $hasOwn = $own->isNotEmpty() || in_array($account?->type, ['depository', 'credit'], true);
        $from = $start['on'] ?? $month->copy()->subDay()->toDateString();
        $within = ($hasOwn ? $own : $all->toBase()->where('counter_holding_id', $holding->id))
            ->filter(fn (BankTransaction $transaction): bool => $transaction->posted_on->toDateString() > $from && $transaction->posted_on->toDateString() <= ($end['on'] ?? $monthEnd));
        // What each does to the account: money out of it takes from an asset, and adds to what is owed.
        $effect = fn (Collection $transactions): float => round((float) $transactions->sum('amount') * ($hasOwn ? -1 : 1) * ($holding->is_asset ? 1 : -1), 2);
        [$pending, $posted] = $within->partition->is_pending;
        $sides = $posted->partition(fn (BankTransaction $transaction): bool => $effect(collect([$transaction])) > 0);

        $labels = match (true) {
            ! $hasOwn && $holding->is_asset => ['Transferred in', 'Transferred out'],
            $holding->is_asset => ['Money in', 'Money out'],
            $holding->has_rewards => ['Charges', 'Payments and refunds'],
            default => ['Added', 'Payments'],
        };
        $lines = collect([
            ['label' => $labels[0], 'amount' => $effect($sides[0])],
            ['label' => $labels[1], 'amount' => $effect($sides[1])],
            ['label' => 'Interest and escrow in those payments', 'amount' => $start === null || ! $holding->has_loan_records ? 0.0 : $this->interestAndEscrow($holding, $start['amount'], $sides[1])],
        ])->filter(fn (array $line): bool => $line['amount'] !== 0.0)->values();

        $expected = $start === null ? null : round($start['amount'] + $lines->sum('amount'), 2);
        $difference = $expected === null || $end === null ? null : round($end['amount'] - $expected, 2);

        // Banks differ on whether a balance has what is pending in it: it does if that is what fits better.
        if ($difference !== null && $pending->isNotEmpty() && abs($difference - $effect($pending)) < abs($difference)) {
            $lines->push(['label' => 'Pending', 'amount' => $effect($pending)]);
            $expected = round($expected + $effect($pending), 2);
            $difference = round($end['amount'] - $expected, 2);
        }

        $ignored = $within->where('status', 'ignored');

        return [
            'id' => $holding->id,
            'name' => $holding->full_name,
            'type_label' => $holding->type_label,
            'is_owed' => ! $holding->is_asset,
            'start' => $start === null ? null : ['on' => $start['on'], 'amount' => round($start['amount'], 2)],
            'lines' => $lines->all(),
            'expected' => $expected,
            'end' => $end,
            'difference' => $difference,
            'unreviewed' => $within->where('status', 'unreviewed')->count(),
            'ignored' => $ignored->isEmpty() ? null : ['count' => $ignored->count(), 'amount' => $effect($ignored)],
            'state' => match (true) {
                $difference === null => 'unknown',
                ! $hasOwn && $account?->type === 'investment' => 'value',
                abs($difference) < 0.01 => 'reconciled',
                default => 'off',
            },
        ];
    }

    /**
     * How much of a loan's payments went to interest and escrow, so not off
     * what is owed: a month's interest on what was owed before each, and the
     * escrow of its month.
     *
     * @param  Collection<int, BankTransaction>  $payments
     */
    private function interestAndEscrow(Holding $loan, float $owed, Collection $payments): float
    {
        $kept = 0.0;

        foreach ($payments->sortBy('posted_on') as $payment) {
            $cost = min(abs($payment->amount), round($owed * $loan->annual_rate / 1200, 2) + round($loan->landingIn($payment->month)['escrow'], 2));
            $owed -= abs($payment->amount) - $cost;
            $kept += $cost;
        }

        return round($kept, 2);
    }
}
