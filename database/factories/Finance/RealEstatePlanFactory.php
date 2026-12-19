<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\RealEstatePlan;
use App\Models\User;

/**
 * @extends Factory<RealEstatePlan>
 */
class RealEstatePlanFactory extends Factory
{
    protected $model = RealEstatePlan::class;

    /**
     * Define the model's default state: the configured defaults.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            ...config('finance.real_estate_strategizer.plan'),
        ];
    }
}
