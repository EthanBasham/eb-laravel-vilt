<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\BalanceUpdate;
use App\Models\User;

/**
 * @extends Factory<BalanceUpdate>
 */
class BalanceUpdateFactory extends Factory
{
    protected $model = BalanceUpdate::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'taken_at' => now(),
            'assets' => 100000,
            'liabilities' => 20000,
            'net_worth' => 80000,
            'projection' => [],
            'note' => null,
        ];
    }

    /** Taken at a moment, worth a net worth. */
    public function at(string $takenAt, float $netWorth): static
    {
        return $this->state(['taken_at' => $takenAt, 'assets' => $netWorth, 'liabilities' => 0, 'net_worth' => $netWorth]);
    }
}
