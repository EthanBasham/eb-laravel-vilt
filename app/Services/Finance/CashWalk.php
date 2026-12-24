<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BalanceUpdateLine;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\LoanRecord;
use App\Models\Finance\Profile;
use App\Models\Finance\TaxPayment;
use App\Models\Finance\Transfer;
use App\Models\User;

/**
 * One account's balance day by day, walked from a known balance — the latest
 * dated one by the walk's end (a balance update's, or the account's own
 * balance_on) — through what lands in it. Month at a Glance's cash on hand
 * and an account's own page both read it, so they agree. What lands is:
 *
 *  - flows paid into or out of it, an income with a paycheck by what is
 *    left after its taxes and deductions; money with no day is spread over
 *    its month;
 *  - the loans paid from it;
 *  - cash taken out of a refinance, on the day it closed;
 *  - a credit card on autopay's statements, paid whole on their due dates
 *    from the account it is paid from, and its cashback paid into its
 *    rewards account on the day each statement closes (CardStatements) —
 *    the expenses charged to it leave no account of their own;
 *  - estimated tax payments, when the profile says this account pays them:
 *    what was recorded on the day it was paid, and what is still due on its
 *    due date;
 *  - transfers, which have no day, on the month's last day: a fixed amount
 *    either way, a sweep out of it down to what it keeps, a top-up into it.
 *    Walking back from a balance, only fixed amounts can be undone.
 *
 * Growth is left out, and monthly contributions unless asked for: for a
 * checking account they are nothing.
 */
class CashWalk
{
    public function __construct(
        private TaxBoard $taxes,
        private CardStatements $statements,
    ) {}

    /**
     * The account's balance at the end of each day from one date to another,
     * and what moved it. A movement's `on` is null when it is spread over its
     * month; its `key` is the same each time the same thing lands.
     *
     * @param  Collection<int, Flow>  $leaves  Fleet::flowLeaves().
     * @param  Collection<int, Holding>  $loans  The fleet's liabilities.
     * @param  float  $contribution  What is put in each month, to land on its last day.
     * @return array{from: string, opening: float, days: array<string, float>, movements: list<array{key: string, name: string, on: string|null, amount: float}>}
     */
    public function between(User $user, Holding $account, Carbon $start, Carbon $end, Collection $leaves, Collection $loans, Profile $profile, float $contribution = 0.0): array
    {
        $start = $start->copy()->startOfDay();
        $end = $end->copy()->startOfDay();
        [$anchorOn, $anchorBalance, $anchorLabel] = $this->anchor($user, $account, $end);

        $from = $anchorOn->lt($start) ? $anchorOn->copy() : $start->copy();
        $to = $anchorOn->gt($end) ? $anchorOn->copy() : $end->copy();
        [$changes, $movements] = $this->dailyChanges($user, $account, $from, $to, $leaves, $loans, $profile);
        $transfers = Transfer::query()->onlyOwnedBy($user)->onlyActive()->inDefaultOrder()
            ->where(fn ($query) => $query->where('from_holding_id', $account->id)->orWhere('to_holding_id', $account->id))->get();

        // The balance at the start of each day, from the anchor both ways: a
        // day closes on what the next opens with.
        $opening = [$anchorOn->toDateString() => $anchorBalance];

        for ($day = $anchorOn->copy(); $day->lte($to); $day->addDay()) {
            $close = $opening[$day->toDateString()] + ($changes[$day->toDateString()] ?? 0.0);

            if ($day->isLastOfMonth()) {
                if ($contribution != 0.0) {
                    $movements[] = ['key' => 'contribution', 'name' => 'Monthly contribution', 'on' => $day->toDateString(), 'amount' => $contribution];
                    $close += $contribution;
                }

                foreach ($this->transfersAt($transfers, $account, $close, walkingBack: false) as $id => $amount) {
                    $movements[] = ['key' => "transfer-{$id}", 'name' => $transfers->find($id)->name, 'on' => $day->toDateString(), 'amount' => $amount];
                    $close += $amount;
                }
            }

            $opening[$day->copy()->addDay()->toDateString()] = $close;
        }

        for ($day = $anchorOn->copy()->subDay(); $day->gte($from); $day->subDay()) {
            $next = $opening[$day->copy()->addDay()->toDateString()];
            $undo = $day->isLastOfMonth() ? array_sum($this->transfersAt($transfers, $account, $next, walkingBack: true)) : 0.0;

            $opening[$day->toDateString()] = $next - $undo - ($changes[$day->toDateString()] ?? 0.0);
        }

        $days = [];

        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $days[$day->toDateString()] = round($opening[$day->copy()->addDay()->toDateString()], 2);
        }

