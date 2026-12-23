<?php

use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use App\Models\Finance\RealEstatePlan;
use App\Models\Finance\RealEstateStrategy;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\GuestFleet;
use App\Services\Finance\RealEstatePortfolio;
use App\Services\Finance\RentalInputs;
use App\Services\Finance\RentalUnit;
use Carbon\CarbonImmutable;

beforeEach(fn () => test()->travelTo('2026-12-18 09:00:00'));

/**
 * The plan RealEstatePortfolio runs on: a $200,000 property with nothing to
 * pay but its price, a market that never moves, and no tax.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function portfolioPlan(array $overrides = []): array
{
    $months = $overrides['months'] ?? 24;

    return [
        'start' => CarbonImmutable::parse('2027-01-01'),
        'months' => $months,
        'cash' => 0,
        'contributions' => array_fill(0, $months, 0.0),
        'cash_yield' => 0,
        'reserve_months' => 0,
        'selling_percent' => 0,
        'owned' => [],
        'buy' => ['financing' => 'cash', 'down_percent' => null, 'max' => null],
        'equity' => ['source' => 'none', 'max_ltv' => null],
        'exchange' => ['trigger' => 'none', 'return' => null, 'hold_years' => null, 'year' => null, 'into' => null],
        'lending' => ['refinance_percent' => 0, 'second_rate' => 9, 'second_term_months' => 240, 'minimum_dscr' => null, 'seasoning_months' => 12],
        'property' => [
            'price' => 200000, 'rent' => 0, 'property_tax' => 0, 'insurance' => 0, 'hoa' => 0, 'maintenance_percent' => 0,
            'management_percent' => 0, 'vacancy' => 0, 'closing_percent' => 0, 'mortgage_rate' => 6, 'term_months' => 360,
            'land_percent' => 100, 'depreciation_years' => 27.5,
        ],
        'appreciation' => 0,
        'rent_growth' => 0,
        'inflation' => 0,
        'base_year' => 2027,
        'marginal_rates' => [2027 => 0],
        'allowances' => [2027 => 25000],
        'sale_tax' => fn (): float => 0.0,
        ...$overrides,
    ];
}

/**
 * The months a run bought in.
 *
 * @param  array<string, mixed>  $result
 * @return list<string>
 */
function boughtIn(array $result): array
{
    return collect($result['events'])->where('kind', 'bought')->pluck('month')->values()->all();
}

/**
 * A rental already owned, that brings in nothing and never moves: $300,000,
 * bought for $100,000, with an interest-free $100,000 owed.
 *
 * @param  array<string, mixed>  $overrides  Of the property, or `unit` for the rental's own figures.
 * @return array<string, mixed>
 */
function ownedRental(array $overrides = []): array
{
    $unit = [
        'value' => 300000.0, 'appreciation' => 0.0, 'loans' => [['balance' => 100000.0, 'rate' => 0.0, 'payment' => 0.0]], 'rent' => [], 'vacancy' => 0.0,
        ...$overrides['unit'] ?? [],
    ];

    return [
        'name' => '12 Elm St', 'cost_basis' => 100000.0, 'cash_invested' => null, 'is_rental' => true, 'held_since' => CarbonImmutable::parse('2020-01-01'),
        ...$overrides,
        'unit' => new RentalUnit(...$unit),
    ];
}

/**
 * A plan that exchanges what it owns in December 2027, a quarter down, and
 * buys nothing besides. A sale is taxed at 25% of recapture and 15% of gain.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function exchangePlan(array $overrides = []): array
{
    return portfolioPlan([
        'owned' => [ownedRental()],
        'buy' => ['financing' => 'mortgage', 'down_percent' => 25, 'max' => 0],
        'exchange' => ['trigger' => 'year', 'return' => null, 'hold_years' => null, 'year' => 2027, 'into' => 'larger'],
        'property' => [...portfolioPlan()['property'], 'mortgage_rate' => 0],
        'sale_tax' => fn (int $year, float $recapture, float $gain, float $freed): float => $recapture * 0.25 + $gain * 0.15 - $freed * 0.2,
        ...$overrides,
    ]);
}

/**
 * A user with a rental flotilla ($300,000, $200,000 owed, $2,000 of rent)
 * and a $50,000 savings account.
 *
 * @return array{user: User, flotilla: Flotilla, savings: Holding}
 */
