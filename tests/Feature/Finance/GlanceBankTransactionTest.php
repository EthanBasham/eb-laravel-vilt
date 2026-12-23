<?php

use Inertia\Testing\AssertableInertia as Assert;
use App\Models\Finance\Actual;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-10-15 09:00');

    $this->user = User::factory()->create();
    $this->account = PlaidAccount::factory()->create(['plaid_item_id' => PlaidItem::factory()->create(['user_id' => $this->user->id])->id]);
    $this->groceries = Flow::factory()->for($this->user)->create(['name' => 'Groceries', 'category' => 'food', 'amount' => 600]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function glanceCharge(array $attributes = []): BankTransaction
{
    return BankTransaction::factory()->create(['plaid_account_id' => test()->account->id, 'on' => '2026-10-07', ...$attributes]);
}

it('counts unreviewed charges beside the approved ones, and charges not placed yet in a row of their own', function () {
    glanceCharge(['amount' => 50, 'status' => 'approved', 'flow_id' => $this->groceries->id, 'guessed_as' => 'expense']);
    Actual::record($this->groceries, now()->startOfMonth(), 50);
    glanceCharge(['amount' => 30, 'flow_id' => $this->groceries->id, 'guessed_as' => 'expense']);
    glanceCharge(['amount' => 12.5]);
    // Not spending: a deposit, a transfer, an ignored charge, one withdrawn by the bank, and last month's.
    glanceCharge(['amount' => -2400]);
    glanceCharge(['amount' => 25, 'guessed_as' => 'transfer']);
    glanceCharge(['amount' => 9, 'status' => 'ignored']);
    glanceCharge(['amount' => 7, 'status' => 'approved', 'flow_id' => $this->groceries->id, 'guessed_as' => 'expense', 'removed_at' => now()]);
    glanceCharge(['amount' => 40, 'on' => '2026-09-30', 'flow_id' => $this->groceries->id, 'guessed_as' => 'expense']);

    $this->actingAs($this->user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('month_glance.expenses.0.name', 'Groceries')
            ->where('month_glance.expenses.0.actual', 50)
            ->where('month_glance.expenses.0.unreviewed', 30)
            ->where('month_glance.expenses.0.transaction_count', 1)
            ->where('month_glance.expenses.0.variance', 520)
            ->where('month_glance.expenses.1.id', 'unassigned')
            ->where('month_glance.expenses.1.unreviewed', 12.5)
            ->where('month_glance.expenses.1.variance', -12.5)
            ->where('month_glance.totals.unreviewed_expenses', 42.5)
            ->where('year_glance.months.9.actual_expenses', 92.5)
            ->where('year_glance.months.9.unreviewed_expenses', 42.5)
            ->where('year_glance.months.8.actual_expenses', 40)
            ->where('year_glance.summary.unreviewed_expenses', 82.5));
});

it('leaves pending charges out until they post', function () {
    $placed = glanceCharge(['amount' => 30, 'flow_id' => $this->groceries->id, 'guessed_as' => 'expense', 'is_pending' => true]);
    glanceCharge(['amount' => 12.5, 'is_pending' => true]);
    $glance = fn () => $this->actingAs($this->user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]));

    $glance()->assertInertia(fn (Assert $page) => $page
        ->has('month_glance.expenses', 1)
        ->where('month_glance.expenses.0.unreviewed', null)
        ->where('month_glance.expenses.0.variance', null)
        ->where('month_glance.totals.unreviewed_expenses', null)
        ->where('year_glance.months.9.unreviewed_expenses', null)
        ->where('year_glance.summary.unreviewed_expenses', null));

    $placed->update(['is_pending' => false]);

    $glance()->assertInertia(fn (Assert $page) => $page
        ->where('month_glance.expenses.0.unreviewed', 30)
        ->where('year_glance.months.9.unreviewed_expenses', 30));
});

it('takes a month made of approved transactions from them alone, while a month without can still be typed', function () {
    glanceCharge(['amount' => 50, 'status' => 'approved', 'flow_id' => $this->groceries->id, 'guessed_as' => 'expense']);

    $this->actingAs($this->user)->put(route('finance.glance.actual', $this->groceries), ['month' => '2026-10', 'amount' => 500])
        ->assertSessionHasErrors(['amount' => "This month's figure is the total of its approved bank transactions: change them on Transactions."]);
    $this->actingAs($this->user)->put(route('finance.glance.actual', $this->groceries), ['month' => '2026-09', 'amount' => 500])
        ->assertSessionHasNoErrors();

    expect(Actual::query()->whereDate('month', '2026-09-01')->value('amount'))->toBe(500.0);
});
