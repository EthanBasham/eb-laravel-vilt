<?php

use Illuminate\Support\Carbon;
use App\Models\Finance\Flow;
use App\Models\Finance\FollowedPlan;
use App\Models\Finance\Holding;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Profile;
use App\Models\Finance\Scenario;
use App\Models\User;
use App\Services\Finance\BalanceRecorder;
use App\Services\Finance\PlanTracker;

beforeEach(function () {
    test()->travelTo('2026-10-01 00:00:00');
    config(['finance.operation_plans.markets' => 10]);
});

/**
 * Someone of 40 with $10,000 saved, paid $4,000 a month tax-free and spending
 * $2,000, so putting by $24,000 a year.
 */
function follower(float $rate = 0, float $inflation = 0): User
{
    $user = User::factory()->create();

    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-01-15', 'retirement_age' => 65, 'life_expectancy' => 80, 'inflation_rate' => $inflation]);
    Holding::factory()->for($user)->create(['name' => 'Savings', 'balance' => 10000, 'annual_rate' => $rate]);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 4000, 'annual_growth_rate' => 0, 'taxation' => null]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 2000, 'annual_growth_rate' => 0]);

    return $user;
}

function followed(User $user, array $settings = []): FollowedPlan
{
    return app(PlanTracker::class)->follow($user, OperationPlan::factory()->create(['user_id' => $user->id, 'name' => 'Steady on', ...$settings]));
}

/** Records the savings' balance on a day. */
function savedBy(User $user, string $on, float $balance): void
{
    test()->travelTo($on);
    app(BalanceRecorder::class)->record($user, [Holding::query()->onlyOwnedBy($user)->where('name', 'Savings')->sole()->id => $balance]);
}

it('expects only what is left of the year it was followed in', function (float $inflation) {
    $plan = followed(follower(inflation: $inflation));

    // 92 days of the year's $24,000, then all of the next's, whatever prices do.
    expect($plan->money[2026])->toEqualWithDelta(10000 + 24000 * 92 / 365, 3)
        ->and($plan->money[2027] - $plan->money[2026])->toEqualWithDelta(24000, 3)
        ->and($plan->expectedAt(Carbon::parse('2026-10-01'), 'money'))->toEqual(10000)
        ->and($plan->expectedAt(Carbon::parse('2027-07-02 12:00:00'), 'money'))->toEqualWithDelta($plan->money[2026] + 12000, 40)
        ->and($plan->expectedAt(Carbon::parse('2026-09-30'), 'money'))->toBeNull()
        ->and($plan->expectedAt(Carbon::parse('2067-01-01'), 'money'))->toBeNull();
})->with(['steady prices' => 0, 'rising prices' => 3]);

it('grows only what was there to grow', function () {
    ['money' => $money] = followed(follower(rate: 5))->toArray();

    // Each year's $24,000 grows half of it, as in the plan itself, less the
    // tax on what the savings pay out.
    expect($money[2028] / ($money[2027] * 1.05 + 24000 * sqrt(1.05)))->toEqualWithDelta(1, 0.01)
        ->and($money[2027] / ($money[2026] * 1.05 + 24000 * sqrt(1.05)))->toEqualWithDelta(1, 0.01);
});

it('counts property and debts in net worth and not in money', function () {
    $user = follower();
    Holding::factory()->ofType('checking')->for($user)->create(['balance' => 3000, 'annual_rate' => 0]);
    Holding::factory()->ofType('real_estate')->for($user)->create(['balance' => 200000, 'annual_rate' => 0]);
    Holding::factory()->liability()->for($user)->create(['balance' => 50000, 'annual_rate' => 0, 'monthly_contribution' => 0]);

    expect(followed($user))->opening_money->toEqual(13000)
        ->opening_net_worth->toEqual(163000)
        ->and(app(PlanTracker::class)->for($user)['months'][0])->toMatchArray([
            'is_today' => true, 'net_worth' => ['expected' => 163000.0, 'actual' => 163000.0, 'gap' => 0.0],
            'money' => ['expected' => 13000.0, 'actual' => 13000.0, 'gap' => 0.0, 'is_usual' => true],
        ]);
});

it('sets each month\'s last balances, and today\'s, against what was expected', function () {
    $user = follower();
    savedBy($user, '2026-09-15 12:00:00', 9000);
    savedBy($user, '2026-10-01 00:00:00', 10000);
    followed($user);
    savedBy($user, '2026-11-10 12:00:00', 1);
    savedBy($user, '2026-11-30 23:59:59', 15000);
    savedBy($user, '2027-01-15 12:00:00', 16000);

    $months = app(PlanTracker::class)->for($user)['months'];

    // Of $24,000 a year: 61 days, and 106 and a half.
    expect($months->pluck('on')->all())->toBe(['2027-01-15', '2026-11-30', '2026-10-01'])
        ->and($months[1]['money']['expected'])->toEqualWithDelta(10000 + 24000 * 61 / 365, 5)
        ->and($months[1]['money']['gap'])->toEqualWithDelta(15000 - 14011, 5)
        ->and($months[0]['is_today'])->toBeTrue()
        ->and($months[0]['net_worth']['gap'])->toEqualWithDelta(16000 - 17003, 5);
});

it('does not guess at the money of a month with an account since removed', function () {
    $user = follower();
    $old = Holding::factory()->for($user)->create(['balance' => 500, 'annual_rate' => 0]);
    followed($user);
    savedBy($user, '2026-11-30 12:00:00', 14000);
    $old->delete();
    test()->travelTo('2026-12-05 12:00:00');

    $month = app(PlanTracker::class)->for($user)['months'][1];

    expect($month['money'])->toBeNull()->and($month['net_worth']['actual'])->toEqual(14500);
});

