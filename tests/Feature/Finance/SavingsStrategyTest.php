<?php

use Illuminate\Support\Collection;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\Finance\SavingsStrategy;
use App\Models\Finance\Scenario;
use App\Models\User;
use App\Services\Finance\OperationPlanBoard;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * Someone of 40 paid $8,000 a month until 65 and spending $3,000. Nothing
 * grows and prices hold still. $100,000 is in a brokerage account.
 */
function saver(): User
{
    $user = User::factory()->create();

    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-01-15', 'retirement_age' => 65, 'life_expectancy' => 80, 'inflation_rate' => 0]);
    Holding::factory()->for($user)->create(['balance' => 100000, 'annual_rate' => 0]);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 8000, 'annual_growth_rate' => 0]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 3000, 'annual_growth_rate' => 0]);

    return $user;
}

/** A 401(k) paid into from the paycheck: this much a month, and a match. */
function workPlan(User $user, string $taxType, float $own, float $match = 0): Holding
{
    $account = Holding::factory()->for($user)->retirement($taxType)->create(['plan_type' => '401k', 'balance' => 0, 'annual_rate' => 0]);
    $pay = Flow::query()->onlyOwnedBy($user)->where('direction', 'income')->sole();

    PaycheckLine::saveFor($pay, ['type' => "{$taxType}_401k", 'account_id' => $account->id, 'basis' => 'per_paycheck', 'amount' => $own]);

    if ($match > 0) {
        PaycheckLine::saveFor($pay, ['type' => 'employer_match', 'account_id' => $account->id, 'basis' => 'per_paycheck', 'amount' => $match]);
    }

    return $account->refresh();
}

/** The years of a plan using this strategy, or none, by year. */
function savedUnder(User $user, ?SavingsStrategy $strategy, array $scenarios = []): Collection
{
    $plan = OperationPlan::factory()->create(['user_id' => $user->id, 'savings_strategy_id' => $strategy?->id]);
    $plan->scenarios()->attach($scenarios);

    return collect(app(OperationPlanBoard::class)->for($user)['plans']->firstWhere('id', $plan->id)['rows'])->keyBy('year');
}

it('changes nothing by paying in what is paid in today', function () {
    $user = saver();
    $account = workPlan($user, 'traditional', 500, 200);

    $same = SavingsStrategy::factory()->paying($account, 500)->create(['user_id' => $user->id]);

    expect(savedUnder($user, $same)->all())->toEqual(savedUnder($user, null)->all());
});

it('saves in taxable accounts what no longer goes into a Roth', function () {
    $user = saver();
    $account = workPlan($user, 'roth', 500);

    $before = savedUnder($user, null)[2026];
    $after = savedUnder($user, SavingsStrategy::factory()->paying($account, 100)->create(['user_id' => $user->id]))[2026];

    expect($before['roth'] - $after['roth'])->toEqual(4800)
        ->and($after['taxable'] - $before['taxable'])->toEqual(4800)
        ->and($after['tax'])->toEqual($before['tax'])
        ->and($after['spent'])->toEqual($before['spent'])
        ->and($after['paid_in'])->toEqual(1200);
});

it('pays in by the month, only between a step\'s months, and stops at retirement', function () {
    $user = saver();
    $account = workPlan($user, 'roth', 500);
    $strategy = SavingsStrategy::factory()->paying($account, 100, from: '2028-07-01', until: '2030-03-01')->create(['user_id' => $user->id]);

    $years = savedUnder($user, $strategy)->map(fn (array $row): float => $row['paid_in']);

    // Half of 2028 and a quarter of 2030.
    expect($years->only([2027, 2028, 2029, 2030, 2031, 2050, 2051])->all())
        ->toEqual([2027 => 6000, 2028 => 3600, 2029 => 1200, 2030 => 4800, 2031 => 6000, 2050 => 6000, 2051 => 0]);
});

