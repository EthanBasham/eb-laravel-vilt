<?php

use App\Models\Finance\Actual;
use App\Models\Finance\Flow;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-12-22 09:00');

    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

it('shows what was recorded for an income beside what was planned, and each year\'s total', function () {
    $rent = Flow::factory()->income('contract')->for($this->user)->create(['name' => 'Rent', 'amount' => 1000, 'frequency' => 'monthly', 'schedule' => ['day' => 15], 'annual_growth_rate' => 0]);
    foreach (['2025-11' => 900, '2025-12' => 1000, '2026-01' => 1100, '2026-02' => 0] as $month => $amount) {
        Actual::query()->create(['user_id' => $this->user->id, 'flow_id' => $rent->id, 'month' => "{$month}-01", 'amount' => $amount]);
    }

    $props = $this->get(route('finance.incomes.show', $rent))->assertOk()->inertiaProps();

    // A month recorded at nothing is not one with nothing recorded.
    expect($props['months'][0])->toMatchArray(['landed' => 1000, 'actual' => 1100, 'variance' => 100])
        ->and($props['months'][1])->toMatchArray(['actual' => 0, 'variance' => -1000])
        ->and($props['months'][2])->toMatchArray(['actual' => null, 'variance' => null])
        ->and($props['summary'])->toMatchArray(['actual' => 1100, 'variance' => -900])
        ->and($props['recorded'])->toEqual([
            ['year' => 2026, 'actual' => 1100, 'planned' => 2000, 'variance' => -900, 'months' => 2],
            ['year' => 2025, 'actual' => 1900, 'planned' => 2000, 'variance' => -100, 'months' => 2],
        ]);

    $last = $this->get(route('finance.incomes.show', [$rent, 'year' => 2025]))->inertiaProps();
    expect($last['months'][10])->toMatchArray(['actual' => 900, 'variance' => -100])->and($last['summary']['actual'])->toEqual(1900);
});
