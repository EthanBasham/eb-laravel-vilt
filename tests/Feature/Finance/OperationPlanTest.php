<?php

use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookHolding;
use App\Models\Finance\Profile;
use App\Models\Finance\Scenario;
use App\Models\Finance\SocialSecurityStrategy;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Services\Finance\OperationPlanBoard;
use App\Services\Finance\WithdrawalBoard;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * Someone of 60 earning $60,000 until 65 and spending $36,000, planning to
 * 80, with $300,000 in a brokerage account. Nothing grows and prices hold
 * still.
 */
function planner(): User
{
    $user = User::factory()->create();

    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1966-01-15', 'retirement_age' => 65, 'life_expectancy' => 80, 'inflation_rate' => 0, 'ss_monthly_benefit' => 2000]);
    Holding::factory()->for($user)->create(['balance' => 300000, 'annual_rate' => 0]);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 5000, 'annual_growth_rate' => 0]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 3000, 'annual_growth_rate' => 0]);

    return $user;
}

/**
 * @return array<string, mixed>
 */
function planned(OperationPlan $plan): array
{
    return app(OperationPlanBoard::class)->for($plan->user)['plans']->firstWhere('id', $plan->id);
}

it('runs its strategies together on its own outlook, age and claim, whatever the withdrawal strategy says', function () {
    $user = planner();
    Holding::factory()->for($user)->retirement('traditional')->create(['balance' => 200000, 'annual_rate' => 0]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'inflation_rate' => 3]);
    $early = SocialSecurityStrategy::factory()->claimingAt(62)->create(['user_id' => $user->id]);
    $late = SocialSecurityStrategy::factory()->claimingAt(70)->create(['user_id' => $user->id]);
    $order = ['kind' => 'traditional_first', 'user_id' => $user->id];
    $withdrawal = WithdrawalStrategy::factory()->create([...$order, 'retirement_age' => 70, 'social_security_strategy_id' => $late->id]);
    $settings = ['outlook_id' => $outlook->id, 'retirement_age' => 62, 'social_security_strategy_id' => $early->id];

    $plan = planned(OperationPlan::factory()->create(['user_id' => $user->id, ...$settings, 'withdrawal_strategy_id' => $withdrawal->id]));

    // The withdrawals tab, given those settings, comes to the same years.
    $same = WithdrawalStrategy::factory()->create([...$order, ...$settings]);
    $tab = app(WithdrawalBoard::class)->for($user)['strategies']->firstWhere('id', $same->id)['rows'];

    expect(array_column($plan['rows'], 'money'))->toEqual(array_column($tab, 'total_balance'))
        ->and(array_column($plan['rows'], 'tax'))->toEqual(array_column($tab, 'tax'))
        ->and($plan['assumptions'])->toMatchArray(['inflation_rate' => 3, 'retirement_age' => 62])
        ->and(array_sum(array_column($plan['rows'], 'conversion')))->toEqual(0);
});

it('converts to Roth only when a strategy for it is chosen', function () {
    $user = planner();
    Holding::factory()->for($user)->retirement('traditional')->create(['balance' => 200000, 'annual_rate' => 0]);
    $strategy = ConversionStrategy::factory()->ofKind('fixed')->create(['user_id' => $user->id, 'conversion_amount' => 10000, 'convert_from_age' => 66, 'convert_until_age' => 67, 'tax_payment' => 'conversion']);

    $rows = collect(planned(OperationPlan::factory()->create(['user_id' => $user->id, 'conversion_strategy_id' => $strategy->id]))['rows']);

    expect($rows->where('conversion', '>', 0)->pluck('age')->all())->toBe([66, 67]);
});

it('brings Roth conversions up only for someone with traditional money', function (array $holding, bool $offered) {
    $user = planner();
    Holding::factory()->for($user)->retirement(...$holding['plan'])->create($holding['with']);

    expect(app(OperationPlanBoard::class)->for($user)['has_traditional'])->toBe($offered);
})->with([
    'Roth alone' => [['plan' => ['roth', 'ira'], 'with' => ['balance' => 50000]], false],
    'traditional held' => [['plan' => ['traditional'], 'with' => ['balance' => 50000]], true],
    'traditional only being paid in' => [['plan' => ['traditional'], 'with' => ['balance' => 0, 'monthly_contribution' => 100]], true],
]);

