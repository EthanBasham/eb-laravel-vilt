<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\TaxPayment;
use App\Models\User;

/**
 * @extends Factory<TaxPayment>
 */
class TaxPaymentFactory extends Factory
{
    protected $model = TaxPayment::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'tax_year' => now()->year,
            'quarter' => 1,
            'jurisdiction' => 'federal',
            'paid_on' => now()->setDate(now()->year, 4, 15)->toDateString(),
            'amount' => 1000,
            'notes' => null,
        ];
    }
}
