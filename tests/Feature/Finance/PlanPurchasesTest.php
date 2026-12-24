<?php

use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Profile;
use App\Models\Finance\RealEstatePlan;
use App\Models\Finance\RealEstateStrategy;
use App\Models\Finance\Scenario;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Services\Finance\OperationPlanBoard;
use App\Services\Finance\RealEstateStrategizerBoard;
use App\Services\Finance\RetirementEngine;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * Someone of 40, paid $4,000 a month tax-free until 65 and spending $3,000,
 * so with $12,000 to spare a year, and $90,000 in a brokerage account.
 * Nothing grows and prices hold still. The property they would buy is
 * $100,000, rented at $1,000 a month and costing $200 a month in tax.
 */
function buyer(array $property = []): User
{
    $user = User::factory()->create();

    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-01-15', 'retirement_age' => 65, 'life_expectancy' => 80, 'inflation_rate' => 0]);
    Holding::factory()->for($user)->create(['balance' => 90000, 'annual_rate' => 0]);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 4000, 'annual_growth_rate' => 0, 'taxation' => null]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 3000, 'annual_growth_rate' => 0]);
    RealEstatePlan::factory()->create([
        'user_id' => $user->id, 'price' => 100000, 'monthly_rent' => 1000, 'property_tax' => 2400, 'insurance' => 0, 'monthly_hoa' => 0, 'maintenance_percent' => 0,
        'management_percent' => 0, 'vacancy_rate' => 0, 'closing_percent' => 0, 'mortgage_rate' => 6, 'reserve_months' => 0, 'appreciation' => 0, 'rent_growth' => 0, ...$property,
    ]);

    return $user;
}

/** @return array<string, mixed> The plan's run, its rows by year. */
function buying(User $user, ?RealEstateStrategy $strategy, array $settings = [], array $scenarios = []): array
{
    $plan = OperationPlan::factory()->create(['user_id' => $user->id, 'real_estate_strategy_id' => $strategy?->id, ...$settings]);
    $plan->scenarios()->attach($scenarios);
    $run = app(OperationPlanBoard::class)->for($user)['plans']->firstWhere('id', $plan->id);

    return [...$run, 'rows' => array_column($run['rows'], null, 'year')];
}

it('buys the January after its savings cover the price, and lives on the same', function () {
    $user = buyer();
    $before = buying($user, null);
    $run = buying($user, RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id, 'max_properties' => 1]));

    // $102,000 at the end of 2026.
    expect($run['purchases']['years'])->toBe([2027])
        ->and($run['purchases']['monthly_today'])->toEqual(800)
        ->and($run['rows'][2026])->toMatchArray(['doors' => 0, 'taxable' => 102000, 'net_worth' => 102000])
        ->and($run['rows'][2027])->toMatchArray(['doors' => 1, 'spent_on_rentals' => 100000, 'rent_left' => 9600, 'property' => 100000, 'debts' => 0, 'spent' => 36000])
        // What was left, the year's $12,000 to spare and the rent, less its tax.
        ->and($run['rows'][2027]['taxable'])->toEqual(2000 + 12000 + 9600 - $run['rows'][2027]['tax'])
        ->and($run['rows'][2028]['spent_on_rentals'])->toEqual(0)
        // Later on the household with no rent runs out.
        ->and(array_slice(array_column($run['rows'], 'spent'), 0, 25))->toEqual(array_slice(array_column($before['rows'], 'spent'), 0, 25))
        ->and($run['summary'])->toMatchArray(['bought' => 1, 'rent_at_retirement' => 9600]);
});

it('owns what the strategizer would, for the same purchase', function () {
    $user = buyer(['starting_cash' => 1000000, 'closing_percent' => 3, 'maintenance_percent' => 1, 'management_percent' => 8, 'vacancy_rate' => 5, 'appreciation' => 3, 'rent_growth' => 2, 'years' => 20]);
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 200000]);
    // The strategizer buys at the end of its first month, December, to earn from January.
    test()->travelTo('2026-11-10 09:00:00');
    $strategy = RealEstateStrategy::factory()->create(['user_id' => $user->id, 'max_properties' => 1]);

    $theirs = array_column(app(RealEstateStrategizerBoard::class)->for($user)['strategies'][0]['years'], null, 'year');
    $ours = buying($user, $strategy)['rows'];

    foreach ([2027, 2035, 2045] as $year) {
        expect($ours[$year]['property'])->toEqualWithDelta($theirs[$year]['value'], 1)
            ->and($ours[$year]['debts'])->toEqualWithDelta($theirs[$year]['debt'], 1)
            ->and($ours[$year]['rent_left'])->toEqualWithDelta($theirs[$year]['cash_flow'], 1);
    }
});