        return ['from' => $anchorLabel, 'opening' => round($opening[$start->toDateString()], 2), 'days' => $days, 'movements' => $movements];
    }

    /**
     * The balance a walk starts from, as [day, balance at its start, words].
     * Each balance update and the account's own dated balance is the balance
     * at the end of its day, whatever time it was taken: what landed that day
     * is already in it, so the walk starts from the next. The latest known by
     * the walk's end is taken (the account's own on a tie: it is the one
     * kept up to date), failing that the first after; and with no date known
     * at all, the account's balance as today's.
     *
     * @return array{0: Carbon, 1: float, 2: string}
     */
    private function anchor(User $user, Holding $account, Carbon $end): array
    {
        $known = BalanceUpdateLine::query()->where('holding_id', $account->id)
            ->whereHas('balanceUpdate', fn ($query) => $query->onlyOwnedBy($user))
            ->with('balanceUpdate')->get()
            ->map(fn (BalanceUpdateLine $line): array => [$line->balanceUpdate->taken_at->copy()->startOfDay(), $line->balance, 'the balance update of']);

        if ($account->balance_on !== null) {
            $known->push([$account->balance_on->copy()->startOfDay(), $account->value, 'the balance as of']);
        }

        // Sorting is stable, so the account's own stays after an update on its day.
        $known = $known->sortBy(fn (array $balance): string => $balance[0]->toDateString())->values();
        $chosen = $known->filter(fn (array $balance): bool => $balance[0]->lte($end))->last() ?? $known->first();

        if ($chosen === null) {
            return [today(), $account->value, 'today\'s balance'];
        }

        [$on, $balance, $words] = $chosen;

        return [$on->copy()->addDay(), $balance, $words.' '.$on->format('M j, Y')];
    }

    /**
     * What lands in or leaves the account each day from one date to another,
     * keyed "Y-m-d", and what each of those was. Money with no day is spread
     * over its month.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<int, Holding>  $loans
     * @return array{0: array<string, float>, 1: list<array{key: string, name: string, on: string|null, amount: float}>}
     */
    private function dailyChanges(User $user, Holding $account, Carbon $from, Carbon $to, Collection $leaves, Collection $loans, Profile $profile): array
    {
        $changes = [];
        $movements = [];

        $add = function (string $key, string $name, string $date, float $amount) use (&$changes, &$movements): void {
            $changes[$date] = ($changes[$date] ?? 0.0) + $amount;
            $movements[] = ['key' => $key, 'name' => $name, 'on' => $date, 'amount' => $amount];
        };

        $land = function (string $key, string $name, Carbon $month, ?string $on, float $amount) use ($add, &$changes, &$movements): void {
            if ($on !== null) {
                $add($key, $name, $on, $amount);

                return;
            }

            $movements[] = ['key' => $key, 'name' => $name, 'on' => null, 'amount' => $amount];

            foreach (range(1, $month->daysInMonth) as $day) {
                $date = $month->copy()->day($day)->toDateString();
                $changes[$date] = ($changes[$date] ?? 0.0) + $amount / $month->daysInMonth;
            }
        };

        // An item with no account of its own is paid wherever its bucket or
        // household expense is, as in the projections.
        $routed = $leaves->filter(fn (Flow $flow): bool => $flow->routed_account_id === $account->id);
        $paidFromHere = $loans->where('payment_account_id', $account->id);

        for ($month = $from->copy()->startOfMonth(); $month->lte($to); $month->addMonth()) {
            foreach ($routed as $flow) {
                $sign = $flow->is_income ? $flow->take_home_share : -1.0;
                // An escrow is part of its loan's payment.
                [$key, $name] = $flow->is_escrow ? ["loan-{$flow->holding_id}", $loans->firstWhere('id', $flow->holding_id)->name ?? $flow->name] : ["flow-{$flow->id}", $flow->name];

                foreach ($flow->occurrencesIn($month, $profile->inflation_rate, $profile->retirement_year) as $landing) {
                    $land($key, $name, $month, $landing['on'], $sign * $landing['amount']);
                }
            }

            foreach ($paidFromHere as $loan) {
                $land("loan-{$loan->id}", $loan->name, $month, $loan->landingIn($month)['on'], -$loan->paymentIn($month));
            }
        }

        // A card's statements, paid on their due dates by autopay, and its
        // cashback paid in when each closes. A statement due in the range
        // may have closed a month or two before it.
        $cards = $loans->filter(fn (Holding $card): bool => ($card->is_autopaid && $card->payment_account_id === $account->id) || ($card->has_rewards && $card->rewards_account_id === $account->id));

        foreach ($cards as $card) {
            foreach ($this->statements->between($card, $leaves, $profile, $from->copy()->subMonths(2), $to) as $statement) {
                if ($card->is_autopaid && $card->payment_account_id === $account->id && $statement['payment'] > 0 && Carbon::parse($statement['due_on'])->between($from, $to)) {
                    $add("loan-{$card->id}", $card->name, $statement['due_on'], -$statement['payment']);
                }

                if ($card->rewards_account_id === $account->id && $statement['cashback'] > 0 && Carbon::parse($statement['closes_on'])->between($from, $to)) {
                    $add("cashback-{$card->id}", "{$card->name} cashback", $statement['closes_on'], $statement['cashback']);
                }
            }
        }

        // Cash taken out of a refinance, on the day it closed.
        LoanRecord::query()->onlyOwnedBy($user)->where('account_id', $account->id)->where('cash_out', '>', 0)
            ->whereBetween('closed_on', [$from->toDateString(), $to->toDateString()])->get()
            ->each(fn (LoanRecord $refinance) => $add("refinance-{$refinance->id}", 'Cash out of a refinance', $refinance->closed_on->toDateString(), $refinance->cash_out));

        if ($profile->tax_payment_account_id === $account->id) {
            foreach ($this->taxPayments($user, $from, $to) as $date => $amount) {
                $add('taxes', 'Estimated taxes', $date, -$amount);
            }
        }

        return [$changes, $movements];
    }

    /**
     * Estimated tax paid out between two dates, by day: what was recorded,
     * on the day it was paid, and from today on what the schedule still has
     * due on its due date.
     *
     * @return array<string, float>
     */
    private function taxPayments(User $user, Carbon $from, Carbon $to): array
    {
        $paid = TaxPayment::query()->onlyOwnedBy($user)->whereBetween('paid_on', [$from, $to])->get()
            ->groupBy(fn (TaxPayment $payment): string => $payment->paid_on->toDateString())
            ->map(fn (Collection $onDay): float => (float) $onDay->sum('amount'));

        // Nothing is still due in a walk that ends before today.
        $due = collect($to->lt(today()) ? [] : $this->taxes->schedule($user))
            ->filter(fn (array $payment): bool => Carbon::parse($payment['due_on'])->between($from->copy()->max(today()), $to))
            ->mapWithKeys(fn (array $payment): array => [$payment['due_on'] => max(0.0, $payment['federal']['due'] - $payment['federal']['paid'])
                + max(0.0, $payment['state_local']['due'] - $payment['state_local']['paid'])]);

        $days = $paid->all();

        foreach ($due as $date => $amount) {
            $days[$date] = ($days[$date] ?? 0.0) + $amount;
        }

        return $days;
    }

    /**
     * What each of the account's transfers moves at a month's end, by its id:
     * positive in, negative out. One that moves nothing is left out, as is a
     * sweep in or a top-up out, which depends on the other account's balance.
     * Walking back from a known balance only a fixed amount can be undone; a
     * sweep or top-up depends on the balance it ran on.
     *
     * @param  Collection<int, Transfer>  $transfers
     * @return array<int, float>
     */
    private function transfersAt(Collection $transfers, Holding $account, float $balance, bool $walkingBack): array
    {
        $moved = 0.0;
        $amounts = [];

        foreach ($transfers as $transfer) {
            $isOut = $transfer->from_holding_id === $account->id;

            $amount = match (true) {
                $transfer->kind === 'fixed' => $transfer->amount ?? 0.0,
                $walkingBack => 0.0,
                $transfer->kind === 'sweep' && $isOut => max(0.0, $balance + $moved - $transfer->keep_balance),
                $transfer->kind === 'top_up' && ! $isOut => max(0.0, $transfer->keep_balance - ($balance + $moved)),
                default => 0.0,
            };

            if ($transfer->kind !== 'fixed' && $transfer->amount !== null) {
                $amount = min($amount, $transfer->amount);
            }

            $moved += $isOut ? -$amount : $amount;

            if ($amount != 0.0) {
                $amounts[$transfer->id] = $isOut ? -$amount : $amount;
            }
        }

        return $amounts;
    }
}
