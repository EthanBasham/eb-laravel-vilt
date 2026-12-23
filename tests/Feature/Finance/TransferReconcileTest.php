<?php

use App\Models\Finance\Actual;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\BillSkip;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\User;
use App\Services\Finance\TransactionGuesser;

beforeEach(function () {
    $this->travelTo('2026-12-22 09:00');

    $this->user = User::factory()->create();
    $this->item = PlaidItem::factory()->create(['user_id' => $this->user->id, 'created_at' => '2026-12-01', 'refreshed_at' => now()]);
    $this->checking = heldAt('checking', 'Checking');
    $this->savings = heldAt('savings', 'Savings');
    $this->actingAs($this->user);
});

/** A holding matched to an account at the connected bank. */
function heldAt(string $type, string $name, array $holding = [], array $account = []): PlaidAccount
{
    $holding = Holding::factory()->for(test()->user)->create(['type' => $type, 'name' => $name, 'balance' => 1000, 'annual_rate' => 0, ...$holding]);

    return PlaidAccount::factory()->create(['plaid_item_id' => test()->item->id, 'holding_id' => $holding->id, 'name' => $name, ...$account]);
}

function moved(PlaidAccount $account, float $amount, string $on, string $category = 'TRANSFER_OUT', array $attributes = []): BankTransaction
{
    return BankTransaction::factory()->create(['plaid_account_id' => $account->id, 'name' => 'Move', 'merchant_name' => null, 'amount' => $amount, 'on' => $on, 'category' => $category, 'category_detailed' => "{$category}_ACCOUNT_TRANSFER", ...$attributes]);
}

function guessAll(): void
{
    app(TransactionGuesser::class)->guess(test()->user, BankTransaction::query()->with('account')->get());
}

/** A mortgage of $1,000 a month, due on the first and paid from checking. */
function mortgage(array $attributes = []): Holding
{
    return Holding::factory()->liability()->for(test()->user)->create(['name' => 'House Loan', 'balance' => 100000, 'annual_rate' => 6, 'monthly_contribution' => 1000, 'payment_day' => 1, 'payment_account_id' => test()->checking->holding_id, ...$attributes]);
}

function loanPaid(float $amount, string $on, array $attributes = []): BankTransaction
{
    return moved(test()->checking, $amount, $on, 'LOAN_PAYMENTS', ['name' => 'Servicer', 'category_detailed' => 'LOAN_PAYMENTS_MORTGAGE_PAYMENT', ...$attributes]);
}

function glance(int $month = 12): array
{
    return test()->get(route('finance.glance.month', ['year' => 2026, 'month' => $month]))->inertiaProps();
}

function loanRow(Holding $loan, int $month = 12): array
{
    return collect(glance($month)['month_glance']['expenses'])->firstWhere('id', "loan-{$loan->id}");
}

function transactionsPage(string $tab = 'review'): array
{
    return test()->get(route('finance.transactions', ['tab' => $tab]))->inertiaProps();
}

/** Sets each account's balance as of the end of November. */
function startedAt(array $balances): void
{
    $update = BalanceUpdate::factory()->for(test()->user)->create(['taken_at' => '2026-11-30 23:59:59']);

    foreach ($balances as $holdingId => $balance) {
        $update->lines()->create(['holding_id' => $holdingId, 'name' => 'Account', 'side' => 'asset', 'balance' => $balance, 'is_changed' => true]);
    }
}

function reconciled(int $holdingId, array $query = []): array
{
    return collect(test()->get(route('finance.reconcile', $query))->assertOk()->inertiaProps('accounts'))->firstWhere('id', $holdingId);
}

