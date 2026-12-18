<?php

use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\LoanRecord;
use App\Models\Finance\Profile;
use App\Models\User;
use App\Services\Finance\RentalProjection;
use Carbon\CarbonImmutable;

beforeEach(fn () => test()->travelTo('2026-12-18 09:00:00'));

/**
 * A rental with no inflation: a $300,000 house growing 0%, a $200,000
 * mortgage at 6%, and $2,000 of rent.
 *
 * @param  array<string, mixed>  $flotilla
 * @return array{user: User, flotilla: Flotilla, house: Holding, mortgage: Holding, rent: Flow}
 */
function heldRental(array $flotilla = [], array $profile = []): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1980-01-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 0, ...$profile]);
    $flotilla = Flotilla::factory()->create(['user_id' => $user->id, 'name' => '12 Elm St', ...$flotilla]);
    $house = Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'name' => '12 Elm St', 'balance' => 300000, 'annual_rate' => 0]);
    $mortgage = Holding::factory()->liability()->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'name' => '12 Elm St Mortgage', 'balance' => 200000, 'annual_rate' => 6, 'monthly_contribution' => 1199.10, 'secured_by_id' => $house->id]);
    $rent = Flow::factory()->income('rental')->create(['user_id' => $user->id, 'holding_id' => $house->id, 'name' => 'Rent', 'amount' => 2000]);

    return compact('user', 'flotilla', 'house', 'mortgage', 'rent');
}

