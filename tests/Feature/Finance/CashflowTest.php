<?php

use App\Models\Finance\Actual;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\User;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * @return array<string, mixed>
 */
function flowPayload(array $overrides = []): array
{
    return [
        'direction' => 'expense',
        'category' => 'subscriptions',
        'name' => 'Netflix',
        'amount' => 22.99,
        'frequency' => 'monthly',
        'hours_per_week' => null,
        'annual_growth_rate' => 0,
        'taxation' => null,
        'taxed_portion' => 100,
        'is_essential' => false,
        'starts_on' => null,
        'ends_on' => null,
        'holding_id' => null,
        ...$overrides,
    ];
}

it('totals the monthly run rate of income against expenses', function () {
    $user = User::factory()->create();
    Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 2000, 'frequency' => 'biweekly']);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 1200, 'frequency' => 'annual']);
    Flow::factory()->income()->create(['amount' => 99999]);

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Cashflow')
            ->has('income', 1)
            ->has('expenses', 1)
            ->where('cashflow.income', 4333.33)
            // $52,000 of W-2 wages, single: $4,060 of income tax on the
            // $35,900 over the deduction, and 7.65% FICA on all of it.
            ->where('cashflow.taxes', 669.83)
            ->where('cashflow.tax_rate', 15.5)
            ->where('cashflow.expenses', 100)
            ->where('cashflow.net', 3563.5));
});

it('takes no tax from income that is not taxed', function () {
    $user = User::factory()->create();
    Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 5000, 'taxation' => null]);

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            ->where('income.0.taxation', null)
            ->where('cashflow.taxes', 0)
            ->where('cashflow.net', 5000));
});

/**
 * $66,500 of pension would be $5,800 of tax, a month's share $483.33. Taxed
 * on half of it, $33,250 is $17,150 over the deduction: $1,810, or $150.83.
 */
it('taxes only the portion of an income that is set to be taxed', function () {
    $user = User::factory()->create();
    $pension = Flow::factory()->income('pension')->create(['user_id' => $user->id, 'amount' => 66500, 'frequency' => 'annual']);

    $this->actingAs($user)->get(route('finance.cashflow'))->assertInertia(fn ($page) => $page->where('cashflow.taxes', 483.33));

    $pension->update(['taxed_portion' => 50]);

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page->where('income.0.taxed_portion', 50)->where('cashflow.taxes', 150.83));
});

it('refuses a taxed portion over the whole of an income', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('finance.flows.store'), flowPayload(['direction' => 'income', 'category' => 'social_security', 'taxation' => 'income_only', 'taxed_portion' => 120]))
        ->assertSessionHasErrors('taxed_portion');
});

it('saves how an income is taxed', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), flowPayload(['direction' => 'income', 'category' => 'business', 'name' => 'S-corp profit', 'taxation' => 'income_only', 'taxed_portion' => 85]))
        ->assertSessionHasNoErrors();

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            ->where('income.0.taxation', 'income_only')
            ->where('income.0.taxed_portion', 85)
            ->where('income.0.taxation_label', 'Income tax only'));
});

it('refuses a tax treatment it does not know, or one on an expense', function (array $overrides) {
    $this->actingAs(User::factory()->create())->post(route('finance.flows.store'), flowPayload($overrides))->assertSessionHasErrors('taxation');

    expect(Flow::query()->count())->toBe(0);
})->with([
    'unknown' => [['direction' => 'income', 'category' => 'salary', 'taxation' => 'offshore']],
    'on an expense' => [['taxation' => 'w2']],
]);

it('saves who earns a wage', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'spouse_birth_date' => '1992-03-01']);

    $this->actingAs($user)->post(route('finance.flows.store'), flowPayload(['direction' => 'income', 'category' => 'salary', 'taxation' => 'w2', 'earner' => 'spouse']))
        ->assertSessionHasNoErrors();

    expect(Flow::query()->onlyOwnedBy($user)->sole()->earner)->toBe('spouse');
});

it('keeps every income that is not a wage or self-employment on the owner', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), flowPayload(['direction' => 'income', 'category' => 'pension', 'taxation' => 'income_only', 'earner' => 'spouse']))
        ->assertSessionHasNoErrors();

    expect(Flow::query()->onlyOwnedBy($user)->sole()->earner)->toBe('self');
});

