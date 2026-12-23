<?php

use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookFlow;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\User;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * Someone born in 1976 who retires at 65 (2041) and plans to 90 (2066), so
 * the plan is the 41 years from 2026.
 */
function outlookUser(): User
{
    $user = User::factory()->create();

    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1976-03-01', 'retirement_age' => 65, 'life_expectancy' => 90]);

    return $user;
}

// Projecting

it('projects a flow at its own rate, to the end of the plan, when the outlook says nothing about it', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 1000, 'frequency' => 'monthly', 'annual_growth_rate' => 10]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Outlook')
            ->where('horizon.from', 2026)
            ->where('horizon.to', 2066)
            ->has('expenses.0.series', 41)
            ->where('expenses.0.rate', 10)
            ->where('expenses.0.has_outlook_rate', false)
            ->where('expenses.0.series.0', ['year' => 2026, 'age' => 50, 'base' => 12000, 'unpinned' => 12000, 'amount' => 12000, 'is_pinned' => false, 'is_restart' => false])
            ->where('expenses.0.series.2.amount', 14520)
            ->where('expenses.0.series.40.year', 2066));
});

it('grows an inflation-adjusted flow at the profile\'s inflation, unless the outlook gives it a rate', function () {
    $user = outlookUser();
    $flow = Flow::factory()->create(['user_id' => $user->id, 'amount' => 1000, 'frequency' => 'monthly', 'annual_growth_rate' => 10, 'is_inflation_adjusted' => true]);
    $followed = Outlook::factory()->create(['user_id' => $user->id]);
    $overridden = Outlook::factory()->create(['user_id' => $user->id]);
    OutlookFlow::factory()->create(['outlook_id' => $overridden->id, 'flow_id' => $flow->id, 'annual_growth_rate' => 4]);

    // The profile's 2.5%, not the 10% saved on the flow.
    $this->actingAs($user)->get(route('finance.outlooks.show', $followed))
        ->assertInertia(fn ($page) => $page
            ->where('expenses.0.rate', 2.5)
            ->where('expenses.0.own_is_inflation', true)
            ->where('expenses.0.series.2.amount', 12607.5));

    $this->actingAs($user)->get(route('finance.outlooks.show', $overridden))
        ->assertInertia(fn ($page) => $page
            ->where('expenses.0.rate', 4)
            ->where('expenses.0.own_rate', 2.5));
});

it('grows a flow at the outlook rate in place of its own', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $flow = Flow::factory()->create(['user_id' => $user->id, 'amount' => 1000, 'frequency' => 'monthly', 'annual_growth_rate' => 10]);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $flow->id, 'annual_growth_rate' => -50]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->where('expenses.0.own_rate', 10)
            ->where('expenses.0.rate', -50)
            ->where('expenses.0.has_outlook_rate', true)
            ->where('expenses.0.series.0.amount', 12000)
            ->where('expenses.0.series.1.amount', 6000)
            ->where('expenses.0.series.2.amount', 3000));
});

it('gives a pinned year its own amount and leaves the years around it to the rate', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $flow = Flow::factory()->create(['user_id' => $user->id, 'amount' => 1000, 'frequency' => 'monthly']);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $flow->id, 'overrides' => [2027 => 20000]]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->where('expenses.0.pinned_count', 1)
            ->where('expenses.0.series.1', ['year' => 2027, 'age' => 51, 'base' => 12000, 'unpinned' => 12000, 'amount' => 20000, 'is_pinned' => true, 'is_restart' => false])
            ->where('expenses.0.series.2.amount', 12000)
            ->where('expenses.0.total', 12000 * 40 + 20000));
});

