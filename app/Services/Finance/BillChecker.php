<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\Actual;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\BillSkip;
use App\Models\Finance\Flow;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\Finance\TransactionMatchLine;
use App\Models\User;

/**
 * Checks bills (expenses with a day of their own) against the bank's
 * charges: what each was due, so a charge for another amount or in another
 * month can be pointed out; which have no charge at all; and from when a
 * charge says a bill has a new price.
 */
class BillChecker
{
    /** How many days after a bill was due before its charge is missed. */
    public const GRACE = 5;

    /** Frequencies with few enough landings that each is one bill. */
    private const SPACED = ['monthly', 'quarterly', 'annual', 'once'];

    /**
     * What each bill lands in the transactions' months and those either side,
     * with how many charges each month already counts against it.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<int, BankTransaction>  $transactions
     * @return array<int, array{is_exact: bool, is_spaced: bool, can_change: bool, landings: list<array{on: string, amount: float, charges: int}>}>
     */
    public function bills(User $user, Collection $leaves, Collection $transactions, ?float $inflationRate): array
    {
        $months = $transactions->flatMap(fn (BankTransaction $transaction): array => [$transaction->month->subMonth(), $transaction->month, $transaction->month->addMonth()])
            ->unique(fn (Carbon $month): string => $month->format('Y-m'));

        if ($months->isEmpty()) {
            return [];
        }

        $charges = $this->charges($user, $months->min());
        $latest = $leaves->groupBy('series_key')->map(fn (Collection $terms): ?int => $terms->sortBy(fn (Flow $term): string => $term->starts_on?->toDateString() ?? '')->last()->id);

        return $leaves->reject->is_income->keyBy('id')->map(fn (Flow $flow): array => [
            'is_exact' => $flow->is_exact,
            'is_spaced' => in_array($flow->frequency, self::SPACED, true),
            'can_change' => $latest[$flow->series_key] === $flow->id && $this->hasPrice($flow),
            'landings' => $months->flatMap(fn (Carbon $month): array => array_map(
                fn (array $landing): array => [...$landing, 'charges' => $charges["{$flow->id}@{$month->format('Y-m')}"] ?? 0],
                $this->landings($flow, $month, $inflationRate),
            ))->values()->all(),
        ])->filter(fn (array $bill): bool => $bill['landings'] !== [])->all();
    }

    /**
     * Bills due this month or last, days before the bank was last read, with
     * no charge. Not one paid from an account that isn't connected, one the
     * user recorded a figure for, or one they said not to look for.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  Carbon  $reviewFrom  The first day charges are brought in from.
     * @return list<array{flow_id: int, holding_id: null, name: string, on: string, amount: float}>
     */
    public function missing(User $user, Collection $leaves, Carbon $reviewFrom, ?Carbon $month, ?float $inflationRate): array
    {
        $items = PlaidItem::query()->onlyOwnedBy($user)->get();

        if ($items->isEmpty() || $items->contains(fn (PlaidItem $item): bool => $item->refreshed_at === null)) {
            return [];
        }

        $from = $reviewFrom->copy()->max(now()->startOfMonth()->subMonth());
        $months = collect([now()->startOfMonth()->subMonth(), now()->startOfMonth()])->filter(fn (Carbon $each): bool => $month === null || $each->isSameMonth($month));
        $charges = $this->charges($user, $from);
        $skips = BillSkip::query()->onlyOwnedBy($user)->get();
        $actuals = Actual::query()->onlyOwnedBy($user)->where('month', '>=', $from->toDateString())->get();
        // By account, when its bank was last read; for an expense that names none, the longest ago.
        $readAt = PlaidAccount::query()->onlyOwnedBy($user)->whereNotNull('holding_id')->get()->mapWithKeys(fn (PlaidAccount $account): array => [$account->holding_id => $items->firstWhere('id', $account->plaid_item_id)?->refreshed_at]);
        $missing = [];

        foreach ($leaves as $flow) {
            $accountId = $flow->charged_card_id ?? $flow->routed_account_id;
            $lastRead = $accountId === null ? $items->min('refreshed_at') : $readAt->get($accountId);

            if ($flow->is_income || $flow->is_share || $flow->is_value_share || $lastRead === null || ! in_array($flow->frequency, self::SPACED, true)) {
                continue;
            }

            foreach ($months as $each) {
                $planned = round($flow->landedIn($each, $inflationRate), 2);
                $actual = $actuals->first(fn (Actual $actual): bool => $actual->flow_id === $flow->id && $actual->month->isSameMonth($each));
                // An exact expense fills in its own figure, which says nothing of its being paid.
                $isRecorded = $actual !== null && ! ($flow->is_exact && abs($actual->amount - $planned) < 0.005);
                $isSkipped = $skips->contains(fn (BillSkip $skip): bool => $skip->flow_id === $flow->series_key && ($skip->month === null || $skip->month->isSameMonth($each)));
                $isPaid = ($charges["{$flow->id}@{$each->format('Y-m')}"] ?? 0) > 0;

                if ($isPaid || $isRecorded || $isSkipped) {
                    continue;
                }

                foreach ($this->landings($flow, $each, $inflationRate) as $landing) {
                    if ($landing['on'] >= $from->toDateString() && $landing['on'] <= $lastRead->copy()->subDays(self::GRACE)->toDateString()) {
                        $missing[] = ['flow_id' => $flow->id, 'holding_id' => null, 'name' => $flow->full_name, ...$landing];
                    }
                }
            }
        }

        return collect($missing)->sortBy('on')->values()->all();
    }

