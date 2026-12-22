<?php

use App\Models\Finance\Actual;
use App\Models\Finance\Flow;
use App\Models\User;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * What a new term of an expense is posted as: the form's fields, starting
 * on a day.
 *
 * @return array<string, mixed>
 */
function termPayload(Flow $term, array $overrides = []): array
{
    return [
        'direction' => 'expense',
        'category' => $term->category,
        'name' => $term->name,
        'amount' => $term->amount,
        'frequency' => $term->frequency,
        'schedule' => $term->schedule,
        'annual_growth_rate' => 0,
        'taxed_portion' => 100,
        'is_essential' => $term->is_essential,
        'is_exact' => (bool) $term->is_exact,
        'parent_id' => $term->parent_id,
        ...$overrides,
    ];
}

/**
 * Each term's recorded months, month => amount.
 *
 * @return array<string, float>
 */
function recordedFor(Flow $flow): array
{
    return Actual::query()->where('flow_id', $flow->id)->orderBy('month')->get()
        ->mapWithKeys(fn (Actual $actual): array => [$actual->month->format('Y-m') => $actual->amount])
        ->all();
}

it('records a price change as a new term, ending the old one the day before and handing over the months after it', function () {
    $user = User::factory()->create();
    $internet = Flow::factory()->for($user)->create(['name' => 'Internet', 'amount' => 70.34, 'schedule' => ['day' => 15]]);
    foreach (['2026-06' => 65.0, '2026-07' => 65.0, '2026-08' => 70.34, '2026-09' => 70.34] as $month => $amount) {
        Actual::query()->create(['user_id' => $user->id, 'flow_id' => $internet->id, 'month' => "{$month}-01", 'amount' => $amount]);
    }

    // Typed over with the new price already: what it cost until then is given back.
    $this->actingAs($user)->post(route('finance.expense-terms.store', $internet), termPayload($internet, ['starts_on' => '2026-08-01', 'previous_amount' => 65]))
        ->assertSessionHasNoErrors();

    $next = Flow::query()->whereKeyNot($internet->id)->sole();
    expect($internet->fresh())->ends_on->toDateString()->toBe('2026-07-31')->amount->toEqual(65.0)
        ->and($next)->series_id->toBe($internet->id)->starts_on->toDateString()->toBe('2026-08-01')->amount->toEqual(70.34)
        ->and(recordedFor($internet))->toBe(['2026-06' => 65.0, '2026-07' => 65.0])
        ->and(recordedFor($next))->toBe(['2026-08' => 70.34, '2026-09' => 70.34]);
});

it('moves to another frequency, and lets an exact expense fill its months at the new term\'s amount', function () {
    $this->travelTo('2026-03-10 09:00:00');
    $user = User::factory()->create();
    $climb = Flow::factory()->for($user)->create(['name' => 'Climbing', 'amount' => 82.31, 'schedule' => ['day' => 5], 'is_exact' => true, 'exact_from' => '2026-01-01']);
    $this->travelTo('2026-06-10 09:00:00');

    $this->actingAs($user)->post(route('finance.expense-terms.store', $climb), termPayload($climb, ['amount' => 865.93, 'frequency' => 'annual', 'schedule' => ['month' => 5, 'day' => 18], 'starts_on' => '2026-05-18']))
        ->assertSessionHasNoErrors();

    $annual = Flow::query()->whereKeyNot($climb->id)->sole();
    // May's 5th still landed on the old term; the filled-in June is gone with it.
    expect(recordedFor($climb))->toBe(['2026-01' => 82.31, '2026-02' => 82.31, '2026-03' => 82.31, '2026-04' => 82.31, '2026-05' => 82.31])
        ->and($annual->exact_from->toDateString())->toBe('2026-01-01')
        ->and(recordedFor($annual))->toBe(['2026-05' => 865.93]);

    $this->get(route('finance.expenses.show', $climb))->assertInertia(fn ($page) => $page
        ->component('Expense')
        ->where('expense.id', $annual->id)
        ->where('terms.0.id', $annual->id)
        ->where('terms.0.frequency_changed', true)
        ->where('terms.0.change_percent', -12.33)
        ->where('terms.0.yearly_change', -121.79)
        ->where('years.0.months.0.month', '2026-05')
        ->where('years.0.months.0.actual', 948.24)
        ->where('years.0.months.0.change', 865.93)
        ->where('summary.recent_total', 1277.48)
        ->where('summary.running_months', 12)
    );
});