it('carries on from a pinned year at the rate when the rate is started again from it', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $flow = Flow::factory()->create(['user_id' => $user->id, 'amount' => 1000, 'frequency' => 'monthly']);
    // 2029 is pinned and nothing more, so it moves only itself.
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $flow->id, 'annual_growth_rate' => 10, 'overrides' => [2027 => 20000, 2029 => 5000, 2031 => 10000], 'restarts' => [2027, 2031]]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->where('expenses.0.series.0.amount', 12000)
            ->where('expenses.0.series.1', ['year' => 2027, 'age' => 51, 'base' => 13200, 'unpinned' => 13200, 'amount' => 20000, 'is_pinned' => true, 'is_restart' => true])
            ->where('expenses.0.series.2', ['year' => 2028, 'age' => 52, 'base' => 14520, 'unpinned' => 22000, 'amount' => 22000, 'is_pinned' => false, 'is_restart' => false])
            ->where('expenses.0.series.3', ['year' => 2029, 'age' => 53, 'base' => 15972, 'unpinned' => 24200, 'amount' => 5000, 'is_pinned' => true, 'is_restart' => false])
            ->where('expenses.0.series.4.amount', 26620)
            ->where('expenses.0.series.5.amount', 10000)
            ->where('expenses.0.series.6.amount', 11000));
});

it('still stops earned income at retirement after its rate is started again', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $salary = Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 5000, 'frequency' => 'monthly']);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $salary->id, 'overrides' => [2039 => 90000], 'restarts' => [2039]]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->where('income.0.series.14.amount', 90000)
            ->where('income.0.series.15.amount', 0));
});

/**
 * The stop at retirement comes from the flow, and holds under an outlook. A
 * pin is how part-time work after retiring is put back.
 */
it('stops earned income at retirement unless a later year is pinned', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $salary = Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 5000, 'frequency' => 'monthly']);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $salary->id, 'overrides' => [2042 => 18000]]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->where('horizon.retirement_year', 2041)
            ->where('income.0.series.14.amount', 60000)
            ->where('income.0.series.15.amount', 0)
            ->where('income.0.series.16.amount', 18000));
});

it('totals income against expenses for each year and over the whole plan', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    Flow::factory()->income('pension')->create(['user_id' => $user->id, 'amount' => 3000, 'frequency' => 'monthly', 'taxation' => null]);
    $rent = Flow::factory()->create(['user_id' => $user->id, 'amount' => 1000, 'frequency' => 'monthly']);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $rent->id, 'overrides' => [2026 => 30000]]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->where('totals.0', ['year' => 2026, 'age' => 50, 'income' => 36000, 'taxes' => 0, 'take_home' => 36000, 'expenses' => 30000, 'payroll_spending' => 0, 'net' => 6000])
            ->where('totals.1.net', 24000)
            ->where('summary.income', 36000 * 41)
            ->where('summary.net', 24000 * 40 + 6000)
            ->where('net_vs_baseline', -18000));
});

/**
 * $36,000 of pension, single: $19,900 over the deduction, so 10% of $12,400
 * and 12% of the rest. The pension does not grow and the tables do, with
 * inflation, so the same dollars are taxed a little less each year after.
 */
it('takes each year\'s tax off what is left, on tables that move with inflation', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    Flow::factory()->income('pension')->create(['user_id' => $user->id, 'amount' => 3000, 'frequency' => 'monthly']);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 1000, 'frequency' => 'monthly']);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->where('income.0.taxation_label', 'Income tax only')
            ->where('totals.0', ['year' => 2026, 'age' => 50, 'income' => 36000, 'taxes' => 2140, 'take_home' => 33860, 'expenses' => 12000, 'payroll_spending' => 0, 'net' => 21860])
            ->where('totals.1.taxes', fn (float|int $taxes) => $taxes > 0 && $taxes < 2140)
            ->where('summary.taxes', fn (float|int $taxes) => $taxes > 2140));
});

/**
 * The same flat pension as above. With the outlook's inflation at nothing the
 * tables hold still, so its tax is the same $2,140 every year until 65, when
 * the additional deduction for the aged takes it to $1,894; at
 * 2.5% it falls; and a higher rate taxes it less again.
 */