it('refuses an earner it does not know', function () {
    $this->actingAs(User::factory()->create())->post(route('finance.flows.store'), flowPayload(['direction' => 'income', 'category' => 'salary', 'taxation' => 'w2', 'earner' => 'child']))
        ->assertSessionHasErrors('earner');
});

it('adds a flow', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), flowPayload())->assertSessionHasNoErrors();

    expect(Flow::query()->onlyOwnedBy($user)->sole())->name->toBe('Netflix')->amount->toBe(22.99);
});

it('adds a charitable donation as an expense', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), flowPayload(['category' => 'charity', 'name' => 'Food bank']))->assertSessionHasNoErrors();

    expect(Flow::query()->onlyOwnedBy($user)->sole())->category->toBe('charity')->category_label->toBe('Charitable donations');
});

it('refuses a flow it cannot make sense of', function (array $overrides, string $field) {
    $this->actingAs(User::factory()->create())
        ->post(route('finance.flows.store'), flowPayload($overrides))
        ->assertSessionHasErrors($field);
})->with([
    'an income category on an expense' => [['category' => 'salary'], 'category'],
    'an unknown frequency' => [['frequency' => 'fortnightly'], 'frequency'],
    'an hourly rate with no hours' => [['frequency' => 'hourly'], 'hours_per_week'],
    'an end before its start' => [['starts_on' => '2027-01-01', 'ends_on' => '2026-01-01'], 'ends_on'],
    'a negative amount' => [['amount' => -5], 'amount'],
]);

it('hangs a flow off one of the user\'s own holdings only', function () {
    $user = User::factory()->create();
    $theirs = Holding::factory()->create();

    $this->actingAs($user)
        ->post(route('finance.flows.store'), flowPayload(['holding_id' => $theirs->id]))
        ->assertSessionHasErrors('holding_id');
});

it('will not change or remove another user\'s flow', function (string $method, string $route) {
    $flow = Flow::factory()->create(['name' => 'Theirs']);

    $this->actingAs(User::factory()->create())->{$method}(route($route, $flow), flowPayload())->assertNotFound();

    expect($flow->fresh()->name)->toBe('Theirs');
})->with([
    ['patch', 'finance.flows.update'],
    ['delete', 'finance.flows.destroy'],
]);

// Month at a glance

it('plans each flow in the month at what lands in it', function () {
    $user = User::factory()->create();
    Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 5000]);
    Flow::factory()->create(['user_id' => $user->id, 'category' => 'housing', 'amount' => 2000, 'is_essential' => true]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 500]);
    // Not started yet, so not in this month.
    Flow::factory()->income('pension')->create(['user_id' => $user->id, 'amount' => 900, 'starts_on' => '2040-01-01']);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Glance')
            ->where('month_glance.month', '2026-10')
            ->has('month_glance.income', 1)
            ->where('month_glance.totals.planned_income', 5000)
            ->where('month_glance.totals.planned_expenses', 2500)
            ->where('month_glance.totals.planned_net', 2500));
});

it('lists the month\'s expenses needs first, then wants, the largest of each first', function () {
    $user = User::factory()->create();
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Cinema', 'amount' => 40, 'is_essential' => false]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Insurance', 'amount' => 150, 'is_essential' => true]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Travel', 'amount' => 400, 'is_essential' => false]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Rent', 'amount' => 2000, 'is_essential' => true]);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))
        ->assertInertia(fn ($page) => $page
            ->where('month_glance.expenses.0.name', 'Rent')
            ->where('month_glance.expenses.1.name', 'Insurance')
            ->where('month_glance.expenses.2.name', 'Travel')
            ->where('month_glance.expenses.3.name', 'Cinema'));
});

it('refuses a month that is not one', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('finance.glance.month', ['year' => 2026, 'month' => 13]))
        ->assertNotFound();
});

it('records an actual, overwrites it, and reports the difference', function () {
    $user = User::factory()->create();
    $flow = Flow::factory()->create(['user_id' => $user->id, 'amount' => 400]);

    $this->actingAs($user)->put(route('finance.glance.actual', $flow), ['month' => '2026-10', 'amount' => 999]);
    $this->actingAs($user)->put(route('finance.glance.actual', $flow), ['month' => '2026-10', 'amount' => 450])->assertSessionHasNoErrors();

    expect(Actual::query()->count())->toBe(1);

    // Overspent by 50, and for an expense that is bad news: negative.
    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))
        ->assertInertia(fn ($page) => $page
            ->where('month_glance.expenses.0.actual', 450)
            ->where('month_glance.expenses.0.variance', -50)
            ->where('month_glance.totals.tracked', 1));
});

