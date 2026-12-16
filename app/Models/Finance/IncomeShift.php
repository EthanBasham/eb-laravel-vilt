<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Database\Factories\Finance\IncomeShiftFactory;

/**
 * Part of an income taxed in another year than the one it is projected in:
 * contract pay deferred to January, say. It moves `amount` of the income's
 * pay out of `from_year` and into `to_year` for tax, and changes nothing
 * else: the income still arrives as projected (Flow::shiftIn()).
 *
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'flow_id', 'from_year', 'to_year', 'amount', 'notes'])]
class IncomeShift extends OwnedModel
{
    /** @use HasFactory<IncomeShiftFactory> */
    use HasFactory;

    protected $table = 'fin_income_shifts';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_year' => 'integer',
            'to_year' => 'integer',
            'amount' => 'float',
        ];
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'flow_id' => $this->flow_id,
            'flow_name' => $this->flow?->name,
            'from_year' => $this->from_year,
            'to_year' => $this->to_year,
            'amount' => $this->amount,
            'notes' => $this->notes,
        ]);
    }

    // Relationships

    /** @return BelongsTo<Flow, $this> */
    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }
}
