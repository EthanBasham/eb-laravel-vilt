<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-10-15 09:00:00');
    config([
        'services.plaid.env' => 'production',
        'services.plaid.client_id' => 'test-client',
        'services.plaid.secret' => 'test-secret',
        'services.plaid.manages_connections' => false,
    ]);
    Http::preventStrayRequests();

    $this->file = tempnam(sys_get_temp_dir(), 'plaid-export-');
    $this->user = User::factory()->create(['email' => 'owner@example.com']);
});

afterEach(fn () => unlink($this->file));

/**
 * An export of one bank, as finance:plaid-export writes it.
 *
 * @param  array<string, mixed>  $item
 */
function plaidExport(array $item = [], string $env = 'production'): string
{
    return json_encode(['env' => $env, 'items' => [[
        'user_email' => 'owner@example.com',
        'item_id' => 'item-1',
        'access_token' => 'access-production-1',
        'institution_id' => 'ins_3',
        'institution_name' => 'Chase',
        'connected_at' => '2026-09-20T17:00:00+00:00',
        ...$item,
    ]]]);
}

function fakeSharedBank(): void
{
    Http::fake([
        'production.plaid.com/accounts/get' => Http::response([
            'accounts' => [['account_id' => 'acct-checking', 'name' => 'Checking', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking', 'balances' => ['current' => 75.0, 'available' => 75.0]]],
            'item' => ['institution_id' => 'ins_3', 'institution_name' => 'Chase'],
        ]),
        'production.plaid.com/transactions/sync' => Http::response(['added' => [], 'modified' => [], 'removed' => [], 'next_cursor' => 'cursor-local', 'has_more' => false]),
    ]);
}

it('carries a bank from one install to another, encrypted anew and refreshed from the start', function () {
    $item = PlaidItem::factory()->create(['user_id' => $this->user->id, 'item_id' => 'item-1', 'access_token' => 'access-production-1', 'transactions_cursor' => 'cursor-theirs', 'created_at' => '2026-09-20 12:00:00']);
    Artisan::call('finance:plaid-export');
    file_put_contents($this->file, Artisan::output());
    $item->delete();
    fakeSharedBank();

    $this->artisan('finance:plaid-import', ['file' => $this->file])->expectsOutput('Imported 1, refreshed 1.')->assertSuccessful();

    $imported = PlaidItem::query()->sole();
    expect($imported)->user_id->toBe($this->user->id)->access_token->toBe('access-production-1')->transactions_cursor->toBe('cursor-local')
        ->and($imported->created_at->utc()->toDateTimeString())->toBe('2026-09-20 17:00:00')
        ->and(DB::table('fin_plaid_items')->value('access_token'))->not->toContain('access-production-1')
        ->and($imported->accounts()->sole()->current_balance)->toBe(75.0);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/transactions/sync') && ! isset($request['cursor']));
});

it('imports a bank already here again, keeping its matches and its place in the transactions', function () {
    $holding = Holding::factory()->ofType('checking')->create(['user_id' => $this->user->id]);
    $item = PlaidItem::factory()->loginRequired()->create(['user_id' => $this->user->id, 'item_id' => 'item-1', 'access_token' => 'access-production-old', 'transactions_cursor' => 'cursor-here']);
    $account = PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'account_id' => 'acct-checking', 'holding_id' => $holding->id]);
    file_put_contents($this->file, plaidExport());
    fakeSharedBank();

    $this->artisan('finance:plaid-import', ['file' => $this->file])->assertSuccessful();

    expect(PlaidItem::query()->sole())->access_token->toBe('access-production-1')->status->toBe('ok')
        ->and($account->fresh()->holding_id)->toBe($holding->id);
    Http::assertSent(fn (Request $request): bool => ($request['cursor'] ?? null) === 'cursor-here');
});

it('gives the banks to the user named, when the emails differ', function () {
    file_put_contents($this->file, plaidExport(['user_email' => 'elsewhere@example.com']));
    fakeSharedBank();

    $this->artisan('finance:plaid-import', ['file' => $this->file, '--user' => $this->user->id])->assertSuccessful();

    expect(PlaidItem::query()->sole()->user_id)->toBe($this->user->id);
});

it('refuses an import it can\'t keep safely, keeping nothing', function (Closure $export, array $config, string $message) {
    config($config);
    file_put_contents($this->file, $export());

    $this->artisan('finance:plaid-import', ['file' => $this->file])->expectsOutputToContain($message)->assertFailed();

    expect(PlaidItem::query()->count())->toBe(0);
})->with([
    'where disconnecting would end it everywhere' => [fn () => plaidExport(), ['services.plaid.manages_connections' => true], 'PLAID_MANAGES_CONNECTIONS=false'],
    'from another Plaid environment' => [fn () => plaidExport(env: 'sandbox'), [], 'sandbox environment'],
    'for a user not here' => [fn () => plaidExport(['user_email' => 'nobody@example.com']), [], 'nobody@example.com'],
    'of nothing, as when the export failed' => [fn () => '', [], 'not an export'],
]);

it('refuses a bank connected here for another user', function () {
    $theirs = PlaidItem::factory()->create(['item_id' => 'item-1']);
    file_put_contents($this->file, plaidExport());

    $this->artisan('finance:plaid-import', ['file' => $this->file])->expectsOutputToContain('another user')->assertFailed();

    expect($theirs->fresh()->user_id)->toBe($theirs->user_id);
});

it('forgets a shared bank without ending it at Plaid', function () {
    $item = PlaidItem::factory()->create(['user_id' => $this->user->id]);
    Http::fake();

    $this->actingAs($this->user)->delete(route('finance.connections.destroy', $item))->assertSessionHas('success');

    Http::assertNothingSent();
    expect(PlaidItem::query()->count())->toBe(0);
});

it('refuses to connect a bank, or sign in to one again, where banks are shared', function () {
    $item = PlaidItem::factory()->create(['user_id' => $this->user->id]);
    Http::fake();

    $this->actingAs($this->user)->postJson(route('finance.connections.link-token'))->assertForbidden();
    $this->actingAs($this->user)->postJson(route('finance.connections.relink-token', $item))->assertForbidden();
    $this->actingAs($this->user)->post(route('finance.connections.store'), ['public_token' => 'public-production-1'])->assertForbidden();

    Http::assertNothingSent();
});

it('sends the user to the main site when a shared bank wants its sign-in again', function () {
    $item = PlaidItem::factory()->create(['user_id' => $this->user->id, 'institution_name' => 'Chase']);
    Http::fake(['production.plaid.com/accounts/get' => Http::response(['error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'error_message' => 'the error'], 400)]);

    $this->actingAs($this->user)->post(route('finance.connections.refresh', $item))
        ->assertSessionHas('error', 'Chase wants you to sign in again: reconnect it on the main site, then refresh here.');
});
