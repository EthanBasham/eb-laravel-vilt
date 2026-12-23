<?php

use App\Models\Finance\Armada;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\User;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * @return array<string, mixed>
 */
function flotillaPayload(array $overrides = []): array
{
    return [
        'name' => '753 Radiant Dr',
        'armada_id' => null,
        'notes' => null,
        'asset' => ['balance' => 310000, 'annual_rate' => 3.5, 'monthly_contribution' => 0],
        'loan' => ['type' => 'mortgage', 'balance' => 220000, 'annual_rate' => 7, 'monthly_contribution' => 1700],
        ...$overrides,
    ];
}

/**
 * A rental with its mortgage, its rent and the manager's fee on the rent.
 *
 * @return array{flotilla: Flotilla, house: Holding, mortgage: Holding, rent: Flow, fee: Flow}
 */
function rental(User $user, ?Armada $armada = null): array
{
    $flotilla = Flotilla::factory()->create(['user_id' => $user->id, 'name' => '753 Radiant Dr', 'armada_id' => $armada?->id]);
    $house = Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'armada_id' => $armada?->id, 'name' => '753 Radiant Dr', 'balance' => 310000, 'annual_rate' => 3.5]);
    $mortgage = Holding::factory()->liability()->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'armada_id' => $armada?->id, 'name' => '753 Radiant Dr Mortgage', 'balance' => 220000, 'annual_rate' => 7, 'monthly_contribution' => 1700, 'secured_by_id' => $house->id]);
    $rent = Flow::factory()->income('rental')->create(['user_id' => $user->id, 'holding_id' => $house->id, 'name' => 'Rent', 'amount' => 1800]);
    $fee = Flow::factory()->create(['user_id' => $user->id, 'holding_id' => $house->id, 'category' => 'management', 'name' => 'Manager', 'amount' => 0, 'percent_of_id' => $rent->id, 'percent' => 10]);

    return compact('flotilla', 'house', 'mortgage', 'rent', 'fee');
}

// Launching

it('launches a flotilla with its property and the loan secured against it, in its armada', function () {
    $user = User::factory()->create();
    $armada = Armada::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('finance.flotillas.store'), flotillaPayload(['armada_id' => $armada->id]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('finance.flotillas.show', Flotilla::query()->sole()));

    $flotilla = Flotilla::query()->sole();
    $house = Holding::query()->where('side', 'asset')->sole();
    $mortgage = Holding::query()->where('side', 'liability')->sole();

    expect($flotilla)->name->toBe('753 Radiant Dr')->kind->toBe('real_estate')->armada_id->toBe($armada->id)
        ->and($house)->type->toBe('real_estate')->name->toBe('753 Radiant Dr')->flotilla_id->toBe($flotilla->id)->armada_id->toBe($armada->id)
        ->and($mortgage)->name->toBe('753 Radiant Dr Mortgage')->secured_by_id->toBe($house->id)->flotilla_id->toBe($flotilla->id)->armada_id->toBe($armada->id);
});

it('launches a flotilla owned outright', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flotillas.store'), flotillaPayload(['loan' => null]))->assertSessionHasNoErrors();

    expect(Holding::query()->count())->toBe(1);
});

it('refuses a flotilla it cannot make sense of', function (Closure $overrides, string $field) {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flotillas.store'), flotillaPayload($overrides()))->assertSessionHasErrors($field);

    expect(Flotilla::query()->count())->toBe(0);
})->with([
    'no name' => [fn () => ['name' => ''], 'name'],
    'no property' => [fn () => ['asset' => null], 'asset'],
    'a loan that is no loan against a house' => [fn () => ['loan' => ['type' => 'credit_card', 'balance' => 100]], 'loan.type'],
    'another user\'s armada' => [fn () => ['armada_id' => Armada::factory()->create()->id], 'armada_id'],
]);

// The fleet page

