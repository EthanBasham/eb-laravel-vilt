<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\CardCredit;
use App\Models\Finance\Holding;

/**
 * @extends Factory<CardCredit>
 */
class CardCreditFactory extends Factory
{
    protected $model = CardCredit::class;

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
            'name' => 'Streaming credit',
            'amount' => 5,
            'period' => 'month',
        ];
    }

    /** On a card, owned by its owner. */
    public function on(Holding $card): static
    {
        return $this->state(['holding_id' => $card->id, 'user_id' => $card->user_id]);
    }
}
