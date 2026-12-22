<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\User;

beforeEach(function () {
    test()->travelTo('2026-10-15 09:00:00');
    config(['services.plaid.env' => 'sandbox', 'services.plaid.client_id' => 'test-client', 'services.plaid.secret' => 'test-secret']);
    Http::preventStrayRequests();
    // A refresh syncs transactions too; PlaidTransactionTest covers that.
    Http::fake(['sandbox.plaid.com/transactions/sync' => Http::response(['added' => [], 'modified' => [], 'removed' => [], 'next_cursor' => 'cursor-1', 'has_more' => false, 'transactions_update_status' => 'HISTORICAL_UPDATE_COMPLETE'])]);
});

/**
 * One account as /accounts/get gives it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function plaidAccount(array $overrides = []): array
{
    return [
        'account_id' => 'acct-checking',
        'name' => 'Plaid Checking',
        'official_name' => 'Plaid Gold Standard 0% Interest Checking',
        'mask' => '0000',
        'type' => 'depository',
        'subtype' => 'checking',
        'balances' => ['current' => 110.0, 'available' => 100.0, 'iso_currency_code' => 'USD'],
        ...$overrides,
    ];
}

/**
 * @param  list<array<string, mixed>>  $accounts
 */
function fakeAccountsGet(array $accounts): void
{
    Http::fake(['sandbox.plaid.com/accounts/get' => Http::response([
        'accounts' => $accounts,
        'item' => ['item_id' => 'item-1', 'institution_id' => 'ins_3', 'institution_name' => 'Chase'],
    ])]);
}

function plaidError(string $code, string $type = 'ITEM_ERROR'): array
{
    return ['error_type' => $type, 'error_code' => $code, 'error_message' => 'the error', 'display_message' => null];
}

it('opens Link to connect a bank asking for transactions, and to sign in again to one already connected', function () {
    $user = User::factory()->create();
    $item = PlaidItem::factory()->create(['user_id' => $user->id, 'access_token' => 'access-sandbox-1']);
    Http::fake(['sandbox.plaid.com/link/token/create' => Http::response(['link_token' => 'link-sandbox-1'])]);

    $this->actingAs($user)->postJson(route('finance.connections.link-token'))->assertOk()->assertExactJson(['link_token' => 'link-sandbox-1']);
    $this->actingAs($user)->postJson(route('finance.connections.relink-token', $item))->assertOk();

    Http::assertSent(fn (Request $request): bool => ($request['products'] ?? null) === ['transactions'] && $request['user']['client_user_id'] === (string) $user->id && ! isset($request['access_token']));
    Http::assertSent(fn (Request $request): bool => ($request['access_token'] ?? null) === 'access-sandbox-1' && ! isset($request['products']));
});

it('names the connections page for banks to come back to, only over HTTPS', function (string $appUrl, ?string $redirectUri) {
    config(['app.url' => $appUrl]);
    $user = User::factory()->create();
    $item = PlaidItem::factory()->create(['user_id' => $user->id]);
    Http::fake(['sandbox.plaid.com/link/token/create' => Http::response(['link_token' => 'link-sandbox-1'])]);

    $this->actingAs($user)->postJson(route('finance.connections.link-token'))->assertOk();
    $this->actingAs($user)->postJson(route('finance.connections.relink-token', $item))->assertOk();

    expect(Http::recorded()->map(fn (array $pair): ?string => $pair[0]['redirect_uri'] ?? null)->all())->toBe([$redirectUri, $redirectUri]);
})->with([
    'over HTTPS' => ['https://fleet.example.com', 'https://fleet.example.com/finance/connections'],
    'on a local install' => ['http://localhost:8000', null],
]);

