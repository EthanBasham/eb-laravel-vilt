<?php

use Illuminate\Support\Carbon;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use App\Models\Finance\RealEstatePlan;
use App\Models\Finance\RealEstateStrategy;
use App\Models\Finance\Scenario;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Services\Finance\OperationPlanBoard;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * Someone of 40 on $60,000 until 65, spending $24,000 and planning to 80,
 * with $100,000 in a brokerage account. Nothing grows and prices hold still.
 */
function propertyOwner(array $profile = []): User
{
    $user = User::factory()->create();
    $flow = ['user_id' => $user->id, 'annual_growth_rate' => 0];

    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-01-15', 'retirement_age' => 65, 'life_expectancy' => 80, 'inflation_rate' => 0, ...$profile]);
    Holding::factory()->for($user)->create(['balance' => 100000, 'annual_rate' => 0]);
    Flow::factory()->income('salary')->create([...$flow, 'name' => 'Pay', 'amount' => 5000, 'taxation' => 'w2']);
    Flow::factory()->create([...$flow, 'name' => 'Living', 'amount' => 2000]);

    return $user;
}

/**
 * A $300,000 house with $100,000 owed at no interest, $1,000 of it paid a
 * month, and $200 a month of property tax.
 */
function scenarioHouse(User $user, ?Flotilla $flotilla = null, float $value = 300000): Holding
{
    $house = Holding::factory()->for($user)->create(['name' => 'Oak St', 'type' => 'real_estate', 'balance' => $value, 'annual_rate' => 0, 'flotilla_id' => $flotilla?->id]);
    Holding::factory()->for($user)->create(['name' => 'Oak St loan', 'side' => 'liability', 'type' => 'mortgage', 'balance' => 100000, 'annual_rate' => 0, 'monthly_contribution' => 1000, 'secured_by_id' => $house->id, 'flotilla_id' => $flotilla?->id]);
    Flow::factory()->create(['user_id' => $user->id, 'holding_id' => $house->id, 'category' => 'taxes', 'amount' => 200, 'annual_growth_rate' => 0]);

    return $house;
}

/** The same house, bought for $275,000, none of it land, and let since January 2024 at $2,000 a month. */
function scenarioRental(User $user, float $value = 300000, float $paid = 275000): Holding
{
    $flotilla = Flotilla::factory()->for($user)->create(['purchase_price' => $paid, 'purchased_on' => '2024-01-01', 'land_percent' => 0]);
    $house = scenarioHouse($user, $flotilla, $value);
    Flow::factory()->income('rental')->create(['user_id' => $user->id, 'holding_id' => $house->id, 'amount' => 2000, 'annual_growth_rate' => 0, 'taxation' => 'income_only']);

    return $house;
}

function saleOf(Holding $house, string $on = '2028-07-01', array $settings = []): Scenario
{
    return Scenario::factory()->create(['user_id' => $house->user_id, 'kind' => 'sell', 'starts_on' => $on, 'holding_id' => $house->id, 'selling_percent' => 10, ...$settings]);
}

/**
 * The plan with the scenarios on it, and the same plan with none.
 *
 * @param  list<Scenario>  $scenarios
 * @return array{0: array<string, mixed>, 1: array<string, mixed>} Rows keyed by year.
 */
function propertyRuns(User $user, array $scenarios, array $plan = []): array
{
    $plans = [OperationPlan::factory()->create(['user_id' => $user->id, ...$plan]), OperationPlan::factory()->create(['user_id' => $user->id, ...$plan])];
    $plans[0]->scenarios()->attach(array_column($scenarios, 'id'));
    $runs = app(OperationPlanBoard::class)->for($user)['plans'];

    return array_map(function (OperationPlan $one) use ($runs): array {
        $run = $runs->firstWhere('id', $one->id);

        return [...$run, 'rows' => array_column($run['rows'], null, 'year')];
    }, $plans);
}

it('sells a home: its loan paid off, its costs ended and the rest saved untaxed', function () {
    $user = propertyOwner();
    $house = scenarioHouse($user);

    [$with, $without] = propertyRuns($user, [saleOf($house, settings: ['cost_basis' => 50000, 'is_own_home' => true])]);

    // October 2026 is paid already: 20 payments to July 2028 leaves $80,000.
    expect($with['properties'])->toEqual([['kind' => 'sell', 'name' => 'Oak St', 'year' => 2028, 'price' => 300000, 'selling_costs' => 30000, 'owed' => 80000, 'left' => 190000, 'taxed' => 0]])
        ->and($with['rows'][2027])->toEqual($without['rows'][2027])
        ->and($with['rows'][2028])->toMatchArray(['property' => 0, 'debts' => 0, 'spent' => $without['rows'][2028]['spent'], 'scenarios' => -6 * 1200, 'tax' => $without['rows'][2028]['tax']])
        // The sale, and six months of payments and property tax.
        ->and($with['rows'][2028]['money'] - $without['rows'][2028]['money'])->toEqualWithDelta(190000 + 7200, 2)
        ->and($with['rows'][2029]['scenarios'])->toEqual(-14400);
});

