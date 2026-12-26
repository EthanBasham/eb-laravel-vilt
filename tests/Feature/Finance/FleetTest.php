<?php

use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Position;
use App\Models\Finance\Profile;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\TaxCalculator;
use Carbon\CarbonInterface;

/**
 * @return array<string, mixed>
 */
function holdingPayload(array $overrides = []): array
{
    return [
        'type' => 'brokerage',
        'name' => 'Joint brokerage',
        'institution' => null,
        'balance' => 12500,
        'annual_rate' => 7,
        'monthly_contribution' => 250,
        'secured_by_id' => null,
        'notes' => null,
        ...$overrides,
    ];
}

it('sends a guest to sign in', function () {
    $this->get(route('finance.fleet'))->assertRedirect(route('login'));
});

it('lists the signed-in user\'s holdings on their side of the balance sheet', function () {
    $user = User::factory()->create();
    Holding::factory()->create(['user_id' => $user->id, 'name' => 'Mine', 'balance' => 9000]);
    Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'name' => 'Card', 'balance' => 1000]);
    Holding::factory()->create(['name' => 'Someone else\'s']);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Fleet')
            ->has('assets', 1)
            ->where('assets.0.name', 'Mine')
            ->has('liabilities', 1)
            ->where('liabilities.0.name', 'Card')
            ->where('totals.net_worth', 8000));
});

it('adds a holding, taking its side from its type', function (string $type, string $side) {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.fleet.store'), holdingPayload(['type' => $type]))->assertRedirect();

    $holding = Holding::query()->onlyOwnedBy($user)->sole();

    expect($holding->side)->toBe($side)
        ->and($holding->balance)->toBe(12500.0);
})->with([
    ['brokerage', 'asset'],
    ['mortgage', 'liability'],
]);

/**
 * A client cannot post its way onto the wrong side: `side` is not an accepted
 * field at all, so a mortgage stays a liability whatever arrives with it.
 */
it('ignores a posted side', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.fleet.store'), holdingPayload(['type' => 'mortgage', 'side' => 'asset']));

    expect(Holding::query()->onlyOwnedBy($user)->sole()->side)->toBe('liability');
});

it('refuses a holding it cannot make sense of', function (array $overrides, string $field) {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.fleet.store'), holdingPayload($overrides))->assertSessionHasErrors($field);

    expect(Holding::query()->onlyOwnedBy($user)->count())->toBe(0);
})->with([
    'an unknown type' => [['type' => 'yacht'], 'type'],
    'no name' => [['name' => ''], 'name'],
    'a negative balance' => [['balance' => -1], 'balance'],
    'a rate past 100%' => [['annual_rate' => 250], 'annual_rate'],
    'an asset with no rate' => [['annual_rate' => null], 'annual_rate'],
    'an asset with no contribution' => [['monthly_contribution' => null], 'monthly_contribution'],
    'a negative credit limit' => [['type' => 'credit_card', 'credit_limit' => -1], 'credit_limit'],
    'a payment day past 31' => [['type' => 'mortgage', 'payment_day' => 32], 'payment_day'],
]);

it('saves a debt\'s blank rate and payment as 0', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('finance.fleet.store'), holdingPayload(['type' => 'personal_loan', 'annual_rate' => null, 'monthly_contribution' => null]))
        ->assertSessionHasNoErrors();

    expect(Holding::query()->onlyOwnedBy($user)->sole())
        ->annual_rate->toBe(0.0)
        ->monthly_contribution->toBe(0.0);
});

it('names an unnamed retirement account or HSA from its institution, tax treatment and plan', function (array $overrides, string $name) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('finance.fleet.store'), holdingPayload(['name' => '', ...$overrides]))
        ->assertSessionHasNoErrors();

    $holding = Holding::query()->onlyOwnedBy($user)->sole();

    expect($holding->name)->toBe($name)
        ->and($holding->has_own_name)->toBeFalse();
})->with([
    'a Roth IRA at an institution' => [['type' => 'retirement', 'plan_type' => 'ira', 'tax_type' => 'roth', 'institution' => 'Fidelity'], 'Fidelity Roth IRA'],
    'a 401(k) with no institution' => [['type' => 'retirement', 'plan_type' => '401k', 'tax_type' => 'traditional'], 'Traditional 401(k)'],
    'an HSA' => [['type' => 'hsa', 'institution' => 'HealthEquity'], 'HealthEquity HSA'],
]);