function strategizerFleet(): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1980-01-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 0]);
    $flotilla = Flotilla::factory()->create(['user_id' => $user->id, 'name' => '12 Elm St']);
    $house = Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'balance' => 300000, 'annual_rate' => 0]);
    Holding::factory()->liability()->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'balance' => 200000, 'annual_rate' => 6, 'monthly_contribution' => 1199.10, 'secured_by_id' => $house->id]);
    Flow::factory()->income('rental')->create(['user_id' => $user->id, 'holding_id' => $house->id, 'amount' => 2000]);
    $savings = Holding::factory()->ofType('savings')->create(['user_id' => $user->id, 'name' => 'Savings', 'balance' => 50000]);

    return compact('user', 'flotilla', 'savings');
}

// The arithmetic

it('saves up for the whole price before buying with cash', function () {
    $result = app(RealEstatePortfolio::class)->run(portfolioPlan([
        'cash' => 100000,
        'contributions' => array_fill(0, 24, 10000.0),
    ]));

    // $100,000 plus ten months of $10,000 is the price, at the end of October.
    expect(boughtIn($result))->toBe(['2027-10'])
        ->and($result['years'][0])->doors->toBe(1)->cash->toEqual(20000.0)->value->toEqual(200000.0)->debt->toEqual(0.0);
});

it('buys with a mortgage as soon as the down payment is in hand', function () {
    $result = app(RealEstatePortfolio::class)->run(portfolioPlan([
        'months' => 12,
        'cash' => 60000,
        'buy' => ['financing' => 'mortgage', 'down_percent' => 25, 'max' => null],
    ]));

    expect(boughtIn($result))->toBe(['2027-01'])
        ->and($result['properties'][0])->price->toEqual(200000.0)->cash_invested->toEqual(50000.0)
        // $150,000 borrowed at 6% over 30 years: $899.33 a month, eleven of them paid.
        ->and($result['years'][0]['payment'])->toEqualWithDelta(899.33 * 11, 0.1)
        ->and($result['years'][0]['cash'])->toEqualWithDelta(10000 - 899.33 * 11, 0.1);
});

it('keeps the reserve back before buying, and stops at the most it is told to buy', function () {
    $plan = portfolioPlan([
        'months' => 36,
        'cash' => 100000,
        'contributions' => array_fill(0, 36, 10000.0),
        'buy' => ['financing' => 'mortgage', 'down_percent' => 25, 'max' => 2],
    ]);

    $without = app(RealEstatePortfolio::class)->run($plan);
    $reserved = app(RealEstatePortfolio::class)->run([...$plan, 'reserve_months' => 12]);

    // One a month at most, and never a third.
    expect(boughtIn($without))->toBe(['2027-01', '2027-02'])
        // A year of every loan's $899.33 held back as well as the $50,000 down.
        ->and(boughtIn($reserved))->toHaveCount(2)
        ->and(boughtIn($reserved)[0])->toBe('2027-01')
        ->and(boughtIn($reserved)[1])->toBeGreaterThan('2027-02');
});

it('settles the rentals\' tax each December out of the cash', function () {
    $result = app(RealEstatePortfolio::class)->run(portfolioPlan([
        'months' => 12,
        'cash' => 200000,
        'property' => [...portfolioPlan()['property'], 'rent' => 1000],
        'marginal_rates' => [2027 => 20],
    ]));

    // Bought in January, rented from February: $11,000 of rent, $2,200 of tax.
    expect($result['years'][0])
        ->rent->toEqual(11000.0)
        ->tax_effect->toEqual(-2200.0)
        ->after_tax_cash_flow->toEqual(8800.0)
        ->cash->toEqual(8800.0);
});

