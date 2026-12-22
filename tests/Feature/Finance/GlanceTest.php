<?php

use Illuminate\Support\Carbon;
use App\Models\Finance\Actual;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookHolding;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\Finance\TaxPayment;
use App\Models\Finance\Transfer;
use App\Models\User;
use App\Services\Finance\FleetLedger;

beforeEach(fn () => test()->travelTo('2026-10-15 09:00:00'));

/**
 * @return list<array{on: string|null, amount: float}>
 */
function landings(array $attributes, string $month = '2026-10'): array
{
    return Flow::factory()->make(['amount' => 100, 'annual_growth_rate' => 0, ...$attributes])->occurrencesIn(Carbon::parse("{$month}-01"));
}

// When a flow lands

it('lands each flow on the days its schedule gives, and spreads what has no day', function (array $attributes, array $expected) {
    expect(landings($attributes))->toEqual($expected);
})->with([
    'monthly on its day' => [['frequency' => 'monthly', 'schedule' => ['day' => 31]], [['on' => '2026-10-31', 'amount' => 100.0]]],
    'monthly with no day' => [['frequency' => 'monthly', 'schedule' => null], [['on' => null, 'amount' => 100.0]]],
    'semimonthly on both days' => [['frequency' => 'semimonthly', 'schedule' => ['days' => [1, 15]]], [['on' => '2026-10-01', 'amount' => 100.0], ['on' => '2026-10-15', 'amount' => 100.0]]],
    'weekly on each Friday' => [['frequency' => 'weekly', 'schedule' => ['weekday' => 5]], [
        ['on' => '2026-10-02', 'amount' => 100.0], ['on' => '2026-10-09', 'amount' => 100.0], ['on' => '2026-10-16', 'amount' => 100.0], ['on' => '2026-10-23', 'amount' => 100.0], ['on' => '2026-10-30', 'amount' => 100.0],
    ]],
    'biweekly from its payday' => [['frequency' => 'biweekly', 'schedule' => ['weekday' => 5, 'payday' => '2026-12-11']], [['on' => '2026-10-02', 'amount' => 100.0], ['on' => '2026-10-16', 'amount' => 100.0], ['on' => '2026-10-30', 'amount' => 100.0]]],
    'biweekly with no payday' => [['frequency' => 'biweekly', 'schedule' => ['weekday' => 5]], [['on' => null, 'amount' => 100 * 26 / 12]]],
    'annual in its month, on its day' => [['frequency' => 'annual', 'schedule' => ['month' => 10, 'day' => 20]], [['on' => '2026-10-20', 'amount' => 100.0]]],
    'annual in another month' => [['frequency' => 'annual', 'schedule' => ['month' => 4]], []],
    'annual with no month, a twelfth' => [['frequency' => 'annual', 'schedule' => null], [['on' => null, 'amount' => 100 / 12]]],
    'quarterly expense in one of its months, spread' => [['frequency' => 'quarterly', 'schedule' => ['months' => [1, 4, 7, 10]]], [['on' => null, 'amount' => 100.0]]],
    'quarterly income on its month\'s last day' => [['direction' => 'income', 'category' => 'contract', 'frequency' => 'quarterly', 'schedule' => ['months' => [1, 4, 7, 10]]], [['on' => '2026-10-31', 'amount' => 100.0]]],
    'annual income with no day, on its month\'s last day' => [['direction' => 'income', 'category' => 'contract', 'frequency' => 'annual', 'schedule' => ['month' => 10]], [['on' => '2026-10-31', 'amount' => 100.0]]],
    'quarterly out of its months' => [['frequency' => 'quarterly', 'schedule' => ['months' => [3, 6, 9, 12]]], []],
    'one-time on its date' => [['frequency' => 'once', 'starts_on' => '2026-10-07'], [['on' => '2026-10-07', 'amount' => 100.0]]],
    'weekly, only from its start' => [['frequency' => 'weekly', 'schedule' => ['weekday' => 5], 'starts_on' => '2026-10-20'], [['on' => '2026-10-23', 'amount' => 100.0], ['on' => '2026-10-30', 'amount' => 100.0]]],
]);

it('grows a later year\'s landings and stops earned income at retirement', function () {
    $salary = Flow::factory()->income()->make(['amount' => 1000, 'frequency' => 'monthly', 'schedule' => ['day' => 1], 'annual_growth_rate' => 10]);

    [$landing] = $salary->occurrencesIn(Carbon::parse('2028-03-01'));

    expect($landing['on'])->toBe('2028-03-01')
        ->and($landing['amount'])->toEqualWithDelta(1210, 0.001)
        ->and($salary->occurrencesIn(Carbon::parse('2030-03-01'), retirementYear: 2030))->toBe([]);
});

it('saves a biweekly payday and takes its weekday from it', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), [
        'direction' => 'income', 'category' => 'salary', 'name' => 'Pay', 'amount' => 2000, 'frequency' => 'biweekly',
        'annual_growth_rate' => 0, 'taxation' => 'w2', 'taxed_portion' => 100, 'is_essential' => false,
        'schedule' => ['weekday' => 1, 'payday' => '2026-12-11'],
    ])->assertSessionHasNoErrors();

    expect(Flow::query()->sole()->schedule)->toBe(['weekday' => 5, 'payday' => '2026-12-11']);
});

