<?php

use App\Models\Finance\Actual;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookFlow;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\User;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * A "Household expenses" flow estimated at $3,000 a month, with whatever
 * items are asked for inside it.
 *
 * @param  array<string, float>  $items  Name => monthly amount.
 */
function household(User $user, array $items = []): Flow
{
    $household = Flow::factory()->create(['user_id' => $user->id, 'category' => 'household', 'name' => 'Household expenses', 'amount' => 3000, 'is_essential' => true]);

    foreach ($items as $name => $amount) {
        Flow::factory()->create(['user_id' => $user->id, 'parent_id' => $household->id, 'category' => 'food', 'name' => $name, 'amount' => $amount]);
    }

    return $household;
}

/**
 * @return array<string, mixed>
 */
function itemPayload(array $overrides = []): array
{
    return ['direction' => 'expense', 'category' => 'food', 'name' => 'Groceries', 'amount' => 800, 'frequency' => 'monthly', 'annual_growth_rate' => 0, 'taxed_portion' => 100, 'is_essential' => true, ...$overrides];
}

// What it comes to

it('stands at its own estimate until it has items, and at their sum once it does', function () {
    $user = User::factory()->create();
    household($user);

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            ->has('expenses', 1)
            ->where('expenses.0.items_count', 0)
            ->where('expenses.0.monthly_amount', 3000)
            ->where('cashflow.expenses', 3000));

    Flow::factory()->create(['user_id' => $user->id, 'parent_id' => Flow::query()->sole()->id, 'category' => 'food', 'amount' => 800]);
    Flow::factory()->create(['user_id' => $user->id, 'parent_id' => Flow::query()->oldest('id')->first()->id, 'category' => 'utilities', 'amount' => 1200, 'frequency' => 'quarterly']);

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            // Still one line: the items are set up on its own page.
            ->has('expenses', 1)
            ->where('expenses.0.items_count', 2)
            ->where('expenses.0.monthly_amount', 1200)
            ->where('cashflow.expenses', 1200));
});

it('leaves an item that has ended out of its row on Income & expenses, as on its own page', function () {
    $user = User::factory()->create();
    $household = household($user, ['Groceries' => 800]);
    $internet = ['user_id' => $user->id, 'parent_id' => $household->id, 'category' => 'utilities', 'name' => 'Internet'];
    $oldPrice = Flow::factory()->create([...$internet, 'amount' => 65, 'ends_on' => '2026-08-14']);
    Flow::factory()->create([...$internet, 'amount' => 70, 'starts_on' => '2026-08-15', 'series_id' => $oldPrice->id]);

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            ->where('expenses.0.monthly_amount', 870)
            ->where('cashflow.expenses', 870));

    $this->actingAs($user)->get(route('finance.household'))
        ->assertInertia(fn ($page) => $page->where('households.0.current_monthly_amount', 870));
});

// Setting it up on its page

it('lists each household expense on its page, item by item, needs first and the largest of each first', function () {
    $user = User::factory()->create();
    $household = household($user, ['Groceries' => 800, 'Water' => 60]);
    Flow::factory()->create(['user_id' => $user->id, 'parent_id' => $household->id, 'category' => 'entertainment', 'name' => 'Takeaway', 'amount' => 150, 'is_essential' => false]);
    Flow::factory()->create(['user_id' => $user->id, 'parent_id' => $household->id, 'category' => 'charity', 'name' => 'Church', 'amount' => 300, 'is_essential' => false]);
    $household->children()->whereIn('name', ['Groceries', 'Water'])->update(['is_essential' => true]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Netflix', 'amount' => 20]);

    $this->actingAs($user)->get(route('finance.household'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Household')
            ->has('households', 1)
            ->where('households.0.name', 'Household expenses')
            ->where('households.0.is_itemised', true)
            ->where('households.0.current_monthly_amount', 1310)
            ->where('households.0.items.0.name', 'Groceries')
            ->where('households.0.items.1.name', 'Water')
            ->where('households.0.items.2.name', 'Church')
            ->where('households.0.items.3.name', 'Takeaway')
            ->missing('households.0.items.0.actual'));
});

it('shows a household expense with no items as its one estimate', function () {
    $user = User::factory()->create();
    household($user);

    $this->actingAs($user)->get(route('finance.household'))
        ->assertInertia(fn ($page) => $page
            ->where('households.0.is_itemised', false)
            ->where('households.0.current_monthly_amount', 3000)
            ->has('households.0.items', 0));
});

it('splits what is left after tax into needs, wants and savings, and by category', function () {
    $user = User::factory()->create();
    $salary = Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 6000]);
    household($user, ['Groceries' => 800])->children()->update(['is_essential' => true]);
    Flow::factory()->create(['user_id' => $user->id, 'category' => 'housing', 'amount' => 1200, 'is_essential' => true]);
    Flow::factory()->create(['user_id' => $user->id, 'category' => 'entertainment', 'amount' => 500, 'is_essential' => false]);
    // Not started yet, so nothing a month today.
    Flow::factory()->create(['user_id' => $user->id, 'category' => 'entertainment', 'amount' => 900, 'is_essential' => false, 'starts_on' => '2040-01-01']);

    $page = $this->actingAs($user)->get(route('finance.household'))->inertiaProps();
    $taxes = $page['base']['taxes'];
    $base = 6000 - $taxes;

    expect($taxes)->toBeGreaterThan(0)
        ->and($page['base']['amount'])->toEqualWithDelta($base, 0.01)
        ->and($page['split'][0])->toMatchArray(['amount' => 2000, 'share' => round(2000 / $base * 100, 1)])
        ->and($page['split'][1])->toMatchArray(['amount' => 500, 'share' => round(500 / $base * 100, 1)])
        ->and($page['split'][2]['amount'])->toEqualWithDelta($base - 2500, 0.01)
        ->and(collect($page['categories'])->sum('value'))->toEqualWithDelta(2500, 0.01);
});

