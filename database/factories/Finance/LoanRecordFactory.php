<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\Holding;
use App\Models\Finance\LoanRecord;

/**
 * @extends Factory<LoanRecord>
 */
class LoanRecordFactory extends Factory
{
    protected $model = LoanRecord::class;

    /**
     * Define the model's default state: a rate-and-term refinance of a
     * mortgage closed in April this year, first payment in June. A loan made
     * by HoldingFactory has its original already.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => fn (array $attributes): int => Holding::query()->findOrFail($attributes['holding_id'])->user_id,
            'holding_id' => Holding::factory()->liability(),
            'closed_on' => now()->setDate(now()->year, 4, 10)->toDateString(),
            'first_payment_on' => now()->setDate(now()->year, 6, 1)->toDateString(),
            'amount' => 200000,
            'annual_rate' => 4,
            'payment' => 1000,
            'term_months' => 360,
            'loan_costs' => 0,
            'payoff_amount' => 200000,
            'cash_out' => 0,
            'cash_out_rental_percent' => 100,
            'account_id' => null,
            'notes' => null,
        ];
    }

    /** A refinance of the given loan, owned by its owner, at the rate and payment the loan has now. */
    public function of(Holding $loan): static
    {
        return $this->state(fn (): array => [
            'user_id' => $loan->user_id,
            'holding_id' => $loan->id,
            'annual_rate' => $loan->annual_rate,
            'payment' => $loan->monthly_contribution,
        ])->afterCreating(fn () => $loan->unsetRelation('loanRecords'));
    }
}
