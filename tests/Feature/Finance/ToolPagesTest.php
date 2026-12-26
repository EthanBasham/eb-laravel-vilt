<?php

use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\User;
use App\Services\Finance\SampleFleet;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/*
 * Every page, twice: for someone who has entered nothing, and for the sample
 * household. The first is the one most likely to divide by zero.
 */
dataset('pages', [
    'overview' => ['finance.overview', 'Overview'],
    'fleet' => ['finance.fleet', 'Fleet'],
    'cashflow' => ['finance.cashflow', 'Cashflow'],
    'outlooks' => ['finance.outlooks', 'Outlooks'],
    'at a glance' => ['finance.glance.month', 'Glance', ['year' => 2026, 'month' => 10]],
    'household expenses' => ['finance.household', 'Household'],
    'projector' => ['finance.projectors', 'PortfolioProjector'],
    'real estate' => ['finance.real-estate', 'RealEstateStrategizer'],
    'retirement' => ['finance.retirement', 'Retirement'],
    'operation plans' => ['finance.plans', 'OperationPlans'],
    'calculators' => ['finance.calculators', 'Calculators'],
    'settings' => ['finance.settings', 'Settings'],
]);

it('renders for someone with an empty fleet', function (string $route, string $component, array $parameters = []) {
    $this->actingAs(User::factory()->create())
        ->get(route($route, $parameters))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component($component));
})->with('pages');

it('renders for the sample fleet', function (string $route, string $component, array $parameters = []) {
    $user = User::factory()->create();
    app(SampleFleet::class)->load($user);

    $this->actingAs($user)
        ->get(route($route, $parameters))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component($component));
})->with('pages');

it('sends a guest to sign in', function (string $route, string $component, array $parameters = []) {
    $this->get(route($route, $parameters))->assertRedirect(route('login'));
})->with('pages');

it('keeps the finance island off the World of Tanks root view', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('finance.overview'))
        ->assertViewIs('finance');
});

it('names the tab Financial Fleet whatever the app is called', function () {
    config(['app.name' => 'Something Else']);

    $this->actingAs(User::factory()->create())
        ->get(route('finance.overview'))
        ->assertSee('<title inertia>Financial Fleet</title>', escape: false)
        ->assertDontSee('Something Else');
});

// Overview

it('summarises the fleet on the overview', function () {
    $user = User::factory()->create();
    Holding::factory()->ofType('savings')->create(['user_id' => $user->id, 'balance' => 30000, 'annual_rate' => 0]);
    Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'name' => 'Card', 'balance' => 6000, 'annual_rate' => 24]);
    Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 6000, 'taxation' => null]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 5000]);

    $this->actingAs($user)->get(route('finance.overview'))
        ->assertInertia(fn ($page) => $page
            ->where('is_empty', false)
            ->where('totals.net_worth', 24000)
            ->where('cashflow.net', 1000)
            ->where('projection.0.net_worth', 24000)
            ->has('projection', 31)
            // 30,000 of cash against 5,000 a month.
            ->where('insights.0.title', '6.0 months of runway')
            // 6,000 at 24% is 120 a month.
            ->where('insights.2.title', '$120 a month in high-rate interest'));
});

it('counts runway on the liquid money the Fleet page counts', function () {
    $user = User::factory()->create();
    Holding::factory()->ofType('savings')->create(['user_id' => $user->id, 'balance' => 10000, 'annual_rate' => 0]);
    Holding::factory()->ofType('other_asset')->create(['user_id' => $user->id, 'balance' => 5000, 'annual_rate' => 0, 'is_liquid' => true]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 5000]);

    $this->actingAs($user)->get(route('finance.overview'))
        ->assertInertia(fn ($page) => $page->where('insights.0.title', '3.0 months of runway'));
});

// Projector

it('projects only the investable accounts, across three outlooks', function () {
    $user = User::factory()->create();
    Holding::factory()->create(['user_id' => $user->id, 'balance' => 10000, 'annual_rate' => 7]);
    Holding::factory()->ofType('real_estate')->create(['user_id' => $user->id, 'balance' => 500000]);

    $this->actingAs($user)->get(route('finance.projectors', ['years' => 1, 'spread' => 2]))
        ->assertInertia(fn ($page) => $page
            ->has('holdings', 1)
            ->has('series', 2)
            ->where('summary.start', 10000)
            ->where('series.1.cautious', 10500)
            ->where('series.1.expected', 10700)
            ->where('series.1.optimistic', 10900));
});

