<?php

use App\Models\Finance\ConversionReportEntry;
use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Services\Finance\ConversionBoard;
use App\Services\Finance\OutlookBoard;
use App\Services\Finance\TaxBoard;
use App\Services\Finance\TaxCalculator;
use App\Services\Finance\WithdrawalBoard;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * A user paid $2,400 twice a month ($57,600 a year), with a traditional
 * 401(k) to pay into.
 *
 * @return array{0: User, 1: Flow, 2: Holding}
 */
function salaried(): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 3]);
    $job = Flow::factory()->income('salary')->create(['user_id' => $user->id, 'name' => 'Acme', 'amount' => 2400, 'frequency' => 'semimonthly', 'annual_growth_rate' => 0]);
    $plan = Holding::factory()->for($user)->retirement('traditional', '401k')->create(['name' => 'Acme 401(k)', 'monthly_contribution' => 0]);

    return [$user, $job, $plan];
}

/**
 * @return array<string, mixed>
 */
function linePayload(array $overrides = []): array
{
    return ['type' => 'federal_withholding', 'name' => null, 'basis' => 'per_paycheck', 'amount' => 300, 'account_id' => null, ...$overrides];
}

it('works a paycheck from gross to take-home, with benefits on top and never as income', function () {
    [$user, $job, $plan] = salaried();
    $add = fn (array $line) => $this->actingAs($user)->post(route('finance.paychecks.lines.store', $job), linePayload($line))->assertSessionHasNoErrors();

    $add(['type' => 'traditional_401k', 'basis' => 'percent', 'amount' => 10, 'account_id' => $plan->id]);
    $add(['type' => 'hsa', 'amount' => 100]);
    $add(['type' => 'federal_withholding', 'amount' => 300]);
    $add(['type' => 'life_insurance', 'basis' => 'annual', 'amount' => 240]);
    $add(['type' => 'employer_match', 'basis' => 'percent', 'amount' => 5, 'account_id' => $plan->id]);

    $this->actingAs($user)->get(route('finance.paychecks.show', $job))
        ->assertInertia(fn ($page) => $page
            ->component('Paycheck')
            ->where('summary.gross.per_paycheck', 2400)
            ->where('summary.before_tax.per_paycheck', 340)
            ->where('summary.taxes.per_paycheck', 300)
            ->where('summary.after_tax.per_paycheck', 10)
            ->where('summary.take_home.per_paycheck', 1750)
            ->where('summary.benefits.annual', 2880)
            ->where('summary.total_compensation.annual', 60480));

    // What is withheld shows on the income's row; the match counts nowhere as income.
    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            ->where('income.0.monthly_amount', 4800)
            ->where('income.0.withheld_monthly', 1300)
            ->where('cashflow.income', 4800));
});

it('knows the share of a paycheck its deductions take, withholding and benefits aside', function () {
    [, $job, $plan] = salaried();
    PaycheckLine::saveFor($job, ['type' => 'traditional_401k', 'basis' => 'percent', 'amount' => 10, 'account_id' => $plan->id]);
    PaycheckLine::saveFor($job, ['type' => 'medical', 'basis' => 'per_paycheck', 'amount' => 120]);
    PaycheckLine::saveFor($job, ['type' => 'federal_withholding', 'basis' => 'per_paycheck', 'amount' => 300]);
    PaycheckLine::saveFor($job, ['type' => 'employer_match', 'basis' => 'percent', 'amount' => 5, 'account_id' => $plan->id]);

    // 10%, plus $120 of a $2,400 paycheck.
    expect($job->fresh()->load('paycheckLines')->deduction_share)->toEqualWithDelta(0.15, 0.0001);
});

it('keeps a linked account\'s contribution in step with the lines paid into it', function () {
    [$user, $job, $plan] = salaried();
    $deferral = PaycheckLine::saveFor($job, ['type' => 'traditional_401k', 'basis' => 'percent', 'amount' => 10, 'account_id' => $plan->id]);
    $match = PaycheckLine::saveFor($job, ['type' => 'employer_match', 'basis' => 'percent', 'amount' => 5, 'account_id' => $plan->id]);

    expect($plan->fresh()->monthly_contribution)->toEqual(720);

    // A raise moves it.
    $job->revise(['amount' => 3000], 3);
    expect($plan->fresh()->monthly_contribution)->toEqual(900);

    // So does a line going, and the form cannot type over it while lines remain.
    $this->actingAs($user)->delete(route('finance.paychecks.lines.destroy', $match))->assertSessionHasNoErrors();
    expect($plan->fresh()->monthly_contribution)->toEqual(600);

    $this->actingAs($user)->get(route('finance.fleet.show', $plan))
        ->assertInertia(fn ($page) => $page->where('holding.set_by_payroll', true)->where('payroll.0.id', $deferral->id));

    // The job ending stops it.
    $this->actingAs($user)->delete(route('finance.flows.destroy', $job));
    expect($plan->fresh()->monthly_contribution)->toEqual(0)
        ->and(PaycheckLine::query()->count())->toBe(0);
});

