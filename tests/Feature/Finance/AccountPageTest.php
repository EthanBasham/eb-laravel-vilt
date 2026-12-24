<?php

use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\Finance\Profile;
use App\Models\Finance\Transfer;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-10-15 09:00:00');
    $this->user = User::factory()->create();
    Profile::query()->create(['user_id' => $this->user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 0]);
});

/** @param  array<string, mixed>  $attributes */
function anAccount(string $type, array $attributes = []): Holding
{
    return Holding::factory()->ofType($type)->create(['user_id' => test()->user->id, 'annual_rate' => 0, 'balance_on' => '2026-10-15', ...$attributes]);
}

/** @param  array<string, mixed>  $query */
function accountPage(Holding $holding, ?string $prop, array $query = []): mixed
{
    return test()->actingAs(test()->user)->get(route('finance.fleet.show', [$holding, ...$query]))->assertOk()->inertiaProps($prop);
}

// Cash accounts

it('lists everything paid into and out of a cash account, not only what belongs to it', function () {
    $checking = anAccount('checking', ['name' => 'Checking', 'balance' => 1000]);
    $savings = anAccount('savings', ['name' => 'Savings', 'balance' => 6000]);
    $flow = fn (array $attributes): Flow => Flow::factory()->create(['user_id' => $this->user->id, 'frequency' => 'monthly', 'account_id' => $checking->id, ...$attributes]);
    $flow(['name' => 'Rent', 'amount' => 700, 'schedule' => ['day' => 20]]);
    Flow::factory()->income()->create(['user_id' => $this->user->id, 'name' => 'Salary', 'amount' => 3000, 'frequency' => 'monthly', 'schedule' => ['day' => 28], 'account_id' => $checking->id]);
    // Not from here, over, and one time.
    $flow(['name' => 'Elsewhere', 'amount' => 50, 'account_id' => $savings->id]);
    $flow(['name' => 'Over', 'amount' => 50, 'ends_on' => '2026-10-01']);
    $flow(['name' => 'New tyres', 'amount' => 400, 'frequency' => 'once', 'starts_on' => '2026-11-03']);
    anAccount('auto_loan', ['name' => 'Car loan', 'balance' => 5000, 'monthly_contribution' => 250, 'payment_day' => 22, 'payment_account_id' => $checking->id]);
    $card = anAccount('credit_card', ['name' => 'Card', 'balance' => 0, 'cashback_rate' => 0, 'statement_day' => 24, 'payment_day' => 19, 'pays_in_full' => true, 'payment_account_id' => $checking->id]);
    $flow(['name' => 'Groceries', 'amount' => 300, 'account_id' => null, 'card_id' => $card->id]);
    Transfer::factory()->between($checking, $savings)->create(['kind' => 'fixed', 'amount' => 200]);

    $cash = accountPage($checking, 'cash');

    expect(array_column($cash['out'], 'amount', 'name'))->toEqual(['Rent' => 700, 'New tyres' => 400, 'Card' => 300, 'Car loan' => 250, 'To Savings' => 200])
        ->and(array_column($cash['in'], 'amount', 'name'))->toEqual(['Salary' => 3000])
        // The one-time tyres are listed, but are no part of a month.
        ->and($cash)->monthly_out->toEqual(1450)->monthly_in->toEqual(3000)->monthly_net->toEqual(1550)->has_varying->toBeFalse()
        ->and(collect($cash['out'])->pluck('next_on', 'name'))->toMatchArray(['Rent' => '2026-10-20', 'Car loan' => '2026-10-22', 'To Savings' => '2026-10-31', 'New tyres' => '2026-11-03']);
});

