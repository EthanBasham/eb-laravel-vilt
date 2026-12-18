<?php

use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\OutlookBoard;
use App\Services\Finance\TaxCalculator;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * A house let for $2,000 a month, with a $12,000 mortgage at 12% whose
 * $120 payment covers only its interest: $1,440 a year, every year.
 *
 * @return array{0: User, 1: Holding, 2: Flow}
 */
function letHouse(bool $inFlotilla = false): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 3]);

    $flotilla = $inFlotilla ? Flotilla::factory()->for($user)->create(['name' => '9 Oak Ln']) : null;
    $house = Holding::factory()->for($user)->ofType('real_estate')->create(['name' => '9 Oak Ln', 'balance' => 250000, 'flotilla_id' => $flotilla?->id]);
    Holding::factory()->for($user)->liability()->create([
        'name' => '9 Oak Ln mortgage', 'balance' => 12000, 'annual_rate' => 12, 'monthly_contribution' => 120,
        'secured_by_id' => $inFlotilla ? null : $house->id, 'flotilla_id' => $flotilla?->id,
    ]);
    $rent = Flow::factory()->income('rental')->for($user)->create(['name' => 'Oak rent', 'amount' => 2000, 'holding_id' => $house->id]);

    return [$user, $house, $rent];
}

it('works out a loan\'s interest year by year as its payments pay it down', function () {
    $interestOnly = Holding::factory()->liability()->make(['balance' => 12000, 'annual_rate' => 12, 'monthly_contribution' => 120]);
    $nearlyPaid = Holding::factory()->liability()->make(['balance' => 1200, 'annual_rate' => 12, 'monthly_contribution' => 1000]);

    expect($interestOnly->interestByYear(2028))->toEqual([2026 => 1440.0, 2027 => 1440.0, 2028 => 1440.0])
        ->and($nearlyPaid->interestByYear(2027))->toEqual([2026 => 14.12, 2027 => 0.0]);
});

it('taxes a rental\'s rent less its expenses and mortgage interest', function (bool $inFlotilla) {
    [$user, $house, $rent] = letHouse($inFlotilla);
    Flow::factory()->for($user)->create(['category' => 'management', 'amount' => 0, 'percent_of_id' => $rent->id, 'percent' => 10, 'holding_id' => $house->id]);
    Flow::factory()->for($user)->create(['category' => 'maintenance', 'amount' => 100, 'holding_id' => $house->id]);
    // Its principal is not deductible; the interest comes from the loan.
    Flow::factory()->for($user)->create(['category' => 'debt', 'amount' => 120, 'holding_id' => $house->id]);
    // Not the house's.
    Flow::factory()->for($user)->create(['category' => 'food', 'amount' => 500]);

    $run = TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user));

    expect($run['amounts']['income_only'])->toEqualWithDelta(24000 - 2400 - 1200 - 1440, 0.01)
        ->and($run['rental_deductions'])->toEqualWithDelta(5040, 0.01);

    $board = app(OutlookBoard::class);
    $year = $board->yearly($board->rows(app(Fleet::class)->flows($user), collect(), Profile::for($user)))[2027];

    expect($year['taxed']['income_only'])->toEqualWithDelta(24000 - 2400 - 1200 - 1440, 0.01)
        ->and($year['income'])->toEqualWithDelta(24000, 0.01);
})->with(['secured by the house' => false, 'in a flotilla' => true]);

it('never takes a rental\'s expenses past its rent, or off other income', function () {
    [$user, $house] = letHouse();
    Flow::factory()->for($user)->create(['category' => 'maintenance', 'amount' => 5000, 'holding_id' => $house->id]);
    Flow::factory()->income('pension')->for($user)->create(['amount' => 1000]);

    expect(TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user))['amounts']['income_only'])->toEqualWithDelta(12000, 0.01);
});

it('shows the rental deductions on the Taxes page', function () {
    [$user, $house] = letHouse();
    Flow::factory()->for($user)->create(['category' => 'maintenance', 'amount' => 100, 'holding_id' => $house->id]);

    $this->actingAs($user)->get(route('finance.taxes'))
        ->assertInertia(fn ($page) => $page
            ->where('income.rental_deductions', 2640)
            ->where('income.untaxed', 0));
});

it('depreciates a rental in a flotilla from its purchase, in the estimate and the projection alike', function () {
    [$user, $house] = letHouse(inFlotilla: true);
    // $275,000 of building, a year over 27.5 years: $10,000; 2026 from mid-March, 9.5 months.
    $house->flotilla->update(['purchase_price' => 343750, 'land_percent' => 20, 'purchased_on' => '2026-03-10']);

    expect(TaxCalculator::yearAmounts(app(Fleet::class)->flowLeaves(app(Fleet::class)->flows($user)), 2026)['rental_deductions'])->toEqualWithDelta(1440 + 10000 * 9.5 / 12, 0.01);

    $board = app(OutlookBoard::class);
    $year = $board->yearly($board->rows(app(Fleet::class)->flows($user), collect(), Profile::for($user)))[2027];

    expect($year['taxed']['income_only'])->toEqualWithDelta(24000 - 1440 - 10000, 0.01);
});

it('never takes depreciation past the rent', function () {
    [$user, $house] = letHouse(inFlotilla: true);
    $house->flotilla->update(['purchase_price' => 2000000, 'land_percent' => 0, 'purchased_on' => '2020-01-01']);
    Flow::factory()->income('pension')->for($user)->create(['amount' => 1000]);

    expect(TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user))['amounts']['income_only'])->toEqualWithDelta(12000, 0.01);
});

it('depreciates nothing without a purchase recorded, or for a house in no flotilla', function (bool $inFlotilla) {
    [$user] = letHouse($inFlotilla);

    expect(TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user))['rental_deductions'])->toEqualWithDelta(1440, 0.01);
})->with(['secured by the house' => false, 'in a flotilla' => true]);