// Balance updates

it('keeps each quick balance update with every account\'s balance and the net worth projected from it', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Checking', 'balance' => 1000, 'annual_rate' => 0]);
    $card = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'name' => 'Card', 'balance' => 300, 'annual_rate' => 0]);

    $this->actingAs($user)->post(route('finance.balance-updates.store'), ['balances' => [['id' => $checking->id, 'balance' => 2500]]])
        ->assertSessionHas('success', '1 balance updated.');

    $update = BalanceUpdate::query()->onlyOwnedBy($user)->sole();

    expect($update)->assets->toEqual(2500)->liabilities->toEqual(300)->net_worth->toEqual(2200)
        ->and($update->projection)->toHaveCount(24)
        ->and(array_key_first($update->projection))->toBe('2026-10')
        ->and($update->projection['2026-10'])->toEqual(2200)
        ->and($update->lines()->orderBy('id')->get()->map->only(['holding_id', 'name', 'balance', 'is_changed'])->all())->toEqual([
            ['holding_id' => $checking->id, 'name' => 'Checking', 'balance' => 2500.0, 'is_changed' => true],
            ['holding_id' => $card->id, 'name' => 'Card', 'balance' => 300.0, 'is_changed' => false],
        ]);
});

it('records a month gone by at its end, as it stood then, leaving today\'s balances alone', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Checking', 'balance' => 1000, 'annual_rate' => 0]);
    $card = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'name' => 'Card', 'balance' => 300, 'annual_rate' => 0]);
    $earlier = BalanceUpdate::factory()->for($user)->at('2026-07-10 09:00:00', 500)->create(['projection' => ['2026-07' => 500, '2026-08' => 550]]);
    $earlier->lines()->create(['holding_id' => $card->id, 'name' => 'Card', 'side' => 'liability', 'balance' => 450]);

    $this->actingAs($user)->post(route('finance.balance-updates.store'), ['month' => '2026-08', 'balances' => [['id' => $checking->id, 'balance' => 2500]]])
        ->assertSessionHas('success', '1 balance updated.');

    $update = BalanceUpdate::query()->onlyOwnedBy($user)->latest('id')->first();

    expect($update->taken_at->utc()->toDateTimeString())->toBe('2026-09-01 04:59:59')
        ->and($update)->assets->toEqual(2500)->liabilities->toEqual(450)->net_worth->toEqual(2050)
        ->and($update->projection)->toEqual($earlier->projection)
        ->and($update->lines()->orderBy('id')->get()->map->only(['holding_id', 'balance', 'is_changed'])->all())->toEqual([
            ['holding_id' => $checking->id, 'balance' => 2500.0, 'is_changed' => true],
            ['holding_id' => $card->id, 'balance' => 450.0, 'is_changed' => false],
        ])
        ->and($checking->fresh()->balance)->toEqual(1000);
});

it('refuses a balance update for a month still to come', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'balance' => 1000]);

    $this->actingAs($user)->post(route('finance.balance-updates.store'), ['month' => '2026-11', 'balances' => [['id' => $checking->id, 'balance' => 2500]]])
        ->assertSessionHasErrors('month');

    expect(BalanceUpdate::query()->onlyOwnedBy($user)->exists())->toBeFalse()
        ->and($checking->fresh()->balance)->toEqual(1000);
});

it('starts a month gone by\'s balance update from the balances recorded by its end', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'balance' => 1000]);
    $savings = Holding::factory()->ofType('savings')->create(['user_id' => $user->id, 'balance' => 4000]);
    BalanceUpdate::factory()->for($user)->at('2026-08-20 09:00:00', 700)->create()
        ->lines()->create(['holding_id' => $checking->id, 'name' => 'Checking', 'side' => 'asset', 'balance' => 700]);
    BalanceUpdate::factory()->for($user)->at('2026-09-05 09:00:00', 900)->create()
        ->lines()->create(['holding_id' => $checking->id, 'name' => 'Checking', 'side' => 'asset', 'balance' => 900]);

    $balanceOf = fn (array $page, Holding $holding): float => collect($page['balance_sides'][0]['groups'])->flatten(1)->firstWhere('id', $holding->id)['balance'];

    $august = monthPage($user, 2026, 8);
    $october = monthPage($user);

    expect($balanceOf($august, $checking))->toEqual(700)
        ->and($balanceOf($august, $savings))->toEqual(4000)
        ->and($balanceOf($october, $checking))->toEqual(1000);
});

it('walks the ledger from a month partway through the first year, month by month', function () {
    $holding = Holding::factory()->ofType('cash')->make(['id' => 1, 'balance' => 1000, 'annual_rate' => 0, 'monthly_contribution' => 100]);

    $run = app(FleetLedger::class)->run(collect([$holding]), [2026, 2027], fromMonth: 11);

    expect(array_keys($run['months']))->toBe(['2026-11', '2026-12', ...array_map(fn (int $month): string => sprintf('2027-%02d', $month), range(1, 12))])
        ->and($run['months']['2026-11']['net_worth'])->toEqual(1100)
        ->and($run['totals'][0]['net_worth'])->toEqual(1200);
});

