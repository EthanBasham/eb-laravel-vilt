<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Model;

/**
 * What one outlook changes about one holding: the rate it grows (or accrues)
 * at, what goes into it each month, and the year-ends pinned to a value.
 *
 * Not an OwnedModel, for the reason OutlookFlow is not: it belongs to whoever
 * owns its outlook. A holding with no row here is projected as it stands.
 */
#[Fillable(['outlook_id', 'holding_id', 'annual_rate', 'monthly_contribution', 'overrides'])]
class OutlookHolding extends Model
{
    protected $table = 'fin_outlook_holdings';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'annual_rate' => 'float',
            'monthly_contribution' => 'float',
            'overrides' => 'array',
        ];
    }

    // Relationships

    /** @return BelongsTo<Outlook, $this> */
    public function outlook(): BelongsTo
    {
        return $this->belongsTo(Outlook::class);
    }

    /** @return BelongsTo<Holding, $this> */
    public function holding(): BelongsTo
    {
        return $this->belongsTo(Holding::class);
    }
}