it('taxes the gain over what was paid, past what a home is let off', function (array $settings, string $status, float $taxed) {
    $user = propertyOwner(['filing_status' => $status]);
    $house = scenarioHouse($user, value: 1000000);

    [$with, $without] = propertyRuns($user, [saleOf($house, settings: $settings)]);

    // It fetches $900,000 after selling costs.
    expect($with['properties'][0]['taxed'])->toEqual($taxed)
        ->and($with['rows'][2028]['tax'] > $without['rows'][2028]['tax'])->toBe($taxed > 0);
})->with([
    'lived in, single' => [['cost_basis' => 100000, 'is_own_home' => true], 'single', 550000],
    'lived in, married' => [['cost_basis' => 100000, 'is_own_home' => true], 'married_joint', 300000],
    'never lived in' => [['cost_basis' => 100000, 'is_own_home' => false], 'single', 800000],
    'sold at a loss' => [['cost_basis' => 950000, 'is_own_home' => false], 'single', 0],
]);

it('taxes a rental on the depreciation it took, recaptured at no more than 25%', function () {
    $user = propertyOwner(['state' => null]);
    Flow::query()->onlyOwnedBy($user)->where('name', 'Pay')->update(['amount' => 40000]);
    // $10,000 of depreciation a year from January 2024, half a month in the first.
    $house = scenarioRental($user);

    [$with, $without] = propertyRuns($user, [saleOf($house, '2028-01-01')]);
    $depreciated = 10000 * (47.5 / 12);

    // $270,000 less $275,000 paid is a loss of $5,000, before the depreciation.
    expect($with['properties'][0]['taxed'])->toEqualWithDelta($depreciated - 5000, 1);

    // At $480,000 of pay the rent it no longer has was taxed in the 35% bracket.
    $lessRentTax = $without['rows'][2028]['tax'] - $with['rows'][2028]['tax'] + 0.25 * ($depreciated - 5000);
    expect($lessRentTax)->toEqualWithDelta(0.35 * (24000 - 2400 - 10000), 60);
});

it('frees the losses a rental has carried when it is the last one sold', function () {
    // Passive losses are only carried: $275,000 over 27.5 years against little rent.
    $user = propertyOwner(['rental_losses' => 'passive']);
    $house = scenarioRental($user);
    Flow::query()->onlyOwnedBy($user)->where('category', 'rental')->update(['amount' => 200]);

    [$with, $without] = propertyRuns($user, [saleOf($house, '2029-01-01', ['cost_basis' => 400000])]);

    // No gain, and three years of $10,000 lost come off the year's pay.
    expect($with['properties'][0]['taxed'])->toEqual(0)
        ->and($with['rows'][2029]['tax'])->toBeLessThan($without['rows'][2029]['tax'] - 3000)
        ->and($with['rows'][2030]['tax'])->toEqual($without['rows'][2030]['tax']);
});

it('sells for what the outlook has it worth, and finds what a sale falls short by', function () {
    $user = propertyOwner();
    $house = scenarioHouse($user);
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'inflation_rate' => 0]);
    $outlook->outlookHoldings()->create(['holding_id' => $house->id, 'overrides' => [2027 => 80000]]);

    [$with, $without] = propertyRuns($user, [saleOf($house, '2028-01-01', ['cost_basis' => 300000])], ['outlook_id' => $outlook->id]);

    // $80,000 less $8,000 to sell it, with $86,000 owed.
    expect($with['properties'][0])->toMatchArray(['price' => 80000, 'owed' => 86000, 'left' => -14000])
        ->and($with['rows'][2028]['scenarios'])->toEqual(14000 - 14400)
        ->and($with['rows'][2028]['spent'])->toEqual($without['rows'][2028]['spent']);
});