it('takes a rental property off the top, keeping a home\'s costs among the needs', function () {
    $user = User::factory()->create();
    Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 5000, 'taxation' => null]);
    $rental = Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id]);
    $home = Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id]);
    Flow::factory()->income('rental')->create(['user_id' => $user->id, 'holding_id' => $rental->id, 'amount' => 1800, 'taxation' => null]);
    Flow::factory()->create(['user_id' => $user->id, 'holding_id' => $rental->id, 'category' => 'housing', 'amount' => 400, 'is_essential' => true]);
    Flow::factory()->create(['user_id' => $user->id, 'holding_id' => $home->id, 'category' => 'housing', 'amount' => 300, 'is_essential' => true]);

    $this->actingAs($user)->get(route('finance.household'))
        ->assertInertia(fn ($page) => $page
            ->where('base.income', 6800)
            ->where('base.properties', 400)
            ->where('base.amount', 6400)
            ->where('split.0.amount', 300)
            ->where('categories', [['label' => 'Housing', 'value' => 300]]));
});

it('counts a paycheck deduction into an account as saving, and one that is spent as a need', function () {
    $user = User::factory()->create();
    $salary = Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 6000, 'frequency' => 'monthly']);
    PaycheckLine::factory()->on($salary, 'traditional_401k')->create(['basis' => 'per_paycheck', 'amount' => 500]);
    PaycheckLine::factory()->on($salary, 'medical')->create(['basis' => 'per_paycheck', 'amount' => 200]);

    $this->actingAs($user)->get(route('finance.household'))
        ->assertInertia(fn ($page) => $page
            ->where('payroll_savings', 500)
            ->where('split.0.amount', 200)
            ->where('categories', [['label' => 'Paycheck deductions', 'value' => 200]]));
});

it('gives no shares when nothing is left to spend', function () {
    $user = User::factory()->create();
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 500, 'is_essential' => true]);

    $this->actingAs($user)->get(route('finance.household'))
        ->assertInertia(fn ($page) => $page
            ->where('base.amount', 0)
            ->where('split.0.amount', 500)
            ->where('split.0.share', null)
            ->where('split.2.amount', -500));
});

it('lists a household expense\'s items among the month\'s expenses, with their actuals', function () {
    $user = User::factory()->create();
    $household = household($user, ['Groceries' => 800, 'Utilities' => 300]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Netflix', 'amount' => 20]);
    Actual::query()->create(['user_id' => $user->id, 'flow_id' => $household->children->first()->id, 'month' => '2026-10-01', 'amount' => 900]);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))
        ->assertInertia(fn ($page) => $page
            ->has('month_glance.expenses', 3)
            // Household items come after every other expense.
            ->where('month_glance.expenses.0.name', 'Netflix')
            ->where('month_glance.expenses.1.name', 'Groceries')
            ->where('month_glance.expenses.1.variance', -100)
            // Every dollar once: the two items and the subscription.
            ->where('month_glance.totals.planned_expenses', 1120)
            ->where('month_glance.totals.rows', 3));
});

it('adds an item inside a household expense, belonging to nothing else', function () {
    $user = User::factory()->create();
    $household = household($user);

    $this->actingAs($user)->post(route('finance.flows.store'), itemPayload(['parent_id' => $household->id]))->assertSessionHasNoErrors();

    $item = $household->children()->sole();
    expect($item->only(['name', 'category', 'holding_id', 'armada_id']))->toBe(['name' => 'Groceries', 'category' => 'food', 'holding_id' => null, 'armada_id' => null]);
});

it('refuses an item it cannot nest', function (Closure $payload, string $field, string $message) {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), $payload($user))->assertSessionHasErrors([$field => $message]);
})->with([
    'inside a flow that cannot hold items' => [
        fn (User $user) => itemPayload(['parent_id' => Flow::factory()->create(['user_id' => $user->id, 'name' => 'Netflix'])->id]),
        'parent_id', 'Netflix cannot hold items.',
    ],
    'an item that would itself hold items' => [
        fn (User $user) => itemPayload(['parent_id' => household($user)->id, 'category' => 'household']),
        'category', 'An item cannot itself hold items. Pick an ordinary category.',
    ],
    'inside an item' => [
        fn (User $user) => itemPayload(['parent_id' => household($user, ['Groceries' => 800])->children->first()->id]),
        'parent_id', 'The selected parent id is invalid.',
    ],
    'inside another user\'s flow' => [
        fn (User $user) => itemPayload(['parent_id' => household(User::factory()->create())->id]),
        'parent_id', 'The selected parent id is invalid.',
    ],
]);