it('gives each side of a transfer the other\'s account, and leaves money from outside to place as a deposit', function () {
    $out = moved($this->checking, 500, '2026-12-10');
    $in = moved($this->savings, -500, '2026-12-11', 'TRANSFER_IN');
    $outside = moved($this->checking, -190.76, '2026-12-16', 'TRANSFER_IN');
    guessAll();

    expect($out->refresh())->guessed_as->toBe('transfer')->counter_holding_id->toBe($this->savings->holding_id)
        ->and($in->refresh())->guessed_as->toBe('transfer')->counter_holding_id->toBe($this->checking->holding_id)
        ->and($outside->refresh())->guessed_as->toBeNull()->counter_holding_id->toBeNull()
        ->and(transactionsPage('deposits')['transactions'])->toHaveCount(1);
});

it('tells where one-sided transfers went: cash, a named institution, or nowhere it knows', function () {
    $cash = Holding::factory()->for($this->user)->create(['type' => 'cash', 'name' => 'Wallet']);
    $ira = Holding::factory()->for($this->user)->create(['type' => 'brokerage', 'name' => 'Investing', 'institution' => 'Fidelity']);
    $withdrawal = moved($this->checking, 300, '2026-12-01', attributes: ['category_detailed' => 'TRANSFER_OUT_WITHDRAWAL']);
    $fidelity = moved($this->checking, 80, '2026-12-17', attributes: ['name' => 'Fidelity', 'merchant_name' => 'Fidelity']);
    $unknown = moved($this->checking, 70, '2026-12-17', attributes: ['name' => 'Someone', 'merchant_name' => 'Someone']);
    guessAll();

    expect($withdrawal->refresh()->counter_holding_id)->toBe($cash->id)
        ->and($fidelity->refresh()->counter_holding_id)->toBe($ira->id)
        ->and($unknown->refresh()->counter_holding_id)->toBeNull()
        ->and(collect(transactionsPage()['transactions'])->where('needs_end', true)->pluck('id')->all())->toBe([$unknown->id]);
});

it('records where the user says a transfer went, and remembers it for the merchant', function () {
    $first = moved($this->checking, 70, '2026-12-10', attributes: ['name' => 'Broker', 'merchant_name' => 'Broker']);
    $next = moved($this->checking, 90, '2026-12-17', attributes: ['name' => 'Broker', 'merchant_name' => 'Broker']);
    guessAll();

    $this->post(route('finance.transactions.review'), ['action' => 'transfer', 'ids' => [$first->id], 'holding_id' => $this->savings->holding_id])->assertSessionHasNoErrors();

    expect($first->refresh())->status->toBe('transfer')->counter_holding_id->toBe($this->savings->holding_id)
        ->and($next->refresh())->status->toBe('unreviewed')->counter_holding_id->toBe($this->savings->holding_id);

    // Said to be nowhere tracked, it is not worked out again.
    $this->post(route('finance.transactions.review'), ['action' => 'transfer', 'ids' => [$first->id], 'holding_id' => null])->assertSessionHasNoErrors();

    expect($first->refresh()->counter_holding_id)->toBeNull();
});

it('refuses a transfer to its own account, to another user\'s, or an account for anything but a transfer', function () {
    $transfer = moved($this->checking, 70, '2026-12-10');
    $review = fn (array $data) => $this->post(route('finance.transactions.review'), ['action' => 'transfer', 'ids' => [$transfer->id], ...$data]);

    $review(['holding_id' => $this->checking->holding_id])->assertSessionHasErrors('holding_id');
    $review(['holding_id' => Holding::factory()->create()->id])->assertSessionHasErrors('holding_id');
    $review(['action' => 'ignore', 'holding_id' => $this->savings->holding_id])->assertSessionHasErrors('holding_id');

    expect($transfer->refresh()->status)->toBe('unreviewed');
});

