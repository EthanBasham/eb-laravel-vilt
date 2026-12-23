<?php

use App\Models\Finance\Armada;
use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookHolding;
use App\Models\Finance\Profile;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Services\Finance\ConversionBoard;
use App\Services\Finance\Fleet;
use App\Services\Finance\FleetLedger;
use App\Services\Finance\GuestFleet;
use App\Services\Finance\WithdrawalBoard;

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
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Checking', 'balance' => 10000, 'annual_rate' => 0]);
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

    expect($copy->paymentAccount)->user_id->toBe($guest->id)->type->toBe('checking');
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

// Projecting it

/**
 * Nine payments of $500 by September, then $3,000 owed from October's on:
 * three this year and three the next, unless the outlook says otherwise.
 */
it('counts a loan in an outlook until it is paid off, on the outlook\'s own terms', function (array $setting, array $paid) {
    ['user' => $user, 'loan' => $loan] = carLoan();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    OutlookHolding::query()->create(['outlook_id' => $outlook->id, 'holding_id' => $loan->id, ...$setting]);

    $page = $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))->assertOk()->inertiaProps();

    expect(array_slice(array_column($page['totals'], 'expenses'), 0, 3))->toEqual($paid)
        ->and($page['expenses'])->toHaveCount(1)
        ->and($page['expenses'][0])->toMatchArray(['is_loan' => true, 'name' => 'Car loan payment', 'total' => array_sum($paid)])
        ->and($page['summary']['net'])->toEqual(-array_sum($paid));
})->with([
    'as entered' => [[], [6000, 1500, 0]],
    'a larger payment' => [['monthly_contribution' => 1000], [7500, 0, 0]],
    'a balance pinned to nothing' => [['overrides' => [2026 => 0]], [6000, 0, 0]],
    'a balance pinned higher' => [['overrides' => [2026 => 2000]], [6000, 2000, 0]],
]);

it('charges interest at the outlook\'s rate', function () {
    ['loan' => $loan] = carLoan(['balance' => 500]);

    // October's payment leaves the $5 a month's interest at 12% added.
    expect($loan->paymentsByYear(2026, ['annual_rate' => 12]))->toEqualWithDelta([2026 => 4500 + 500 + 5 * 1.01], 0.001);
});

it('counts escrow beside principal and interest once, and on after the loan is paid off', function () {
    ['user' => $user, 'loan' => $loan] = carLoan(['type' => 'mortgage']);
    $loan->saveEscrow([['from' => null, 'amount' => 100]]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'inflation_rate' => 0]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))->assertInertia(fn ($page) => $page
        ->has('expenses', 2)
        ->where('totals.0.expenses', 7200)
        ->where('totals.2.expenses', 1200));
});

it('stops a loan\'s payments at a glance once it is paid off, agreeing with the outlook compared', function () {
    ['user' => $user] = carLoan();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);

    foreach ([2026 => 6000, 2027 => 1500, 2028 => 0] as $year => $paid) {
        $glance = $this->actingAs($user)->get(route('finance.glance.month', ['year' => $year, 'month' => 1, 'outlook' => $outlook->id]))->inertiaProps()['year_glance'];

        expect($glance['summary']['expenses'])->toEqual($paid)
            ->and($glance['summary']['compare']['expenses'])->toEqual($paid);
    }
});

it('counts a loan in its armada\'s projection', function () {
    ['user' => $user, 'loan' => $loan] = carLoan();
    $armada = Armada::factory()->create(['user_id' => $user->id]);
    $loan->update(['armada_id' => $armada->id]);

    $this->actingAs($user)->get(route('finance.armadas.show', $armada))
        ->assertInertia(fn ($page) => $page->where('projection.1.expenses', 1500)->where('projection.2.expenses', 0));
});

it('spends on a loan in the retirement tabs until it is paid off', function () {
    ['user' => $user] = carLoan();
    $withdrawal = WithdrawalStrategy::factory()->create(['user_id' => $user->id]);
    $conversion = ConversionStrategy::factory()->reported()->create(['user_id' => $user->id]);

    $withdrawals = app(WithdrawalBoard::class)->for($user)['strategies']->firstWhere('id', $withdrawal->id)['rows'];

    expect(array_slice(array_column($withdrawals, 'expenses'), 0, 3))->toEqual([6000, 1500, 0]);

    $board = app(ConversionBoard::class);
    ['world' => $world, 'years' => $years] = $board->context($user);
    $rows = $board->simulate($conversion, $world, $years[$conversion->reportEntries()->sole()->id])['rows'];

    expect(array_slice(array_column($rows, 'expenses'), 0, 3))->toEqual([6000, 1500, 0]);
});

it('leaves a loan\'s payment alone when a market\'s prices run ahead', function () {
    ['user' => $user] = carLoan();
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 100, 'frequency' => 'monthly', 'annual_growth_rate' => 0]);
    $conversion = ConversionStrategy::factory()->reported()->create(['user_id' => $user->id]);

    $board = app(ConversionBoard::class);
    ['world' => $world, 'years' => $years] = $board->context($user);
    $steps = count($years[$conversion->reportEntries()->sole()->id]);
    $rows = $board->simulate($conversion, $world, $years[$conversion->reportEntries()->sole()->id], ['shocks' => array_fill(0, $steps, 0.0), 'inflation' => array_fill(0, $steps, 10.0)])['rows'];

    // $1,200 of spending up 10%; the $1,500 left on the loan as it was.
    expect($rows[1]['expenses'])->toEqual(1320 + 1500);
});

it('counts this month\'s payment, still to come, towards the payoff', function () {
    ['loan' => $loan] = carLoan();

    // Six payments of $500 from the 20th of this month: October to March.
    expect($loan->payoff['on'])->toBe('2027-03-01');

    $this->travelTo('2026-10-25 09:00:00');

    // October's made: November to April.
    expect($loan->fresh()->payoff['on'])->toBe('2027-04-01');
});
