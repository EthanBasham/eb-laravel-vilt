<?php

use App\Models\Finance\Flow;
use App\Models\Finance\IncomeShift;
use App\Models\Finance\Profile;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\OutlookBoard;
use App\Services\Finance\TaxCalculator;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * A contractor paid $4,000 a quarter ($16,000 a year), at no growth.
 *
 * @return array{0: User, 1: Flow}
 */
function deferringContractor(): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 3]);
    $contract = Flow::factory()->income('contract')->for($user)->create(['name' => 'BRI', 'amount' => 4000, 'frequency' => 'quarterly']);

    return [$user, $contract];
}

/**
 * @return array<string, mixed>
 */
function shiftPayload(Flow $flow, array $overrides = []): array
{
    return ['flow_id' => $flow->id, 'from_year' => 2026, 'to_year' => 2027, 'amount' => 12000, 'notes' => null, ...$overrides];
}

it('records, changes and removes an income shift', function () {
    [$user, $contract] = deferringContractor();

    $this->actingAs($user)->post(route('finance.income-shifts.store'), shiftPayload($contract))->assertSessionHasNoErrors();
    $shift = IncomeShift::query()->sole();
    expect($shift)->user_id->toBe($user->id)->amount->toEqual(12000);

    $this->actingAs($user)->patch(route('finance.income-shifts.update', $shift), shiftPayload($contract, ['amount' => 16000]))->assertSessionHasNoErrors();
    expect($shift->fresh()->amount)->toEqual(16000);

    $this->actingAs($user)->delete(route('finance.income-shifts.destroy', $shift))->assertSessionHasNoErrors();
    expect(IncomeShift::query()->count())->toBe(0);
});

it('refuses a shift of an untaxed income, an expense, someone else\'s income or to the same year', function () {
    [$user, $contract] = deferringContractor();
    $gift = Flow::factory()->income('other_income')->for($user)->create(['taxation' => null]);
    $expense = Flow::factory()->for($user)->create();
    $theirs = Flow::factory()->income('contract')->create();

    foreach ([$gift, $expense, $theirs] as $flow) {
        $this->actingAs($user)->post(route('finance.income-shifts.store'), shiftPayload($flow))->assertSessionHasErrors('flow_id');
    }

    $this->actingAs($user)->post(route('finance.income-shifts.store'), shiftPayload($contract, ['to_year' => 2026]))->assertSessionHasErrors('to_year');

    expect(IncomeShift::query()->count())->toBe(0);
});

it('keeps another user out of a shift', function () {
    [, $contract] = deferringContractor();
    $shift = IncomeShift::factory()->of($contract)->create();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->patch(route('finance.income-shifts.update', $shift), shiftPayload($contract, ['amount' => 1]))->assertNotFound();
    $this->actingAs($stranger)->delete(route('finance.income-shifts.destroy', $shift))->assertNotFound();

    expect($shift->fresh()->amount)->toEqual(1000);
});

it('moves the tax on shifted pay into the year it is taxed, and leaves the cash where it arrives', function () {
    [$user, $contract] = deferringContractor();
    IncomeShift::factory()->of($contract)->create(['amount' => 12000]);

    $run = TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user), 2026);
    expect($run['amounts']['self_employed'])->toEqualWithDelta(4000, 0.01)
        ->and($run['shifted'])->toEqualWithDelta(-12000, 0.01);

    $board = app(OutlookBoard::class);
    $years = $board->yearly($board->rows(app(Fleet::class)->flows($user), collect(), Profile::for($user)));

    expect($years[2026]['taxed']['self_employed'])->toEqualWithDelta(4000, 0.01)
        ->and($years[2027]['taxed']['self_employed'])->toEqualWithDelta(28000, 0.01)
        ->and($years[2028]['taxed']['self_employed'])->toEqualWithDelta(16000, 0.01)
        ->and($years[2026]['income'])->toEqualWithDelta(16000, 0.01)
        ->and($years[2027]['income'])->toEqualWithDelta(16000, 0.01);

    $this->actingAs($user)->get(route('finance.taxes'))
        ->assertInertia(fn ($page) => $page
            ->where('income.shifted', -12000)
            ->where('income.untaxed', 0)
            ->where('shifts.0.flow_name', 'BRI')
            ->where('projection.1.total', fn ($total) => $total > $page->toArray()['props']['projection'][2]['total']));
});

it('moves the qualified business income the QBI deduction is figured on with the pay', function () {
    [$user, $contract] = deferringContractor();
    IncomeShift::factory()->of($contract)->create(['amount' => 12000]);

    expect(TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user), 2026)['kinds']['qualified_business'])->toEqualWithDelta(4000, 0.01);

    $board = app(OutlookBoard::class);
    $years = $board->yearly($board->rows(app(Fleet::class)->flows($user), collect(), Profile::for($user)));

    expect($years[2026]['kinds']['qualified_business'])->toEqualWithDelta(4000, 0.01)
        ->and($years[2027]['kinds']['qualified_business'])->toEqualWithDelta(28000, 0.01);
});

it('never takes a year\'s taxed income below nothing', function () {
    [$user, $contract] = deferringContractor();
    IncomeShift::factory()->of($contract)->create(['amount' => 50000]);

    expect(TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user), 2026)['amounts']['self_employed'])->toEqual(0.0);
});
