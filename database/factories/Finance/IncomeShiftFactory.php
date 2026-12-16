<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\Flow;
use App\Models\Finance\IncomeShift;

/**
 * @extends Factory<IncomeShift>
 */
class IncomeShiftFactory extends Factory
{
    protected $model = IncomeShift::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'flow_id' => Flow::factory()->income('contract'),
            'user_id' => fn (array $attributes): int => Flow::query()->findOrFail($attributes['flow_id'])->user_id,
            'from_year' => now()->year,
            'to_year' => now()->year + 1,
            'amount' => 1000,
            'notes' => null,
        ];
    }

    /** A shift of the given income. */
    public function of(Flow $flow): static
    {
        return $this->state(['flow_id' => $flow->id, 'user_id' => $flow->user_id]);
    }
}