it('finds the lowest day in the next 30, and agrees with Month at a Glance', function () {
    $checking = anAccount('checking', ['balance' => 1000]);
    Flow::factory()->create(['user_id' => $this->user->id, 'name' => 'Rent', 'amount' => 700, 'frequency' => 'monthly', 'schedule' => ['day' => 20], 'account_id' => $checking->id]);
    Flow::factory()->income()->create(['user_id' => $this->user->id, 'amount' => 3000, 'frequency' => 'monthly', 'schedule' => ['day' => 28], 'account_id' => $checking->id]);

    $ahead = accountPage($checking, 'cash.ahead');
    $glance = $this->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))->inertiaProps('month_glance.cash.accounts.0.series');

    expect($ahead['days'])->toHaveCount(31)
        ->and($ahead['days'][0])->toEqual(['date' => '2026-10-15', 'balance' => 1000])
        ->and($ahead['low'])->toEqual(['date' => '2026-10-20', 'balance' => 300, 'after' => 'Rent'])
        ->and(array_column($ahead['upcoming'], 'on'))->toBe(['2026-10-20', '2026-10-28'])
        ->and(array_slice($ahead['days'], 0, 17))->toEqual(array_slice($glance, 14));
});

it('shows a sweep as varying, and what a savings account earns, covers and is given', function () {
    $checking = anAccount('checking', ['balance' => 5000]);
    $savings = anAccount('savings', ['balance' => 12000, 'annual_rate' => 4, 'monthly_contribution' => 100]);
    Transfer::factory()->between($checking, $savings)->create(['kind' => 'sweep', 'keep_balance' => 2000]);
    Flow::factory()->create(['user_id' => $this->user->id, 'amount' => 3000, 'frequency' => 'monthly', 'account_id' => null]);

    expect(accountPage($checking, 'cash'))->has_varying->toBeTrue()->monthly_out->toEqual(0)->monthly_interest->toBeNull()->months_covered->toBeNull()
        ->and(accountPage($checking, 'cash.ahead.upcoming.0'))->on->toBe('2026-10-31')->amount->toEqual(-3000)
        ->and(accountPage($savings, 'cash'))->monthly_interest->toEqual(40)->months_covered->toEqual(4)->monthly_in->toEqual(100)
        ->and(accountPage($savings, 'cash.ahead.days.30.balance'))->toEqual(12100)
        // What checking has over decides the sweep, so savings' own days can't count it.
        ->and(accountPage($savings, 'cash.not_ahead'))->toBe(["From {$checking->full_name}"])
        ->and(accountPage($checking, 'cash.not_ahead'))->toBe([]);
});

it('gives each kind of account its own page, and no other', function (string $type, ?string $given) {
    $page = accountPage(anAccount($type, $type === 'retirement' ? ['plan_type' => 'ira', 'tax_type' => 'roth'] : []), null);

    expect(array_keys(array_filter(array_intersect_key($page, array_flip(['card', 'cash', 'loan', 'contributions'])), fn (mixed $prop): bool => $prop !== null)))->toBe($given === null ? [] : [$given]);
})->with([
    ['checking', 'cash'], ['cash', 'cash'], ['savings', 'cash'], ['mortgage', 'loan'], ['heloc', 'loan'], ['personal_loan', 'loan'],
    ['retirement', 'contributions'], ['hsa', 'contributions'], ['credit_card', 'card'], ['brokerage', null], ['vehicle', null], ['real_estate', null],
]);

// Loans

