<?php

use App\Models\Finance\Flow;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookFlow;
use App\Models\Finance\Profile;
use App\Models\User;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * A user with a duplex's rent coming in, $2,000 a month.
 *
 * @return array{0: User, 1: Flow}
 */
function rentedOut(array $rent = []): array
{
    $user = User::factory()->create();
    // Born 1976, plans to 90: the plan runs 2026 to 2066.
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1976-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 5]);
    $income = Flow::factory()->income('rental')->create(['user_id' => $user->id, 'name' => 'Duplex rent', 'amount' => 2000, ...$rent]);

    return [$user, $income];
}

/**
 * @return array<string, mixed>
 */
function sharePayload(Flow $income, array $overrides = []): array
{
    return [
        'direction' => 'expense',
        'category' => 'housing',
        'name' => 'Property management',
        'amount' => 0,
        'percent_of_id' => $income->id,
        'percent' => 8,
        'frequency' => 'monthly',
        'annual_growth_rate' => 0,
        'taxed_portion' => 100,
        'is_essential' => true,
        ...$overrides,
    ];
}

it('saves an expense as a percentage of an income and plans it at that share', function () {
    [$user, $income] = rentedOut(['is_inflation_adjusted' => true]);

    $this->actingAs($user)->post(route('finance.flows.store'), sharePayload($income))->assertSessionHasNoErrors();

    expect(Flow::query()->onlyExpenses()->sole())
        ->percent_of_id->toBe($income->id)
        ->percent->toEqual(8);

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            ->where('expenses.0.percent_of_name', 'Duplex rent')
            ->where('expenses.0.monthly_amount', 160)
            ->where('cashflow.expenses', 160));

    // Two years on, the rent has risen with the profile's 5% inflation, and the fee with it.
    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2028, 'month' => 10]))
        ->assertInertia(fn ($page) => $page->where('month_glance.totals.planned_expenses', 176.4));
});

it('drops the percentage when the expense is changed back to an amount', function () {
    [$user, $income] = rentedOut();
    $fee = Flow::factory()->create(['user_id' => $user->id, 'percent_of_id' => $income->id, 'percent' => 8]);

    $this->actingAs($user)->patch(route('finance.flows.update', $fee), sharePayload($income, ['percent_of_id' => null, 'amount' => 150]))->assertSessionHasNoErrors();

    expect($fee->fresh())->percent_of_id->toBeNull()->percent->toBeNull()->amount->toEqual(150);
});

it('refuses a percentage it cannot make sense of', function (Closure $overrides, string $field) {
    [$user, $income] = rentedOut();

    $this->actingAs($user)->post(route('finance.flows.store'), sharePayload($income, $overrides($user, $income)))->assertSessionHasErrors($field);
})->with([
    'another user\'s income' => [fn () => ['percent_of_id' => Flow::factory()->income()->create()->id], 'percent_of_id'],
    'an expense' => [fn (User $user) => ['percent_of_id' => Flow::factory()->create(['user_id' => $user->id])->id], 'percent_of_id'],
    'on an income' => [fn () => ['direction' => 'income', 'category' => 'salary', 'taxation' => 'wages'], 'percent_of_id'],
    'no percentage' => [fn () => ['percent' => null], 'percent'],
    'over 100%' => [fn () => ['percent' => 101], 'percent'],
    'zero' => [fn () => ['percent' => 0], 'percent'],
]);

it('follows the income through an outlook, its rate, pinned years and end date included', function () {
    [$user, $income] = rentedOut(['ends_on' => '2040-06-30']);
    $fee = Flow::factory()->create(['user_id' => $user->id, 'percent_of_id' => $income->id, 'percent' => 10, 'annual_growth_rate' => 50]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $income->id, 'annual_growth_rate' => 5, 'overrides' => [2030 => 30000]]);
    // A rate on the fee itself means nothing; a year pinned on it is its own.
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $fee->id, 'annual_growth_rate' => 20, 'overrides' => [2031 => 999]]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->where('expenses.0.frequency_label', '10% of Duplex rent')
            ->where('expenses.0.series.0.amount', 2400)
            ->where('expenses.0.series.1.amount', 2520)
            ->where('expenses.0.series.4.amount', 3000)
            ->where('expenses.0.series.4.base', 2917.22)
            ->where('expenses.0.series.5.amount', 999)
            ->where('expenses.0.series.14.amount', 2375.92)
            ->where('expenses.0.series.15.amount', 0));
});

it('leaves an expense that was a percentage as an amount of its own when the income is removed', function () {
    [$user, $income] = rentedOut(['annual_growth_rate' => 3, 'ends_on' => '2035-12-31']);
    $fee = Flow::factory()->create(['user_id' => $user->id, 'percent_of_id' => $income->id, 'percent' => 8]);

    $this->actingAs($user)->delete(route('finance.flows.destroy', $income))->assertSessionHasNoErrors();

    expect($fee->fresh())
        ->percent_of_id->toBeNull()
        ->percent->toBeNull()
        ->amount->toEqual(160)
        ->frequency->toBe('monthly')
        ->annual_growth_rate->toEqual(3)
        ->ends_on->toDateString()->toBe('2035-12-31');
});

it('will not turn an income that expenses are a percentage of into an expense', function () {
    [$user, $income] = rentedOut();
    Flow::factory()->create(['user_id' => $user->id, 'percent_of_id' => $income->id, 'percent' => 8]);

    $this->actingAs($user)->patch(route('finance.flows.update', $income), sharePayload($income, ['percent_of_id' => null, 'amount' => 2000]))
        ->assertSessionHasErrors('direction');
});

it('gives an outlook\'s rate for every expense to none that is a percentage', function () {
    [$user, $income] = rentedOut();
    $fee = Flow::factory()->create(['user_id' => $user->id, 'percent_of_id' => $income->id, 'percent' => 8]);
    $insurance = Flow::factory()->create(['user_id' => $user->id]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);

    $outlook->setRateForDirection('expense', 4);

    expect($outlook->outlookFlows()->pluck('flow_id')->all())->toBe([$insurance->id]);
});