it('measures the overview\'s net worth from the last balance update before this month', function () {
    $user = User::factory()->create();
    Holding::factory()->ofType('cash')->create(['user_id' => $user->id, 'balance' => 5000, 'annual_rate' => 0]);
    BalanceUpdate::factory()->for($user)->at('2026-09-20 10:00:00', 4000)->create();
    BalanceUpdate::factory()->for($user)->at('2026-10-02 10:00:00', 4800)->create();

    $this->actingAs($user)->get(route('finance.overview'))
        ->assertInertia(fn ($page) => $page->where('last_update', ['taken_on' => '2026-09-20', 'net_worth' => 4000, 'change' => 1000]));
});

// Year at a glance

it('opens on this year', function () {
    $this->actingAs(User::factory()->create())->get(route('finance.glance'))->assertRedirect(route('finance.glance.month', ['year' => 2026, 'month' => 10]));
});

it('counts each month\'s income and expenses when they land, beside what was recorded', function () {
    $user = User::factory()->create();
    $salary = Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 3000, 'frequency' => 'monthly', 'taxation' => null]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Insurance', 'amount' => 1200, 'frequency' => 'annual', 'schedule' => ['month' => 3, 'day' => 1]]);
    Actual::query()->create(['user_id' => $user->id, 'flow_id' => $salary->id, 'month' => '2026-09-01', 'amount' => 3100]);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Glance')
            ->has('year_glance.months', 12)
            ->where('year_glance.months.1.expenses', 0)
            ->where('year_glance.months.2.expenses', 1200)
            ->where('year_glance.months.8.income', 3000)
            ->where('year_glance.months.8.actual_income', 3100)
            // Nothing recorded against an expense that month.
            ->where('year_glance.months.8.actual_expenses', null)
            ->where('year_glance.summary.actual_expenses', null)
            ->where('year_glance.months.9.actual_income', null)
            ->where('year_glance.summary.income', 36000)
            ->where('year_glance.summary.expenses', 1200)
            ->where('year_glance.summary.actual_income', 3100)
            ->where('year_glance.summary.taxes', 0)
            ->where('year_glance.summary.net', 34800));
});

it('counts the lines each finished month landed with no actual recorded', function () {
    $user = User::factory()->create();
    $salary = Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 3000, 'frequency' => 'monthly', 'taxation' => null]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Insurance', 'amount' => 1200, 'frequency' => 'annual', 'schedule' => ['month' => 3, 'day' => 1]]);
    Actual::query()->create(['user_id' => $user->id, 'flow_id' => $salary->id, 'month' => '2026-09-01', 'amount' => 3100]);

    $months = collect(test()->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))->inertiaProps()['year_glance']['months'])
        ->pluck('unrecorded', 'month');

    expect($months['2026-03'])->toBe(2)
        ->and($months['2026-08'])->toBe(1)
        ->and($months['2026-09'])->toBe(0)
        // Still under way, and still to come.
        ->and($months['2026-10'])->toBeNull()
        ->and($months['2026-11'])->toBeNull();
});

it('draws net worth from each month\'s last balance update, against the projection kept before the year', function () {
    $user = User::factory()->create();
    Holding::factory()->ofType('cash')->create(['user_id' => $user->id, 'balance' => 10000, 'annual_rate' => 0, 'monthly_contribution' => 500]);
    BalanceUpdate::factory()->for($user)->at('2025-12-20 10:00:00', 5000)->create(['projection' => ['2025-12' => 5000, '2026-01' => 5500, '2026-09' => 9500]]);
    BalanceUpdate::factory()->for($user)->at('2026-09-02 10:00:00', 9000)->create();
    BalanceUpdate::factory()->for($user)->at('2026-09-28 10:00:00', 9600)->create();

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))
        ->assertInertia(fn ($page) => $page
            ->where('year_glance.baseline.taken_on', '2025-12-20')
            ->where('year_glance.months.0.net_worth_planned', 5500)
            ->where('year_glance.months.8.net_worth', 9600)
            ->where('year_glance.months.8.net_worth_planned', 9500)
            ->where('year_glance.months.8.net_worth_projected', null)
            // This month on, the ledger from today's 10,000 and 500 a month.
            ->where('year_glance.months.9.net_worth_projected', 10500)
            ->where('year_glance.months.11.net_worth_projected', 11500)
            ->where('year_glance.summary.net_worth_start', 5000)
            ->where('year_glance.summary.net_worth_end', 11500)
            ->where('year_glance.summary.net_worth_now', 10000));
});

it('lays an outlook beside the plan, and ignores another user\'s', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1976-03-01', 'retirement_age' => 65, 'life_expectancy' => 90]);
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'balance' => 10000, 'annual_rate' => 0, 'monthly_contribution' => 0]);
    Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 1000, 'taxation' => null]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'name' => 'Saving more']);
    OutlookHolding::query()->create(['outlook_id' => $outlook->id, 'holding_id' => $checking->id, 'monthly_contribution' => 1000]);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10, 'outlook' => $outlook->id]))
        ->assertInertia(fn ($page) => $page
            ->where('year_glance.compare', ['id' => $outlook->id, 'name' => 'Saving more'])
            ->where('year_glance.months.0.compare_income', 1000)
            ->where('year_glance.months.11.net_worth_compare', 13000)
            ->where('year_glance.months.11.net_worth_projected', 10000));

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10, 'outlook' => Outlook::factory()->create()->id]))
        ->assertInertia(fn ($page) => $page->where('year_glance.compare', null)->where('year_glance.months.0.compare_income', null));
});