it('keeps a built name in step with the account and a typed one as typed', function () {
    $user = User::factory()->create();
    $built = Holding::factory()->for($user)->retirement('roth', 'ira')->create(['name' => null, 'institution' => 'Fidelity']);
    $typed = Holding::factory()->for($user)->retirement('roth', 'ira')->create(['name' => 'Emergency Roth', 'institution' => 'Fidelity']);

    $built->update(['institution' => 'Vanguard']);
    $typed->update(['institution' => 'Vanguard']);

    expect($built->fresh()->name)->toBe('Vanguard Roth IRA')
        ->and($typed->fresh()->name)->toBe('Emergency Roth');
});

it('keeps a payment day only on a debt', function (string $type, ?int $kept) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('finance.fleet.store'), holdingPayload(['type' => $type, 'payment_day' => 15]))
        ->assertSessionHasNoErrors();

    expect(Holding::query()->onlyOwnedBy($user)->sole()->payment_day)->toBe($kept);
})->with([
    'a mortgage' => ['mortgage', 15],
    'a brokerage account' => ['brokerage', null],
]);

it('keeps the liquid choice only on a type that offers it', function (string $type, bool $kept) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('finance.fleet.store'), holdingPayload(['type' => $type, 'is_liquid' => true]))
        ->assertSessionHasNoErrors();

    expect(Holding::query()->onlyOwnedBy($user)->sole()->is_liquid)->toBe($kept);
})->with([
    'an other asset' => ['other_asset', true],
    'a brokerage account' => ['brokerage', false],
]);

it('keeps a credit limit on a credit card and shows the credit still available', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('finance.fleet.store'), holdingPayload(['type' => 'credit_card', 'balance' => 2500, 'credit_limit' => 10000]))
        ->assertSessionHasNoErrors();

    $card = Holding::query()->onlyOwnedBy($user)->sole();

    $this->actingAs($user)->get(route('finance.fleet.show', $card))
        ->assertInertia(fn ($page) => $page
            ->where('holding.credit_limit', 10000)
            ->where('holding.available_credit', 7500)
            ->where('holding.credit_utilization', 25));
});

/**
 * A card changed to a loan, or a limit posted with a brokerage account, must
 * not leave a limit behind that the fleet then counts as credit available.
 */
it('drops a credit limit on a type that has none', function () {
    $user = User::factory()->create();
    $card = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'credit_limit' => 5000]);

    $this->actingAs($user)
        ->patch(route('finance.fleet.update', $card), holdingPayload(['type' => 'personal_loan', 'credit_limit' => 5000]))
        ->assertSessionHasNoErrors();

    expect($card->fresh()->credit_limit)->toBeNull();
});

it('breaks net worth into retirement, liquid, invested and equity, with unsecured debt left over', function () {
    $user = User::factory()->create();
    Holding::factory()->for($user)->ofType('savings')->create(['balance' => 5000]);
    Holding::factory()->for($user)->ofType('other_asset')->create(['balance' => 2000, 'is_liquid' => true]);
    Holding::factory()->for($user)->ofType('other_asset')->create(['balance' => 4000, 'is_liquid' => false]);
    Holding::factory()->for($user)->ofType('brokerage')->create(['balance' => 10000]);
    Holding::factory()->for($user)->retirement()->create(['balance' => 20000]);
    Holding::factory()->for($user)->ofType('hsa')->create(['balance' => 3000]);
    $house = Holding::factory()->for($user)->ofType('real_estate')->create(['balance' => 300000]);
    Holding::factory()->for($user)->liability('mortgage')->create(['balance' => 200000, 'secured_by_id' => $house->id]);
    Holding::factory()->for($user)->ofType('vehicle')->create(['balance' => 20000]);
    // Secured debt by type, though nothing was picked to secure it.
    Holding::factory()->for($user)->liability('auto_loan')->create(['balance' => 5000]);
    Holding::factory()->for($user)->liability('credit_card')->create(['balance' => 1000]);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page
            ->where('totals.net_worth', 158000)
            ->where('breakdown', [
                'retirement' => 23000,
                'liquid' => 7000,
                'invested' => 14000,
                'equity' => 115000,
                'unsecured_debt' => 1000,
            ]));
});