it('raises the tax tables at the outlook\'s inflation rate, not the profile\'s', function () {
    $user = outlookUser();
    Flow::factory()->income('pension')->create(['user_id' => $user->id, 'amount' => 3000, 'frequency' => 'monthly']);
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);

    $taxIn2036 = function (float $inflation) use ($user, $outlook): float {
        $outlook->update(['inflation_rate' => $inflation]);

        return (float) $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))->inertiaProps('totals.10.taxes');
    };

    $outlook->update(['inflation_rate' => 0]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->where('inflation_rate', 0)
            ->where('totals.10.taxes', 2140)
            ->where('totals.14.taxes', 2140)
            ->where('totals.15.taxes', 1894));

    expect($taxIn2036(2.5))->toBeLessThan(2140)
        ->and($taxIn2036(5))->toBeLessThan($taxIn2036(2.5));
});

it('takes paycheck deductions that reach no account off what is left', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $job = Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 5000, 'frequency' => 'monthly', 'annual_growth_rate' => 0]);
    $net = fn (): float => (float) $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))->inertiaProps('totals.0.net');
    $before = $net();

    PaycheckLine::saveFor($job, ['type' => 'life_insurance', 'basis' => 'annual', 'amount' => 1200]);

    expect($before - $net())->toEqualWithDelta(1200, 0.01);
});

it('grows accounts that follow the market at the outlook\'s market return, and the rest at their own', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'market_return_rate' => 3]);
    $follower = Holding::factory()->for($user)->create(['annual_rate' => 9, 'follows_market' => true]);
    $fixed = Holding::factory()->for($user)->create(['annual_rate' => 9]);

    $rates = collect($this->actingAs($user)->get(route('finance.outlooks.show', $outlook))->inertiaProps('assets'))->pluck('rate', 'id');

    expect($rates[$follower->id])->toEqual(3)->and($rates[$fixed->id])->toEqual(9);
});

it('compares an outlook on the glance page at its own market return', function () {
    $user = outlookUser();
    Holding::factory()->for($user)->create(['balance' => 100000, 'follows_market' => true]);
    Flow::factory()->create(['user_id' => $user->id]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'market_return_rate' => 0]);

    $summary = $this->actingAs($user)->get(route('finance.glance.month', ['year' => now()->year + 1, 'month' => 1, 'outlook' => $outlook->id]))->inertiaProps('year_glance.summary');

    expect($summary['compare']['net_worth_end'])->toEqual(100000)
        ->and($summary['net_worth_end'])->toBeGreaterThan(100000);
});

it('will not save a profile carrying an outlook\'s assumptions', function () {
    $user = outlookUser();
    $profile = Profile::for($user);
    $assumed = $profile->under(Outlook::factory()->create(['user_id' => $user->id, 'inflation_rate' => 9]));

    expect($assumed->inflation_rate)->toEqual(9)
        ->and($profile->inflation_rate)->not->toEqual(9)
        ->and(fn () => $assumed->save())->toThrow(LogicException::class);
});

it('taxes a pinned year on the pinned amount', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $salary = Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 1000, 'frequency' => 'monthly']);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $salary->id, 'overrides' => [2026 => 100000]]);

    // $100,000 of W-2 wages: $13,170 of income tax and $7,650 of FICA.
    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page->where('totals.0.taxes', 20820)->where('totals.0.take_home', 79180));
});

