<?php

use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\LoanRecord;
use App\Models\Finance\Profile;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\OutlookBoard;
use App\Services\Finance\TaxCalculator;

beforeEach(fn () => test()->travelTo('2026-10-15 09:00:00'));

/**
 * A let house whose mortgage was refinanced on April 10th: the old loan,
 * $12,000 at 12% paid interest-only ($120), was paid off; the new one is
 * $24,000 at 6%, also $120 interest-only, first paid May 1st. Half of the
 * $12,000 cash taken out went to the property, into checking. $3,600 of
 * points are spread over 360 months: $10 a month.
 *
 * Interest this year: 4 × $120 on the old loan, 8 × $120 on the new.
 *
 * @param  array<string, mixed>  $refinance
 * @param  array<string, mixed>  $original  The old loan's rate and payment, as the holding's.
 * @return array{user: User, flotilla: Flotilla, loan: Holding, checking: Holding, refinance: LoanRecord}
 */
function refinancedRental(array $refinance = [], array $original = []): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 3]);

    $flotilla = Flotilla::factory()->create(['user_id' => $user->id, 'name' => 'Radiant']);
    $house = Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'name' => 'Radiant', 'balance' => 300000]);
    $loan = Holding::factory()->liability()->create([
        'user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'secured_by_id' => $house->id,
        'name' => 'Radiant mortgage', 'balance' => 24000, 'annual_rate' => 12, 'monthly_contribution' => 120, ...$original,
    ]);
    Flow::factory()->income('rental')->create(['user_id' => $user->id, 'holding_id' => $house->id, 'name' => 'Rent', 'amount' => 2000, 'annual_growth_rate' => 0]);
    $checking = Holding::factory()->ofType('cash')->create(['user_id' => $user->id, 'name' => 'Rental savings', 'balance' => 20000, 'annual_rate' => 0]);

    $refinance = LoanRecord::factory()->of($loan)->create([
        'closed_on' => '2026-04-10', 'first_payment_on' => '2026-05-01',
        'annual_rate' => 6, 'payment' => 120, 'payoff_amount' => 12000,
        'amount' => 24000, 'term_months' => 360,
        'cash_out' => 12000, 'cash_out_rental_percent' => 50, 'account_id' => $checking->id,
        'loan_costs' => 3600,
        ...$refinance,
    ]);

    return compact('user', 'flotilla', 'loan', 'checking', 'refinance');
}

/**
 * @return array<string, mixed>
 */
function refinanceMonthPage(User $user, int $month): array
{
    return test()->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => $month]))->assertOk()->inertiaProps()['month_glance'];
}

// The loan's history

it('pays the old loan through the closing month, nothing until the first new payment, then the new one', function () {
    ['loan' => $loan] = refinancedRental(['first_payment_on' => '2026-06-01'], ['monthly_contribution' => 150]);

    expect($loan->paymentIn(now()->setDate(2026, 3, 1)))->toEqual(150.0)
        ->and($loan->paymentIn(now()->setDate(2026, 4, 1)))->toEqual(150.0)
        ->and($loan->paymentIn(now()->setDate(2026, 5, 1)))->toEqual(0.0)
        ->and($loan->paymentIn(now()->setDate(2026, 6, 1)))->toEqual(120.0);
});

it('runs a refinanced year\'s interest on the old loan to closing and the new one after', function () {
    ['loan' => $loan] = refinancedRental();

    expect($loan->interestByYear(2027))->toEqual([2026 => 1440.0, 2027 => 1440.0]);
});

it('deducts only the property\'s share of the new loan\'s interest, and its points over the term', function () {
    ['loan' => $loan] = refinancedRental();

    // 2026: 480 old + 960 × 75% new, and 8 months × $10 × 75% of points.
    // 2027: 1,440 × 75%, and 12 × $10 × 75%.
    expect($loan->rentalLoanDeductionsByYear(2027))->toEqual([2026 => 1260.0, 2027 => 1170.0]);
});

