<?php

use Illuminate\Support\Facades\Http;
use App\Models\Finance\Actual;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\User;
use App\Services\Finance\PlaidConnections;
use App\Services\Finance\TransactionReview;

beforeEach(function () {
    $this->travelTo('2026-10-15 09:00');
    config([
        'services.plaid.env' => 'sandbox',
        'services.plaid.client_id' => 'client-1',
        'services.plaid.secret' => 'secret-1',
    ]);
    Http::preventStrayRequests();

    $this->user = User::factory()->create();
    $this->item = PlaidItem::factory()->create(['user_id' => $this->user->id, 'created_at' => '2026-10-02']);
    $this->account = PlaidAccount::factory()->create(['plaid_item_id' => $this->item->id, 'account_id' => 'acct-checking']);
});

/**
 * A transaction as Plaid's /transactions/sync gives it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function plaidTransaction(string $id, array $overrides = []): array
{
    return [
        'transaction_id' => $id,
        'account_id' => 'acct-checking',
        'pending_transaction_id' => null,
        'amount' => 12.0,
        'iso_currency_code' => 'USD',
        'date' => '2026-10-08',
        'authorized_date' => '2026-10-07',
        'name' => 'Corner Shop 0042',
        'merchant_name' => null,
        'pending' => false,
        'personal_finance_category' => ['primary' => 'GENERAL_MERCHANDISE', 'detailed' => 'GENERAL_MERCHANDISE_OTHER_GENERAL_MERCHANDISE'],
        ...$overrides,
    ];
}

/**
 * Fakes a refresh: the account's balance, then the given sync pages.
 *
 * @param  list<array<string, mixed>>  $pages
 */