it('rents out a home: rent against its costs and loan, taxed after depreciation', function () {
    $user = propertyOwner();
    // Low enough for all of the rent to be taxed at 12%.
    Flow::query()->onlyOwnedBy($user)->where('name', 'Pay')->update(['amount' => 4000]);
    $house = scenarioHouse($user);
    $rented = Scenario::factory()->create(['user_id' => $user->id, 'kind' => 'rent_out', 'starts_on' => '2028-07-01', 'holding_id' => $house->id, 'monthly_rent' => 2000, 'vacancy_percent' => 5, 'monthly_cost' => 100, 'cost_basis' => 275000]);

    [$with, $without] = propertyRuns($user, [$rented]);
    $change = fn (string $figure, int $year): float => $with['rows'][$year][$figure] - $without['rows'][$year][$figure];

    expect($with['properties'][0])->toMatchArray(['kind' => 'rent_out', 'rent' => 1900, 'costs' => 1300, 'left' => 600])
        ->and($change('money', 2027))->toEqual(0)
        ->and($change('income', 2028))->toEqualWithDelta(6 * 1900, 1)
        ->and($with['rows'][2028]['scenarios'])->toEqual(600)
        ->and($with['rows'][2029]['spent'])->toEqual($without['rows'][2029]['spent'])
        ->and($change('property', 2029))->toEqual(0);

    // $22,800 less $1,200, $2,400 of property tax and $8,000 of depreciation, at 12%;
    // in 2028 six months of each, and half a month less depreciation.
    expect($change('tax', 2029))->toEqualWithDelta(0.12 * (22800 - 1200 - 2400 - 8000), 5)
        ->and($change('tax', 2028))->toEqualWithDelta(0.12 * (11400 - 600 - 1200 - 8000 * 5.5 / 12), 5);
});

it('sells a home it has rented out, recapturing what was depreciated', function () {
    $user = propertyOwner();
    $house = scenarioHouse($user);
    $rented = Scenario::factory()->create(['user_id' => $user->id, 'kind' => 'rent_out', 'starts_on' => '2027-01-01', 'holding_id' => $house->id, 'monthly_rent' => 2000, 'cost_basis' => 275000]);

    [$with] = propertyRuns($user, [$rented, saleOf($house, '2029-01-01', ['cost_basis' => 275000, 'is_own_home' => true])]);

    // $8,000 a year for 23.5 months, less the $5,000 it sells below cost; the exclusion does not reach it.
    expect($with['properties'][1]['taxed'])->toEqualWithDelta(8000 * 23.5 / 12 - 5000, 1)
        ->and($with['rows'][2029]['income'])->toEqualWithDelta(60000 + $with['properties'][1]['left'], 1);
});

it('keeps an amount set to be spent for living on, and saves the sale', function () {
    $user = propertyOwner();
    $house = scenarioHouse($user);
    $rule = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'spending_rule' => 'fixed', 'spending_amount' => 20000]);
    Holding::query()->where('name', 'Oak St loan')->update(['balance' => 0]);

    [$with, $without] = propertyRuns($user, [saleOf($house, '2055-01-01', ['cost_basis' => 300000])], ['withdrawal_strategy_id' => $rule->id]);

    expect($with['rows'][2055]['spent'])->toEqualWithDelta($without['rows'][2055]['spent'], 2)
        // The sale, and $2,400 of property tax no longer drawn for.
        ->and($with['rows'][2055]['money'] - $without['rows'][2055]['money'])->toEqualWithDelta(270000 + 2400, 2);
});

it('buys rentals with what a sale leaves', function () {
    $user = propertyOwner();
    $house = scenarioHouse($user);
    Holding::query()->onlyOwnedBy($user)->where('balance', 100000)->where('side', 'asset')->update(['balance' => 0]);
    RealEstatePlan::factory()->create(['user_id' => $user->id, 'price' => 180000, 'closing_percent' => 0, 'reserve_months' => 0, 'appreciation' => 0]);
    $strategy = RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id, 'max_properties' => 1]);

    [$with, $without] = propertyRuns($user, [saleOf($house, settings: ['cost_basis' => 300000])], ['real_estate_strategy_id' => $strategy->id]);

    expect($with['purchases']['years'])->toBe([2029])
        ->and($without['purchases']['years'][0] ?? 9999)->toBeGreaterThan(2029);
});

it('does nothing once the property is deleted, or sold already', function () {
    $user = propertyOwner();
    $house = scenarioHouse($user);
    $first = saleOf($house, '2028-01-01', ['cost_basis' => 300000]);

    [$with] = propertyRuns($user, [$first, saleOf($house, '2030-01-01', ['cost_basis' => 300000])]);
    expect($with['properties'])->toHaveCount(1);

    Holding::query()->where('secured_by_id', $house->id)->delete();
    $house->delete();
    [$with, $without] = propertyRuns($user, [$first->fresh()]);
    expect($with['properties'])->toBe([])
        ->and($with['rows'])->toEqual($without['rows']);
});