it('carries borrowed money\'s use through a later refinance', function () {
    $loan = Holding::factory()->liability()->create(['balance' => 20000]);
    $first = LoanRecord::factory()->of($loan)->create(['closed_on' => '2024-04-10', 'first_payment_on' => '2024-06-01', 'payoff_amount' => 10000, 'amount' => 20000, 'cash_out' => 10000, 'cash_out_rental_percent' => 0]);
    $second = LoanRecord::factory()->of($loan)->create(['closed_on' => '2025-04-10', 'first_payment_on' => '2025-06-01', 'payoff_amount' => 20000, 'amount' => 25000, 'cash_out' => 5000, 'cash_out_rental_percent' => 100]);

    expect($loan->rentalShares())->toEqual([$loan->loanRecords->first()->id => 1.0, $first->id => 0.5, $second->id => 0.6]);
});

it('deducts what is left of a refinance\'s points in the year a later one pays it off', function () {
    $loan = Holding::factory()->liability()->create(['balance' => 20000, 'annual_rate' => 6, 'monthly_contribution' => 100]);
    LoanRecord::factory()->of($loan)->create(['closed_on' => '2025-04-10', 'first_payment_on' => '2025-06-01', 'loan_costs' => 3600, 'term_months' => 360]);
    LoanRecord::factory()->of($loan)->create(['closed_on' => '2026-04-10', 'first_payment_on' => '2026-06-01', 'loan_costs' => 0]);

    $points = $loan->rentalLoanDeductionsByYear(2027)[2026] - $loan->interestByYear(2027)[2026];

    // Jan–Apr at $10, then 3,600 less the 11 months since June 2025.
    expect($points)->toEqualWithDelta(40 + 3600 - 110, 0.01);
});

// Taxes

it('sets the refinanced loan\'s deductions against the rent', function () {
    ['user' => $user] = refinancedRental();
    $flows = app(Fleet::class)->flows($user);

    expect(TaxCalculator::runRateAmounts($flows)['rental_deductions'])->toEqualWithDelta(1260, 0.01);

    $board = app(OutlookBoard::class);
    $year = $board->yearly($board->rows($flows, collect(), Profile::for($user)))[2027];

    expect($year['taxed']['income_only'])->toEqualWithDelta(24000 - 1170, 0.01);
});

// The glance pages

it('lists each month\'s loan payment as the loan had it then, with none in the gap', function () {
    ['user' => $user, 'flotilla' => $flotilla] = refinancedRental(['first_payment_on' => '2026-06-01'], ['monthly_contribution' => 150]);
    $loanRow = fn (int $month): ?array => collect(refinanceMonthPage($user, $month)['expenses'])->firstWhere('id', "loans-{$flotilla->id}");

    expect($loanRow(4)['planned'])->toEqual(150.0)
        ->and($loanRow(5))->toBeNull()
        ->and($loanRow(6)['planned'])->toEqual(120.0);
});

it('lands the cash taken out in its account on closing day, without counting it as income', function () {
    ['user' => $user, 'checking' => $checking] = refinancedRental();
    $this->actingAs($user)->put(route('finance.glance.settings.update'), ['account_ids' => [$checking->id]]);

    $page = refinanceMonthPage($user, 4);
    $balances = collect($page['cash']['accounts'][0]['series'])->pluck('balance', 'date');

    expect($balances['2026-04-10'] - $balances['2026-04-09'])->toEqual(12000)
        ->and($page['totals']['planned_income'])->toEqual(2000)
        ->and($page['refinances'][0])->toMatchArray(['loan_name' => 'Radiant mortgage', 'cash_out' => 12000.0, 'account_name' => 'Rental savings', 'old_payment' => 120.0, 'payment' => 120.0]);
});

it('counts the year\'s loan payments month by month', function () {
    ['user' => $user] = refinancedRental(['first_payment_on' => '2026-06-01'], ['monthly_contribution' => 150]);

    $page = $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))->assertOk()->inertiaProps()['year_glance'];
    $expenses = collect($page['months'])->pluck('expenses', 'month');

    expect($expenses['2026-04'])->toEqual(150)
        ->and($expenses['2026-05'])->toEqual(0)
        ->and($expenses['2026-06'])->toEqual(120);
});

