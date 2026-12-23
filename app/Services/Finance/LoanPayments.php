<?php

namespace App\Services\Finance;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\BillSkip;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\User;

/**
 * What the bank shows was paid on each loan.
 *
 * A loan is checked against the bank when the account it is paid from is
 * connected, or its own account reports payments: from the first month
 * transactions are brought in, it is paid only once a payment is there. Any
 * other loan, one the user said not to look for, and credit cards (whose
 * charges are the spending) are left out, and count as paid as planned.
 *
 * A payment is money out that went to the loan (`counter_holding_id`), or,
 * when that side isn't connected, the payment the loan's own account took. It
 * counts in the month it was due when made within days of that, else in the
 * month it was made.
 */
class LoanPayments
{
    /** How many days from its due date a payment can be and still be that one. */
    private const DAYS = 5;

    public function __construct(private TransactionSync $sync, private TransferPairs $pairs) {}

    /**
     * What was paid in each month from one to another, for the loans checked
     * then, keyed "loan@Y-m": confirmed, unreviewed, and how many payments.
     * A pending one is among those, but its amount waits until it posts.
     *
     * @param  Collection<int, Holding>  $loans
     * @return array<string, array{actual: float|null, unreviewed: float|null, count: int}>
     */
    public function between(User $user, Collection $loans, Carbon $from, Carbon $to): array
    {
        $loans = $this->loans($loans);
        $accounts = PlaidAccount::query()->onlyOwnedBy($user)->whereNotNull('holding_id')->get();

        if ($loans->isEmpty() || $accounts->isEmpty()) {
            return [];
        }

        $first = $this->sync->reviewFrom($user->id);
        $payments = $this->payments($user, $loans);
        $skips = BillSkip::query()->onlyOwnedBy($user)->whereNotNull('holding_id')->get();
        $checked = [];

        foreach ($loans as $loan) {
            $own = $payments->where('loan_id', $loan->id);
            $isChecked = $own->isNotEmpty() || ($loan->payment_account_id !== null && $accounts->contains('holding_id', $loan->payment_account_id));

            for ($month = $from->copy()->startOfMonth()->max($first)->copy(); $isChecked && $month->lte($to); $month->addMonth()) {
                $made = $own->where('month', $month->format('Y-m'));

                if ($made->isEmpty() && $this->isSkipped($skips, $loan, $month)) {
                    continue;
                }

                $sum = fn (Collection $payments): ?float => $payments->isEmpty() ? null : round((float) $payments->sum('amount'), 2);

                $checked["{$loan->id}@{$month->format('Y-m')}"] = [
                    'actual' => $sum($made->where('is_confirmed', true)),
                    'unreviewed' => $sum($made->where('is_confirmed', false)->where('is_pending', false)),
                    'count' => $made->count(),
                ];
            }
        }

        return $checked;
    }

    /**
     * Payments due this month or last, days before the bank was last read,
     * and not there.
     *
     * @param  Collection<int, Holding>  $holdings
     * @return list<array{flow_id: null, holding_id: int, name: string, on: string, amount: float}>
     */
    public function missing(User $user, Collection $holdings, ?Carbon $month, ?float $inflationRate): array
    {
        $loans = $this->loans($holdings);
        $from = now()->startOfMonth()->subMonth();
        $checked = $this->between($user, $loans, $from, now());
        $readAt = PlaidAccount::query()->onlyOwnedBy($user)->whereNotNull('holding_id')->with('item')->get()->mapWithKeys(fn (PlaidAccount $account): array => [$account->holding_id => $account->item->refreshed_at]);
        $missing = [];

        foreach ($loans as $loan) {
            $lastRead = $readAt->get($loan->payment_account_id) ?? $readAt->get($loan->id);

            foreach ([$from, now()->startOfMonth()] as $each) {
                $due = $loan->landingIn($each, $inflationRate);
                $isUnpaid = ($checked["{$loan->id}@{$each->format('Y-m')}"]['count'] ?? null) === 0;

                if ($isUnpaid && $lastRead !== null && $due['on'] !== null && $due['amount'] > 0 && ($month === null || $month->isSameMonth($each)) && $due['on'] <= $lastRead->copy()->subDays(BillChecker::GRACE)->toDateString()) {
                    $missing[] = ['flow_id' => null, 'holding_id' => $loan->id, 'name' => "{$loan->name} payment", 'on' => $due['on'], 'amount' => round($due['amount'], 2)];
                }
            }
        }

        return $missing;
    }