it('counts a loan payment once the bank shows it, apart until confirmed', function () {
    $loan = mortgage();
    Actual::record(Flow::factory()->for($this->user)->create(['name' => 'Groceries', 'amount' => 500, 'frequency' => 'monthly']), now()->startOfMonth(), 450);

    expect(loanRow($loan))->toMatchArray(['planned' => 1000.0, 'actual' => null, 'unreviewed' => null, 'variance' => null, 'is_checked' => true])
        ->and(glance()['year_glance']['months'][11])->toMatchArray(['actual_expenses' => 450.0, 'unreviewed_expenses' => null]);

    $payment = loanPaid(1050, '2026-12-02');
    guessAll();

    expect($payment->refresh()->counter_holding_id)->toBe($loan->id)
        ->and(loanRow($loan))->toMatchArray(['actual' => null, 'unreviewed' => 1050.0, 'variance' => -50.0])
        ->and(glance()['year_glance']['months'][11])->toMatchArray(['actual_expenses' => 1500.0, 'unreviewed_expenses' => 1050.0])
        ->and(transactionsPage()['transactions'][0]['loan'])->toEqual(['id' => $loan->id, 'name' => 'House Loan', 'planned' => 1000.0]);

    $this->post(route('finance.transactions.review'), ['action' => 'transfer', 'ids' => [$payment->id]])->assertSessionHasNoErrors();

    expect(loanRow($loan))->toMatchArray(['actual' => 1050.0, 'unreviewed' => null, 'variance' => -50.0])
        ->and(glance()['month_glance']['totals']['actual_expenses'])->toEqual(1500);
});

it('sees a pending loan payment, but counts its amount only once it posts', function () {
    $loan = mortgage();
    loanPaid(1000, '2026-12-02', ['is_pending' => true]);
    guessAll();

    expect(loanRow($loan))->toMatchArray(['actual' => null, 'unreviewed' => null, 'variance' => null, 'transaction_count' => 1])
        ->and(glance()['year_glance']['months'][11]['unreviewed_expenses'])->toBeNull();
});

it('counts a payment seen from both its accounts once', function () {
    $loan = mortgage();
    $account = PlaidAccount::factory()->create(['plaid_item_id' => $this->item->id, 'holding_id' => $loan->id, 'type' => 'loan', 'subtype' => 'mortgage']);
    loanPaid(1000, '2026-12-01');
    moved($account, -1000, '2026-12-01', 'LOAN_PAYMENTS');
    guessAll();

    expect(loanRow($loan))->toMatchArray(['unreviewed' => 1000.0, 'transaction_count' => 1, 'variance' => 0.0]);
});

it('counts a loan payment made days early in the month it was due', function () {
    $loan = mortgage();
    loanPaid(1000, '2026-12-01');
    loanPaid(1000, '2026-12-30');
    guessAll();

    expect(loanRow($loan))->toMatchArray(['unreviewed' => 1000.0, 'transaction_count' => 1]);
});

it('still takes a loan as paid as planned before transactions came in, or when its bank is not connected', function () {
    $loan = mortgage();
    $elsewhere = mortgage(['name' => 'Car Loan', 'payment_account_id' => null]);
    $groceries = Flow::factory()->for($this->user)->create(['name' => 'Groceries', 'amount' => 500, 'frequency' => 'monthly']);
    Actual::record($groceries, now()->startOfMonth()->subMonth(), 450);
    Actual::record($groceries, now()->startOfMonth(), 450);

    expect(loanRow($loan, 11))->toMatchArray(['actual' => 1000.0, 'variance' => 0.0, 'is_checked' => false])
        ->and(loanRow($elsewhere))->toMatchArray(['actual' => 1000.0, 'is_checked' => false])
        ->and(loanRow($loan))->toMatchArray(['actual' => null, 'is_checked' => true]);
});

it('lists a loan payment that was due and never came, until told not to look', function () {
    $loan = mortgage();

    expect(transactionsPage()['missing'])->toEqual([['flow_id' => null, 'holding_id' => $loan->id, 'name' => 'House Loan payment', 'on' => '2026-12-01', 'amount' => 1000.0]]);

    $this->post(route('finance.bill-skips.store'), ['holding_id' => $loan->id, 'month' => '2026-12'])->assertSessionHasNoErrors();

    expect(BillSkip::query()->sole())->flow_id->toBeNull()->holding_id->toBe($loan->id)
        ->and(transactionsPage()['missing'])->toBe([]);
});

