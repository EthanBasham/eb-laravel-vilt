<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\TransactionMatchLine;
use App\Models\User;

/**
 * What the user's incomes were due around the day of a deposit, and which
 * deposits together come to exactly what several of them were.
 *
 * An income is due what it lands in the deposit's month (its take-home, for
 * a paycheck, and with its deferrals applied); when that is nothing, what it
 * landed up to two weeks before, for pay that arrives over a month's end.
 * One paid more than once a month is due only the paydays the deposits are
 * nearest to: the 15th's paycheck is not short of the 31st's.
 */
class DepositMatcher
{
    /** How long after an income lands its deposit can still turn up. */
    public const DAYS_LATE = 14;

    /** How many days apart one payer's deposits can be and still go together. */
    private const DAYS_APART = 5;

    /** The most incomes tried in every combination (2^n of them). */
    private const MOST_INCOMES = 12;

    /** How often an income is paid when each deposit is one payday of several in a month. */
    private const BY_PAYDAY = ['weekly', 'biweekly', 'semimonthly'];

    /** @var array<string, list<array{on: string|null, amount: float}>> */
    private array $landings = [];

    /**
     * What an income was due around some deposits' days: see above.
     *
     * @param  Collection<int, Carbon>  $days
     */
    public function due(Flow $income, Collection $days, ?float $inflationRate): float
    {
        $on = $days->max();

        if (in_array($income->frequency, self::BY_PAYDAY, true)) {
            $paydays = $days->map(fn (Carbon $day): ?array => $this->paydayNearest($income, $day, $inflationRate))->filter();

            if ($paydays->isNotEmpty()) {
                return round($paydays->unique('on')->sum('amount') * $income->take_home_share, 2);
            }
        }

        $landings = $this->landingsIn($income, $on, $inflationRate);

        if ($landings === []) {
            $from = $on->copy()->subDays(self::DAYS_LATE);
            $landings = $from->isSameMonth($on) ? [] : array_filter(
                $this->landingsIn($income, $from, $inflationRate),
                fn (array $landing): bool => $landing['on'] !== null && $landing['on'] >= $from->toDateString(),
            );
        }

        return round(array_sum(array_column($landings, 'amount')) * $income->take_home_share, 2);
    }

    /**
     * What each income was due around each day, largest first, leaving out
     * those due nothing and one-time incomes a deposit has already paid. One
     * paid more than once a month says which `payday` the amount is.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<int, string>  $days  As Y-m-d.
     * @return array<string, list<array{id: int, amount: float, payday?: string}>>
     */
    public function dues(User $user, Collection $leaves, Collection $days, ?float $inflationRate): array
    {
        $settled = $this->settledMonths($user);
        $incomes = $leaves->filter(fn (Flow $flow): bool => $flow->is_income && ! ($flow->frequency === 'once' && isset($settled[$flow->id])));

        return $days->unique()->mapWithKeys(fn (string $day): array => [
            $day => $incomes->map(fn (Flow $income): array => [
                'id' => $income->id,
                'amount' => $this->due($income, collect([Carbon::parse($day)]), $inflationRate),
                ...array_filter(['payday' => in_array($income->frequency, self::BY_PAYDAY, true) ? $this->paydayNearest($income, Carbon::parse($day), $inflationRate)['on'] ?? null : null]),
            ])
                ->filter(fn (array $due): bool => $due['amount'] > 0)
                ->sortByDesc('amount')->values()->all(),
        ])->all();
    }

    /**
     * Deposits one payer sent within days of each other whose total is, to
     * the cent, what exactly one set of incomes was due. The incomes the
     * payer was matched to before are tried first, then all of them. Incomes
     * already confirmed that month are left out, and so is a single deposit
     * against a single income, which TransactionGuesser guesses.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<int, BankTransaction>  $transactions
     * @return list<array{ids: list<int>, flow_ids: list<int>, total: float}>
     */
    public function suggestions(User $user, Collection $leaves, Collection $transactions, ?float $inflationRate): array
    {
        $open = $transactions->filter(fn (BankTransaction $transaction): bool => $transaction->is_open_deposit && $transaction->flow_id === null);

        if ($open->isEmpty()) {
            return [];
        }

        $incomes = $leaves->filter->is_income;
        $settled = $this->settledMonths($user);
        $before = $this->paidBefore($user, $open->pluck('merchant_key')->unique());
        $suggestions = [];

        foreach ($open->groupBy('merchant_key') as $payer => $deposits) {
            foreach ($this->clusters($deposits) as $cluster) {
                $on = $cluster->max('on');
                $total = (int) round(-$cluster->sum('amount') * 100);

                $dues = $incomes
                    ->reject(fn (Flow $income): bool => isset($settled[$income->id]) && ($income->frequency === 'once' || in_array($on->format('Y-m'), $settled[$income->id], true)))
                    ->mapWithKeys(fn (Flow $income): array => [$income->id => (int) round($this->due($income, $cluster->pluck('on'), $inflationRate) * 100)])
                    ->filter(fn (int $cents): bool => $cents > 0 && $cents <= $total);

                $found = $this->onlySetOf($dues->only($before[$payer] ?? []), $total) ?? $this->onlySetOf($dues, $total);

                if ($found !== null && ($cluster->count() > 1 || count($found) > 1)) {
                    $suggestions[] = ['ids' => $cluster->pluck('id')->values()->all(), 'flow_ids' => $found, 'total' => $total / 100];
                }
            }
        }

        return $suggestions;
    }