it('lists a flotilla on its own and leaves its holdings out of the assets and liabilities, but not out of net worth', function () {
    $user = User::factory()->create();
    rental($user);
    Holding::factory()->create(['user_id' => $user->id, 'balance' => 5000]);

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page
            ->has('assets', 1)
            ->has('liabilities', 0)
            ->has('flotillas', 1)
            ->where('flotillas.0.name', '753 Radiant Dr')
            ->where('flotillas.0.value', 310000)
            ->where('flotillas.0.owed', 220000)
            ->where('flotillas.0.equity', 90000)
            ->where('flotillas.0.monthly_income', 1800)
            ->where('flotillas.0.monthly_expenses', 180)
            ->where('flotillas.0.loan_payments', 1700)
            // 1,800 in, less 180 of costs and 1,700 of loan payments.
            ->where('flotillas.0.cash_flow', -80)
            ->where('totals.net_worth', 95000)
            // The tables' totals leave the property and its loan to Real Estate.
            ->where('listed.assets', 5000)
            ->where('listed.liabilities', 0));
});

it('shows a flotilla\'s page with its holdings, income and costs', function () {
    $user = User::factory()->create();
    $rental = rental($user);

    $this->actingAs($user)->get(route('finance.flotillas.show', $rental['flotilla']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Flotilla')
            ->where('flotilla.asset.id', $rental['house']->id)
            ->where('flotilla.loans.0.id', $rental['mortgage']->id)
            ->has('flows', 2)
            ->where('flows.0.name', 'Rent')
            // 1,800 in, 180 to the manager, 1,700 to the mortgage: -80 a
            // month, -960 a year on 310,000.
            ->where('flotilla.cash_yield', -0.31));
});

it('measures a flotilla\'s yearly return on the equity in it, on its page and the fleet\'s', function () {
    $user = User::factory()->create();
    ['flotilla' => $flotilla] = rental($user);

    // On $90,000 of equity: 310,000 × 3.5%; 12 × (1,700 − 220,000 × 7% / 12); 12 × (1,800 − 180 − 1,700).
    $expected = ['total' => 16.54, 'appreciation' => 12.06, 'principal' => 5.56, 'cash_flow' => -1.07];

    $this->actingAs($user)->get(route('finance.flotillas.show', $flotilla))
        ->assertInertia(fn ($page) => $page->where('flotilla.return_on_equity', $expected));
    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page->where('flotillas.0.return_on_equity', $expected));
});

it('takes vacancy off the return on equity and the income debt is measured against, and the manager\'s fee with it', function () {
    $user = User::factory()->create();
    ['flotilla' => $flotilla] = rental($user);
    $flotilla->update(['vacancy_rate' => 5]);

    // $90 of the $1,800 rent is lost, and $9 of the fee on it is not paid: 12 × (−80 − 90 + 9) on $90,000.
    $this->actingAs($user)->get(route('finance.flotillas.show', $flotilla))
        ->assertInertia(fn ($page) => $page
            ->where('flotilla.cash_flow', -80)
            ->where('flotilla.return_on_equity.cash_flow', -2.15)
            ->where('flotilla.return_on_equity.total', 15.46));

    // $1,700 of payments out of $1,710.
    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page
            ->where('flotillas.0.return_on_equity.total', 15.46)
            ->where('summary.debt', ['ratio' => 99.4, 'payments' => 1700, 'income' => 1710]));
});

it('counts a loan growing under an interest shortfall against the return on equity', function () {
    $user = User::factory()->create();
    ['flotilla' => $flotilla, 'mortgage' => $mortgage] = rental($user);
    $mortgage->saveDetails(['monthly_contribution' => 0]);

    // A year's interest, 220,000 × 7%, on $90,000 of equity.
    $this->actingAs($user)->get(route('finance.flotillas.show', $flotilla))
        ->assertInertia(fn ($page) => $page->where('flotilla.return_on_equity.principal', -17.11));
});

it('gives no return on equity when nothing is left of it', function () {
    $user = User::factory()->create();
    ['flotilla' => $flotilla, 'house' => $house] = rental($user);
    $house->update(['balance' => 220000]);

    $this->actingAs($user)->get(route('finance.flotillas.show', $flotilla))
        ->assertInertia(fn ($page) => $page->where('flotilla.return_on_equity', null));
});

it('will not show, change or remove another user\'s flotilla', function (string $method, string $route) {
    $flotilla = Flotilla::factory()->create();

    $this->actingAs(User::factory()->create())->{$method}(route($route, $flotilla), ['name' => 'Mine', 'members' => 'delete'])->assertNotFound();

    expect($flotilla->fresh())->not->toBeNull()->name->not->toBe('Mine');
})->with([
    ['get', 'finance.flotillas.show'],
    ['patch', 'finance.flotillas.update'],
    ['delete', 'finance.flotillas.destroy'],
]);

