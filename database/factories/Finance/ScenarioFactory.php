<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\Scenario;
use App\Models\User;

/**
 * @extends Factory<Scenario>
 */
class ScenarioFactory extends Factory
{
    protected $model = Scenario::class;

    /**
     * Define the model's default state: another cost, of nothing yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->words(2, true),
            'kind' => 'other',
            'starts_on' => now()->addYears(2)->startOfYear()->toDateString(),
            'loses_all_pay' => false,
        ];
    }

    /** A house at this price, with a fifth down and no interest unless told otherwise. */
    public function home(float $price): static
    {
        return $this->state(['kind' => 'home', 'price' => $price, 'down_percent' => 20, 'loan_rate' => 0, 'loan_months' => 360, 'value_growth_rate' => 0]);
    }

    /** All pay stopped for this many months, and back in full after. */
    public function withoutPay(int $months): static
    {
        return $this->state(['kind' => 'job', 'months' => $months, 'loses_all_pay' => true, 'pay_after_percent' => 100]);
    }

    public function windfall(float $amount, ?string $taxation = null): static
    {
        return $this->state(['kind' => 'windfall', 'windfall_amount' => $amount, 'windfall_taxation' => $taxation]);
    }
}
