<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\Flotilla;
use App\Models\User;

/**
 * @extends Factory<Flotilla>
 */
class FlotillaFactory extends Factory
{
    protected $model = Flotilla::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'armada_id' => null,
            'kind' => 'real_estate',
            'name' => fake()->streetAddress(),
            'notes' => null,
        ];
    }
}
