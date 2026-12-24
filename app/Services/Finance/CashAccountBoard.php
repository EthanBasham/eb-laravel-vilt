<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\Finance\Transfer;
use App\Models\User;

/**
 * A checking, savings or cash account's page: what goes into it and out of
 * it a month — not only the flows that belong to it, but whatever is paid
 * into or from it — and its balance over the next month.
 *
 * The monthly figures are run rates, as on Income & expenses. The days ahead
 * are CashWalk's, as Month at a Glance's cash on hand is, plus what is put
 * in each month, on the month's last day: the lists count it, so the days
 * do too.
 */
class CashAccountBoard
{
    /** How many days ahead the balance is worked out. */
    private const DAYS = 30;

    /** How many of the next things to land are listed. */
    private const UPCOMING = 4;

    public function __construct(
        private Fleet $fleet,
        private CashWalk $walk,
        private CardRewards $rewards,
        private TaxBoard $taxes,
    ) {}

    /** Whether an account has this page: cash that stands on its own. */
    public function appliesTo(Holding $holding): bool
    {
        return $holding->group === 'Cash' && $holding->parent_id === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Holding $account): array
    {
        $profile = Profile::for($user);
        $holdings = $this->fleet->holdings($user, $profile);
        $flows = $this->fleet->flows($user);
        $leaves = $this->fleet->flowLeaves($flows);
        $loans = $holdings->where('side', 'liability');

        $ahead = $this->ahead($user, $account, $leaves, $loans, $profile);
        $nextOn = fn (array $keys): ?string => collect($ahead['movements'])->whereIn('key', $keys)->min('on');

        $rows = collect([
            ...$this->flowRows($account, $leaves, $nextOn),
            ...$this->loanRows($account, $loans, $leaves, $nextOn),
            ...$this->transferRows($user, $account),
            ...$this->contributionRows($account),
            ...$this->taxRows($user, $account, $profile, $nextOn),
        ])->sortByDesc('amount')->values();

        $monthly = $rows->where('is_once', false);
        $in = round((float) $monthly->where('is_in', true)->sum('amount'), 2);
        $out = round((float) $monthly->where('is_in', false)->sum('amount'), 2);
        $expenses = $this->fleet->cashflow($flows, $holdings)['expenses'];
        $isSavings = $account->type === 'savings';

        return [
            'in' => $rows->where('is_in', true)->values()->all(),
            'out' => $rows->where('is_in', false)->values()->all(),
            'monthly_in' => $in,
            'monthly_out' => $out,
            'monthly_net' => round($in - $out, 2),
            // A sweep or top-up moves what it finds, so no monthly figure has it.
            'has_varying' => $rows->contains('amount', null),
            // Transfers the other account's balance decides, which the days
            // ahead leave out.
            'not_ahead' => $rows->where('is_set_elsewhere', true)->pluck('name')->all(),
            'ahead' => $ahead,
            'monthly_interest' => $isSavings ? round($account->value * $account->expected_rate / 100 / 12, 2) : null,
            'months_covered' => $isSavings && $expenses > 0 ? round($account->value / $expenses, 1) : null,
        ];
    }

    /**
     * The balance at the end of today and each day ahead, the lowest of
     * them, and what lands on a day of its own.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<int, Holding>  $loans
     * @return array{from: string, days: list<array{date: string, balance: float}>, low: array{date: string, balance: float, after: string|null}, upcoming: list<array{on: string, name: string, amount: float}>, movements: list<array{key: string, name: string, on: string, amount: float}>, has_spread: bool}
     */
    private function ahead(User $user, Holding $account, Collection $leaves, Collection $loans, Profile $profile): array
    {
        $walk = $this->walk->between($user, $account, today(), today()->addDays(self::DAYS), $leaves, $loans, $profile, $account->contribution);
        $days = collect($walk['days'])->map(fn (float $balance, string $date): array => ['date' => $date, 'balance' => $balance])->values();
        $low = $days->sortBy('balance')->first();

        // A loan's payment and its escrow are one thing leaving the account.
        $movements = collect($walk['movements'])->whereNotNull('on')
            ->filter(fn (array $movement): bool => $movement['on'] > today()->toDateString() && $movement['on'] <= $days->last()['date'])
            ->groupBy(fn (array $movement): string => "{$movement['on']} {$movement['key']}")
            ->map(fn (Collection $same): array => [...$same->first(), 'amount' => round((float) $same->sum('amount'), 2)])
            ->filter(fn (array $movement): bool => $movement['amount'] != 0.0)
            ->sortBy([['on', 'asc'], ['amount', 'desc']])->values();

        return [
            'from' => $walk['from'],
            'days' => $days->all(),
            // The largest amount to leave on the lowest day, which made it so.
            'low' => [...$low, 'after' => $movements->where('on', $low['date'])->where('amount', '<', 0)->sortBy('amount')->first()['name'] ?? null],
            'upcoming' => $movements->take(self::UPCOMING)->all(),
            'movements' => $movements->all(),
            'has_spread' => collect($walk['movements'])->contains('on', null),
        ];
    }

