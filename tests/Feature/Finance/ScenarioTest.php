<?php

use Illuminate\Support\Facades\DB;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use App\Models\Finance\Scenario;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Services\Finance\OperationPlanBoard;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * Someone of 40 earning $60,000 until 65 and spending $36,000, $12,000 of it
 * rent, planning to 80, with $600,000 in a brokerage account. Nothing grows
 * and prices hold still.
 */
function dreamer(): User
{
    $user = User::factory()->create();
    $flow = ['user_id' => $user->id, 'annual_growth_rate' => 0];

    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-01-15', 'retirement_age' => 65, 'life_expectancy' => 80, 'inflation_rate' => 0]);
    Holding::factory()->for($user)->create(['balance' => 600000, 'annual_rate' => 0]);
    Flow::factory()->income('salary')->create([...$flow, 'name' => 'Pay', 'amount' => 5000]);
    Flow::factory()->create([...$flow, 'name' => 'Living', 'amount' => 2000]);
    Flow::factory()->create([...$flow, 'name' => 'Rent', 'amount' => 1000]);

    return $user;
}

/**
 * The plan with the scenario on it, and the same plan with none.
 *
 * @param  array<string, mixed>  $plan
 * @return array{0: array<string, mixed>, 1: array<string, mixed>} Rows keyed by year.
 */
function withAndWithout(User $user, Scenario $scenario, array $plan = []): array
{
    $plain = OperationPlan::factory()->create(['user_id' => $user->id, ...$plan]);
    $tried = OperationPlan::factory()->create(['user_id' => $user->id, ...$plan]);
    $tried->scenarios()->attach($scenario);
    $plans = app(OperationPlanBoard::class)->for($user)['plans'];

    return array_map(function (OperationPlan $one) use ($plans): array {
        $run = $plans->firstWhere('id', $one->id);

        return [...$run, 'rows' => collect($run['rows'])->keyBy('year')->all()];
    }, [$tried, $plain]);
}

it('buys a house: money down, a level loan, and the rent it ends', function () {
    $user = dreamer();
    // Bought in July 2028: $20,000 down of $100,000, and $80,000 at $1,000 a month.
    $house = Scenario::factory()->home(100000)->create([
        'user_id' => $user->id, 'starts_on' => '2028-07-01', 'loan_months' => 80, 'upfront_cost' => 3000, 'monthly_cost' => 200,
        'replaces_flow_id' => Flow::query()->where('name', 'Rent')->sole()->id,
    ]);

    [$with, $without] = withAndWithout($user, $house);

    // Six months of upkeep and of no rent, and five payments, the first in August.
    expect($with['rows'][2027])->toEqual($without['rows'][2027])
        ->and($with['rows'][2028])->toMatchArray(['scenarios' => 20000 + 3000 + 1200 + 5000 - 6000, 'property' => 100000, 'debts' => 75000, 'spent' => 36000])
        ->and($with['rows'][2029])->toMatchArray(['scenarios' => 12000 + 2400 - 12000, 'debts' => 63000])
        ->and($with['rows'][2035])->toMatchArray(['scenarios' => 3000 + 2400 - 12000, 'debts' => 0])
        ->and($with['rows'][2028]['money'])->toEqualWithDelta($without['rows'][2028]['money'] - 23200, 1)
        ->and($with['without'])->toEqual($without['summary'])
        ->and($without['without'])->toBeNull();
});

it('charges interest, moves the value, and raises the price with the plan\'s inflation', function () {
    $user = dreamer();
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'inflation_rate' => 10]);
    $car = Scenario::factory()->create(['user_id' => $user->id, 'kind' => 'vehicle', 'starts_on' => '2027-01-01', 'price' => 10000, 'down_percent' => 0, 'loan_rate' => 12, 'loan_months' => 24, 'value_growth_rate' => -20]);

    [$with] = withAndWithout($user, $car, ['outlook_id' => $outlook->id]);

    // $11,000 by 2027 at 1% a month over 24 is $517.81, and 13 are left at the year's end.
    $payment = 11000 * 0.01 / (1 - 1.01 ** -24);
    $owed = $payment * (1 - 1.01 ** -13) / 0.01;

    expect($with['rows'][2027]['scenarios'])->toEqualWithDelta(11 * $payment / 1.1, 1)
        ->and($with['rows'][2027]['debts'])->toEqualWithDelta($owed / 1.21, 1)
        ->and($with['rows'][2027]['property'])->toEqualWithDelta(11000 * 0.8 / 1.21, 1)
        ->and($with['rows'][2028]['property'])->toEqualWithDelta(11000 * 0.64 / 1.331, 1)
        ->and($with['rows'][2029]['scenarios'])->toEqualWithDelta($payment / 1.331, 1)
        ->and($with['rows'][2030])->toMatchArray(['scenarios' => 0, 'debts' => 0]);
});