it('counts property and debts in net worth, and never spends them', function () {
    $user = planner();
    Holding::factory()->for($user)->ofType('checking')->create(['balance' => 8000]);
    Holding::factory()->for($user)->ofType('real_estate')->create(['balance' => 200000, 'annual_rate' => 10]);
    // $1,000 a month and no interest: today's payment is made, so 10 are left.
    Holding::factory()->for($user)->liability()->create(['balance' => 10000, 'annual_rate' => 0, 'monthly_contribution' => 1000]);

    $plan = planned(OperationPlan::factory()->create(['user_id' => $user->id]));
    [$first, $second] = $plan['rows'];

    expect($first)->toMatchArray(['cash' => 8000, 'property' => 220000, 'debts' => 8000])
        ->and($first['net_worth'])->toEqual($first['money'] + 220000 - 8000)
        ->and($second)->toMatchArray(['property' => 242000, 'debts' => 0])
        ->and($plan['summary']['net_worth_at_retirement'])->toEqual(collect($plan['rows'])->firstWhere('age', 64)['net_worth'])
        ->and($plan['summary']['net_worth_at_end'])->toEqual(end($plan['rows'])['net_worth']);
});

it('takes property and debts at what the outlook says of them', function () {
    $user = planner();
    $home = Holding::factory()->for($user)->ofType('real_estate')->create(['balance' => 200000, 'annual_rate' => 10]);
    $loan = Holding::factory()->for($user)->liability()->create(['balance' => 100000, 'annual_rate' => 0, 'monthly_contribution' => 1000]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'inflation_rate' => 0]);
    OutlookHolding::query()->create(['outlook_id' => $outlook->id, 'holding_id' => $home->id, 'annual_rate' => 0, 'overrides' => [2028 => 150000]]);
    OutlookHolding::query()->create(['outlook_id' => $outlook->id, 'holding_id' => $loan->id, 'overrides' => [2027 => 5000]]);

    $rows = planned(OperationPlan::factory()->create(['user_id' => $user->id, 'outlook_id' => $outlook->id]))['rows'];

    expect(array_slice(array_column($rows, 'property'), 0, 4))->toEqual([200000, 200000, 150000, 150000])
        ->and(array_slice(array_column($rows, 'debts'), 0, 3))->toEqual([98000, 5000, 0]);
});

it('does not count what is charged to a card as debt on top of the expense it is', function () {
    $user = planner();
    $card = Holding::factory()->for($user)->ofType('credit_card')->create(['side' => 'liability', 'balance' => 500, 'annual_rate' => 22, 'monthly_contribution' => 0]);
    Flow::query()->onlyOwnedBy($user)->where('direction', 'expense')->update(['card_id' => $card->id]);

    $rows = planned(OperationPlan::factory()->create(['user_id' => $user->id]))['rows'];

    expect(array_unique(array_column($rows, 'debts')))->toEqual([500]);
});

it('says when money runs out, after the cash held back is gone too', function () {
    $user = planner();
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 0]);
    Flow::query()->onlyOwnedBy($user)->where('direction', 'income')->delete();
    Holding::factory()->for($user)->ofType('checking')->create(['balance' => 50000]);

    $plan = planned(OperationPlan::factory()->create(['user_id' => $user->id]));

    // $36,000 a year out of $50,000.
    expect($plan['rows'][0])->toMatchArray(['cash' => 14000, 'withdrawn' => 36000, 'unmet' => 0])
        ->and($plan['rows'][1])->toMatchArray(['cash' => 0, 'spent' => 14000, 'unmet' => 22000])
        ->and($plan['summary']['short_at_age'])->toBe(61);
});

it('takes net worth at retirement as today\'s for someone already retired', function () {
    $user = planner();
    Holding::factory()->for($user)->ofType('checking')->create(['balance' => 8000]);
    Holding::factory()->for($user)->ofType('real_estate')->create(['balance' => 200000]);
    Holding::factory()->for($user)->liability()->create(['balance' => 10000]);

    expect(planned(OperationPlan::factory()->create(['user_id' => $user->id, 'retirement_age' => 55]))['summary']['net_worth_at_retirement'])->toEqual(498000);
});

it('says which expenses never rise, and so flatter every plan', function () {
    $user = planner();
    $expense = ['user_id' => $user->id, 'amount' => 100, 'annual_growth_rate' => 0];
    Flow::factory()->create([...$expense, 'is_inflation_adjusted' => true]);
    Flow::factory()->create([...$expense, 'annual_growth_rate' => 3]);
    Flow::factory()->create([...$expense, 'ends_on' => '2030-12-31']);

    // Only the $3,000 a month the planner spends.
    expect(app(OperationPlanBoard::class)->for($user)['flat_expenses'])->toEqual(['count' => 1, 'yearly' => 36000]);
});

