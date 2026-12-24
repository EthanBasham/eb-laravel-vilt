<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Database\Factories\Finance\CardCreditFactory;

/**
 * One of a credit card's statement credits: $5 a month on streaming.
 *
 * `amount` is what is really used of it each `period`, which its owner
 * judges. It offsets the card's fees on the card's page and nowhere else: no
 * statement, projection or income counts it.
 *
 * @property-read float $annual_amount
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'holding_id', 'name', 'amount', 'period'])]
class CardCredit extends OwnedModel
{
    /** @use HasFactory<CardCreditFactory> */
    use HasFactory;

    protected $table = 'fin_card_credits';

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

    protected function annualAmount(): Attribute
    {
        return Attribute::get(fn (): float => $this->amount * (int) config("finance.card_reward_periods.{$this->period}.per_year", 1));
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'name' => $this->name,
            'amount' => $this->amount,
            'period' => $this->period,
            'period_label' => config("finance.card_reward_periods.{$this->period}.label"),
            'annual_amount' => round($this->annual_amount, 2),
        ]);
    }

    // Scopes

    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('id');
    }

    // Relationships

    /** @return BelongsTo<Holding, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Holding::class, 'holding_id');
    }
}