function fakeSync(array $pages): void
{
    Http::fake([
        'sandbox.plaid.com/accounts/get' => Http::response([
            'accounts' => [['account_id' => 'acct-checking', 'name' => 'Plaid Checking', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking', 'balances' => ['current' => 110, 'available' => 100]]],
            'item' => ['institution_name' => 'Chase'],
        ]),
        'sandbox.plaid.com/transactions/sync' => Http::sequence(array_map(fn (array $page) => isset($page['error_code']) ? Http::response($page, 400) : Http::response([
            'added' => [], 'modified' => [], 'removed' => [], 'next_cursor' => 'cursor-next', 'has_more' => false, 'transactions_update_status' => 'HISTORICAL_UPDATE_COMPLETE', ...$page,
        ]), $pages)),
    ]);
}

it('stores the transactions from the month the first bank was connected, guessing what each was for', function () {
    $netflix = Flow::factory()->for($this->user)->create(['name' => 'Netflix', 'amount' => 15.49, 'schedule' => ['day' => 12]]);
    $groceries = Flow::factory()->for($this->user)->create(['name' => 'Groceries', 'category' => 'food', 'amount' => 600]);
    Flow::factory()->for($this->user)->create(['name' => 'Eat out', 'category' => 'food', 'amount' => 300]);
    $dining = Flow::factory()->for($this->user)->create(['name' => 'Coffee', 'category' => 'dining', 'amount' => 40]);
    Flow::factory()->for($this->user)->create(['name' => 'Gas', 'category' => 'travel', 'amount' => 200]);
    BankTransaction::factory()->approved($dining->id)->create(['plaid_account_id' => $this->account->id, 'name' => 'STARBUCKS 123', 'merchant_name' => 'Starbucks', 'on' => '2026-10-01']);

    fakeSync([['added' => [
        plaidTransaction('t-old', ['date' => '2026-09-28', 'authorized_date' => '2026-09-27']),
        plaidTransaction('t-netflix', ['name' => 'NETFLIX.COM', 'amount' => 15.49, 'authorized_date' => '2026-10-11']),
        plaidTransaction('t-tj', ['name' => "TRADER JOE'S #552", 'amount' => 86.20, 'personal_finance_category' => ['primary' => 'FOOD_AND_DRINK', 'detailed' => 'FOOD_AND_DRINK_GROCERIES']]),
        plaidTransaction('t-coffee', ['name' => 'Starbucks 0931', 'merchant_name' => 'Starbucks', 'amount' => 4.33]),
        plaidTransaction('t-card', ['name' => 'CREDIT CARD 3333 PAYMENT', 'amount' => 15.49, 'authorized_date' => '2026-10-12', 'personal_finance_category' => ['primary' => 'LOAN_PAYMENTS', 'detailed' => 'LOAN_PAYMENTS_CREDIT_CARD_PAYMENT']]),
        plaidTransaction('t-shop'),
        plaidTransaction('t-ride', ['name' => 'Bolt ride', 'amount' => 18, 'personal_finance_category' => ['primary' => 'TRANSPORTATION', 'detailed' => 'TRANSPORTATION_TAXIS_AND_RIDE_SHARES']]),
    ]]]);

    expect(app(PlaidConnections::class)->refresh($this->item))->toBeTrue();

    $guesses = BankTransaction::query()->where('status', 'unreviewed')->get()->keyBy('transaction_id');

    expect($guesses)->not->toHaveKey('t-old')
        ->and($guesses['t-netflix'])->flow_id->toBe($netflix->id)->guessed_as->toBe('expense')->guess_reason->toBe('Named like Netflix')
        ->and($guesses['t-tj'])->flow_id->toBe($groceries->id)->guess_reason->toBe('Plaid: Food and drink groceries')
        ->and($guesses['t-coffee'])->flow_id->toBe($dining->id)->guess_reason->toBe('You approved Starbucks as Coffee before')
        ->and($guesses['t-card'])->guessed_as->toBe('transfer')->flow_id->toBeNull()
        ->and($guesses['t-ride']->flow_id)->toBeNull()
        ->and($guesses['t-shop'])->guessed_as->toBeNull()->flow_id->toBeNull()->merchant_key->toBe('corner shop')
        ->and($guesses['t-tj']->on->toDateString())->toBe('2026-10-07')
        ->and($this->item->refresh()->transactions_cursor)->toBe('cursor-next');
});

it('guesses an expense with a history to the term running the day it was charged', function () {
    $old = Flow::factory()->for($this->user)->create(['name' => 'Netflix', 'amount' => 15.49, 'ends_on' => '2026-09-30']);
    $new = Flow::factory()->for($this->user)->create(['name' => 'Netflix', 'amount' => 17.99, 'starts_on' => '2026-10-01', 'series_id' => $old->id]);
    BankTransaction::factory()->approved($old->id)->create(['plaid_account_id' => $this->account->id, 'name' => 'NETFLIX.COM', 'merchant_name' => null, 'on' => '2026-10-01', 'reviewed_at' => now()]);

    fakeSync([['added' => [plaidTransaction('t-netflix', ['name' => 'NETFLIX.COM', 'amount' => 17.99])]]]);
    app(PlaidConnections::class)->refresh($this->item);

    expect(BankTransaction::query()->firstWhere('transaction_id', 't-netflix')->flow_id)->toBe($new->id);
});

it('carries what was decided about a pending charge over to the posted one that replaces it', function () {
    $gas = Flow::factory()->for($this->user)->create(['name' => 'Gas', 'amount' => 200]);
    BankTransaction::factory()->create(['plaid_account_id' => $this->account->id, 'transaction_id' => 't-pending', 'is_pending' => true, 'flow_id' => $gas->id, 'guessed_as' => 'expense', 'guess_reason' => 'Your choice', 'is_user_choice' => true]);

    fakeSync([[
        'added' => [plaidTransaction('t-posted', ['pending_transaction_id' => 't-pending', 'amount' => 41.17])],
        'removed' => [['transaction_id' => 't-pending']],
    ]]);
    app(PlaidConnections::class)->refresh($this->item);

    expect(BankTransaction::query()->pluck('transaction_id')->all())->toBe(['t-posted'])
        ->and(BankTransaction::query()->first())->flow_id->toBe($gas->id)->is_user_choice->toBeTrue()->is_pending->toBeFalse();
});

it('rewrites the actual when the bank changes or withdraws an approved transaction, and drops an unreviewed one', function () {
    $groceries = Flow::factory()->for($this->user)->create(['name' => 'Groceries', 'amount' => 600]);
    BankTransaction::factory()->approved($groceries->id)->create(['plaid_account_id' => $this->account->id, 'transaction_id' => 't-1', 'amount' => 50, 'on' => '2026-10-03']);
    BankTransaction::factory()->approved($groceries->id)->create(['plaid_account_id' => $this->account->id, 'transaction_id' => 't-2', 'amount' => 30, 'on' => '2026-10-04']);
    BankTransaction::factory()->create(['plaid_account_id' => $this->account->id, 'transaction_id' => 't-3']);

    fakeSync([[
        'modified' => [plaidTransaction('t-1', ['amount' => 55, 'authorized_date' => '2026-10-03'])],
        'removed' => [['transaction_id' => 't-2'], ['transaction_id' => 't-3']],
    ]]);
    app(PlaidConnections::class)->refresh($this->item);

    expect(Actual::query()->where('flow_id', $groceries->id)->value('amount'))->toBe(55.0)
        ->and(BankTransaction::query()->firstWhere('transaction_id', 't-2')->removed_at)->not->toBeNull()
        ->and(BankTransaction::query()->where('transaction_id', 't-3')->exists())->toBeFalse();
});

it('breaks up a split when the bank changes its amount or withdraws it, taking its parts out of the actuals', function () {
    $rent = Flow::factory()->for($this->user)->create(['name' => 'Rent', 'amount' => 1350]);
    $water = Flow::factory()->for($this->user)->create(['name' => 'Water', 'amount' => 35]);

    foreach (['t-changed', 't-withdrawn'] as $id) {
        $charge = BankTransaction::factory()->create(['plaid_account_id' => $this->account->id, 'transaction_id' => $id, 'amount' => 100, 'on' => '2026-10-03']);
        app(TransactionReview::class)->split($this->user, collect([$charge]), [['flow_id' => $rent->id, 'amount' => 90.0], ['flow_id' => $water->id, 'amount' => 10.0]]);
    }

    expect(Actual::query()->where('flow_id', $rent->id)->value('amount'))->toBe(180.0);

    fakeSync([[
        'modified' => [plaidTransaction('t-changed', ['amount' => 105, 'authorized_date' => '2026-10-03'])],
        'removed' => [['transaction_id' => 't-withdrawn']],
    ]]);
    app(PlaidConnections::class)->refresh($this->item);

    expect(Actual::query()->count())->toBe(0)
        ->and(BankTransaction::query()->firstWhere('transaction_id', 't-changed'))->status->toBe('unreviewed')->amount->toBe(105.0)
        ->and(BankTransaction::query()->firstWhere('transaction_id', 't-withdrawn')->removed_at)->not->toBeNull();
});

it('starts the sync over from the saved cursor when Plaid changes its data mid-way', function () {
    $this->item->update(['transactions_cursor' => 'cursor-saved']);

    fakeSync([
        ['added' => [plaidTransaction('t-a')], 'has_more' => true, 'next_cursor' => 'cursor-page-2'],
        ['error_type' => 'TRANSACTIONS_ERROR', 'error_code' => 'TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION', 'error_message' => 'changed'],
        ['added' => [plaidTransaction('t-a'), plaidTransaction('t-b')]],
    ]);
    app(PlaidConnections::class)->refresh($this->item);

    $cursors = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn ($request) => str_ends_with($request->url(), '/transactions/sync'))->map(fn ($request) => $request['cursor'] ?? null)->values()->all();

    expect($cursors)->toBe(['cursor-saved', 'cursor-page-2', 'cursor-saved'])
        ->and(BankTransaction::query()->count())->toBe(2);
});

it('waits for the next refresh while Plaid is still getting the transactions ready', function () {
    fakeSync([['error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCT_NOT_READY', 'error_message' => 'not yet']]);

    expect(app(PlaidConnections::class)->refresh($this->item))->toBeTrue()
        ->and($this->item->refresh())->status->toBe('ok')->transactions_cursor->toBeNull();
});
