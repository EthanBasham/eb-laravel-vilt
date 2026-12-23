<?php

use Inertia\Testing\AssertableInertia as Assert;
use App\Models\Finance\Actual;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-10-15 09:00');

    $this->user = User::factory()->create();
    $item = PlaidItem::factory()->create(['user_id' => $this->user->id, 'institution_name' => 'Chase', 'created_at' => '2026-10-01']);
    $this->account = PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'name' => 'Checking', 'mask' => '0000']);
    $this->groceries = Flow::factory()->for($this->user)->create(['name' => 'Groceries', 'category' => 'food', 'amount' => 600, 'is_essential' => true]);
    $this->dining = Flow::factory()->for($this->user)->create(['name' => 'Eat out', 'category' => 'dining', 'amount' => 300, 'is_essential' => false]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function bankTransaction(array $attributes = []): BankTransaction
{
    return BankTransaction::factory()->create(['plaid_account_id' => test()->account->id, ...$attributes]);
}

function review(string $action, array $ids, ?int $flowId = null)
{
    return test()->actingAs(test()->user)->from(route('finance.transactions'))
        ->post(route('finance.transactions.review'), ['action' => $action, 'ids' => $ids, 'flow_id' => $flowId]);
}

it('lists the transactions to review with their guesses, what they can go against and how many each tab holds', function () {
    bankTransaction(['name' => "TRADER JOE'S", 'merchant_name' => "Trader Joe's", 'amount' => 86.2, 'on' => '2026-10-07', 'flow_id' => $this->groceries->id, 'guessed_as' => 'expense', 'guess_reason' => 'Plaid: Groceries']);
    bankTransaction(['amount' => -2400, 'name' => 'ACME PAYROLL', 'merchant_name' => null]);
    bankTransaction(['status' => 'transfer', 'guessed_as' => 'transfer']);
    bankTransaction(['on' => '2026-09-30', 'amount' => 5]);

    $this->actingAs($this->user)->get(route('finance.transactions', ['month' => '2026-10']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Transactions')
            ->where('counts', ['review' => 2, 'deposits' => 1, 'approved' => 0, 'other' => 1])
            ->has('transactions', 1)
            ->where('transactions.0.merchant', "Trader Joe's")
            ->where('transactions.0.account_id', $this->account->id)
            ->where('transactions.0.account', 'Chase Checking ••0000')
            ->where('transactions.0.flow_name', 'Groceries')
            ->where('transactions.0.guess_reason', 'Plaid: Groceries')
            ->where('expenses', [
                ['id' => $this->dining->id, 'name' => 'Eat out', 'category_label' => 'Dining', 'is_essential' => false],
                ['id' => $this->groceries->id, 'name' => 'Groceries', 'category_label' => 'Food', 'is_essential' => true],
            ])
            ->where('review_from', '2026-10-01'));
});

it('names a transaction\'s account as the fleet does once it is matched', function (array $holding) {
    $this->account->update(['holding_id' => Holding::factory()->for($this->user)->create($holding)->id]);
    bankTransaction(['amount' => 5, 'on' => '2026-10-07']);

    $this->actingAs($this->user)->get(route('finance.transactions'))
        ->assertInertia(fn (Assert $page) => $page->where('transactions.0.account', $holding['name']));
})->with([
    'an asset' => [['name' => 'Everyday money', 'type' => 'checking']],
    'a liability' => [['name' => 'Travel card', 'type' => 'credit_card']],
]);

it('approves a charge as guessed into its expense actual, replacing a typed figure, and re-guesses the merchant elsewhere', function () {
    Actual::record($this->groceries, now()->startOfMonth(), 400);
    bankTransaction(['amount' => 50, 'on' => '2026-10-02', 'status' => 'approved', 'flow_id' => $this->groceries->id, 'guessed_as' => 'expense']);
    $charge = bankTransaction(['name' => 'KROGER #12', 'merchant_name' => null, 'amount' => 86.2, 'on' => '2026-10-07', 'flow_id' => $this->groceries->id, 'guessed_as' => 'expense']);
    $later = bankTransaction(['name' => 'KROGER #40', 'merchant_name' => null, 'amount' => 20]);
    $placed = bankTransaction(['name' => 'KROGER #40', 'merchant_name' => null, 'amount' => 30, 'flow_id' => $this->dining->id, 'guessed_as' => 'expense', 'is_user_choice' => true]);

    review('approve', [$charge->id])->assertRedirect(route('finance.transactions'))->assertSessionHas('success', '1 transaction approved.');

    expect($charge->refresh())->status->toBe('approved')->reviewed_at->not->toBeNull()
        ->and(Actual::query()->where('flow_id', $this->groceries->id)->value('amount'))->toBe(136.2)
        ->and($later->refresh())->flow_id->toBe($this->groceries->id)->guess_reason->toBe('You approved KROGER #12 as Groceries before')
        ->and($placed->refresh()->flow_id)->toBe($this->dining->id);
});

it('moves a charge to another expense, taking it out of the month it counted in', function () {
    $charge = bankTransaction(['amount' => 40, 'status' => 'approved', 'flow_id' => $this->groceries->id, 'guessed_as' => 'expense']);
    Actual::record($this->groceries, now()->startOfMonth(), 40);

    review('undo', [$charge->id])->assertSessionHas('success', '1 transaction back up for review.');

    expect(Actual::query()->where('flow_id', $this->groceries->id)->exists())->toBeFalse()
        ->and($charge->refresh()->status)->toBe('unreviewed');

    review('approve', [$charge->id], $this->dining->id);

    expect($charge->refresh())->status->toBe('approved')->flow_id->toBe($this->dining->id)->is_user_choice->toBeTrue()
        ->and(Actual::query()->where('flow_id', $this->dining->id)->value('amount'))->toBe(40.0);
});

it('keeps the choice for a pending charge without approving it', function () {
    $pending = bankTransaction(['is_pending' => true]);

    review('approve', [$pending->id], $this->dining->id);

    expect($pending->refresh())->status->toBe('unreviewed')->flow_id->toBe($this->dining->id)->is_user_choice->toBeTrue()
        ->and(Actual::query()->exists())->toBeFalse();
});

it('marks transfers and ignores, counting them nowhere, and says when nothing could be approved', function () {
    $payment = bankTransaction(['name' => 'CARD PAYMENT', 'merchant_name' => null, 'status' => 'approved', 'flow_id' => $this->groceries->id, 'guessed_as' => 'expense']);
    Actual::record($this->groceries, now()->startOfMonth(), 12.5);
    $unknown = bankTransaction();

    review('transfer', [$payment->id])->assertSessionHas('success', '1 transaction marked as transfers.');
    review('approve', [$unknown->id])->assertSessionHas('error', 'Pick what it was for first.');

    expect($payment->refresh())->status->toBe('transfer')->flow_id->toBeNull()
        ->and(Actual::query()->exists())->toBeFalse()
        ->and($unknown->refresh()->status)->toBe('unreviewed');
});

it('refuses another user\'s transaction, a household expense with items, an income for a charge, and an expense with a transfer', function () {
    $theirs = BankTransaction::factory()->create();
    $mine = bankTransaction();
    $household = Flow::factory()->for($this->user)->create(['name' => 'Household', 'category' => 'household']);
    Flow::factory()->for($this->user)->create(['parent_id' => $household->id]);
    $salary = Flow::factory()->for($this->user)->income()->create(['name' => 'Salary']);

    review('approve', [$theirs->id])->assertSessionHasErrors(['ids.0' => 'A transaction on this page is no longer there. Reload the page and try again.']);
    review('approve', [$mine->id], $household->id)->assertSessionHasErrors(['flow_id' => 'Household is made up of its items: pick one of them.']);
    review('approve', [$mine->id], $salary->id)->assertSessionHasErrors(['flow_id' => "Money going out can't be put against an income like Salary."]);
    review('transfer', [$mine->id], $this->groceries->id)->assertSessionHasErrors('flow_id');

    expect($mine->refresh()->status)->toBe('unreviewed')->and($theirs->refresh()->status)->toBe('unreviewed');
});

it('counts what is left to review on the side menu, and keeps the guest out', function () {
    bankTransaction();
    bankTransaction(['status' => 'ignored']);

    $this->actingAs($this->user)->get(route('finance.transactions'))
        ->assertInertia(fn (Assert $page) => $page->where('unreviewed_transactions', 1));

    $guest = User::factory()->create(['email' => config('guest.username')]);
    $this->actingAs($guest)->get(route('finance.transactions'))->assertForbidden();
    $this->actingAs($guest)->post(route('finance.transactions.review'), ['action' => 'ignore', 'ids' => [1]])->assertForbidden();
});