it('stops an expense and restarts it on a cheaper plan after a break', function () {
    $user = User::factory()->create();
    $netflix = Flow::factory()->for($user)->create(['name' => 'Netflix', 'amount' => 19.70, 'schedule' => ['day' => 30]]);

    $this->actingAs($user)->put(route('finance.expense-terms.stop', $netflix), ['ends_on' => '2026-05-30'])->assertSessionHasNoErrors();
    expect($netflix->fresh()->ends_on->toDateString())->toBe('2026-05-30');

    $this->get(route('finance.expenses.show', $netflix))->assertInertia(fn ($page) => $page->where('status', ['state' => 'stopped', 'on' => '2026-05-30']));

    $this->post(route('finance.expense-terms.store', $netflix), termPayload($netflix, ['amount' => 9.84, 'schedule' => ['day' => 10], 'starts_on' => '2026-09-10']))
        ->assertSessionHasNoErrors();
    $cheaper = Flow::query()->whereKeyNot($netflix->id)->sole();

    expect($netflix->fresh()->ends_on->toDateString())->toBe('2026-05-30')
        ->and($cheaper)->series_id->toBe($netflix->id)->ends_on->toBeNull();

    $this->get(route('finance.expenses.show', $netflix))->assertInertia(fn ($page) => $page
        ->where('status.state', 'running')
        ->where('terms.0.break_months', 3)
        ->where('terms.0.change_percent', -50.05)
    );
});

it('refuses a term that starts before the latest one, a stop before it began, and another user\'s expense', function () {
    $user = User::factory()->create();
    $gym = Flow::factory()->for($user)->create(['starts_on' => '2026-03-01']);
    $theirs = Flow::factory()->create();

    $this->actingAs($user)->post(route('finance.expense-terms.store', $gym), termPayload($gym, ['starts_on' => '2026-03-01']))
        ->assertSessionHasErrors(['starts_on' => 'Start after the latest term, which began Mar 1, 2026.']);
    $this->put(route('finance.expense-terms.stop', $gym), ['ends_on' => '2026-02-01'])
        ->assertSessionHasErrors('ends_on');
    $this->post(route('finance.expense-terms.store', $theirs), termPayload($theirs, ['starts_on' => '2026-11-01']))->assertNotFound();
    $this->get(route('finance.expenses.show', $theirs))->assertNotFound();

    expect(Flow::query()->count())->toBe(2)->and($gym->fresh()->ends_on)->toBeNull();
});

it('puts earlier records of the same expense into its history, but not ones that overlap it', function () {
    $user = User::factory()->create();
    $household = Flow::factory()->for($user)->create(['category' => 'household', 'name' => 'Household expenses']);
    $old = Flow::factory()->for($user)->create(['parent_id' => $household->id, 'name' => 'Netflix', 'amount' => 19.70, 'ends_on' => '2026-05-30']);
    $new = Flow::factory()->for($user)->create(['parent_id' => $household->id, 'name' => 'Netflix', 'amount' => 9.84, 'starts_on' => '2026-09-10']);
    $overlapping = Flow::factory()->for($user)->create(['parent_id' => $household->id, 'name' => 'Peacock', 'starts_on' => '2026-05-01']);

    $this->actingAs($user)->get(route('finance.expenses.show', $new))->assertInertia(fn ($page) => $page
        ->where('candidates.0.id', $old->id)
        ->where('candidates', fn ($candidates) => collect($candidates)->pluck('id')->doesntContain($overlapping->id))
    );

    $this->post(route('finance.expense-terms.join', $new), ['flow_ids' => [$overlapping->id]])->assertSessionHasErrors('flow_ids');
    $this->post(route('finance.expense-terms.join', $new), ['flow_ids' => [$old->id]])->assertSessionHasNoErrors();

    expect($old->fresh()->series_id)->toBe($new->id);

    // Household expenses lists it once, by the term running today.
    $this->get(route('finance.household'))->assertInertia(fn ($page) => $page
        ->where('households.0.items', fn ($items) => collect($items)->pluck('id')->sort()->values()->all() === [$new->id, $overlapping->id])
    );
});

it('hands the history on when its first term is taken out or removed', function () {
    $user = User::factory()->create();
    $first = Flow::factory()->for($user)->create(['ends_on' => '2026-01-31']);
    $second = Flow::factory()->for($user)->create(['series_id' => $first->id, 'starts_on' => '2026-02-01', 'ends_on' => '2026-05-31']);
    $third = Flow::factory()->for($user)->create(['series_id' => $first->id, 'starts_on' => '2026-06-01']);

    $this->actingAs($user)->delete(route('finance.expense-terms.destroy', $first))->assertSessionHasNoErrors();

    expect($first->fresh()->series_id)->toBeNull()
        ->and($second->fresh()->series_id)->toBeNull()
        ->and($third->fresh()->series_id)->toBe($second->id);

    $this->from(route('finance.expenses.show', $second))->delete(route('finance.flows.destroy', $second))
        ->assertRedirect(route('finance.expenses.show', $third));

    expect($third->fresh()->series_id)->toBeNull();
});
