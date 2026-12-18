<?php

use App\Models\Finance\Flow;
use App\Models\Finance\Profile;
use App\Models\User;

beforeEach(fn () => test()->travelTo('2026-12-17 09:00:00'));

/**
 * The year's estimate is what the year brings in as it lands: a one-time
 * amount in its year, and a quarterly income that started in October only
 * for December's payment — not today's run rate, which leaves the first out
 * and would count the second all year.
 */
it('estimates the year from what lands in it, one-time amounts included', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1990-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 3]);
    Flow::factory()->income('contract')->for($user)->create(['amount' => 4000, 'frequency' => 'quarterly', 'schedule' => ['months' => [3, 6, 9, 12]], 'starts_on' => '2026-10-01']);
    Flow::factory()->income('contract')->for($user)->create(['amount' => 600, 'frequency' => 'once', 'starts_on' => '2026-08-23']);
    Flow::factory()->income('contract')->for($user)->create(['amount' => 999, 'frequency' => 'once', 'starts_on' => '2025-08-23']);

    $this->actingAs($user)->get(route('finance.taxes'))
        ->assertInertia(fn ($page) => $page
            ->where('income.gross', 4600)
            ->where('income.by_treatment.0.amount', 4600)
            // 4,600 × 92.35% × 15.3%.
            ->where('estimate.self_employment', 649.96)
            ->where('income.se_deduction', 324.98)
            ->where('projection.0.year', 2026)
            ->where('projection.0.income', 4600)
            ->where('projection.0.total', fn ($total) => $total === $page->toArray()['props']['estimate']['total']));
});

it('takes the QBI deduction off contract income on the page', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1990-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 3]);
    Flow::factory()->income('contract')->for($user)->create(['amount' => 50000, 'frequency' => 'annual', 'schedule' => ['month' => 3]]);

    $this->actingAs($user)->get(route('finance.taxes'))
        ->assertInertia(fn ($page) => $page
            ->where('income.qbi_deduction', 6073.52)
            ->where('income.taxable_ordinary', 24294.09));
});

/**
 * A bucket of one-time incomes has no treatment of its own: its items are
 * taxed as each is, not left untaxed with the bucket.
 */
it('taxes the one-time incomes in a bucket as its items', function () {
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1990-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 3]);
    $bucket = Flow::factory()->income('bucket')->for($user)->create(['name' => 'Preaching', 'amount' => 0, 'frequency' => 'monthly', 'taxation' => null]);
    Flow::factory()->income('contract')->for($user)->create(['parent_id' => $bucket->id, 'amount' => 600, 'frequency' => 'once', 'starts_on' => '2026-08-23']);
    $later = Flow::factory()->income('contract')->for($user)->create(['parent_id' => $bucket->id, 'amount' => 4000, 'frequency' => 'once', 'starts_on' => '2026-11-15']);

    $this->actingAs($user)->get(route('finance.taxes'))
        ->assertInertia(fn ($page) => $page
            ->where('income.gross', 4600)
            ->where('income.by_treatment.0.amount', 4600)
            ->where('income.untaxed', 0)
            ->where('estimate.self_employment', 649.96)
            ->where('jobs.0.name', 'Preaching')
            ->where('jobs.0.taxation_label', 'Self-employed')
            ->where('jobs.0.gross', 4600)
            ->where('taxed_incomes', fn ($incomes) => collect($incomes)->pluck('id')->contains($later->id)));
});
