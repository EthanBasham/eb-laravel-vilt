<?php

use App\Models\Finance\Flow;
use App\Models\Finance\Profile;
use App\Models\Finance\TaxPayment;
use App\Models\User;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/** A contractor: $60,000 a year with nothing withheld. */
function contractor(): User
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 3]);
    Flow::factory()->income('contract')->for($user)->create(['amount' => 15000, 'frequency' => 'quarterly']);

    return $user;
}

/**
 * @return array<string, mixed>
 */
function paymentPayload(array $overrides = []): array
{
    return ['tax_year' => 2026, 'quarter' => 1, 'jurisdiction' => 'federal', 'paid_on' => '2026-04-14', 'amount' => 2500, 'notes' => null, ...$overrides];
}

it('records, changes and removes an estimated payment', function () {
    $user = contractor();

    $this->actingAs($user)->post(route('finance.tax-payments.store'), paymentPayload())->assertSessionHasNoErrors();
    $payment = TaxPayment::query()->sole();
    expect($payment)->user_id->toBe($user->id)->amount->toEqual(2500);

    $this->actingAs($user)->patch(route('finance.tax-payments.update', $payment), paymentPayload(['amount' => 2600, 'jurisdiction' => 'state']))->assertSessionHasNoErrors();
    expect($payment->fresh())->amount->toEqual(2600)->jurisdiction->toBe('state');

    $this->actingAs($user)->delete(route('finance.tax-payments.destroy', $payment))->assertSessionHasNoErrors();
    expect(TaxPayment::query()->count())->toBe(0);
});

it('refuses a payment that is not one', function () {
    $user = contractor();

    $this->actingAs($user)->post(route('finance.tax-payments.store'), paymentPayload(['amount' => 0, 'jurisdiction' => 'county', 'quarter' => 5]))
        ->assertSessionHasErrors(['amount', 'jurisdiction', 'quarter']);
});

it('keeps another user out of a payment', function () {
    $payment = TaxPayment::factory()->for(contractor())->create();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->patch(route('finance.tax-payments.update', $payment), paymentPayload(['amount' => 1]))->assertNotFound();
    $this->actingAs($stranger)->delete(route('finance.tax-payments.destroy', $payment))->assertNotFound();

    expect($payment->fresh()->amount)->toEqual(1000);
});

it('schedules what withholding leaves in quarters and counts this year\'s payments as paid', function () {
    $user = contractor();
    TaxPayment::factory()->for($user)->create(['quarter' => 1, 'amount' => 2500]);
    TaxPayment::factory()->for($user)->create(['quarter' => 2, 'jurisdiction' => 'state', 'amount' => 300, 'paid_on' => '2026-06-15']);
    // Last year's January payment: listed, not counted toward this year.
    TaxPayment::factory()->for($user)->create(['tax_year' => 2025, 'quarter' => 4, 'amount' => 9999, 'paid_on' => '2026-01-15']);

    $this->actingAs($user)->get(route('finance.taxes'))
        ->assertInertia(fn ($page) => $page
            ->where('comparison.0.paid', 2500)
            ->where('comparison.0.paid_by_hand', 2500)
            ->where('comparison.2.paid', 300)
            ->where('schedule.0.due_on', '2026-04-15')
            ->where('schedule.0.is_past', true)
            ->where('schedule.0.federal.paid', 2500)
            ->where('schedule.0.federal.due', fn ($due) => abs($due - $page->toArray()['props']['comparison'][0]['estimated'] / 4) < 0.01)
            ->where('schedule.1.state_local.paid', 300)
            ->where('schedule.3.due_on', '2027-01-15')
            ->has('payments', 3));
});
