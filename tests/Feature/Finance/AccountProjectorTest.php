<?php

use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use App\Models\User;
use App\Services\Finance\ContributionLimits;
use App\Services\Finance\SampleFleet;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * Someone born in 1980 whose plan runs to 2031, so a projection is six
 * years long and nobody is old enough for the catch-up.
 */
function iraOwner(array $profile = []): User
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1980-06-01', 'life_expectancy' => 51, ...$profile]);

    return $user;
}

function ira(User $user, array $attributes = []): Holding
{
    return Holding::factory()->retirement('roth', 'ira')->create(['user_id' => $user->id, 'balance' => 10000, 'annual_rate' => 10, ...$attributes]);
}

// The tab

it('offers each account projector only to a fleet holding its accounts', function () {
    $user = iraOwner();
    Holding::factory()->retirement('traditional', 'sep_simple_ira')->create(['user_id' => $user->id]);
    $portfolio = ['key' => 'portfolio', 'label' => 'Portfolio'];
    $socialSecurity = ['key' => 'social-security', 'label' => 'Social Security'];

    $this->actingAs($user)->get(route('finance.projectors'))
        ->assertInertia(fn ($page) => $page->component('PortfolioProjector')->where('tools', [$portfolio, $socialSecurity]));
    $this->actingAs($user)->get(route('finance.projectors', 'ira'))->assertRedirect(route('finance.projectors'));

    ira($user);
    Holding::factory()->retirement('traditional', '403b')->create(['user_id' => $user->id]);
    Holding::factory()->ofType('hsa')->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('finance.projectors', 'ira'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('AccountProjector')->has('accounts', 1)->where('tool.title', 'IRA projector')->where('tools', [
            $portfolio,
            ['key' => 'ira', 'label' => 'IRAs'],
            ['key' => '401k', 'label' => '403(b)'],
            ['key' => 'hsa', 'label' => 'HSAs'],
            $socialSecurity,
        ]));
    $this->actingAs($user)->get(route('finance.projectors', '457b'))->assertRedirect(route('finance.projectors'));

    Holding::factory()->retirement('roth', '401k')->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('finance.projectors', '401k'))
        ->assertInertia(fn ($page) => $page
            ->has('accounts', 2)
            ->where('tool.title', '401(k) & 403(b) projector')
            ->where('tool.accounts', '401(k) & 403(b) plans')
            ->where('tools.2.label', '401(k) & 403(b)'));
});

