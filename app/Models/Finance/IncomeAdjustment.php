<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Database\Factories\Finance\IncomeAdjustmentFactory;

/**
 * A change in what an income pays, from `starts_on`: a raise, a rent
 * increase, or — with an `ends_on` — hours cut for a few months. Amounts are
 * each payment before and after, in the income's own terms (a paycheck, a
 * month's rent, an hour).
 *
 * The income's own amount stays the primary figure: what it pays today. A
 * lasting change that has taken effect is folded into it (`applied_at`), so
 * payments before it were `previous_amount / amount` of the income's amount;
 * one still to come leaves the amount alone and makes payments from its day
 * `amount / previous_amount` of it, until the day comes and it is folded in
 * (applyIfDue()). A temporary change is never folded in: payments in its days
 * are that share of whatever the income paid then.
 *
 * Applied in Flow::scheduledIn() and amountInYear(), so the glance pages,
 * deferrals, the year's tax and outlooks follow it. The run rate on Income &
 * expenses (plannedFor, current_monthly_amount) does not.
 *
 * @property-read bool $is_temporary
 * @property-read float $ratio
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'flow_id', 'starts_on', 'ends_on', 'previous_amount', 'amount', 'applied_at', 'notes'])]
class IncomeAdjustment extends OwnedModel
{
    /** @use HasFactory<IncomeAdjustmentFactory> */
    use HasFactory;

    protected $table = 'fin_income_adjustments';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'previous_amount' => 'float',
            'amount' => 'float',
            'applied_at' => 'datetime',
        ];
    }

    /**
     * Records a change, or changes one, keeping the income's amount in step:
     * whatever the old version had put into it is taken back first, then the
     * new version is folded in if it has taken effect.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function saveFor(Flow $income, array $attributes, ?self $adjustment = null): self
    {
        $adjustment?->takeBack();

        $adjustment ??= new self(['user_id' => $income->user_id]);
        $adjustment->fill([...$attributes, 'flow_id' => $income->id, 'applied_at' => null])->save();
        $adjustment->setRelation('flow', $income);
        $adjustment->applyIfDue();

        return $adjustment;
    }

    /**
     * Folds a lasting change that has taken effect into the income's amount.
     * The latest one sets the amount (unless it already is that); an earlier
     * one is history the amount already includes.
     */
    public function applyIfDue(): void
    {
        if ($this->is_temporary || $this->applied_at !== null || $this->starts_on->isAfter(today())) {
            return;
        }

        $income = $this->flow;

        if (! $this->hasLaterApplied() && abs($income->amount - $this->amount) >= 0.005) {
            $income->revise(['amount' => $this->amount], Profile::for($income->user)->inflation_rate);
        }

        $this->update(['applied_at' => now()]);
    }

    /**
     * Undoes what it put into the income's amount, if it set it and the
     * amount is still the one it set: the income goes back to what it paid
     * before.
     */
    public function takeBack(): void
    {
        $income = $this->flow;

        if ($this->applied_at !== null && ! $this->hasLaterApplied() && abs($income->amount - $this->amount) < 0.005) {
            $income->revise(['amount' => $this->previous_amount], Profile::for($income->user)->inflation_rate);
        }
    }

    /**
     * What it makes of a payment on a day, as a share of the income's own
     * amount: see the class.
     */
    public function factorOn(string $on): float
    {
        $starts = $this->starts_on->toDateString();

        if ($this->is_temporary) {
            return $on >= $starts && $on <= $this->ends_on->toDateString() ? $this->ratio : 1.0;
        }

        if ($this->applied_at !== null) {
            return $on < $starts ? 1 / $this->ratio : 1.0;
        }

        return $on >= $starts ? $this->ratio : 1.0;
    }

    /** Whether a lasting change from a later day is already in the amount. */
    private function hasLaterApplied(): bool
    {
        return self::query()->where('flow_id', $this->flow_id)->whereKeyNot($this->id)
            ->whereNull('ends_on')->whereNotNull('applied_at')
            ->whereDate('starts_on', '>', $this->starts_on)
            ->exists();
    }

    protected function isTemporary(): Attribute
    {
        return Attribute::get(fn (): bool => $this->ends_on !== null);
    }

    /** What each payment after is, as a share of each payment before. */
    protected function ratio(): Attribute
    {
        return Attribute::get(fn (): float => $this->amount / $this->previous_amount);
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'flow_id' => $this->flow_id,
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on?->toDateString(),
            'previous_amount' => $this->previous_amount,
            'amount' => $this->amount,
            'change' => round($this->amount - $this->previous_amount, 2),
            'change_percent' => round(($this->ratio - 1) * 100, 2),
            'is_temporary' => $this->is_temporary,
            'is_applied' => $this->applied_at !== null,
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
