<?php

use App\Models\Finance\Flotilla;
use App\Models\Finance\Holding;
use App\Models\Finance\LoanRecord;
use App\Models\User;
use App\Services\Finance\GuestFleet;

beforeEach(fn () => test()->travelTo('2026-10-15 09:00:00'));

/**
 * A $100,000 mortgage at 12%, interest-only at $1,000 a month, closed and
 * first paid as given.
 *
 * @param  array<string, mixed>  $overrides
 */
function datedLoan(string $closedOn, string $firstPaymentOn, array $overrides = []): Holding
{
    $loan = Holding::factory()->liability()->create(['name' => 'Elm mortgage', 'balance' => 100000, 'annual_rate' => 12, 'monthly_contribution' => 1000, ...$overrides]);
    $loan->currentLoan()->update(['closed_on' => $closedOn, 'first_payment_on' => $firstPaymentOn, 'amount' => 100000, 'term_months' => 360]);

    return $loan->fresh();
}

/**
 * @return array<string, mixed>
 */
function datedLoanPayload(array $overrides = []): array
{
    return [
        'type' => 'mortgage', 'name' => 'Elm mortgage', 'balance' => 90000, 'annual_rate' => 6, 'monthly_contribution' => 600,
        'closed_on' => '2024-01-12', 'first_payment_on' => '2024-03-01', 'amount' => 100000, 'term_months' => 360, ...$overrides,
    ];
}

// Recording it

it('saves a loan as it was taken out, and keeps it through an edit that does not send it', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.fleet.store'), datedLoanPayload())->assertSessionHasNoErrors();
    $loan = Holding::query()->onlyOwnedBy($user)->sole();

    $this->actingAs($user)->patch(route('finance.fleet.update', $loan), ['type' => 'mortgage', 'name' => 'Elm mortgage', 'balance' => 80000])->assertSessionHasNoErrors();

    expect($loan->refresh()->balance)->toEqual(80000)
        ->and($loan->loanRecords()->sole()->props)->toMatchArray(['amount' => 100000.0, 'term_months' => 360, 'closed_on' => '2024-01-12', 'first_payment_on' => '2024-03-01']);
});

it('saves it for the loan a flotilla is launched with', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flotillas.store'), [
        'kind' => 'real_estate', 'name' => 'Elm', 'asset' => ['balance' => 200000, 'annual_rate' => 3], 'loan' => datedLoanPayload(),
    ])->assertSessionHasNoErrors();

    expect(Holding::query()->onlyOwnedBy($user)->where('side', 'liability')->sole()->currentLoan()->closed_on->toDateString())->toBe('2024-01-12');
});

it('refuses dates that cannot be', function (array $overrides, string $field) {
    $this->actingAs(User::factory()->create())->post(route('finance.fleet.store'), datedLoanPayload($overrides))->assertSessionHasErrors($field);
})->with([
    'closing yet to come' => [['closed_on' => '2026-11-01', 'first_payment_on' => '2027-01-01'], 'closed_on'],
    'paid before it closed' => [['first_payment_on' => '2024-01-01'], 'first_payment_on'],
    'no first payment' => [['first_payment_on' => null], 'first_payment_on'],
    'no closing' => [['closed_on' => null], 'closed_on'],
]);

it('keeps it only on a loan that is borrowed once', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.fleet.store'), datedLoanPayload(['type' => 'credit_card']))->assertSessionHasNoErrors();

    expect(LoanRecord::query()->count())->toBe(0)
        ->and(Holding::query()->onlyOwnedBy($user)->sole())->annual_rate->toEqual(6)->monthly_contribution->toEqual(600);
});