it('opens a year on this month in this year, January in another, keeping the outlook compared', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('finance.glance.year', 2026))->assertRedirect(route('finance.glance.month', ['year' => 2026, 'month' => 10]));
    $this->actingAs($user)->get(route('finance.glance.year', ['year' => 2027, 'outlook' => 5]))->assertRedirect(route('finance.glance.month', ['year' => 2027, 'month' => 1, 'outlook' => 5]));
});

it('reloads only the month when a month tab is chosen', function () {
    $user = User::factory()->create();
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Insurance', 'amount' => 1200, 'frequency' => 'annual', 'schedule' => ['month' => 3, 'day' => 1]]);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 3]))
        ->assertInertia(fn ($page) => $page
            ->where('year_glance.year', 2026)
            ->where('month_glance.month', '2026-03')
            ->reloadOnly('month_glance', fn ($reload) => $reload
                ->missing('year_glance')
                ->where('month_glance.totals.planned_expenses', 1200)));
});

it('refuses a year out of range', function () {
    $this->actingAs(User::factory()->create())->get(route('finance.glance.year', 1200))->assertNotFound();
});

// Income & expenses looks forward

it('leaves past one-time amounts and ended flows off income & expenses', function () {
    $user = User::factory()->create();
    Flow::factory()->income()->create(['user_id' => $user->id, 'name' => 'Old bonus', 'frequency' => 'once', 'starts_on' => '2026-03-10']);
    Flow::factory()->income()->create(['user_id' => $user->id, 'name' => 'Next bonus', 'frequency' => 'once', 'starts_on' => '2026-12-10']);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Gym', 'ends_on' => '2026-08-31']);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Netflix']);

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            ->where('income', fn ($income) => collect($income)->pluck('name')->all() === ['Next bonus'])
            ->where('expenses', fn ($expenses) => collect($expenses)->pluck('name')->all() === ['Netflix']));
});

// Month at a glance

/**
 * @return array<string, mixed>
 */
function monthPage(User $user, int $year = 2026, int $month = 10): array
{
    return test()->actingAs($user)->get(route('finance.glance.month', ['year' => $year, 'month' => $month]))->assertOk()->inertiaProps()['month_glance'];
}

it('removes a one-off from the month along with what was recorded against it', function () {
    $user = User::factory()->create();
    $bonus = Flow::factory()->income()->create(['user_id' => $user->id, 'name' => 'Bonus', 'amount' => 500, 'frequency' => 'once', 'starts_on' => '2026-10-03', 'taxation' => null]);
    Actual::query()->create(['user_id' => $user->id, 'flow_id' => $bonus->id, 'month' => '2026-10-01', 'amount' => 480]);

    $this->actingAs($user)->delete(route('finance.flows.destroy', $bonus))->assertRedirect();

    expect(monthPage($user)['income'])->toBe([])
        ->and(Actual::query()->count())->toBe(0);
});

/**
 * @return array<string, mixed>
 */
function oneOffPayload(array $overrides = []): array
{
    return [
        'direction' => 'expense', 'category' => 'subscriptions', 'name' => 'Car repair', 'amount' => 640,
        'frequency' => 'once', 'annual_growth_rate' => 0, 'taxed_portion' => 100, 'is_essential' => true,
        'starts_on' => '2026-10-12', 'record_actual' => true, ...$overrides,
    ];
}

it('records a one-off added from the month as what the month actually came to', function (array $overrides, string $month) {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), oneOffPayload($overrides))->assertSessionHasNoErrors();

    $actual = Actual::query()->sole();

    expect($actual->amount)->toEqual(640)
        ->and($actual->month->format('Y-m'))->toBe($month);
})->with([
    'an expense this month' => [[], '2026-10'],
    'an income this month' => [['direction' => 'income', 'category' => 'contract', 'name' => 'Gig'], '2026-10'],
    'one dated in a past month' => [['starts_on' => '2026-08-20'], '2026-08'],
]);

it('leaves a one-off unrecorded when it is still to come or added from elsewhere', function (array $overrides) {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), oneOffPayload($overrides))->assertSessionHasNoErrors();

    expect(Flow::query()->count())->toBe(1)
        ->and(Actual::query()->count())->toBe(0);
})->with([
    'dated in a month to come' => [['starts_on' => '2026-11-02']],
    'added without asking' => [['record_actual' => false]],
    'not one-time' => [['frequency' => 'monthly']],
]);