/**
 * An emptied field is "forget this", which is not the same as a month where
 * the bill really was zero.
 */
it('clears an actual when sent null, and keeps one sent as zero', function () {
    $user = User::factory()->create();
    $flow = Flow::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->put(route('finance.glance.actual', $flow), ['month' => '2026-10', 'amount' => 0]);
    expect(Actual::query()->sole()->amount)->toBe(0.0);

    $this->actingAs($user)->put(route('finance.glance.actual', $flow), ['month' => '2026-10', 'amount' => null]);
    expect(Actual::query()->count())->toBe(0);
});

it('will not record an actual against another user\'s flow', function () {
    $flow = Flow::factory()->create();

    $this->actingAs(User::factory()->create())
        ->put(route('finance.glance.actual', $flow), ['month' => '2026-10', 'amount' => 5])
        ->assertNotFound();

    expect(Actual::query()->count())->toBe(0);
});

/**
 * A pension that starts in 2040 is worth listing and not worth counting: the
 * run rate is what is arriving now.
 */
it('leaves income that has not started out of the monthly run rate', function () {
    $user = User::factory()->create();
    Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 5000]);
    Flow::factory()->income('pension')->create(['user_id' => $user->id, 'amount' => 1400, 'starts_on' => '2040-06-01']);
    Flow::factory()->income('contract')->create(['user_id' => $user->id, 'amount' => 3200, 'frequency' => 'once']);

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            ->has('income', 3)
            ->where('cashflow.income', 5000)
            // Listed by category: the one-time contract, the pension, the salary.
            ->where('income.1.name', fn (string $name) => $name !== '')
            ->where('income.1.category', 'pension')
            ->where('income.1.is_running', false)
            ->where('income.2.is_running', true)
            // What the table totals: only what is running now.
            ->where('income.0.current_monthly_amount', 0)
            ->where('income.1.current_monthly_amount', 0)
            ->where('income.2.current_monthly_amount', 5000));
});

/**
 * Somebody else's flow is not found before the payload is read, so a form's
 * complaints never describe a record that is not the user's.
 */
it('hides another user\'s flow before it reads what was sent', function () {
    $flow = Flow::factory()->create(['name' => 'Theirs']);

    $this->actingAs(User::factory()->create())->patch(route('finance.flows.update', $flow), flowPayload(['name' => '', 'amount' => -1]))
        ->assertNotFound();
});

it('dates a one-time flow today when it is given no date', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), flowPayload(['name' => 'New roof', 'frequency' => 'once', 'amount' => 18000]))
        ->assertSessionHasNoErrors();

    expect(Flow::query()->sole()->starts_on->toDateString())->toBe('2026-10-01');
});

it('saves a flow as inflation-adjusted, keeps it so through an edit that leaves it out, and keeps its own rate', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), flowPayload(['annual_growth_rate' => 3, 'is_inflation_adjusted' => true]))->assertSessionHasNoErrors();
    $flow = Flow::query()->sole();
    expect($flow->only(['annual_growth_rate', 'is_inflation_adjusted']))->toBe(['annual_growth_rate' => 3.0, 'is_inflation_adjusted' => true]);

    $this->actingAs($user)->patch(route('finance.flows.update', $flow), flowPayload(['annual_growth_rate' => 3, 'amount' => 30]))->assertSessionHasNoErrors();
    expect($flow->fresh()->is_inflation_adjusted)->toBeTrue();

    $this->actingAs($user)->patch(route('finance.flows.update', $flow), flowPayload(['annual_growth_rate' => 3, 'is_inflation_adjusted' => false]))->assertSessionHasNoErrors();
    expect($flow->fresh()->only(['annual_growth_rate', 'is_inflation_adjusted']))->toBe(['annual_growth_rate' => 3.0, 'is_inflation_adjusted' => false]);

    $this->actingAs($user)->post(route('finance.flows.store'), flowPayload(['is_inflation_adjusted' => 'sometimes']))->assertSessionHasErrors('is_inflation_adjusted');
});

