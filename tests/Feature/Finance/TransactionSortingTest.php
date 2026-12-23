<?php

use Inertia\Testing\AssertableInertia as Assert;
use App\Models\Finance\Actual;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\Finance\TaxPayment;
use App\Models\Finance\TransactionMatch;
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

/**
 * @param  list<int>  $ids
 * @param  array<int, float>  $parts  Amounts by flow id.
 */
function splitBetween(array $ids, array $parts)
{
    return test()->actingAs(test()->user)->from(route('finance.transactions'))->post(route('finance.transactions.split'), [
        'ids' => $ids,
        'lines' => collect($parts)->map(fn (float $amount, int $flowId): array => ['flow_id' => $flowId, 'amount' => $amount])->values()->all(),
    ]);
}

function actualOf(Flow $flow, string $month = '2026-12-01'): ?float
{
    return Actual::query()->where('flow_id', $flow->id)->whereDate('month', $month)->value('amount');
}

it('splits one charge between expenses, each part joining its expense\'s actual, and takes it all back on undo', function () {
    $charge = charge('Belden Reserve', 1385.64, '2026-12-01', 'RENT_AND_UTILITIES__RENT');
    $other = charge('City Water', 10, '2026-12-05', 'RENT_AND_UTILITIES__WATER', ['status' => 'approved', 'guessed_as' => 'expense', 'flow_id' => $this->water->id]);

    splitBetween([$charge->id], [$this->rent->id => 1350, $this->water->id => 35.64])->assertSessionHasNoErrors();

    expect(actualOf($this->rent))->toBe(1350.0)
        ->and(actualOf($this->water))->toBe(45.64)
        ->and($charge->refresh())->status->toBe('approved')->flow_id->toBeNull();

    $this->put(route('finance.glance.actual', $this->rent), ['month' => '2026-12', 'amount' => 1300])->assertSessionHasErrors('amount');
    $this->get(route('finance.glance.month', ['year' => 2026, 'month' => 12]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('month_glance.expenses', fn ($rows): bool => collect($rows)->pluck('transaction_count', 'id')->only([$this->rent->id, $this->water->id])->all() === [$this->rent->id => 1, $this->water->id => 2]));

    $this->post(route('finance.transactions.review'), ['action' => 'undo', 'ids' => [$charge->id]])->assertSessionHasNoErrors();

    expect(actualOf($this->rent))->toBeNull()
        ->and(actualOf($this->water))->toBe(10.0)
        ->and($charge->refresh()->status)->toBe('unreviewed')
        ->and(TransactionMatch::query()->count())->toBe(0)
        ->and($other->refresh()->status)->toBe('approved');
});

it('refuses a split that does not add up, spans months or uses what is not the user\'s', function () {
    $charge = charge('Belden Reserve', 1385.64, '2026-12-01', 'RENT_AND_UTILITIES__RENT');
    $november = charge('Belden Reserve', 100, '2026-11-30', 'RENT_AND_UTILITIES__RENT');
    $deposit = charge('Refund', -20, '2026-12-01', 'RENT_AND_UTILITIES__RENT');
    $theirs = Flow::factory()->create();
    $theirCharge = BankTransaction::factory()->create(['amount' => 1385.64]);
    $parts = [$this->rent->id => 1350, $this->water->id => 35.64];

    splitBetween([$charge->id], [$this->rent->id => 1350, $this->water->id => 35])->assertSessionHasErrors('lines');
    splitBetween([$charge->id], [$this->rent->id => 1385.64])->assertSessionHasErrors('lines');
    splitBetween([$charge->id, $november->id], [$this->rent->id => 1450, $this->water->id => 35.64])->assertSessionHasErrors('ids');
    splitBetween([$deposit->id], $parts)->assertSessionHasErrors('ids');
    splitBetween([$charge->id], [$this->rent->id => 1350, $theirs->id => 35.64])->assertSessionHasErrors('lines.1.flow_id');
    splitBetween([$theirCharge->id], $parts)->assertSessionHasErrors('ids.0');

    expect(Actual::query()->count())->toBe(0)->and(TransactionMatch::query()->count())->toBe(0);
});

it('suggests splitting a bill that came to more, when the rest is about another bill nothing has paid', function () {
    $charge = guessed(charge('Belden Reserve', 1385.64, '2026-12-01', 'RENT_AND_UTILITIES__RENT'));
    $suggested = fn () => $this->actingAs($this->user)->get(route('finance.transactions'))->viewData('page')['props']['transactions'];

    expect($charge->flow_id)->toBe($this->rent->id)
        ->and(collect($suggested())->firstWhere('id', $charge->id)['split'])->toEqual([['flow_id' => $this->rent->id, 'amount' => 1350], ['flow_id' => $this->water->id, 'amount' => 35.64]]);

    // The water bill is not missing: it is waiting on the split.
    $this->item->update(['refreshed_at' => now()]);
    expect($this->get(route('finance.transactions'))->viewData('page')['props']['missing'])->toBe([]);

    charge('City Water', 35, '2026-12-02', 'RENT_AND_UTILITIES__WATER', ['guessed_as' => 'expense', 'flow_id' => $this->water->id]);

    expect(collect($suggested())->firstWhere('id', $charge->id)['split'])->toBeNull();
});

it('suggests the same split the next month, whatever the rest comes to', function () {
    $before = charge('Belden Reserve', 1385.64, '2026-12-01', 'RENT_AND_UTILITIES__RENT');
    splitBetween([$before->id], [$this->rent->id => 1350, $this->water->id => 35.64]);
    $this->travelTo('2027-01-03 09:00');
    $next = guessed(charge('Belden Reserve', 1412.1, '2027-01-02', 'RENT_AND_UTILITIES__RENT'));

    $this->get(route('finance.transactions'))->assertInertia(fn (Assert $page) => $page
        ->where('transactions.0.id', $next->id)
        ->where('transactions.0.split.1', ['flow_id' => $this->water->id, 'amount' => 62.1]));
});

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

it('never takes a charge for a bill by its amount alone, however exact', function (string $merchant, string $category, ?string $expected) {
    $flows = ['Groceries' => bill('Groceries', 600, null, 'food'), 'Eat Out' => bill('Eat Out', 400, null, 'dining'), 'Spotify' => bill('Spotify', 20.79, 6, 'subscriptions')];

    expect(guessed(charge($merchant, 20.79, '2026-12-06', $category))->flow_id)->toBe($expected === null ? null : $flows[$expected]->id);
})->with([
    'groceries' => ['Publix', 'FOOD_AND_DRINK__GROCERIES', 'Groceries'],
    'fast food' => ['Taco Bell', 'FOOD_AND_DRINK__FAST_FOOD', 'Eat Out'],
    'a category that says nothing' => ['Publix', 'GENERAL_MERCHANDISE__SUPERSTORES', null],
    'a category the bill fits' => ['PayPal', 'ENTERTAINMENT__MUSIC_AND_AUDIO', 'Spotify'],
]);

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

it('pairs a transfer\'s two sides, each side once and never within one account', function () {
    $savings = PlaidAccount::factory()->create(['plaid_item_id' => $this->item->id]);
    $transfer = fn (float $amount, string $on, PlaidAccount $account): BankTransaction => charge('Transfer', $amount, $on, 'TRANSFER_OUT__SAVINGS', ['plaid_account_id' => $account->id, 'guessed_as' => 'transfer']);
    $sent = $transfer(500, '2026-12-14', $this->account);
    $arrived = $transfer(-500, '2026-12-11', $savings);
    $second = $transfer(500, '2026-12-15', $this->account);
    $transfer(70, '2026-12-14', $this->account);
    $transfer(-70, '2026-12-14', $this->account);
    $transfer(80, '2026-12-01', $this->account);
    $transfer(-80, '2026-12-14', $savings);

    $rows = collect($this->actingAs($this->user)->get(route('finance.transactions'))->viewData('page')['props']['transactions']);

    expect($rows->whereNotNull('pair_id')->pluck('pair_id', 'id')->all())->toBe([$sent->id => $arrived->id])
        ->and($rows->firstWhere('id', $second->id)['pair_id'])->toBeNull();
});

it('counts on the menu only what can be approved now, a transfer between two accounts once', function () {
    $savings = PlaidAccount::factory()->create(['plaid_item_id' => $this->item->id]);
    charge('Publix', 80, '2026-12-21', 'FOOD_AND_DRINK__GROCERIES', ['is_pending' => true]);
    charge('Publix', 60, '2026-12-20', 'FOOD_AND_DRINK__GROCERIES');
    charge('Deposit', -190, '2026-12-16', 'TRANSFER_IN__DEPOSIT');
    charge('Transfer', 500, '2026-12-14', 'TRANSFER_OUT__SAVINGS', ['guessed_as' => 'transfer']);
    charge('Transfer', -500, '2026-12-14', 'TRANSFER_IN__SAVINGS', ['guessed_as' => 'transfer', 'plaid_account_id' => $savings->id]);
    charge('Gone', 5, '2026-12-14', 'FOOD_AND_DRINK__GROCERIES', ['removed_at' => now()]);

    $this->actingAs($this->user)->get(route('finance.transactions'))->assertInertia(fn (Assert $page) => $page->where('unreviewed_transactions', 3));
});

it('makes a one-time expense of a charge, on its card, and approves it', function () {
    $card = Holding::factory()->for($this->user)->create(['type' => 'credit_card']);
    $this->account->update(['holding_id' => $card->id]);
    $charge = charge('County Clerk', 90.75, '2026-12-18', 'GOVERNMENT_AND_NON_PROFIT__GOVERNMENT_DEPARTMENTS_AND_AGENCIES');
    $payload = ['name' => 'Car registration', 'category' => 'transport', 'is_essential' => true];

    $this->actingAs(User::factory()->create())->post(route('finance.transactions.expense', $charge), $payload)->assertNotFound();
    $this->actingAs($this->user)->post(route('finance.transactions.expense', $charge), [...$payload, 'category' => 'household'])->assertSessionHasErrors('category');
    $this->post(route('finance.transactions.expense', $charge), $payload)->assertSessionHasNoErrors();
    $this->post(route('finance.transactions.expense', $charge), $payload)->assertSessionHasErrors('name');

    $expense = Flow::query()->where('name', 'Car registration')->sole();

    expect($expense)->frequency->toBe('once')->amount->toBe(90.75)->card_id->toBe($card->id)->account_id->toBeNull()
        ->and($expense->starts_on->toDateString())->toBe('2026-12-18')
        ->and($charge->refresh())->status->toBe('approved')->flow_id->toBe($expense->id)
        ->and(actualOf($expense))->toBe(90.75);
});

it('knows a charge that is a recorded estimated tax payment, counts it as no expense, and asks again when the payment goes', function () {
    $charge = charge('Internal Revenue Service', 8000, '2026-12-21', 'GOVERNMENT_AND_NON_PROFIT__TAX_PAYMENT');
    expect(guessed($charge)->guessed_as)->toBeNull();

    $this->actingAs($this->user)->post(route('finance.tax-payments.store'), ['tax_year' => 2026, 'quarter' => 4, 'jurisdiction' => 'federal', 'paid_on' => '2026-12-21', 'amount' => 8000])->assertSessionHasNoErrors();
    $payment = TaxPayment::query()->sole();
    expect($charge->refresh())->guessed_as->toBe('tax_payment')->tax_payment_id->toBe($payment->id);

    // Another charge of the same amount is not the same payment.
    expect(guessed(charge('Internal Revenue Service', 8000, '2026-12-22', 'GOVERNMENT_AND_NON_PROFIT__TAX_PAYMENT'))->guessed_as)->toBeNull();

    $this->post(route('finance.transactions.review'), ['action' => 'approve', 'ids' => [$charge->id]])->assertSessionHas('success');
    expect($charge->refresh()->status)->toBe('tax_payment')->and(Actual::query()->count())->toBe(0);

    $this->delete(route('finance.tax-payments.destroy', $payment))->assertSessionHasNoErrors();
    expect($charge->refresh())->status->toBe('unreviewed')->tax_payment_id->toBeNull();
});
