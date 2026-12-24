<?php

use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Profile;
use App\Models\Finance\Scenario;
use App\Models\Finance\SocialSecurityStrategy;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Services\Finance\OperationPlanBoard;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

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

/** @return array{age: int|null, status: string, lacks_premium: bool} */
function earliestFor(User $user, array $settings = [], ?Scenario $scenario = null): array
{
    $plan = OperationPlan::factory()->create(['user_id' => $user->id, ...$settings]);
    $plan->scenarios()->attach($scenario);

    return app(OperationPlanBoard::class)->earliestRetirements($user)[$plan->id];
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
    expect(earliestFor(answerSeeker(), $settings))->toBe(['age' => $age, 'status' => 'found', 'lacks_premium' => $lacksPremium]);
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
