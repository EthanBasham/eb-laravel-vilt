<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\SocialSecurityEarning;
use App\Models\User;

/**
 * @extends Factory<SocialSecurityEarning>
 */
class SocialSecurityEarningFactory extends Factory
{
    protected $model = SocialSecurityEarning::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'person' => 'self',
            'year' => now()->year - 1,
            'amount' => 50000,
        ];
    }

    public function spouse(): static
    {
        return $this->state(fn (): array => ['person' => 'spouse']);
    }
}