it('says what selling would leave: selling costs, and tax on the depreciation recaptured', function () {
    $calls = [];

    $result = app(RealEstatePortfolio::class)->run(portfolioPlan([
        'months' => 12,
        'cash' => 275000,
        'selling_percent' => 2,
        'property' => [...portfolioPlan()['property'], 'price' => 275000, 'land_percent' => 0],
        'sale_tax' => function (int $year, float $recapture, float $gain, float $freed) use (&$calls): float {
            $calls[] = [$year, round($recapture, 2), round($gain, 2), $freed];

            return 1000.0;
        },
    ]));

    // $10,000 a year from February, half that month: $8,750. Selling costs
    // of $5,500 leave a $3,250 gain, all of it recaptured depreciation.
    expect($calls)->toBe([[2027, 3250.0, 0.0, 0.0]])
        ->and($result['years'][0])
        ->depreciation->toEqual(8750.0)
        ->selling_costs->toEqual(5500.0)
        ->sale_tax->toEqual(1000.0)
        ->net_worth_sold->toEqual($result['years'][0]['net_worth'] - 6500);
});

it('counts what the household covers as money put in, and takes it off net worth with its interest', function () {
    $plan = portfolioPlan([
        'months' => 12,
        'cash' => 50000,
        'buy' => ['financing' => 'mortgage', 'down_percent' => 25, 'max' => 1],
    ]);

    $year = app(RealEstatePortfolio::class)->run($plan)['years'][0];
    $earning = app(RealEstatePortfolio::class)->run([...$plan, 'cash_yield' => 5])['years'][0];

    // Every dollar goes on the down payment, so all eleven payments of $899.33 are covered.
    expect($year['cash'])->toEqual(0.0)
        ->and($year['covered_total'])->toEqualWithDelta(899.33 * 11, 0.1)
        ->and($year['contributed_total'])->toEqual($year['covered_total'])
        ->and($year['net_worth'])->toEqualWithDelta($year['equity'] - $year['covered_total'], 0.02)
        ->and($earning['covered_cost'])->toBeGreaterThan($earning['covered_total']);
});

it('refinances what it owns for just what the next purchase is short of', function () {
    $result = app(RealEstatePortfolio::class)->run(portfolioPlan([
        'cash' => 10000,
        'owned' => [ownedRental()],
        'buy' => ['financing' => 'mortgage', 'down_percent' => 25, 'max' => 1],
        'equity' => ['source' => 'refinance', 'max_ltv' => 75],
        'lending' => [...portfolioPlan()['lending'], 'refinance_percent' => 2],
    ]));

    // $100,000 to pay off and $40,000 short, out of a loan that costs 2%: $142,857.14.
    expect(collect($result['events'])->pluck('kind')->take(2)->all())->toBe(['borrowed', 'bought'])
        ->and(boughtIn($result))->toBe(['2027-01'])
        ->and($result['years'][0]['loan_costs'])->toEqualWithDelta(2857.14, 0.01)
        ->and($result['years'][0]['borrowed'])->toEqualWithDelta(42857.14, 0.01);
});

it('leaves the loan it has alone when it takes a second one', function () {
    $owned = ownedRental();

    app(RealEstatePortfolio::class)->run(portfolioPlan([
        'months' => 2,
        'owned' => [$owned],
        'buy' => ['financing' => 'mortgage', 'down_percent' => 25, 'max' => 1],
        'equity' => ['source' => 'second', 'max_ltv' => 75],
    ]));

    // $50,000 at 9% over 20 years, a month of its $449.86 payment made.
    expect($owned['unit']->loans)->toHaveCount(2)
        ->and($owned['unit']->loans[0]['balance'])->toEqual(100000.0)
        ->and($owned['unit']->loans[1]['balance'])->toEqualWithDelta(50000 + 375 - 449.86, 0.01);
});

it('borrows nothing when it would not complete a purchase', function (array $equity, ?float $minimumDscr) {
    $result = app(RealEstatePortfolio::class)->run(portfolioPlan([
        'owned' => [ownedRental()],
        'buy' => ['financing' => 'mortgage', 'down_percent' => 25, 'max' => 1],
        'equity' => $equity,
        'lending' => [...portfolioPlan()['lending'], 'minimum_dscr' => $minimumDscr],
    ]));

    expect(boughtIn($result))->toBe([])
        ->and($result['years'][1])->borrowed_total->toEqual(0.0)->debt->toEqual(100000.0);
})->with([
    'the equity is not used' => [['source' => 'none', 'max_ltv' => null], null],
    'the limit leaves too little' => [['source' => 'refinance', 'max_ltv' => 40], null],
    'the rent would not cover the loan' => [['source' => 'refinance', 'max_ltv' => 75], 1.0],
]);

