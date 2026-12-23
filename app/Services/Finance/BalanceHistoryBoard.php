<?php

namespace App\Services\Finance;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\BalanceUpdateLine;
use App\Models\Finance\Holding;
use App\Models\User;

/**
 * Every balance update kept, looked back on: a month at a time by the last
 * taken in each, which is that month's net worth, and any month's in full;
 * and the same for one account's balance.
 */
class BalanceHistoryBoard
{
    public function __construct(private BalanceRecorder $recorder) {}

    /**
     * Each month with an update, newest first: its last one's figures, how
     * many it has, and how net worth moved from the month before it that has
     * any (`since`, when that is not the one just before).
     *
     * @return list<array{month: string, taken_at: string, assets: float, liabilities: float, net_worth: float, count: int, change: float|null, since: string|null}>
     */
    public function months(User $user): array
    {
        $previous = null;

        // Without the projections each carries, which are long and not shown.
        return BalanceUpdate::query()->onlyOwnedBy($user)->inDefaultOrder()
            ->get(['id', 'taken_at', 'assets', 'liabilities', 'net_worth'])->toBase()
            ->groupBy(fn (BalanceUpdate $update): string => $update->taken_at->format('Y-m'))
            ->map(function (Collection $updates, string $month) use (&$previous): array {
                $last = $updates->last();
                $row = [
                    'month' => $month,
                    'taken_at' => $last->taken_at->toIso8601String(),
                    'assets' => $last->assets,
                    'liabilities' => $last->liabilities,
                    'net_worth' => $last->net_worth,
                    'count' => $updates->count(),
                    'change' => $previous === null ? null : round($last->net_worth - $previous['net_worth'], 2),
                    'since' => $this->gapBefore($month, $previous['month'] ?? null),
                ];

                return $previous = $row;
            })->reverse()->values()->all();
    }

    /**
     * One account's balance by month, newest first: the last recorded in
     * each, how it moved from the month before it that has any (`since`, when
     * that is not the one just before), and every update within it. An
     * account holding others is their sum, with its own from before it did.
     *
     * `is_typed` is whether the update gave it a figure, rather than carrying
     * its balance over.
     *
     * @return list<array{month: string, balance: float, change: float|null, since: string|null, updates: list<array{id: int, taken_at: string, balance: float, change: float|null, is_typed: bool}>}>
     */
    public function forHolding(Holding $holding): array
    {
        $previous = null;
        $updates = BalanceUpdate::query()->where('user_id', $holding->user_id)
            ->whereRelation('lines', fn (Builder $query) => $query->whereIn('holding_id', [$holding->id, ...$holding->children->modelKeys()]))
            ->with(['lines' => fn ($query) => $query->whereIn('holding_id', [$holding->id, ...$holding->children->modelKeys()])])
            ->inDefaultOrder()->get(['id', 'taken_at'])->toBase()
            ->map(function (BalanceUpdate $update) use (&$previous): array {
                $balance = round((float) $update->lines->sum('balance'), 2);
                $row = [
                    'id' => $update->id,
                    'month' => $update->taken_at->format('Y-m'),
                    'taken_at' => $update->taken_at->toIso8601String(),
                    'balance' => $balance,
                    'change' => $previous === null ? null : round($balance - $previous, 2),
                    'is_typed' => $update->lines->contains('is_changed', true),
                ];
                $previous = $balance;

                return $row;
            });
        $before = null;

        return $updates->groupBy('month')->map(function (Collection $inMonth, string $month) use (&$before): array {
            $row = [
                'month' => $month,
                'balance' => $inMonth->last()['balance'],
                'change' => $before === null ? null : round($inMonth->last()['balance'] - $before['balance'], 2),
                'since' => $this->gapBefore($month, $before['month'] ?? null),
                'updates' => $inMonth->reverse()->values()->all(),
            ];

            return $before = $row;
        })->reverse()->values()->all();
    }

    /**
     * A month's updates with every account's balance, newest first. The
     * latest is the one in use, as the month's net worth; the live one is
     * the one today's balances came from, so correcting it sets them too.
     *
     * @return list<array<string, mixed>>
     */
    public function updatesIn(User $user, Carbon $month): array
    {
        $updates = BalanceUpdate::query()->onlyOwnedBy($user)
            ->whereBetween('taken_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
            ->inDefaultOrder()->with('lines')->get();
        $live = $this->recorder->liveUpdate($user);

        return $updates->map(fn (BalanceUpdate $update): array => [
            ...$update->props,
            'is_used' => $update->is($updates->last()),
            'is_live' => $update->is($live),
            'lines' => $update->lines->map(fn (BalanceUpdateLine $line): array => $line->only(['id', 'name', 'side', 'balance', 'is_changed']))->values()->all(),
        ])->reverse()->values()->all();
    }

    /** The last month with an update, when it is not the one just before. */
    private function gapBefore(string $month, ?string $previous): ?string
    {
        $justBefore = Carbon::createFromFormat('!Y-m', $month)->subMonth()->format('Y-m');

        return $previous === $justBefore ? null : $previous;
    }
}