it('totals the credit available across the cards with a limit, counting a card over its limit as none', function () {
    $user = User::factory()->create();
    Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'balance' => 1000, 'credit_limit' => 6000]);
    Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'balance' => 2500, 'credit_limit' => 2000]);
    Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'balance' => 400, 'credit_limit' => null]);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page
            ->where('credit.available', 5000)
            ->where('credit.limit', 8000)
            // The card with no limit is left out: 3,500 of 8,000.
            ->where('credit.used', 3500)
            ->where('credit.utilization', 43.8));
});

it('counts a card in credit as using none of its limit', function () {
    $user = User::factory()->create();
    Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'balance' => 1000, 'credit_limit' => 6000]);
    Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'balance' => -200, 'credit_limit' => 4000]);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page->where('credit.used', 1000)->where('credit.utilization', 10));
});

it('reports no credit total when no debt has a limit', function () {
    $user = User::factory()->create();
    Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'credit_limit' => null]);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page->where('credit', null));
});

it('secures a debt against one of the user\'s own assets only', function () {
    $user = User::factory()->create();
    $mine = Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id]);
    $theirs = Holding::factory()->ofType('real_estate')->create();

    $this->actingAs($user)
        ->post(route('finance.fleet.store'), holdingPayload(['type' => 'mortgage', 'secured_by_id' => $theirs->id]))
        ->assertSessionHasErrors('secured_by_id');

    $this->actingAs($user)
        ->post(route('finance.fleet.store'), holdingPayload(['type' => 'mortgage', 'secured_by_id' => $mine->id]))
        ->assertSessionHasNoErrors();

    expect(Holding::query()->onlyOwnedBy($user)->where('type', 'mortgage')->sole()->secured_by_id)->toBe($mine->id);
});

it('shows a property\'s equity and the cash it throws off', function () {
    $user = User::factory()->create();
    $duplex = Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id, 'balance' => 400000]);
    Holding::factory()->liability('mortgage')->create(['user_id' => $user->id, 'balance' => 250000, 'secured_by_id' => $duplex->id]);
    Flow::factory()->income('rental')->create(['user_id' => $user->id, 'holding_id' => $duplex->id, 'amount' => 3000]);
    Flow::factory()->create(['user_id' => $user->id, 'holding_id' => $duplex->id, 'category' => 'insurance', 'amount' => 1200, 'frequency' => 'annual']);

    $this->actingAs($user)->get(route('finance.fleet.show', $duplex))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Holding')
            ->where('summary.equity', 150000)
            ->where('summary.monthly_income', 3000)
            ->where('summary.monthly_expenses', 100)
            ->where('summary.monthly_net', 2900)
            ->has('flows', 2)
            ->has('secured_debts', 1));
});

it('updates a holding', function () {
    $user = User::factory()->create();
    $holding = Holding::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->patch(route('finance.fleet.update', $holding), holdingPayload(['name' => 'Renamed', 'balance' => 77]))->assertRedirect();

    expect($holding->fresh())->name->toBe('Renamed')->balance->toBe(77.0);
});

it('removes a holding along with its positions and flows', function () {
    $user = User::factory()->create();
    $holding = Holding::factory()->create(['user_id' => $user->id]);
    $holding->positions()->create(['name' => 'Fund', 'asset_class' => 'etf', 'value' => 100]);
    Flow::factory()->create(['user_id' => $user->id, 'holding_id' => $holding->id]);

    $this->actingAs($user)->delete(route('finance.fleet.destroy', $holding))->assertRedirect(route('finance.fleet'));

    expect(Holding::query()->count())->toBe(0)
        ->and(Position::query()->count())->toBe(0)
        ->and(Flow::query()->count())->toBe(0);
});