it('buys nothing a lender would turn down, and says so once', function () {
    $result = app(RealEstatePortfolio::class)->run(portfolioPlan([
        'cash' => 100000,
        'buy' => ['financing' => 'mortgage', 'down_percent' => 25, 'max' => null],
        'lending' => [...portfolioPlan()['lending'], 'minimum_dscr' => 1.2],
        'property' => [...portfolioPlan()['property'], 'rent' => 1000],
    ]));

    // $1,000 over a payment of $899.33 is 1.11×.
    expect(collect($result['events'])->pluck('kind')->all())->toBe(['refused'])
        ->and($result['events'][0]['detail'])->toContain('1.11×');
});

it('defers the whole gain when an exchange buys as much as was sold', function () {
    $result = app(RealEstatePortfolio::class)->run(exchangePlan());

    // $200,000 left by the sale is a quarter of $800,000. The $200,000 gain
    // is deferred, and is still there to be taxed the year after.
    expect($result['years'][0])
        ->exchanged->toBe(1)->doors->toBe(1)->value->toEqual(800000.0)->debt->toEqual(600000.0)
        ->exchange_tax->toEqual(0.0)->tax_deferred->toEqual(30000.0)->sale_tax->toEqual(30000.0)
        ->and($result['years'][1])->exchanged->toBe(0)->sale_tax->toEqual(30000.0);
});

it('taxes the part of an exchange that is not replaced, unless cash makes it up', function () {
    $plan = exchangePlan(['buy' => ['financing' => 'cash', 'down_percent' => null, 'max' => 0]]);

    $short = app(RealEstatePortfolio::class)->run($plan)['years'][0];
    $madeUp = app(RealEstatePortfolio::class)->run([...$plan, 'cash' => 120000, 'owned' => [ownedRental()]])['years'][0];

    // $200,000 of replacement for the $300,000 sold: $100,000 of boot at 15%.
    expect($short)->exchange_tax->toEqual(15000.0)->value->toEqual(200000.0)->tax_deferred->toEqual(15000.0)->covered->toEqual(15000.0)
        ->and($madeUp)->exchange_tax->toEqual(0.0)->value->toEqual(300000.0)->cash->toEqual(20000.0);
});

it('takes suspended losses off the gain an exchange is taxed on', function () {
    $result = app(RealEstatePortfolio::class)->run(exchangePlan([
        'buy' => ['financing' => 'cash', 'down_percent' => null, 'max' => 0],
        'allowances' => [2027 => 0],
        'owned' => [ownedRental(['unit' => ['costs' => ['other_costs' => array_fill(0, 12, 500.0)]]])],
    ]));

    // A $6,000 loss carried, all of it used on the $100,000 taxed.
    expect($result['years'][0])->exchange_tax->toEqual(13800.0)->suspended_losses->toEqual(0.0);
});

it('exchanges into several, within twice the value sold, with everything the sale leaves put in', function () {
    $result = app(RealEstatePortfolio::class)->run(exchangePlan([
        'exchange' => [...exchangePlan()['exchange'], 'into' => 'several'],
    ]));

    // Four down payments' worth, but $600,000 is the most three or more can come to.
    expect($result['years'][0])->doors->toBe(3)->value->toEqual(600000.0)->debt->toEqual(400000.0)->exchange_tax->toEqual(0.0)
        ->and($result['years'][1]['sale_tax'])->toEqual(30000.0);
});

it('carries the old depreciation on, and starts a new schedule for what is added', function () {
    $result = app(RealEstatePortfolio::class)->run(exchangePlan([
        'owned' => [ownedRental(['cost_basis' => 275000.0, 'unit' => ['depreciation' => ['basis' => 275000.0, 'from' => CarbonImmutable::parse('2026-01-01'), 'years' => 27.5]]])],
        'property' => [...exchangePlan()['property'], 'land_percent' => 45],
    ]));

    // $10,000 a year as before, and 55% of the $500,000 added is another
    // $10,000 a year from January 2028, less half its first month.
    expect($result['years'][0]['depreciation'])->toEqualWithDelta(10000, 0.01)
        ->and($result['years'][1]['depreciation'])->toEqualWithDelta(20000 - 10000 / 24, 0.01);
});