it('connects a bank, keeping its access token encrypted and off the page', function () {
    $user = User::factory()->create();
    Http::fake([
        'sandbox.plaid.com/item/public_token/exchange' => Http::response(['access_token' => 'access-sandbox-secret', 'item_id' => 'item-1']),
        'sandbox.plaid.com/accounts/get' => Http::response([
            'accounts' => [plaidAccount(), plaidAccount(['account_id' => 'acct-card', 'name' => 'Plaid Credit Card', 'mask' => '3333', 'type' => 'credit', 'subtype' => 'credit card', 'balances' => ['current' => 410.0, 'available' => null]])],
            'item' => ['item_id' => 'item-1', 'institution_id' => 'ins_3', 'institution_name' => 'Chase'],
        ]),
    ]);

    $this->actingAs($user)->post(route('finance.connections.store'), ['public_token' => 'public-sandbox-1'])
        ->assertRedirect(route('finance.connections'))->assertSessionHas('success', 'Chase connected. Match its accounts to yours below.');

    $item = PlaidItem::query()->sole();
    expect($item)->user_id->toBe($user->id)->item_id->toBe('item-1')->institution_name->toBe('Chase')->status->toBe('ok')->access_token->toBe('access-sandbox-secret')
        ->and(DB::table('fin_plaid_items')->value('access_token'))->not->toContain('access-sandbox-secret')
        ->and($item->accounts()->orderBy('name')->get()->map->only(['name', 'type', 'current_balance'])->all())->toBe([
            ['name' => 'Plaid Checking', 'type' => 'depository', 'current_balance' => 110.0],
            ['name' => 'Plaid Credit Card', 'type' => 'credit', 'current_balance' => 410.0],
        ]);

    $page = $this->actingAs($user)->get(route('finance.connections'))->assertOk();
    expect($page->getContent())->not->toContain('access-sandbox-secret');
});

it('tells the user when Plaid refuses the connection, keeping nothing', function () {
    $user = User::factory()->create();
    Http::fake(['sandbox.plaid.com/item/public_token/exchange' => Http::response([...plaidError('INVALID_PUBLIC_TOKEN', 'INVALID_INPUT'), 'display_message' => 'Try connecting again.'], 400)]);

    $this->actingAs($user)->from(route('finance.connections'))->post(route('finance.connections.store'), ['public_token' => 'public-sandbox-stale'])
        ->assertRedirect(route('finance.connections'))->assertSessionHas('error', 'Try connecting again.');

    expect(PlaidItem::query()->count())->toBe(0);
});

it('suggests the matching account at the same bank, offering only accounts that take a balance', function () {
    $user = User::factory()->create();
    $chase = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Everyday', 'institution' => 'Chase']);
    Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Joint', 'institution' => 'Ascend FCU']);
    $outer = Holding::factory()->retirement()->create(['user_id' => $user->id, 'name' => '401(k)']);
    Holding::factory()->inside($outer)->create(['user_id' => $user->id, 'name' => 'Fund']);
    $item = PlaidItem::factory()->create(['user_id' => $user->id, 'institution_name' => 'Chase']);
    PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id]);

    $page = $this->actingAs($user)->get(route('finance.connections'))->assertOk()->inertiaProps();

    expect($page['items'][0]['accounts'][0]['suggested_holding_id'])->toBe($chase->id)
        ->and(collect($page['holdings'])->pluck('name')->all())->toContain('401(k) › Fund')->not->toContain('401(k)');
});

it('ranks the holdings an account could stand for by the keywords in its name, whatever Plaid files it as', function (array $account, array $ranked, ?string $suggested) {
    $user = User::factory()->create();
    foreach ([['checking', 'Primary Checking', 'Ascend FCU'], ['savings', 'Money Market', 'Ascend FCU'], ['savings', 'House Savings', 'Ascend FCU'], ['hsa', 'Health Fund', 'HealthEquity'], ['real_estate', '12 Auto Lane', null]] as [$type, $name, $institution]) {
        Holding::factory()->ofType($type)->create(['user_id' => $user->id, 'name' => $name, 'institution' => $institution]);
    }
    Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'name' => 'Everyday Card', 'institution' => 'American Century']);
    $item = PlaidItem::factory()->create(['user_id' => $user->id, 'institution_name' => $account['bank'] ?? 'Ascend Federal Credit Union']);
    PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id, 'official_name' => null, ...collect($account)->except('bank')->all()]);

    $page = $this->actingAs($user)->get(route('finance.connections'))->assertOk()->inertiaProps();
    $names = Holding::query()->pluck('name', 'id');
    $row = $page['items'][0]['accounts'][0];

    expect(collect($row['ranked_holding_ids'])->map(fn (int $id): string => $names[$id])->all())->toBe($ranked)
        ->and($names[$row['suggested_holding_id']] ?? null)->toBe($suggested);
})->with([
    'a money market filed as checking' => [['name' => 'High Yield Money Market', 'type' => 'depository', 'subtype' => 'checking'], ['Money Market', 'House Savings', 'Primary Checking'], 'Money Market'],
    'savings, by the word in the holding\'s name' => [['name' => 'SAVINGS', 'type' => 'depository', 'subtype' => 'savings'], ['House Savings', 'Money Market'], 'House Savings'],
    'health savings, which is not savings' => [['name' => 'Health Savings Account', 'type' => 'depository', 'subtype' => 'hsa'], ['Health Fund'], null],
    'a card on a checking account, never a liability' => [['name' => 'Visa Checking', 'type' => 'depository', 'subtype' => 'checking'], ['Primary Checking'], 'Primary Checking'],
    'a card at a bank only partly named alike' => [['bank' => 'American Express', 'name' => 'Visa Platinum Rewards', 'type' => 'credit', 'subtype' => 'credit card'], ['Everyday Card'], null],
]);