it('takes inflation out when the projectors are set to today\'s dollars', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'inflation_rate' => 7, 'projector_dollars' => 'today']);
    Holding::factory()->create(['user_id' => $user->id, 'balance' => 10000, 'annual_rate' => 7]);

    $this->actingAs($user)->get(route('finance.projectors', ['years' => 1]))
        ->assertInertia(fn ($page) => $page->where('dollars', 'today')->where('series.1.expected', 10000));
});

it('keeps the projectors\' dollars on the profile, whatever the address says', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'inflation_rate' => 7]);
    Holding::factory()->create(['user_id' => $user->id, 'balance' => 10000, 'annual_rate' => 7]);

    $this->actingAs($user)->get(route('finance.projectors', ['years' => 1, 'dollars' => 'today']))
        ->assertInertia(fn ($page) => $page->where('dollars', 'each_year')->where('series.1.expected', 10700));

    $this->actingAs($user)->put(route('finance.projectors.dollars'), ['dollars' => 'today'])->assertRedirect();

    expect(Profile::for($user)->projector_dollars)->toBe('today');

    $this->actingAs($user)->get(route('finance.projectors', 'social-security'))
        ->assertInertia(fn ($page) => $page->where('dollars', 'today'));
});

it('refuses dollars the projectors do not show', function () {
    $this->actingAs(User::factory()->create())->put(route('finance.projectors.dollars'), ['dollars' => 'gold'])
        ->assertSessionHasErrors('dollars');
});

// Calculators

it('opens each calculator, and 404s on one that does not exist', function () {
    $user = User::factory()->create();

    foreach (['mortgage', 'compound', 'payoff', 'savings'] as $tool) {
        $this->actingAs($user)->get(route('finance.calculators', $tool))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('tool', $tool)->has('result.inputs'));
    }

    $this->actingAs($user)->get(route('finance.calculators', 'horoscope'))->assertNotFound();
});

it('feeds the query string into a calculator', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('finance.calculators', ['tool' => 'mortgage', 'price' => 375000, 'down_pct' => 20, 'rate' => 6]))
        ->assertInertia(fn ($page) => $page->where('result.payment', 1798.65));
});

it('takes tax off the monthly cash flow on the overview', function () {
    $user = User::factory()->create();
    Flow::factory()->income()->create(['user_id' => $user->id, 'amount' => 2000, 'frequency' => 'biweekly']);

    $this->actingAs($user)->get(route('finance.overview'))
        ->assertInertia(fn ($page) => $page->where('cashflow.taxes', 669.83)->where('cashflow.net', 3663.5));
});

// Settings and the sample fleet

it('saves the profile the tools read', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->put(route('finance.settings.update'), [
        'birth_date' => '1962-07-04', 'filing_status' => 'married_joint', 'retirement_age' => 63, 'life_expectancy' => 95, 'inflation_rate' => 3,
        'state' => null, 'state_deduction' => 0, 'state_brackets' => [], 'local_name' => null, 'local_deduction' => 0, 'local_brackets' => [],
    ])->assertSessionHasNoErrors();

    $this->actingAs($user)->get(route('finance.settings'))
        ->assertInertia(fn ($page) => $page
            ->where('profile.age', 64)
            ->where('profile.rmd_start_age', 75)
            ->where('profile.filing_status', 'married_joint')
            ->where('tax.deduction', 32200));
});

it('saves a spouse for someone married', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->put(route('finance.settings.update'), settingsPayload(['is_married' => true, 'spouse_birth_date' => '1964-03-01', 'spouse_life_expectancy' => 97]))
        ->assertSessionHasNoErrors();

    $this->actingAs($user)->get(route('finance.settings'))
        ->assertInertia(fn ($page) => $page
            ->where('profile.is_married', true)
            ->where('profile.spouse_birth_date', '1964-03-01')
            ->where('profile.spouse_life_expectancy', 97));
});

it('needs a spouse\'s birth date to be married', function () {
    $this->actingAs(User::factory()->create())
        ->put(route('finance.settings.update'), settingsPayload(['is_married' => true, 'spouse_birth_date' => null]))
        ->assertSessionHasErrors(['spouse_birth_date' => "Your spouse's birth date is needed to plan for them."]);
});

it('clears the spouse for someone unmarried', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'spouse_birth_date' => '1964-03-01', 'spouse_life_expectancy' => 97, 'spouse_ss_monthly_benefit' => 1200]);

    $this->actingAs($user)->put(route('finance.settings.update'), settingsPayload(['is_married' => false, 'spouse_birth_date' => '1964-03-01']))
        ->assertSessionHasNoErrors();

    expect(Profile::for($user))->spouse_birth_date->toBeNull()->spouse_life_expectancy->toBeNull()->spouse_ss_monthly_benefit->toBeNull();
});