    /**
     * What the loan a payment went to was due, when the payment is not that:
     * null for one that is, or that is no loan's.
     *
     * @param  Collection<int, Holding>  $holdings
     * @return array{id: int, name: string, planned: float}|null
     */
    public function check(BankTransaction $transaction, Collection $holdings, ?float $inflationRate): ?array
    {
        $loan = $transaction->is_spending && $transaction->counter_holding_id !== null ? $this->loans($holdings)->firstWhere('id', $transaction->counter_holding_id) : null;

        if ($loan === null) {
            return null;
        }

        $planned = round($loan->landingIn(Carbon::createFromFormat('!Y-m', $this->monthOf($transaction, $loan)), $inflationRate)['amount'], 2);

        return $planned <= 0 || abs($transaction->amount - $planned) < 0.005 ? null : ['id' => $loan->id, 'name' => $loan->name, 'planned' => $planned];
    }

    /**
     * Every payment the bank shows on the loans.
     *
     * @param  Collection<int, Holding>  $loans
     * @return Collection<int, array{loan_id: int, month: string, amount: float, is_confirmed: bool, is_pending: bool}>
     */
    private function payments(User $user, Collection $loans): Collection
    {
        $ids = $loans->pluck('id');
        $transactions = BankTransaction::query()->onlyOwnedBy($user)->whereNull('removed_at')
            ->whereIn('status', ['unreviewed', 'transfer'])->where('guessed_as', 'transfer')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('amount', '>', 0)->whereIn('counter_holding_id', $ids))
                ->orWhere(fn (Builder $query) => $query->where('amount', '<', 0)->whereHas('account', fn (Builder $query) => $query->whereIn('holding_id', $ids))))
            ->with('account')->get();
        // Seen from both sides, it is the money out that counts.
        $arrivals = array_values($this->pairs->match($transactions));

        return $transactions->toBase()->whereNotIn('id', $arrivals)->map(function (BankTransaction $payment) use ($loans): array {
            $loan = $loans->firstWhere('id', $payment->is_spending ? $payment->counter_holding_id : $payment->account->holding_id);

            return ['loan_id' => $loan->id, 'month' => $this->monthOf($payment, $loan), 'amount' => abs($payment->amount), 'is_confirmed' => $payment->status === 'transfer', 'is_pending' => $payment->is_pending];
        })->values();
    }

    /** The month a payment is for, "Y-m". */
    private function monthOf(BankTransaction $payment, Holding $loan): string
    {
        $due = $loan->payment_day === null ? null : collect([-1, 0, 1])
            ->map(fn (int $by): Carbon => $payment->on->copy()->startOfMonth()->addMonths($by))
            ->map(fn (Carbon $month): Carbon => $month->day(min($loan->payment_day, $month->daysInMonth)))
            ->first(fn (Carbon $due): bool => abs($due->diffInDays($payment->on, false)) <= self::DAYS);

        return ($due ?? $payment->on)->format('Y-m');
    }

    /** @param  Collection<int, BillSkip>  $skips */
    private function isSkipped(Collection $skips, Holding $loan, Carbon $month): bool
    {
        return $skips->contains(fn (BillSkip $skip): bool => $skip->holding_id === $loan->id && ($skip->month === null || $skip->month->isSameMonth($month)));
    }

    /**
     * @param  Collection<int, Holding>  $holdings
     * @return Collection<int, Holding>
     */
    private function loans(Collection $holdings): Collection
    {
        return $holdings->where('side', 'liability')->reject->has_rewards;
    }
}