it('renders for the sample fleet', function () {
    $user = User::factory()->create();
    app(SampleFleet::class)->load($user);

    $this->actingAs($user)->get(route('finance.projectors', 'ira'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('AccountProjector')->has('accounts', 1)->has('views.all'));
});

it('sends the old projector address to the projectors', function () {
    $this->actingAs(User::factory()->create())->get('/finance/projector')->assertRedirect('/finance/projectors');
});

// The limits

it('starts from the latest known limit and projects it up', function (int $year, int $age, float $increase, float $catchUp, float $total) {
    expect(app(ContributionLimits::class)->for('ira', $year, [$age]))->toBe(['current' => 7500.0, 'increase' => $increase, 'catch_up' => $catchUp, 'total' => $total]);
})->with([
    'this year' => [2026, 40, 0.0, 0.0, 7500.0],
    // Projected from 2027, the latest known.
    'not yet three years on' => [2029, 40, 0.0, 0.0, 7500.0],
    'three years on, $500 up' => [2030, 40, 500.0, 0.0, 8000.0],
    'reaching $10,000 in five steps' => [2042, 40, 2500.0, 0.0, 10000.0],
    'not yet four years past $10,000' => [2045, 40, 2500.0, 0.0, 10000.0],
    'then $1,000 every four years' => [2050, 40, 4500.0, 0.0, 12000.0],
    'with the catch-up from 50, unchanged' => [2050, 50, 4500.0, 1100.0, 13100.0],
]);

it('projects from a newer year once its limits are added', function () {
    config(['finance.contribution_limits.ira.known.2028' => ['base' => 8000, 'catch_up' => 1200]]);

    expect(app(ContributionLimits::class)->for('ira', 2031, [55]))->toBe(['current' => 8000.0, 'increase' => 500.0, 'catch_up' => 1200.0, 'total' => 9700.0]);
});

it('raises 401(k) limits $1,000 every two years, with the catch-up from 50 and the larger one from 60 to 63', function (int $year, int $age, float $current, float $increase, float $catchUp, float $total) {
    expect(app(ContributionLimits::class)->for('elective', $year, [$age]))->toBe(['current' => $current, 'increase' => $increase, 'catch_up' => $catchUp, 'total' => $total]);
})->with([
    'this year' => [2026, 40, 24500.0, 0.0, 0.0, 24500.0],
    'next year, as announced' => [2027, 40, 25500.0, 0.0, 0.0, 25500.0],
    'a year past it, unchanged' => [2028, 40, 25500.0, 0.0, 0.0, 25500.0],
    'two years past it, $1,000 up' => [2029, 40, 25500.0, 1000.0, 0.0, 26500.0],
    'ten years past it' => [2037, 40, 25500.0, 5000.0, 0.0, 30500.0],
    'catch-up at 50' => [2026, 50, 24500.0, 0.0, 8000.0, 32500.0],
    'larger catch-up at 60' => [2026, 60, 24500.0, 0.0, 11250.0, 35750.0],
    'larger catch-up through 63' => [2026, 63, 24500.0, 0.0, 11250.0, 35750.0],
    'back to the ordinary one at 64' => [2026, 64, 24500.0, 0.0, 8000.0, 32500.0],
    'the year\'s own catch-ups' => [2027, 61, 25500.0, 0.0, 11750.0, 37250.0],
]);

it('raises HSA limits a little each year, by coverage, with a catch-up from 55 for each owner', function () {
    $limits = app(ContributionLimits::class);

    expect($limits->for('hsa_self', 2027, [40])['total'])->toBe(4500.0)
        ->and($limits->for('hsa_family', 2027, [40])['total'])->toBe(9000.0)
        ->and($limits->for('hsa_family', 2028, [40])['total'])->toBe(9200.0)
        ->and($limits->for('hsa_self', 2026, [55])['total'])->toBe(5400.0)
        ->and($limits->for('hsa_family', 2026, [55, 56])['total'])->toBe(10750.0);
});

// The projection

it('grows a set amount, rising each year, between the years chosen', function () {
    $user = iraOwner();
    $ira = ira($user);

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'accounts' => [$ira->id => ['mode' => 'flat', 'amount' => 1000, 'increase' => 10, 'from' => 2027, 'to' => 2028]]]))
        ->assertInertia(fn ($page) => $page
            ->has("views.{$ira->id}", 6)
            ->where("views.{$ira->id}.0.contribution", 0)
            ->where("views.{$ira->id}.0.balance", 11000)
            ->where("views.{$ira->id}.0.gain", 1000)
            // The contribution grows half the year: 11,000 × 1.1 + 1,000 × √1.1.
            ->where("views.{$ira->id}.1.contribution", 1000)
            ->where("views.{$ira->id}.1.balance", 13148.81)
            ->where("views.{$ira->id}.1.gain", 1148.81)
            ->where("views.{$ira->id}.2.contribution", 1100)
            ->where("views.{$ira->id}.2.contributed", 2100)
            ->where("views.{$ira->id}.3.contribution", 0)
            ->where("views.{$ira->id}.5.year", 2031));
});

it('contributes a share of the limit, the catch-up included, every year when no years are given', function () {
    $user = iraOwner(['birth_date' => '1976-06-01', 'life_expectancy' => 55]);
    $ira = ira($user, ['annual_rate' => 0]);

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'accounts' => [$ira->id => ['mode' => 'limit', 'percent' => 50]]]))
        ->assertInertia(fn ($page) => $page
            ->where("views.{$ira->id}.0.limit", ['current' => 7500, 'increase' => 0, 'catch_up' => 1100, 'total' => 8600])
            ->where("views.{$ira->id}.0.contribution", 4300)
            ->where("views.{$ira->id}.0.limit_share", 50)
            ->where("views.{$ira->id}.3.limit.total", 8600)
            ->where("views.{$ira->id}.3.contribution", 4300)
            ->where("views.{$ira->id}.5.contribution", 4550));
});

it('starts from what the fleet puts in, or an even share of the limit when it puts in nothing', function () {
    $user = iraOwner();
    $saving = ira($user, ['monthly_contribution' => 250]);
    $idle = ira($user);

    $this->actingAs($user)->get(route('finance.projectors', 'ira'))
        ->assertInertia(fn ($page) => $page
            ->where("options.accounts.{$saving->id}.mode", 'flat')
            ->where("options.accounts.{$saving->id}.amount", 3000)
            ->where("options.accounts.{$idle->id}.mode", 'limit')
            ->where("options.accounts.{$idle->id}.percent", 50));
});