it('keeps the loan\'s closing before its refinances\', from either side', function () {
    $loan = datedLoan('2024-01-12', '2024-03-01');
    $refinance = ['first_payment_on' => '2026-05-01', 'payoff_amount' => 100000, 'amount' => 100000, 'annual_rate' => 6, 'payment' => 600];

    $this->actingAs($loan->user)->post(route('finance.loan-records.store', $loan), [...$refinance, 'closed_on' => '2023-12-01'])->assertSessionHasErrors('closed_on');
    $this->actingAs($loan->user)->post(route('finance.loan-records.store', $loan), [...$refinance, 'closed_on' => '2026-03-24'])->assertSessionHasNoErrors();
    $this->actingAs($loan->user)->patch(route('finance.loan-records.update', $loan->loanRecords()->first()), ['closed_on' => '2026-03-25', 'first_payment_on' => '2026-05-01', 'annual_rate' => 12, 'payment' => 1000])->assertSessionHasErrors('closed_on');
    $this->actingAs($loan->user)->patch(route('finance.fleet.update', $loan), datedLoanPayload())->assertSessionHasErrors('closed_on');
});

// One record each

it('saves the loan\'s form to its latest record and leaves the original as it was', function () {
    $loan = datedLoan('2024-01-12', '2024-03-01');
    LoanRecord::factory()->of($loan)->create(['closed_on' => '2026-03-24', 'first_payment_on' => '2026-05-01', 'annual_rate' => 7, 'payment' => 700]);

    $this->actingAs($loan->user)->patch(route('finance.fleet.update', $loan), datedLoanPayload(['closed_on' => '2026-03-25', 'first_payment_on' => '2026-05-01', 'amount' => 95000]))->assertSessionHasNoErrors();

    [$original, $refinance] = $loan->fresh()->loanRecords->all();

    expect($refinance)->annual_rate->toEqual(6)->payment->toEqual(600)->amount->toEqual(95000)
        ->and($refinance->closed_on->toDateString())->toBe('2026-03-25')
        ->and($original)->annual_rate->toEqual(12)->payment->toEqual(1000)->amount->toEqual(100000)
        ->and($original->closed_on->toDateString())->toBe('2024-01-12')
        // No second copy of either on the holding.
        ->and($loan->fresh()->getRawOriginal('annual_rate'))->toBeNull()
        ->and($loan->fresh()->getRawOriginal('monthly_contribution'))->toBeNull();
});

it('corrects the original loan in one place, which what its refinance replaced follows', function () {
    $loan = datedLoan('2024-01-12', '2024-03-01');
    LoanRecord::factory()->of($loan)->create(['closed_on' => '2026-03-24', 'first_payment_on' => '2026-05-01', 'annual_rate' => 7, 'payment' => 700]);

    $this->actingAs($loan->user)->patch(route('finance.loan-records.update', $loan->loanRecords()->first()), [
        'closed_on' => '2024-01-12', 'first_payment_on' => '2024-03-01', 'amount' => 100000, 'annual_rate' => 11, 'payment' => 950, 'term_months' => 360,
    ])->assertSessionHasNoErrors();

    $this->actingAs($loan->user)->get(route('finance.fleet.show', $loan))->assertInertia(fn ($page) => $page
        ->where('history.0.old_rate', 11)->where('history.0.old_payment', 950)
        ->where('history.1.annual_rate', 11)
        ->where('holding.annual_rate', 7)->where('holding.monthly_contribution', 700));
});

it('refuses to blank a refinance\'s dates from the loan\'s form, or to make it a card', function () {
    $loan = datedLoan('2024-01-12', '2024-03-01');
    LoanRecord::factory()->of($loan)->create(['closed_on' => '2026-03-24', 'first_payment_on' => '2026-05-01']);

    $this->actingAs($loan->user)->patch(route('finance.fleet.update', $loan), datedLoanPayload(['closed_on' => null, 'first_payment_on' => null, 'amount' => null]))->assertSessionHasErrors(['closed_on', 'first_payment_on', 'amount']);
    $this->actingAs($loan->user)->patch(route('finance.fleet.update', $loan), datedLoanPayload(['type' => 'credit_card']))->assertSessionHasErrors('type');

    expect($loan->loanRecords()->count())->toBe(2);
});

it('will not remove the original loan, nor say anything of another user\'s', function () {
    $loan = datedLoan('2024-01-12', '2024-03-01');
    $payload = ['closed_on' => '2023-12-01', 'first_payment_on' => '2024-02-01', 'annual_rate' => 6, 'payment' => 600, 'amount' => 100000, 'payoff_amount' => 100000];

    $this->actingAs($loan->user)->delete(route('finance.loan-records.destroy', $loan->currentLoan()))->assertNotFound();
    $this->actingAs(User::factory()->create())->post(route('finance.loan-records.store', $loan), $payload)->assertNotFound();

    expect($loan->loanRecords()->count())->toBe(1);
});

