<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Database\Factories\Finance\CardRewardFactory;

/**
 * One of a credit card's bonus categories: 4% on groceries, 3% on gas up to
 * $1,500 a quarter.
 *
 * An expense charged to the card earns its base rate unless it names one of
 * these (Flow::card_reward_id) or a rate of its own. `flow_category`, when
 * set, ties the category to an expense category, so the card page can point
 * out expenses of that kind earning less than they could. Spend past the cap
 * (`cap_amount` over `cap_period`) earns the card's base rate: CardRewards.
 *
 * @property-read string $label
 * @property-read ?float $annual_cap
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'holding_id', 'name', 'flow_category', 'rate', 'cap_amount', 'cap_period'])]
class CardReward extends OwnedModel
{
    /** @use HasFactory<CardRewardFactory> */
    use HasFactory;

    protected $table = 'fin_card_rewards';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rate' => 'float',
            'cap_amount' => 'float',
        ];
    }

    /** "Groceries · 4%", as a select offers it. */
    protected function label(): Attribute
    {
        return Attribute::get(fn (): string => "{$this->name} · ".rtrim(rtrim(number_format($this->rate, 2), '0'), '.').'%');
    }

    /** The cap over a whole year, or null with none. */
    protected function annualCap(): Attribute
    {
        return Attribute::get(function (): ?float {
            if ($this->cap_amount === null || $this->cap_period === null) {
                return null;
            }

            return $this->cap_amount * (int) config("finance.card_reward_periods.{$this->cap_period}.per_year", 1);
        });
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'holding_id' => $this->holding_id,
            'name' => $this->name,
            'label' => $this->label,
            'flow_category' => $this->flow_category,
            'flow_category_label' => $this->flow_category ? config("finance.flow_categories.expense.{$this->flow_category}.label") : null,
            'rate' => $this->rate,
            'cap_amount' => $this->cap_amount,
            'cap_period' => $this->cap_period,
            'cap_period_label' => $this->cap_period ? config("finance.card_reward_periods.{$this->cap_period}.label") : null,
        ]);
    }

    // Scopes

    /** Best rate first, then as entered. */
    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderByDesc('rate')->orderBy('id');
    }

    // Relationships

    /** @return BelongsTo<Holding, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Holding::class, 'holding_id');
    }

    /**
     * The expenses that earn this category's rate.
     *
     * @return HasMany<Flow, $this>
     */
    public function flows(): HasMany
    {
        return $this->hasMany(Flow::class);
    }
}