it('hides another user\'s holding from every route that takes one', function (string $method, string $route) {
    $holding = Holding::factory()->create(['name' => 'Private']);

    $this->actingAs(User::factory()->create())
        ->{$method}(route($route, $holding), holdingPayload())
        ->assertNotFound();

    expect($holding->fresh()->name)->toBe('Private');
})->with([
    ['get', 'finance.fleet.show'],
    ['patch', 'finance.fleet.update'],
    ['delete', 'finance.fleet.destroy'],
]);

// Positions

it('itemises an account, which then takes its value from its positions', function () {
    $user = User::factory()->create();
    $holding = Holding::factory()->create(['user_id' => $user->id, 'balance' => 1]);

    $this->actingAs($user)->post(route('finance.positions.store', $holding), [
        'name' => 'Total Market ETF', 'symbol' => 'TMKT', 'asset_class' => 'etf', 'value' => 8000, 'expected_return' => 7, 'expense_ratio' => 0.03,
    ])->assertSessionHasNoErrors();

    $this->actingAs($user)->get(route('finance.fleet.show', $holding))
        ->assertInertia(fn ($page) => $page->where('holding.value', 8000)->has('positions', 1));
});

it('will not touch a position inside another user\'s account', function (string $method, string $route) {
    $position = Holding::factory()->create()->positions()->create(['name' => 'Theirs', 'asset_class' => 'etf', 'value' => 100]);

    $this->actingAs(User::factory()->create())
        ->{$method}(route($route, $position), ['name' => 'Mine now', 'asset_class' => 'etf', 'value' => 1, 'expected_return' => 1, 'expense_ratio' => 0])
        ->assertNotFound();

    expect($position->fresh()->name)->toBe('Theirs');
})->with([
    ['patch', 'finance.positions.update'],
    ['delete', 'finance.positions.destroy'],
]);

it('will not add a position to another user\'s account', function () {
    $holding = Holding::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('finance.positions.store', $holding), ['name' => 'X', 'asset_class' => 'etf', 'value' => 1, 'expected_return' => 1, 'expense_ratio' => 0])
        ->assertNotFound();

    expect($holding->positions()->count())->toBe(0);
});

/**
 * An account that holds others has no balance of its own, so ordering by the
 * balance column alone would put the largest thing in the fleet last.
 */
it('lists holdings largest first by what they are worth, not by their own balance', function () {
    $user = User::factory()->create();
    Holding::factory()->create(['user_id' => $user->id, 'name' => 'Savings', 'balance' => 9000]);
    $plan = Holding::factory()->create(['user_id' => $user->id, 'name' => 'Work plan', 'balance' => 0]);
    Holding::factory()->inside($plan)->create(['user_id' => $user->id, 'balance' => 50000]);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page
            ->where('assets.0.name', 'Work plan')
            ->where('assets.1.name', 'Savings'));
});

it('updates many balances at once and leaves the rest alone', function () {
    $user = User::factory()->create();
    $savings = Holding::factory()->for($user)->ofType('savings')->create(['balance' => 5000]);
    $card = Holding::factory()->for($user)->liability('credit_card')->create(['balance' => 900]);
    $untouched = Holding::factory()->for($user)->ofType('brokerage')->create(['balance' => 12000]);

    $this->actingAs($user)
        ->post(route('finance.balance-updates.store'), ['balances' => [
            ['id' => $savings->id, 'balance' => 5400.5],
            ['id' => $card->id, 'balance' => 0],
        ]])
        ->assertRedirect(route('finance.glance'))
        ->assertSessionHas('success', '2 balances updated.');

    expect($savings->fresh()->balance)->toBe(5400.5)
        ->and($card->fresh()->balance)->toBe(0.0)
        ->and($untouched->fresh()->balance)->toBe(12000.0);
});