it('exchanges a rental only once its return is low and it has been held long enough', function (float $return, string $heldSince, bool $isRental, int $exchanged) {
    // $1,000 a month on $200,000 of equity: 6%.
    $result = app(RealEstatePortfolio::class)->run(exchangePlan([
        'exchange' => ['trigger' => 'return', 'return' => $return, 'hold_years' => 5, 'year' => null, 'into' => 'larger'],
        'owned' => [ownedRental(['is_rental' => $isRental, 'held_since' => CarbonImmutable::parse($heldSince), 'unit' => ['rent' => array_fill(0, 24, 1000.0)]])],
    ]));

    expect($result['years'][0]['exchanged'])->toBe($exchanged)
        ->and($result['years'][0]['return_on_equity'])->toEqual(6.0);
})->with([
    'under the mark' => [7.0, '2020-01-01', true, 1],
    'over it' => [5.0, '2020-01-01', true, 0],
    'not held long enough' => [7.0, '2024-01-01', true, 0],
    'a home, not a rental' => [7.0, '2020-01-01', false, 0],
]);

it('counts a gain deferred again by a second exchange once', function () {
    $result = app(RealEstatePortfolio::class)->run(exchangePlan([
        'months' => 36,
        'cash' => 100000,
        'exchange' => ['trigger' => 'return', 'return' => 1, 'hold_years' => 1, 'year' => null, 'into' => 'larger'],
    ]));

    expect($result['years'][1])->exchanged->toBe(1)->tax_deferred_total->toEqual(30000.0);
});

it('takes on no more debt while the household is covering a shortfall', function () {
    $plan = exchangePlan([
        'months' => 36,
        'buy' => ['financing' => 'mortgage', 'down_percent' => 25, 'max' => null],
        'equity' => ['source' => 'refinance', 'max_ltv' => 75],
        'exchange' => ['trigger' => 'return', 'return' => 5, 'hold_years' => 1, 'year' => null, 'into' => 'larger'],
    ]);
    $losing = ownedRental(['unit' => ['costs' => ['other_costs' => array_fill(0, 36, 100.0)]]]);

    $result = app(RealEstatePortfolio::class)->run([...$plan, 'owned' => [$losing]]);

    expect(collect($result['events'])->pluck('kind')->all())->toBe(['short'])
        ->and($result['years'][2])->covered_total->toEqual(3600.0)->debt->toEqual(100000.0);
});

it('says why an exchange can\'t be done', function () {
    $result = app(RealEstatePortfolio::class)->run(exchangePlan([
        'owned' => [ownedRental(['unit' => ['loans' => [['balance' => 300000.0, 'rate' => 0.0, 'payment' => 0.0]]]])],
    ]));

    expect($result['events'])->toHaveCount(1)
        ->and($result['events'][0])->kind->toBe('blocked')->detail->toBe('Selling it would not pay off what is owed on it.');
});

// The page

it('runs every strategy from the rentals and accounts in the fleet', function () {
    ['user' => $user, 'savings' => $savings] = strategizerFleet();
    RealEstatePlan::factory()->create(['user_id' => $user->id, 'account_ids' => [$savings->id], 'starting_cash' => 60000, 'years' => 2]);
    RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id, 'name' => 'Cash only']);
    RealEstateStrategy::factory()->create(['user_id' => $user->id, 'name' => 'A quarter down']);

    $this->actingAs($user)->get(route('finance.real-estate'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('RealEstateStrategizer')
            ->where('assumptions.opening_cash', fn ($cash) => $cash == 110000)
            ->where('fleet.owned_equity', fn ($equity) => $equity == 100000)
            ->where('fleet.flotillas.0.is_included', true)
            ->where('fleet.accounts.0.is_included', true)
            ->has('strategies', 2)
            ->where('strategies.0.name', 'Cash only')
            ->where('strategies.0.properties.0.name', '12 Elm St')
            ->where('strategies.0.summary.bought', 0)
            ->where('strategies.1.summary.first_purchase', '2027-01')
            ->has('strategies.1.years', 2));
});

it('leaves the fleet\'s rentals out when the plan names none', function () {
    ['user' => $user] = strategizerFleet();
    RealEstatePlan::factory()->create(['user_id' => $user->id, 'flotilla_ids' => [], 'years' => 1]);
    RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('finance.real-estate'))
        ->assertInertia(fn ($page) => $page->where('fleet.owned_equity', fn ($equity) => $equity == 0)->where('strategies.0.properties', []));
});