    /**
     * The incomes paid into it, by what lands, and the expenses paid from
     * it. Items of one household expense or income bucket are one row. A
     * one-time amount still to come is listed apart from the monthly ones.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  callable(list<string>): ?string  $nextOn
     * @return list<array<string, mixed>>
     */
    private function flowRows(Holding $account, Collection $leaves, callable $nextOn): array
    {
        return $leaves
            ->filter(fn (Flow $flow): bool => $flow->routed_account_id === $account->id && ! $flow->is_escrow && ! $flow->is_past)
            ->filter(fn (Flow $flow): bool => $flow->frequency === 'once' ? $flow->amount > 0 && $flow->starts_on !== null : $flow->current_monthly_amount > 0)
            ->groupBy(fn (Flow $flow): string => ($flow->parent_id ?? $flow->id).($flow->frequency === 'once' ? '-once' : ''))
            ->map(function (Collection $group) use ($nextOn): array {
                $flow = $group->first();
                $top = $flow->parent ?? $flow;
                $isOnce = $flow->frequency === 'once';
                $landed = fn (Flow $flow): float => ($isOnce ? $flow->amount : $flow->current_monthly_amount) * ($flow->is_income ? $flow->take_home_share : 1.0);

                return $this->row(
                    key: "flow-{$top->id}".($isOnce ? '-once' : ''),
                    name: $top->name,
                    isIn: $flow->is_income,
                    amount: (float) $group->sum($landed),
                    note: $flow->parent_id !== null ? $group->count().' '.($group->count() === 1 ? 'item' : 'items') : ($isOnce ? 'One time' : config("finance.frequencies.{$flow->frequency}.label", $flow->frequency)),
                    nextOn: $isOnce ? $group->min('starts_on')->toDateString() : $nextOn($group->map(fn (Flow $flow): string => "flow-{$flow->id}")->all()),
                    url: match (true) {
                        $top->is_bucket => route('finance.buckets.show', $top, false),
                        $top->is_itemized => route('finance.household', absolute: false),
                        $isOnce => null,
                        $flow->is_income => route('finance.incomes.show', $top, false),
                        default => route('finance.expenses.show', $top, false),
                    },
                    isOnce: $isOnce,
                );
            })->values()->all();
    }

    /**
     * The debts paid from it, a card on autopay by what is charged to it a
     * month, and the cashback cards pay into it.
     *
     * @param  Collection<int, Holding>  $loans
     * @param  Collection<int, Flow>  $leaves
     * @param  callable(list<string>): ?string  $nextOn
     * @return list<array<string, mixed>>
     */
    private function loanRows(Holding $account, Collection $loans, Collection $leaves, callable $nextOn): array
    {
        $rows = [];

        foreach ($loans as $loan) {
            $isPaidHere = $loan->payment_account_id === $account->id;
            $cashback = $loan->has_rewards && ($loan->is_autopaid || $loan->rewards_account_id === $account->id) ? $this->rewards->forCard($loan, $leaves)['monthly_cashback'] : 0.0;
            $charged = $loan->is_autopaid ? (float) $this->rewards->chargesOn($loan, $leaves)->sum->current_monthly_amount : 0.0;
            $url = route('finance.fleet.show', $loan, false);

            if ($isPaidHere) {
                $rows[] = $this->row(
                    key: "loan-{$loan->id}", name: $loan->name, isIn: false,
                    amount: $loan->is_autopaid ? max(0.0, $charged - ($loan->rewards_account_id === null ? $cashback : 0.0)) : $loan->payment,
                    note: match (true) {
                        $loan->is_autopaid => 'Autopays its statement',
                        $loan->has_rewards => 'Card payment',
                        default => 'Loan payment',
                    },
                    nextOn: $nextOn(["loan-{$loan->id}"]), url: $url,
                );
            }

            if ($loan->has_rewards && $loan->rewards_account_id === $account->id) {
                $rows[] = $this->row(key: "cashback-{$loan->id}", name: "{$loan->name} cashback", isIn: true, amount: $cashback, note: 'Cashback', nextOn: $nextOn(["cashback-{$loan->id}"]), url: $url);
            }
        }

        return array_values(array_filter($rows, fn (array $row): bool => $row['amount'] > 0));
    }