it('grows at the rate the outlook chosen gives the IRA, and ignores someone else\'s outlook', function () {
    $user = iraOwner();
    $ira = ira($user);
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    $outlook->adjustHolding($ira, 5.0, null, []);
    $stranger = Outlook::factory()->create();
    $stranger->adjustHolding($ira, 0.0, null, []);
    $flat = ['mode' => 'flat', 'amount' => 0];

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'outlook' => $outlook->id, 'accounts' => [$ira->id => $flat]]))
        ->assertInertia(fn ($page) => $page->where('accounts.0.rate', 5)->where('accounts.0.own_rate', 10)->where("views.{$ira->id}.0.balance", 10500));

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'outlook' => $stranger->id, 'accounts' => [$ira->id => $flat]]))
        ->assertInertia(fn ($page) => $page->where('options.outlook', null)->where("views.{$ira->id}.0.balance", 11000));
});

it('flags the years one person\'s IRAs together go over their limit, and sums them for all IRAs', function () {
    $user = iraOwner(['spouse_birth_date' => '1982-01-01']);
    $roth = ira($user);
    $traditional = ira($user, ['tax_type' => 'traditional']);
    $each = ['mode' => 'flat', 'amount' => 5000];

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'accounts' => [$roth->id => $each, $traditional->id => $each]]))
        ->assertInertia(fn ($page) => $page
            ->where("views.{$roth->id}.0.over_limit", true)
            ->where('views.all.0.over_limit', true)
            ->where('views.all.0.limit.total', 7500)
            ->where('views.all.0.contribution', 10000)
            ->where('views.all.0.limit_share', 133.3));

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'accounts' => [$roth->id => $each, $traditional->id => [...$each, 'owner' => 'spouse']]]))
        ->assertInertia(fn ($page) => $page
            ->where("views.{$roth->id}.0.over_limit", false)
            ->where('views.all.0.over_limit', false)
            ->where('views.all.0.limit.total', 15000));
});

it('grows an IRA the outlook gives no rate at the outlook\'s market return if it follows the market, and at its own rate if not', function (bool $followsMarket, int $rate, int $balance) {
    $user = iraOwner();
    $ira = ira($user, ['annual_rate' => 9, 'follows_market' => $followsMarket]);
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'market_return_rate' => 6]);

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'outlook' => $outlook->id, 'accounts' => [$ira->id => ['mode' => 'flat', 'amount' => 0]]]))
        ->assertInertia(fn ($page) => $page->where('accounts.0.rate', $rate)->where("views.{$ira->id}.0.balance", $balance));
})->with(['following the market' => [true, 6, 10600], 'at a rate of its own' => [false, 9, 10900]]);

it('shows today\'s dollars at the outlook\'s inflation, or the profile\'s without one', function () {
    $user = iraOwner(['inflation_rate' => 10, 'projector_dollars' => 'today']);
    $ira = ira($user);
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'inflation_rate' => 10, 'market_return_rate' => 10]);
    $flat = ['mode' => 'flat', 'amount' => 1000];

    // Growth that only keeps pace with inflation: the balance is today's
    // 10,000 plus the 1,000 put in, in today's dollars, and nothing is gained.
    foreach ([['outlook' => $outlook->id], []] as $chosen) {
        $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', ...$chosen, 'accounts' => [$ira->id => $flat]]))
            ->assertInertia(fn ($page) => $page
                ->where('dollars', 'today')
                ->where('inflation_rate', 10)
                ->where("views.{$ira->id}.0.contribution", 953.46)
                ->where("views.{$ira->id}.0.balance", 10953.46)
                ->where("views.{$ira->id}.0.gain", 0)
                ->where("views.{$ira->id}.0.limit.total", 7150.97)
                ->where("views.{$ira->id}.0.limit_share", 13.3));
    }
});

it('rebalances an owner\'s IRAs with contributions first, then splits them as set', function () {
    $user = iraOwner();
    $large = ira($user, ['annual_rate' => 0]);
    $small = ira($user, ['annual_rate' => 0, 'balance' => 0]);
    $each = ['mode' => 'flat', 'amount' => 2000];

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'rebalance' => 1, 'accounts' => [$large->id => $each, $small->id => $each]]))
        ->assertInertia(fn ($page) => $page
            ->where('options.rebalance', 1)
            ->where("views.{$large->id}.0.contribution", 0)
            ->where("views.{$small->id}.0.contribution", 4000)
            ->where("views.{$small->id}.1.contribution", 4000)
            // 2,000 brings the smaller level; the other 2,000 is split as set.
            ->where("views.{$small->id}.2.contribution", 3000)
            ->where("views.{$large->id}.2.contribution", 1000)
            ->where("views.{$large->id}.2.balance", 11000)
            ->where("views.{$small->id}.2.balance", 11000)
            ->where("views.{$large->id}.3.contribution", 2000)
            ->where("views.{$small->id}.3.contribution", 2000));

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'accounts' => [$large->id => $each, $small->id => $each]]))
        ->assertInertia(fn ($page) => $page->where("views.{$small->id}.0.contribution", 2000));
});