it('runs the plan at its outlook\'s inflation, and the profile\'s as entered', function () {
    ['user' => $user] = strategizerFleet();
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'name' => 'Dear', 'inflation_rate' => 6]);
    $plan = RealEstatePlan::factory()->create(['user_id' => $user->id, 'outlook_id' => $outlook->id]);
    $assumed = fn (): array => $this->actingAs($user)->get(route('finance.real-estate'))->inertiaProps('assumptions');

    expect($assumed())->toMatchArray(['inflation' => 6, 'outlook_name' => 'Dear']);

    $outlook->delete();

    expect($plan->fresh()->outlook_id)->toBeNull()
        ->and($assumed())->toMatchArray(['inflation' => 0, 'outlook_name' => null]);
});

it('saves the plan, taking only the user\'s own rentals and accounts', function () {
    ['user' => $user, 'flotilla' => $flotilla, 'savings' => $savings] = strategizerFleet();
    $theirs = strategizerFleet();
    $plan = [...config('finance.real_estate_strategizer.plan'), 'outlook_id' => null, 'flotilla_ids' => [$flotilla->id], 'account_ids' => [$savings->id], 'appreciation' => 4];

    $this->actingAs($user)->put(route('finance.real-estate.plan'), [...$plan, 'account_ids' => [$theirs['savings']->id]])
        ->assertSessionHasErrors('account_ids.0');
    $this->actingAs($user)->put(route('finance.real-estate.plan'), [...$plan, 'flotilla_ids' => [$theirs['flotilla']->id]])
        ->assertSessionHasErrors('flotilla_ids.0');

    $this->actingAs($user)->put(route('finance.real-estate.plan'), [...$plan, 'outlook_id' => Outlook::factory()->create()->id])
        ->assertSessionHasErrors('outlook_id');

    $this->actingAs($user)->put(route('finance.real-estate.plan'), $plan)->assertSessionHasNoErrors();

    expect(RealEstatePlan::query()->onlyOwnedBy($user)->sole())
        ->flotilla_ids->toBe([$flotilla->id])
        ->account_ids->toBe([$savings->id])
        ->appreciation->toBe(4.0);

    $this->actingAs($user)->put(route('finance.real-estate.plan'), [...$plan, 'flotilla_ids' => null])->assertSessionHasNoErrors();

    expect(RealEstatePlan::query()->onlyOwnedBy($user)->sole()->flotilla_ids)->toBeNull();
});

it('keeps the measure the strategies are judged on', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->put(route('finance.real-estate.metric'), ['metric' => 'nonsense'])->assertSessionHasErrors('metric');
    $this->actingAs($user)->put(route('finance.real-estate.metric'), ['metric' => 'net_worth_sold'])->assertSessionHasNoErrors();

    expect(RealEstatePlan::for($user))->metric->toBe('net_worth_sold')->price->toEqual(300000.0);
});

it('builds, copies and edits strategies, keeping no down payment on a cash one', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.real-estate.strategies.store'), ['name' => 'Cash', 'financing' => 'cash', 'down_percent' => 20])
        ->assertSessionHasNoErrors();
    $this->actingAs($user)->post(route('finance.real-estate.strategies.store'), ['name' => 'Levered', 'financing' => 'mortgage'])
        ->assertSessionHasErrors('down_percent');

    $strategy = RealEstateStrategy::query()->onlyOwnedBy($user)->sole();
    expect($strategy->down_percent)->toBeNull();

    $this->actingAs($user)->post(route('finance.real-estate.strategies.duplicate', $strategy));
    $this->actingAs($user)->patch(route('finance.real-estate.strategies.update', $strategy), ['name' => 'Levered', 'financing' => 'mortgage', 'down_percent' => 20, 'max_properties' => 4]);

    expect(RealEstateStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->pluck('name')->all())->toBe(['Levered', 'Cash copy'])
        ->and($strategy->fresh()->description)->toBe('20% down · up to 4 bought');
});

