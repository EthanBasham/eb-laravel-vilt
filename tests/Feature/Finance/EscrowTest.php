<?php

use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\Finance\Refinance;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\TaxCalculator;

beforeEach(fn () => test()->travelTo('2026-10-15 09:00:00'));

/**
 * A let house whose mortgage is $1,000 of principal and interest, all of it
 * principal, and $200 of escrow, paid on the 1st. Rent is $2,000.
 *
 * @return array{user: User, flotilla: Flotilla|null, house: Holding, loan: Holding}
 */
function escrowedRental(bool $inFlotilla = true): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 10]);

    $flotilla = $inFlotilla ? Flotilla::factory()->create(['user_id' => $user->id, 'name' => 'Radiant']) : null;
    $house = Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id, 'flotilla_id' => $flotilla?->id, 'name' => 'Radiant', 'balance' => 300000]);
    $loan = Holding::factory()->liability()->create([
        'user_id' => $user->id, 'flotilla_id' => $flotilla?->id, 'secured_by_id' => $house->id, 'name' => 'Radiant mortgage',
        'balance' => 100000, 'annual_rate' => 0, 'monthly_contribution' => 1000, 'payment_day' => 1,
    ]);
    Flow::factory()->income('rental')->create(['user_id' => $user->id, 'holding_id' => $house->id, 'name' => 'Rent', 'amount' => 2000]);
    $loan->saveEscrow([['from' => null, 'amount' => 200]]);

    return compact('user', 'flotilla', 'house', 'loan');
}

/**
 * @return array<string, mixed>
 */
function escrowLoanPayload(Holding $loan, array $overrides = []): array
{
    return [
        ...$loan->only(['type', 'name', 'balance', 'annual_rate', 'monthly_contribution', 'payment_day', 'secured_by_id']),
        ...$overrides,
    ];
}

function escrowExpenseRows(User $user, int $year, int $month): array
{
    return test()->actingAs($user)->get(route('finance.glance.month', ['year' => $year, 'month' => $month]))->assertOk()->inertiaProps()['month_glance']['expenses'];
}

// Recording it

it('launches a flotilla with its loan\'s escrow', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flotillas.store'), [
        'name' => 'Elm St',
        'asset' => ['balance' => 300000, 'annual_rate' => 3],
        'loan' => ['type' => 'mortgage', 'balance' => 200000, 'annual_rate' => 6, 'monthly_contribution' => 1200, 'escrow' => 300],
    ])->assertSessionHasNoErrors();

    $loan = Holding::query()->where('side', 'liability')->sole();

    expect($loan)->monthly_contribution->toEqual(1200)->escrow->toEqual(300)->payment->toEqual(1500)
        ->and($loan->escrowEntries())->toEqual([['from' => null, 'amount' => 300.0]]);
});

it('starts a changed escrow this month, or in the month given, and leaves earlier months alone', function (?string $from, string $startsIn) {
    ['user' => $user, 'loan' => $loan] = escrowedRental();

    $this->actingAs($user)->patch(route('finance.fleet.update', $loan), escrowLoanPayload($loan, ['escrow' => 250, 'escrow_from' => $from, 'payment_day' => 5]))->assertSessionHasNoErrors();

    $loan = $loan->fresh();

    expect($loan->escrowEntries())->toEqual([['from' => null, 'amount' => 200.0], ['from' => $startsIn, 'amount' => 250.0]])
        ->and($loan->escrowFlows->pluck('schedule')->all())->toEqual([['day' => 5], ['day' => 5]]);
})->with([
    'no month given' => [null, '2026-10'],
    'a past month' => ['2026-02', '2026-02'],
    'a month to come' => ['2027-01', '2027-01'],
]);

it('keeps the escrow through an edit that does not send one, and drops it when the loan stops being a mortgage', function () {
    ['user' => $user, 'loan' => $loan] = escrowedRental();

    $this->actingAs($user)->patch(route('finance.fleet.update', $loan), escrowLoanPayload($loan))->assertSessionHasNoErrors();
    expect($loan->fresh()->escrow)->toEqual(200);

    $this->actingAs($user)->patch(route('finance.fleet.update', $loan), escrowLoanPayload($loan, ['type' => 'other_liability', 'escrow' => 200]))->assertSessionHasNoErrors();
    expect(Flow::query()->where('is_escrow', true)->exists())->toBeFalse();
});

