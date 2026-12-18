<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\Flow;
use App\Models\Finance\IncomeAdjustment;

/**
 * @extends Factory<IncomeAdjustment>
 */
class IncomeAdjustmentFactory extends Factory
{
    protected $model = IncomeAdjustment::class;

    /**
     * Define the model's default state: a lasting 5% raise from the start of
     * this year, already in the income's amount.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'flow_id' => Flow::factory()->income('salary')->state(['frequency' => 'monthly', 'amount' => 5250]),
            'user_id' => fn (array $attributes): int => Flow::query()->findOrFail($attributes['flow_id'])->user_id,
            'starts_on' => now()->startOfYear()->toDateString(),
            'ends_on' => null,
            'previous_amount' => 5000,
            'amount' => 5250,
            'applied_at' => now(),
            'notes' => null,
        ];
    }

    /** A change of the given income. */
    public function of(Flow $flow): static
    {
        return $this->state(['flow_id' => $flow->id, 'user_id' => $flow->user_id]);
    }
}