it('updates the accounts inside a retirement account, and lists them for the form', function () {
    $user = User::factory()->create();
    $plan = Holding::factory()->for($user)->retirement()->create(['balance' => 0]);
    $account = Holding::factory()->inside($plan)->create(['balance' => 1000]);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))
        ->assertInertia(fn ($page) => $page->where("month_glance.accounts_inside.{$plan->id}.0.id", $account->id));

    $this->actingAs($user)
        ->post(route('finance.balance-updates.store'), ['balances' => [['id' => $account->id, 'balance' => 1800]]])
        ->assertSessionHasNoErrors();

    expect($account->fresh()->balance)->toBe(1800.0);
});

it('refuses a balance it cannot apply, and writes none of the others', function (Closure $target, string $field) {
    $user = User::factory()->create();
    $savings = Holding::factory()->for($user)->ofType('savings')->create(['balance' => 5000]);
    [$id, $balance] = $target($user);

    $this->actingAs($user)
        ->post(route('finance.balance-updates.store'), ['balances' => [
            ['id' => $savings->id, 'balance' => 6000],
            ['id' => $id, 'balance' => $balance],
        ]])
        ->assertSessionHasErrors($field);

    expect($savings->fresh()->balance)->toBe(5000.0);
})->with([
    'another user\'s holding' => [fn (User $user): array => [Holding::factory()->create()->id, 100], 'balances.1.id'],
    'a negative balance' => [fn (User $user): array => [Holding::factory()->for($user)->create()->id, -1], 'balances.1.balance'],
    'an account valued by the accounts inside it' => [function (User $user): array {
        $plan = Holding::factory()->for($user)->retirement()->create();
        Holding::factory()->inside($plan)->create();

        return [$plan->id, 100];
    }, 'balances'],
    'an account valued by its positions' => [function (User $user): array {
        $account = Holding::factory()->for($user)->create();
        Position::query()->create(['holding_id' => $account->id, 'name' => 'Fund', 'asset_class' => 'index_fund', 'value' => 400]);

        return [$account->id, 100];
    }, 'balances'],
]);

// Following the market

it('keeps following the market only on a type that offers it, and through an edit that leaves it out', function (string $type, bool $kept) {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.fleet.store'), holdingPayload(['type' => $type, 'follows_market' => true]))->assertSessionHasNoErrors();
    $holding = Holding::query()->onlyOwnedBy($user)->sole();
    expect($holding->follows_market)->toBe($kept);

    $this->actingAs($user)->patch(route('finance.fleet.update', $holding), holdingPayload(['type' => $type, 'balance' => 500]))->assertSessionHasNoErrors();
    expect($holding->fresh()->follows_market)->toBe($kept);
})->with([
    'a brokerage account' => ['brokerage', true],
    'an HSA' => ['hsa', true],
    'a savings account' => ['savings', false],
]);

it('grows a holding that follows the market at the profile\'s market return, whatever its own rate or positions', function () {
    $user = User::factory()->create();
    $follows = Holding::factory()->create(['user_id' => $user->id, 'annual_rate' => 5, 'follows_market' => true]);
    $own = Holding::factory()->create(['user_id' => $user->id, 'annual_rate' => 5]);
    Position::query()->create(['holding_id' => $follows->id, 'name' => 'Bond fund', 'asset_class' => 'bond', 'value' => 1000, 'expected_return' => 3, 'expense_ratio' => 0]);

    expect($follows->fresh()->expected_rate)->toBe(8.0)
        ->and($own->fresh()->expected_rate)->toBe(5.0);

    $this->actingAs($user)->put(route('finance.settings.update'), [
        'birth_date' => null, 'filing_status' => 'single', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 2.5, 'market_return_rate' => 6.5,
        'state_deduction' => 0, 'state_brackets' => [], 'local_deduction' => 0, 'local_brackets' => [],
    ])->assertSessionHasNoErrors();

    $listed = app(Fleet::class)->holdings($user)->keyBy('id');

    expect($listed[$follows->id]->expected_rate)->toBe(6.5)
        ->and($listed[$own->id]->expected_rate)->toBe(5.0);
});

