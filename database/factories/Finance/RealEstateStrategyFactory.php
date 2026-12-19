<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\RealEstateStrategy;
use App\Models\User;

/**
 * @extends Factory<RealEstateStrategy>
 */
class RealEstateStrategyFactory extends Factory
{
    protected $model = RealEstateStrategy::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->words(2, true),
            'financing' => 'mortgage',
            'down_percent' => 25,
            'max_properties' => null,
        ];
    }

    /** Buys with cash. */
    public function cash(): static
    {
        return $this->state(['financing' => 'cash', 'down_percent' => null]);
    }
}
