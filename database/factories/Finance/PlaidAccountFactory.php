<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;

/**
 * @extends Factory<PlaidAccount>
 */
class PlaidAccountFactory extends Factory
{
    protected $model = PlaidAccount::class;

    /**
     * Define the model's default state: a checking account on its own item,
     * owned by the item's user.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'plaid_item_id' => PlaidItem::factory(),
            'user_id' => fn (array $attributes) => PlaidItem::query()->find($attributes['plaid_item_id'])->user_id,
            'holding_id' => null,
            'account_id' => 'acct-'.fake()->unique()->uuid(),
            'name' => 'Plaid Checking',
            'official_name' => null,
            'mask' => '0000',
            'type' => 'depository',
            'subtype' => 'checking',
            'current_balance' => 110,
            'available_balance' => 100,
            'currency' => 'USD',
            'balance_at' => now(),
        ];
    }
}
