<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Model;

/**
 * One income a TransactionMatch covers, with what it was due at the time.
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
