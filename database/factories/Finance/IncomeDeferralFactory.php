<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\Flow;
use App\Models\Finance\IncomeDeferral;

/**
 * @extends Factory<IncomeDeferral>
 */
class IncomeDeferralFactory extends Factory
{
    protected $model = IncomeDeferral::class;

    /**
     * Define the model's default state: this year's pay held until its last day.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'flow_id' => Flow::factory()->income('contract')->state(['frequency' => 'quarterly']),
            'user_id' => fn (array $attributes): int => Flow::query()->findOrFail($attributes['flow_id'])->user_id,
            'from_month' => now()->startOfYear()->toDateString(),
            'through_month' => now()->setMonth(12)->startOfMonth()->toDateString(),
            'paid_on' => now()->endOfYear()->toDateString(),
            'notes' => null,
        ];
    }

    /** A deferral of the given income. */
    public function of(Flow $flow): static
    {
        return $this->state(['flow_id' => $flow->id, 'user_id' => $flow->user_id]);
    }
}
