<?php

use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookFlow;
use App\Models\Finance\Profile;
use App\Models\Finance\SocialSecurityStrategy;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Services\Finance\SocialSecurityFlows;
use App\Services\Finance\WithdrawalBoard;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * A single retiree of 66, planning to 67 — two years, 2026 and 2027 — with
 * no inflation, no growth and no income, and whatever is asked for in each
 * of the three buckets. RMDs are years off (75), and at 66 the standard
 * deduction is $16,100 plus $2,050.
 *
 * @param  array{taxable?: float, traditional?: float, roth?: float}  $balances
 */
function retiree(float $monthlyExpenses = 2000, array $balances = []): User
{
    $user = User::factory()->create();

    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1960-01-01', 'retirement_age' => 65, 'life_expectancy' => 67, 'inflation_rate' => 0, 'filing_status' => 'single']);

    Holding::factory()->create(['user_id' => $user->id, 'balance' => $balances['taxable'] ?? 100000, 'annual_rate' => 0]);
    Holding::factory()->retirement('traditional')->create(['user_id' => $user->id, 'balance' => $balances['traditional'] ?? 100000, 'annual_rate' => 0]);
    Holding::factory()->retirement('roth', 'ira')->create(['user_id' => $user->id, 'balance' => $balances['roth'] ?? 100000, 'annual_rate' => 0]);

    Flow::factory()->create(['user_id' => $user->id, 'amount' => $monthlyExpenses]);

    return $user;
}

/**
 * The strategy as the withdrawals tab returns it.
 *
 * @return array<string, mixed>
 */
function withdrawn(User $user, WithdrawalStrategy $strategy): array
{
    return app(WithdrawalBoard::class)->for($user)['strategies']->firstWhere('id', $strategy->id);
}

// The order

it('draws a year\'s expenses from the buckets in the strategy\'s order', function (string $kind, array $first) {
    $user = retiree();
    $strategy = WithdrawalStrategy::factory()->ofKind($kind)->create(['user_id' => $user->id]);

    expect(withdrawn($user, $strategy)['rows'][0])->toMatchArray($first);
})->with([
    'savings first' => ['conventional', ['from_taxable' => 24000.0, 'from_traditional' => 0.0, 'from_roth' => 0.0, 'tax' => 0.0]],
    // Traditional money is income: T = 24,000 + 10% of (T − 18,150), so 24,650 and $650 of tax.
    'traditional first' => ['traditional_first', ['from_taxable' => 0.0, 'from_traditional' => 24650.0, 'from_roth' => 0.0, 'tax' => 650.0]],
    'Roth first' => ['roth_first', ['from_taxable' => 0.0, 'from_traditional' => 0.0, 'from_roth' => 24000.0, 'tax' => 0.0]],
    // A third from each; 8,000 of traditional is inside the deduction.
    'in proportion' => ['proportional', ['from_taxable' => 8000.0, 'from_traditional' => 8000.0, 'from_roth' => 8000.0, 'tax' => 0.0]],
]);

it('moves on to the next bucket when one runs out, and says when they all have', function () {
    $user = retiree(2000, ['taxable' => 10000, 'traditional' => 0, 'roth' => 20000]);
    $strategy = WithdrawalStrategy::factory()->ofKind('conventional')->create(['user_id' => $user->id]);

    $result = withdrawn($user, $strategy);

    expect($result['rows'][0])->toMatchArray(['from_taxable' => 10000.0, 'from_roth' => 14000.0, 'unmet' => 0.0])
        ->and($result['rows'][1])->toMatchArray(['from_taxable' => 0.0, 'from_roth' => 6000.0, 'unmet' => 18000.0, 'spendable' => 6000.0])
        ->and($result['summary']['short_at_age'])->toBe(67)
        ->and($result['summary']['ending_balance'])->toBe(0.0);
});

it('takes traditional money only to the top of the bracket it fills, then savings', function () {
    $user = retiree(4000);
    $strategy = WithdrawalStrategy::factory()->ofKind('bracket_fill', ['fill_rate' => 10])->create(['user_id' => $user->id]);

    // The 10% bracket tops out at 12,400 of taxable income: 30,550 with the
    // deduction, taxed $1,240. Savings cover the rest of 48,000 and the tax.
    expect(withdrawn($user, $strategy)['rows'][0])->toMatchArray(['from_traditional' => 30550.0, 'from_taxable' => 18690.0, 'from_roth' => 0.0, 'tax' => 1240.0, 'marginal_rate' => 10.0]);
});

// How much a year takes