it('works out the employer\'s part when none is given, and takes the one that is', function (float $own, ?float $given, float $yearly) {
    $user = saver();
    $account = workPlan($user, 'roth', 500, 200);
    $strategy = SavingsStrategy::factory()->paying($account, $own, $given)->create(['user_id' => $user->id]);

    $row = savedUnder($user, $strategy)[2026];

    expect($row['employer_paid_in'])->toEqual($yearly)
        ->and($row['roth'])->toEqual($own * 12 + $yearly);
})->with([
    'cut to half, half the match' => [250, null, 1200],
    'cut to nothing, no match' => [0, null, 0],
    'raised, today\'s match' => [900, null, 2400],
    'cut, the match kept' => [250, 200, 2400],
]);

it('keeps what an employer pays in whatever the household does', function () {
    $user = saver();
    $hsa = Holding::factory()->for($user)->create(['type' => 'hsa', 'balance' => 0, 'annual_rate' => 0]);
    $pay = Flow::query()->onlyOwnedBy($user)->where('direction', 'income')->sole();
    PaycheckLine::saveFor($pay, ['type' => 'hsa', 'account_id' => $hsa->id, 'basis' => 'per_paycheck', 'amount' => 100]);
    PaycheckLine::saveFor($pay, ['type' => 'employer_hsa', 'account_id' => $hsa->id, 'basis' => 'per_paycheck', 'amount' => 50]);

    $row = savedUnder($user, SavingsStrategy::factory()->paying($hsa, 0)->create(['user_id' => $user->id]))[2026];

    expect($row)->toMatchArray(['paid_in' => 0, 'employer_paid_in' => 600]);
});

/** A plan that pays in half has to be taxed as a household whose paycheck does. */
it('taxes pay as a paycheck with that deduction would be', function (string $type, float $now, float $then) {
    $build = function (float $deducted) use ($type): array {
        $user = saver();
        $account = Holding::factory()->for($user)->create(['balance' => 0, 'annual_rate' => 0, ...($type === 'hsa' ? ['type' => 'hsa'] : ['type' => 'retirement', 'plan_type' => '401k', 'tax_type' => 'traditional'])]);
        $pay = Flow::query()->onlyOwnedBy($user)->where('direction', 'income')->sole();

        if ($deducted > 0) {
            PaycheckLine::saveFor($pay, ['type' => $type, 'account_id' => $account->id, 'basis' => 'per_paycheck', 'amount' => $deducted]);
        }

        return [$user, $account];
    };

    [$user, $account] = $build($now);
    [$other] = $build($then);

    $plan = savedUnder($user, SavingsStrategy::factory()->paying($account, $then)->create(['user_id' => $user->id]))[2026];
    $paycheck = savedUnder($other, null)[2026];

    expect($plan['tax'])->toEqual($paycheck['tax'])
        ->and($plan['tax'])->not->toEqual(savedUnder($user, null)[2026]['tax'])
        ->and($plan['money'])->toEqual($paycheck['money']);
})->with([
    'a traditional 401(k), cut' => ['traditional_401k', 1000, 400],
    'a traditional 401(k), raised' => ['traditional_401k', 400, 1000],
    'a traditional 401(k), started' => ['traditional_401k', 0, 1000],
    'an HSA, stopped' => ['hsa', 300, 0],
    'an HSA, started' => ['hsa', 0, 300],
]);

it('adds no tax for cutting a contribution that was never deducted', function () {
    $user = saver();
    $account = Holding::factory()->for($user)->retirement('traditional')->create(['plan_type' => '401k', 'balance' => 0, 'annual_rate' => 0, 'monthly_contribution' => 500]);

    $cut = savedUnder($user, SavingsStrategy::factory()->paying($account, 0)->create(['user_id' => $user->id]))[2026];

    expect($cut['tax'])->toEqual(savedUnder($user, null)[2026]['tax'])
        ->and($cut['traditional'])->toEqual(0);
});

it('stops paying in while a scenario stops the pay', function () {
    $user = saver();
    $account = workPlan($user, 'roth', 500, 200);
    $strategy = SavingsStrategy::factory()->paying($account, 400, 100)->create(['user_id' => $user->id]);
    $laidOff = Scenario::factory()->withoutPay(6)->create(['user_id' => $user->id, 'starts_on' => '2028-01-01']);

    $rows = savedUnder($user, $strategy, [$laidOff->id]);

    expect($rows[2028])->toMatchArray(['paid_in' => 2400, 'employer_paid_in' => 600])
        ->and($rows[2029])->toMatchArray(['paid_in' => 4800, 'employer_paid_in' => 1200]);
});

