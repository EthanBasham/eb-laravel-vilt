<?php

use App\Models\Finance\Armada;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\FleetLedger;
use App\Services\Finance\GuestFleet;

beforeEach(fn () => test()->travelTo('2026-10-15 09:00:00'));

/**
 * A car loan of $3,000 at no interest, $500 a month on the 20th, and $10,000
 * in checking.
 *
 * @return array{user: User, loan: Holding, checking: Holding}
 */
function carLoan(array $loan = []): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 0]);
    $checking = Holding::factory()->ofType('cash')->create(['user_id' => $user->id, 'name' => 'Checking', 'balance' => 10000, 'annual_rate' => 0]);
    $loan = Holding::factory()->liability('auto_loan')->create([
        'user_id' => $user->id, 'name' => 'Car loan', 'balance' => 3000, 'annual_rate' => 0, 'monthly_contribution' => 500, 'payment_day' => 20, ...$loan,
    ]);

    return compact('user', 'loan', 'checking');
}

/**
 * @return array<string, mixed>
 */
function carLoanPayload(Holding $loan, array $overrides = []): array
{
    return [...$loan->only(['type', 'name', 'balance', 'annual_rate', 'monthly_contribution', 'payment_day']), ...$overrides];
}

// The account it is paid from

it('is paid from no account until one is chosen, and keeps it through an edit that does not send one', function () {
    ['user' => $user, 'loan' => $loan, 'checking' => $checking] = carLoan();

    $this->actingAs($user)->patch(route('finance.fleet.update', $loan), carLoanPayload($loan))->assertSessionHasNoErrors();
    expect($loan->fresh()->payment_account_id)->toBeNull();

    $this->actingAs($user)->patch(route('finance.fleet.update', $loan), carLoanPayload($loan, ['payment_account_id' => $checking->id]))->assertSessionHasNoErrors();
    $this->actingAs($user)->patch(route('finance.fleet.update', $loan), carLoanPayload($loan))->assertSessionHasNoErrors();
    expect($loan->fresh()->payment_account_id)->toBe($checking->id);
});

it('refuses to be paid from another user\'s account, a debt, or an account made of others', function (Closure $account, string $message) {
    ['user' => $user, 'loan' => $loan] = carLoan();

    $this->actingAs($user)->patch(route('finance.fleet.update', $loan), carLoanPayload($loan, ['payment_account_id' => $account($user)->id]))
        ->assertSessionHasErrors(['payment_account_id' => $message]);
})->with([
    'another user\'s' => [fn () => Holding::factory()->ofType('cash')->create(), 'The selected payment account id is invalid.'],
    'a debt' => [fn (User $user) => Holding::factory()->liability()->create(['user_id' => $user->id]), 'The selected payment account id is invalid.'],
    'made of others' => [function (User $user) {
        $outer = Holding::factory()->retirement()->create(['user_id' => $user->id]);
        Holding::factory()->inside($outer)->create();

        return $outer;
    }, 'Pick one of the accounts inside it.'],
]);

it('leaves the account on its payment day, escrow and all', function () {
    ['user' => $user, 'loan' => $loan, 'checking' => $checking] = carLoan(['type' => 'mortgage']);

    $this->actingAs($user)->patch(route('finance.fleet.update', $loan), carLoanPayload($loan, ['payment_account_id' => $checking->id, 'escrow' => 100]))->assertSessionHasNoErrors();

    $cash = $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))->assertOk()->inertiaProps()['month_glance']['cash'];
    $balances = collect($cash['accounts'][0]['series'])->pluck('balance', 'date');

    expect($balances['2026-10-19'])->toEqual(10000)
        ->and($balances['2026-10-20'])->toEqual(9400);
});

it('comes out of the account in the projections until the loan is paid off, and only when one is named', function (bool $isNamed, float $left) {
    ['user' => $user, 'loan' => $loan, 'checking' => $checking] = carLoan();
    $loan->update(['payment_account_id' => $isNamed ? $checking->id : null]);

    $fleet = app(Fleet::class);
    $run = app(FleetLedger::class)->run($fleet->leaves($fleet->holdings($user)), [2026, 2027]);

    expect($run['holdings'][$loan->id][1]['end'])->toEqual(0)
        ->and($run['holdings'][$checking->id][1]['end'])->toEqual($left);
})->with(['named' => [true, 7000.0], 'not named' => [false, 10000.0]]);

it('counts what the account cannot cover as unfunded', function () {
    ['user' => $user, 'loan' => $loan, 'checking' => $checking] = carLoan();
    $loan->update(['payment_account_id' => $checking->id]);
    $checking->update(['balance' => 1200]);

    $fleet = app(Fleet::class);
    $year = app(FleetLedger::class)->run($fleet->leaves($fleet->holdings($user)), [2026])['holdings'][$checking->id][0];

    expect($year)->end->toEqual(0)->unfunded->toEqual(1800);
});

it('copies the account to the guest fleet as the guest\'s own', function () {
    ['user' => $user, 'loan' => $loan, 'checking' => $checking] = carLoan();
    $loan->update(['payment_account_id' => $checking->id]);
    $guest = User::factory()->create();

    app(GuestFleet::class)->copy($user, $guest, 0.5);

    $copy = Holding::query()->where('user_id', $guest->id)->where('side', 'liability')->sole();

    expect($copy->paymentAccount)->user_id->toBe($guest->id)->type->toBe('cash');
});

// Counting it

it('counts a loan in no flotilla as spending everywhere', function () {
    ['user' => $user, 'loan' => $loan] = carLoan();
    $armada = Armada::factory()->create(['user_id' => $user->id]);
    $loan->update(['armada_id' => $armada->id]);

    $this->actingAs($user)->get(route('finance.overview'))->assertInertia(fn ($page) => $page->where('cashflow.expenses', 500)->where('cashflow.net', -500));
    $this->actingAs($user)->get(route('finance.cashflow'))->assertInertia(fn ($page) => $page->where('cashflow.expenses', 500)->where('expenses.0.name', 'Car loan payment'));
    $this->actingAs($user)->get(route('finance.household'))->assertInertia(fn ($page) => $page->where('split.0.amount', 500));
    $this->actingAs($user)->get(route('finance.armadas.show', $armada))->assertInertia(fn ($page) => $page->where('cashflow.expenses', 500)->has('expenses', 1));

    $page = $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))->inertiaProps();

    expect($page['month_glance']['totals']['planned_expenses'])->toEqual(500)
        ->and($page['year_glance']['months'][9]['expenses'])->toEqual(500);
});

it('counts no payment on a loan with nothing owed', function () {
    ['user' => $user] = carLoan(['balance' => 0]);

    $this->actingAs($user)->get(route('finance.cashflow'))->assertInertia(fn ($page) => $page->where('cashflow.expenses', 0)->has('expenses', 0));
});

// Its interest

it('opens next year on the balance left after this year\'s remaining payments', function (int $paymentDay, float $nextYear) {
    // 1% of the balance a month: $10, then $5 on the $500 left after one payment.
    $loan = Holding::factory()->liability()->make(['balance' => 1000, 'annual_rate' => 12, 'monthly_contribution' => 510, 'payment_day' => $paymentDay]);
    test()->travelTo('2026-12-15 09:00:00');

    expect($loan->interestByYear(2027)[2027])->toEqualWithDelta($nextYear, 0.01);
})->with([
    // January opens on $1,000, or on the $500 December leaves.
    'this month\'s paid' => [1, 15.0],
    'this month\'s still to come' => [20, 5.0],
]);