it('takes a fixed amount whatever the year needs, and leaves what that gives to spend', function () {
    $user = retiree();
    $strategy = WithdrawalStrategy::factory()->ofKind('conventional', ['spending_rule' => 'fixed', 'spending_amount' => 40000])->create(['user_id' => $user->id]);

    $result = withdrawn($user, $strategy);

    expect($result['rows'][0])->toMatchArray(['from_taxable' => 40000.0, 'spendable' => 40000.0, 'expenses' => 24000.0])
        ->and($result['summary'])->toMatchArray(['withdrawn' => 80000.0, 'ending_taxable' => 20000.0, 'least_spendable' => 40000.0]);
});

it('says when a fixed amount can no longer be drawn', function () {
    $user = retiree(2000, ['taxable' => 50000, 'traditional' => 0, 'roth' => 20000]);
    $strategy = WithdrawalStrategy::factory()->ofKind('conventional', ['spending_rule' => 'fixed', 'spending_amount' => 40000])->create(['user_id' => $user->id]);

    $result = withdrawn($user, $strategy);

    // 40,000 at 66, then only the 30,000 left at 67.
    expect($result['rows'][1])->toMatchArray(['from_taxable' => 10000.0, 'from_roth' => 20000.0, 'unmet' => 0.0])
        ->and($result['summary']['short_at_age'])->toBe(67);
});

it('takes a share of whatever is left each year', function () {
    $user = retiree();
    $strategy = WithdrawalStrategy::factory()->ofKind('conventional', ['spending_rule' => 'percent', 'spending_percent' => 4])->create(['user_id' => $user->id]);

    $rows = withdrawn($user, $strategy)['rows'];

    // 4% of 300,000, then 4% of the 288,000 that leaves.
    expect($rows[0]['from_taxable'])->toBe(12000.0)
        ->and($rows[1]['from_taxable'])->toBe(11520.0);
});

it('saves a working year\'s surplus and pays its contributions in, whatever the rule', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1976-01-01', 'retirement_age' => 65, 'life_expectancy' => 51, 'inflation_rate' => 0, 'filing_status' => 'single']);
    Holding::factory()->create(['user_id' => $user->id, 'balance' => 1000, 'annual_rate' => 0, 'monthly_contribution' => 100]);
    Flow::factory()->income('other_income')->create(['user_id' => $user->id, 'taxation' => null, 'amount' => 1000]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 500]);
    $strategy = WithdrawalStrategy::factory()->ofKind('conventional', ['spending_rule' => 'fixed', 'spending_amount' => 99999])->create(['user_id' => $user->id]);

    // 12,000 in, 6,000 spent: 1,200 of the surplus is the contribution and
    // the other 4,800 is saved beside it.
    expect(withdrawn($user, $strategy)['rows'][0])->toMatchArray(['is_retired' => false, 'withdrawn' => 0.0, 'taxable' => 7000.0]);
});

// The page

it('shows the tab with the buckets and each strategy\'s result', function () {
    $user = retiree();
    WithdrawalStrategy::factory()->ofKind('traditional_first')->create(['user_id' => $user->id, 'name' => 'Drain the IRA']);

    $this->actingAs($user)->get(route('finance.retirement', 'withdrawals'))
        ->assertInertia(fn ($page) => $page
            ->component('Withdrawals')
            ->where('balances', ['deferred' => 100000, 'free' => 100000, 'taxable' => 100000, 'total' => 300000])
            ->where('default_spending_amount', 12000)
            ->has('kinds', 5)
            ->has('spending_rules', 3)
            ->has('strategies', 1)
            ->where('strategies.0.name', 'Drain the IRA')
            ->where('strategies.0.kind_label', 'Traditional first')
            ->has('strategies.0.rows', 2)
            ->where('strategies.0.summary.lifetime_tax', 1300));
});

// Managing

/**
 * @return array<string, mixed>
 */
function withdrawalPayload(array $overrides = []): array
{
    return ['name' => 'Mine', 'kind' => 'conventional', 'outlook_id' => null, 'fill_rate' => null, 'spending_rule' => 'projection', 'spending_amount' => null, 'spending_percent' => null, ...$overrides];
}