it('lists each outlook with its lifetime totals beside the baseline', function () {
    $user = outlookUser();
    $flow = Flow::factory()->income('pension')->create(['user_id' => $user->id, 'amount' => 1000, 'frequency' => 'monthly', 'taxation' => null]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'name' => 'Optimistic']);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $flow->id, 'overrides' => [2030 => 22000]]);
    Outlook::factory()->create(['name' => 'Somebody else\'s']);

    $this->actingAs($user)->get(route('finance.outlooks'))
        ->assertInertia(fn ($page) => $page
            ->component('Outlooks')
            ->where('has_flows', true)
            ->where('baseline.summary.net', 12000 * 41)
            ->has('outlooks', 1)
            ->where('outlooks.0.name', 'Optimistic')
            ->where('outlooks.0.adjusted_count', 1)
            ->where('outlooks.0.net_vs_baseline', 10000)
            ->where('outlooks.0.left_over', ['total' => 502000, 'min' => ['amount' => 12000, 'year' => 2026], 'max' => ['amount' => 22000, 'year' => 2030]])
            ->has('outlooks.0.totals', 41));
});

it('reports a year that runs short as a negative left over', function () {
    $user = outlookUser();
    Flow::factory()->income('pension')->create(['user_id' => $user->id, 'amount' => 1000, 'frequency' => 'monthly']);
    $rent = Flow::factory()->create(['user_id' => $user->id, 'amount' => 500, 'frequency' => 'monthly']);
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $rent->id, 'overrides' => [2040 => 20000]]);

    $this->actingAs($user)->get(route('finance.outlooks'))
        ->assertInertia(fn ($page) => $page
            ->where('outlooks.0.left_over.min', ['amount' => -8000, 'year' => 2040])
            ->where('outlooks.0.left_over.max', ['amount' => 6000, 'year' => 2026]));
});

it('has no left over to report for an outlook with nothing to project', function () {
    $user = outlookUser();
    Outlook::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('finance.outlooks'))
        ->assertInertia(fn ($page) => $page->where('has_flows', false)->where('outlooks.0.left_over', null));
});

// Managing outlooks

it('adds an outlook, with the inflation and market return it assumes, and opens it', function () {
    $user = outlookUser();

    $response = $this->actingAs($user)->post(route('finance.outlooks.store'), ['name' => 'Optimistic', 'description' => 'Raises every year', 'inflation_rate' => 2, 'market_return_rate' => 9.5]);

    $outlook = Outlook::query()->onlyOwnedBy($user)->sole();

    $response->assertRedirect(route('finance.outlooks.show', $outlook));
    expect($outlook->only(['name', 'description', 'inflation_rate', 'market_return_rate']))->toBe(['name' => 'Optimistic', 'description' => 'Raises every year', 'inflation_rate' => 2.0, 'market_return_rate' => 9.5]);
});

it('assumes 2.5% inflation and an 8% market until told otherwise', function () {
    $outlook = new Outlook;

    expect($outlook->only(['inflation_rate', 'market_return_rate']))->toBe(['inflation_rate' => 2.5, 'market_return_rate' => 8.0]);
});

it('refuses an outlook without its rates, or with ones out of range', function (array $rates, string $field) {
    $this->actingAs(outlookUser())->post(route('finance.outlooks.store'), ['name' => 'Odd', ...$rates])->assertSessionHasErrors($field);

    expect(Outlook::query()->count())->toBe(0);
})->with([
    'no inflation' => [['market_return_rate' => 8], 'inflation_rate'],
    'no market return' => [['inflation_rate' => 2.5], 'market_return_rate'],
    'runaway inflation' => [['inflation_rate' => 31, 'market_return_rate' => 8], 'inflation_rate'],
    'an impossible market' => [['inflation_rate' => 2.5, 'market_return_rate' => 51], 'market_return_rate'],
]);

it('refuses an outlook with no name', function () {
    $this->actingAs(outlookUser())->post(route('finance.outlooks.store'), ['name' => ''])->assertSessionHasErrors('name');

    expect(Outlook::query()->count())->toBe(0);
});

