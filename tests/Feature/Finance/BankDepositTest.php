<?php

use Inertia\Testing\AssertableInertia as Assert;
use App\Models\Finance\Actual;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\User;
use App\Services\Finance\TransactionGuesser;

beforeEach(function () {
    $this->travelTo('2026-10-25 09:00');

    $this->user = User::factory()->create();
    $this->account = PlaidAccount::factory()->create(['plaid_item_id' => PlaidItem::factory()->create(['user_id' => $this->user->id, 'created_at' => '2026-10-01'])->id]);
    // $3,000 a month on the 20th, $600 of it withheld: $2,400 reaches the bank.
    $this->salary = Flow::factory()->for($this->user)->income()->create(['name' => 'Salary', 'amount' => 3000, 'frequency' => 'monthly', 'schedule' => ['day' => 20], 'taxation' => 'w2']);
    PaycheckLine::factory()->on($this->salary, 'federal_withholding')->create(['basis' => 'per_paycheck', 'amount' => 600]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function deposit(array $attributes = []): BankTransaction
{
    return BankTransaction::factory()->create(['plaid_account_id' => test()->account->id, 'on' => '2026-10-20', 'name' => 'ACME PAYROLL', 'merchant_name' => null, 'category' => 'INCOME', 'category_detailed' => 'INCOME_WAGES', ...$attributes]);
}

it('guesses a paycheck deposit by its take-home, and wages Plaid names when one income could be them', function () {
    $paycheck = deposit(['amount' => -2400]);
    $wages = deposit(['amount' => -1100, 'name' => 'BONUS PAYROLL']);
    $interest = deposit(['amount' => -4.22, 'name' => 'INTRST PYMNT', 'category_detailed' => 'INCOME_INTEREST_EARNED']);

    app(TransactionGuesser::class)->guess($this->user, collect([$paycheck, $wages, $interest]));

    expect($paycheck->refresh())->flow_id->toBe($this->salary->id)->guessed_as->toBe('income')->guess_reason->toBe('Matches Salary, $2,400.00 on the 20th')
        ->and($wages->refresh())->flow_id->toBe($this->salary->id)->guess_reason->toBe('Plaid: Income wages')
        ->and($interest->refresh())->flow_id->toBeNull();
});

it('checks each deposit against what its income was expected to bring in, and confirming one records nothing', function () {
    $asExpected = deposit(['amount' => -2400, 'flow_id' => $this->salary->id, 'guessed_as' => 'income']);
    $short = deposit(['amount' => -2385.10, 'flow_id' => $this->salary->id, 'guessed_as' => 'income']);

    $this->actingAs($this->user)->get(route('finance.transactions', ['tab' => 'deposits']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('transactions.0.id', $short->id)
            ->where('transactions.0.expected', 2400)
            ->where('transactions.0.differs', true)
            ->where('transactions.1.id', $asExpected->id)
            ->where('transactions.1.differs', false)
            ->where('incomes.0.name', 'Salary'));

    $this->actingAs($this->user)->post(route('finance.transactions.review'), ['action' => 'approve', 'ids' => [$short->id]])->assertSessionHas('success');

    expect($short->refresh()->status)->toBe('approved')
        ->and(Actual::query()->exists())->toBeFalse();
});