it('runs each strategy at its own outlook\'s inflation and market return', function () {
    $user = retiree();
    Profile::query()->onlyOwnedBy($user)->update(['inflation_rate' => 1, 'market_return_rate' => 6]);
    Holding::query()->onlyOwnedBy($user)->update(['follows_market' => true]);
    $gloomy = Outlook::factory()->create(['user_id' => $user->id, 'inflation_rate' => 4, 'market_return_rate' => 3]);
    WithdrawalStrategy::factory()->create(['user_id' => $user->id]);
    WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'outlook_id' => $gloomy->id]);

    $assumed = app(WithdrawalBoard::class)->for($user)['strategies']
        ->map(fn (array $strategy): array => [$strategy['assumptions']['inflation_rate'], $strategy['assumptions']['growth_rate']])
        ->all();

    expect($assumed)->toEqual([[1, 6], [4, 3]]);
});

/**
 * Rows are in today's dollars. An expense that follows the 10% holds
 * still in them; one at a fixed 0% would shrink to $21,818.
 */
it('grows an inflation-adjusted expense at the inflation in effect', function () {
    $user = retiree();
    Flow::query()->onlyOwnedBy($user)->update(['annual_growth_rate' => 0, 'is_inflation_adjusted' => true]);
    Profile::query()->onlyOwnedBy($user)->update(['inflation_rate' => 10]);
    $strategy = WithdrawalStrategy::factory()->create(['user_id' => $user->id]);

    expect(withdrawn($user, $strategy)['rows'][1]['expenses'])->toEqual(24_000);
});

/**
 * A year's $24,000 is drawn at mid-year, so it grows half a year (√1.1)
 * before it leaves, and the balance that opened the year grows the whole of it.
 */
it('draws a year\'s spending at mid-year', function () {
    $user = retiree();
    Holding::query()->onlyOwnedBy($user)->update(['annual_rate' => 10]);
    // Crypto pays no dividends, so the whole 10% is growth in price.
    Holding::query()->onlyOwnedBy($user)->where('type', 'brokerage')->update(['type' => 'crypto']);
    $strategy = WithdrawalStrategy::factory()->create(['user_id' => $user->id]);

    $first = withdrawn($user, $strategy)['rows'][0];

    expect($first['from_taxable'])->toEqual(24_000)
        ->and($first['taxable'])->toEqual(round(100_000 * 1.1 - 24_000 * sqrt(1.1)))
        ->and($first['traditional'])->toEqual(110_000);
});

/**
 * $36,000 of expenses against $12,000 of Social Security, the rest drawn from
 * traditional. Each dollar drawn past $19,000 lifts provisional income past
 * $25,000 and makes 50 cents of the benefit taxable: T = 24,000 + 10% of
 * (1.5T − 9,500 − 18,150), so $24,982 drawn, $2,991 of the benefit taxed and
 * $982 of tax. Taxing the flow's own 85% instead would have drawn $25,783.
 */
it('taxes more of Social Security as a draw from traditional adds to the year\'s income', function () {
    $user = retiree(monthlyExpenses: 3000);
    Flow::factory()->income('social_security')->create(['user_id' => $user->id, 'amount' => 1000, 'taxation' => 'income_only', 'taxed_portion' => 85]);
    $strategy = WithdrawalStrategy::factory()->ofKind('traditional_first')->create(['user_id' => $user->id]);

    $first = withdrawn($user, $strategy)['rows'][0];

    expect($first)->toMatchArray(['from_traditional' => 24_982.0, 'tax' => 982.0]);
});

/**
 * As on the Roth tab: the gain in what is sold is taxed as it is sold, and
 * crypto's 10% is all price. The year's $24,000 is drawn at mid-year from
 * $100,000 grown by √1.1.
 */
it('taxes the gain in what is sold from taxable savings, and what they pay out', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1960-01-01', 'retirement_age' => 65, 'life_expectancy' => 67, 'inflation_rate' => 0, 'filing_status' => 'single']);
    Holding::factory()->ofType('crypto')->create(['user_id' => $user->id, 'balance' => 100_000, 'annual_rate' => 10]);
    Holding::factory()->ofType('savings')->create(['user_id' => $user->id, 'balance' => 0, 'annual_rate' => 4]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 2000]);
    $strategy = WithdrawalStrategy::factory()->create(['user_id' => $user->id]);

    $first = withdrawn($user, $strategy)['rows'][0];

    expect($first['from_taxable'])->toEqual(24_000)
        ->and($first['realised_gain'])->toEqual(round(24_000 * (1 - 1 / sqrt(1.1))))
        ->and($first['savings_income'])->toEqual(0);

    // A savings account's interest is paid out, and taxed.
    Holding::query()->onlyOwnedBy($user)->where('type', 'savings')->update(['balance' => 500_000]);
    $withInterest = withdrawn($user, $strategy)['rows'][0];

    expect($withInterest['savings_income'])->toBeGreaterThan(0)
        ->and($withInterest['tax'])->toBeGreaterThan($first['tax']);
});

