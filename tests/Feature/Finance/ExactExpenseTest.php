<?php

use App\Models\Finance\Actual;
use App\Models\Finance\Flow;
use App\Models\User;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * @return array<string, mixed>
 */
function exactPayload(array $overrides = []): array
{
    return [
        'direction' => 'expense',
        'category' => 'housing',
        'name' => 'Rent',
        'amount' => 2000,
        'frequency' => 'monthly',
        'annual_growth_rate' => 0,
        'taxed_portion' => 100,
        'is_essential' => true,
        'is_exact' => true,
        ...$overrides,
    ];
}

/**
 * The flow's recorded actuals, month => amount.
 *
 * @return array<string, float>
 */
function recordedMonths(Flow $flow): array
{
    return Actual::query()->where('flow_id', $flow->id)->orderBy('month')->get()
        ->mapWithKeys(fn (Actual $actual): array => [$actual->month->format('Y-m') => $actual->amount])
        ->all();
}

it('records an exact expense\'s planned amount as this month\'s actual, and no month still to come', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), exactPayload())->assertSessionHasNoErrors();

    expect(recordedMonths(Flow::query()->onlyOwnedBy($user)->sole()))->toBe(['2026-10' => 2000.0]);

    $this->get(route('finance.glance.month', ['year' => 2026, 'month' => 11]))
        ->assertInertia(fn ($page) => $page->where('month_glance.expenses.0.actual', null));
});

it('fills each month that has passed since an exact expense was last looked at', function () {
    $user = User::factory()->create();
    $flow = Flow::factory()->create(['user_id' => $user->id, 'amount' => 2000, 'is_exact' => true, 'exact_from' => '2026-10-01']);

    $this->travelTo('2026-12-15 09:00:00');

    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 12]))
        ->assertInertia(fn ($page) => $page->where('month_glance.expenses.0.actual', 2000));

    expect(recordedMonths($flow))->toBe(['2026-10' => 2000.0, '2026-11' => 2000.0, '2026-12' => 2000.0]);
});

it('leaves the months before a change of amount as they were, and moves this month with it', function () {
    $user = User::factory()->create();
    $flow = Flow::factory()->create(['user_id' => $user->id, 'category' => 'housing', 'amount' => 2000, 'is_exact' => true, 'exact_from' => '2026-10-01']);

    $this->travelTo('2026-12-15 09:00:00');

    $this->actingAs($user)->patch(route('finance.flows.update', $flow), exactPayload(['amount' => 2100]))->assertSessionHasNoErrors();

    expect(recordedMonths($flow))->toBe(['2026-10' => 2000.0, '2026-11' => 2000.0, '2026-12' => 2100.0]);
});

it('keeps a figure typed over this month when the amount changes', function () {
    $user = User::factory()->create();
    $flow = Flow::factory()->create(['user_id' => $user->id, 'category' => 'housing', 'amount' => 2000, 'is_exact' => true, 'exact_from' => '2026-10-01']);
    Actual::record($flow, now()->startOfMonth(), 1950);

    $this->actingAs($user)->patch(route('finance.flows.update', $flow), exactPayload(['amount' => 2100]))->assertSessionHasNoErrors();

    expect(recordedMonths($flow))->toBe(['2026-10' => 1950.0]);
});

it('leaves empty a month an exact expense plans nothing in', function () {
    $user = User::factory()->create();
    $flow = Flow::factory()->create(['user_id' => $user->id, 'amount' => 2000, 'is_exact' => true, 'exact_from' => '2026-10-01', 'ends_on' => '2026-10-31']);

    $this->travelTo('2026-11-15 09:00:00');
    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 11]))->assertOk();

    expect(recordedMonths($flow))->toBe(['2026-10' => 2000.0]);
});

it('stops recording once no longer exact, and starts again from the month it is marked anew', function () {
    $user = User::factory()->create();
    $flow = Flow::factory()->create(['user_id' => $user->id, 'category' => 'housing', 'amount' => 2000, 'is_exact' => true, 'exact_from' => '2026-10-01']);

    $this->actingAs($user)->patch(route('finance.flows.update', $flow), exactPayload(['is_exact' => false]))->assertSessionHasNoErrors();
    $this->travelTo('2026-12-15 09:00:00');
    $this->patch(route('finance.flows.update', $flow), exactPayload())->assertSessionHasNoErrors();

    expect(recordedMonths($flow))->toBe(['2026-10' => 2000.0, '2026-12' => 2000.0]);
});

it('never makes an income exact', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('finance.flows.store'), exactPayload(['direction' => 'income', 'category' => 'salary', 'taxation' => 'income_only']))
        ->assertSessionHasNoErrors();

    $income = Flow::query()->onlyOwnedBy($user)->sole();

    expect($income->is_exact)->toBeFalse()->and(recordedMonths($income))->toBe([]);
});

it('records an exact yearly bill whole in the month it lands, and nothing in the others', function () {
    $user = User::factory()->create();
    $flow = Flow::factory()->create(['user_id' => $user->id, 'amount' => 1200, 'frequency' => 'annual', 'schedule' => ['month' => 11, 'day' => 1], 'is_exact' => true, 'exact_from' => '2026-10-01']);

    $this->travelTo('2026-12-15 09:00:00');
    $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 12]))->assertOk();

    expect(recordedMonths($flow))->toBe(['2026-11' => 1200.0]);
});
