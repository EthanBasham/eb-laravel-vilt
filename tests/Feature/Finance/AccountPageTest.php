<?php

use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-10-15 09:00:00');
    $this->user = User::factory()->create();
    Profile::query()->create(['user_id' => $this->user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 0]);
});

/** @param  array<string, mixed>  $attributes */
function anAccount(string $type, array $attributes = []): Holding
{
    return Holding::factory()->ofType($type)->create(['user_id' => test()->user->id, 'annual_rate' => 0, 'balance_on' => '2026-10-15', ...$attributes]);
}

/** @param  array<string, mixed>  $query */
function accountPage(Holding $holding, ?string $prop, array $query = []): mixed
{
    return test()->actingAs(test()->user)->get(route('finance.fleet.show', [$holding, ...$query]))->assertOk()->inertiaProps($prop);
}

// Any holding

it('measures this year\'s change from the last balance recorded before it', function () {
    $brokerage = anAccount('brokerage', ['balance' => 15000]);
    expect(accountPage($brokerage, 'change'))->toBeNull();

    foreach (['2025-11-30' => 9000, '2025-12-31' => 10000, '2026-06-30' => 13000] as $on => $balance) {
        BalanceUpdate::factory()->at("{$on} 12:00", $balance)->create(['user_id' => $this->user->id])
            ->lines()->create(['holding_id' => $brokerage->id, 'name' => 'Brokerage', 'side' => 'asset', 'type' => 'brokerage', 'balance' => $balance]);
    }

    expect(accountPage($brokerage, 'change'))->amount->toEqual(5000)->since->toStartWith('2025-12-31');
});

it('adds up what a car costs a month: its running costs, its loan\'s interest and the value it loses', function () {
    $car = anAccount('vehicle', ['balance' => 24000, 'annual_rate' => -10]);
    anAccount('auto_loan', ['balance' => 12000, 'annual_rate' => 6, 'monthly_contribution' => 400, 'secured_by_id' => $car->id]);
    Flow::factory()->create(['user_id' => $this->user->id, 'amount' => 140, 'frequency' => 'monthly', 'holding_id' => $car->id]);

    expect(accountPage($car, 'summary.monthly_cost'))->toEqual(400)
        ->and(accountPage(anAccount('real_estate', ['annual_rate' => 3]), 'summary.monthly_cost'))->toBeNull();
});