// Trying a retirement age and a claim

/** Someone of 60, planning to 75, paid until they retire, with a benefit to claim. */
function worker(): User
{
    $user = retiree();

    Profile::query()->onlyOwnedBy($user)->update(['birth_date' => '1966-01-15', 'retirement_age' => 67, 'life_expectancy' => 75, 'inflation_rate' => 2, 'ss_monthly_benefit' => 2000]);
    Flow::factory()->income('salary')->create(['user_id' => $user->id, 'amount' => 5000, 'annual_growth_rate' => 0]);

    return $user;
}

it('tries a retirement age in the strategy alone, exactly as the profile\'s would run', function () {
    $user = worker();
    $asEntered = WithdrawalStrategy::factory()->create(['user_id' => $user->id]);
    $early = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'retirement_age' => 62]);
    $before = withdrawn($user, $asEntered);
    $tried = withdrawn($user, $early);

    expect(collect($before['rows'])->firstWhere('is_retired', true)['age'])->toBe(67)
        ->and(collect($tried['rows'])->firstWhere('is_retired', true)['age'])->toBe(62)
        ->and($tried['rows'][1]['income'])->toBeGreaterThan(0)
        ->and($tried['rows'][2]['income'])->toBeLessThan($before['rows'][2]['income'])
        ->and(Profile::for($user)->retirement_age)->toBe(67);

    Profile::query()->onlyOwnedBy($user)->update(['retirement_age' => 62]);

    expect(withdrawn($user, $asEntered)['rows'])->toEqual($tried['rows']);
});

it('tries a claiming strategy without touching the income entered, exactly as applying it would run', function (bool $hasEarlier, bool $isInBucket) {
    $user = worker();
    Profile::query()->onlyOwnedBy($user)->update(['spouse_birth_date' => '1968-06-01', 'spouse_life_expectancy' => 75, 'spouse_ss_monthly_benefit' => 300, 'filing_status' => 'married_joint']);
    $outlook = Outlook::factory()->create(['user_id' => $user->id, 'inflation_rate' => 4]);

    if ($hasEarlier) {
        app(SocialSecurityFlows::class)->write($user, SocialSecurityStrategy::factory()->claimingAt(62)->create(['user_id' => $user->id]));
        $applied = Flow::query()->onlyOwnedBy($user)->where('name', 'Social Security')->sole();
        // An outlook that cuts the benefit to $6,000 in 2037 still does.
        OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $applied->id, 'overrides' => [2037 => 6000]]);

        if ($isInBucket) {
            $applied->update(['parent_id' => Flow::factory()->income('bucket')->create(['user_id' => $user->id, 'amount' => 0])->id]);
        }
    }

    $late = SocialSecurityStrategy::factory()->claimingAt(70)->create(['user_id' => $user->id, 'spouse_claim_age' => 65]);
    $asEntered = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'outlook_id' => $outlook->id]);
    $trying = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'outlook_id' => $outlook->id, 'social_security_strategy_id' => $late->id]);
    $records = fn (): array => Flow::query()->onlyOwnedBy($user)->orderBy('id')->get()->toArray();
    $before = $records();

    $tried = withdrawn($user, $trying);

    expect($records())->toEqual($before)
        ->and($tried['rows'])->not->toEqual(withdrawn($user, $asEntered)['rows']);

    app(SocialSecurityFlows::class)->write($user, $late);

    expect(withdrawn($user, $asEntered)['rows'])->toEqual($tried['rows']);
})->with([
    'none entered yet' => [false, false],
    'in place of one applied before' => [true, false],
    'in place of one inside a bucket' => [true, true],
]);

it('takes away the income a claim that pays nothing would replace', function () {
    $user = worker();
    $claiming = SocialSecurityStrategy::factory()->claimingAt(62)->create(['user_id' => $user->id]);
    app(SocialSecurityFlows::class)->write($user, $claiming);
    Profile::query()->onlyOwnedBy($user)->update(['ss_monthly_benefit' => 0]);
    $strategy = WithdrawalStrategy::factory()->create(['user_id' => $user->id, 'retirement_age' => 62, 'social_security_strategy_id' => $claiming->id]);

    // Only the interest and dividends on savings are left.
    $row = collect(withdrawn($user, $strategy)['rows'])->firstWhere('age', 70);

    expect($row['income'])->toEqual($row['savings_income']);
});