// Editing

it('renames what is named for it and moves everything in it to its armada', function () {
    $user = User::factory()->create();
    $rental = rental($user);
    $rental['mortgage']->update(['name' => 'Chase loan']);
    $armada = Armada::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->patch(route('finance.flotillas.update', $rental['flotilla']), ['name' => '753 Radiant Drive', 'armada_id' => $armada->id])->assertSessionHasNoErrors();

    expect($rental['flotilla']->fresh())->name->toBe('753 Radiant Drive')->armada_id->toBe($armada->id)
        ->and($rental['house']->fresh())->name->toBe('753 Radiant Drive')->armada_id->toBe($armada->id)
        ->and($rental['mortgage']->fresh())->name->toBe('Chase loan')->armada_id->toBe($armada->id);
});

it('renames only what is named for it, not what merely starts with the same letters', function () {
    $user = User::factory()->create();
    $rental = rental($user);
    $lot = Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id, 'flotilla_id' => $rental['flotilla']->id, 'name' => '753 Radiant Drive lot']);

    $this->actingAs($user)->patch(route('finance.flotillas.update', $rental['flotilla']), ['name' => 'Radiant house', 'armada_id' => null])->assertSessionHasNoErrors();

    expect($rental['house']->fresh()->name)->toBe('Radiant house')
        ->and($rental['mortgage']->fresh()->name)->toBe('Radiant house Mortgage')
        ->and($lot->fresh()->name)->toBe('753 Radiant Drive lot');
});

it('adds a loan to a flotilla secured against its property and in its armada, whatever was sent', function () {
    $user = User::factory()->create();
    $rental = rental($user, Armada::factory()->create(['user_id' => $user->id]));
    $other = Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('finance.fleet.store'), [
        'type' => 'heloc', 'name' => 'HELOC', 'balance' => 15000, 'annual_rate' => 8.5, 'monthly_contribution' => 200, 'credit_limit' => 50000,
        'flotilla_id' => $rental['flotilla']->id, 'secured_by_id' => $other->id, 'armada_id' => null,
    ])->assertSessionHasNoErrors()->assertRedirect(route('finance.flotillas.show', $rental['flotilla']));

    expect(Holding::query()->where('type', 'heloc')->sole())
        ->flotilla_id->toBe($rental['flotilla']->id)
        ->secured_by_id->toBe($rental['house']->id)
        ->armada_id->toBe($rental['flotilla']->armada_id)
        ->credit_limit->toEqual(50000);
});

it('keeps a holding in its flotilla through an edit that does not mention it', function () {
    $user = User::factory()->create();
    $rental = rental($user);

    $this->actingAs($user)->patch(route('finance.fleet.update', $rental['mortgage']), [
        'type' => 'mortgage', 'name' => '753 Radiant Dr Mortgage', 'balance' => 219000, 'annual_rate' => 7, 'monthly_contribution' => 1700, 'secured_by_id' => null,
    ])->assertSessionHasNoErrors();

    expect($rental['mortgage']->fresh())->flotilla_id->toBe($rental['flotilla']->id)->secured_by_id->toBe($rental['house']->id);
});

it('refuses a holding a flotilla cannot take', function (Closure $payload, string $field) {
    $user = User::factory()->create();
    $rental = rental($user);

    $this->actingAs($user)->post(route('finance.fleet.store'), [
        'name' => 'Something', 'balance' => 100, 'annual_rate' => 1, 'monthly_contribution' => 0, ...$payload($rental),
    ])->assertSessionHasErrors($field);
})->with([
    'a second property' => [fn (array $rental) => ['type' => 'real_estate', 'flotilla_id' => $rental['flotilla']->id], 'flotilla_id'],
    'a type the kind does not take' => [fn (array $rental) => ['type' => 'credit_card', 'flotilla_id' => $rental['flotilla']->id], 'type'],
    'another user\'s flotilla' => [fn () => ['type' => 'mortgage', 'flotilla_id' => Flotilla::factory()->create()->id], 'flotilla_id'],
]);

// Removing