it('leaves an unplanned income out of what was planned and counts it as what came in', function () {
    $user = User::factory()->create();
    Flow::factory()->income()->create(['user_id' => $user->id, 'name' => 'Salary', 'amount' => 3000, 'frequency' => 'monthly', 'taxation' => null]);
    Flow::factory()->income()->create(['user_id' => $user->id, 'name' => 'Windfall', 'amount' => 800, 'frequency' => 'once', 'starts_on' => '2026-10-04', 'taxation' => null, 'is_unplanned' => true]);

    $month = monthPage($user);
    $windfall = collect($month['income'])->firstWhere('name', 'Windfall');
    $year = collect(test()->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))->inertiaProps()['year_glance']['months'])->firstWhere('month', '2026-10');

    expect($windfall)->toMatchArray(['planned' => 0.0, 'landed' => 800.0, 'is_unplanned' => true])
        ->and($month['totals']['planned_income'])->toEqual(3000)
        ->and($year['income'])->toEqual(3000);
});

it('records an unplanned income as what its month came to, keeping a figure already there', function () {
    $user = User::factory()->create();
    $payload = oneOffPayload(['direction' => 'income', 'category' => 'contract', 'name' => 'Windfall', 'record_actual' => false, 'is_unplanned' => true]);

    $this->actingAs($user)->post(route('finance.flows.store'), $payload)->assertSessionHasNoErrors();
    $windfall = Flow::query()->sole();
    Actual::record($windfall, Carbon::parse('2026-10-01'), 600);

    $this->actingAs($user)->put(route('finance.flows.update', $windfall), $payload)->assertSessionHasNoErrors();

    expect($windfall->fresh()->is_unplanned)->toBeTrue()
        ->and(Actual::query()->sole()->amount)->toEqual(600);
});

it('keeps unplanned only on a one-time income', function (array $overrides) {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), oneOffPayload(['is_unplanned' => true, 'record_actual' => false, ...$overrides]))->assertSessionHasNoErrors();

    expect(Flow::query()->sole()->is_unplanned)->toBeFalse();
})->with([
    'an expense' => [[]],
    'a monthly income' => [['direction' => 'income', 'category' => 'contract', 'frequency' => 'monthly']],
]);

it('puts each amount on its day in the calendar and spreads the rest', function () {
    $user = User::factory()->create();
    Flow::factory()->income()->create(['user_id' => $user->id, 'name' => 'Pay', 'amount' => 2000, 'frequency' => 'semimonthly', 'schedule' => ['days' => [1, 15]], 'taxation' => null]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Groceries', 'amount' => 620, 'frequency' => 'monthly', 'schedule' => null]);

    $page = monthPage($user);
    $days = collect($page['calendar']['days'])->keyBy('date');

    expect($page['calendar']['spread'])->toEqual([['name' => 'Groceries', 'direction' => 'expense', 'amount' => 620.0, 'per_day' => 20.0]])
        ->and($days['2026-10-15']['landings'])->toEqual([['name' => 'Pay', 'direction' => 'income', 'amount' => 2000.0]])
        ->and($days['2026-10-15']['net'])->toEqual(1980)
        ->and($days['2026-10-16']['net'])->toEqual(-20)
        ->and($page['income'][0]['landings'])->toHaveCount(2);
});

it('lists household items together after every other expense, and totals what the household comes to', function () {
    $user = User::factory()->create();
    $household = Flow::factory()->create(['user_id' => $user->id, 'category' => 'household', 'name' => 'Household expenses', 'amount' => 0, 'is_essential' => true]);
    $groceries = Flow::factory()->create(['user_id' => $user->id, 'parent_id' => $household->id, 'category' => 'food', 'name' => 'Groceries', 'amount' => 800, 'frequency' => 'monthly', 'is_essential' => true]);
    Flow::factory()->create(['user_id' => $user->id, 'parent_id' => $household->id, 'category' => 'food', 'name' => 'Dining out', 'amount' => 200, 'frequency' => 'monthly', 'is_essential' => false]);
    Flow::factory()->create(['user_id' => $user->id, 'category' => 'subscriptions', 'name' => 'Streaming', 'amount' => 20, 'frequency' => 'monthly', 'is_essential' => false]);
    Actual::query()->create(['user_id' => $user->id, 'flow_id' => $groceries->id, 'month' => '2026-10-01', 'amount' => 760]);

    $page = monthPage($user);

    expect(collect($page['expenses'])->pluck('name')->all())->toBe(['Streaming', 'Groceries', 'Dining out'])
        ->and(collect($page['expenses'])->pluck('household.id')->all())->toBe([null, $household->id, $household->id])
        ->and($page['totals'])->toMatchArray(['planned_household' => 1000.0, 'actual_household' => 760.0]);
});

it('lists a flotilla\'s loan payments with the month\'s expenses, paid on the loans rather than recorded', function () {
    $user = User::factory()->create();
    $flotilla = Flotilla::factory()->create(['user_id' => $user->id, 'name' => 'Duplex']);
    Holding::factory()->liability()->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'balance' => 100000, 'monthly_contribution' => 900]);

    expect(collect(monthPage($user)['expenses'])->firstWhere('id', "loans-{$flotilla->id}"))
        ->toMatchArray(['name' => 'Duplex loan payments', 'planned' => 900.0, 'is_loan' => true, 'flow' => null]);
});