it('renames and removes an outlook', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->patch(route('finance.outlooks.update', $outlook), ['name' => 'Cautious', 'description' => null, 'inflation_rate' => 3.5, 'market_return_rate' => 6])->assertSessionHasNoErrors();
    expect($outlook->fresh()->only(['name', 'inflation_rate', 'market_return_rate']))->toBe(['name' => 'Cautious', 'inflation_rate' => 3.5, 'market_return_rate' => 6.0]);

    $this->actingAs($user)->delete(route('finance.outlooks.destroy', $outlook))->assertRedirect(route('finance.outlooks'));
    expect($outlook->fresh())->toBeNull();
});

it('copies an outlook with its rates and pinned years', function () {
    $user = outlookUser();
    $flow = Flow::factory()->create(['user_id' => $user->id]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'name' => 'Optimistic']);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $flow->id, 'annual_growth_rate' => 4, 'overrides' => [2030 => 500], 'restarts' => [2030]]);

    $this->actingAs($user)->post(route('finance.outlooks.duplicate', $outlook));

    $copy = Outlook::query()->where('name', 'Optimistic copy')->sole();

    expect($copy->user_id)->toBe($user->id)
        ->and($copy->outlookFlows->sole()->only(['flow_id', 'annual_growth_rate', 'overrides', 'restarts']))
        ->toBe(['flow_id' => $flow->id, 'annual_growth_rate' => 4.0, 'overrides' => [2030 => 500], 'restarts' => [2030]]);
});

it('hides another user\'s outlook behind a 404', function (string $method, string $route, array $payload) {
    $outlook = Outlook::factory()->create();

    $this->actingAs(outlookUser())->{$method}(route($route, $outlook), $payload)->assertNotFound();

    expect($outlook->fresh())->not->toBeNull()
        ->and(Outlook::query()->count())->toBe(1);
})->with([
    'show' => ['get', 'finance.outlooks.show', []],
    'update' => ['patch', 'finance.outlooks.update', ['name' => 'Mine now']],
    'duplicate' => ['post', 'finance.outlooks.duplicate', []],
    'destroy' => ['delete', 'finance.outlooks.destroy', []],
    'rates' => ['put', 'finance.outlooks.rates.update', ['direction' => 'income', 'annual_growth_rate' => 3]],
]);

// Adjusting a flow

it('saves a rate and pinned years for one flow', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $flow = Flow::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->put(route('finance.outlooks.flows.update', [$outlook, $flow]), ['annual_growth_rate' => 3.5, 'overrides' => [2031 => 900.5, 2028 => 400]])
        ->assertSessionHasNoErrors();

    expect($outlook->outlookFlows()->sole()->only(['flow_id', 'annual_growth_rate', 'overrides']))
        ->toBe(['flow_id' => $flow->id, 'annual_growth_rate' => 3.5, 'overrides' => [2028 => 400, 2031 => 900.5]]);
});

it('saves the pinned years the rate starts again from', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $flow = Flow::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->put(route('finance.outlooks.flows.update', [$outlook, $flow]), ['annual_growth_rate' => null, 'overrides' => [2028 => 400, 2031 => 900], 'restarts' => [2031]])
        ->assertSessionHasNoErrors();

    expect($outlook->outlookFlows()->sole()->restarts)->toBe([2031]);

    // Written whole: leaving them out is saying there are none.
    $this->actingAs($user)->put(route('finance.outlooks.flows.update', [$outlook, $flow]), ['annual_growth_rate' => null, 'overrides' => [2028 => 400, 2031 => 900]]);

    expect($outlook->outlookFlows()->sole()->restarts)->toBeNull();
});

it('replaces what was saved for the flow rather than adding to it', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $flow = Flow::factory()->create(['user_id' => $user->id]);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $flow->id, 'annual_growth_rate' => 4, 'overrides' => [2030 => 500]]);

    $this->actingAs($user)->put(route('finance.outlooks.flows.update', [$outlook, $flow]), ['annual_growth_rate' => null, 'overrides' => [2032 => 700]]);

    expect($outlook->outlookFlows()->sole()->only(['annual_growth_rate', 'overrides']))->toBe(['annual_growth_rate' => null, 'overrides' => [2032 => 700]]);
});

