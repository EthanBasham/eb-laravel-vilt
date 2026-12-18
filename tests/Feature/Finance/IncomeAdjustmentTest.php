<?php

use App\Models\Finance\Flow;
use App\Models\Finance\IncomeAdjustment;
use App\Models\Finance\Profile;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\GuestFleet;
use App\Services\Finance\OutlookBoard;
use App\Services\Finance\TaxCalculator;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * A salary of $5,000 a month, paid on the 1st, at no growth.
 *
 * @return array{0: User, 1: Flow}
 */
function adjustedEarner(): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 3]);
    $salary = Flow::factory()->income('salary')->for($user)->create(['name' => 'Salary', 'amount' => 5000, 'frequency' => 'monthly', 'schedule' => ['day' => 1], 'annual_growth_rate' => 0]);

    return [$user, $salary];
}

/**
 * @return array<string, mixed>
 */
function adjustmentPayload(Flow $flow, array $overrides = []): array
{
    return ['flow_id' => $flow->id, 'starts_on' => '2026-07-01', 'ends_on' => null, 'previous_amount' => 5000, 'amount' => 5250, 'notes' => 'Annual raise', ...$overrides];
}

it('records a raise that has started as the income\'s amount, and takes it back when the raise is changed', function () {
    [$user, $salary] = adjustedEarner();

    $this->actingAs($user)->post(route('finance.income-adjustments.store'), adjustmentPayload($salary))->assertSessionHasNoErrors();
    $adjustment = IncomeAdjustment::query()->sole();
    expect($adjustment)->user_id->toBe($user->id)->applied_at->not->toBeNull()
        ->and($salary->fresh()->amount)->toEqual(5250.0);

    $this->actingAs($user)->patch(route('finance.income-adjustments.update', $adjustment), adjustmentPayload($salary, ['amount' => 5400]))->assertSessionHasNoErrors();
    expect($salary->fresh()->amount)->toEqual(5400.0);

    // Moved to a day still to come, the income pays what it did before until then.
    $this->actingAs($user)->patch(route('finance.income-adjustments.update', $adjustment), adjustmentPayload($salary, ['starts_on' => '2027-01-01', 'amount' => 5400]))->assertSessionHasNoErrors();
    expect($salary->fresh()->amount)->toEqual(5000.0)->and($adjustment->fresh()->applied_at)->toBeNull();

    // Removing it is removing history: the amount stays.
    $this->actingAs($user)->delete(route('finance.income-adjustments.destroy', $adjustment))->assertSessionHasNoErrors();
    expect(IncomeAdjustment::query()->count())->toBe(0)->and($salary->fresh()->amount)->toEqual(5000.0);
});

it('leaves the amount alone for an earlier raise, a temporary change, or one already entered', function () {
    [$user, $salary] = adjustedEarner();
    IncomeAdjustment::factory()->of($salary)->create(['starts_on' => '2026-01-01', 'previous_amount' => 4800, 'amount' => 5000]);

    $this->actingAs($user)->post(route('finance.income-adjustments.store'), adjustmentPayload($salary, ['starts_on' => '2025-01-01', 'previous_amount' => 4600, 'amount' => 4800]))->assertSessionHasNoErrors();
    $this->actingAs($user)->post(route('finance.income-adjustments.store'), adjustmentPayload($salary, ['starts_on' => '2026-08-01', 'ends_on' => '2026-09-30', 'amount' => 4000]))->assertSessionHasNoErrors();

    expect($salary->fresh()->amount)->toEqual(5000.0)
        ->and(IncomeAdjustment::query()->whereNotNull('applied_at')->count())->toBe(2);
});

it('refuses a change to an expense, a one-time income or someone else\'s income', function () {
    [$user] = adjustedEarner();
    $bonus = Flow::factory()->income('contract')->for($user)->create(['frequency' => 'once']);
    $expense = Flow::factory()->for($user)->create();
    $theirs = Flow::factory()->income('salary')->create(['frequency' => 'monthly']);

    foreach ([$bonus, $expense, $theirs] as $flow) {
        $this->actingAs($user)->post(route('finance.income-adjustments.store'), adjustmentPayload($flow))->assertSessionHasErrors(['flow_id' => 'Pick one of your recurring incomes.']);
    }

    expect(IncomeAdjustment::query()->count())->toBe(0);
});

it('refuses an end before the start, no change at all, and a lasting cut to nothing', function () {
    [$user, $salary] = adjustedEarner();

    $this->actingAs($user)->post(route('finance.income-adjustments.store'), adjustmentPayload($salary, ['ends_on' => '2026-06-30']))
        ->assertSessionHasErrors(['ends_on' => 'End on or after the day it starts.']);
    $this->actingAs($user)->post(route('finance.income-adjustments.store'), adjustmentPayload($salary, ['amount' => 5000]))
        ->assertSessionHasErrors(['amount' => 'The pay after should differ from the pay before.']);
    $this->actingAs($user)->post(route('finance.income-adjustments.store'), adjustmentPayload($salary, ['amount' => 0]))
        ->assertSessionHasErrors(['amount' => 'A lasting change to nothing is the income ending: set its end date instead.']);

    // Unpaid leave for a while is fine.
    $this->actingAs($user)->post(route('finance.income-adjustments.store'), adjustmentPayload($salary, ['amount' => 0, 'ends_on' => '2026-07-31']))->assertSessionHasNoErrors();

    expect(IncomeAdjustment::query()->count())->toBe(1);
});

