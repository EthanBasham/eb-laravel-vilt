<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\Holding;
use App\Models\Finance\SavingsStrategy;
use App\Models\User;

/**
 * @extends Factory<SavingsStrategy>
 */
class SavingsStrategyFactory extends Factory
{
    protected $model = SavingsStrategy::class;

    /**
     * Define the model's default state: no steps, so everything as it is.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->words(2, true),
        ];
    }

    /** A step paying this much a month into the account, from this month on unless told otherwise. */
    public function paying(Holding $account, float $monthly, ?float $employer = null, ?string $from = null, ?string $until = null): static
    {
        return $this->afterCreating(fn (SavingsStrategy $strategy) => $strategy->steps()->create([
            'holding_id' => $account->id,
            'starts_on' => $from ?? now()->startOfYear()->toDateString(),
            'ends_on' => $until,
            'monthly_amount' => $monthly,
            'employer_amount' => $employer,
        ]));
    }
}
