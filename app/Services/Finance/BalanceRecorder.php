<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\BalanceUpdateLine;
use App\Models\Finance\Holding;
use App\Models\User;

/**
 * The quick balance update, kept. Each run sets the holdings' balances, as
 * it always has, and then writes down what the fleet came to: its totals,
 * every account's balance, and the net worth projected from there for the
 * next couple of years — what later months are measured against.
 *
 * An update for a month gone by records old figures, so it leaves today's
 * balances alone: it is kept at the end of that month, each account not
 * given a figure stands at its balance as of then (balancesAsOf), and it
 * carries the projection that was current then — the last kept before it —
 * since one can't be worked out after the fact.
 *
 * A kept update can be corrected afterwards (correct). Only the live one —
 * the latest, taken this month, which today's balances came from — passes
 * its corrections on to the holdings and works its projection out again;
 * any other is a record of how things stood, and only it changes.
 */
class BalanceRecorder
{
    /** How many months of projection each update keeps, its own included. */
    public const PROJECTION_MONTHS = 24;

    public function __construct(
        private Fleet $fleet,
        private OutlookBoard $outlooks,
    ) {}

    /**
     * @param  array<int, float>  $balances  New balances by holding id.
     * @param  Carbon|null  $takenAt  When the balances stood, for a month gone by; null for now.
     * @return array{update: BalanceUpdate, changed: int}
     */
    public function record(User $user, array $balances, ?string $note = null, ?Carbon $takenAt = null): array
    {
        if ($takenAt !== null) {
            return $this->recordPast($user, $balances, $note, $takenAt);
        }

        return DB::transaction(function () use ($user, $balances, $note): array {
            $changed = Holding::recordBalances($user, $balances);

            $holdings = $this->fleet->holdings($user);
            $projection = array_slice($this->outlooks->monthlyNetWorth($user), 0, self::PROJECTION_MONTHS, true);

            $update = BalanceUpdate::query()->create([
                ...$this->fleet->totals($holdings),
                'user_id' => $user->id,
                'taken_at' => now(),
                'projection' => $projection,
                'note' => $note,
            ]);

            $update->lines()->createMany($this->fleet->leaves($holdings)->map(fn (Holding $holding): array => [
                'holding_id' => $holding->id,
                'name' => $holding->full_name,
                'side' => $holding->side,
                'balance' => round($holding->value, 2),
                'is_changed' => array_key_exists($holding->id, $balances),
            ])->all());

            return ['update' => $update, 'changed' => $changed];
        });
    }

    /**
     * Corrects a kept update's figures, and its totals with them. A line
     * given a new figure counts as typed in. The live update also sets the
     * corrected accounts' balances, those that still take one of their own,
     * and works its projection out again from them.
     *
     * @param  array<int, float>  $balances  New figures by line id.
     * @return int How many figures changed.
     */
    public function correct(BalanceUpdate $update, array $balances): int
    {
        return DB::transaction(function () use ($update, $balances): int {
            $changed = $update->lines()->whereKey(array_keys($balances))->get()
                ->filter(fn (BalanceUpdateLine $line): bool => abs(round($balances[$line->id], 2) - $line->balance) >= 0.005)
                ->each(function (BalanceUpdateLine $line) use ($balances): void {
                    $line->update(['balance' => round($balances[$line->id], 2), 'is_changed' => true]);
                });

            if ($changed->isEmpty()) {
                return 0;
            }

            $lines = $update->lines()->get();
            $assets = round((float) $lines->where('side', 'asset')->sum('balance'), 2);
            $liabilities = round((float) $lines->where('side', 'liability')->sum('balance'), 2);

            if ($update->is($this->liveUpdate($update->user))) {
                $takeBalances = Holding::query()->onlyOwnedBy($update->user)
                    ->whereKey($changed->pluck('holding_id')->filter())
                    ->doesntHave('children')->doesntHave('positions')
                    ->pluck('id');

                Holding::recordBalances($update->user, $changed->whereIn('holding_id', $takeBalances)
                    ->mapWithKeys(fn (BalanceUpdateLine $line): array => [$line->holding_id => $line->balance])->all(), $update->taken_at);

                $update->projection = array_slice($this->outlooks->monthlyNetWorth($update->user), 0, self::PROJECTION_MONTHS, true);
            }

            $update->update(['assets' => $assets, 'liabilities' => $liabilities, 'net_worth' => round($assets - $liabilities, 2)]);

            return $changed->count();
        });
    }

    /**
     * The update today's balances came from: the latest, if it was taken
     * this month. One for a month gone by never is, being kept at its end.
     */
    public function liveUpdate(User $user): ?BalanceUpdate
    {
        $latest = BalanceUpdate::query()->onlyOwnedBy($user)->latest('taken_at')->latest('id')->first();

        if ($latest === null || ! $latest->taken_at->isSameMonth(now())) {
            return null;
        }

        return $latest;
    }

    /**
     * Each account's balance as the balance updates last had it at a moment,
     * by holding id. An account none of them listed by then is missing.
     *
     * @return array<int, float>
     */
    public function balancesAsOf(User $user, Carbon $at): array
    {
        return BalanceUpdateLine::query()
            ->join('fin_balance_updates', 'fin_balance_updates.id', '=', 'fin_balance_update_lines.balance_update_id')
            ->where('fin_balance_updates.user_id', $user->id)
            ->where('fin_balance_updates.taken_at', '<=', $at)
            ->whereNotNull('fin_balance_update_lines.holding_id')
            ->orderBy('fin_balance_updates.taken_at')->orderBy('fin_balance_updates.id')
            ->get(['fin_balance_update_lines.holding_id', 'fin_balance_update_lines.balance'])
            ->mapWithKeys(fn (BalanceUpdateLine $line): array => [$line->holding_id => (float) $line->balance])
            ->all();
    }

    /**
     * @param  array<int, float>  $balances
     * @return array{update: BalanceUpdate, changed: int}
     */
    private function recordPast(User $user, array $balances, ?string $note, Carbon $takenAt): array
    {
        return DB::transaction(function () use ($user, $balances, $note, $takenAt): array {
            $asOf = $this->balancesAsOf($user, $takenAt);

            $lines = $this->fleet->leaves($this->fleet->holdings($user))->map(fn (Holding $holding): array => [
                'holding_id' => $holding->id,
                'name' => $holding->full_name,
                'side' => $holding->side,
                'balance' => round($balances[$holding->id] ?? $asOf[$holding->id] ?? $holding->value, 2),
                'is_changed' => array_key_exists($holding->id, $balances),
            ]);

            $assets = round((float) $lines->where('side', 'asset')->sum('balance'), 2);
            $liabilities = round((float) $lines->where('side', 'liability')->sum('balance'), 2);
            $before = BalanceUpdate::query()->onlyOwnedBy($user)->where('taken_at', '<=', $takenAt)->latest('taken_at')->latest('id')->first();

            $update = BalanceUpdate::query()->create([
                'user_id' => $user->id,
                'taken_at' => $takenAt,
                'assets' => $assets,
                'liabilities' => $liabilities,
                'net_worth' => round($assets - $liabilities, 2),
                'projection' => $before->projection ?? [],
                'note' => $note,
            ]);

            $update->lines()->createMany($lines->all());

            return ['update' => $update, 'changed' => count($balances)];
        });
    }
}