it('leaves IRAs within the tolerance, and another person\'s, to their own split', function () {
    $user = iraOwner(['spouse_birth_date' => '1982-01-01']);
    $mine = ira($user, ['annual_rate' => 0]);
    $close = ira($user, ['annual_rate' => 0, 'balance' => 9900]);
    $spouses = ira($user, ['annual_rate' => 0, 'balance' => 0]);
    $each = ['mode' => 'flat', 'amount' => 2000];

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'rebalance' => 1, 'accounts' => [$mine->id => $each, $close->id => $each, $spouses->id => [...$each, 'owner' => 'spouse']]]))
        ->assertInertia(fn ($page) => $page
            ->where("views.{$mine->id}.0.contribution", 2000)
            ->where("views.{$close->id}.0.contribution", 2000)
            ->where("views.{$spouses->id}.0.contribution", 2000));
});

it('looks ahead every ten years, and names the round balances reached', function () {
    $user = iraOwner(['life_expectancy' => 80]);
    $ira = ira($user, ['annual_rate' => 0]);

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'accounts' => [$ira->id => ['mode' => 'flat', 'amount' => 10000]]]))
        ->assertInertia(fn ($page) => $page
            ->where('lookaheads.all', [
                ['year' => 2036, 'age' => 56, 'balance' => 120000, 'contributed' => 110000, 'gains' => 0],
                ['year' => 2046, 'age' => 66, 'balance' => 220000, 'contributed' => 210000, 'gains' => 0],
                ['year' => 2056, 'age' => 76, 'balance' => 320000, 'contributed' => 310000, 'gains' => 0],
            ])
            ->where("milestones.{$ira->id}", [
                ['amount' => 25000, 'year' => 2027, 'age' => 47],
                ['amount' => 50000, 'year' => 2029, 'age' => 49],
                ['amount' => 100000, 'year' => 2034, 'age' => 54],
                ['amount' => 250000, 'year' => 2049, 'age' => 69],
            ]));
});

it('names no more than seven milestones', function () {
    $user = iraOwner();
    $ira = ira($user, ['annual_rate' => 0, 'balance' => 0]);

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'accounts' => [$ira->id => ['mode' => 'flat', 'amount' => 1000000]]]))
        ->assertInertia(fn ($page) => $page->has("milestones.{$ira->id}", 7)->where("milestones.{$ira->id}.6.amount", 1000000));
});

// The CSV

/**
 * @return list<array<string, string>> The file's lines, each keyed by its heading.
 */
function iraCsv(string $csv): array
{
    $lines = array_map(fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", trim($csv)));
    $headings = array_shift($lines);

    return array_map(fn (array $line): array => array_combine($headings, $line), $lines);
}

it('downloads the year-by-year figures for the inputs given, a line per IRA per year and then all of them', function () {
    $user = iraOwner();
    $first = ira($user, ['name' => 'First IRA']);
    $second = ira($user, ['name' => '=Second IRA']);
    $each = ['mode' => 'flat', 'amount' => 5000];

    $response = $this->actingAs($user)
        ->get(route('finance.projectors.export', ['tool' => 'ira', 'accounts' => [$first->id => $each, $second->id => $each]]))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

    $lines = iraCsv($response->getContent());

    expect($lines)->toHaveCount(18)
        ->and(array_values(array_unique(array_column($lines, 'IRA'))))->toBe(['First IRA', "'=Second IRA", 'All IRAs'])
        ->and($lines[1])->toMatchArray([
            'Outlook' => 'As entered', 'Dollars' => "Each year's", 'Year' => '2027', 'Age' => '47',
            'Current limit' => '7500', 'Projected increase' => '0', 'Catch-up' => '0', 'Limit' => '7500',
            'Contribution' => '5000', 'Share of limit %' => '66.7', 'Over limit' => 'Yes',
        ])
        ->and($lines[12])->toMatchArray(['IRA' => 'All IRAs', 'Year' => '2026', 'Contribution' => '10000', 'Share of limit %' => '133.3']);
});

it('has no CSV for a fleet without an IRA', function () {
    $this->actingAs(iraOwner())->get(route('finance.projectors.export', 'ira'))->assertNotFound();
});

// The other account projectors

function hsa(User $user, array $attributes = []): Holding
{
    return Holding::factory()->ofType('hsa')->create(['user_id' => $user->id, 'balance' => 10000, 'annual_rate' => 0, ...$attributes]);
}

it('counts a person\'s 401(k) and 403(b) against the one limit they share', function () {
    $user = iraOwner();
    $fourOhOneK = Holding::factory()->retirement('roth', '401k')->create(['user_id' => $user->id]);
    $fourOhThreeB = Holding::factory()->retirement('traditional', '403b')->create(['user_id' => $user->id]);
    $each = ['mode' => 'flat', 'amount' => 15000];

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => '401k', 'accounts' => [$fourOhOneK->id => $each, $fourOhThreeB->id => $each]]))
        ->assertInertia(fn ($page) => $page
            ->where("views.{$fourOhOneK->id}.0.limit.total", 24500)
            ->where("views.{$fourOhOneK->id}.0.over_limit", true)
            ->where('views.all.0.contribution', 30000)
            ->where('views.all.0.limit.total', 24500)
            ->where('views.all.2.limit.total', 25500));
});