it('adds, changes, copies and removes a plan', function () {
    $user = planner();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('finance.plans.store'), ['name' => 'As it stands'])->assertSessionHasNoErrors();
    $plan = OperationPlan::query()->onlyOwnedBy($user)->sole();

    $this->actingAs($user)->patch(route('finance.plans.update', $plan), ['name' => 'Early', 'outlook_id' => $outlook->id, 'retirement_age' => 58])->assertSessionHasNoErrors();
    expect($plan->fresh())->name->toBe('Early')->outlook_id->toBe($outlook->id)->retirement_age->toBe(58);

    $this->actingAs($user)->post(route('finance.plans.duplicate', $plan))->assertRedirect();
    expect(OperationPlan::query()->onlyOwnedBy($user)->where('name', 'Early copy')->sole()->retirement_age)->toBe(58);

    $this->actingAs($user)->delete(route('finance.plans.destroy', $plan))->assertRedirect();
    expect($plan->fresh())->toBeNull()->and($outlook->fresh())->not->toBeNull();
});

it('keeps no more plans than it compares', function () {
    config(['finance.operation_plans.max' => 1]);
    $user = planner();
    $plan = OperationPlan::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('finance.plans.store'), ['name' => 'Another'])->assertSessionHasErrors('name');
    $this->actingAs($user)->post(route('finance.plans.duplicate', $plan))->assertSessionHas('error');
    $this->actingAs($user)->patch(route('finance.plans.update', $plan), ['name' => 'Renamed'])->assertSessionHasNoErrors();

    expect(OperationPlan::query()->onlyOwnedBy($user)->pluck('name')->all())->toBe(['Renamed']);
});

it('takes only the user\'s own outlook and strategies, and a retirement age inside the plan', function () {
    $user = planner();

    $this->actingAs($user)->post(route('finance.plans.store'), [
        'name' => 'Not mine',
        'outlook_id' => Outlook::factory()->create()->id,
        'retirement_age' => 80,
        'social_security_strategy_id' => SocialSecurityStrategy::factory()->create()->id,
        'withdrawal_strategy_id' => WithdrawalStrategy::factory()->create()->id,
        'conversion_strategy_id' => ConversionStrategy::factory()->create()->id,
    ])->assertSessionHasErrors(['outlook_id', 'retirement_age', 'social_security_strategy_id', 'withdrawal_strategy_id', 'conversion_strategy_id']);
});

it('keeps another user out of a plan', function () {
    $plan = OperationPlan::factory()->create();
    $this->actingAs(planner());

    $this->patch(route('finance.plans.update', $plan), ['name' => 'Mine now'])->assertNotFound();
    $this->post(route('finance.plans.duplicate', $plan))->assertNotFound();
    $this->delete(route('finance.plans.destroy', $plan))->assertNotFound();
    $this->get(route('finance.plans'))->assertInertia(fn ($page) => $page->component('OperationPlans')->has('plans', 0));
});

it('names the plans that use an outlook or strategy on its own page, and leaves them as entered when it goes', function (string $model, string $column, string $route, string $list) {
    $user = planner();
    $used = $model::factory()->create(['user_id' => $user->id]);
    $spare = $model::factory()->create(['user_id' => $user->id]);
    $plan = OperationPlan::factory()->create(['user_id' => $user->id, 'name' => 'Early', $column => $used->id]);

    $listed = collect($this->actingAs($user)->get(route(...explode('|', $route)))->assertOk()->inertiaProps($list));

    expect($listed->pluck('plans', 'id')->all())->toEqual([$used->id => ['Early'], $spare->id => []]);

    $used->delete();

    expect($plan->fresh()->{$column})->toBeNull();
})->with([
    'an outlook' => [Outlook::class, 'outlook_id', 'finance.outlooks', 'outlooks'],
    'a claiming strategy' => [SocialSecurityStrategy::class, 'social_security_strategy_id', 'finance.retirement|social-security', 'strategies'],
    'a withdrawal strategy' => [WithdrawalStrategy::class, 'withdrawal_strategy_id', 'finance.retirement|withdrawals', 'strategies'],
    'a conversion strategy' => [ConversionStrategy::class, 'conversion_strategy_id', 'finance.retirement', 'strategies'],
]);

/**
 * The planner retires at 62, in 2028, and turns 65 in January 2031 — or, born
 * in July, has six months of that year to insure.
 */