it('leaves the spouse alone when a save does not say', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'spouse_birth_date' => '1964-03-01']);

    $this->actingAs($user)->put(route('finance.settings.update'), settingsPayload())->assertSessionHasNoErrors();

    expect(Profile::for($user)->spouse_birth_date->toDateString())->toBe('1964-03-01');
});

it('shows the IRMAA tiers for the saved filing status', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'filing_status' => 'married_joint']);

    $this->actingAs($user)->get(route('finance.settings'))
        ->assertInertia(fn ($page) => $page
            ->where('irmaa.year', 2026)
            ->where('irmaa.income_year', 2024)
            ->has('irmaa.tiers', 6)
            ->where('irmaa.tiers.0', [218000, 202.9, 0])
            ->where('irmaa.tiers.5', [null, 689.9, 91]));
});

it('does not write a profile row just because a page was opened', function () {
    $this->actingAs(User::factory()->create())->get(route('finance.settings'))->assertOk();

    expect(Profile::query()->count())->toBe(0);
});

it('refuses a profile that plans to die before retiring', function () {
    $this->actingAs(User::factory()->create())
        ->put(route('finance.settings.update'), ['birth_date' => null, 'filing_status' => 'single', 'retirement_age' => 70, 'life_expectancy' => 65, 'inflation_rate' => 2, 'state_deduction' => 0, 'state_brackets' => [], 'local_deduction' => 0, 'local_brackets' => []])
        ->assertSessionHasErrors('life_expectancy');
});

it('loads the sample fleet into an empty one', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.sample.load'))->assertRedirect(route('finance.overview'));

    expect(Holding::query()->onlyOwnedBy($user)->count())->toBeGreaterThan(10)
        ->and(Flow::query()->onlyOwnedBy($user)->count())->toBeGreaterThan(20)
        ->and(BalanceUpdate::query()->onlyOwnedBy($user)->count())->toBe(4);
});

/**
 * Loading it twice would double every balance; loading it over real figures
 * would bury them.
 */
it('will not load the sample over an existing fleet', function () {
    $user = User::factory()->create();
    Holding::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('finance.sample.load'))->assertSessionHas('error');

    expect(Holding::query()->onlyOwnedBy($user)->count())->toBe(1);
});

it('charts the sample fleet\'s past months at the net worth their updates recorded', function () {
    $user = User::factory()->create();
    app(SampleFleet::class)->load($user);
    $recorded = BalanceUpdate::query()->onlyOwnedBy($user)->where('taken_at', '<', now()->startOfMonth())
        ->inDefaultOrder()->get()->slice(-2)->pluck('net_worth')->all();

    $this->actingAs($user)->get(route('finance.fleet'))
        ->assertInertia(fn ($page) => $page
            ->where('trend.0.offset', -6)
            ->where('trend.0.net_worth', fn ($value) => $recorded[0] > 0 && (float) $value === $recorded[0])
            ->where('trend.1.offset', -3)
            ->where('trend.1.net_worth', fn ($value) => (float) $value === $recorded[1]));
});

it('clears only the signed-in user\'s fleet', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    app(SampleFleet::class)->load($user);
    app(SampleFleet::class)->load($other);

    $this->actingAs($user)->delete(route('finance.sample.clear'))->assertRedirect(route('finance.overview'));

    expect(Holding::query()->onlyOwnedBy($user)->count())->toBe(0)
        ->and(Flow::query()->onlyOwnedBy($user)->count())->toBe(0)
        ->and(BalanceUpdate::query()->onlyOwnedBy($user)->count())->toBe(0)
        ->and(Profile::query()->onlyOwnedBy($user)->count())->toBe(0)
        ->and(Holding::query()->onlyOwnedBy($other)->count())->toBeGreaterThan(10);
});

it('renders the sample fleet\'s cashback card, its groceries past their cap', function () {
    $user = User::factory()->create();
    app(SampleFleet::class)->load($user);
    $card = Holding::query()->onlyOwnedBy($user)->where('name', 'Everyday cashback card')->sole();

    $this->actingAs($user)->get(route('finance.fleet.show', $card))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Holding')
            ->where('holding.is_autopaid', true)
            ->has('card.rows', 5)
            ->where('card.caps.0.is_over', true));
});