it('shares a family HSA limit across the household, and splits self-only limits by owner', function () {
    $user = iraOwner(['birth_date' => '1970-06-01', 'spouse_birth_date' => '1982-01-01', 'life_expectancy' => 61]);
    $mine = hsa($user);
    $spouses = hsa($user);
    $settings = [$mine->id => ['mode' => 'flat', 'amount' => 5000], $spouses->id => ['mode' => 'flat', 'amount' => 5000, 'owner' => 'spouse']];

    // Family by default with a spouse: 8,750 plus a catch-up for the one owner 55 or older.
    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'hsa', 'accounts' => $settings]))
        ->assertInertia(fn ($page) => $page
            ->where('tool.title', 'HSA projector')
            ->where('options.coverage', 'family')
            ->where("views.{$mine->id}.0.limit.total", 9750)
            ->where("views.{$spouses->id}.0.limit.total", 9750)
            ->where("views.{$spouses->id}.0.over_limit", true)
            ->where('views.all.0.limit.total', 9750)
            ->where('views.all.0.over_limit', true));

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'hsa', 'coverage' => 'self', 'accounts' => $settings]))
        ->assertInertia(fn ($page) => $page
            ->where('options.coverage', 'self')
            ->where("views.{$mine->id}.0.limit.total", 5400)
            ->where("views.{$mine->id}.0.over_limit", false)
            ->where("views.{$spouses->id}.0.limit.total", 4400)
            ->where("views.{$spouses->id}.0.over_limit", true)
            ->where('views.all.0.limit.total', 9800));
});

it('starts a single person\'s HSA on self-only coverage', function () {
    $user = iraOwner();
    hsa($user);

    $this->actingAs($user)->get(route('finance.projectors', 'hsa'))
        ->assertInertia(fn ($page) => $page->where('options.coverage', 'self')->where('views.all.0.limit.total', 4400));
});

it('names the CSV\'s accounts for the projector', function () {
    $user = iraOwner();
    hsa($user, ['name' => 'Work HSA']);
    hsa($user, ['name' => 'Old HSA']);

    $lines = iraCsv($this->actingAs($user)->get(route('finance.projectors.export', 'hsa'))->assertOk()->getContent());

    expect(array_values(array_unique(array_column($lines, 'HSA'))))->toBe(['Work HSA', 'Old HSA', 'All HSAs']);
});

it('has no CSV for an account projector the fleet holds nothing for', function () {
    $user = iraOwner();
    ira($user);

    $this->actingAs($user)->get(route('finance.projectors.export', 'hsa'))->assertNotFound();
});

it('grows an IRA that follows the market at the profile\'s market return when no outlook is chosen', function () {
    $user = iraOwner(['market_return_rate' => 6]);
    $ira = ira($user, ['follows_market' => true]);

    $this->actingAs($user)->get(route('finance.projectors', ['tool' => 'ira', 'accounts' => [$ira->id => ['mode' => 'flat', 'amount' => 0]]]))
        ->assertInertia(fn ($page) => $page->where('accounts.0.rate', 6)->where("views.{$ira->id}.0.balance", 10600));
});
