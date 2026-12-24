<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use App\Models\Model;

/**
 * One step of a savings strategy: what goes into an account each month from
 * one month to another, both included, or until retirement with no last one.
 *
 * @property Carbon $starts_on The first of its first month.
 * @property ?Carbon $ends_on The first of its last month.
 * @property-read array<string, mixed> $props
 */
#[Fillable(['savings_strategy_id', 'holding_id', 'starts_on', 'ends_on', 'monthly_amount', 'employer_amount'])]
class SavingsStep extends Model
{
    public $timestamps = false;

    protected $table = 'fin_savings_steps';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'holding_id' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'monthly_amount' => 'float',
            'employer_amount' => 'float',
        ];
    }

    /** How many months of a year it covers. */
    public function monthsIn(int $year): int
    {
        $first = max(0, $this->starts_on->year * 12 + $this->starts_on->month - 1 - $year * 12);
        $last = $this->ends_on === null ? 11 : min(11, $this->ends_on->year * 12 + $this->ends_on->month - 1 - $year * 12);

        return max(0, $last - $first + 1);
    }

    /** The settings as saved: what the edit form is filled from. */
    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            ...$this->only(['holding_id', 'monthly_amount', 'employer_amount']),
            'starts_on' => $this->starts_on->format('Y-m'),
            'ends_on' => $this->ends_on?->format('Y-m'),
        ]);
    }

    // Scopes

    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('starts_on')->orderBy('id');
    }

    // Relationships

    /** @return BelongsTo<Holding, $this> */
    public function holding(): BelongsTo
    {
        return $this->belongsTo(Holding::class);
    }

    /** @return BelongsTo<SavingsStrategy, $this> */
    public function savingsStrategy(): BelongsTo
    {
        return $this->belongsTo(SavingsStrategy::class);
    }
}
