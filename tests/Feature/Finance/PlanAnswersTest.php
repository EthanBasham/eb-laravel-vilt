<?php

use Illuminate\Support\Arr;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\MonteCarloRun;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Profile;
use App\Models\Finance\Scenario;
use App\Models\Finance\SocialSecurityStrategy;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Services\Finance\OperationPlanBoard;

beforeEach(function () {
    test()->travelTo('2026-10-01 09:00:00');
    // Enough to check the arithmetic by, and no more to wait for.
    config(['finance.operation_plans.markets' => 10]);
});

/**
 * Someone of 40 paid $4,000 a month tax-free until they retire at 65 and
 * spending $2,000, planning to 80, with a dollar saved. Nothing grows and
 * prices hold still, so each year worked pays for one that is not.
 */
function answerSeeker(array $profile = []): User
{
    $user = User::factory()->create();

    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-01-15', 'retirement_age' => 65, 'life_expectancy' => 80, 'inflation_rate' => 0, ...$profile]);
    Holding::factory()->for($user)->create(['name' => 'Savings', 'balance' => 1, 'annual_rate' => 0]);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'name' => 'Pay', 'amount' => 4000, 'annual_growth_rate' => 0, 'taxation' => null]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Living', 'amount' => 2000, 'annual_growth_rate' => 0]);

    return $user;
}

/** @return array{age: int|null, status: string, lacks_premium: bool, bridge: array<string, mixed>|null} */
function earliestFor(User $user, array $settings = [], ?Scenario $scenario = null): array
{
    $plan = OperationPlan::factory()->create(['user_id' => $user->id, ...$settings]);
    $plan->scenarios()->attach($scenario);

    return app(OperationPlanBoard::class)->earliestRetirements($user)[$plan->id];
}

/** @return array<string, mixed> What it would take to retire at an age on a new plan. */
function reachingAt(User $user, int $age, array $settings = [], ?Scenario $scenario = null): array
{
    $plan = OperationPlan::factory()->create(['user_id' => $user->id, ...$settings]);
    $plan->scenarios()->attach($scenario);

    return app(OperationPlanBoard::class)->reaching($user, $plan, $age);
}

/** @return array<string, mixed> The only plan's run, its rows by year. */
function answered(User $user): array
{
    OperationPlan::factory()->create(['user_id' => $user->id]);
    $run = app(OperationPlanBoard::class)->for($user)['plans'][0];

    return [...$run, 'rows' => array_column($run['rows'], null, 'year')];
}

/** A house let at $1,000 a month and costing $400, with a share of the rent to a manager. */
function answerRental(User $user, ?float $vacancy = null): void
{
    $flotilla = Flotilla::factory()->for($user)->create(['vacancy_rate' => $vacancy]);
    $house = Holding::factory()->for($user)->create(['type' => 'real_estate', 'balance' => 100000, 'annual_rate' => 0, 'flotilla_id' => $flotilla->id]);
    $flow = ['user_id' => $user->id, 'holding_id' => $house->id, 'annual_growth_rate' => 0];
    $rent = Flow::factory()->income('rental')->create([...$flow, 'amount' => 1000, 'taxation' => null]);
    Flow::factory()->create([...$flow, 'amount' => 300]);
    Flow::factory()->create([...$flow, 'percent_of_id' => $rent->id, 'percent' => 10]);
}

it('finds the youngest age a plan could retire at and still last', function (array $settings, int $age, bool $lacksPremium) {
    // 41 years, this one included: 21 worked pay for the other 20.
    expect(Arr::except(earliestFor(answerSeeker(), $settings), 'odds'))->toBe(['age' => $age, 'status' => 'found', 'lacks_premium' => $lacksPremium, 'bridge' => null]);
})->with([
    'as planned' => [[], 61, true],
    'whatever age the plan has' => [['retirement_age' => 50], 61, true],
    // $7,200 a year of it until 65 takes another year of work.
    'with health insurance to pay' => [['health_premium' => 600], 62, false],
]);

