<?php

use App\Models\Finance\Actual;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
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

it('lists each month by its last balance update, with the change from the last month that had one', function () {
    BalanceUpdate::factory()->for($this->user)->at('2026-09-30 23:59:59', 100)->create();
    BalanceUpdate::factory()->for($this->user)->at('2026-11-20 09:00', 500)->create();
    BalanceUpdate::factory()->for($this->user)->at('2026-11-05 09:00', 999)->create();
    BalanceUpdate::factory()->for($this->user)->at('2026-12-10 09:00', 450)->create();
    BalanceUpdate::factory()->at('2026-10-10 09:00', 1)->create();

    $props = $this->get(route('finance.balance-updates'))->assertOk()->inertiaProps();

    expect(collect($props['months'])->map(fn (array $row): array => [$row['month'], $row['net_worth'], $row['count'], $row['change'], $row['since']])->all())->toEqual([
        ['2026-12', 450, 1, -50, null],
        ['2026-11', 500, 2, 400, '2026-09'],
        ['2026-09', 100, 1, null, null],
    ])->and($props)->toMatchArray(['month' => null, 'updates' => []]);
});

it('opens a month to its own updates, each with its accounts', function () {
    $first = BalanceUpdate::factory()->for($this->user)->at('2026-12-01 09:00', 400)->create();
    $last = BalanceUpdate::factory()->for($this->user)->at('2026-12-10 09:00', 450)->create();
    BalanceUpdate::factory()->for($this->user)->at('2026-11-30 23:59:59', 100)->create();
    BalanceUpdate::factory()->at('2026-12-05 09:00', 1)->create();
    $last->lines()->create(['name' => 'Old Savings', 'side' => 'asset', 'balance' => 450, 'is_changed' => true]);

    $updates = $this->get(route('finance.balance-updates', ['month' => '2026-12']))->assertOk()->inertiaProps('updates');

    expect(array_column($updates, 'id'))->toBe([$last->id, $first->id])
        ->and($updates[0])->toMatchArray(['is_used' => true, 'is_live' => true])
        ->and($updates[0]['lines'][0])->toMatchArray(['name' => 'Old Savings', 'balance' => 450])
        ->and($updates[1])->toMatchArray(['is_used' => false, 'is_live' => false]);

    $this->get(route('finance.balance-updates', ['month' => 'December']))->assertSessionHasErrors('month');
});

it('shows an account\'s balance by month on its own page, with every update inside the month', function () {
    $savings = Holding::factory()->for($this->user)->create(['type' => 'savings', 'name' => 'Savings']);
    $other = Holding::factory()->for($this->user)->create(['type' => 'savings', 'name' => 'Other']);
    $updates = [];

    foreach ([['2026-09-30 23:59:59', 100, true], ['2026-11-05 09:00', 150, true], ['2026-11-20 09:00', 140, false], ['2026-12-10 09:00', 200, true]] as [$takenAt, $balance, $isTyped]) {
        $updates[] = $update = BalanceUpdate::factory()->for($this->user)->at($takenAt, 1000)->create();
        $update->lines()->create(['holding_id' => $savings->id, 'name' => 'Savings', 'side' => 'asset', 'balance' => $balance, 'is_changed' => $isTyped]);
        $update->lines()->create(['holding_id' => $other->id, 'name' => 'Other', 'side' => 'asset', 'balance' => 7, 'is_changed' => true]);
    }

    // One from before the account was added says nothing of it.
    BalanceUpdate::factory()->for($this->user)->at('2026-08-31 23:59:59', 900)->create();

    $history = $this->get(route('finance.fleet.show', $savings))->assertOk()->inertiaProps('balance_history');

    expect(collect($history)->map(fn (array $row): array => [$row['month'], $row['balance'], $row['change'], $row['since'], count($row['updates'])])->all())->toEqual([
        ['2026-12', 200, 60, null, 1],
        ['2026-11', 140, 40, '2026-09', 2],
        ['2026-09', 100, null, null, 1],
    ])->and($history[1]['updates'])->toMatchArray([
        ['id' => $updates[2]->id, 'month' => '2026-11', 'taken_at' => $updates[2]->taken_at->toIso8601String(), 'balance' => 140, 'change' => -10, 'is_typed' => false],
        ['id' => $updates[1]->id, 'month' => '2026-11', 'taken_at' => $updates[1]->taken_at->toIso8601String(), 'balance' => 150, 'change' => 50, 'is_typed' => true],
    ]);
});

it('sums the accounts inside one for its balance history, and shows none for an account never updated', function () {
    $ira = Holding::factory()->retirement()->for($this->user)->create(['name' => 'IRA']);
    $children = Holding::factory()->inside($ira)->count(2)->create();
    $update = BalanceUpdate::factory()->for($this->user)->at('2026-12-10 09:00', 300)->create();
    $children->each(fn (Holding $child, int $index) => $update->lines()->create(['holding_id' => $child->id, 'name' => $child->name, 'side' => 'asset', 'balance' => 100 * ($index + 1), 'is_changed' => true]));
    $new = Holding::factory()->for($this->user)->create();

    expect($this->get(route('finance.fleet.show', $ira))->inertiaProps('balance_history.0.balance'))->toEqual(300)
        ->and($this->get(route('finance.fleet.show', $children[0]))->inertiaProps('balance_history.0.balance'))->toEqual(100)
        ->and($this->get(route('finance.fleet.show', $new))->inertiaProps('balance_history'))->toBe([]);
});