it('buys as many as its savings cover, up to the strategy\'s most and no later than retirement', function (?int $most, array $settings, array $years) {
    $user = buyer(['price' => 50000]);
    $strategy = RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id, 'max_properties' => $most]);

    expect(buying($user, $strategy, $settings)['purchases']['years'])->toBe($years);
})->with([
    'two at once' => [2, [], [2027, 2027]],
    'one' => [1, [], [2027]],
    'retiring the year after the first' => [null, ['retirement_age' => 42], [2027, 2027]],
    'retiring before any' => [null, ['retirement_age' => 41], []],
]);

it('leaves the reserve and the cushion alone', function (int $reserveMonths, ?float $cushion, int $year, float $needs) {
    $user = buyer(['reserve_months' => $reserveMonths]);
    $strategy = RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id, 'max_properties' => 1]);

    $run = buying($user, $strategy, ['purchase_cushion' => $cushion]);

    // $102,000 at the end of 2026 and $12,000 more each year.
    expect($run['purchases'])->toMatchArray(['years' => [$year], 'first_needs' => $needs]);
})->with([
    'neither' => [0, null, 2027, 100000],
    'ten months of its costs' => [10, null, 2027, 102000],
    'a cushion' => [0, 20000, 2029, 120000],
    'both' => [10, 20000, 2029, 122000],
]);

it('counts what the rentals already owned cost in the reserve', function () {
    $user = buyer(['reserve_months' => 10]);
    $strategy = RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id]);
    $flotilla = Flotilla::factory()->for($user)->create();
    $house = Holding::factory()->for($user)->create(['type' => 'real_estate', 'balance' => 100000, 'annual_rate' => 0, 'flotilla_id' => $flotilla->id]);
    Flow::factory()->income('rental')->create(['user_id' => $user->id, 'holding_id' => $house->id, 'amount' => 500, 'annual_growth_rate' => 0, 'taxation' => null]);
    Flow::factory()->create(['user_id' => $user->id, 'holding_id' => $house->id, 'amount' => 500, 'annual_growth_rate' => 0]);

    expect(buying($user, $strategy)['purchases']['first_needs'])->toEqual(100000 + 10 * 500 + 10 * 200);
});

it('never pays for a rental from retirement accounts or cash', function () {
    $user = buyer();
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 0]);
    Holding::factory()->for($user)->retirement('roth')->create(['balance' => 500000, 'annual_rate' => 0]);
    Holding::factory()->for($user)->create(['type' => 'checking', 'balance' => 500000]);

    $run = buying($user, RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id, 'max_properties' => 1]));

    // Eight whole years, and this one, of $12,000 to spare.
    expect($run['purchases']['years'])->toBe([2035])
        ->and($run['rows'][2035]['roth'])->toEqual(500000)
        ->and($run['rows'][2035]['cash'])->toEqual(500000);
});

it('taxes the gain on the savings it sells', function () {
    $tax = function (float $rate): float {
        $user = buyer();
        Holding::query()->onlyOwnedBy($user)->update(['annual_rate' => $rate]);
        Flow::query()->onlyOwnedBy($user)->where('direction', 'income')->update(['amount' => 20000, 'taxation' => 'w2']);
        $strategy = RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id, 'max_properties' => 1]);

        // Wait for the cushion, so that the savings have grown.
        $run = buying($user, $strategy, ['purchase_cushion' => 1000000]);
        $year = $run['purchases']['years'][0];

        return $run['rows'][$year]['tax'] - buying($user, null)['rows'][$year]['tax'];
    };

    // Growing savings owe tax on their gain; the rent's tax is in both.
    expect($tax(8))->toBeGreaterThan($tax(0) + 2000);
});

it('shelters the rent with interest and depreciation', function () {
    $user = buyer();
    Flow::query()->onlyOwnedBy($user)->where('direction', 'income')->update(['amount' => 6000, 'taxation' => 'w2']);
    $strategy = RealEstateStrategy::factory()->create(['user_id' => $user->id, 'down_percent' => 25, 'max_properties' => 1]);

    $run = buying($user, $strategy);
    $extra = $run['rows'][2028]['tax'] - buying($user, null)['rows'][2028]['tax'];

    // $9,600 of net rent, less about $4,400 of interest and $2,909 of depreciation.
    expect($extra)->toBeGreaterThan(0)->toBeLessThan(0.3 * 2600)
        ->and($run['rows'][2027]['debts'])->toBeGreaterThan(74000)->toBeLessThan(75000);
});

