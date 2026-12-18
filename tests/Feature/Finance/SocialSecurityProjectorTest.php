<?php

use App\Models\Finance\Flow;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookFlow;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\Finance\SocialSecurityEarning;
use App\Models\User;
use App\Services\Finance\SocialSecurityFormula;
use App\Services\Finance\SocialSecurityProjectorBoard;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * Someone born in 1990, with no inflation so today's dollars are the
 * benefit's own unless a test sets one.
 */
function earner(array $profile = []): User
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1990-06-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 0, ...$profile]);

    return $user;
}

/**
 * A person's projected record, year => row.
 *
 * @param  array<string, mixed>  $input
 * @return array<int, array<string, mixed>>
 */
function projectedYears(User $user, string $person = 'self', array $input = ['wage_growth' => 0]): array
{
    return collect(app(SocialSecurityProjectorBoard::class)->project($user, $input)['people'][$person]['years'])->keyBy('year')->all();
}

// The formula

it('takes each band of average earnings at its own rate, rounded down to the dime', function (float $aime, float $pia) {
    expect((new SocialSecurityFormula(0))->pia($aime, [1286, 7749]))->toBe($pia);
})->with([
    'under the first bend point' => [1000, 900.0],
    'between the bend points' => [6000, 2665.8],
    'over the second bend point' => [10000, 3563.2],
]);

it('works the bend points, wage base and a quarter of coverage out of the wage index', function () {
    $formula = new SocialSecurityFormula(0);

    expect($formula->bendPoints(2026))->toBe([1286.0, 7749.0])
        ->and($formula->bendPoints(2027))->toBe([1340.0, 8077.0])
        ->and($formula->quarterOfCoverage(2026))->toBe(1890.0)
        ->and($formula->wageBase(2027))->toBe(192300.0);
});

it('projects the wage index, and what follows from it, at the wage growth given', function () {
    $formula = new SocialSecurityFormula(10);

    expect($formula->averageWage(2026))->toEqualWithDelta(72800.33 * 1.1, 0.01)
        ->and($formula->wageBase(2028))->toBe(round(60600 * 72800.33 * 1.1 / 22935.42 / 300) * 300)
        ->and($formula->bendPoints(2028)[0])->toBe(round(180 * 72800.33 * 1.1 / 9779.44));
});

it('indexes years before 60, caps each at its wage base and averages the best 35', function () {
    $earnings = array_fill_keys(range(2000, 2009), 50000.0) + [2025 => 300000.0];

    $benefit = (new SocialSecurityFormula(0))->benefit($earnings, 1964);
    $years = collect($benefit['years'])->keyBy('year');

    expect($years[2000]['factor'])->toBe(2.172196)
        ->and($years[2025])->capped->toBe(176100.0)->factor->toBe(1.0)
        ->and($benefit)
        ->aime->toBe(2709.0)
        ->pia->toBe(1612.7)
        ->credits->toBe(44)
        ->insured_year->toBe(2009)
        ->zero_years->toBe(24);
});

it('pays nothing on a record short of 40 credits', function () {
    $benefit = (new SocialSecurityFormula(0))->benefit(array_fill_keys(range(2000, 2008), 50000.0), 1964);

    expect($benefit)->credits->toBe(36)->is_insured->toBeFalse()->pia->toBe(0.0)
        ->and($benefit['aime'])->toBeGreaterThan(0.0);
});

// Earnings from the flows

it('projects this year on from W-2 wages, less deductions that skip payroll tax, and self-employment income', function () {
    $user = earner();
    $salary = Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 5000, 'frequency' => 'monthly']);
    PaycheckLine::factory()->on($salary, 'hsa')->create(['basis' => 'per_paycheck', 'amount' => 100]);
    PaycheckLine::factory()->on($salary, 'traditional_401k')->create(['basis' => 'per_paycheck', 'amount' => 500]);
    Flow::factory()->income('contract')->create(['user_id' => $user->id, 'amount' => 10000, 'frequency' => 'annual']);
    Flow::factory()->income('rental')->create(['user_id' => $user->id, 'amount' => 2000, 'frequency' => 'monthly']);

    // The 401(k) still counts; the HSA does not; rent is no earnings at all.
    expect(projectedYears($user)[2027])->earned->toEqualWithDelta(58800 + 9235, 0.01)->source->toBe('projected');
});

it('puts a wage on the record of whoever earns it', function () {
    $user = earner(['spouse_birth_date' => '1992-03-01']);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 60000, 'frequency' => 'annual', 'earner' => 'spouse']);

    expect(projectedYears($user, 'self')[2027]['earned'])->toBe(0.0)
        ->and(projectedYears($user, 'spouse')[2027]['earned'])->toEqualWithDelta(60000, 0.01);
});

