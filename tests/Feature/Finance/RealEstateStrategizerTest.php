<?php

use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\Finance\RealEstatePlan;
use App\Models\Finance\RealEstateStrategy;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\GuestFleet;
use App\Services\Finance\RealEstatePortfolio;
use App\Services\Finance\RentalInputs;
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

it('saves the plan, taking only the user\'s own rentals and accounts', function () {
    ['user' => $user, 'flotilla' => $flotilla, 'savings' => $savings] = strategizerFleet();
    $theirs = strategizerFleet();
    $plan = [...config('finance.real_estate_strategizer.plan'), 'flotilla_ids' => [$flotilla->id], 'account_ids' => [$savings->id], 'appreciation' => 4];

    $this->actingAs($user)->put(route('finance.real-estate.plan'), [...$plan, 'account_ids' => [$theirs['savings']->id]])
        ->assertSessionHasErrors('account_ids.0');
    $this->actingAs($user)->put(route('finance.real-estate.plan'), [...$plan, 'flotilla_ids' => [$theirs['flotilla']->id]])
        ->assertSessionHasErrors('flotilla_ids.0');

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