/**
 * The plan RentalProjection runs on, with nothing in it but what a test gives.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function rentalPlan(array $overrides = []): array
{
    return [
        'start' => CarbonImmutable::parse('2027-01-01'),
        'months' => 24,
        'value' => 300000,
        'appreciation' => 0,
        'loans' => [],
        'rent' => array_fill(0, 24, 0.0),
        'vacancy' => 0,
        'costs' => [],
        'marginal_rates' => [2027 => 20, 2028 => 20],
        'allowances' => [2027 => 25000, 2028 => 25000],
        ...$overrides,
    ];
}

// The arithmetic

it('pays a loan down month by month, and counts the paydown and appreciation as equity gained', function () {
    $result = (new RentalProjection)->run(rentalPlan([
        'months' => 12,
        'appreciation' => 12,
        'loans' => [['balance' => 100000, 'rate' => 6, 'payment' => 599.55]],
        'rent' => array_fill(0, 12, 2000.0),
        'costs' => ['taxes_insurance' => array_fill(0, 12, 500.0)],
    ]));

    $first = $result['months'][0];

    expect($first)
        ->interest->toBe(500.0)
        ->principal->toBe(99.55)
        ->cash_flow->toBe(900.45)
        ->balance->toBe(99900.45)
        ->appreciation->toEqualWithDelta(300000 * (1.12 ** (1 / 12) - 1), 0.01)
        ->and($result['years'][0]['value'])->toEqualWithDelta(336000, 0.01)
        ->and($result['years'][0]['equity_gain'])->toEqualWithDelta(36000 + $result['years'][0]['principal'], 0.01);
});

it('depreciates by straight line, half a month in the first, never past the basis', function () {
    $result = (new RentalProjection)->run(rentalPlan([
        'months' => 24,
        'depreciation' => ['basis' => 6000, 'from' => CarbonImmutable::parse('2027-01-15'), 'years' => 1],
    ]));

    expect(array_column($result['months'], 'depreciation'))
        ->toBe([250.0, ...array_fill(0, 11, 500.0), 250.0, ...array_fill(0, 11, 0.0)])
        ->and($result['years'][0]['depreciation'] + $result['years'][1]['depreciation'])->toBe(6000.0);
});

it('lets depreciation shelter the rent, and taxes what it leaves', function () {
    $result = (new RentalProjection)->run(rentalPlan([
        'months' => 12,
        'rent' => array_fill(0, 12, 1000.0),
        'depreciation' => ['basis' => 330000, 'from' => CarbonImmutable::parse('2020-01-01'), 'years' => 27.5],
    ]));

    // $12,000 of rent less $12,000 of depreciation: nothing left to tax.
    expect($result['years'][0])
        ->rental_tax->toBe(2400.0)
        ->depreciation_savings->toBe(2400.0)
        ->tax_effect->toBe(0.0);
});

it('deducts a loss up to the allowance and carries the rest against later rent', function () {
    $rent = [...array_fill(0, 12, 0.0), ...array_fill(0, 12, 2000.0)];

    $result = (new RentalProjection)->run(rentalPlan([
        'rent' => $rent,
        'costs' => ['other_costs' => [...array_fill(0, 12, 3000.0), ...array_fill(0, 12, 0.0)]],
        'allowances' => [2027 => 25000, 2028 => 25000],
    ]));

    [$first, $second] = $result['years'];

    // $36,000 lost: $25,000 deducted, $11,000 suspended and used on 2028's $24,000.
    expect($first)->loss_savings->toBe(5000.0)->suspended_losses->toBe(11000.0)
        ->and($second)->loss_savings->toBe(2200.0)->rental_tax->toBe(4800.0)->suspended_losses->toBe(0.0)
        ->tax_effect->toBe(-2600.0);
});

it('suspends every loss for a passive investor', function () {
    $result = (new RentalProjection)->run(rentalPlan([
        'months' => 12,
        'costs' => ['other_costs' => array_fill(0, 12, 1000.0)],
        'allowances' => [2027 => 0],
    ]));

    expect($result['years'][0])->loss_savings->toBe(0.0)->suspended_losses->toBe(12000.0);
});

it('measures returns on the equity in it and on the cash put in', function () {
    $result = (new RentalProjection)->run(rentalPlan([
        'months' => 12,
        'appreciation' => 10,
        'rent' => array_fill(0, 12, 1000.0),
        'cash_invested' => 60000,
        'marginal_rates' => [2027 => 0],
    ]));

    // $30,000 appreciation + $12,000 cash flow on $300,000 of equity and $60,000 of cash.
    expect($result['years'][0])
        ->net_worth_gain->toEqualWithDelta(42000, 0.01)
        ->net_worth_roi->toBe(14.0)
        ->cash_flow_rate->toBe(20.0)
        ->total_roi->toBe(70.0)
        ->and($result['months'][0]['cash_flow_rate'])->toBe(20.0);
});

it('shows today\'s dollars without moving the rates', function () {
    $plan = rentalPlan(['months' => 12, 'rent' => array_fill(0, 12, 1000.0), 'cash_invested' => 60000, 'marginal_rates' => [2027 => 0]]);
    $nominal = (new RentalProjection)->run($plan)['years'][0];
    $real = (new RentalProjection)->run([...$plan, 'deflators' => array_fill(0, 12, 2.0)])['years'][0];

    expect($real)->rent->toBe($nominal['rent'] / 2)->value->toBe($nominal['value'] / 2)->cash_flow_rate->toBe($nominal['cash_flow_rate']);
});

// The page

it('offers the Real Estate projector only to a fleet with real estate', function () {
    $this->actingAs(User::factory()->create())->get(route('finance.projectors'))
        ->assertInertia(fn ($page) => $page->where('tools', fn ($tools) => ! collect($tools)->contains('key', 'real-estate')));

    $this->actingAs(User::factory()->create())->get(route('finance.projectors', 'real-estate'))->assertRedirect(route('finance.projectors'));

    $rental = heldRental();

    $this->actingAs($rental['user'])->get(route('finance.projectors', ['tool' => 'real-estate', 'years' => 2]))
        ->assertInertia(fn ($page) => $page
            ->component('RealEstateProjector')
            ->where('flotilla.id', $rental['flotilla']->id)
            ->has('years', 2)
            ->has('months', 24)
            ->where('start', '2027-01')
            ->where('years.0.rent', 24000)
            ->where('years.0.payment', 14389.2));
});

it('projects another user\'s flotilla as nothing of theirs', function () {
    $mine = heldRental();
    $theirs = heldRental();

    $this->actingAs($mine['user'])->get(route('finance.projectors', ['tool' => 'real-estate', 'flotilla' => $theirs['flotilla']->id, 'years' => 1]))
        ->assertInertia(fn ($page) => $page->where('flotilla.id', $mine['flotilla']->id));
});

it('carries the costs forward: escrow and static costs with inflation, a manager on rent collected, upkeep on the projected value', function () {
    $rental = heldRental(['vacancy_rate' => 10], ['inflation_rate' => 10]);
    $rental['house']->update(['annual_rate' => 10]);
    $rental['mortgage']->setEscrow(300, null);
    Flow::factory()->create(['user_id' => $rental['user']->id, 'holding_id' => $rental['house']->id, 'category' => 'hoa', 'amount' => 100]);
    Flow::factory()->create(['user_id' => $rental['user']->id, 'holding_id' => $rental['house']->id, 'category' => 'management', 'amount' => 0, 'percent_of_id' => $rental['rent']->id, 'percent' => 10]);
    Flow::factory()->create(['user_id' => $rental['user']->id, 'holding_id' => $rental['house']->id, 'category' => 'maintenance', 'amount' => 0, 'percent' => 1.2, 'follows_value' => true]);

    $this->actingAs($rental['user'])->get(route('finance.projectors', ['tool' => 'real-estate', 'years' => 1, 'marginal_rate' => 0]))
        ->assertInertia(fn ($page) => $page
            // 2027 is a year on: every amount entered today has risen 10%.
            ->where('months.0.rent_gross', 2200)
            ->where('months.0.vacancy', 220)
            ->where('months.0.taxes_insurance', 330)
            ->where('months.0.hoa', 110)
            ->where('months.0.management', 198)
            // 1.2% of the $300,000 value a year, a twelfth a month, then rising as the value does.
            ->where('months.0.maintenance', 300)
            ->where('months.1.maintenance', fn ($upkeep) => $upkeep > 300));
});

it('takes the cash put in as the price less what was first borrowed, with the closing costs', function () {
    $rental = heldRental(['purchase_price' => 250000, 'closing_costs' => 5000]);
    LoanRecord::query()->where('holding_id', $rental['mortgage']->id)->update(['amount' => 210000]);

    $this->actingAs($rental['user'])->get(route('finance.projectors', ['tool' => 'real-estate', 'years' => 1]))
        ->assertInertia(fn ($page) => $page->where('flotilla.cash_invested', 45000)->where('years.0.total_roi', fn ($roi) => $roi !== null));
});

it('depreciates a rental from when it was placed in service, less its land', function () {
    $rental = heldRental(['purchase_price' => 280000, 'closing_costs' => 5000, 'improvements' => 10000, 'land_percent' => 25, 'purchased_on' => '2020-03-10']);

    $this->actingAs($rental['user'])->get(route('finance.projectors', ['tool' => 'real-estate', 'years' => 1]))
        ->assertInertia(fn ($page) => $page
            ->where('flotilla.depreciation.basis', 221250)
            ->where('years.0.depreciation', round(221250 / 27.5, 2)));
});

it('depreciates nothing on a property with no rent', function () {
    $rental = heldRental(['purchase_price' => 280000, 'purchased_on' => '2020-03-10']);
    $rental['rent']->delete();

    $this->actingAs($rental['user'])->get(route('finance.projectors', ['tool' => 'real-estate', 'years' => 1]))
        ->assertInertia(fn ($page) => $page->where('flotilla.is_rental', false)->where('flotilla.depreciation', null)->where('years.0.depreciation', 0));
});

it('phases the passive loss allowance out on the household\'s income', function () {
    $rental = heldRental(['purchase_price' => 1100000, 'land_percent' => 0, 'purchased_on' => '2020-01-01']);
    Flow::factory()->income('salary')->create(['user_id' => $rental['user']->id, 'amount' => 130000, 'frequency' => 'annual']);

    // $40,000 of depreciation against $24,000 of rent and ~$11,900 of interest: a loss of ~$27,900.
    $this->actingAs($rental['user'])->get(route('finance.projectors', ['tool' => 'real-estate', 'years' => 1, 'marginal_rate' => 10]))
        ->assertInertia(fn ($page) => $page->where('years.0.suspended_losses', fn ($suspended) => $suspended > 15000 && $suspended < 18000));

    $this->actingAs($rental['user'])->get(route('finance.projectors', ['tool' => 'real-estate', 'years' => 1, 'marginal_rate' => 10, 'losses' => 'professional']))
        ->assertInertia(fn ($page) => $page->where('years.0.suspended_losses', 0));
});

// What the fleet records

it('records how a flotilla was bought', function () {
    $rental = heldRental();

    $this->actingAs($rental['user'])->patch(route('finance.flotillas.update', $rental['flotilla']), [
        'name' => '12 Elm St', 'purchase_price' => 250000, 'purchased_on' => '2021-05-01', 'down_payment' => 50000,
        'closing_costs' => 4000, 'improvements' => 6000, 'land_percent' => 20, 'placed_in_service_on' => '2021-07-01', 'vacancy_rate' => 5,
    ])->assertSessionHasNoErrors();

    expect($rental['flotilla']->fresh())
        ->purchase_price->toBe(250000.0)->vacancy_rate->toBe(5.0)
        ->cash_invested->toBe(60000.0);

    // An edit that leaves them out keeps them.
    $this->actingAs($rental['user'])->patch(route('finance.flotillas.update', $rental['flotilla']), ['name' => '12 Elm Street'])->assertSessionHasNoErrors();

    expect($rental['flotilla']->fresh()->purchase_price)->toBe(250000.0);
});

it('refuses a rental placed in service before it was bought', function () {
    $rental = heldRental();

    $this->actingAs($rental['user'])->patch(route('finance.flotillas.update', $rental['flotilla']), ['name' => '12 Elm St', 'purchased_on' => '2021-05-01', 'placed_in_service_on' => '2021-01-01'])
        ->assertSessionHasErrors('placed_in_service_on');
});

it('saves upkeep as a share of the property\'s value, rising as the property grows', function () {
    $rental = heldRental();
    $rental['house']->update(['annual_rate' => 5]);

    $this->actingAs($rental['user'])->post(route('finance.flows.store'), [
        'direction' => 'expense', 'category' => 'maintenance', 'name' => 'Upkeep', 'amount' => 0, 'frequency' => 'monthly',
        'annual_growth_rate' => 0, 'taxed_portion' => 100, 'is_essential' => true, 'holding_id' => $rental['house']->id,
        'follows_value' => true, 'percent' => 1,
    ])->assertSessionHasNoErrors();

    $upkeep = Flow::query()->where('name', 'Upkeep')->sole();

    expect($upkeep)->follows_value->toBeTrue()->is_value_share->toBeTrue()->amount->toBe(250.0)
        ->and($upkeep->amountInYear(2027))->toEqualWithDelta(3000 * 1.05, 0.01);

    // It follows the value when the value changes.
    $rental['house']->update(['balance' => 360000]);

    expect($upkeep->fresh()->amount)->toBe(300.0);
});

it('refuses a share of a value with no property to take it from', function () {
    $this->actingAs(User::factory()->create())->post(route('finance.flows.store'), [
        'direction' => 'expense', 'category' => 'maintenance', 'name' => 'Upkeep', 'amount' => 0, 'frequency' => 'monthly',
        'annual_growth_rate' => 0, 'taxed_portion' => 100, 'is_essential' => true, 'follows_value' => true, 'percent' => 1,
    ])->assertSessionHasErrors('follows_value');
});