it('counts a month\'s loan payments as paid once its expenses are being recorded', function () {
    $user = User::factory()->create();
    $flotilla = Flotilla::factory()->create(['user_id' => $user->id, 'name' => 'Duplex']);
    Holding::factory()->liability()->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'balance' => 100000, 'monthly_contribution' => 900]);
    $groceries = Flow::factory()->create(['user_id' => $user->id, 'name' => 'Groceries', 'amount' => 500, 'frequency' => 'monthly']);

    expect(monthPage($user)['totals']['actual_expenses'])->toBeNull()
        ->and(collect(monthPage($user)['expenses'])->firstWhere('id', "loans-{$flotilla->id}"))->toMatchArray(['actual' => null, 'variance' => null]);

    Actual::query()->create(['user_id' => $user->id, 'flow_id' => $groceries->id, 'month' => '2026-10-01', 'amount' => 450]);
    $page = monthPage($user);

    expect($page['totals']['actual_expenses'])->toEqual(1350)
        ->and(collect($page['expenses'])->firstWhere('id', "loans-{$flotilla->id}"))->toMatchArray(['actual' => 900.0, 'variance' => 0.0])
        ->and($page['totals']['tracked'])->toBe(1);
});

it('adds a month\'s loan payments to the year\'s actual expenses only in months with expenses recorded', function () {
    $user = User::factory()->create();
    Holding::factory()->liability()->create(['user_id' => $user->id, 'balance' => 100000, 'monthly_contribution' => 900]);
    $groceries = Flow::factory()->create(['user_id' => $user->id, 'name' => 'Groceries', 'amount' => 500, 'frequency' => 'monthly']);
    Actual::query()->create(['user_id' => $user->id, 'flow_id' => $groceries->id, 'month' => '2026-09-01', 'amount' => 450]);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))
        ->assertInertia(fn ($page) => $page
            ->where('year_glance.months.8.actual_expenses', 1350)
            ->where('year_glance.months.7.actual_expenses', null)
            ->where('year_glance.summary.actual_expenses', 1350));
});

it('puts each loan\'s payment on its payment day, the month\'s last for a day past it, and spreads one with none', function () {
    $user = User::factory()->create();
    $flotilla = Flotilla::factory()->create(['user_id' => $user->id, 'name' => 'Duplex']);
    Holding::factory()->liability()->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'monthly_contribution' => 900, 'payment_day' => 1]);
    Holding::factory()->liability('heloc')->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'monthly_contribution' => 100, 'payment_day' => 31]);
    Holding::factory()->liability('heloc')->create(['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'monthly_contribution' => 50]);

    $page = monthPage($user, 2026, 11);
    $days = collect($page['calendar']['days'])->keyBy('date');

    expect(collect($page['expenses'])->firstWhere('id', "loans-{$flotilla->id}"))->toMatchArray(['planned' => 1050.0, 'spread' => 50.0])
        ->and($days['2026-11-01']['landings'])->toEqual([['name' => 'Duplex loan payments', 'direction' => 'expense', 'amount' => 900.0]])
        ->and($days['2026-11-30']['landings'])->toEqual([['name' => 'Duplex loan payments', 'direction' => 'expense', 'amount' => 100.0]]);
});

it('follows a cash account through the month from its balance', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Checking', 'balance' => 1000, 'annual_rate' => 0]);
    $pay = Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 3000, 'frequency' => 'monthly', 'schedule' => ['day' => 20], 'account_id' => $checking->id]);
    PaycheckLine::factory()->on($pay, 'federal_withholding')->create(['basis' => 'per_paycheck', 'amount' => 600]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 1500, 'frequency' => 'monthly', 'schedule' => ['day' => 5], 'account_id' => $checking->id]);
    Holding::factory()->ofType('savings')->create(['user_id' => $user->id, 'name' => 'Savings', 'balance' => 0]);
    Transfer::factory()->create(['user_id' => $user->id, 'from_holding_id' => $checking->id, 'to_holding_id' => Holding::query()->where('name', 'Savings')->value('id'), 'kind' => 'fixed', 'amount' => 200]);

    [$account] = monthPage($user)['cash']['accounts'];
    $balances = collect($account['series'])->pluck('balance', 'date');

    // Set today (the 15th) at 1,000; the rent on the 5th was already paid.
    expect($account['from'])->toBe('the balance as of Oct 15, 2026')
        ->and($balances['2026-10-04'])->toEqual(2500)
        ->and($balances['2026-10-05'])->toEqual(1000)
        ->and($balances['2026-10-20'])->toEqual(3400)
        ->and($balances['2026-10-31'])->toEqual(3200)
        ->and($account['low'])->toEqual(['date' => '2026-10-05', 'balance' => 1000])
        ->and($account['swing'])->toEqual(2400);
});

it('walks a month gone by from its balance update', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Checking', 'balance' => 9999, 'annual_rate' => 0]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 100, 'frequency' => 'monthly', 'schedule' => ['day' => 10], 'account_id' => $checking->id]);
    $update = BalanceUpdate::factory()->for($user)->at('2026-08-20 10:00:00', 500)->create();
    $update->lines()->create(['holding_id' => $checking->id, 'name' => 'Checking', 'side' => 'asset', 'balance' => 500]);

    [$account] = monthPage($user, 2026, 8)['cash']['accounts'];

    expect($account['from'])->toBe('the balance update of Aug 20, 2026')
        ->and($account['opening'])->toEqual(600)
        ->and($account['closing'])->toEqual(500);
});