it('forgets a flow handed back its own rate with no pinned years', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $flow = Flow::factory()->create(['user_id' => $user->id]);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $flow->id, 'annual_growth_rate' => 4]);

    $this->actingAs($user)->put(route('finance.outlooks.flows.update', [$outlook, $flow]), ['annual_growth_rate' => null, 'overrides' => []])
        ->assertSessionHasNoErrors();

    expect(OutlookFlow::query()->count())->toBe(0);
});

it('refuses settings that could not be projected', function (array $payload, string $field) {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $flow = Flow::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->put(route('finance.outlooks.flows.update', [$outlook, $flow]), $payload)->assertSessionHasErrors($field);

    expect(OutlookFlow::query()->count())->toBe(0);
})->with([
    'a rate off the scale' => [['annual_growth_rate' => 80, 'overrides' => []], 'annual_growth_rate'],
    'a negative amount' => [['annual_growth_rate' => null, 'overrides' => [2030 => -1]], 'overrides.2030'],
    'a year already gone' => [['annual_growth_rate' => null, 'overrides' => [2025 => 100]], 'overrides'],
    'a key that is not a year' => [['annual_growth_rate' => null, 'overrides' => ['soon' => 100]], 'overrides'],
    'the rate started again from a year not set by hand' => [['annual_growth_rate' => null, 'overrides' => [2030 => 100], 'restarts' => [2031]], 'restarts'],
]);

it('will not adjust a flow or an outlook that belongs to someone else', function () {
    $user = outlookUser();
    $mine = Outlook::factory()->create(['user_id' => $user->id]);
    $theirs = Outlook::factory()->create();
    $payload = ['annual_growth_rate' => 5, 'overrides' => []];

    $this->actingAs($user)->put(route('finance.outlooks.flows.update', [$mine, Flow::factory()->create()]), $payload)->assertNotFound();
    $this->actingAs($user)->put(route('finance.outlooks.flows.update', [$theirs, Flow::factory()->create(['user_id' => $user->id])]), $payload)->assertNotFound();

    expect(OutlookFlow::query()->count())->toBe(0);
});

it('sets one rate across every income, leaving expenses and pinned years alone', function () {
    $user = outlookUser();
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $salary = Flow::factory()->income()->create(['user_id' => $user->id]);
    $pension = Flow::factory()->income('pension')->create(['user_id' => $user->id]);
    Flow::factory()->create(['user_id' => $user->id]);
    Flow::factory()->income()->create();
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $salary->id, 'annual_growth_rate' => 1, 'overrides' => [2030 => 500]]);

    $this->actingAs($user)->put(route('finance.outlooks.rates.update', $outlook), ['direction' => 'income', 'annual_growth_rate' => 4])
        ->assertSessionHasNoErrors();

    expect($outlook->outlookFlows()->orderBy('flow_id')->get()->map->only(['flow_id', 'annual_growth_rate', 'overrides'])->all())->toBe([
        ['flow_id' => $salary->id, 'annual_growth_rate' => 4.0, 'overrides' => [2030 => 500]],
        ['flow_id' => $pension->id, 'annual_growth_rate' => 4.0, 'overrides' => null],
    ]);
});

it('takes an outlook\'s settings with a flow when the flow is removed', function () {
    $user = outlookUser();
    $flow = Flow::factory()->create(['user_id' => $user->id]);
    OutlookFlow::factory()->create(['outlook_id' => Outlook::factory()->create(['user_id' => $user->id])->id, 'flow_id' => $flow->id, 'annual_growth_rate' => 4]);

    $this->actingAs($user)->delete(route('finance.flows.destroy', $flow));

    expect(OutlookFlow::query()->count())->toBe(0)
        ->and(Outlook::query()->count())->toBe(1);
});