it('tells a gap markets explain from one they do not', function (float $balance, bool $isUsual) {
    $user = User::factory()->create();
    Holding::factory()->for($user)->create(['name' => 'Savings', 'balance' => $balance]);
    FollowedPlan::factory()->create(['user_id' => $user->id, 'spread' => [[0.8, 1.3], [0.7, 1.5]]]);

    // A quarter of a year on, half of the first year's spread: 90% to 115%.
    test()->travelTo(now()->addDays(91)->addHours(7));

    expect(app(PlanTracker::class)->for($user)['months'][0]['money']['is_usual'])->toBe($isUsual);
})->with(['a little behind' => [90500, true], 'far behind' => [89500, false], 'a little ahead' => [114500, true], 'far ahead' => [115500, false]]);

it('draws the plan from its first day to a year from now, through every day measured', function () {
    $user = follower();
    followed($user);
    savedBy($user, '2026-11-12 12:00:00', 12000);
    test()->travelTo('2026-12-20 12:00:00');

    ['path' => $path, 'months' => $months] = app(PlanTracker::class)->for($user);

    expect($path[0]['p50'])->toEqual(10000)
        ->and($path[0]['p10'])->toEqual(10000)
        ->and(end($path)['x'])->toEqual(2027 * 12 + 12)
        ->and(array_column($path, 'x'))->toContain(...$months->pluck('x')->all())
        ->and(collect($path)->sortBy('x')->values()->all())->toBe($path);
});

it('follows one plan at a time, keeps what it expected, and says when the plan has changed', function () {
    $user = follower();
    $first = OperationPlan::factory()->create(['user_id' => $user->id, 'name' => 'First']);
    $second = OperationPlan::factory()->create(['user_id' => $user->id, 'name' => 'Second']);
    $scenario = Scenario::factory()->create(['user_id' => $user->id, 'starts_on' => '2027-01-01', 'monthly_cost' => 100]);
    $following = fn (): ?array => $this->get(route('finance.plans'))->inertiaProps()['following'];
    $this->actingAs($user);

    $this->put(route('finance.plans.follow', $first))->assertRedirect();
    $this->put(route('finance.plans.follow', $second))->assertSessionHas('success');
    expect(FollowedPlan::query()->count())->toBe(1)
        ->and($following())->toMatchArray(['plan_id' => $second->id, 'name' => 'Second', 'followed_on' => '2026-10-01', 'is_edited' => false]);

    test()->travelTo('2026-10-02 12:00:00');
    $expected = FollowedPlan::query()->sole()->money;
    $this->put(route('finance.plans.scenarios.attach', [$second, $scenario]));
    expect($following()['is_edited'])->toBeTrue()
        ->and(FollowedPlan::query()->sole()->money)->toBe($expected);

    $this->delete(route('finance.plans.destroy', $second));
    expect($following())->toMatchArray(['plan_id' => null, 'name' => 'Second']);

    $this->delete(route('finance.plans.unfollow'))->assertRedirect();
    expect($following())->toBeNull();
});

it('follows and stops only one\'s own', function () {
    $owner = follower();
    $plan = followed($owner)->operationPlan;

    $this->actingAs(User::factory()->create())->put(route('finance.plans.follow', $plan))->assertNotFound();
    $this->delete(route('finance.plans.unfollow'))->assertRedirect();

    expect(FollowedPlan::query()->sole()->user_id)->toBe($owner->id);
});

it('leaves what has a date on its date', function () {
    $user = follower();
    $plan = OperationPlan::factory()->create(['user_id' => $user->id]);
    $plan->scenarios()->attach(Scenario::factory()->create(['user_id' => $user->id, 'kind' => 'windfall', 'starts_on' => '2026-12-01', 'windfall_amount' => 100000, 'windfall_taxation' => null]));
    $once = ['user_id' => $user->id, 'frequency' => 'once', 'annual_growth_rate' => 0];
    Flow::factory()->create([...$once, 'amount' => 5000, 'starts_on' => '2026-03-10']);
    Flow::factory()->create([...$once, 'amount' => 700, 'starts_on' => '2026-11-10']);

    $money = app(PlanTracker::class)->follow($user, $plan)->money;

    // All of the windfall and November's bill to come, March's paid long ago, and 92 days of saving.
    expect($money[2026])->toEqualWithDelta(10000 + 100000 - 700 + 24000 * 92 / 365, 5)
        ->and($money[2027] - $money[2026])->toEqualWithDelta(24000, 5);
});

it('says the plan has changed when a scenario on it is edited or removed', function (Closure $change) {
    $user = follower();
    $scenario = Scenario::factory()->create(['user_id' => $user->id, 'kind' => 'windfall', 'name' => 'Gift', 'starts_on' => '2027-01-01', 'windfall_amount' => 1000]);
    $plan = OperationPlan::factory()->create(['user_id' => $user->id]);
    $plan->scenarios()->attach($scenario);
    app(PlanTracker::class)->follow($user, $plan);
    test()->travelTo('2026-10-02 12:00:00');

    $change($this->actingAs($user), $scenario)->assertSessionHasNoErrors()->assertRedirect();

    expect(FollowedPlan::query()->sole()->is_edited)->toBeTrue();
})->with([
    'edited' => [fn ($test, $scenario) => $test->patch(route('finance.scenarios.update', $scenario), ['kind' => 'windfall', 'name' => 'Gift', 'starts_on' => '2027-01', 'windfall_amount' => 50])],
    'removed' => [fn ($test, $scenario) => $test->delete(route('finance.scenarios.destroy', $scenario))],
]);