it('walks this month from the day its balance was set, not as today\'s', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Checking', 'balance' => 1000, 'balance_on' => '2026-10-05', 'annual_rate' => 0]);
    Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 500, 'frequency' => 'monthly', 'schedule' => ['day' => 10], 'account_id' => $checking->id]);
    // An older update the account's own balance has since replaced.
    $update = BalanceUpdate::factory()->for($user)->at('2026-09-30 23:59:59', 4000)->create();
    $update->lines()->create(['holding_id' => $checking->id, 'name' => 'Checking', 'side' => 'asset', 'balance' => 4000]);

    [$account] = monthPage($user)['cash']['accounts'];
    $balances = collect($account['series'])->pluck('balance', 'date');

    // The pay on the 10th came after the balance was set, so it adds to it.
    expect($account['from'])->toBe('the balance as of Oct 5, 2026')
        ->and($balances['2026-10-05'])->toEqual(1000)
        ->and($balances['2026-10-10'])->toEqual(1500)
        ->and($account['closing'])->toEqual(1500);
});

it('walks this month from the latest balance update when the account\'s balance has no date, and from today with none', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Checking', 'balance' => 1000, 'annual_rate' => 0]);
    $checking->update(['balance_on' => null]);

    [$undated] = monthPage($user)['cash']['accounts'];

    $update = BalanceUpdate::factory()->for($user)->at('2026-09-30 23:59:59', 4000)->create();
    $update->lines()->create(['holding_id' => $checking->id, 'name' => 'Checking', 'side' => 'asset', 'balance' => 4000]);

    [$fromUpdate] = monthPage($user)['cash']['accounts'];

    expect($undated['from'])->toBe('today\'s balance')
        ->and($undated['closing'])->toEqual(1000)
        ->and($fromUpdate['from'])->toBe('the balance update of Sep 30, 2026')
        ->and($fromUpdate['opening'])->toEqual(4000);
});

it('dates a changed balance today unless it is given a day', function () {
    $checking = Holding::factory()->ofType('checking')->create(['balance' => 1000, 'balance_on' => '2026-10-01']);

    $checking->update(['name' => 'Renamed']);
    expect($checking->fresh()->balance_on->toDateString())->toBe('2026-10-01');

    $checking->update(['balance' => 1200]);
    expect($checking->fresh()->balance_on->toDateString())->toBe('2026-10-15');
});

it('dates a balance corrected through the live update on the update\'s day', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'balance' => 1000]);
    $update = BalanceUpdate::factory()->for($user)->at('2026-10-03 09:00:00', 1000)->create();
    $line = $update->lines()->create(['holding_id' => $checking->id, 'name' => 'Checking', 'side' => 'asset', 'balance' => 1000]);

    $this->actingAs($user)->put(route('finance.balance-updates.update', $update), ['lines' => [['id' => $line->id, 'balance' => 900]]])->assertRedirect();

    expect($checking->fresh())->balance->toEqual(900)
        ->and($checking->fresh()->balance_on->toDateString())->toBe('2026-10-03');
});

it('takes a month-end balance update as the month\'s closing balance', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Checking', 'balance' => 9999, 'annual_rate' => 0]);
    $savings = Holding::factory()->ofType('savings')->create(['user_id' => $user->id, 'name' => 'Savings', 'balance' => 0]);
    Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 1000, 'frequency' => 'monthly', 'schedule' => ['day' => 31], 'account_id' => $checking->id]);
    Transfer::factory()->create(['user_id' => $user->id, 'from_holding_id' => $checking->id, 'to_holding_id' => $savings->id, 'kind' => 'fixed', 'amount' => 200]);
    $update = BalanceUpdate::factory()->for($user)->at('2026-08-31 23:59:59', 5000)->create();
    $update->lines()->create(['holding_id' => $checking->id, 'name' => 'Checking', 'side' => 'asset', 'balance' => 5000]);

    [$account] = monthPage($user, 2026, 8)['cash']['accounts'];

    // The pay and the transfer on the 31st are already in the update.
    expect($account['from'])->toBe('the balance update of Aug 31, 2026')
        ->and($account['closing'])->toEqual(5000)
        ->and($account['opening'])->toEqual(4200);
});

it('takes the estimated tax payments out of the account chosen to pay them', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'balance' => 10000, 'annual_rate' => 0]);
    Flow::factory()->income('contract')->create(['user_id' => $user->id, 'amount' => 100000, 'frequency' => 'annual']);
    TaxPayment::factory()->for($user)->create(['quarter' => 3, 'paid_on' => '2026-09-10', 'amount' => 700]);

    $this->actingAs($user)->put(route('finance.glance.settings.update'), ['account_ids' => [$checking->id], 'tax_payment_account_id' => $checking->id])->assertSessionHasNoErrors();

    [$september] = monthPage($user, 2026, 9)['cash']['accounts'];
    $balances = collect($september['series'])->pluck('balance', 'date');

    expect($balances['2026-09-09'] - $balances['2026-09-10'])->toEqual(700);
});