it('refuses a market return out of range', function () {
    $this->actingAs(User::factory()->create())->put(route('finance.settings.update'), [
        'birth_date' => null, 'filing_status' => 'single', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 2.5, 'market_return_rate' => 45,
        'state_deduction' => 0, 'state_brackets' => [], 'local_deduction' => 0, 'local_brackets' => [],
    ])->assertSessionHasErrors('market_return_rate');
});

it('sums up the balance sheet: change since the last update, cash runway, debt and monthly momentum', function () {
    $user = User::factory()->create();
    Holding::factory()->for($user)->ofType('savings')->create(['balance' => 12000, 'annual_rate' => 0, 'monthly_contribution' => 500]);
    Holding::factory()->for($user)->ofType('brokerage')->create(['balance' => 120000, 'annual_rate' => 3, 'follows_market' => true]);
    Holding::factory()->for($user)->liability('credit_card')->create(['balance' => 1000, 'annual_rate' => 24, 'monthly_contribution' => 100]);
    Holding::factory()->for($user)->liability('mortgage')->create(['balance' => 200000, 'annual_rate' => 6, 'monthly_contribution' => 1500]);
    Flow::factory()->for($user)->create(['amount' => 400]);
    Flow::factory()->for($user)->income()->create(['amount' => 8000, 'taxation' => null]);
    // The baseline is the last update before this month; one made this month only dates the balances.
    BalanceUpdate::factory()->for($user)->create(['taken_at' => now()->subMonthNoOverflow()->setDay(15), 'assets' => 130000, 'liabilities' => 202000, 'net_worth' => -72000]);
    BalanceUpdate::factory()->for($user)->create(['taken_at' => now()->subMonthsNoOverflow(2), 'assets' => 1, 'liabilities' => 1, 'net_worth' => 0]);
    BalanceUpdate::factory()->for($user)->create(['taken_at' => now()->startOfMonth()]);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page
            ->where('summary.updated_on', now()->startOfMonth()->toDateString())
            ->where('summary.since', [
                'taken_on' => now()->subMonthNoOverflow()->setDay(15)->toDateString(),
                'assets' => 2000,
                'liabilities' => -1000,
                'net_worth' => 3000,
            ])
            // $400 of expenses plus $1,600 of loan payments.
            ->where('summary.runway', ['liquid' => 12000, 'expenses' => 2000, 'months' => 6])
            // $1,600 of payments out of $8,000 of income.
            ->where('summary.debt', ['ratio' => 20, 'payments' => 1600, 'income' => 8000])
            // Principal is each payment less a month's interest: 100 − 20 and 1,500 − 1,000.
            // The brokerage grows at the market's 8%, not its own 3%: 120,000 × (1.08^(1/12) − 1).
            ->where('summary.momentum', [
                'contributed' => 500,
                'principal' => 580,
                // $8,000 untaxed, less $2,000 of spending and loan payments and the $500 saved.
                'left_over' => 5500,
                'controlled' => 6580,
                'growth' => 772.08,
                'market_rate' => 8,
            ]));
});

it('leaves out what it cannot measure: no updates, no debt, no spending', function () {
    $user = User::factory()->create();
    Holding::factory()->for($user)->ofType('savings')->create(['balance' => 5000]);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page
            ->where('summary.updated_on', null)
            ->where('summary.since', null)
            ->where('summary.runway.months', null)
            ->where('summary.debt', null));
});

it('counts what is left over after tax, premiums and savings, without taking off the employer\'s match', function () {
    $user = User::factory()->create();
    $plan = Holding::factory()->for($user)->retirement('traditional', '401k')->create();
    $job = Flow::factory()->for($user)->income()->create(['amount' => 5000]);
    PaycheckLine::saveFor($job, ['type' => 'traditional_401k', 'basis' => 'percent', 'amount' => 10, 'account_id' => $plan->id]);
    PaycheckLine::saveFor($job, ['type' => 'employer_match', 'basis' => 'percent', 'amount' => 5, 'account_id' => $plan->id]);
    PaycheckLine::saveFor($job, ['type' => 'medical', 'basis' => 'annual', 'amount' => 1200]);

    $fleet = app(Fleet::class);
    $taxes = app(TaxCalculator::class)->monthlyRunRateTax($fleet->flowLeaves($fleet->flows($user)), Profile::for($user));
    expect($taxes)->toBeGreaterThan(0);

    // $5,000 less tax, $100 of premiums and the $500 deferred; the $250 match was never income.
    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page
            ->where('summary.momentum.contributed', 750)
            ->where('summary.momentum.left_over', fn ($leftOver) => abs($leftOver - (4400 - $taxes)) < 0.01));
});