it('keeps how a strategy uses equity and exchanges, and nothing its choices don\'t use', function () {
    $user = User::factory()->create();
    $strategy = RealEstateStrategy::factory()->create(['user_id' => $user->id]);
    $base = ['name' => 'Grow', 'financing' => 'mortgage', 'down_percent' => 25];
    $url = route('finance.real-estate.strategies.update', $strategy);

    $this->actingAs($user)->patch($url, [...$base, 'equity_source' => 'refinance', 'exchange_trigger' => 'return'])
        ->assertSessionHasErrors(['equity_max_ltv', 'exchange_return', 'exchange_hold_years', 'exchange_into']);
    $this->actingAs($user)->patch($url, [...$base, 'exchange_trigger' => 'year', 'exchange_into' => 'larger', 'exchange_year' => 2020])
        ->assertSessionHasErrors('exchange_year');

    $everything = ['equity_max_ltv' => 75, 'exchange_return' => 8, 'exchange_hold_years' => 5, 'exchange_year' => 2032, 'exchange_into' => 'several'];

    $this->actingAs($user)->patch($url, [...$base, ...$everything, 'equity_source' => 'second', 'exchange_trigger' => 'year'])->assertSessionHasNoErrors();
    expect($strategy->fresh())
        ->equity_max_ltv->toBe(75.0)->exchange_year->toBe(2032)->exchange_into->toBe('several')->exchange_return->toBeNull()->exchange_hold_years->toBeNull()
        ->description->toBe('25% down · second loans to 75% · 1031 in 2032');

    $this->actingAs($user)->patch($url, [...$base, ...$everything, 'equity_source' => 'none', 'exchange_trigger' => 'none'])->assertSessionHasNoErrors();
    expect($strategy->fresh())->equity_max_ltv->toBeNull()->exchange_year->toBeNull()->exchange_into->toBeNull();
});

it('runs a strategy that borrows and exchanges on the fleet\'s own rentals', function () {
    ['user' => $user, 'flotilla' => $flotilla] = strategizerFleet();
    $flotilla->update(['purchased_on' => '2020-01-01', 'purchase_price' => 250000]);
    RealEstatePlan::factory()->create(['user_id' => $user->id, 'starting_cash' => 90000, 'years' => 3, 'price' => 200000, 'reserve_months' => 0]);
    RealEstateStrategy::factory()->create(['user_id' => $user->id, 'max_properties' => 2, 'equity_source' => 'refinance', 'equity_max_ltv' => 80]);
    RealEstateStrategy::factory()->create(['user_id' => $user->id, 'max_properties' => 0, 'exchange_trigger' => 'year', 'exchange_year' => 2027, 'exchange_into' => 'larger']);

    $this->actingAs($user)->get(route('finance.real-estate'))
        ->assertInertia(fn ($page) => $page
            ->where('strategies.0.summary.bought', 2)
            ->where('strategies.0.summary.borrowed_total', fn ($borrowed) => $borrowed > 0)
            ->where('strategies.1.summary.exchanged', 1)
            ->where('strategies.1.summary.tax_deferred_total', fn ($deferred) => $deferred > 0));
});

it('runs every strategy again on a worse market', function () {
    ['user' => $user] = strategizerFleet();
    RealEstatePlan::factory()->create([
        'user_id' => $user->id, 'starting_cash' => 60000, 'years' => 1, 'cash_yield' => 0, 'reserve_months' => 0, 'closing_percent' => 0, 'price' => 200000,
        'appreciation' => 0, 'stress_appreciation' => 10, 'stress_rates' => 2, 'stress_rent' => 50,
    ]);
    $hold = RealEstateStrategy::factory()->create(['user_id' => $user->id, 'max_properties' => 0]);
    $buy = RealEstateStrategy::factory()->create(['user_id' => $user->id, 'max_properties' => 1]);

    $this->actingAs($user)->get(route('finance.real-estate'))
        ->assertInertia(fn ($page) => $page->missing('stress_tests')->loadDeferredProps(function ($page) use ($hold, $buy) {
            $tests = $page->toArray()['props']['stress_tests'];
            $of = fn (RealEstateStrategy $strategy, string $test): float => $tests['results'][$strategy->id][$test]['net_worth'] - $tests['results'][$strategy->id]['planned']['net_worth'];

            expect(array_column($tests['tests'], 'key'))->toBe(['planned', 'appreciation', 'rates', 'rent', 'all'])
                // A year at -10% on the $300,000 owned.
                ->and($of($hold, 'appreciation'))->toEqualWithDelta(-30000, 0.05)
                // The loan it has keeps its rate; only one it takes costs more.
                ->and($of($hold, 'rates'))->toEqual(0.0)
                ->and($of($buy, 'rates'))->toBeLessThan(0.0)
                // Half of a year's $2,000 a month, before what it saves in tax.
                ->and($of($hold, 'rent'))->toEqualWithDelta(-12000, 0.05)
                ->and($of($hold, 'all'))->toEqualWithDelta(-42000, 0.05);
        }));
});