it('saves what the escrow was each year, keeping the row that runs now', function () {
    ['user' => $user, 'loan' => $loan] = escrowedRental();
    $current = $loan->escrowFlows()->sole();

    $this->actingAs($user)->put(route('finance.escrow.update', $loan), ['entries' => [
        ['from' => '2026-01', 'amount' => 200],
        ['from' => null, 'amount' => 150],
        ['from' => '2025-01', 'amount' => 180],
    ]])->assertRedirect()->assertSessionHasNoErrors();

    $loan = $loan->fresh();

    expect($loan->escrowEntries())->toEqual([['from' => null, 'amount' => 150.0], ['from' => '2025-01', 'amount' => 180.0], ['from' => '2026-01', 'amount' => 200.0]])
        ->and($loan->escrowFlows->last()->id)->toBe($current->id)
        ->and($loan->escrowIn(now()->setDate(2024, 12, 1)))->toEqual(150.0)
        ->and($loan->escrowIn(now()->setDate(2025, 12, 1)))->toEqual(180.0);
});

it('refuses two amounts for one month', function (?string $month) {
    ['user' => $user, 'loan' => $loan] = escrowedRental();

    $this->actingAs($user)->put(route('finance.escrow.update', $loan), ['entries' => [['from' => $month, 'amount' => 1], ['from' => $month, 'amount' => 2]]])
        ->assertSessionHasErrors(['entries' => 'Give each month one amount, and leave only one start blank.']);
})->with(['a month' => ['2026-01'], 'no month' => [null]]);

it('answers 404 for another user\'s loan and for a holding with no escrow', function () {
    ['user' => $user, 'house' => $house, 'loan' => $loan] = escrowedRental();
    $payload = ['entries' => [['from' => null, 'amount' => 1]]];

    $this->actingAs(User::factory()->create())->put(route('finance.escrow.update', $loan), $payload)->assertNotFound();
    $this->actingAs($user)->put(route('finance.escrow.update', $house), $payload)->assertNotFound();

    expect($loan->fresh()->escrow)->toEqual(200);
});

it('will not have an escrow changed, removed or recorded as an ordinary expense', function (string $method, string $route, array $payload) {
    ['user' => $user, 'loan' => $loan] = escrowedRental();

    $this->actingAs($user)->{$method}(route($route, $loan->escrowFlows()->sole()), $payload)->assertNotFound();

    expect($loan->fresh()->escrow)->toEqual(200);
})->with([
    'changed' => ['patch', 'finance.flows.update', ['direction' => 'expense', 'category' => 'taxes', 'name' => 'Escrow', 'amount' => 1, 'frequency' => 'monthly', 'annual_growth_rate' => 0, 'taxed_portion' => 100, 'is_essential' => true]],
    'removed' => ['delete', 'finance.flows.destroy', []],
    'recorded' => ['put', 'finance.glance.actual', ['month' => '2026-10', 'amount' => 1]],
]);

// Refinancing

it('starts a refinanced loan\'s escrow at its first payment, with none in the gap, and moves it when the dates are corrected', function () {
    ['user' => $user, 'loan' => $loan] = escrowedRental();
    $payload = [
        'closed_on' => '2026-03-24', 'first_payment_on' => '2026-05-01', 'old_rate' => 8, 'old_payment' => 1000,
        'payoff_amount' => 100000, 'new_amount' => 100000, 'new_rate' => 7, 'new_payment' => 900, 'new_escrow' => 230,
    ];

    $this->actingAs($user)->post(route('finance.refinances.store', $loan), $payload)->assertSessionHasNoErrors();

    expect($loan->fresh()->escrowEntries())->toEqual([['from' => null, 'amount' => 200.0], ['from' => '2026-04', 'amount' => 0.0], ['from' => '2026-05', 'amount' => 230.0]]);

    $this->actingAs($user)->patch(route('finance.refinances.update', $loan->refinances()->sole()), [...$payload, 'closed_on' => '2026-05-20', 'first_payment_on' => '2026-07-01'])->assertSessionHasNoErrors();

    expect($loan->fresh()->escrowEntries())->toEqual([['from' => null, 'amount' => 200.0], ['from' => '2026-06', 'amount' => 0.0], ['from' => '2026-07', 'amount' => 230.0]]);
});

it('puts the old escrow back when the refinance is removed, and keeps the new one when there was none before', function (array $before, array $after) {
    ['user' => $user, 'loan' => $loan] = escrowedRental();
    $loan->saveEscrow($before);
    Refinance::record($loan, ['closed_on' => '2026-03-24', 'first_payment_on' => '2026-05-01', 'old_rate' => 8, 'old_payment' => 1000, 'payoff_amount' => 100000, 'new_amount' => 100000], 7, 900, newEscrow: 230);

    $this->actingAs($user)->delete(route('finance.refinances.destroy', $loan->refinances()->sole()))->assertRedirect();

    expect($loan->fresh()->escrowEntries())->toEqual($after);
})->with([
    'some before' => [[['from' => null, 'amount' => 200]], [['from' => null, 'amount' => 200.0]]],
    'none before' => [[], [['from' => '2026-05', 'amount' => 230.0]]],
]);

