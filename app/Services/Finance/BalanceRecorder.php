<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\Holding;
use App\Models\User;

/**
 * The quick balance update, kept. Each run sets the holdings' balances, as
 * it always has, and then writes down what the fleet came to: its totals,
 * every account's balance, and the net worth projected from there for the
 * next couple of years — what later months are measured against.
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
     * @return array{update: BalanceUpdate, changed: int}
     */
    public function record(User $user, array $balances, ?string $note = null): array
    {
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
}
