<?php

namespace Database\Factories\Finance;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\PlaidAccount;

/**
 * @extends Factory<BankTransaction>
 */
class BankTransactionFactory extends Factory
{
    protected $model = BankTransaction::class;

    /**
     * Define the model's default state: an unreviewed charge with no guess,
     * on its account's user.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'plaid_account_id' => PlaidAccount::factory(),
            'user_id' => fn (array $attributes) => PlaidAccount::query()->find($attributes['plaid_account_id'])->user_id,
            'flow_id' => null,
            'transaction_id' => 'txn-'.fake()->unique()->uuid(),
            'pending_transaction_id' => null,
            'on' => today(),
            'posted_on' => fn (array $attributes) => $attributes['on'],
            'amount' => 12.5,
            'currency' => 'USD',
            'name' => 'Corner Shop',
            'merchant_name' => 'Corner Shop',
            'merchant_key' => fn (array $attributes) => BankTransaction::keyFor($attributes['merchant_name'], $attributes['name']),
            'category' => 'GENERAL_MERCHANDISE',
            'category_detailed' => 'GENERAL_MERCHANDISE_OTHER_GENERAL_MERCHANDISE',
            'is_pending' => false,
            'status' => 'unreviewed',
            'guessed_as' => null,
            'guess_reason' => null,
        ];
    }

    /** Guessed to be for an expense. */
    public function guessedAs(int $flowId, string $as = 'expense'): static
    {
        return $this->state(['flow_id' => $flowId, 'guessed_as' => $as, 'guess_reason' => 'Test guess']);
    }

    /** Approved against a flow. */
    public function approved(int $flowId): static
    {
        return $this->state(['flow_id' => $flowId, 'guessed_as' => 'expense', 'status' => 'approved', 'reviewed_at' => now()]);
    }
}