// Recording one

it('records a refinance, whose terms the loan then reads as its own', function () {
    $user = User::factory()->create();
    $loan = Holding::factory()->liability()->create(['user_id' => $user->id, 'annual_rate' => 7, 'monthly_contribution' => 1700]);

    $this->actingAs($user)->post(route('finance.loan-records.store', $loan), [
        'closed_on' => '2026-04-10', 'first_payment_on' => '2026-06-01',
        'payoff_amount' => 200000, 'amount' => 220000, 'annual_rate' => 6.25, 'payment' => 1600, 'balance' => 219500, 'term_months' => 360,
        'cash_out' => 20000, 'cash_out_rental_percent' => null, 'loan_costs' => 2500,
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($loan->refresh())->annual_rate->toEqual(6.25)->monthly_contribution->toEqual(1600)->balance->toEqual(219500)
        ->and($loan->currentLoan())->amount->toEqual(220000)->cash_out_rental_percent->toEqual(100)
        ->and($loan->currentLoan()->previous())->annual_rate->toEqual(7)->payment->toEqual(1700);
});

it('leaves the loan\'s terms alone when an earlier refinance is recorded', function () {
    ['user' => $user, 'loan' => $loan] = refinancedRental();

    $this->actingAs($user)->post(route('finance.loan-records.store', $loan), [
        'closed_on' => '2024-04-10', 'first_payment_on' => '2024-06-01',
        'payoff_amount' => 12000, 'amount' => 12000, 'annual_rate' => 1, 'payment' => 1, 'balance' => 1,
    ])->assertSessionHasNoErrors();

    expect($loan->refresh())->annual_rate->toEqual(6)->monthly_contribution->toEqual(120)->balance->toEqual(24000)
        ->and($loan->loanRecords()->count())->toBe(3);
});

it('refuses a refinance that is not valid', function (array $input, string $field, string $message) {
    ['user' => $user, 'loan' => $loan] = refinancedRental();

    $this->actingAs($user)->post(route('finance.loan-records.store', $loan), [
        'closed_on' => '2026-08-01', 'first_payment_on' => '2026-10-01',
        'annual_rate' => 6, 'payment' => 120, 'payoff_amount' => 24000, 'amount' => 24000,
        ...$input,
    ])->assertSessionHasErrors([$field => $message]);
})->with([
    'closing in the future' => [['closed_on' => '2026-11-01', 'first_payment_on' => '2027-01-01'], 'closed_on', 'The closed on field must be a date before or equal to today.'],
    'first payment before closing' => [['first_payment_on' => '2026-07-01'], 'first_payment_on', 'The first payment on field must be a date after closed on.'],
    'two on one day' => [['closed_on' => '2026-04-10'], 'closed_on', 'This loan already has a refinance closing that day.'],
    'costs with no term' => [['loan_costs' => 500, 'term_months' => null], 'term_months', 'Give the loan\'s term: points and loan costs are deducted over it.'],
]);

it('refuses another user\'s loan, account or refinance, and anything not a loan', function () {
    ['user' => $user, 'refinance' => $refinance, 'checking' => $checking] = refinancedRental();
    $intruder = User::factory()->create();
    $theirLoan = Holding::factory()->liability()->create(['user_id' => $intruder->id]);
    $payload = ['closed_on' => '2026-08-01', 'first_payment_on' => '2026-10-01', 'annual_rate' => 6, 'payment' => 120, 'payoff_amount' => 1000, 'amount' => 1000];

    $this->actingAs($intruder)->post(route('finance.loan-records.store', $refinance->holding_id), $payload)->assertNotFound();
    $this->actingAs($intruder)->patch(route('finance.loan-records.update', $refinance), $payload)->assertNotFound();
    $this->actingAs($intruder)->delete(route('finance.loan-records.destroy', $refinance))->assertNotFound();
    $this->actingAs($intruder)->post(route('finance.loan-records.store', $theirLoan), [...$payload, 'account_id' => $checking->id])->assertSessionHasErrors('account_id');
    $this->actingAs($user)->post(route('finance.loan-records.store', $checking), $payload)->assertNotFound();

    // The refinanced loan's two, and the intruder's own one.
    expect(LoanRecord::query()->count())->toBe(3);
});

it('edits a refinance, and puts the loan back as it was when its latest is removed', function () {
    ['user' => $user, 'loan' => $loan, 'refinance' => $refinance] = refinancedRental();

    $this->actingAs($user)->patch(route('finance.loan-records.update', $refinance), [
        ...$refinance->only(['annual_rate', 'payment', 'payoff_amount', 'amount', 'term_months']),
        'closed_on' => '2026-04-10', 'first_payment_on' => '2026-05-01', 'cash_out' => 5000,
    ])->assertSessionHasNoErrors();

    expect($refinance->refresh()->cash_out)->toEqual(5000);

    $this->actingAs($user)->delete(route('finance.loan-records.destroy', $refinance))->assertRedirect();

    expect($loan->loanRecords()->count())->toBe(1)
        // $12,000 at 12% paid $120, its interest alone, ever since.
        ->and($loan->refresh())->annual_rate->toEqual(12)->monthly_contribution->toEqual(120)->balance->toEqual(12000);
});

it('lists each loan\'s refinances on its flotilla with the terms each brought in', function () {
    ['user' => $user, 'flotilla' => $flotilla] = refinancedRental();

    $this->actingAs($user)->get(route('finance.flotillas.show', $flotilla))
        ->assertInertia(fn ($page) => $page
            ->where('history.0.kind', 'refinance')
            ->where('history.0.loan_name', 'Radiant mortgage')
            ->where('history.0.old_rate', 12)
            ->where('history.0.annual_rate', 6)
            ->where('history.0.payment', 120)
            ->where('history.0.is_latest', true)
            // Cash can be taken into the checking account, not the house.
            ->where('accounts', fn ($accounts) => $accounts->where('holds_cash', true)->pluck('name')->all() === ['Rental savings']));
});

it('leaves the loan as it is when an earlier refinance is removed', function () {
    ['user' => $user, 'loan' => $loan] = refinancedRental();
    $earlier = LoanRecord::factory()->of($loan)->create(['closed_on' => '2024-04-10', 'first_payment_on' => '2024-06-01', 'annual_rate' => 15, 'payment' => 150, 'payoff_amount' => 9000]);

    $this->actingAs($user)->delete(route('finance.loan-records.destroy', $earlier))->assertRedirect();

    expect($loan->refresh())->annual_rate->toEqual(6)->monthly_contribution->toEqual(120)->balance->toEqual(24000);
});

it('says when a loan is paid off at today\'s payment, or that it never is', function (float $payment, ?array $payoff) {
    $user = User::factory()->create();
    $loan = Holding::factory()->liability()->create(['user_id' => $user->id, 'balance' => 12000, 'annual_rate' => 12, 'monthly_contribution' => $payment]);

    $this->actingAs($user)->get(route('finance.fleet.show', $loan))->assertOk()
        ->assertInertia(fn ($page) => $page->where('holding.payoff', fn ($value) => collect($value)->get('on') === ($payoff['on'] ?? null) && ($value === null) === ($payoff === null)));
})->with([
    'paid off in a month' => [12120.0, ['on' => '2026-11-01']],
    'interest only' => [120.0, ['on' => null]],
    'nothing paid' => [0.0, null],
]);

it('reads a record\'s months from its dates as they stand', function () {
    $record = new LoanRecord(['closed_on' => '2026-03-10', 'first_payment_on' => '2026-05-01']);

    expect($record->closing_month->toDateString())->toBe('2026-03-01');

    $record->closed_on = '2026-06-10';
    $record->first_payment_on = '2026-08-01';

    expect($record->closing_month->toDateString())->toBe('2026-06-01')
        ->and($record->first_payment_month->toDateString())->toBe('2026-08-01');
});