it('takes a shortfall off what is added a month', function () {
    $user = User::factory()->create();
    Holding::factory()->for($user)->ofType('savings')->create(['balance' => 5000, 'monthly_contribution' => 100]);
    Flow::factory()->for($user)->create(['amount' => 400]);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page
            ->where('summary.momentum.left_over', -500)
            ->where('summary.momentum.controlled', -400));
});

it('gives no debt-to-income ratio when no income is recorded', function () {
    $user = User::factory()->create();
    Holding::factory()->for($user)->liability('mortgage')->create(['balance' => 200000, 'annual_rate' => 6, 'monthly_contribution' => 1500]);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page->where('summary.debt', ['ratio' => null, 'payments' => 1500, 'income' => 0]));
});

it('charts net worth by part from the last update in each of the past six months, through today, to six months ahead', function () {
    $user = User::factory()->create();
    $savings = Holding::factory()->for($user)->ofType('savings')->create(['balance' => 10000, 'annual_rate' => 0, 'monthly_contribution' => 100]);
    $card = Holding::factory()->for($user)->liability('credit_card')->create(['balance' => 1200, 'annual_rate' => 0, 'monthly_contribution' => 100]);

    $record = function (CarbonInterface $at, array $lines) use ($user): void {
        BalanceUpdate::factory()->for($user)->create(['taken_at' => $at])->lines()->createMany($lines);
    };

    // Two months back has two updates: the later one is the month's.
    $record(now()->startOfMonth()->subMonths(2)->addDays(2), [['holding_id' => $savings->id, 'name' => 'Savings', 'side' => 'asset', 'balance' => 1]]);
    $record(now()->startOfMonth()->subMonths(2)->addDays(20), [
        ['holding_id' => $savings->id, 'name' => 'Savings', 'side' => 'asset', 'balance' => 9000],
        ['holding_id' => $card->id, 'name' => 'Card', 'side' => 'liability', 'balance' => 1500],
        // Since deleted: counted as equity, as no part can be told for it.
        ['holding_id' => null, 'name' => 'Old car', 'side' => 'asset', 'balance' => 4000],
    ]);
    // Six months back is the first in range; seven is out of it, and the other months have none.
    $record(now()->startOfMonth()->subMonths(6), [['holding_id' => $savings->id, 'name' => 'Savings', 'side' => 'asset', 'balance' => 7000]]);
    $record(now()->startOfMonth()->subMonths(7), [['holding_id' => $savings->id, 'name' => 'Savings', 'side' => 'asset', 'balance' => 1]]);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page
            ->has('trend', 9)
            ->where('trend.0.offset', -6)
            ->where('trend.0.net_worth', 7000)
            ->where('trend.1', [
                'month' => now()->startOfMonth()->subMonths(2)->format('Y-m'),
                'offset' => -2,
                'kind' => 'recorded',
                'taken_on' => now()->startOfMonth()->subMonths(2)->addDays(20)->toDateString(),
                'retirement' => 0,
                'liquid' => 9000,
                'invested' => 0,
                'equity' => 4000,
                'unsecured_debt' => 1500,
                'net_worth' => 11500,
            ])
            ->where('trend.2.kind', 'current')
            ->where('trend.2.offset', 0)
            ->where('trend.2.net_worth', 8800)
            // Savings take $100 a month and the card is paid $100 a month: +$200 a month.
            ->where('trend.8.kind', 'projected')
            ->where('trend.8.offset', 6)
            ->where('trend.8.month', now()->startOfMonth()->addMonths(6)->format('Y-m'))
            ->where('trend.8.liquid', 10600)
            ->where('trend.8.unsecured_debt', 600)
            ->where('trend.8.net_worth', 10000));
});