it('holds the comparison to the most strategies at once', function () {
    $user = User::factory()->create();
    config(['finance.real_estate_strategizer.max_strategies' => 3]);

    $this->actingAs($user)->post(route('finance.real-estate.strategies.starters'))->assertSessionHas('success');
    $this->actingAs($user)->post(route('finance.real-estate.strategies.starters'))->assertSessionHas('error');
    $this->actingAs($user)->post(route('finance.real-estate.strategies.store'), ['name' => 'Third', 'financing' => 'cash']);
    $this->actingAs($user)->post(route('finance.real-estate.strategies.store'), ['name' => 'Fourth', 'financing' => 'cash'])->assertSessionHas('error');

    expect(RealEstateStrategy::query()->onlyOwnedBy($user)->pluck('name')->all())->toBe(['Cash only', '25% down', 'Third']);
});

it('will not touch another user\'s strategy', function () {
    $strategy = RealEstateStrategy::factory()->create();
    $user = User::factory()->create();

    $this->actingAs($user)->patch(route('finance.real-estate.strategies.update', $strategy), ['name' => 'Mine', 'financing' => 'cash'])->assertNotFound();
    $this->actingAs($user)->delete(route('finance.real-estate.strategies.destroy', $strategy))->assertNotFound();
    $this->actingAs($user)->post(route('finance.real-estate.strategies.duplicate', $strategy))->assertNotFound();
});

it('copies the plan to the guest scaled, pointed at the guest\'s rentals and accounts', function () {
    ['user' => $user, 'flotilla' => $flotilla, 'savings' => $savings] = strategizerFleet();
    RealEstatePlan::factory()->create(['user_id' => $user->id, 'flotilla_ids' => [$flotilla->id, 999999], 'account_ids' => [$savings->id], 'price' => 400000, 'monthly_contribution' => 3000]);
    RealEstateStrategy::factory()->create(['user_id' => $user->id, 'name' => 'My secret plan']);
    $guest = User::factory()->create();

    app(GuestFleet::class)->copy($user, $guest, 0.5);

    $plan = RealEstatePlan::query()->onlyOwnedBy($guest)->sole();

    expect($plan)->price->toEqual(200000.0)->monthly_contribution->toEqual(1500.0)
        ->flotilla_ids->toBe([Flotilla::query()->onlyOwnedBy($guest)->sole()->id])
        ->account_ids->toBe([Holding::query()->onlyOwnedBy($guest)->where('type', 'savings')->sole()->id])
        ->and(RealEstateStrategy::query()->onlyOwnedBy($guest)->sole()->name)->toBe('Strategy 1');
});

it('taxes a sale\'s recaptured depreciation at no more than 25% federally, and frees suspended losses', function () {
    $user = User::factory()->create();
    $profile = Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1980-01-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 0, 'filing_status' => 'single', 'state' => null]);
    // Deep in the 35% bracket.
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 40000, 'frequency' => 'monthly', 'taxation' => 'income_only']);

    $saleTax = app(RentalInputs::class)->household(app(Fleet::class)->flows($user), $profile->fresh(), 2027, 2027)['sale_tax'];

    // Recapture capped at 25%; the gain at 15% (20% starts higher up); the
    // freed losses off ordinary income at 35%.
    expect($saleTax(2027, 10000, 0, 0))->toEqualWithDelta(2500, 0.01)
        ->and($saleTax(2027, 0, 10000, 0))->toEqualWithDelta(1500, 0.01)
        ->and($saleTax(2027, 0, 0, 10000))->toEqualWithDelta(-3500, 0.01);
});