    /**
     * The transfers into and out of it. Only a fixed one has an amount.
     *
     * @return list<array<string, mixed>>
     */
    private function transferRows(User $user, Holding $account): array
    {
        return Transfer::query()->onlyOwnedBy($user)->onlyActive()->inDefaultOrder()->with(['from.parent', 'to.parent'])
            ->where(fn ($query) => $query->where('from_holding_id', $account->id)->orWhere('to_holding_id', $account->id))->get()
            ->map(function (Transfer $transfer) use ($account): array {
                $isIn = $transfer->to_holding_id === $account->id;
                $other = $isIn ? $transfer->from : $transfer->to;
                $keeps = '$'.number_format($transfer->keep_balance);

                $row = $this->row(
                    key: "transfer-{$transfer->id}", name: $isIn ? "From {$other?->full_name}" : "To {$other?->full_name}", isIn: $isIn,
                    amount: $transfer->kind === 'fixed' ? (float) $transfer->amount : null,
                    note: match ($transfer->kind) {
                        'sweep' => $isIn ? "Whatever it has over {$keeps}" : "Whatever is over {$keeps}",
                        'top_up' => $isIn ? "Tops this up to {$keeps}" : "Tops it up to {$keeps}",
                        default => 'Transfer',
                    },
                    nextOn: today()->endOfMonth()->toDateString(), url: null,
                );

                return [...$row, 'is_set_elsewhere' => $transfer->kind === ($isIn ? 'sweep' : 'top_up')];
            })->all();
    }

    /**
     * What is put into it each month: by each paycheck line that pays into
     * it, or else the contribution typed on it.
     *
     * @return list<array<string, mixed>>
     */
    private function contributionRows(Holding $account): array
    {
        $lines = $account->paycheckLines()->with('flow.paycheckLines')->get();

        if ($lines->isEmpty()) {
            return $account->contribution > 0 ? [$this->row(key: 'contribution', name: 'Monthly contribution', isIn: true, amount: $account->contribution, note: 'Set on this account', nextOn: null, url: null)] : [];
        }

        return $lines->filter(fn (PaycheckLine $line): bool => $line->current_monthly_amount > 0)
            ->map(fn (PaycheckLine $line): array => $this->row(key: "line-{$line->id}", name: $line->label, isIn: true, amount: $line->current_monthly_amount, note: "From {$line->flow->name}'s paycheck", nextOn: null, url: route('finance.paychecks.show', $line->flow_id, false)))
            ->values()->all();
    }

    /**
     * The year's estimated tax payments as a month of them, when this is the
     * account that pays them.
     *
     * @param  callable(list<string>): ?string  $nextOn
     * @return list<array<string, mixed>>
     */
    private function taxRows(User $user, Holding $account, Profile $profile, callable $nextOn): array
    {
        if ($profile->tax_payment_account_id !== $account->id) {
            return [];
        }

        $year = (float) collect($this->taxes->schedule($user))->sum(fn (array $payment): float => $payment['federal']['due'] + $payment['state_local']['due']);

        return $year > 0 ? [$this->row(key: 'taxes', name: 'Estimated taxes', isIn: false, amount: $year / 12, note: 'Paid four times a year', nextOn: $nextOn(['taxes']), url: route('finance.taxes', absolute: false))] : [];
    }

    /**
     * @return array{key: string, name: string, is_in: bool, amount: float|null, note: string, next_on: string|null, url: string|null, is_once: bool}
     */
    private function row(string $key, string $name, bool $isIn, ?float $amount, string $note, ?string $nextOn, ?string $url, bool $isOnce = false): array
    {
        return ['key' => $key, 'name' => $name, 'is_in' => $isIn, 'amount' => $amount === null ? null : round($amount, 2), 'note' => $note, 'next_on' => $nextOn, 'url' => $url, 'is_once' => $isOnce];
    }
}