it('agrees with the plan retired at that age, and a year sooner', function () {
    $user = answerSeeker(['inflation_rate' => 2, 'ss_monthly_benefit' => 1200]);
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 60000, 'annual_rate' => 5]);
    Flow::query()->onlyOwnedBy($user)->where('name', 'Pay')->update(['annual_growth_rate' => 2, 'taxation' => 'w2']);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Tithe', 'percent_of_id' => Flow::query()->where('name', 'Pay')->sole()->id, 'percent' => 5]);
    $claim = SocialSecurityStrategy::factory()->claimingAt(67)->create(['user_id' => $user->id]);

    ['age' => $age] = earliestFor($user, ['social_security_strategy_id' => $claim->id]);

    $shortAt = function (int $age) use ($user): ?int {
        OperationPlan::query()->onlyOwnedBy($user)->update(['retirement_age' => $age]);

        return app(OperationPlanBoard::class)->for($user)['plans'][0]['summary']['short_at_age'];
    };

    expect($shortAt($age))->toBeNull()
        ->and($shortAt($age - 1))->not->toBeNull();
});

it('counts the scenarios switched on', function () {
    $user = answerSeeker();
    $windfall = Scenario::factory()->windfall(240000)->create(['user_id' => $user->id, 'starts_on' => '2027-01-01']);

    // Ten years of living, and so five fewer to work.
    expect(earliestFor($user, scenario: $windfall)['age'])->toBe(56);
});

it('says why there is no age to give', function (array $profile, array $flows, array $rule, ?int $age, string $status) {
    $user = answerSeeker($profile);
    Flow::query()->onlyOwnedBy($user)->where('name', 'Living')->update($flows);
    $strategy = $rule === [] ? null : WithdrawalStrategy::factory()->create(['user_id' => $user->id, ...$rule]);

    expect(earliestFor($user, ['withdrawal_strategy_id' => $strategy?->id]))->toMatchArray(['age' => $age, 'status' => $status]);
})->with([
    'retired already' => [['retirement_age' => 40], [], [], null, 'retired'],
    'spends more than it is paid' => [[], ['amount' => 5000], [], null, 'never'],
    'spends nothing' => [[], ['amount' => 0], [], 40, 'now'],
    'spends a share of what is left' => [[], [], ['spending_rule' => 'percent', 'spending_percent' => 4], null, 'share'],
]);

it('gives the page the ages after it has drawn', function () {
    $user = answerSeeker();
    $plan = OperationPlan::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('finance.plans'))->assertInertia(fn ($page) => $page
        ->missing('earliest_retirements')
        ->loadDeferredProps(fn ($reload) => $reload->where("earliest_retirements.{$plan->id}.age", 61)));
});

it('takes the vacancy recorded off a rent, and what is paid as a share of it, from next year', function () {
    $user = answerSeeker();
    answerRental($user, vacancy: 10);

    $rows = answered($user)['rows'];

    // $12,000 of rent, $3,600 of costs and a tenth of the rent.
    expect($rows[2026])->toMatchArray(['income' => 48000 + 12000, 'passive' => 12000 - 3600 - 1200])
        ->and($rows[2027])->toMatchArray(['income' => 48000 + 10800, 'passive' => 10800 - 3600 - 1080, 'living' => 24000]);
});

