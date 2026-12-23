<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\OperationPlan;
use App\Models\User;

/**
 * @extends Factory<OperationPlan>
 */
class OperationPlanFactory extends Factory
{
    protected $model = OperationPlan::class;

    /**
     * Define the model's default state: everything as entered.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->words(2, true),
            'outlook_id' => null,
            'retirement_age' => null,
            'social_security_strategy_id' => null,
            'withdrawal_strategy_id' => null,
            'conversion_strategy_id' => null,
        ];
    }
}
