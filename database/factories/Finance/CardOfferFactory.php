<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\CardOffer;
use App\Models\Finance\Holding;

/**
 * @extends Factory<CardOffer>
 */
class CardOfferFactory extends Factory
{
    protected $model = CardOffer::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'holding_id' => Holding::factory()->liability('credit_card'),
            'user_id' => fn (array $attributes): int => Holding::query()->findOrFail($attributes['holding_id'])->user_id,
            'kind' => 'welcome_bonus',
            'bonus' => 600,
            'spend' => 4000,
            'rate' => null,
            'starts_on' => today()->subMonth(),
            'ends_on' => today()->addMonths(2),
        ];
    }

    /** On a card, owned by its owner. */
    public function on(Holding $card): static
    {
        return $this->state(['holding_id' => $card->id, 'user_id' => $card->user_id]);
    }

    /** No interest, or little, until it ends. */
    public function introApr(float $rate = 0): static
    {
        return $this->state(['kind' => 'intro_apr', 'bonus' => null, 'spend' => null, 'rate' => $rate]);
    }
}