it('projects the earnings the outlook chosen gives', function () {
    $user = earner();
    $salary = Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 60000, 'frequency' => 'annual']);
    $outlook = Outlook::factory()->create(['user_id' => $user->id]);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $salary->id, 'overrides' => [2027 => 90000]]);

    expect(projectedYears($user)[2027]['earned'])->toEqualWithDelta(60000, 0.01)
        ->and(projectedYears($user, input: ['outlook' => $outlook->id, 'wage_growth' => 0])[2027]['earned'])->toEqualWithDelta(90000, 0.01);
});

it('ignores an outlook that is not the user\'s', function () {
    $user = earner();
    $outlook = Outlook::factory()->create();

    expect(app(SocialSecurityProjectorBoard::class)->project($user, ['outlook' => $outlook->id])['options']['outlook'])->toBeNull();
});

it('takes past years from the saved record, not the flows', function () {
    $user = earner();
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 60000, 'frequency' => 'annual']);
    SocialSecurityEarning::factory()->create(['user_id' => $user->id, 'year' => 2020, 'amount' => 41000]);

    $years = projectedYears($user);

    expect($years[2020])->earned->toBe(41000.0)->source->toBe('record')
        ->and($years[2021])->earned->toBe(0.0)->source->toBe('none')
        ->and($years[2026]['source'])->toBe('projected');
});

it('gives the benefit in today\'s dollars by taking out inflation to the year of 62', function () {
    $user = earner(['inflation_rate' => 2]);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 60000, 'frequency' => 'annual']);

    $self = app(SocialSecurityProjectorBoard::class)->project($user, ['wage_growth' => 3])['people']['self'];

    expect($self['eligibility_year'])->toBe(2052)
        ->and($self['pia_today'])->toEqualWithDelta($self['pia'] / 1.02 ** 26, 0.01)
        ->and($self['pia_at_full_age'])->toEqualWithDelta($self['pia'] * 1.02 ** 5, 0.01);
});

it('gives each projected year\'s earnings in today\'s dollars too, and none for the past', function () {
    $user = earner(['inflation_rate' => 2]);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 60000, 'frequency' => 'annual']);
    SocialSecurityEarning::factory()->create(['user_id' => $user->id, 'year' => 2020, 'amount' => 41000]);

    $years = projectedYears($user);

    expect($years[2020]['earned_today'])->toBeNull()
        ->and($years[2026]['earned_today'])->toEqualWithDelta(60000, 0.01)
        ->and($years[2028])->earned->toEqualWithDelta(60000, 0.01)->earned_today->toEqualWithDelta(60000 / 1.02 ** 2, 0.01);
});

it('works the full benefit out for stopping work at each age from now to retirement', function () {
    $user = earner(['spouse_birth_date' => '1992-03-01']);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 60000, 'frequency' => 'annual']);
    SocialSecurityEarning::factory()->create(['user_id' => $user->id, 'year' => 2020, 'amount' => 41000]);

    $people = app(SocialSecurityProjectorBoard::class)->project($user, ['wage_growth' => 0])['people'];
    $byAge = collect($people['self']['by_stop_age'])->keyBy('age');

    expect($byAge->keys()->first())->toBe(36)
        ->and($byAge->keys()->last())->toBe(65)
        // Stopping now leaves one year of record: too few credits for a benefit.
        ->and($byAge[36])->is_insured->toBeFalse()->pia_today->toBe(0.0)
        // Working to the retirement age is the benefit the page leads with.
        ->and($byAge[65]['pia_today'])->toBe($people['self']['pia_today'])
        ->and($byAge[50]['pia_today'])->toBeGreaterThan($byAge[45]['pia_today'])->toBeLessThan($byAge[65]['pia_today'])
        // A spouse's runs from their age now to their age when wages stop.
        ->and(collect($people['spouse']['by_stop_age'])->pluck('age')->only([0])->first())->toBe(34)
        ->and(collect($people['spouse']['by_stop_age'])->last()['age'])->toBe(63);
});

// The page