it('counts what a strategy pays into a Roth as money that comes out free', function () {
    $user = saver();
    Profile::query()->onlyOwnedBy($user)->update(['retirement_age' => 42]);
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 0]);
    $roth = Holding::factory()->for($user)->retirement('roth')->create(['plan_type' => 'ira', 'balance' => 0, 'contributed' => 0, 'annual_rate' => 0]);

    // All that is spare goes into the Roth, and is lived on from 42.
    $rows = savedUnder($user, SavingsStrategy::factory()->paying($roth, 3000)->create(['user_id' => $user->id]));

    expect($rows[2028]['withdrawn'])->toBeGreaterThan(30000)
        ->and($rows[2028]['penalty'])->toEqual(0);
});

it('warns where a step pays in more than is allowed', function (string $plan, float $monthly, bool $isOver) {
    $user = saver();
    $account = Holding::factory()->for($user)->retirement('roth')->create(['plan_type' => $plan, 'balance' => 0]);
    SavingsStrategy::factory()->paying($account, $monthly)->create(['user_id' => $user->id]);

    $over = app(OperationPlanBoard::class)->for($user)['savings_strategies'][0]['over_limit'];

    expect(array_column($over, 'year'))->toBe($isOver ? [2026] : []);
})->with([
    // $7,500 for an IRA and $24,500 for a 401(k) in 2026.
    'an IRA at the limit' => ['ira', 625, false],
    'an IRA over it' => ['ira', 700, true],
    'a 401(k) at that' => ['401k', 700, false],
    'a 401(k) over its own' => ['401k', 2100, true],
]);

it('names employer money that goes into no account', function () {
    $user = saver();
    $pay = Flow::query()->onlyOwnedBy($user)->where('direction', 'income')->sole();
    workPlan($user, 'roth', 500, 200);
    PaycheckLine::saveFor($pay, ['type' => 'employer_hsa', 'basis' => 'per_paycheck', 'amount' => 50]);
    // Paid into no account by its nature.
    PaycheckLine::saveFor($pay, ['type' => 'employer_premiums', 'basis' => 'per_paycheck', 'amount' => 400]);

    expect(app(OperationPlanBoard::class)->for($user)['unlinked_benefits']->all())
        ->toEqual([['label' => 'Employer HSA contribution', 'flow_id' => $pay->id, 'monthly' => 50]]);
});

it('saves, changes, copies and removes a strategy', function () {
    $user = saver();
    $account = workPlan($user, 'roth', 500);
    $step = ['holding_id' => $account->id, 'starts_on' => '2028-01', 'ends_on' => null, 'monthly_amount' => 100, 'employer_amount' => null];

    $this->actingAs($user)->post(route('finance.savings-strategies.store'), ['name' => 'To the match', 'steps' => [$step]])->assertSessionHasNoErrors();
    $strategy = SavingsStrategy::query()->onlyOwnedBy($user)->sole();
    expect($strategy->props['steps'])->toEqual([$step]);

    $steps = [[...$step, 'ends_on' => '2029-12'], [...$step, 'starts_on' => '2030-01', 'monthly_amount' => 0, 'employer_amount' => 20]];
    $this->actingAs($user)->patch(route('finance.savings-strategies.update', $strategy), ['name' => 'Renamed', 'steps' => $steps])->assertSessionHasNoErrors();
    expect($strategy->refresh()->props)->toEqual(['id' => $strategy->id, 'name' => 'Renamed', 'steps' => $steps]);

    $this->actingAs($user)->post(route('finance.savings-strategies.duplicate', $strategy));
    $copy = SavingsStrategy::query()->onlyOwnedBy($user)->whereKeyNot($strategy->id)->sole();
    expect($copy->props)->toEqual(['id' => $copy->id, 'name' => 'Renamed copy', 'steps' => $steps]);

    $this->actingAs($user)->post(route('finance.plans.store'), ['name' => 'Less in', 'savings_strategy_id' => $strategy->id])->assertSessionHasNoErrors();
    $this->actingAs($user)->delete(route('finance.savings-strategies.destroy', $strategy));

    // The plan stays, as entered.
    expect($strategy->fresh())->toBeNull()
        ->and(OperationPlan::query()->onlyOwnedBy($user)->sole()->savings_strategy_id)->toBeNull();
});

