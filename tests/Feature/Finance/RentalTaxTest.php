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

it('keeps a passive investor\'s rental expenses off other income', function () {
    [$user, $house] = letHouse();
    Profile::for($user)->update(['rental_losses' => 'passive']);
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

it('keeps a passive investor\'s depreciation off other income', function () {
    [$user, $house] = letHouse(inFlotilla: true);
    Profile::for($user)->update(['rental_losses' => 'passive']);
    $house->flotilla->update(['purchase_price' => 2000000, 'land_percent' => 0, 'purchased_on' => '2020-01-01']);
    Flow::factory()->income('pension')->for($user)->create(['amount' => 1000]);

    expect(TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user))['amounts']['income_only'])->toEqualWithDelta(12000, 0.01);
});

it('depreciates nothing without a purchase recorded, or for a house in no flotilla', function (bool $inFlotilla) {
    [$user] = letHouse($inFlotilla);

    expect(TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user))['rental_deductions'])->toEqualWithDelta(1440, 0.01);
})->with(['secured by the house' => false, 'in a flotilla' => true]);

/**
 * letHouse() with $5,000 a month of upkeep and a $1,000 monthly pension:
 * $61,440 of deductions against $24,000 of rent, a $37,440 loss.
 *
 * @return array{0: User, 1: Holding, 2: Flow}
 */
function losingHouse(string $treatment): array
{
    [$user, $house, $rent] = letHouse();
    Profile::for($user)->update(['rental_losses' => $treatment]);
    Flow::factory()->for($user)->create(['category' => 'maintenance', 'amount' => 5000, 'holding_id' => $house->id]);
    Flow::factory()->income('pension')->for($user)->create(['amount' => 1000]);

    return [$user, $house, $rent];
}

it('takes a rental loss off other income as far as the treatment allows, and carries the rest', function (string $treatment, float $taxed, float $loss, float $suspended) {
    [$user] = losingHouse($treatment);

    $run = TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user));

    expect($run['amounts']['income_only'])->toEqualWithDelta($taxed, 0.01)
        ->and($run['rental_loss'])->toEqualWithDelta($loss, 0.01)
        ->and($run['suspended_losses'])->toEqualWithDelta($suspended, 0.01);
})->with([
    // The full $25,000 allowance on $12,000 of income.
    'actively managed' => ['active', 12000 - 25000, 25000, 12440],
    'a real estate professional' => ['professional', 12000 - 37440, 37440, 0],
    'a passive investor' => ['passive', 12000, 0, 37440],
]);

it('phases the allowance out on the household\'s income', function () {
    [$user] = losingHouse('active');
    Flow::factory()->income('other_income')->for($user)->create(['amount' => 118000, 'frequency' => 'annual']);

    // $130,000 of other income: $25,000 less half of the $30,000 over $100,000.
    expect(TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user))['rental_loss'])->toEqualWithDelta(10000, 0.01);
});

it('sets one rental\'s loss against another\'s rent before other income', function () {
    [$user, $house] = losingHouse('passive');
    $other = Holding::factory()->for($user)->ofType('real_estate')->create(['name' => '3 Elm St', 'balance' => 200000]);
    Flow::factory()->income('rental')->for($user)->create(['amount' => 1000, 'holding_id' => $other->id]);

    $run = TaxCalculator::runRateAmounts(app(Fleet::class)->flows($user));

    expect($run['amounts']['income_only'])->toEqualWithDelta(12000, 0.01)
        ->and($run['suspended_losses'])->toEqualWithDelta(37440 - 12000, 0.01);
});

it('carries a suspended loss into later years of a projection', function () {
    [$user, $house] = letHouse();
    Profile::for($user)->update(['rental_losses' => 'passive']);
    // A new roof in 2027: $30,000 against $22,560 of rent left that year.
    Flow::factory()->for($user)->create(['category' => 'maintenance', 'amount' => 30000, 'frequency' => 'once', 'starts_on' => '2027-06-01', 'holding_id' => $house->id]);

    $board = app(OutlookBoard::class);
    $years = $board->yearly($board->rows(app(Fleet::class)->flows($user), collect(), Profile::for($user)));

    expect($years[2027]['taxed']['income_only'])->toEqualWithDelta(0, 0.01)
        ->and($years[2027]['suspended_losses'])->toBeGreaterThan(0)
        ->and($years[2028]['suspended_losses'])->toEqualWithDelta(0, 0.01)
        ->and($years[2028]['taxed']['income_only'])->toBeLessThan($years[2029]['taxed']['income_only'] - 6000);
});

it('shows a rental loss taken off other income on the Taxes page', function () {
    [$user] = losingHouse('active');

    $this->actingAs($user)->get(route('finance.taxes'))
        ->assertInertia(fn ($page) => $page
            ->where('income.rental_loss', 25000)
            ->where('income.suspended_losses', fn ($suspended) => $suspended > 0)
            ->where('income.rental_losses', 'Actively managed'));
});

it('keeps how rental losses are treated on the profile', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->put(route('finance.settings.update'), settingsPayload(['rental_losses' => 'professional']))->assertSessionHasNoErrors();

    expect(Profile::for($user)->rental_losses)->toBe('professional');

    $this->actingAs($user)->put(route('finance.settings.update'), settingsPayload(['rental_losses' => 'lucky']))->assertSessionHasErrors('rental_losses');
});