it('matches accounts to holdings, and two can swap', function () {
    $user = User::factory()->create();
    [$first, $second] = Holding::factory()->count(2)->ofType('checking')->create(['user_id' => $user->id])->all();
    $item = PlaidItem::factory()->create(['user_id' => $user->id]);
    $a = PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id, 'holding_id' => $first->id]);
    $b = PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id, 'holding_id' => $second->id]);

    $this->actingAs($user)->put(route('finance.connections.match'), ['accounts' => [['id' => $a->id, 'holding_id' => $second->id], ['id' => $b->id, 'holding_id' => $first->id]]])
        ->assertSessionHasNoErrors();

    expect($a->fresh()->holding_id)->toBe($second->id)->and($b->fresh()->holding_id)->toBe($first->id);
});

it('keeps the matches already saved when another account is matched', function () {
    $user = User::factory()->create();
    [$first, $second] = Holding::factory()->count(2)->ofType('checking')->create(['user_id' => $user->id])->all();
    $item = PlaidItem::factory()->create(['user_id' => $user->id]);
    $saved = PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id, 'holding_id' => $first->id]);
    $new = PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id]);

    $this->actingAs($user)->put(route('finance.connections.match'), ['accounts' => [['id' => $saved->id, 'holding_id' => $first->id], ['id' => $new->id, 'holding_id' => $second->id]]])
        ->assertSessionHasNoErrors();

    expect($saved->fresh()->holding_id)->toBe($first->id)->and($new->fresh()->holding_id)->toBe($second->id);
});

it('refuses a match to a holding valued by what is inside it, or already standing for another account', function () {
    $user = User::factory()->create();
    $outer = Holding::factory()->retirement()->create(['user_id' => $user->id, 'name' => '401(k)']);
    Holding::factory()->inside($outer)->create(['user_id' => $user->id]);
    $taken = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Everyday']);
    $item = PlaidItem::factory()->create(['user_id' => $user->id]);
    PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id, 'holding_id' => $taken->id]);
    $account = PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id]);

    $this->actingAs($user)->put(route('finance.connections.match'), ['accounts' => [['id' => $account->id, 'holding_id' => $outer->id]]])
        ->assertSessionHasErrors(['accounts' => 'These are valued by what is inside them, not a balance of their own: 401(k).']);
    $this->actingAs($user)->put(route('finance.connections.match'), ['accounts' => [['id' => $account->id, 'holding_id' => $taken->id]]])
        ->assertSessionHasErrors(['accounts' => 'Already matched to another bank account: Everyday.']);

    expect($account->fresh()->holding_id)->toBeNull();
});

it('refuses one holding for two accounts', function () {
    $user = User::factory()->create();
    $holding = Holding::factory()->ofType('checking')->create(['user_id' => $user->id]);
    $item = PlaidItem::factory()->create(['user_id' => $user->id]);
    [$first, $second] = PlaidAccount::factory()->count(2)->create(['plaid_item_id' => $item->id, 'user_id' => $user->id])->all();

    $this->actingAs($user)->put(route('finance.connections.match'), ['accounts' => [['id' => $first->id, 'holding_id' => $holding->id], ['id' => $second->id, 'holding_id' => $holding->id]]])
        ->assertSessionHasErrors(['accounts.0.holding_id' => 'An account in the fleet can stand for one bank account only.']);

    expect($first->fresh()->holding_id)->toBeNull()->and($second->fresh()->holding_id)->toBeNull();
});