it('splits a loan\'s next payment, and works out what paying more would save', function () {
    $loan = anAccount('mortgage', ['balance' => 90000, 'annual_rate' => 6, 'monthly_contribution' => 1000, 'payment_day' => 1]);
    $loan->loanRecords()->first()->update(['amount' => 100000, 'closed_on' => '2025-12-10', 'first_payment_on' => '2026-02-01', 'term_months' => 180]);
    $loan->saveEscrow([['from' => null, 'amount' => 200]]);

    $page = accountPage($loan, 'loan');

    expect($page['next_payment'])->on->toBe('2026-11-01')->interest->toEqual(450)->principal->toEqual(550)->escrow->toEqual(200)->total->toEqual(1200)->unpaid_interest->toEqual(0)
        ->and($page['progress'])->paid->toEqual(10000)->percent->toEqual(10)->payments_made->toBe(9)->term_months->toBe(180)
        ->and($page['payments'])->toBeNull();

    $payoff = $loan->fresh()->payoff;
    $extra = accountPage($loan, 'loan.extra', ['extra' => 500]);
    expect($extra)->amount->toEqual(500)->on->toBe($loan->fresh()->payoffPaying(1500)['on'])
        ->months_sooner->toBe($payoff['payments'] - $loan->fresh()->payoffPaying(1500)['payments'])->months_sooner->toBeGreaterThan(40)
        ->interest_saved->toBeGreaterThan(10000)
        ->and(accountPage($loan, 'loan.extra', ['extra' => 'x']))->amount->toEqual(100);
});

it('says when a payment does not cover its interest, and has no progress to show without what was borrowed', function () {
    $loan = anAccount('personal_loan', ['balance' => 12000, 'annual_rate' => 12, 'monthly_contribution' => 100]);

    expect(accountPage($loan, 'loan'))->progress->toBeNull()
        ->next_payment->toMatchArray(['on' => null, 'interest' => 100, 'principal' => 0, 'unpaid_interest' => 20])
        ->extra->toMatchArray(['months_sooner' => null, 'interest_saved' => null]);
});

it('lists what the bank shows was paid on a loan against what was due', function () {
    $checking = anAccount('checking');
    $loan = anAccount('auto_loan', ['balance' => 5000, 'monthly_contribution' => 250, 'payment_day' => 5, 'payment_account_id' => $checking->id]);
    $item = PlaidItem::factory()->create(['user_id' => $this->user->id, 'created_at' => '2026-08-20']);
    $account = PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'holding_id' => $checking->id]);
    $pay = fn (string $on, float $amount, string $status) => BankTransaction::factory()->create(['plaid_account_id' => $account->id, 'on' => $on, 'amount' => $amount, 'status' => $status, 'guessed_as' => 'transfer', 'counter_holding_id' => $loan->id]);
    $pay('2026-08-05', 250, 'transfer');
    $pay('2026-10-06', 300, 'unreviewed');

    expect(collect(accountPage($loan, 'loan.payments'))->map(fn (array $payment): array => [$payment['due_on'], $payment['due'], $payment['paid'], $payment['is_unreviewed'], $payment['is_to_come']])->all())
        ->toEqual([['2026-10-05', 250, 300, true, false], ['2026-09-05', 250, null, false, false], ['2026-08-05', 250, 250, false, false]]);
});

// Retirement accounts and HSAs

it('sets only the user\'s own money against a 401(k) limit, and shares an IRA\'s between accounts', function () {
    $job = Flow::factory()->income('salary')->create(['user_id' => $this->user->id, 'amount' => 10000, 'frequency' => 'monthly', 'annual_growth_rate' => 0]);
    $plan = Holding::factory()->for($this->user)->retirement()->create(['monthly_contribution' => 0]);
    PaycheckLine::saveFor($job, ['type' => 'traditional_401k', 'basis' => 'percent', 'amount' => 15, 'account_id' => $plan->id]);
    PaycheckLine::saveFor($job, ['type' => 'employer_match', 'basis' => 'percent', 'amount' => 3, 'account_id' => $plan->id]);

    expect(accountPage($plan, 'contributions'))->own->toEqual(1500)->employer->toEqual(300)->total->toEqual(1800)
        ->and(accountPage($plan, 'contributions.limit.years'))->sequence(
            fn ($year) => $year->toMatchArray(['year' => 2026, 'limit' => 24500, 'planned' => 18000, 'room' => 6500, 'months_left' => 2, 'monthly_to_fill' => 3250]),
            fn ($year) => $year->toMatchArray(['year' => 2027, 'limit' => 25500, 'planned' => 18000, 'room' => 7500, 'monthly_to_fill' => 625]),
        );

    $roth = Holding::factory()->for($this->user)->retirement('roth', 'ira')->create(['monthly_contribution' => 400]);
    $traditional = Holding::factory()->for($this->user)->retirement('traditional', 'ira')->create(['name' => 'Old IRA', 'monthly_contribution' => 300]);
    $limit = accountPage($roth, 'contributions.limit');

    expect($limit['others'])->toEqual([['id' => $traditional->id, 'name' => 'Old IRA', 'amount' => 3600]])
        ->and($limit['years'][0])->planned->toEqual(8400)->room->toEqual(-900)->monthly_to_fill->toBeNull();
});

