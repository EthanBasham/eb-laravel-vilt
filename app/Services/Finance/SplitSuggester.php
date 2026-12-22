<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\TransactionMatch;
use App\Models\Finance\TransactionMatchLine;

/**
 * Suggests how one charge splits between two expenses, when it is guessed to
 * be a bill but came to more: the rent, with the water bill added on.
 *
 * The bill is put down for what it was due, and the rest to the expense it
 * was split with the last time that merchant charged, or else to the one
 * other bill due within days that the rest is about the amount of, and that
 * no other charge that month is thought to have paid.
 */
class SplitSuggester
{
    /** How many days around the charge a bill can be due. */
    private const DAYS = 3;

    /** How far the rest can be from the other bill, as a share of it. */
    private const LEEWAY = 0.2;

    /**
     * The suggested lines, by transaction id.
     *
     * @param  Collection<int, BankTransaction>  $transactions
     * @param  Collection<int, Flow>  $leaves
     * @return array<int, list<array{flow_id: int, amount: float}>>
     */
    public function for(Collection $transactions, Collection $leaves, ?float $inflationRate): array
    {
        $charges = $transactions->filter(fn (BankTransaction $transaction): bool => $transaction->is_open_charge && $transaction->guessed_as === 'expense');

        if ($charges->isEmpty()) {
            return [];
        }

        $expenses = $leaves->reject->is_income->keyBy('id');
        $before = $this->splitBefore($charges);
        $suggestions = [];

        foreach ($charges as $charge) {
            $bill = $expenses->get($charge->flow_id);
            $due = $bill === null ? null : $this->dueAround($bill, $charge, $inflationRate);
            $rest = round($charge->amount - ($due ?? 0.0), 2);

            if ($due === null || $rest < 1.0) {
                continue;
            }

            $other = $expenses->only($before[$charge->merchant_key] ?? [])->except($bill->id)->first() ?? $this->otherBill($charge, $bill, $rest, $expenses, $inflationRate);

            if ($other !== null) {
                $suggestions[$charge->id] = [['flow_id' => $bill->id, 'amount' => $due], ['flow_id' => $other->id, 'amount' => $rest]];
            }
        }

        return $suggestions;
    }

    /**
     * The one bill due around the charge that the rest of it comes to about
     * the amount of, and that nothing else that month has paid.
     *
     * @param  Collection<int, Flow>  $expenses
     */
    private function otherBill(BankTransaction $charge, Flow $bill, float $rest, Collection $expenses, ?float $inflationRate): ?Flow
    {
        $fits = $expenses->except($bill->id)->filter(function (Flow $expense) use ($charge, $rest, $inflationRate): bool {
            $due = $this->dueAround($expense, $charge, $inflationRate);

            return $due !== null && abs($rest - $due) <= max(1.0, $due * self::LEEWAY);
        });

        if ($fits->isEmpty()) {
            return null;
        }

        $paid = BankTransaction::query()->where('user_id', $charge->user_id)->onlyCounted()->onlyIn($charge->month)->whereIn('flow_id', $fits->keys())->pluck('flow_id')
            ->merge(TransactionMatchLine::query()->whereIn('flow_id', $fits->keys())->onlyApprovedIn($charge->month)->pluck('flow_id'));
        $unpaid = $fits->except($paid->all());

        return $unpaid->count() === 1 ? $unpaid->first() : null;
    }

    /** What a bill with a day of its own was due within days of this one, or null. */
    private function dueAround(Flow $expense, BankTransaction $charge, ?float $inflationRate): ?float
    {
        $landing = collect($expense->occurrencesIn($charge->month, $inflationRate))
            ->first(fn (array $landing): bool => $landing['on'] !== null && abs(Carbon::parse($landing['on'])->diffInDays($charge->on, false)) <= self::DAYS);

        return $landing === null || $landing['amount'] <= 0 ? null : round($landing['amount'], 2);
    }

    /**
     * The two expenses each merchant's last charge was split between; a
     * split in more parts says nothing of where the rest goes.
     *
     * @param  Collection<int, BankTransaction>  $charges
     * @return array<string, list<int>>
     */
    private function splitBefore(Collection $charges): array
    {
        return BankTransaction::query()->where('user_id', $charges->first()->user_id)
            ->whereIn('merchant_key', $charges->pluck('merchant_key')->unique())
            ->where('status', 'approved')->where('amount', '>', 0)->whereNotNull('transaction_match_id')
            ->with('transactionMatch.lines')->orderByDesc('on')->orderByDesc('id')->get()
            ->unique('merchant_key')
            ->filter(fn (BankTransaction $charge): bool => $charge->transactionMatch instanceof TransactionMatch && $charge->transactionMatch->lines->count() === 2)
            ->mapWithKeys(fn (BankTransaction $charge): array => [$charge->merchant_key => $charge->transactionMatch->lines->pluck('flow_id')->all()])
            ->all();
    }
}