it('refuses a line paid into an account of the wrong kind, or someone else\'s', function () {
    [$user, $job, $plan] = salaried();
    $hsa = Holding::factory()->for($user)->ofType('hsa')->create();
    $theirs = Holding::factory()->retirement('traditional', '401k')->create();

    $post = fn (array $line) => $this->actingAs($user)->post(route('finance.paychecks.lines.store', $job), linePayload($line));

    $post(['type' => 'roth_401k', 'account_id' => $plan->id])->assertSessionHasErrors('account_id');
    $post(['type' => 'traditional_401k', 'account_id' => $hsa->id])->assertSessionHasErrors('account_id');
    $post(['type' => 'traditional_401k', 'account_id' => $theirs->id])->assertSessionHasErrors('account_id');
    $post(['type' => 'federal_withholding', 'account_id' => $plan->id])->assertSessionHasErrors('account_id');
    $post(['type' => 'hsa', 'basis' => 'percent', 'amount' => 5])->assertSessionHasErrors('basis');

    expect(PaycheckLine::query()->count())->toBe(0);
});

it('keeps another user out of a paycheck and its lines', function () {
    [, $job] = salaried();
    $line = PaycheckLine::factory()->on($job)->create();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->get(route('finance.paychecks.show', $job))->assertNotFound();
    $this->actingAs($stranger)->post(route('finance.paychecks.lines.store', $job), linePayload())->assertNotFound();
    $this->actingAs($stranger)->patch(route('finance.paychecks.lines.update', $line), linePayload(['amount' => 1]))->assertNotFound();
    $this->actingAs($stranger)->delete(route('finance.paychecks.lines.destroy', $line))->assertNotFound();

    expect($line->fresh()->amount)->toEqual(100);
});

it('takes a wage\'s before-tax deductions out of what is taxed', function () {
    [$user, $job, $plan] = salaried();
    $profile = Profile::for($user);
    $before = app(TaxCalculator::class)->flowTaxFor($profile)(TaxCalculator::runRateAmounts(Flow::query()->with('paycheckLines')->get())['amounts'], 1.0, $profile->age);

    // A traditional 401(k) skips income tax, not Social Security and Medicare.
    PaycheckLine::saveFor($job, ['type' => 'traditional_401k', 'basis' => 'percent', 'amount' => 10, 'account_id' => $plan->id]);
    $after401k = app(TaxCalculator::class)->flowTaxFor($profile)(TaxCalculator::runRateAmounts(Flow::query()->with('paycheckLines')->get())['amounts'], 1.0, $profile->age);

    // An HSA skips both.
    PaycheckLine::saveFor($job, ['type' => 'hsa', 'basis' => 'annual', 'amount' => 2400]);
    $afterHsa = app(TaxCalculator::class)->flowTaxFor($profile)(TaxCalculator::runRateAmounts(Flow::query()->with('paycheckLines')->get())['amounts'], 1.0, $profile->age);

    expect($after401k['income'])->toBeLessThan($before['income'])
        ->and($after401k['payroll'])->toEqual($before['payroll'])
        ->and($afterHsa['income'])->toBeLessThan($after401k['income'])
        ->and($afterHsa['payroll'])->toEqualWithDelta($before['payroll'] - 2400 * 0.5 * 0.153, 0.01)
        ->and(TaxCalculator::splitWages('w2', 57600, 57600, ['income' => 0.1, 'both' => 2400 / 57600]))
        ->toEqualWithDelta(['w2' => 49440, TaxCalculator::PAYROLL_ONLY => 5760], 0.01)
        ->and(TaxCalculator::splitWages('self_employed', 1000, 1000, ['income' => 0.5, 'both' => 0]))->toBe(['self_employed' => 1000.0]);
});

it('projects a 401(k)\'s share of a wage as taxed for payroll alone', function () {
    [$user, $job, $plan] = salaried();
    PaycheckLine::saveFor($job, ['type' => 'traditional_401k', 'basis' => 'percent', 'amount' => 10, 'account_id' => $plan->id]);
    $board = app(OutlookBoard::class);
    $flows = Flow::query()->with('paycheckLines')->get();

    $year = $board->yearly($board->rows($flows, collect(), Profile::for($user)))[2027];

    expect($year['taxed'])->toEqualWithDelta(['w2' => 51840, TaxCalculator::PAYROLL_ONLY => 5760], 0.01)
        ->and($year['income'])->toEqualWithDelta(57600, 0.01);
});

