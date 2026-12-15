<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\Flow;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookFlow;

/**
 * @extends Factory<OutlookFlow>
 */
class OutlookFlowFactory extends Factory
{
    protected $model = OutlookFlow::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'outlook_id' => Outlook::factory(),
            'flow_id' => Flow::factory(),
            'annual_growth_rate' => null,
            'overrides' => null,
            'restarts' => null,
        ];
    }
}