it('keeps another user out of a change', function () {
    [, $salary] = adjustedEarner();
    $adjustment = IncomeAdjustment::factory()->of($salary)->create();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->patch(route('finance.income-adjustments.update', $adjustment), adjustmentPayload($salary))->assertNotFound();
    $this->actingAs($stranger)->delete(route('finance.income-adjustments.destroy', $adjustment))->assertNotFound();

    expect(IncomeAdjustment::query()->count())->toBe(1);
});

// What lands

it('plans payments before a raise at the pay before, and a temporary cut in its days, on the glance pages', function () {
    [$user, $salary] = adjustedEarner();
    IncomeAdjustment::factory()->of($salary)->create(['starts_on' => '2026-07-01', 'previous_amount' => 4000, 'amount' => 5000]);
    IncomeAdjustment::factory()->of($salary)->create(['starts_on' => '2026-09-01', 'ends_on' => '2026-09-30', 'previous_amount' => 5000, 'amount' => 4000, 'applied_at' => null]);

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 6]))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('year_glance.months.5.income', 4000)
            ->where('year_glance.months.6.income', 5000)
            ->where('year_glance.months.8.income', 4000)
            ->where('year_glance.months.9.income', 5000)
            ->where('month_glance.income.0.planned', 4000));

    $flows = app(Fleet::class)->flows($user);

    // Six months at $4,000, five at $5,000, September at $4,000.
    expect(TaxCalculator::yearAmounts($flows, 2026)['amounts']['w2'])->toEqualWithDelta(53000, 0.01)
        ->and($flows->sole()->current_monthly_amount)->toEqualWithDelta(5000, 0.01);
});

it('pays a raise still to come from its day, and makes it the income\'s amount once the day comes', function () {
    [$user, $salary] = adjustedEarner();
    $this->actingAs($user)->post(route('finance.income-adjustments.store'), adjustmentPayload($salary, ['starts_on' => '2027-03-01', 'amount' => 5500]))->assertSessionHasNoErrors();

    expect($salary->fresh()->amount)->toEqual(5000.0);

    $board = app(OutlookBoard::class);
    $years = $board->yearly($board->rows(app(Fleet::class)->flows($user), collect(), Profile::for($user)));
    expect($years[2027]['income'])->toEqualWithDelta(2 * 5000 + 10 * 5500, 0.01)
        ->and($years[2028]['income'])->toEqualWithDelta(12 * 5500, 0.01);

    $this->travelTo('2027-03-02 09:00:00');
    $flows = app(Fleet::class)->flows($user);

    expect($salary->fresh()->amount)->toEqual(5500.0)
        ->and(IncomeAdjustment::query()->sole()->applied_at)->not->toBeNull()
        ->and($flows->sole()->landedIn(now()->setDate(2027, 2, 1)))->toEqualWithDelta(5000, 0.01)
        ->and($flows->sole()->landedIn(now()->setDate(2027, 3, 1)))->toEqualWithDelta(5500, 0.01);
});

// The income's own page

it('lists an income\'s changes, marks the month each starts, and sums up how far they have moved it', function () {
    [$user, $salary] = adjustedEarner();
    IncomeAdjustment::factory()->of($salary)->create(['starts_on' => '2024-10-01', 'previous_amount' => 4000, 'amount' => 4500]);
    IncomeAdjustment::factory()->of($salary)->create(['starts_on' => '2025-10-01', 'previous_amount' => 4500, 'amount' => 5000]);
    IncomeAdjustment::factory()->of($salary)->create(['starts_on' => '2026-08-01', 'ends_on' => '2026-08-31', 'previous_amount' => 5000, 'amount' => 4000, 'applied_at' => null]);

    $this->actingAs($user)->get(route('finance.incomes.show', $salary))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Income')
            ->has('adjustments', 3)
            ->where('adjustments.0.change_percent', 12.5)
            ->where('adjustments.2.is_temporary', true)
            ->where('months.7.landed', 4000)
            ->where('history.from', 4000)
            ->where('history.to', 5000)
            ->where('history.change_percent', 25)
            ->where('history.yearly_percent', 11.8));
});

it('copies an income\'s changes to the guest, scaled', function () {
    [$user, $salary] = adjustedEarner();
    IncomeAdjustment::factory()->of($salary)->create(['previous_amount' => 4000, 'amount' => 5000, 'notes' => 'Promotion']);
    $guest = User::factory()->create();

    app(GuestFleet::class)->copy($user, $guest, 0.5);

    expect(IncomeAdjustment::query()->onlyOwnedBy($guest)->sole())
        ->previous_amount->toEqual(2000.0)
        ->amount->toEqual(2500.0)
        ->notes->toBeNull();
});
