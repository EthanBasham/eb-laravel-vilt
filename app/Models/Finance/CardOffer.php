<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Carbon\CarbonInterface;
use Database\Factories\Finance\CardOfferFactory;

/**
 * What a credit card came with for a while.
 *
 *  - `welcome_bonus`: `bonus`, for spending `spend` from `starts_on` through
 *    `ends_on`.
 *  - `intro_apr`: `rate` in place of the card's APR over the same days.
 *
 * Over once `ends_on` has passed. How each is going is CardOffers'.
 *
 * @property-read bool $is_running
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'holding_id', 'kind', 'bonus', 'spend', 'rate', 'starts_on', 'ends_on'])]
class CardOffer extends OwnedModel
{
    /** @use HasFactory<CardOfferFactory> */
    use HasFactory;

    public const KINDS = ['welcome_bonus', 'intro_apr'];

    protected $table = 'fin_card_offers';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bonus' => 'float',
            'spend' => 'float',
            'rate' => 'float',
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    /** Whether a day is within it, its first and last included. */
    public function covers(CarbonInterface $day): bool
    {
        return $day->toDateString() >= $this->starts_on->toDateString() && $day->toDateString() <= $this->ends_on->toDateString();
    }

    protected function isRunning(): Attribute
    {
        return Attribute::get(fn (): bool => $this->covers(today()))->withoutObjectCaching();
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'kind' => $this->kind,
            'bonus' => $this->bonus,
            'spend' => $this->spend,
            'rate' => $this->rate,
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
        ]);
    }

    // Scopes

    /** The first to end first. */
    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('ends_on')->orderBy('id');
    }

    // Relationships

    /** @return BelongsTo<Holding, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Holding::class, 'holding_id');
    }
}