it('will not recategorise a household expense out from under its items', function () {
    $user = User::factory()->create();
    $household = household($user, ['Groceries' => 800]);

    $this->actingAs($user)->patch(route('finance.flows.update', $household), itemPayload(['category' => 'food', 'name' => 'Household expenses']))
        ->assertSessionHasErrors(['category' => 'Move or remove the items inside this one before changing its category.']);

    expect($household->fresh()->category)->toBe('household');
});

it('removes the items along with the household expense they are in', function () {
    $user = User::factory()->create();
    $household = household($user, ['Groceries' => 800]);

    $this->actingAs($user)->delete(route('finance.flows.destroy', $household))->assertRedirect();

    expect(Flow::query()->count())->toBe(0);
});

// Projecting

it('projects a household expense as one group that opens onto its items', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1976-03-01', 'retirement_age' => 65, 'life_expectancy' => 90]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    household($user, ['Groceries' => 800, 'Utilities' => 300]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->has('expenses', 1)
            ->where('expenses.0.is_group', true)
            ->where('expenses.0.name', 'Household expenses')
            ->where('expenses.0.series.0.amount', 13200)
            ->has('expenses.0.items', 2)
            ->where('expenses.0.items.0.name', 'Groceries')
            ->where('expenses.0.items.0.series.0.amount', 9600)
            // Counted once in the year's total, not once as a group and again as items.
            ->where('totals.0.expenses', 13200));
});

it('grows every item at the rate the outlook gives the group, except one with a rate of its own', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1976-03-01', 'retirement_age' => 65, 'life_expectancy' => 90]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $household = household($user, ['Groceries' => 1000, 'Utilities' => 1000]);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $household->id, 'annual_growth_rate' => 10]);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $household->children->last()->id, 'annual_growth_rate' => 50]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->where('expenses.0.rate', 10)
            ->where('expenses.0.items.0.rate', 10)
            ->where('expenses.0.items.0.has_outlook_rate', false)
            ->where('expenses.0.items.0.series.1.amount', 13200)
            ->where('expenses.0.items.1.rate', 50)
            ->where('expenses.0.items.1.series.1.amount', 18000)
            ->where('expenses.0.series.1.amount', 31200));
});

// Counted once, wherever it is read

/**
 * A figure recorded on the household expense before it was broken into items
 * would otherwise be counted beside the items' own.
 */
it('leaves a figure recorded on the group out of the year\'s actuals once it has items', function () {
    $user = User::factory()->create();
    $household = household($user, ['Groceries' => 800]);
    Actual::query()->create(['user_id' => $user->id, 'flow_id' => $household->id, 'month' => '2026-10-01', 'amount' => 2400]);
    Actual::query()->create(['user_id' => $user->id, 'flow_id' => $household->children->first()->id, 'month' => '2026-10-01', 'amount' => 700]);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 10]))
        ->assertInertia(fn ($page) => $page
            ->where('year_glance.months.9.expenses', 800)
            ->where('year_glance.months.9.actual_expenses', 700));
});

it('counts a change made to an item as a change to the outlook', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1976-03-01', 'retirement_age' => 65, 'life_expectancy' => 90]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $household = household($user, ['Groceries' => 1000]);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $household->children->first()->id, 'overrides' => [2030 => 500]]);

    $this->actingAs($user)->get(route('finance.outlooks'))
        ->assertInertia(fn ($page) => $page->where('outlooks.0.adjusted_count', 1));
});

/**
 * One rate for every expense goes on the group, not on each item, so a rate
 * given to the group afterwards still reaches the items.
 */
it('hands the items back to their group when one rate is set across every expense', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1976-03-01', 'retirement_age' => 65, 'life_expectancy' => 90]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $household = household($user, ['Groceries' => 1000, 'Utilities' => 1000]);
    [$groceries, $utilities] = $household->children->all();
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $groceries->id, 'annual_growth_rate' => 50]);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $utilities->id, 'annual_growth_rate' => 50, 'overrides' => [2030 => 500]]);

    $this->actingAs($user)->put(route('finance.outlooks.rates.update', $outlook), ['direction' => 'expense', 'annual_growth_rate' => 3])
        ->assertSessionHasNoErrors();

    expect($outlook->outlookFlows()->orderBy('flow_id')->get()->map->only(['flow_id', 'annual_growth_rate', 'overrides'])->all())->toBe([
        ['flow_id' => $household->id, 'annual_growth_rate' => 3.0, 'overrides' => null],
        // Kept for the year it pins, with the rate handed back.
        ['flow_id' => $utilities->id, 'annual_growth_rate' => null, 'overrides' => [2030 => 500]],
    ]);

    $this->actingAs($user)->get(route('finance.outlooks.show', $outlook))
        ->assertInertia(fn ($page) => $page
            ->where('expenses.0.items.0.rate', 3)
            ->where('expenses.0.items.0.has_outlook_rate', false));
});