it('refuses to match another user\'s account or holding', function () {
    $user = User::factory()->create();
    $theirs = PlaidAccount::factory()->create();
    $mine = PlaidAccount::factory()->create(['plaid_item_id' => PlaidItem::factory()->create(['user_id' => $user->id])->id, 'user_id' => $user->id]);
    $theirHolding = Holding::factory()->ofType('checking')->create();

    $this->actingAs($user)->put(route('finance.connections.match'), ['accounts' => [['id' => $theirs->id, 'holding_id' => null], ['id' => $mine->id, 'holding_id' => $theirHolding->id]]])
        ->assertSessionHasErrors(['accounts.0.id' => 'A bank account on this page is no longer connected. Reload the page and match again.', 'accounts.1.holding_id']);

    expect($mine->fresh()->holding_id)->toBeNull();
});

it('refreshes a bank\'s balances, dropping an account it no longer lists', function () {
    $user = User::factory()->create();
    $item = PlaidItem::factory()->create(['user_id' => $user->id, 'refreshed_at' => '2026-10-01 06:30:00']);
    $kept = PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id, 'account_id' => 'acct-checking', 'current_balance' => 50]);
    PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id, 'account_id' => 'acct-closed']);
    fakeAccountsGet([plaidAccount(['balances' => ['current' => 1234.56, 'available' => 1200.0]])]);

    $this->actingAs($user)->post(route('finance.connections.refresh', $item))->assertSessionHas('success', 'Chase refreshed.');

    expect($kept->fresh())->current_balance->toBe(1234.56)->balance_at->toDateTimeString()->toBe('2026-10-15 09:00:00')
        ->and($item->accounts()->count())->toBe(1)
        ->and($item->fresh()->refreshed_at->toDateTimeString())->toBe('2026-10-15 09:00:00');
});

it('marks a bank that wants its user to sign in again, keeping its last balances', function () {
    $user = User::factory()->create();
    $item = PlaidItem::factory()->create(['user_id' => $user->id, 'institution_name' => 'Chase']);
    $account = PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id, 'current_balance' => 50]);
    Http::fake(['sandbox.plaid.com/accounts/get' => Http::response(plaidError('ITEM_LOGIN_REQUIRED'), 400)]);

    $this->actingAs($user)->post(route('finance.connections.refresh', $item))->assertSessionHas('error', 'Chase wants you to sign in again: press Reconnect.');

    expect($item->fresh())->status->toBe('login_required')->error_code->toBe('ITEM_LOGIN_REQUIRED')
        ->and($account->fresh()->current_balance)->toBe(50.0);
});

it('disconnects a bank at Plaid and forgets it, even one Plaid has already forgotten', function () {
    $user = User::factory()->create();
    $item = PlaidItem::factory()->create(['user_id' => $user->id, 'access_token' => 'access-sandbox-1']);
    $gone = PlaidItem::factory()->create(['user_id' => $user->id]);
    PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id]);
    Http::fakeSequence('sandbox.plaid.com/item/remove')->push(['request_id' => 'r1'])->push(plaidError('ITEM_NOT_FOUND', 'INVALID_INPUT'), 400);

    $this->actingAs($user)->delete(route('finance.connections.destroy', $item))->assertSessionHas('success');
    $this->actingAs($user)->delete(route('finance.connections.destroy', $gone))->assertSessionHas('success');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sandbox.plaid.com/item/remove' && $request['access_token'] === 'access-sandbox-1');
    expect(PlaidItem::query()->count())->toBe(0)->and(PlaidAccount::query()->count())->toBe(0);
});