it('carries a monthly cost for as long as it lasts', function (?int $months, array $costs) {
    $user = dreamer();
    $child = Scenario::factory()->create(['user_id' => $user->id, 'kind' => 'child', 'starts_on' => '2027-11-01', 'upfront_cost' => 500, 'monthly_cost' => 100, 'months' => $months]);

    [$with] = withAndWithout($user, $child);

    expect(array_map(fn (int $year): float => $with['rows'][$year]['scenarios'], [2026, 2027, 2028, 2029, 2066]))->toEqual($costs);
})->with([
    'fifteen months' => [15, [0, 700, 1200, 100, 0]],
    'for good' => [null, [0, 700, 1200, 1200, 1200]],
]);

it('stops pay, its tax, its shares and the contributions made from it, then brings it back', function () {
    $user = dreamer();
    Holding::query()->onlyOwnedBy($user)->update(['monthly_contribution' => 100]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Tithe', 'percent_of_id' => Flow::query()->where('name', 'Pay')->sole()->id, 'percent' => 10]);
    $break = Scenario::factory()->withoutPay(18)->create(['user_id' => $user->id, 'starts_on' => '2027-07-01', 'interim_monthly_income' => 500, 'pay_after_percent' => 80]);

    [$with, $without] = withAndWithout($user, $break);

    expect($with['rows'][2027])->toMatchArray(['income' => 30000 + 3000, 'expenses' => 36000 + 3000])
        ->and($with['rows'][2028])->toMatchArray(['income' => 6000, 'expenses' => 36000])
        ->and($with['rows'][2029])->toMatchArray(['income' => 48000, 'expenses' => 36000 + 4800])
        ->and($with['rows'][2028]['tax'])->toBeLessThan($without['rows'][2028]['tax'])
        // Retired: there is no pay to change, and none comes in meanwhile.
        ->and($with['rows'][2055]['income'])->toEqual($without['rows'][2055]['income']);

    // With no pay, all that moves is what the year's $6,000 leaves unpaid.
    expect($with['rows'][2027]['money'] - $with['rows'][2028]['money'])->toEqualWithDelta(36000 - 6000 + $with['rows'][2028]['tax'], 1);
});

it('stops an employer\'s money along with the pay', function () {
    $user = dreamer();
    Holding::factory()->for($user)->retirement('roth')->create(['balance' => 0, 'annual_rate' => 0, 'monthly_contribution' => 1000]);
    $break = Scenario::factory()->withoutPay(12)->create(['user_id' => $user->id, 'starts_on' => '2027-01-01']);

    [$with] = withAndWithout($user, $break);

    expect($with['rows'][2026]['roth'])->toEqual(12000)
        ->and($with['rows'][2027]['roth'])->toEqual(12000)
        ->and($with['rows'][2028]['roth'])->toEqual(24000);
});

it('stops only the pay it names, and nothing once that is deleted', function () {
    $user = dreamer();
    $side = Flow::factory()->income('contract')->create(['user_id' => $user->id, 'amount' => 1000, 'annual_growth_rate' => 0]);
    $break = Scenario::factory()->withoutPay(12)->create(['user_id' => $user->id, 'starts_on' => '2027-01-01', 'loses_all_pay' => false, 'lost_flow_id' => $side->id]);

    [$with] = withAndWithout($user, $break);
    expect($with['rows'][2027]['income'])->toEqual(60000);

    $side->delete();
    [$with, $without] = withAndWithout($user, $break->fresh());
    expect($with['rows'][2027]['income'])->toEqual($without['rows'][2027]['income']);
});

it('ends every later term of the expense it replaces', function () {
    $user = dreamer();
    $rent = Flow::query()->where('name', 'Rent')->sole();
    $rent->update(['ends_on' => '2028-12-31']);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 1500, 'annual_growth_rate' => 0, 'series_id' => $rent->id, 'starts_on' => '2029-01-01']);
    $move = Scenario::factory()->create(['user_id' => $user->id, 'starts_on' => '2028-01-01', 'replaces_flow_id' => $rent->id]);

    [$with] = withAndWithout($user, $move);

    expect($with['rows'][2028]['scenarios'])->toEqual(-12000)
        ->and($with['rows'][2029]['scenarios'])->toEqual(-18000);
});