it('is a projector tab for everyone', function () {
    $user = earner();

    $this->actingAs($user)->get(route('finance.projectors', 'social-security'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('SocialSecurityProjector')->has('people', 1)->where('people.0.key', 'self')->where('tools.1.key', 'social-security'));
});

it('shows a spouse only when the profile has one', function () {
    $user = earner(['spouse_birth_date' => '1992-03-01']);

    $this->actingAs($user)->get(route('finance.projectors', 'social-security'))
        ->assertInertia(fn ($page) => $page->has('people', 2)->where('people.1.key', 'spouse')->where('has_spouse', true));
});

it('sends a guest to sign in', function () {
    $this->get(route('finance.projectors', 'social-security'))->assertRedirect(route('login'));
});

// Saving the record

it('saves a person\'s past earnings whole, dropping years left blank', function () {
    $user = earner();
    SocialSecurityEarning::factory()->create(['user_id' => $user->id, 'year' => 2015, 'amount' => 1000]);

    $this->actingAs($user)->put(route('finance.projectors.social-security.earnings'), ['person' => 'self', 'earnings' => [2019 => 50000, 2020 => 52000, 2015 => null]])
        ->assertSessionHasNoErrors();

    expect(SocialSecurityEarning::recordFor($user, 'self'))->toBe([2019 => 50000.0, 2020 => 52000.0]);
});

it('keeps only years before this one in the record', function () {
    $user = earner();

    $this->actingAs($user)->put(route('finance.projectors.social-security.earnings'), ['person' => 'self', 'earnings' => [2026 => 50000]])
        ->assertSessionHasErrors(['earnings' => 'Earnings are kept for 1951 through last year only.']);

    expect(SocialSecurityEarning::query()->count())->toBe(0);
});

it('refuses a spouse\'s earnings on a profile with no spouse', function () {
    $this->actingAs(earner())->put(route('finance.projectors.social-security.earnings'), ['person' => 'spouse', 'earnings' => [2020 => 1000]])
        ->assertSessionHasErrors(['person' => 'Say you are married, with your spouse\'s birth date, in Profile & settings before giving their earnings.']);
});

it('leaves another user\'s record alone', function () {
    $other = SocialSecurityEarning::factory()->create(['year' => 2020, 'amount' => 1000]);

    $this->actingAs(earner())->put(route('finance.projectors.social-security.earnings'), ['person' => 'self', 'earnings' => []])
        ->assertSessionHasNoErrors();

    expect($other->fresh())->not->toBeNull();
});

// Into the Strategizer

it('saves each person\'s projected benefit in today\'s dollars to the profile', function () {
    $user = earner(['spouse_birth_date' => '1992-03-01', 'inflation_rate' => 2]);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 80000, 'frequency' => 'annual']);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 50000, 'frequency' => 'annual', 'earner' => 'spouse']);
    $people = app(SocialSecurityProjectorBoard::class)->project($user, ['wage_growth' => 3.5])['people'];

    $this->actingAs($user)->put(route('finance.projectors.social-security.benefits'), ['wage_growth' => 3.5])
        ->assertSessionHasNoErrors();

    expect(Profile::for($user))
        ->ss_monthly_benefit->toEqualWithDelta($people['self']['pia_today'], 0.005)
        ->spouse_ss_monthly_benefit->toEqualWithDelta($people['spouse']['pia_today'], 0.005)
        ->and($people['self']['pia_today'])->toBeGreaterThan($people['spouse']['pia_today']);
});

it('refuses to project under another user\'s outlook', function () {
    $this->actingAs(earner())->put(route('finance.projectors.social-security.benefits'), ['outlook' => Outlook::factory()->create()->id])
        ->assertSessionHasErrors('outlook');
});

// The spousal top-up

it('says by how much the lower benefit would be topped up to half the other\'s', function () {
    $people = [
        'self' => ['pia_today' => 3000.0],
        'spouse' => ['pia_today' => 1000.0],
    ];

    expect(app(SocialSecurityProjectorBoard::class)->spousalTopUp($people))
        ->toBe(['person' => 'spouse', 'other' => 'self', 'own' => 1000.0, 'share' => 1500.0, 'top_up' => 500.0]);
});

it('offers no top-up when the lower benefit is already half the other\'s, or there is no spouse', function (array $people) {
    expect(app(SocialSecurityProjectorBoard::class)->spousalTopUp($people))->toBeNull();
})->with([
    'at least half' => [['self' => ['pia_today' => 3000.0], 'spouse' => ['pia_today' => 1500.0]]],
    'no spouse' => [['self' => ['pia_today' => 3000.0]]],
]);

it('shows the top-up on the page', function () {
    $user = earner(['spouse_birth_date' => '1992-03-01']);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 80000, 'frequency' => 'annual']);

    $this->actingAs($user)->get(route('finance.projectors', ['social-security', 'wage_growth' => 0]))
        ->assertInertia(fn ($page) => $page->where('spousal_top_up.person', 'spouse')->where('spousal_top_up.own', 0));
});
