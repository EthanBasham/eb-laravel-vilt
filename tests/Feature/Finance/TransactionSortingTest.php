<?php

use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\User;
use App\Services\Finance\TransactionGuesser;

beforeEach(function () {
    $this->travelTo('2026-12-22 09:00');

    $this->user = User::factory()->create();
    $this->item = PlaidItem::factory()->create(['user_id' => $this->user->id, 'created_at' => '2026-12-01']);
    $this->account = PlaidAccount::factory()->create(['plaid_item_id' => $this->item->id]);
    $this->rent = bill('Belden Reserve', 1350, 1, 'housing');
    $this->water = bill('Water', 35, 1, 'utilities');
});

function bill(string $name, float $amount, ?int $day, string $category): Flow
{
    return Flow::factory()->for(test()->user)->create(['name' => $name, 'amount' => $amount, 'category' => $category, 'frequency' => 'monthly', 'schedule' => $day === null ? null : ['day' => $day], 'annual_growth_rate' => 0, 'starts_on' => null, 'ends_on' => null]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function charge(string $merchant, float $amount, string $on, string $category, array $attributes = []): BankTransaction
{
    return BankTransaction::factory()->create(['plaid_account_id' => test()->account->id, 'name' => $merchant, 'merchant_name' => $merchant, 'amount' => $amount, 'on' => $on, 'category' => str($category)->before('__')->toString(), 'category_detailed' => str($category)->replace('__', '_')->toString(), ...$attributes]);
}

function guessed(BankTransaction $transaction): BankTransaction
{
    app(TransactionGuesser::class)->guess(test()->user, collect([$transaction->refresh()]));

    return $transaction->refresh();
}

it('guesses by name first, and by amount only where the bank\'s category allows it', function () {
    $dining = bill('Eat Out', 400, null, 'dining');
    $spotify = bill('Spotify', 20.79, 6, 'subscriptions');
    $groceries = bill('Groceries', 600, null, 'food');
    $advisors = bill('LPL Financial Advisors', 50, 20, 'management');

    expect(guessed(charge('Publix', 20.49, '2026-12-08', 'FOOD_AND_DRINK__GROCERIES'))->flow_id)->toBe($groceries->id)
        ->and(guessed(charge('Dairy Queen', 20.5, '2026-12-06', 'FOOD_AND_DRINK__FAST_FOOD'))->flow_id)->toBe($dining->id)
        ->and(guessed(charge('Spotify', 24.99, '2026-12-20', 'ENTERTAINMENT__MUSIC_AND_AUDIO'))->flow_id)->toBe($spotify->id)
        ->and(guessed(charge('LPL Financial', 50, '2026-12-18', 'TRANSFER_OUT__INVESTMENT_AND_RETIREMENT_FUNDS'))->flow_id)->toBe($advisors->id)
        ->and(guessed(charge('Card Payment', 50, '2026-12-20', 'LOAN_PAYMENTS__CREDIT_CARD_PAYMENT'))->guessed_as)->toBe('transfer');
});

it('does not take a small subscription for every charge at its merchant', function () {
    $subscription = bill('WOT+', 9, 8, 'subscriptions');
    charge('Wargaming', 9, '2026-12-08', 'ENTERTAINMENT__VIDEO_GAMES', ['status' => 'approved', 'guessed_as' => 'expense', 'flow_id' => $subscription->id, 'reviewed_at' => now()]);

    expect(guessed(charge('Wargaming', 106.99, '2026-12-05', 'ENTERTAINMENT__VIDEO_GAMES'))->guessed_as)->toBeNull()
        ->and(guessed(charge('Wargaming', 9.99, '2026-12-20', 'ENTERTAINMENT__VIDEO_GAMES'))->flow_id)->toBe($subscription->id);
});

it('lets ignoring one check say nothing about the next', function () {
    $preaching = Flow::factory()->for($this->user)->income()->create(['name' => 'Preaching', 'amount' => 600, 'frequency' => 'once', 'schedule' => null, 'starts_on' => '2026-12-13', 'ends_on' => null]);
    $check = ['merchant_name' => null];
    charge('Deposit by Check', -600, '2026-12-01', 'TRANSFER_IN__DEPOSIT', [...$check, 'status' => 'ignored', 'guessed_as' => 'ignored', 'reviewed_at' => now()]);

    expect(guessed(charge('Deposit by Check', -600, '2026-12-18', 'TRANSFER_IN__DEPOSIT', $check))->flow_id)->toBe($preaching->id);
});