it('says when rent and what savings pay out cover living', function () {
    $user = answerSeeker();
    answerRental($user);
    // $6,000 a year of interest, and $7,200 of rent, against living that ends its largest part.
    Flow::factory()->income('investment')->create(['user_id' => $user->id, 'amount' => 500, 'annual_growth_rate' => 0, 'taxation' => null]);
    Flow::query()->onlyOwnedBy($user)->where('name', 'Living')->update(['amount' => 1000]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Childcare', 'amount' => 1000, 'annual_growth_rate' => 0, 'ends_on' => '2030-12-31']);

    $run = answered($user);

    expect($run['rows'][2030])->toMatchArray(['passive' => 13200, 'living' => 24000])
        ->and($run['rows'][2031])->toMatchArray(['passive' => 13200, 'living' => 12000])
        ->and($run['summary'])->toMatchArray(['passive_age' => 45, 'passive_year' => 2031, 'passive_holds' => true, 'passive_share' => 110]);
});

it('says when passive income covers living for a time only, or never', function () {
    $user = answerSeeker();
    answerRental($user);
    Flow::query()->onlyOwnedBy($user)->where('name', 'Living')->update(['amount' => 500, 'ends_on' => '2030-12-31']);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 1500, 'annual_growth_rate' => 0, 'starts_on' => '2031-01-01']);

    expect(answered($user)['summary'])->toMatchArray(['passive_age' => 40, 'passive_holds' => false, 'passive_share' => 40]);

    Flow::query()->onlyOwnedBy($user)->where('name', 'Living')->update(['amount' => 1500]);
    expect(app(OperationPlanBoard::class)->for($user)['plans'][0]['summary'])->toMatchArray(['passive_age' => null, 'passive_holds' => false]);
});

it('says how far the money that owes no penalty goes toward 59½', function (float $savings, array $bridge) {
    $user = answerSeeker();
    Holding::query()->onlyOwnedBy($user)->update(['balance' => $savings]);
    Holding::factory()->for($user)->retirement('traditional', 'ira')->create(['balance' => 2000000, 'annual_rate' => 0]);
    Flow::query()->onlyOwnedBy($user)->where('name', 'Pay')->delete();

    // $24,000 a year with nothing coming in: ten years to 50, and ten to 60.
    OperationPlan::factory()->create(['user_id' => $user->id, 'retirement_age' => 50]);
    ['summary' => $summary, 'rows' => $rows] = app(OperationPlanBoard::class)->for($user)['plans'][0];
    $penalties = collect($rows)->where('is_retired', true)->where('age', '<', 60)->sum('penalty');

    expect($summary['bridge'])->toMatchArray([...$bridge, 'penalties' => $penalties])
        ->and($summary['bridge']['early'] > 0)->toBe($bridge['gone_at_age'] !== null)
        ->and($summary['bridge']['early'])->toEqualWithDelta($penalties * 10, 50);
})->with([
    'all the way' => [480000, ['opens_with' => 240000, 'gone_at_age' => null]],
    'part of it' => [360000, ['opens_with' => 120000, 'gone_at_age' => 55]],
]);

it('has no bridge for a plan retiring once the penalty is over', function () {
    expect(answered(answerSeeker())['summary']['bridge'])->toBeNull();
});

it('works out what it would take to retire at an age', function () {
    // 2027 to 2035 to put by in; 2036 to 2066 to live on it. Ten years at
    // $24,000 saved leave 21 of the 31 short: $504,000.
    $reached = reachingAt(answerSeeker(), 50);

    expect($reached)->toMatchArray([
        'age' => 50, 'status' => 'short', 'short_at_age' => 60, 'working_years' => 9, 'lacks_premium' => true,
        // $504,000 over 108 months is $4,667: more than the $4,000 they are paid.
        'save' => null,
        // 40 years at $24,000 less a share, on 10 years' pay and the $24,000 of this one spent.
        'spend' => ['percent' => 53, 'monthly' => 1060],
        'spend_retired' => ['percent' => 68, 'monthly' => 1360],
    ]);
});

it('finds the least more to save, to the nearest step', function () {
    // 19 years at $24,000 saved for 22 of spending it: $72,000 short, over
    // the 216 months from next January, is $333.
    expect(reachingAt(answerSeeker(), 59)['save'])->toBe(350);
});

it('leaves loans, rentals, health insurance and scenarios out of what can be cut', function () {
    $user = answerSeeker();
    answerRental($user);
    Holding::factory()->liability('auto_loan')->for($user)->create(['balance' => 90000, 'annual_rate' => 0, 'monthly_contribution' => 1500]);
    $child = Scenario::factory()->create(['user_id' => $user->id, 'kind' => 'other', 'starts_on' => '2027-01-01', 'monthly_cost' => 700]);

    ['spend_retired' => $less] = reachingAt($user, 62, ['health_premium' => 500], $child);

    // Of the $2,000 of living alone.
    expect($less['monthly'])->toEqual($less['percent'] * 20);
});

