<?php

use Inertia\Testing\AssertableInertia as Assert;
use App\Models\Finance\Actual;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\BillSkip;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\Finance\TaxPayment;
use App\Models\User;
use App\Services\Finance\TransactionGuesser;
use App\Services\Finance\TransactionReview;

beforeEach(function () {
    $this->travelTo('2026-12-22 09:00');

    $this->user = User::factory()->create();
    $this->item = PlaidItem::factory()->create(['user_id' => $this->user->id, 'created_at' => '2026-12-01', 'refreshed_at' => now()]);
    $this->account = PlaidAccount::factory()->create(['plaid_item_id' => $this->item->id]);
    $this->insurance = fixedBill('Car Insurance', 98, 2);
    $this->actingAs($this->user);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function fixedBill(string $name, float $amount, int $day, array $attributes = []): Flow
{
    return Flow::factory()->for(test()->user)->create(['name' => $name, 'amount' => $amount, 'category' => 'insurance', 'frequency' => 'monthly', 'schedule' => ['day' => $day], 'annual_growth_rate' => 0, 'starts_on' => null, 'ends_on' => null, 'is_exact' => true, 'exact_from' => '2026-10-01', ...$attributes]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function billCharge(float $amount, string $on, array $attributes = []): BankTransaction
{
    return BankTransaction::factory()->create(['plaid_account_id' => test()->account->id, 'name' => 'Farmers Mutual', 'merchant_name' => 'Farmers Mutual', 'amount' => $amount, 'on' => $on, ...$attributes]);
}

function recorded(Flow $flow, string $month): ?float
{
    return Actual::query()->where('flow_id', $flow->id)->whereDate('month', $month)->value('amount');
}

function pageProps(string $tab = 'review'): array
{
    return test()->get(route('finance.transactions', ['tab' => $tab]))->viewData('page')['props'];
}

it('records a price change from a charge as the next term of the expense, and approves the charge against it', function () {
    $this->insurance->recordExactActuals(null);
    $charge = billCharge(78.33, '2026-12-02');
    $later = billCharge(5, '2026-12-20', ['status' => 'approved', 'guessed_as' => 'expense', 'flow_id' => $this->insurance->id, 'reviewed_at' => now()]);

    $this->post(route('finance.transactions.price', $charge), ['flow_id' => $this->insurance->id])->assertSessionHasNoErrors();

    $term = Flow::query()->where('series_id', $this->insurance->id)->sole();

    expect($term)->amount->toBe(78.33)->is_exact->toBeTrue()->schedule->toBe(['day' => 2])
        ->and($term->starts_on->toDateString())->toBe('2026-12-02')
        ->and($this->insurance->refresh()->ends_on->toDateString())->toBe('2026-12-01')
        ->and($charge->refresh())->status->toBe('approved')->flow_id->toBe($term->id)
        ->and($later->refresh()->flow_id)->toBe($term->id)
        ->and(recorded($term, '2026-12-01'))->toBe(83.33)
        ->and(recorded($this->insurance, '2026-12-01'))->toBeNull()
        ->and(recorded($this->insurance, '2026-11-01'))->toBe(98.0);
});

it('corrects the price of a term that only started with the charge', function () {
    $new = fixedBill('Streaming', 15, 5, ['starts_on' => '2026-12-05', 'exact_from' => '2026-12-01']);

    $this->post(route('finance.transactions.price', billCharge(17.5, '2026-12-05')), ['flow_id' => $new->id])->assertSessionHasNoErrors();

    expect($new->refresh()->amount)->toBe(17.5)->and($new->terms())->toHaveCount(1)->and(recorded($new, '2026-12-01'))->toBe(17.5);
});

it('refuses a price from a charge that shows none, or for an expense whose price is not its latest term\'s own', function () {
    $budget = Flow::factory()->for($this->user)->create(['name' => 'Groceries', 'amount' => 400, 'frequency' => 'monthly', 'schedule' => null]);
    $ended = fixedBill('Old plan', 20, 2, ['ends_on' => '2026-12-10']);
    fixedBill('Old plan', 25, 2, ['starts_on' => '2026-12-11', 'series_id' => $ended->id]);
    $theirs = Flow::factory()->create();
    $charge = billCharge(78.33, '2026-12-02');
    $record = fn (BankTransaction $charge, Flow $flow) => $this->post(route('finance.transactions.price', $charge), ['flow_id' => $flow->id]);

    $record(billCharge(98, '2026-12-02'), $this->insurance)->assertSessionHasErrors('flow_id');
    $record($charge, $budget)->assertSessionHasErrors('flow_id');
    $record($charge, $ended)->assertSessionHasErrors('flow_id');
    $record($charge, $theirs)->assertSessionHasErrors('flow_id');
    $record(billCharge(78.33, '2026-12-02', ['is_pending' => true]), $this->insurance)->assertSessionHasErrors('flow_id');
    $record(BankTransaction::factory()->create(), $this->insurance)->assertNotFound();

    expect($charge->refresh()->status)->toBe('unreviewed')->and($this->insurance->refresh()->ends_on)->toBeNull();
});

it('moves approved charges with their actuals to a new term recorded on the expense\'s own page', function () {
    $charge = billCharge(98, '2026-12-10', ['status' => 'approved', 'guessed_as' => 'expense', 'flow_id' => $this->insurance->id, 'reviewed_at' => now()]);
    $term = $this->insurance->continueWith([...$this->insurance->only(['direction', 'category', 'name', 'frequency', 'schedule']), 'amount' => 110, 'starts_on' => '2026-12-05'], null, null);

    app(TransactionReview::class)->followTerm($this->user, $this->insurance, $term);

    expect($charge->refresh()->flow_id)->toBe($term->id)->and(recorded($term, '2026-12-01'))->toBe(98.0);
});

it('gives the page what each bill was due, with the charges its month already counts', function () {
    billCharge(78.33, '2026-12-02', ['guessed_as' => 'expense', 'flow_id' => $this->insurance->id]);
    $bill = pageProps()['bills']->{$this->insurance->id};

    expect($bill)->is_exact->toBeTrue()->can_change->toBeTrue()
        ->and(collect($bill['landings'])->firstWhere('on', '2026-12-02'))->toEqual(['on' => '2026-12-02', 'amount' => 98, 'charges' => 1])
        ->and(collect($bill['landings'])->pluck('on')->all())->toBe(['2026-11-02', '2026-12-02', '2027-01-02']);
});

it('counts a charge in the month chosen for it, on every page, and back again', function () {
    $this->travelTo('2027-01-04 09:00');
    $rent = fixedBill('Rent', 1350, 1, ['is_exact' => false, 'exact_from' => null]);
    $december = billCharge(1350, '2026-12-01', ['status' => 'approved', 'guessed_as' => 'expense', 'flow_id' => $rent->id]);
    $charge = billCharge(1350, '2026-12-31', ['status' => 'approved', 'guessed_as' => 'expense', 'flow_id' => $rent->id]);
    app(TransactionReview::class)->rewrite($rent->id, $december->month);
    $open = billCharge(40, '2026-12-31');
    expect(recorded($rent, '2026-12-01'))->toBe(2700.0);

    $this->put(route('finance.transactions.month', $charge), ['month' => '2027-01'])->assertSessionHasNoErrors();
    $this->put(route('finance.transactions.month', $open), ['month' => '2027-01'])->assertSessionHasNoErrors();

    expect(recorded($rent, '2026-12-01'))->toBe(1350.0)->and(recorded($rent, '2027-01-01'))->toBe(1350.0);
    $this->get(route('finance.glance.month', ['year' => 2027, 'month' => 1]))->assertInertia(fn (Assert $page) => $page
        ->where('month_glance.totals.unreviewed_expenses', 40)
        ->where('year_glance.months.0.unreviewed_expenses', 40));
    $this->put(route('finance.glance.actual', $rent), ['month' => '2027-01', 'amount' => 1])->assertSessionHasErrors('amount');

    $this->put(route('finance.transactions.month', $charge), ['month' => '2026-12']);
    expect($charge->refresh()->counts_in)->toBeNull()->and(recorded($rent, '2026-12-01'))->toBe(2700.0)->and(recorded($rent, '2027-01-01'))->toBeNull();

    $this->put(route('finance.transactions.month', $charge), ['month' => '2027-02'])->assertSessionHasErrors('month');
    $this->put(route('finance.transactions.month', billCharge(-50, '2026-12-31', ['guessed_as' => 'income'])), ['month' => '2027-01'])->assertSessionHasErrors('month');
    $this->put(route('finance.transactions.month', BankTransaction::factory()->create()), ['month' => '2027-01'])->assertNotFound();
});

it('moves a split charge\'s parts to the month chosen for it', function () {
    $water = fixedBill('Water', 35, 1, ['is_exact' => false, 'exact_from' => null]);
    $charge = billCharge(135, '2026-12-31');
    app(TransactionReview::class)->split($this->user, collect([$charge]), [['flow_id' => $this->insurance->id, 'amount' => 98.0], ['flow_id' => $water->id, 'amount' => 37.0]]);

    $this->put(route('finance.transactions.month', $charge), ['month' => '2027-01'])->assertSessionHasNoErrors();

    expect(recorded($water, '2026-12-01'))->toBeNull()->and(recorded($water, '2027-01-01'))->toBe(37.0)->and(recorded($this->insurance, '2027-01-01'))->toBe(98.0);
});

it('guesses next month\'s bill paid days early', function () {
    $charge = billCharge(98, '2026-12-31');
    app(TransactionGuesser::class)->guess($this->user, collect([$charge]));

    expect($charge->refresh()->flow_id)->toBe($this->insurance->id);
});

it('lists the bills due with no charge, but not ones paid, recorded, just due or on an account that is not connected', function () {
    $paid = fixedBill('Paid', 10, 3);
    billCharge(10, '2026-12-03', ['guessed_as' => 'expense', 'flow_id' => $paid->id]);
    $typed = fixedBill('Typed', 20, 4);
    Actual::record($typed, now()->startOfMonth(), 21);
    fixedBill('Just due', 30, 19);
    fixedBill('Elsewhere', 40, 5, ['account_id' => Holding::factory()->for($this->user)->create(['type' => 'checking'])->id]);
    Flow::factory()->for($this->user)->create(['name' => 'Budget', 'amount' => 400, 'frequency' => 'monthly', 'schedule' => null]);
    $this->insurance->recordExactActuals(null);

    expect(pageProps()['missing'])->toEqual([['flow_id' => $this->insurance->id, 'holding_id' => null, 'name' => 'Car Insurance', 'on' => '2026-12-02', 'amount' => 98]]);

    // Nothing is missed when the bank has not been read since.
    $this->item->update(['refreshed_at' => '2026-12-05 09:00']);
    expect(pageProps()['missing'])->toBe([]);
});

it('stops looking for a bill for a month, or for good until asked again', function () {
    $skip = fn (?string $month) => $this->post(route('finance.bill-skips.store'), ['flow_id' => $this->insurance->id, 'month' => $month])->assertSessionHasNoErrors();

    $skip('2026-12');
    expect(pageProps()['missing'])->toBe([]);

    $this->travelTo('2027-01-12 09:00');
    $this->item->update(['refreshed_at' => now()]);
    expect(array_column(pageProps()['missing'], 'on'))->toBe(['2027-01-02']);

    $skip(null);
    expect(pageProps())->missing->toBe([])->skips->toBe(1);

    $this->delete(route('finance.bill-skips.destroy'));
    expect(array_column(pageProps()['missing'], 'on'))->toBe(['2027-01-02'])->and(BillSkip::query()->count())->toBe(1);

    $this->post(route('finance.bill-skips.store'), ['flow_id' => Flow::factory()->create()->id, 'month' => null])->assertSessionHasErrors('flow_id');
});

it('asks about every charge of a merchant once told to, until told to guess again', function () {
    billCharge(50, '2026-12-03', ['status' => 'approved', 'guessed_as' => 'expense', 'flow_id' => $this->insurance->id, 'reviewed_at' => now()]);
    $charge = billCharge(98, '2026-12-04');
    app(TransactionGuesser::class)->guess($this->user, collect([$charge]));
    expect($charge->refresh()->flow_id)->toBe($this->insurance->id);

    $this->put(route('finance.transactions.ask', $charge), ['asks' => true])->assertSessionHasNoErrors();
    expect($charge->refresh())->flow_id->toBeNull()->guessed_as->toBeNull()
        ->and(collect(pageProps()['transactions'])->sole()['is_asked'])->toBeTrue();

    $this->put(route('finance.transactions.ask', $charge), ['asks' => false]);
    expect($charge->refresh()->flow_id)->toBe($this->insurance->id);
});

it('approves ticked charges against what was picked on each, and the rest as guessed', function () {
    $other = fixedBill('Other', 10, 9);
    $guessed = billCharge(98, '2026-12-02', ['guessed_as' => 'expense', 'flow_id' => $this->insurance->id]);
    $changed = billCharge(12, '2026-12-09', ['guessed_as' => 'expense', 'flow_id' => $this->insurance->id]);
    $send = fn (array $picks) => $this->post(route('finance.transactions.review'), ['action' => 'approve', 'ids' => [$guessed->id, $changed->id], 'picks' => $picks]);

    $send([$changed->id => Flow::factory()->create()->id])->assertSessionHasErrors("picks.{$changed->id}");
    $send([$changed->id => Flow::factory()->for($this->user)->income()->create()->id])->assertSessionHasErrors('flow_id');
    $send([$changed->id => $other->id])->assertSessionHasNoErrors();

    expect($guessed->refresh())->status->toBe('approved')->flow_id->toBe($this->insurance->id)
        ->and($changed->refresh())->status->toBe('approved')->flow_id->toBe($other->id);
});

it('matches a charge to a tax payment as soon as the payment is corrected', function () {
    $charge = billCharge(8000, '2026-12-21', ['category' => 'GOVERNMENT_AND_NON_PROFIT', 'category_detailed' => 'GOVERNMENT_AND_NON_PROFIT_TAX_PAYMENT']);
    $payment = TaxPayment::factory()->for($this->user)->create(['quarter' => 4, 'paid_on' => '2026-12-21', 'amount' => 800]);

    $this->patch(route('finance.tax-payments.update', $payment), ['tax_year' => 2026, 'quarter' => 4, 'jurisdiction' => 'federal', 'paid_on' => '2026-12-21', 'amount' => 8000])->assertSessionHasNoErrors();

    expect($charge->refresh()->tax_payment_id)->toBe($payment->id);
});