    /**
     * Whether a new price can be recorded for an expense: it has an amount of
     * its own, and is the latest term of its history.
     */
    public function canChange(Flow $flow): bool
    {
        return $this->hasPrice($flow) && $flow->terms()->last()->is($flow);
    }

    /**
     * The day a charge says a bill's new price began: the day it was due that
     * month, or was charged if that was earlier. Null when nothing was due,
     * or the charge came to what was.
     */
    public function newPriceFrom(Flow $flow, BankTransaction $charge, ?float $inflationRate): ?Carbon
    {
        $landing = collect($this->landings($flow, $charge->month, $inflationRate))->sortBy(fn (array $landing): int => (int) abs(Carbon::parse($landing['on'])->diffInDays($charge->on, false)))->first();

        if ($landing === null || abs($landing['amount'] - $charge->amount) < 0.005) {
            return null;
        }

        $due = Carbon::parse($landing['on']);

        return $charge->counts_in === null && $charge->on->lt($due) ? $charge->on->copy() : $due;
    }

    private function hasPrice(Flow $flow): bool
    {
        return ! $flow->is_income && $flow->frequency !== 'once' && ! $flow->is_share && ! $flow->is_value_share && ! $flow->is_compound && ! $flow->is_itemized && ! $flow->is_escrow;
    }

    /**
     * What lands on days of its own in a month.
     *
     * @return list<array{on: string, amount: float}>
     */
    private function landings(Flow $flow, Carbon $month, ?float $inflationRate): array
    {
        return collect($flow->occurrencesIn($month, $inflationRate))
            ->filter(fn (array $landing): bool => $landing['on'] !== null && $landing['amount'] > 0)
            ->map(fn (array $landing): array => ['on' => $landing['on'], 'amount' => round($landing['amount'], 2)])
            ->values()->all();
    }

    /**
     * How many charges, or parts of one, count against each expense in each
     * month from one on, keyed "flow@Y-m".
     *
     * @return array<string, int>
     */
    private function charges(User $user, Carbon $from): array
    {
        $until = now()->addYear()->startOfMonth();
        $whole = BankTransaction::query()->onlyOwnedBy($user)->onlyCounted()->onlyCountedBetween($from, $until)
            ->where('guessed_as', 'expense')->where('amount', '>', 0)->whereNotNull('flow_id')->get(['flow_id', 'on', 'counts_in'])
            ->map(fn (BankTransaction $charge): string => "{$charge->flow_id}@{$charge->month->format('Y-m')}");
        $parts = TransactionMatchLine::query()->whereRelation('transactionMatch', 'user_id', $user->id)->with('transactionMatch.transactions')->get()
            ->flatMap(fn (TransactionMatchLine $line): Collection => $line->transactionMatch->transactions->take(1)->toBase()->map(fn (BankTransaction $charge): string => "{$line->flow_id}@{$charge->month->format('Y-m')}"));

        return $whole->toBase()->concat($parts)->countBy()->all();
    }
}