it('plans a later year\'s month of an inflation-adjusted flow at the profile\'s inflation', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'inflation_rate' => 5]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 1000, 'annual_growth_rate' => 0, 'is_inflation_adjusted' => true]);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2028, 'month' => 10]))
        ->assertInertia(fn ($page) => $page->where('month_glance.totals.planned_expenses', 1102.5));
});

it('plans a month in a later year at the amount the flow has grown to', function () {
    $flow = Flow::factory()->create(['amount' => 1000, 'frequency' => 'monthly', 'annual_growth_rate' => 5]);

    expect($flow->plannedFor(now()))->toEqualWithDelta(1000, 0.01)
        ->and($flow->plannedFor(now()->addYears(2)))->toEqualWithDelta(1102.50, 0.01);
});

// When a flow lands

it('saves when in its period a flow lands, keeping only what its frequency takes', function (string $frequency, array $sent, ?array $stored, ?string $label) {
    $user = User::factory()->create();
    $everything = ['weekday' => 5, 'day' => 15, 'days' => [null, null], 'months' => [3, 6, 9, 12], 'month' => null];

    $this->actingAs($user)->post(route('finance.flows.store'), flowPayload(['direction' => 'income', 'category' => 'salary', 'frequency' => $frequency, 'hours_per_week' => 40, 'schedule' => [...$everything, ...$sent]]))
        ->assertSessionHasNoErrors();

    $flow = Flow::query()->sole();

    expect($flow->schedule)->toBe($stored)
        ->and($flow->props['schedule_label'])->toBe($label);
})->with([
    'weekly, on a day of the week' => ['weekly', [], ['weekday' => 5], 'Fridays'],
    'biweekly' => ['biweekly', ['weekday' => 1], ['weekday' => 1], 'Every other Monday'],
    'semi-monthly, days in order' => ['semimonthly', ['days' => [31, 15]], ['days' => [15, 31]], '15th & 31st'],
    'monthly' => ['monthly', ['day' => 1], ['day' => 1], 'On the 1st'],
    'quarterly' => ['quarterly', ['months' => [10, 1, 4, 7]], ['months' => [1, 4, 7, 10]], 'Jan, Apr, Jul, Oct'],
    'annual, with a day' => ['annual', ['month' => 4, 'day' => 15], ['month' => 4, 'day' => 15], 'Apr 15'],
    'annual, the month only' => ['annual', ['month' => 12, 'day' => null], ['month' => 12], 'In December'],
    'nothing for one-time' => ['once', [], null, null],
    'nothing for hourly' => ['hourly', [], null, null],
    'nothing when nothing is set' => ['weekly', ['weekday' => null], null, null],
]);

it('lands a quarterly flow at the end of each quarter unless told otherwise', function () {
    $this->actingAs(User::factory()->create())->post(route('finance.flows.store'), flowPayload(['frequency' => 'quarterly']))->assertSessionHasNoErrors();

    expect(Flow::query()->sole()->schedule)->toBe(['months' => [3, 6, 9, 12]]);
});

it('refuses a schedule that cannot happen', function (string $frequency, array $schedule, string $field) {
    $this->actingAs(User::factory()->create())->post(route('finance.flows.store'), flowPayload(['frequency' => $frequency, 'schedule' => $schedule]))
        ->assertSessionHasErrors($field);
})->with([
    'an eighth weekday' => ['weekly', ['weekday' => 7], 'schedule.weekday'],
    'a 32nd' => ['monthly', ['day' => 32], 'schedule.day'],
    'the same day twice' => ['semimonthly', ['days' => [15, 15]], 'schedule.days'],
    'three quarters' => ['quarterly', ['months' => [3, 6, 9]], 'schedule.months'],
    'a month twice' => ['quarterly', ['months' => [3, 3, 9, 12]], 'schedule.months'],
    'February 30th' => ['annual', ['month' => 2, 'day' => 30], 'schedule.day'],
]);

it('names how a flow changes each year: static, fixed or following inflation', function (array $attributes, string $mode) {
    expect(Flow::factory()->make($attributes)->growth_mode)->toBe($mode);
})->with([
    'never changes' => [['annual_growth_rate' => 0], 'static'],
    'a known rate' => [['annual_growth_rate' => 3], 'fixed'],
    'a known fall' => [['annual_growth_rate' => -2], 'fixed'],
    'inflation, whatever rate is kept underneath' => [['annual_growth_rate' => 3, 'is_inflation_adjusted' => true], 'inflation'],
]);
