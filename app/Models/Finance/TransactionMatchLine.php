<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use App\Models\Model;

/**
 * One income a TransactionMatch covers, with what it was due at the time, or
 * one expense, with its part of the charges.
 *
 * Owned through its match rather than directly, so it extends the app's base
 * model and not OwnedModel.
 */
#[Fillable(['transaction_match_id', 'flow_id', 'amount'])]
class TransactionMatchLine extends Model
{
    protected $table = 'fin_transaction_match_lines';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'float',
        ];
    }

    // Scopes

    /** Of charges, or deposits, approved in the month and still at the bank. */
    public function scopeOnlyApprovedIn(Builder $query, Carbon $month): void
    {
        $query->whereHas('transactionMatch.transactions', fn (Builder $query) => $query->where('status', 'approved')->whereNull('removed_at')->onlyIn($month));
    }

    // Relationships

    /** @return BelongsTo<TransactionMatch, $this> */
    public function transactionMatch(): BelongsTo
    {
        return $this->belongsTo(TransactionMatch::class);
    }

    /** @return BelongsTo<Flow, $this> */
    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }
}