it('refuses steps that make no sense', function (array $changes, string $error) {
    $user = saver();
    $account = workPlan($user, 'roth', 500);
    $checking = Holding::factory()->for($user)->create(['type' => 'checking', 'name' => 'Checking']);
    $theirs = Holding::factory()->create();
    $ids = ['checking' => $checking->id, 'theirs' => $theirs->id];

    $steps = array_map(function (array $step) use ($account, $ids): array {
        $step = ['holding_id' => $account->id, 'starts_on' => '2028-01', 'ends_on' => null, 'monthly_amount' => 100, ...$step];

        return [...$step, 'holding_id' => $ids[$step['holding_id']] ?? $step['holding_id']];
    }, $changes);

    $this->actingAs($user)->post(route('finance.savings-strategies.store'), ['name' => 'Odd', 'steps' => $steps])->assertSessionHasErrors($error);
    expect(SavingsStrategy::query()->count())->toBe(0);
})->with([
    'no steps' => [[], 'steps'],
    'money below nothing' => [[['monthly_amount' => -1]], 'steps.0.monthly_amount'],
    'ending before it starts' => [[['ends_on' => '2027-12']], 'steps.0.ends_on'],
    'an account not invested in' => [[['holding_id' => 'checking']], 'steps.0.holding_id'],
    'somebody else\'s account' => [[['holding_id' => 'theirs']], 'steps.0.holding_id'],
    'two in the same month' => [[['ends_on' => '2029-06'], ['starts_on' => '2029-06']], 'steps.1.starts_on'],
]);

it('keeps strategies to their owner', function () {
    $user = saver();
    $account = workPlan($user, 'roth', 500);
    $strategy = SavingsStrategy::factory()->paying($account, 100)->create(['user_id' => $user->id]);
    $other = saver();
    $step = ['holding_id' => Holding::query()->onlyOwnedBy($other)->sole()->id, 'starts_on' => '2028-01', 'monthly_amount' => 1];

    $this->actingAs($other)->patch(route('finance.savings-strategies.update', $strategy), ['name' => 'Mine', 'steps' => [$step]])->assertNotFound();
    $this->actingAs($other)->post(route('finance.savings-strategies.duplicate', $strategy))->assertNotFound();
    $this->actingAs($other)->delete(route('finance.savings-strategies.destroy', $strategy))->assertNotFound();
    $this->actingAs($other)->post(route('finance.plans.store'), ['name' => 'Theirs', 'savings_strategy_id' => $strategy->id])->assertSessionHasErrors('savings_strategy_id');

    expect($strategy->refresh()->steps)->toHaveCount(1)
        ->and(SavingsStrategy::query()->count())->toBe(1);
});

it('opens the work plan a strategy pays into as work ends at 55 or later', function (float $today, float $paid, ?string $until, bool $isPenalised) {
    $user = saver();
    Profile::query()->onlyOwnedBy($user)->update(['birth_date' => '1972-01-15', 'retirement_age' => 56]);
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 0]);
    $plan = Holding::factory()->for($user)->retirement('traditional', '401k')->create(['balance' => 600000, 'annual_rate' => 0, 'monthly_contribution' => $today]);

    $rows = savedUnder($user, SavingsStrategy::factory()->paying($plan, $paid, until: $until)->create(['user_id' => $user->id]));

    // At 59, with what was saved beside it spent.
    expect($rows[2031]['withdrawn'])->toBeGreaterThan(0)
        ->and($rows[2031]['penalty'] > 0)->toBe($isPenalised);
})->with([
    'starts paying in' => [0, 1000, null, false],
    'stops for good' => [1000, 0, null, true],
    'pays in, then stops before work ends' => [0, 1000, '2026-12-31', true],
    'as today' => [1000, 1000, null, false],
]);