it('gives a card no refinances', function () {
    $card = Holding::factory()->liability('credit_card')->create();

    $this->actingAs($card->user)->post(route('finance.loan-records.store', $card), [
        'closed_on' => '2026-03-24', 'first_payment_on' => '2026-05-01', 'annual_rate' => 6, 'payment' => 600, 'amount' => 1000, 'payoff_amount' => 1000,
    ])->assertNotFound();
});

// Its history

it('ends a flotilla\'s loan history with the loan as it was taken out', function () {
    $flotilla = Flotilla::factory()->create();
    $loan = datedLoan('2024-01-12', '2024-03-01', ['user_id' => $flotilla->user_id, 'flotilla_id' => $flotilla->id]);
    $loan->syncEscrow(200);
    LoanRecord::factory()->of($loan)->create(['closed_on' => '2026-03-24', 'first_payment_on' => '2026-05-01', 'annual_rate' => 6, 'payment' => 600]);

    $history = $this->actingAs($flotilla->user)->get(route('finance.flotillas.show', $flotilla))->assertOk()->inertiaProps()['history'];

    expect(array_column($history, 'kind'))->toBe(['refinance', 'original'])
        ->and($history[1])->toMatchArray(['on' => '2024-01-12', 'first_payment_on' => '2024-03-01', 'amount' => 100000, 'term_months' => 360, 'annual_rate' => 12, 'payment' => 1000, 'escrow' => 200]);
});

it('lists the original loan with nothing recorded, but none for a card', function (string $type, int $entries) {
    $loan = Holding::factory()->liability($type)->create();

    $this->actingAs($loan->user)->get(route('finance.fleet.show', $loan))->assertInertia(fn ($page) => $page->has('history', $entries));
})->with(['mortgage' => ['mortgage', 1], 'credit card' => ['credit_card', 0]]);

// What the dates change

it('pays nothing before the first payment, escrow included', function () {
    $loan = datedLoan('2026-06-10', '2026-08-01');
    $loan->syncEscrow(200);

    expect($loan->landingIn(now()->setDate(2026, 7, 1))['amount'])->toEqual(0)
        ->and($loan->landingIn(now()->setDate(2026, 8, 1))['amount'])->toEqual(1200)
        ->and($loan->paymentsByYear(2026))->toEqualWithDelta([2026 => 5000], 0.01);
});

it('charges no interest before it closed, nor counts payments before the first', function (string $closedOn, string $firstPaymentOn, array $interest) {
    expect(datedLoan($closedOn, $firstPaymentOn)->interestByYear(2027))->toEqualWithDelta($interest, 0.01);
})->with([
    // $1,000 a month from January.
    'closed in an earlier year' => ['2024-01-12', '2024-03-01', [2026 => 12000, 2027 => 12000]],
    // July to December, with July's $1,000 unpaid and charged on after.
    'closed this year' => ['2026-06-10', '2026-08-01', [2026 => 6051.01, 2027 => 12000]],
]);

it('starts counting down to payoff from a first payment yet to come', function () {
    $loan = datedLoan('2026-10-10', '2026-12-01', ['balance' => 1000, 'annual_rate' => 0, 'monthly_contribution' => 500]);

    expect($loan->payoff['on'])->toBe('2027-01-01')
        ->and($loan->paymentsByYear(2027))->toEqual([2026 => 500.0, 2027 => 500.0]);
});

it('scales the amount borrowed in the guest\'s copy', function () {
    $loan = datedLoan('2024-01-12', '2024-03-01');
    $guest = User::factory()->create();

    app(GuestFleet::class)->copy($loan->user, $guest, 0.5);

    expect(Holding::query()->onlyOwnedBy($guest)->sole()->currentLoan()->amount)->not->toEqual(100000)->toBeGreaterThan(0);
});