it('works out what is owed as any month opens', function () {
    $user = propertyOwner();
    scenarioHouse($user);
    $loan = Holding::query()->where('name', 'Oak St loan')->sole();

    expect($loan->balanceBefore(Carbon::parse('2026-10-01')))->toEqual(100000)
        ->and($loan->balanceBefore(Carbon::parse('2027-01-01')))->toEqual($loan->balancesByYear(2026)[2026])
        ->and($loan->balanceBefore(Carbon::parse('2040-01-01')))->toEqual(0);
});

it('saves a sale, and asks for what it cannot do without', function () {
    $user = propertyOwner();
    $home = scenarioHouse($user);
    $rental = scenarioRental($user);
    $theirs = Holding::factory()->create(['type' => 'real_estate']);
    $sale = ['name' => 'Sell', 'kind' => 'sell', 'starts_on' => '2028-07', 'selling_percent' => 6];
    $rent = ['name' => 'Let', 'kind' => 'rent_out', 'starts_on' => '2028-07', 'monthly_rent' => 2000, 'cost_basis' => 5];
    $post = fn (array $input) => $this->actingAs($user)->post(route('finance.scenarios.store'), $input);

    $post([...$sale, 'holding_id' => $home->id])->assertSessionHasErrors('cost_basis');
    $post([...$sale, 'holding_id' => $theirs->id, 'cost_basis' => 5])->assertSessionHasErrors('holding_id');
    $post($sale)->assertSessionHasErrors('holding_id');
    $post([...$rent, 'holding_id' => $rental->id])->assertSessionHasErrors('holding_id');
    expect(Scenario::query()->count())->toBe(0);

    $post([...$sale, 'holding_id' => $rental->id, 'is_own_home' => false, 'monthly_rent' => 5])->assertSessionHasNoErrors();
    $post([...$rent, 'holding_id' => $home->id])->assertSessionHasNoErrors();

    expect(Scenario::query()->where('kind', 'sell')->sole()->only(['holding_id', 'selling_percent', 'cost_basis', 'is_own_home', 'monthly_rent']))
        ->toEqual(['holding_id' => $rental->id, 'selling_percent' => 6, 'cost_basis' => null, 'is_own_home' => false, 'monthly_rent' => null]);

    $this->get(route('finance.plans'))->assertInertia(fn ($page) => $page
        ->where('properties.0', ['id' => $home->id, 'name' => 'Oak St', 'cost' => null, 'is_rented' => false])
        ->where('properties.1', ['id' => $rental->id, 'name' => 'Oak St', 'cost' => 275000, 'is_rented' => true]));
});

it('finds the tax a sale does not cover once, under an amount set to be spent', function () {
    $user = propertyOwner(['retirement_age' => 40]);
    $house = scenarioHouse($user);
    Holding::query()->where('name', 'Oak St loan')->update(['balance' => 280000]);
    $rule = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'spending_rule' => 'fixed', 'spending_amount' => 20000]);
    $sale = saleOf($house, '2028-01-01', ['cost_basis' => 50000]);

    [$with, $without] = propertyRuns($user, [$sale], ['withdrawal_strategy_id' => $rule->id]);
    $extraTax = $with['rows'][2028]['tax'] - $without['rows'][2028]['tax'];

    // Little is left of it, and more than that is owed on the gain.
    expect($with['properties'][0]['left'])->toBeLessThan($extraTax - 500)
        ->and($with['rows'][2028]['spent'])->toEqualWithDelta($without['rows'][2028]['spent'], 2);
});

it('rents out a home that was let before, taking its depreciation and interest once', function () {
    $user = propertyOwner();
    $house = scenarioRental($user);
    Flow::query()->onlyOwnedBy($user)->where('category', 'rental')->update(['starts_on' => '2024-01-01', 'ends_on' => '2025-06-30']);
    $rented = Scenario::factory()->create(['user_id' => $user->id, 'kind' => 'rent_out', 'starts_on' => '2028-01-01', 'holding_id' => $house->id, 'monthly_rent' => 2000, 'cost_basis' => 275000]);
    Flow::query()->onlyOwnedBy($user)->where('name', 'Pay')->update(['amount' => 4000]);

    [$with, $without] = propertyRuns($user, [$rented]);

    expect($with['properties'][0])->toMatchArray(['kind' => 'rent_out', 'rent' => 2000])
        ->and($with['rows'][2029]['income'] - $without['rows'][2029]['income'])->toEqualWithDelta(24000, 1)
        // Never more taken in a year than what is left of $275,000 over 27.5 years.
        ->and($with['rows'][2029]['tax'] - $without['rows'][2029]['tax'])->toBeGreaterThan(0.12 * (24000 - 2400 - 10000) - 5);
});