it('saves a windfall, less the tax on it if it is taxed', function (?string $taxation) {
    $user = dreamer();
    $windfall = Scenario::factory()->windfall(50000, $taxation)->create(['user_id' => $user->id, 'starts_on' => '2028-03-01']);

    [$with, $without] = withAndWithout($user, $windfall);
    $tax = $with['rows'][2028]['tax'] - $without['rows'][2028]['tax'];

    expect($with['rows'][2028]['money'] - $without['rows'][2028]['money'])->toEqualWithDelta(50000 - $tax, 2)
        ->and($tax > 0)->toBe($taxation !== null);
})->with(['untaxed' => [null], 'as income' => ['income_only'], 'as a gain' => ['capital_gains']]);

/**
 * A rule sets what is lived on, so what a scenario costs is found on top of
 * it, and a windfall is kept rather than spent.
 */
it('leaves the amount a spending rule sets for living on alone', function (array $scenario, float $change, ?string $taxation = null) {
    $user = dreamer();
    $rule = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'spending_rule' => 'fixed', 'spending_amount' => 20000]);
    $event = Scenario::factory()->create(['user_id' => $user->id, 'starts_on' => '2054-01-01', ...$scenario]);

    [$with, $without] = withAndWithout($user, $event, ['withdrawal_strategy_id' => $rule->id]);
    $tax = $with['rows'][2054]['tax'] - $without['rows'][2054]['tax'];

    expect($with['rows'][2054]['money'] - $without['rows'][2054]['money'])->toEqualWithDelta($change - $tax, 2)
        ->and($with['rows'][2054]['spent'])->toEqualWithDelta($without['rows'][2054]['spent'], 2);
})->with([
    'a car' => [['kind' => 'vehicle', 'price' => 30000, 'down_percent' => 100], -30000],
    'a windfall' => [['kind' => 'windfall', 'windfall_amount' => 40000], 40000],
    'a taxed windfall' => [['kind' => 'windfall', 'windfall_amount' => 90000, 'windfall_taxation' => 'income_only'], 90000],
]);

it('says a plan caught short by a scenario recovers', function () {
    $user = dreamer();
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 1000]);
    $wedding = Scenario::factory()->create(['user_id' => $user->id, 'starts_on' => '2027-01-01', 'upfront_cost' => 90000]);
    Profile::query()->onlyOwnedBy($user)->update(['life_expectancy' => 60]);

    [$with, $without] = withAndWithout($user, $wedding);

    expect($with['summary'])->toMatchArray(['short_at_age' => 41, 'recovers' => true])
        ->and($without['summary'])->toMatchArray(['short_at_age' => null, 'recovers' => false]);
});

it('leaves out one whose month has passed', function () {
    $user = dreamer();
    $missed = Scenario::factory()->create(['user_id' => $user->id, 'starts_on' => '2026-09-01', 'upfront_cost' => 90000]);
    $now = Scenario::factory()->create(['user_id' => $user->id, 'starts_on' => '2026-10-01', 'upfront_cost' => 1000]);

    [$with, $without] = withAndWithout($user, $missed);
    expect($with['rows'])->toEqual($without['rows'])->and($with['without'])->toBeNull()->and($missed->is_past)->toBeTrue();

    [$with] = withAndWithout($user, $now);
    expect($with['rows'][2026]['scenarios'])->toEqual(1000);
});

it('adds, changes and removes a scenario, keeping only what its kind asks for', function () {
    $user = dreamer();
    $this->actingAs($user);

    $this->post(route('finance.scenarios.store'), ['name' => 'House', 'kind' => 'home', 'starts_on' => '2028-07', 'price' => 300000, 'down_percent' => 100, 'loan_rate' => 6, 'loan_months' => 360, 'value_growth_rate' => 3, 'windfall_amount' => 5])->assertSessionHasNoErrors();
    $scenario = Scenario::query()->onlyOwnedBy($user)->sole();

    expect($scenario->starts_on->toDateString())->toBe('2028-07-01')
        ->and($scenario->only(['price', 'loan_rate', 'loan_months', 'windfall_amount', 'loses_all_pay']))->toEqual(['price' => 300000, 'loan_rate' => null, 'loan_months' => null, 'windfall_amount' => null, 'loses_all_pay' => false]);

    $this->patch(route('finance.scenarios.update', $scenario), ['name' => 'Laid off', 'kind' => 'job', 'starts_on' => '2027-01', 'months' => 6, 'pay_after_percent' => 90])->assertSessionHasNoErrors();
    expect($scenario->fresh()->only(['name', 'price', 'months', 'loses_all_pay']))->toEqual(['name' => 'Laid off', 'price' => null, 'months' => 6, 'loses_all_pay' => true]);

    $this->delete(route('finance.scenarios.destroy', $scenario))->assertRedirect();
    expect($scenario->fresh())->toBeNull();
});