it('refuses to skip another user\'s loan, or neither a bill nor a loan', function () {
    $this->post(route('finance.bill-skips.store'), ['holding_id' => Holding::factory()->liability()->create()->id, 'month' => null])->assertSessionHasErrors('holding_id');
    $this->post(route('finance.bill-skips.store'), ['month' => null])->assertSessionHasErrors('flow_id');

    expect(BillSkip::query()->count())->toBe(0);
});

it('adds an account up from its last balance and what posted since', function () {
    startedAt([$this->checking->holding_id => 1000, $this->savings->holding_id => 200]);
    $this->checking->update(['current_balance' => 1250]);
    $this->savings->update(['current_balance' => 190]);
    moved($this->checking, -400, '2026-12-05', 'INCOME');
    moved($this->checking, 150, '2026-12-06', 'FOOD_AND_DRINK');
    // In November's balance already.
    moved($this->checking, 99, '2026-11-29', 'FOOD_AND_DRINK');

    expect(reconciled($this->checking->holding_id))->toMatchArray(['expected' => 1250, 'difference' => 0, 'state' => 'reconciled', 'unreviewed' => 2])
        ->and(reconciled($this->savings->holding_id))->toMatchArray(['expected' => 200, 'difference' => -10, 'state' => 'off']);

    $this->get(route('finance.reconcile'))->assertInertia(fn ($page) => $page->component('Reconcile', false)->where('reconciled', 1)->where('checkable', 2));
});

it('takes interest and escrow out of a loan\'s payments, and what is pending as the bank does', function () {
    $loan = mortgage();
    $account = PlaidAccount::factory()->create(['plaid_item_id' => $this->item->id, 'holding_id' => $loan->id, 'type' => 'loan', 'subtype' => 'mortgage', 'current_balance' => 99500]);
    $card = heldAt('credit_card', 'Card', ['side' => 'liability'], ['type' => 'credit', 'subtype' => 'credit card', 'current_balance' => 60]);
    startedAt([$loan->id => 100000, $card->holding_id => 0]);
    moved($account, -1000, '2026-12-01', 'LOAN_PAYMENTS');
    moved($card, 40, '2026-12-10', 'FOOD_AND_DRINK');
    moved($card, 20, '2026-12-21', 'FOOD_AND_DRINK', ['is_pending' => true]);

    // A month's interest at 6% on $100,000 is $500.
    expect(reconciled($loan->id))->toMatchArray(['expected' => 99500, 'state' => 'reconciled'])
        ->and(reconciled($card->holding_id))->toMatchArray(['expected' => 60, 'state' => 'reconciled']);

    $card->update(['current_balance' => 40]);
    expect(reconciled($card->holding_id))->toMatchArray(['expected' => 40, 'state' => 'reconciled']);
});

it('shows an investment account\'s transfers, and the rest as its change in value', function () {
    $ira = heldAt('brokerage', 'Investing', ['institution' => 'Fidelity'], ['type' => 'investment', 'subtype' => 'brokerage', 'current_balance' => 1090]);
    startedAt([$ira->holding_id => 1000]);
    moved($this->checking, 80, '2026-12-17', attributes: ['name' => 'Fidelity', 'merchant_name' => 'Fidelity']);
    guessAll();

    expect(reconciled($ira->holding_id))->toMatchArray(['lines' => [['label' => 'Transferred in', 'amount' => 80]], 'expected' => 1080, 'difference' => 10, 'state' => 'value']);
});

it('has nothing to check with no balance to start from, and never shows another user\'s accounts', function () {
    expect(reconciled($this->checking->holding_id))->toMatchArray(['start' => null, 'difference' => null, 'state' => 'unknown']);

    $this->actingAs(User::factory()->create());
    expect($this->get(route('finance.reconcile'))->inertiaProps('accounts'))->toBe([]);
});

it('refuses a month to come', function () {
    $this->get(route('finance.reconcile', ['month' => '2027-01']))->assertSessionHasErrors('month');
});