it('follows checking and cash through the month until other accounts are chosen', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id]);
    $cash = Holding::factory()->ofType('cash')->create(['user_id' => $user->id]);
    Holding::factory()->ofType('savings')->create(['user_id' => $user->id]);

    expect(monthPage($user)['cash']['selected'])->toEqualCanonicalizing([$checking->id, $cash->id]);
});

it('saves which accounts the cash chart follows, only the user\'s own assets', function () {
    $user = User::factory()->create();
    $savings = Holding::factory()->ofType('savings')->create(['user_id' => $user->id]);
    $card = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id]);

    $this->actingAs($user)->put(route('finance.glance.settings.update'), ['account_ids' => [$savings->id], 'tax_payment_account_id' => null])->assertSessionHasNoErrors();
    expect(Profile::query()->onlyOwnedBy($user)->sole()->glance_account_ids)->toBe([$savings->id])
        ->and(monthPage($user)['cash']['selected'])->toBe([$savings->id]);

    $this->actingAs($user)->put(route('finance.glance.settings.update'), ['account_ids' => [$card->id, Holding::factory()->create()->id], 'tax_payment_account_id' => $card->id])
        ->assertSessionHasErrors(['account_ids.0', 'account_ids.1', 'tax_payment_account_id']);
});

it('corrects the latest update, and today\'s balances and projection with it', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Checking', 'balance' => 1000, 'annual_rate' => 0]);
    $card = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'name' => 'Card', 'balance' => 300, 'annual_rate' => 0]);
    $this->actingAs($user)->post(route('finance.balance-updates.store'), ['balances' => [['id' => $checking->id, 'balance' => 2500]]]);
    $update = BalanceUpdate::query()->onlyOwnedBy($user)->sole();
    $cardLine = $update->lines()->where('holding_id', $card->id)->sole();

    $this->actingAs(User::factory()->create())->put(route('finance.balance-updates.update', $update), ['lines' => [['id' => $cardLine->id, 'balance' => 400]]])->assertNotFound();
    $this->actingAs($user)->put(route('finance.balance-updates.update', $update), ['lines' => [['id' => $cardLine->id, 'balance' => 400]]])
        ->assertSessionHas('success', '1 figure corrected.');

    expect($update->fresh())->assets->toEqual(2500)->liabilities->toEqual(400)->net_worth->toEqual(2100)
        ->and($update->fresh()->projection['2026-10'])->toEqual(2100)
        ->and($cardLine->fresh())->balance->toEqual(400)->is_changed->toBeTrue()
        ->and($card->fresh()->balance)->toEqual(400)
        ->and(monthPage($user)['balance_updates'][0]['is_live'])->toBeTrue();
});

it('corrects an older update as a record only, leaving today\'s balances alone', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'balance' => 1000]);
    $older = BalanceUpdate::factory()->for($user)->at('2026-10-02 09:00:00', 700)->create(['projection' => ['2026-10' => 700]]);
    $line = $older->lines()->create(['holding_id' => $checking->id, 'name' => 'Checking', 'side' => 'asset', 'balance' => 700]);
    BalanceUpdate::factory()->for($user)->at('2026-10-12 09:00:00', 1000)->create();

    $this->actingAs($user)->put(route('finance.balance-updates.update', $older), ['lines' => [['id' => $line->id, 'balance' => 750]]])->assertRedirect();

    expect($older->fresh())->assets->toEqual(750)->net_worth->toEqual(750)->projection->toBe(['2026-10' => 700])
        ->and($line->fresh()->balance)->toEqual(750)
        ->and($checking->fresh()->balance)->toEqual(1000);
});

it('refuses to correct a line of another update', function () {
    $user = User::factory()->create();
    $update = BalanceUpdate::factory()->for($user)->at('2026-10-02 09:00:00', 700)->create();
    $other = BalanceUpdate::factory()->for($user)->at('2026-10-03 09:00:00', 700)->create();
    $line = $other->lines()->create(['name' => 'Checking', 'side' => 'asset', 'balance' => 700]);

    $this->actingAs($user)->put(route('finance.balance-updates.update', $update), ['lines' => [['id' => $line->id, 'balance' => 1]]])
        ->assertSessionHasErrors('lines.0.id');

    expect($line->fresh()->balance)->toEqual(700);
});

it('lists the month\'s balance updates, the latest in use, and removes one without touching the balances', function () {
    $user = User::factory()->create();
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'balance' => 800]);
    $first = BalanceUpdate::factory()->for($user)->at('2026-10-02 09:00:00', 700)->create();
    $latest = BalanceUpdate::factory()->for($user)->at('2026-10-12 09:00:00', 800)->create();
    BalanceUpdate::factory()->for($user)->at('2026-09-30 09:00:00', 600)->create();

    $updates = monthPage($user)['balance_updates'];

    expect(array_column($updates, 'id'))->toBe([$latest->id, $first->id])
        ->and(array_column($updates, 'is_used'))->toBe([true, false]);

    $this->actingAs(User::factory()->create())->delete(route('finance.balance-updates.destroy', $first))->assertNotFound();
    $this->actingAs($user)->delete(route('finance.balance-updates.destroy', $first))->assertRedirect();

    expect($first->fresh())->toBeNull()
        ->and($checking->fresh()->balance)->toEqual(800);
});
