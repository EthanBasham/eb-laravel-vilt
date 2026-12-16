<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\Flow;
use App\Models\Finance\PaycheckLine;

/**
 * @extends Factory<PaycheckLine>
 */
class PaycheckLineFactory extends Factory
{
    protected $model = PaycheckLine::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $flow = Flow::factory()->income();

        return [
            'flow_id' => $flow,
            'user_id' => fn (array $attributes): int => Flow::query()->findOrFail($attributes['flow_id'])->user_id,
            'account_id' => null,
            'type' => 'federal_withholding',
            'name' => null,
            'basis' => 'per_paycheck',
            'amount' => 100,
        ];
    }

    /** A line of the given type on the given job. */
    public function on(Flow $flow, string $type = 'federal_withholding'): static
    {
        return $this->state(['flow_id' => $flow->id, 'user_id' => $flow->user_id, 'type' => $type]);
    }
}