it('takes only a retirement age inside the plan, and a claiming strategy of the user\'s own', function () {
    $user = worker();
    $strategy = WithdrawalStrategy::factory()->create(['user_id' => $user->id]);
    $mine = SocialSecurityStrategy::factory()->create(['user_id' => $user->id]);
    $save = fn (array $with) => $this->actingAs($user)->patch(route('finance.retirement.withdrawals.update', $strategy), ['name' => 'Early', 'kind' => 'conventional', 'spending_rule' => 'projection', ...$with]);

    $save(['retirement_age' => 75])->assertSessionHasErrors('retirement_age');
    $save(['social_security_strategy_id' => SocialSecurityStrategy::factory()->create()->id])->assertSessionHasErrors('social_security_strategy_id');
    $save(['retirement_age' => 62, 'social_security_strategy_id' => $mine->id])->assertSessionHasNoErrors();

    expect($strategy->fresh())->retirement_age->toBe(62)->social_security_strategy_id->toBe($mine->id);

    // Back to the benefit entered when the claiming strategy goes.
    $mine->delete();

    expect($strategy->fresh()->social_security_strategy_id)->toBeNull();
});

it('adds, changes, copies and removes a strategy', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.retirement.withdrawals.store'), withdrawalPayload())->assertSessionHasNoErrors();

    $strategy = WithdrawalStrategy::query()->sole();
    expect($strategy->only(['user_id', 'name', 'kind', 'spending_rule']))->toBe(['user_id' => $user->id, 'name' => 'Mine', 'kind' => 'conventional', 'spending_rule' => 'projection']);

    $this->actingAs($user)->patch(route('finance.retirement.withdrawals.update', $strategy), withdrawalPayload(['spending_rule' => 'percent', 'spending_percent' => 3.5]))->assertSessionHasNoErrors();

    expect($strategy->fresh()->only(['spending_rule', 'spending_percent']))->toBe(['spending_rule' => 'percent', 'spending_percent' => 3.5]);

    $this->actingAs($user)->post(route('finance.retirement.withdrawals.duplicate', $strategy))->assertRedirect();

    expect(WithdrawalStrategy::query()->latest('id')->first()->only(['name', 'spending_percent']))->toBe(['name' => 'Mine copy', 'spending_percent' => 3.5]);

    $this->actingAs($user)->delete(route('finance.retirement.withdrawals.destroy', $strategy))->assertRedirect();

    $this->assertModelMissing($strategy);
});

it('refuses a strategy it cannot run', function (array $overrides, string $field, string $message) {
    $this->actingAs(User::factory()->create())
        ->post(route('finance.retirement.withdrawals.store'), withdrawalPayload($overrides))
        ->assertSessionHasErrors([$field => $message]);

    expect(WithdrawalStrategy::query()->count())->toBe(0);
})->with([
    'an order it does not know' => [['kind' => 'lottery'], 'kind', 'The selected kind is invalid.'],
    'a fixed amount with no amount' => [['spending_rule' => 'fixed'], 'spending_amount', 'Say how much to take each year.'],
    'a percentage with no percentage' => [['spending_rule' => 'percent'], 'spending_percent', 'Say what share of the balance to take each year.'],
    'a bracket that is not on the table' => [['kind' => 'bracket_fill', 'fill_rate' => 15], 'fill_rate', 'The selected fill rate is invalid.'],
]);

it('builds on one of the user\'s own projections only', function () {
    $theirs = Outlook::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('finance.retirement.withdrawals.store'), withdrawalPayload(['outlook_id' => $theirs->id]))
        ->assertSessionHasErrors('outlook_id');
});

it('starts with one strategy for each order', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.retirement.withdrawals.starters'))->assertRedirect();

    expect(WithdrawalStrategy::query()->onlyOwnedBy($user)->pluck('kind')->all())->toBe(['conventional', 'traditional_first', 'roth_first', 'proportional', 'bracket_fill']);
});

it('will not change, copy or remove another user\'s strategy', function (string $method, string $route) {
    $strategy = WithdrawalStrategy::factory()->create(['name' => 'Theirs']);

    $this->actingAs(User::factory()->create())->{$method}(route($route, $strategy), withdrawalPayload())->assertNotFound();

    expect(WithdrawalStrategy::query()->pluck('name')->all())->toBe(['Theirs']);
})->with([
    ['patch', 'finance.retirement.withdrawals.update'],
    ['post', 'finance.retirement.withdrawals.duplicate'],
    ['delete', 'finance.retirement.withdrawals.destroy'],
]);
