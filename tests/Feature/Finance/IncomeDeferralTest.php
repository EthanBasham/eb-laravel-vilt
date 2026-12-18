<?php

use App\Models\Finance\Flow;
use App\Models\Finance\IncomeDeferral;
use App\Models\Finance\Profile;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\OutlookBoard;
use App\Services\Finance\TaxCalculator;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * A contractor paid $4,000 a quarter (Mar, Jun, Sep, Dec), at no growth.
 *
 * @return array{0: User, 1: Flow}
 */
function deferredContractor(): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 3]);
    $contract = Flow::factory()->income('contract')->for($user)->create(['name' => 'BRI', 'amount' => 4000, 'frequency' => 'quarterly', 'annual_growth_rate' => 0]);

    return [$user, $contract];
}

/**
 * @return array<string, mixed>
 */
function deferralPayload(Flow $flow, array $overrides = []): array
{
    return ['flow_id' => $flow->id, 'from_month' => '2026-01', 'through_month' => '2026-11', 'paid_on' => '2026-12-31', 'notes' => null, ...$overrides];
}

it('records, changes and removes a deferral', function () {
    [$user, $contract] = deferredContractor();

    $this->actingAs($user)->post(route('finance.income-deferrals.store'), deferralPayload($contract))->assertSessionHasNoErrors();
    $deferral = IncomeDeferral::query()->sole();
    expect($deferral)->user_id->toBe($user->id)
        ->and($deferral->from_month->toDateString())->toBe('2026-01-01')
        ->and($deferral->through_month->toDateString())->toBe('2026-11-01');

    $this->actingAs($user)->patch(route('finance.income-deferrals.update', $deferral), deferralPayload($contract, ['paid_on' => '2027-01-15']))->assertSessionHasNoErrors();
    expect($deferral->fresh()->paid_on->toDateString())->toBe('2027-01-15');

    $this->actingAs($user)->delete(route('finance.income-deferrals.destroy', $deferral))->assertSessionHasNoErrors();
    expect(IncomeDeferral::query()->count())->toBe(0);
});

it('refuses a deferral of an expense, a one-time income or someone else\'s income', function () {
    [$user] = deferredContractor();
    $bonus = Flow::factory()->income('contract')->for($user)->create(['frequency' => 'once']);
    $expense = Flow::factory()->for($user)->create();
    $theirs = Flow::factory()->income('contract')->create(['frequency' => 'quarterly']);

    foreach ([$bonus, $expense, $theirs] as $flow) {
        $this->actingAs($user)->post(route('finance.income-deferrals.store'), deferralPayload($flow))->assertSessionHasErrors('flow_id');
    }

    expect(IncomeDeferral::query()->count())->toBe(0);
});

it('refuses months out of order, a payment before the last month held, and months already held', function () {
    [$user, $contract] = deferredContractor();
    $held = IncomeDeferral::factory()->of($contract)->create(['from_month' => '2026-01-01', 'through_month' => '2026-06-01', 'paid_on' => '2026-06-30']);

    $this->actingAs($user)->post(route('finance.income-deferrals.store'), deferralPayload($contract, ['from_month' => '2026-09', 'through_month' => '2026-08']))->assertSessionHasErrors('through_month');
    $this->actingAs($user)->post(route('finance.income-deferrals.store'), deferralPayload($contract, ['from_month' => '2026-07', 'paid_on' => '2026-10-31']))->assertSessionHasErrors('paid_on');
    $this->actingAs($user)->post(route('finance.income-deferrals.store'), deferralPayload($contract, ['from_month' => '2026-06']))->assertSessionHasErrors('from_month');

    // Its own months are no overlap when it is the one being changed.
    $this->actingAs($user)->patch(route('finance.income-deferrals.update', $held), deferralPayload($contract, ['through_month' => '2026-09', 'paid_on' => '2026-09-30']))->assertSessionHasNoErrors();

    expect(IncomeDeferral::query()->count())->toBe(1);
});

it('keeps another user out of a deferral', function () {
    [, $contract] = deferredContractor();
    $deferral = IncomeDeferral::factory()->of($contract)->create();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->patch(route('finance.income-deferrals.update', $deferral), deferralPayload($contract))->assertNotFound();
    $this->actingAs($stranger)->delete(route('finance.income-deferrals.destroy', $deferral))->assertNotFound();

    expect(IncomeDeferral::query()->count())->toBe(1);
});