it('takes a cut off the amount a withdrawal strategy sets', function () {
    $user = answerSeeker();
    $strategy = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'spending_rule' => 'fixed', 'spending_amount' => 36000]);

    ['spend_retired' => $less] = reachingAt($user, 60, ['withdrawal_strategy_id' => $strategy->id]);

    // 21 years on the $480,000 that 20 of work leave is $22,857 a year.
    expect($less)->toBe(['percent' => 37, 'monthly' => 1110.0]);
});

it('says when nothing is needed, or nothing would tell', function (int $age, array $profile, array $rule, array $expected) {
    $user = answerSeeker($profile);
    $strategy = $rule === [] ? null : WithdrawalStrategy::factory()->create(['user_id' => $user->id, ...$rule]);

    expect(reachingAt($user, $age, ['withdrawal_strategy_id' => $strategy?->id]))->toMatchArray($expected);
})->with([
    'it lasts already' => [61, [], [], ['status' => 'lasts', 'save' => null, 'spend' => null, 'spend_retired' => null]],
    'it spends a share' => [50, [], ['spending_rule' => 'percent', 'spending_percent' => 4], ['status' => 'share', 'spend' => null]],
    'retired already, whatever age is asked' => [60, ['retirement_age' => 40], [], ['age' => 40, 'status' => 'short', 'working_years' => 0, 'save' => null, 'spend' => null]],
]);

it('answers the page about an age, and only for a plan of one\'s own', function () {
    $user = answerSeeker();
    $plan = OperationPlan::factory()->create(['user_id' => $user->id]);
    $url = route('finance.plans.target', $plan);

    $this->actingAs($user)->postJson($url, ['retirement_age' => 61])->assertOk()->assertJson(['age' => 61, 'status' => 'lasts']);
    $this->postJson($url, ['retirement_age' => 39])->assertJsonValidationErrors('retirement_age');
    $this->postJson($url, ['retirement_age' => 80])->assertJsonValidationErrors('retirement_age');
    expect($plan->fresh()->retirement_age)->toBe($plan->retirement_age);

    $this->actingAs(User::factory()->create())->postJson($url, ['retirement_age' => 61])->assertNotFound();
});

/** @return array<string, mixed> A plan's run through many markets. */
function throughMarkets(User $user, array $settings = []): array
{
    $plan = OperationPlan::factory()->create(['user_id' => $user->id, ...$settings]);

    return app(OperationPlanBoard::class)->acrossMarkets($user)[$plan->id];
}

/** Swings of this many points a year, and prices that hold still. */
function marketsSwinging(User $user, float $points): void
{
    MonteCarloRun::query()->updateOrCreate(['user_id' => $user->id], ['return_volatility' => $points, 'inflation_volatility' => 0]);
}

it('says how often a plan lasts, and what it leaves, across many markets', function () {
    $user = answerSeeker();
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 200000, 'annual_rate' => 3]);
    config(['finance.operation_plans.markets' => 60]);
    marketsSwinging($user, 15);

    ['success_rate' => $rate, 'typical_short_age' => $short, 'ending' => $ending, 'balances' => $balances, 'markets' => $count] = throughMarkets($user, ['retirement_age' => 54]);

    expect($count)->toBe(60)
        ->and($rate)->toBeGreaterThan(0)->toBeLessThan(100)
        ->and($short)->toBeGreaterThan(54)->toBeLessThanOrEqual(80)
        ->and($ending['p10'])->toBeLessThan($ending['p50'])
        ->and($ending['p50'])->toBeLessThan($ending['p90'])
        ->and($balances)->toHaveCount(41)
        ->and($balances[40])->toMatchArray(['age' => 80, ...$ending]);
});

