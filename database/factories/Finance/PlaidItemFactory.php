<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\PlaidItem;
use App\Models\User;

/**
 * @extends Factory<PlaidItem>
 */
class PlaidItemFactory extends Factory
{
    protected $model = PlaidItem::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'item_id' => 'item-'.fake()->unique()->uuid(),
            'access_token' => 'access-sandbox-'.fake()->uuid(),
            'institution_id' => 'ins_109508',
            'institution_name' => 'First Platypus Bank',
            'status' => 'ok',
            'error_code' => null,
            'refreshed_at' => now(),
        ];
    }

    /** The bank wants the user to sign in again. */
    public function loginRequired(): static
    {
        return $this->state(['status' => 'login_required', 'error_code' => 'ITEM_LOGIN_REQUIRED']);
    }
}