it('ungroups a flotilla and keeps everything that was in it', function () {
    $user = User::factory()->create();
    $rental = rental($user);

    $this->actingAs($user)->delete(route('finance.flotillas.destroy', $rental['flotilla']), ['members' => 'ungroup'])
        ->assertRedirect(route('finance.fleet'));

    expect(Flotilla::query()->count())->toBe(0)
        ->and($rental['house']->fresh()->flotilla_id)->toBeNull()
        ->and($rental['mortgage']->fresh())->flotilla_id->toBeNull()->secured_by_id->toBe($rental['house']->id)
        ->and(Flow::query()->count())->toBe(2);
});

it('deletes a flotilla with everything in it, keeping an expense elsewhere that was a share of its rent', function () {
    $user = User::factory()->create();
    $rental = rental($user);
    $elsewhere = Flow::factory()->create(['user_id' => $user->id, 'name' => 'Bookkeeping', 'percent_of_id' => $rental['rent']->id, 'percent' => 5]);

    $this->actingAs($user)->delete(route('finance.flotillas.destroy', $rental['flotilla']), ['members' => 'delete'])
        ->assertRedirect(route('finance.fleet'));

    expect(Flotilla::query()->count())->toBe(0)
        ->and(Holding::query()->count())->toBe(0)
        ->and(Flow::query()->pluck('name')->all())->toBe(['Bookkeeping'])
        ->and($elsewhere->fresh())->percent_of_id->toBeNull()->amount->toEqual(90);
});

it('asks what to do with what is in a flotilla before removing it', function (array $sent) {
    $user = User::factory()->create();
    $rental = rental($user);

    $this->actingAs($user)->delete(route('finance.flotillas.destroy', $rental['flotilla']), $sent)->assertSessionHasErrors('members');

    expect(Flotilla::query()->count())->toBe(1);
})->with([
    'nothing' => [[]],
    'something else' => [['members' => 'sink']],
]);

// Elsewhere

it('lists a flotilla\'s income and costs as one line each on income & expenses, its loan payments counted in', function () {
    $user = User::factory()->create();
    $rental = rental($user);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Netflix', 'amount' => 100]);

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            ->has('income', 1)
            ->where('income.0.is_flotilla', true)
            ->where('income.0.flotilla_id', $rental['flotilla']->id)
            ->where('income.0.name', '753 Radiant Dr')
            ->where('income.0.monthly_amount', 1800)
            ->has('expenses', 2)
            ->where('expenses.0.name', 'Netflix')
            ->where('expenses.1.is_flotilla', true)
            ->where('expenses.1.items_count', 2)
            ->where('expenses.1.loan_payments', 1700)
            ->where('expenses.1.current_monthly_amount', 1880)
            ->where('cashflow.income', 1800)
            ->where('cashflow.expenses', 1980)
            ->where('cashflow.net', fn ($net) => abs($net - (1800 - $page->toArray()['props']['cashflow']['taxes'] - 1980)) < 0.01)
            ->where('expenses_by_category.0', ['label' => 'Loan payments', 'value' => 1700]));
});

it('takes a rental flotilla\'s costs and loan payments off the top of what the household has to spend', function () {
    $user = User::factory()->create();
    rental($user);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Netflix', 'amount' => 100]);

    $this->actingAs($user)->get(route('finance.household'))
        ->assertInertia(fn ($page) => $page
            // The manager's 10% of the rent, and the mortgage payment.
            ->where('base.properties', 1880)
            ->where('split.0.amount', 0)
            ->where('split.1.amount', 100)
            ->where('categories', [['label' => 'Subscriptions', 'value' => 100]]));
});

it('counts the loan payments of a flotilla that earns no rent as a need', function () {
    $user = User::factory()->create();
    $rental = rental($user);
    $rental['rent']->delete();

    $this->actingAs($user)->get(route('finance.household'))
        ->assertInertia(fn ($page) => $page
            ->where('base.properties', 0)
            ->where('split.0.amount', 1700)
            ->where('categories.0', ['label' => 'Loan payments', 'value' => 1700]));
});

it('offers a flotilla as one choice of what a flow belongs to, which hangs it off the asset', function () {
    $user = User::factory()->create();
    $rental = rental($user);
    $rental['house']->update(['name' => 'The house']);
    $savings = Holding::factory()->create(['user_id' => $user->id, 'name' => 'Savings']);

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            ->where('holdings', [
                ['id' => $rental['house']->id, 'name' => '753 Radiant Dr'],
                ['id' => $savings->id, 'name' => 'Savings'],
            ]));
});