/** What the first projected year of each retirement tab adds to taxable savings. */
function retirementTabSavings(User $user): array
{
    $withdrawal = WithdrawalStrategy::factory()->ofKind('conventional')->create(['user_id' => $user->id]);
    $conversion = ConversionStrategy::factory()->create(['user_id' => $user->id, 'kind' => 'none']);
    ConversionReportEntry::query()->create(['user_id' => $user->id, 'conversion_strategy_id' => $conversion->id]);

    return [
        'withdrawals' => app(WithdrawalBoard::class)->for($user)['strategies']->firstWhere('id', $withdrawal->id)['rows'][0]['taxable'],
        'conversions' => app(ConversionBoard::class)->for($user)['report'][0]['rows'][0]['taxable'],
    ];
}

it('does not make a year\'s income pay for an employer\'s match on the retirement tabs', function () {
    [$user, $job, $plan] = salaried();
    Profile::query()->update(['inflation_rate' => 0, 'withdrawal_growth_rate' => 0, 'conversion_growth_rate' => 0]);
    $before = retirementTabSavings($user);

    PaycheckLine::saveFor($job, ['type' => 'employer_match', 'basis' => 'percent', 'amount' => 5, 'account_id' => $plan->id]);

    expect($plan->fresh()->monthly_contribution)->toEqual(240)
        ->and(retirementTabSavings($user))->toEqual($before);
});

it('takes deductions that reach no account off what the retirement tabs save', function () {
    [$user, $job] = salaried();
    Profile::query()->update(['inflation_rate' => 0, 'withdrawal_growth_rate' => 0, 'conversion_growth_rate' => 0]);
    $before = retirementTabSavings($user);

    PaycheckLine::saveFor($job, ['type' => 'life_insurance', 'basis' => 'annual', 'amount' => 1200]);
    $after = retirementTabSavings($user);

    // An after-tax deduction, so the tax is what it was.
    expect($before['withdrawals'] - $after['withdrawals'])->toEqualWithDelta(1200, 1)
        ->and($before['conversions'] - $after['conversions'])->toEqualWithDelta(1200, 1);
});

it('counts a deduction paid into an account once, as its contribution', function () {
    [$user, $job, $plan] = salaried();
    Profile::query()->update(['inflation_rate' => 0, 'withdrawal_growth_rate' => 0, 'conversion_growth_rate' => 0]);
    $roth = Holding::factory()->for($user)->retirement('roth', '401k')->create(['monthly_contribution' => 0, 'balance' => 0]);
    $before = retirementTabSavings($user);

    PaycheckLine::saveFor($job, ['type' => 'roth_401k', 'basis' => 'annual', 'amount' => 2400, 'account_id' => $roth->id]);
    $after = retirementTabSavings($user);

    expect($before['withdrawals'] - $after['withdrawals'])->toEqualWithDelta(2400, 1)
        ->and($before['conversions'] - $after['conversions'])->toEqualWithDelta(2400, 1);
});

it('sets this year\'s estimate against what the paychecks withhold', function () {
    [$user, $job] = salaried();
    PaycheckLine::saveFor($job, ['type' => 'federal_withholding', 'amount' => 300]);
    PaycheckLine::saveFor($job, ['type' => 'social_security', 'basis' => 'percent', 'amount' => 6.2]);
    PaycheckLine::saveFor($job, ['type' => 'medicare', 'basis' => 'percent', 'amount' => 1.45]);

    $this->actingAs($user)->get(route('finance.taxes'))
        ->assertInertia(fn ($page) => $page
            ->component('Taxes')
            ->where('income.gross', 57600)
            ->where('comparison.0.paid', 7200)
            // Withheld at the statutory 7.65% against an estimate at the same rate.
            ->where('comparison.1.paid', 4406.4)
            ->where('comparison.1.estimated', 4406.4)
            ->where('comparison.1.difference', 0)
            ->where('jobs.0.paid', 11606.4)
            ->has('projection', TaxBoard::YEARS_AHEAD));
});

it('gives a paycheck only to a W-2 wage', function () {
    [$user, $job] = salaried();
    $contract = Flow::factory()->income('contract')->for($user)->create(['frequency' => 'quarterly']);
    $bonus = Flow::factory()->income('salary')->for($user)->create(['frequency' => 'once']);

    $this->actingAs($user)->get(route('finance.paychecks.show', $contract))->assertNotFound();
    $this->actingAs($user)->post(route('finance.paychecks.lines.store', $contract), linePayload())->assertNotFound();
    $this->actingAs($user)->get(route('finance.paychecks.show', $bonus))->assertOk();

    $this->actingAs($user)->get(route('finance.cashflow'))
        ->assertInertia(fn ($page) => $page
            ->where('income', fn ($incomes) => collect($incomes)->pluck('has_paycheck', 'id')->sortKeys()->all() == [$job->id => true, $contract->id => false, $bonus->id => true]));
});