it('pays for health insurance from retirement until Medicare', function (string $bornOn, array $costs) {
    $user = planner();
    // Enough that the money never runs out, which would cut spending by itself.
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 900000]);
    Profile::query()->onlyOwnedBy($user)->update(['birth_date' => $bornOn]);
    $settings = ['user_id' => $user->id, 'retirement_age' => 62];

    $insured = planned(OperationPlan::factory()->create([...$settings, 'health_premium' => 500]));
    $bare = planned(OperationPlan::factory()->create([...$settings, 'health_premium' => 0]));

    expect(array_slice(array_column($insured['rows'], 'health', 'year'), 0, 7, true))->toEqual($costs)
        ->and($insured['summary']['health'])->toEqual(array_sum($costs))
        // Kept out of what is lived on, and paid for by the accounts.
        ->and(array_column($insured['rows'], 'spent'))->toEqual(array_column($bare['rows'], 'spent'))
        ->and($bare['summary']['net_worth_at_end'] - $insured['summary']['net_worth_at_end'])->toEqualWithDelta(array_sum($costs), 2);
})->with([
    'born in January' => ['1966-01-15', [2026 => 0, 2027 => 0, 2028 => 6000, 2029 => 6000, 2030 => 6000, 2031 => 0, 2032 => 0]],
    'born in July' => ['1966-07-15', [2026 => 0, 2027 => 0, 2028 => 6000, 2029 => 6000, 2030 => 6000, 2031 => 3000, 2032 => 0]],
]);

it('raises the premium with the plan\'s inflation', function () {
    $user = planner();
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'inflation_rate' => 5]);

    $rows = planned(OperationPlan::factory()->create(['user_id' => $user->id, 'outlook_id' => $outlook->id, 'retirement_age' => 62, 'health_premium' => 500]))['rows'];

    // The same in today's dollars every year.
    expect(array_slice(array_column($rows, 'health'), 0, 6))->toEqual([0, 0, 6000, 6000, 6000, 0]);
});

it('finds the premium on top of a set amount to spend', function () {
    $user = planner();
    $rule = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'spending_rule' => 'fixed', 'spending_amount' => 20000]);
    $settings = ['user_id' => $user->id, 'retirement_age' => 62, 'withdrawal_strategy_id' => $rule->id];

    $insured = planned(OperationPlan::factory()->create([...$settings, 'health_premium' => 500]))['rows'][2];
    $bare = planned(OperationPlan::factory()->create($settings))['rows'][2];

    expect($insured['spent'])->toEqualWithDelta($bare['spent'], 2)
        ->and($bare['money'] - $insured['money'])->toEqualWithDelta(6000, 2);
});

it('counts health insurance with a scenario on the plan and without it', function () {
    $user = planner();
    // Enough that the money never runs out, which would cut spending by itself.
    Holding::query()->onlyOwnedBy($user)->update(['balance' => 900000]);
    $plan = OperationPlan::factory()->create(['user_id' => $user->id, 'retirement_age' => 62, 'health_premium' => 500]);
    $plan->scenarios()->attach(Scenario::factory()->create(['user_id' => $user->id, 'starts_on' => '2028-01-01', 'upfront_cost' => 10000]));

    $run = planned($plan);

    expect($run['rows'][2])->toMatchArray(['health' => 6000, 'scenarios' => 10000, 'spent' => 36000])
        ->and($run['without']['health'])->toEqual(18000)
        ->and($run['without']['net_worth_at_end'] - $run['summary']['net_worth_at_end'])->toEqualWithDelta(10000, 2);
});

it('asks after a premium only where Medicare has not begun and none was given', function (?int $retiresAt, ?float $premium, bool $asks) {
    $user = planner();

    expect(planned(OperationPlan::factory()->create(['user_id' => $user->id, 'retirement_age' => $retiresAt, 'health_premium' => $premium]))['needs_premium'])->toBe($asks);
})->with([
    'early, unsaid' => [62, null, true],
    'early, none needed' => [62, 0.0, false],
    'early, given' => [62, 500.0, false],
    'at 65, as entered' => [null, null, false],
]);

it('saves a premium, and refuses one below nothing', function () {
    $user = planner();

    $this->actingAs($user)->post(route('finance.plans.store'), ['name' => 'Early', 'health_premium' => 650])->assertSessionHasNoErrors();
    $this->actingAs($user)->post(route('finance.plans.store'), ['name' => 'Odd', 'health_premium' => -1])->assertSessionHasErrors('health_premium');

    expect(OperationPlan::query()->onlyOwnedBy($user)->sole()->health_premium)->toEqual(650);
});