it('tells a loan\'s refinances and escrow changes as one history, newest first', function () {
    ['user' => $user, 'loan' => $loan] = escrowedRental();
    $loan->saveEscrow([['from' => null, 'amount' => 180], ['from' => '2025-02', 'amount' => 200]]);
    Refinance::record($loan, ['closed_on' => '2026-03-24', 'first_payment_on' => '2026-05-01', 'old_rate' => 8, 'old_payment' => 1000, 'payoff_amount' => 100000, 'new_amount' => 100000], 7, 900, newEscrow: 230);

    $this->actingAs($user)->get(route('finance.fleet.show', $loan))->assertInertia(fn ($page) => $page
        ->has('history', 3)
        ->where('history.0', fn ($entry) => collect($entry)->only(['kind', 'old_escrow', 'new_escrow'])->all() == ['kind' => 'refinance', 'old_escrow' => 200, 'new_escrow' => 230])
        ->where('history.1', fn ($entry) => collect($entry)->only(['kind', 'on', 'old_escrow', 'new_escrow', 'payment'])->all() == ['kind' => 'escrow', 'on' => '2025-02-01', 'old_escrow' => 180, 'new_escrow' => 200, 'payment' => 1200])
        ->where('history.2.kind', 'original'));
});

// Counting it once

it('counts a flotilla\'s escrow once, inside its loan payment', function () {
    ['user' => $user, 'flotilla' => $flotilla] = escrowedRental();

    $this->actingAs($user)->get(route('finance.flotillas.show', $flotilla))->assertInertia(fn ($page) => $page
        ->where('flotilla.loan_payments', 1200)
        ->where('flotilla.monthly_expenses', 0)
        ->where('flotilla.loans.0.payment', 1200)
        ->has('flows', 1));

    $this->actingAs($user)->get(route('finance.cashflow'))->assertInertia(fn ($page) => $page
        ->has('expenses', 1)
        ->where('expenses.0.loan_payments', 1200)
        ->where('cashflow.expenses', 1200)
        ->where('expenses_by_category', [['label' => 'Loan payments', 'value' => 1200]]));

    $this->actingAs($user)->get(route('finance.household'))->assertInertia(fn ($page) => $page
        ->where('base.properties', 1200));

    $rows = escrowExpenseRows($user, 2026, 10);

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['planned' => 1200, 'escrow' => 200])
        ->and($rows[0]['landings'][0])->toMatchArray(['on' => '2026-10-01', 'amount' => 1200]);

    $year = $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))->inertiaProps()['year_glance'];
    expect($year['months'][0]['expenses'])->toEqual(1200);
});

it('counts the escrow of a loan in no flotilla once, inside its own payment', function () {
    ['user' => $user, 'loan' => $loan] = escrowedRental(inFlotilla: false);

    $this->actingAs($user)->get(route('finance.cashflow'))->assertInertia(fn ($page) => $page
        ->has('expenses', 1)
        ->where('expenses.0', fn ($row) => collect($row)->only(['is_loan', 'holding_id', 'name', 'escrow', 'monthly_amount'])->all()
            == ['is_loan' => true, 'holding_id' => $loan->id, 'name' => 'Radiant mortgage payment', 'escrow' => 200, 'monthly_amount' => 1200])
        ->where('cashflow.expenses', 1200));

    // A rental's loan comes off the top, as in a flotilla.
    $this->actingAs($user)->get(route('finance.household'))->assertInertia(fn ($page) => $page->where('base.properties', 1200));

    expect(escrowExpenseRows($user, 2026, 10))->toHaveCount(1)
        ->sequence(fn ($row) => $row->toMatchArray(['name' => 'Radiant mortgage payment', 'planned' => 1200, 'escrow' => 200, 'flow' => null, 'is_loan' => true]));
});

// Projecting it

it('deducts the escrow from the rent, in a flotilla or not', function (bool $inFlotilla) {
    ['user' => $user] = escrowedRental($inFlotilla);

    expect(TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user))['rental_deductions'])->toEqual(2400);
})->with(['in a flotilla' => [true], 'in none' => [false]]);

it('raises the escrow with inflation but not the rest of the payment, and an amount to come only from the year it starts', function () {
    ['user' => $user, 'loan' => $loan] = escrowedRental();

    expect(escrowExpenseRows($user, 2027, 3)[0]['planned'])->toEqual(1220);

    $loan->fresh()->setEscrow(300, '2027-02');

    expect(escrowExpenseRows($user, 2027, 3)[0]['planned'])->toEqual(1300)
        ->and(escrowExpenseRows($user, 2028, 3)[0]['planned'])->toEqual(1330);
});