it('counts an employer\'s money toward an HSA limit, a spouse\'s 401(k) apart, and knows no limit for a SEP', function () {
    Profile::for($this->user)->update(['spouse_birth_date' => '1970-05-01']);
    $line = function (string $earner, string $type, Holding $account, float $amount): void {
        $job = Flow::factory()->income('salary')->create(['user_id' => $this->user->id, 'amount' => 10000, 'frequency' => 'monthly', 'earner' => $earner, 'annual_growth_rate' => 0]);
        PaycheckLine::saveFor($job, ['type' => $type, 'basis' => 'annual', 'amount' => $amount, 'account_id' => $account->id]);
    };
    $hsa = anAccount('hsa', ['monthly_contribution' => 0]);
    $line('self', 'employer_hsa', $hsa, 1200);
    [$mine, $theirs] = Holding::factory(2)->for($this->user)->retirement()->create(['monthly_contribution' => 0]);
    $line('self', 'traditional_401k', $mine, 12000);
    $line('spouse', 'traditional_401k', $theirs, 6000);

    expect(accountPage($hsa, 'contributions.limit'))->is_family->toBeTrue()
        ->and(accountPage($hsa, 'contributions.limit.years.0'))->limit->toEqual(8750)->planned->toEqual(1200)
        ->and(accountPage($mine, 'contributions.limit.years.0'))->limit->toEqual(24500)->planned->toEqual(12000)
        // The spouse is old enough for the catch-up.
        ->and(accountPage($theirs, 'contributions.limit.years.0'))->limit->toEqual(32500)->catch_up->toEqual(8000)->planned->toEqual(6000)
        ->and(accountPage(Holding::factory()->for($this->user)->retirement('traditional', 'sep_simple_ira')->create(), 'contributions.limit'))->toBeNull();
});

// Any holding

it('measures this year\'s change from the last balance recorded before it', function () {
    $brokerage = anAccount('brokerage', ['balance' => 15000]);
    expect(accountPage($brokerage, 'change'))->toBeNull();

    foreach (['2025-11-30' => 9000, '2025-12-31' => 10000, '2026-06-30' => 13000] as $on => $balance) {
        BalanceUpdate::factory()->at("{$on} 12:00", $balance)->create(['user_id' => $this->user->id])
            ->lines()->create(['holding_id' => $brokerage->id, 'name' => 'Brokerage', 'side' => 'asset', 'type' => 'brokerage', 'balance' => $balance]);
    }

    expect(accountPage($brokerage, 'change'))->amount->toEqual(5000)->since->toStartWith('2025-12-31');
});

it('adds up what a car costs a month: its running costs, its loan\'s interest and the value it loses', function () {
    $car = anAccount('vehicle', ['balance' => 24000, 'annual_rate' => -10]);
    anAccount('auto_loan', ['balance' => 12000, 'annual_rate' => 6, 'monthly_contribution' => 400, 'secured_by_id' => $car->id]);
    Flow::factory()->create(['user_id' => $this->user->id, 'amount' => 140, 'frequency' => 'monthly', 'holding_id' => $car->id]);

    expect(accountPage($car, 'summary.monthly_cost'))->toEqual(400)
        ->and(accountPage(anAccount('real_estate', ['annual_rate' => 3]), 'summary.monthly_cost'))->toBeNull();
});