it('buys nothing a lender would turn down', function () {
    $user = buyer(['minimum_dscr' => 3]);
    $strategy = RealEstateStrategy::factory()->create(['user_id' => $user->id, 'down_percent' => 25]);

    expect(buying($user, $strategy)['purchases'])->toMatchArray(['years' => [], 'refused_in' => 2027]);
});

it('pays for a rental that loses money on top of a set amount to spend', function () {
    $user = buyer(['monthly_rent' => 100]);
    $rule = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'spending_rule' => 'fixed', 'spending_amount' => 10000]);
    $strategy = RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id, 'max_properties' => 1]);

    $run = buying($user, $strategy, ['withdrawal_strategy_id' => $rule->id]);

    expect($run['rows'][2051])->toMatchArray(['rent_left' => -1200, 'withdrawn' => 11200, 'spent' => 10000]);
});

it('buys later once a scenario has taken the money', function () {
    $user = buyer();
    $strategy = RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id, 'max_properties' => 1]);
    $wedding = Scenario::factory()->create(['user_id' => $user->id, 'starts_on' => '2026-11-01', 'upfront_cost' => 20000]);

    $run = buying($user, $strategy, scenarios: [$wedding->id]);

    // $82,000 at the end of 2026.
    expect($run['purchases']['years'])->toBe([2029])
        ->and($run['without']['bought'])->toBe(1)
        ->and($run['rows'][2026]['spent'])->toEqual(36000);
});

it('saves a real estate strategy on a plan, only one of the user\'s own', function () {
    $user = buyer();
    $strategy = RealEstateStrategy::factory()->create(['user_id' => $user->id]);
    $theirs = RealEstateStrategy::factory()->create();

    $this->actingAs($user)->post(route('finance.plans.store'), ['name' => 'Landlord', 'real_estate_strategy_id' => $strategy->id, 'purchase_cushion' => 5000])->assertSessionHasNoErrors();
    $this->actingAs($user)->post(route('finance.plans.store'), ['name' => 'Odd', 'real_estate_strategy_id' => $theirs->id])->assertSessionHasErrors('real_estate_strategy_id');

    expect(OperationPlan::query()->onlyOwnedBy($user)->sole()->only(['real_estate_strategy_id', 'purchase_cushion']))->toEqual(['real_estate_strategy_id' => $strategy->id, 'purchase_cushion' => 5000])
        ->and(app(RealEstateStrategizerBoard::class)->for($user)['strategies'][0]['plans'])->toBe(['Landlord']);

    $strategy->delete();
    expect(OperationPlan::query()->onlyOwnedBy($user)->sole()->real_estate_strategy_id)->toBeNull();
});

it('buys the same rentals whatever change is tried on the plan', function () {
    // Each loses $200 a month: more savings would buy more of them.
    $user = buyer(['property_tax' => 14400]);
    $strategy = RealEstateStrategy::factory()->cash()->create(['user_id' => $user->id]);
    $plan = OperationPlan::factory()->create(['user_id' => $user->id, 'real_estate_strategy_id' => $strategy->id]);
    $board = app(OperationPlanBoard::class);

    expect($board->for($user)['plans'][0]['purchases']['monthly_today'])->toEqual(-200)
        ->and($board->reaching($user, $plan, 64))->toMatchArray(['status' => 'short'])
        ->and($board->reaching($user, $plan, 64)['save'])->toBeGreaterThan(0);
});

it('finds the rest of a purchase elsewhere in a market that took the savings for it', function () {
    $user = buyer();
    $engine = app(RetirementEngine::class);
    $world = $engine->world($user);
    $year = ['income' => 0.0, 'expenses' => 0.0, 'taxed' => []];
    $years = array_fill_keys(range(2026, 2066), $year);
    $years[2027]['purchase'] = 80000.0;

    // $90,000 falls by half before the $80,000 is due.
    $rows = $engine->run($world, $years, path: ['shocks' => [-50.0], 'inflation' => []])['rows'];

    expect($rows[1]['taxable'])->toEqual(0)
        ->and($rows[1]['unmet'])->toEqual(35000);
});
