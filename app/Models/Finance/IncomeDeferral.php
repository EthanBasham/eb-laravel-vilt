<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Carbon\CarbonInterface;
use Database\Factories\Finance\IncomeDeferralFactory;

/**
 * An income's payments held back and paid later: a contractor normally paid
 * quarterly who has this year's pay in December. Every payment the income
 * would land from `from_month` through `through_month` is held, and their sum
 * lands on `paid_on` instead (Flow::occurrencesIn()). The cash moves, so
 * the glance pages, the ledger and the tax on what lands each year all
 * follow; the run rate on Income & expenses does not.
 *
 * Not an IncomeShift, which moves only the tax and leaves the cash.
 *
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'flow_id', 'from_month', 'through_month', 'paid_on', 'notes'])]
class IncomeDeferral extends OwnedModel
{
    /** @use HasFactory<IncomeDeferralFactory> */
    use HasFactory;

    protected $table = 'fin_income_deferrals';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_month' => 'date',
            'through_month' => 'date',
            'paid_on' => 'date',
        ];
    }

    /**
     * Whether a payment is held: one on a day from the first month's first
     * through the last month's last, or one spread over a month among them.
     */
    public function holds(CarbonInterface $month, ?string $on): bool
    {
        if ($on === null) {
            return $month->format('Y-m') >= $this->from_month->format('Y-m') && $month->format('Y-m') <= $this->through_month->format('Y-m');
        }

        return $on >= $this->from_month->toDateString() && $on <= $this->through_month->copy()->endOfMonth()->toDateString();
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'flow_id' => $this->flow_id,
            'flow_name' => $this->flow?->name,
            'from_month' => $this->from_month->format('Y-m'),
            'through_month' => $this->through_month->format('Y-m'),
            'paid_on' => $this->paid_on->toDateString(),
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
