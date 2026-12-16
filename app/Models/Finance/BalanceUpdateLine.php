<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One account's balance in a balance update. Named as it was then, so it
 * still reads after the account is renamed or deleted. It belongs to its
 * update, which carries the owner.
 */
#[Fillable(['balance_update_id', 'holding_id', 'name', 'side', 'balance', 'is_changed'])]
class BalanceUpdateLine extends Model
{
    protected $table = 'fin_balance_update_lines';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'balance' => 'float',
            'is_changed' => 'boolean',
        ];
    }

    // Relationships

    /** @return BelongsTo<BalanceUpdate, $this> */
    public function balanceUpdate(): BelongsTo
    {
        return $this->belongsTo(BalanceUpdate::class);
    }
}
