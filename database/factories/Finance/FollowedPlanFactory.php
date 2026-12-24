<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\FollowedPlan;
use App\Models\User;

/**
 * @extends Factory<FollowedPlan>
 */
class FollowedPlanFactory extends Factory
{
    protected $model = FollowedPlan::class;

    /**
     * Define the model's default state: followed now, expecting no change.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $years = range(now()->year, now()->year + 10);

        return [
            'user_id' => User::factory(),
            'operation_plan_id' => null,
            'name' => fake()->words(2, true),
            'followed_at' => now(),
            'opening_money' => 100000,
            'opening_net_worth' => 100000,
            'money' => array_fill_keys($years, 100000),
            'net_worth' => array_fill_keys($years, 100000),
            'spread' => array_fill(0, 11, [0.8, 1.2]),
        ];
    }
}
