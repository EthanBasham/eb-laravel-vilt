<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\Holding;
use App\Models\Finance\Refinance;

/**
 * @extends Factory<Refinance>
 */
class RefinanceFactory extends Factory
{
    protected $model = Refinance::class;

    /**
     * Define the model's default state: a rate-and-term refinance of a
     * mortgage closed in April this year, first payment in June.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => fn (array $attributes): int => Holding::query()->findOrFail($attributes['holding_id'])->user_id,
            'holding_id' => Holding::factory()->liability(),
            'account_id' => null,
            'closed_on' => now()->setDate(now()->year, 4, 10)->toDateString(),
            'first_payment_on' => now()->setDate(now()->year, 6, 1)->toDateString(),
            'old_rate' => 4,
            'old_payment' => 1000,
            'payoff_amount' => 200000,
            'new_amount' => 200000,
            'term_months' => 360,
            'cash_out' => 0,
            'cash_out_rental_percent' => 100,
            'loan_costs' => 0,
            'notes' => null,
        ];
    }

    /** A refinance of the given loan, owned by its owner. */
    public function of(Holding $loan): static
    {
        return $this->state(['user_id' => $loan->user_id, 'holding_id' => $loan->id]);
    }
}