it('refuses what makes no scenario', function (array $input, string $field) {
    $user = dreamer();
    $theirs = Flow::factory()->create();

    $input = array_map(fn (mixed $value): mixed => $value === 'theirs' ? $theirs->id : $value, $input);

    $this->actingAs($user)->post(route('finance.scenarios.store'), ['name' => 'X', 'starts_on' => '2028-01', ...$input])->assertSessionHasErrors($field);
    expect(Scenario::query()->count())->toBe(0);
})->with([
    'an unknown kind' => [['kind' => 'lottery'], 'kind'],
    'a month gone by' => [['kind' => 'windfall', 'windfall_amount' => 5, 'starts_on' => '2026-09'], 'starts_on'],
    'a date after the plan ends' => [['kind' => 'windfall', 'windfall_amount' => 5, 'starts_on' => '2067-01'], 'starts_on'],
    'a loan with no rate' => [['kind' => 'home', 'price' => 5, 'down_percent' => 20, 'value_growth_rate' => 0, 'loan_months' => 360], 'loan_rate'],
    'time off with no length' => [['kind' => 'job', 'pay_after_percent' => 100], 'months'],
    'a cost of nothing' => [['kind' => 'other'], 'upfront_cost'],
    'another user\'s expense' => [['kind' => 'other', 'upfront_cost' => 5, 'replaces_flow_id' => 'theirs'], 'replaces_flow_id'],
]);

it('keeps no more than it allows', function () {
    config(['finance.scenarios.max' => 1]);
    $user = dreamer();
    Scenario::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('finance.scenarios.store'), ['name' => 'X', 'kind' => 'windfall', 'starts_on' => '2028-01', 'windfall_amount' => 5])->assertSessionHasErrors('name');
});

it('switches a scenario on and off for a plan, and a copy of the plan keeps it', function () {
    $user = dreamer();
    $plan = OperationPlan::factory()->create(['user_id' => $user->id, 'name' => 'Early']);
    $scenario = Scenario::factory()->create(['user_id' => $user->id, 'upfront_cost' => 5]);
    $this->actingAs($user);

    $this->put(route('finance.plans.scenarios.attach', [$plan, $scenario]))->assertRedirect();
    $this->put(route('finance.plans.scenarios.attach', [$plan, $scenario]))->assertRedirect();
    expect($plan->scenarios()->count())->toBe(1);

    $this->get(route('finance.plans'))->assertInertia(fn ($page) => $page
        ->where('plans.0.scenario_ids', [$scenario->id])
        ->where('scenarios.0.plans', ['Early'])
        ->where('expenses.0.name', 'Living')
        ->where('pay.0.name', 'Pay'));

    $this->post(route('finance.plans.duplicate', $plan));
    $this->delete(route('finance.plans.scenarios.detach', [$plan, $scenario]))->assertRedirect();

    expect($plan->scenarios()->count())->toBe(0)
        ->and(OperationPlan::query()->where('name', 'Early copy')->sole()->scenarios()->count())->toBe(1);
});

it('keeps another user out of a scenario and off their plans', function () {
    $user = dreamer();
    $mine = ['plan' => OperationPlan::factory()->create(['user_id' => $user->id]), 'scenario' => Scenario::factory()->create(['user_id' => $user->id])];
    $theirs = ['plan' => OperationPlan::factory()->create(), 'scenario' => Scenario::factory()->create()];
    $this->actingAs($user);

    $this->patch(route('finance.scenarios.update', $theirs['scenario']), ['name' => 'Mine', 'kind' => 'windfall', 'starts_on' => '2028-01', 'windfall_amount' => 5])->assertNotFound();
    $this->delete(route('finance.scenarios.destroy', $theirs['scenario']))->assertNotFound();

    foreach ([[$mine['plan'], $theirs['scenario']], [$theirs['plan'], $mine['scenario']]] as $pair) {
        $this->put(route('finance.plans.scenarios.attach', $pair))->assertNotFound();
        $this->delete(route('finance.plans.scenarios.detach', $pair))->assertNotFound();
    }

    expect(DB::table('fin_operation_plan_scenario')->count())->toBe(0);
});