it('is the plan itself when markets hold steady', function (int $age, float $rate) {
    $user = answerSeeker();
    Holding::factory()->ofType('checking')->for($user)->create(['balance' => 5000, 'annual_rate' => 0]);
    marketsSwinging($user, 0);

    $through = throughMarkets($user, ['retirement_age' => $age]);
    $steady = app(OperationPlanBoard::class)->for($user)['plans'][0];

    expect($through['success_rate'])->toEqual($rate)
        ->and($through['typical_short_age'])->toBe($steady['summary']['short_at_age'])
        ->and(array_column($through['balances'], 'p50'))->toEqual(array_column($steady['rows'], 'money'))
        ->and($through['leanest']['p50'])->toEqual($steady['summary']['leanest_year']);
})->with(['one that lasts' => [62, 100], 'one that does not' => [50, 0]]);

it('tries a crash in the year work ends', function () {
    $user = answerSeeker();
    marketsSwinging($user, 0);

    // 21 years' saving is $504,001 at 61, for 20 years at $24,000. It opens
    // the year with $504,001 and loses 40% of it, less what is drawn mid-year.
    ['crash' => $crash] = throughMarkets($user, ['retirement_age' => 61]);

    expect($crash['age'])->toBe(61)
        // $302,401 less $18,590 is eleven years' more living and part of a twelfth.
        ->and($crash['short_at_age'])->toBe(73)
        ->and($crash['ending'])->toEqual(0);
});

it('keeps what a share of the balance leaves to spend, which is what gives', function () {
    $user = answerSeeker();
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 500000]);
    $strategy = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'spending_rule' => 'percent', 'spending_percent' => 5]);
    marketsSwinging($user, 15);

    $through = throughMarkets($user, ['withdrawal_strategy_id' => $strategy->id, 'health_premium' => 500, 'retirement_age' => 60]);

    expect($through)->toMatchArray(['success_rate' => 100, 'spends_share' => true])
        ->and($through['leanest']['p10'])->toBeGreaterThan(0)->toBeLessThan($through['leanest']['p90']);
});

it('gives the odds of the earliest age, and of an age asked about', function () {
    $user = answerSeeker();
    marketsSwinging($user, 0);

    expect(earliestFor($user)['odds'])->toEqual(['success_rate' => 100, 'typical_short_age' => null])
        ->and(reachingAt($user, 50)['odds'])->toEqual(['success_rate' => 0, 'typical_short_age' => 60]);
});

it('works the markets out again once anything they read has changed', function (Closure $change) {
    $user = answerSeeker();
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 200000]);
    marketsSwinging($user, 10);
    $plan = OperationPlan::factory()->create(['user_id' => $user->id]);
    $ending = fn (): array => app(OperationPlanBoard::class)->acrossMarkets($user)[$plan->id]['ending'];

    $before = $ending();
    expect($ending())->toBe($before);

    $change($user, $plan);
    expect($ending())->not->toBe($before);
})->with([
    'an expense' => [fn (User $user) => Flow::query()->onlyOwnedBy($user)->where('name', 'Living')->update(['amount' => 2100])],
    'the balance' => [fn (User $user) => Holding::query()->onlyOwnedBy($user)->update(['balance' => 210000])],
    'the swings' => [fn (User $user) => marketsSwinging($user, 11)],
    'the filing status' => [function (User $user): void {
        Flow::query()->onlyOwnedBy($user)->where('name', 'Pay')->update(['taxation' => 'w2']);
        Profile::query()->onlyOwnedBy($user)->update(['filing_status' => 'married_joint']);
    }],
    'its strategy' => [fn (User $user, OperationPlan $plan) => $plan->update(['withdrawal_strategy_id' => WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'spending_rule' => 'fixed', 'spending_amount' => 10000])->id])],
]);

it('gives the page the markets on a request of their own', function () {
    $user = answerSeeker();
    $plan = OperationPlan::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('finance.plans'))->assertInertia(fn ($page) => $page
        ->missing('markets')
        ->loadDeferredProps('markets', fn ($reload) => $reload->has("markets.{$plan->id}.success_rate")->missing('earliest_retirements')));
});