it('lands the held payments together on the day paid, on both glance views', function () {
    [$user, $contract] = deferredContractor();
    IncomeDeferral::factory()->of($contract)->create(['from_month' => '2026-01-01', 'through_month' => '2026-11-01', 'paid_on' => '2026-12-31']);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 12]))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('year_glance.months.2.income', 0)
            ->where('year_glance.months.8.income', 0)
            ->where('year_glance.months.11.income', 16000)
            ->where('year_glance.summary.income', 16000)
            ->where('month_glance.income.0.planned', 16000));

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 9]))
        ->assertInertia(fn ($page) => $page->where('month_glance.income', []));

    // The year after lands on its usual schedule.
    expect($contract->fresh()->landedIn(now()->setDate(2027, 3, 1)))->toEqual(4000.0);
});

it('moves the cash and the tax of pay held into the next year, and leaves the run rate alone', function () {
    [$user, $contract] = deferredContractor();
    IncomeDeferral::factory()->of($contract)->create(['from_month' => '2026-10-01', 'through_month' => '2026-12-01', 'paid_on' => '2027-01-15']);
    $flows = app(Fleet::class)->flows($user);

    expect(TaxCalculator::yearAmounts($flows, 2026)['amounts']['self_employed'])->toEqualWithDelta(12000, 0.01)
        ->and(TaxCalculator::yearAmounts($flows, 2027)['amounts']['self_employed'])->toEqualWithDelta(20000, 0.01);

    $board = app(OutlookBoard::class);
    $years = $board->yearly($board->rows($flows, collect(), Profile::for($user)));

    expect($years[2026]['income'])->toEqualWithDelta(12000, 0.01)
        ->and($years[2027]['income'])->toEqualWithDelta(20000, 0.01)
        ->and($years[2028]['income'])->toEqualWithDelta(16000, 0.01)
        ->and($flows->sole()->current_monthly_amount)->toEqualWithDelta(16000 / 12, 0.01);
});

// The income's own page

it('shows a recurring income\'s year month by month, with what its deferrals hold and when it is paid', function () {
    [$user, $contract] = deferredContractor();
    IncomeDeferral::factory()->of($contract)->create(['from_month' => '2026-01-01', 'through_month' => '2026-11-01', 'paid_on' => '2026-12-31']);

    $this->actingAs($user)->get(route('finance.incomes.show', $contract))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Income')
            ->where('year', 2026)
            ->where('months.2.landed', 0)
            ->where('months.2.held', 4000)
            ->where('months.2.held_until', '2026-12-31')
            ->where('months.11.landed', 16000)
            ->where('summary.landed', 16000)
            ->where('summary.held', 12000)
            ->where('summary.run_rate', 16000)
            ->where('summary.next.on', '2026-12-31')
            ->where('deferrals.0.held', 12000));

    $this->actingAs($user)->get(route('finance.incomes.show', [$contract, 'year' => 2027]))
        ->assertInertia(fn ($page) => $page->where('year', 2027)->where('months.2.landed', 4000)->where('summary.held', 0));
});

it('has no page for a one-time income, a bucket, an expense or someone else\'s income', function () {
    [$user] = deferredContractor();
    $flows = [
        Flow::factory()->income('contract')->for($user)->create(['frequency' => 'once']),
        Flow::factory()->income('bucket')->for($user)->create(['amount' => 0, 'frequency' => 'monthly']),
        Flow::factory()->for($user)->create(),
        Flow::factory()->income('contract')->create(['frequency' => 'quarterly']),
    ];

    foreach ($flows as $flow) {
        $this->actingAs($user)->get(route('finance.incomes.show', $flow))->assertNotFound();
    }
});

it('goes back to Income & expenses when an income is removed from its own page', function () {
    [$user, $contract] = deferredContractor();

    $this->actingAs($user)->from(route('finance.incomes.show', $contract))
        ->delete(route('finance.flows.destroy', $contract))
        ->assertRedirect(route('finance.cashflow'));

    expect(Flow::query()->count())->toBe(0);
});