it('keeps another user\'s bank out of reach', function () {
    $user = User::factory()->create();
    $theirs = PlaidItem::factory()->create();

    $this->actingAs($user)->post(route('finance.connections.refresh', $theirs))->assertNotFound();
    $this->actingAs($user)->postJson(route('finance.connections.relink-token', $theirs))->assertNotFound();
    $this->actingAs($user)->delete(route('finance.connections.destroy', $theirs))->assertNotFound();

    expect($theirs->fresh())->not->toBeNull();
});

it('keeps the shared guest sign-in away from bank connections', function () {
    $guest = User::factory()->create(['email' => config('guest.username')]);

    $this->actingAs($guest)->get(route('finance.connections'))->assertForbidden();
    $this->actingAs($guest)->postJson(route('finance.connections.link-token'))->assertForbidden();
    $this->actingAs($guest)->post(route('finance.connections.store'), ['public_token' => 'public-sandbox-1'])->assertForbidden();
});

it('fills this month\'s balance update with a matched account\'s newer Plaid balance, and nothing for a month gone by', function () {
    $user = User::factory()->create();
    $fresh = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'balance' => 900, 'balance_on' => '2026-10-01']);
    $current = Holding::factory()->ofType('savings')->create(['user_id' => $user->id, 'balance' => 300, 'balance_on' => '2026-10-15']);
    $card = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'balance' => 80, 'balance_on' => '2026-10-01']);
    $item = PlaidItem::factory()->create(['user_id' => $user->id, 'institution_name' => 'Chase']);
    PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id, 'holding_id' => $fresh->id, 'current_balance' => 1234.56, 'balance_at' => '2026-10-15 06:30:00']);
    // Saved today, after Plaid's figure was fetched: the holding's is newer.
    PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id, 'holding_id' => $current->id, 'current_balance' => 280, 'balance_at' => '2026-10-15 06:30:00']);
    // A card paid past its balance owes nothing.
    PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'user_id' => $user->id, 'holding_id' => $card->id, 'mask' => '3333', 'type' => 'credit', 'subtype' => 'credit card', 'current_balance' => -12.5, 'balance_at' => '2026-10-15 06:30:00']);

    $page = $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))->assertOk()->inertiaProps()['month_glance'];
    $past = $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 9]))->assertOk()->inertiaProps()['month_glance'];

    expect($page['plaid_fills'])->toEqual([
        $fresh->id => ['balance' => 1234.56, 'on' => '2026-10-15', 'source' => 'Chase Plaid Checking ••0000'],
        $card->id => ['balance' => 0.0, 'on' => '2026-10-15', 'source' => 'Chase Plaid Checking ••3333'],
    ])->and($past['plaid_fills'])->toBe([]);
});

it('names the bank accounts linked to each holding on the fleet page', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id]);
    $outer = Holding::factory()->retirement()->create(['user_id' => $user->id]);
    $inner = Holding::factory()->inside($outer)->create(['user_id' => $user->id]);
    Holding::factory()->ofType('savings')->create(['user_id' => $user->id]);
    $item = PlaidItem::factory()->create(['user_id' => $user->id, 'institution_name' => 'Chase']);
    PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'holding_id' => $checking->id]);
    PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'holding_id' => $inner->id, 'name' => 'Roth', 'mask' => '1111']);
    PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'mask' => '2222']);

    $page = $this->actingAs($user)->get(route('finance.fleet'))->assertOk()->inertiaProps();

    expect($page['bank_links'])->toEqual([
        $checking->id => ['Chase Plaid Checking ••0000'],
        // An account inside another is marked on the outer one, which is listed.
        $outer->id => ['Chase Roth ••1111'],
    ]);
});

it('refreshes every connected bank each day but one waiting for its user to sign in again', function () {
    $waiting = PlaidItem::factory()->loginRequired()->create();
    $item = PlaidItem::factory()->create(['institution_name' => 'Chase']);
    $account = PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'account_id' => 'acct-checking', 'current_balance' => 50]);
    fakeAccountsGet([plaidAccount(['balances' => ['current' => 75.0, 'available' => 75.0]])]);

    $this->artisan('finance:plaid-refresh')->expectsOutput('Refreshed 1, failed 0.')->assertSuccessful();

    Http::assertSentCount(2);
    expect($account->fresh()->current_balance)->toBe(75.0)->and($waiting->fresh()->status)->toBe('login_required');
});