it('finds the youngest age that lasts in enough markets', function () {
    $user = answerSeeker(['ss_monthly_benefit' => 500]);
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 150000, 'annual_rate' => 4]);
    marketsSwinging($user, 14);
    config(['finance.operation_plans.markets' => 20]);
    $plan = OperationPlan::factory()->create(['user_id' => $user->id]);
    $board = app(OperationPlanBoard::class);

    ['age' => $age, 'status' => $status, 'success_rate' => $rate, 'sooner' => $sooner] = $board->earliestLastingIn($user, $plan, 90);

    // Against whole plans, each projected afresh at its age.
    $rateAt = function (int $age) use ($user, $plan): float {
        $plan->update(['retirement_age' => $age]);

        return app(OperationPlanBoard::class)->acrossMarkets($user)[$plan->id]['success_rate'];
    };

    expect($status)->toBe('found')
        ->and($rate)->toBeGreaterThanOrEqual(90)->toEqual($rateAt($age))
        ->and($sooner)->toBeLessThan(90)->toEqual($rateAt($age - 1))
        ->and($age)->toBeGreaterThan($board->earliestRetirements($user)[$plan->id]['age']);
});

it('says why no age lasts in enough markets', function (array $profile, float $living, array $rule, array $expected) {
    $user = answerSeeker($profile);
    marketsSwinging($user, 10);
    Flow::query()->onlyOwnedBy($user)->where('name', 'Living')->update(['amount' => $living]);
    $strategy = $rule === [] ? null : WithdrawalStrategy::factory()->create(['user_id' => $user->id, ...$rule]);
    $plan = OperationPlan::factory()->create(['user_id' => $user->id, 'withdrawal_strategy_id' => $strategy?->id]);

    expect(app(OperationPlanBoard::class)->earliestLastingIn($user, $plan, 85))->toMatchArray($expected);
})->with([
    'spends more than it is paid' => [[], 5000, [], ['status' => 'never', 'age' => null, 'best' => 0.0]],
    'spends nothing' => [[], 0, [], ['status' => 'now', 'age' => 40, 'success_rate' => 100.0, 'sooner' => null]],
    'retired already' => [['retirement_age' => 40], 2000, [], ['status' => 'retired', 'age' => null]],
    'spends a share of what is left' => [[], 2000, ['spending_rule' => 'percent', 'spending_percent' => 4], ['status' => 'share', 'age' => null]],
]);

it('answers the page about a share of markets, and only for a plan of one\'s own', function () {
    $user = answerSeeker();
    marketsSwinging($user, 0);
    $plan = OperationPlan::factory()->create(['user_id' => $user->id]);
    $url = route('finance.plans.safe-age', $plan);

    $this->actingAs($user)->postJson($url, ['percent' => 85])->assertOk()->assertJson(['age' => 61, 'success_rate' => 100, 'sooner' => 0]);
    $this->postJson($url, ['percent' => 49])->assertJsonValidationErrors('percent');
    $this->postJson($url, ['percent' => 100])->assertJsonValidationErrors('percent');

    $this->actingAs(User::factory()->create())->postJson($url, ['percent' => 85])->assertNotFound();
});

it('says the bridge gives out when an amount set to be spent runs out', function () {
    $user = answerSeeker();
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 100000]);
    Flow::query()->onlyOwnedBy($user)->where('name', 'Pay')->delete();
    Flow::query()->onlyOwnedBy($user)->where('name', 'Living')->delete();
    $rule = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'spending_rule' => 'fixed', 'spending_amount' => 40000]);
    OperationPlan::factory()->create(['user_id' => $user->id, 'retirement_age' => 55, 'withdrawal_strategy_id' => $rule->id]);

    $summary = app(OperationPlanBoard::class)->for($user)['plans'][0]['summary'];

    expect($summary['short_at_age'])->toBe(57)
        ->and($summary['bridge'])->toMatchArray(['gone_at_age' => 57, 'early' => 0]);
});