    /**
     * @return list<array{on: string|null, amount: float}>
     */
    private function landingsIn(Flow $income, Carbon $month, ?float $inflationRate): array
    {
        return $this->landings[$income->id.'@'.$month->format('Y-m').'@'.$inflationRate] ??= $income->occurrencesIn($month, $inflationRate);
    }

    /**
     * The dated landing nearest a day, in its month or the one two weeks
     * before; null when none is within two weeks.
     *
     * @return array{on: string, amount: float}|null
     */
    private function paydayNearest(Flow $income, Carbon $day, ?float $inflationRate): ?array
    {
        $from = $day->copy()->subDays(self::DAYS_LATE);
        $apart = fn (array $landing): int => (int) abs(Carbon::parse($landing['on'])->diffInDays($day, false));

        return collect($this->landingsIn($income, $day, $inflationRate))
            ->merge($from->isSameMonth($day) ? [] : $this->landingsIn($income, $from, $inflationRate))
            ->filter(fn (array $landing): bool => $landing['on'] !== null && $apart($landing) <= self::DAYS_LATE)
            ->sortBy($apart)->first();
    }

    /**
     * A payer's deposits, oldest first, split wherever more than a few days
     * pass between two.
     *
     * @param  Collection<int, BankTransaction>  $deposits
     * @return Collection<int, Collection<int, BankTransaction>>
     */
    private function clusters(Collection $deposits): Collection
    {
        return $deposits->sortBy([['on', 'asc'], ['id', 'asc']])->values()
            ->chunkWhile(fn (BankTransaction $deposit, int $key, Collection $chunk): bool => $chunk->last()->on->diffInDays($deposit->on) <= self::DAYS_APART);
    }

    /**
     * The ids of the one set of amounts adding up to the total, or null when
     * none does, or more than one, or there are too many to try.
     *
     * @param  Collection<int, int>  $amounts  Cents by id.
     * @return list<int>|null
     */
    private function onlySetOf(Collection $amounts, int $total): ?array
    {
        if ($amounts->isEmpty() || $amounts->count() > self::MOST_INCOMES || $amounts->sum() < $total) {
            return null;
        }

        $sets = [['ids' => [], 'sum' => 0]];

        foreach ($amounts as $id => $cents) {
            foreach ($sets as $set) {
                if ($total >= $set['sum'] + $cents) {
                    $sets[] = ['ids' => [...$set['ids'], $id], 'sum' => $set['sum'] + $cents];
                }
            }
        }

        $exact = array_values(array_filter($sets, fn (array $set): bool => $set['sum'] === $total));

        return count($exact) === 1 ? $exact[0]['ids'] : null;
    }

    /**
     * The months ("Y-m") each income has a confirmed deposit in, by flow id.
     *
     * @return array<int, list<string>>
     */
    private function settledMonths(User $user): array
    {
        return $this->confirmed($user)
            ->groupBy('flow_id')
            ->map(fn (Collection $rows): array => $rows->map(fn (array $row): string => $row['on']->format('Y-m'))->unique()->values()->all())
            ->all();
    }

    /**
     * The incomes each payer's deposits were confirmed against before.
     *
     * @param  Collection<int, string>  $payers
     * @return array<string, list<int>>
     */
    private function paidBefore(User $user, Collection $payers): array
    {
        return $this->confirmed($user)->whereIn('payer', $payers)
            ->groupBy('payer')
            ->map(fn (Collection $rows): array => $rows->pluck('flow_id')->unique()->values()->all())
            ->all();
    }

    /**
     * Every income a confirmed deposit went against, on its own or in a match.
     *
     * @return Collection<int, array{flow_id: int, payer: string, on: Carbon}>
     */
    private function confirmed(User $user): Collection
    {
        return BankTransaction::query()->onlyOwnedBy($user)
            ->where('status', 'approved')->where('guessed_as', 'income')->whereNull('removed_at')
            ->with('transactionMatch.lines')->get()
            ->flatMap(fn (BankTransaction $deposit): Collection => ($deposit->transactionMatch?->lines->map(fn (TransactionMatchLine $line): int => $line->flow_id) ?? collect([$deposit->flow_id])->filter())
                ->map(fn (int $flowId): array => ['flow_id' => $flowId, 'payer' => $deposit->merchant_key, 'on' => $deposit->on]))
            ->values();
    }
}