it('will not let a wage with paycheck lines stop being a W-2 wage', function () {
    [$user, $job] = salaried();
    PaycheckLine::saveFor($job, ['type' => 'federal_withholding', 'amount' => 300]);

    $this->actingAs($user)->patch(route('finance.flows.update', $job), [
        'direction' => 'income', 'category' => 'contract', 'name' => 'Acme', 'amount' => 2400, 'frequency' => 'semimonthly',
        'annual_growth_rate' => 0, 'taxation' => 'self_employed', 'taxed_portion' => 100,
    ])->assertSessionHasErrors('taxation');

    expect($job->fresh()->taxation)->toBe('w2');
});

/** A $1,000 bonus with $296.50 withheld from it: 22% federal, 6.2% and 1.45%. */
function bonus(User $user, array $attributes = []): Flow
{
    $bonus = Flow::factory()->income('salary')->for($user)->create(['name' => 'Bonus', 'amount' => 1000, 'frequency' => 'once', 'starts_on' => '2026-09-15', ...$attributes]);

    foreach (['federal_withholding' => 220, 'social_security' => 62, 'medicare' => 14.5] as $type => $amount) {
        PaycheckLine::saveFor($bonus, ['type' => $type, 'basis' => 'per_paycheck', 'amount' => $amount]);
    }

    return $bonus;
}

it('takes what is withheld from a bonus off what reaches the bank, leaving its run rate at nothing', function () {
    [$user] = salaried();
    $bonus = bonus($user);

    $this->actingAs($user)->get(route('finance.paychecks.show', $bonus))
        ->assertInertia(fn ($page) => $page
            ->where('summary.gross.per_paycheck', 1000)
            ->where('summary.taxes.per_paycheck', 296.5)
            ->where('summary.take_home.per_paycheck', 703.5)
            ->where('flow.withheld_monthly', 0));

    expect(round($bonus->fresh()->take_home_share, 4))->toBe(0.7035);
});

it('counts what is withheld from a bonus once, in the year it is paid, in a bucket or out of one', function (string $paidOn, bool $isBucketed, float $federal) {
    [$user] = salaried();
    $bucket = $isBucketed ? Flow::factory()->income('bucket')->for($user)->create(['name' => 'Extras', 'amount' => 0, 'taxation' => null]) : null;
    bonus($user, ['starts_on' => $paidOn, 'parent_id' => $bucket?->id]);

    $taxes = app(TaxBoard::class)->for($user);

    expect($taxes['comparison'][0]['withheld'])->toBe($federal)
        ->and($taxes['jobs']->firstWhere('name', $isBucketed ? 'Extras' : 'Bonus')['paid'])->toBe($federal > 0 ? 296.5 : 0.0);
})->with([
    'this year' => ['2026-09-15', false, 220.0],
    'in a bucket' => ['2026-09-15', true, 220.0],
    'last year' => ['2025-09-15', false, 0.0],
]);

it('takes only plain tax amounts on one-time pay', function (array $line, string $error) {
    [$user] = salaried();
    $bonus = bonus($user);

    $this->actingAs($user)->post(route('finance.paychecks.lines.store', $bonus), linePayload($line))->assertSessionHasErrors($error);
    $this->actingAs($user)->patch(route('finance.paychecks.lines.update', $bonus->paycheckLines()->first()), linePayload($line))->assertSessionHasErrors($error);
})->with([
    'a deduction' => [['type' => 'hsa'], 'type'],
    'a benefit' => [['type' => 'employer_match'], 'type'],
    'a yearly amount' => [['basis' => 'annual'], 'basis'],
]);

it('will not let a wage with deductions become one-time pay', function (string $type, bool $isRefused) {
    [$user, $job] = salaried();
    PaycheckLine::saveFor($job, ['type' => $type, 'basis' => 'per_paycheck', 'amount' => 100]);

    $response = $this->actingAs($user)->patch(route('finance.flows.update', $job), [
        'direction' => 'income', 'category' => 'salary', 'name' => 'Acme', 'amount' => 2400, 'frequency' => 'once', 'starts_on' => '2026-09-15',
        'annual_growth_rate' => 0, 'taxation' => 'w2', 'taxed_portion' => 100, 'is_essential' => false,
    ]);

    $isRefused ? $response->assertSessionHasErrors('frequency') : $response->assertSessionHasNoErrors();
})->with([['hsa', true], ['federal_withholding', false]]);
