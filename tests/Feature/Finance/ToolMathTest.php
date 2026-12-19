<?php

use App\Services\Finance\Calculators;
use App\Services\Finance\ToolInput;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

// Tool input

it('clamps a tool input into its range and defaults what it cannot read', function () {
    $numbers = ToolInput::numbers(['high' => 500, 'low' => -5, 'text' => 'abc'], [
        'high' => [10, 0, 100],
        'low' => [10, 0, 100],
        'text' => [10, 0, 100],
        'missing' => [10, 0, 100],
    ]);

    expect($numbers)->toBe(['high' => 100.0, 'low' => 0.0, 'text' => 10.0, 'missing' => 10.0]);
});

// Calculators

it('works out a mortgage, with PMI only below 20% down', function () {
    $calculators = new Calculators;

    $standard = $calculators->mortgage(['price' => 375000, 'down_pct' => 20, 'rate' => 6, 'term_years' => 30, 'tax_annual' => 0, 'insurance_annual' => 0]);
    $thin = $calculators->mortgage(['price' => 375000, 'down_pct' => 10, 'rate' => 6, 'term_years' => 30]);

    expect($standard['loan'])->toEqual(300000)
        ->and($standard['payment'])->toBe(1798.65)
        ->and($standard['monthly_total'])->toBe(1798.65)
        ->and($standard['pmi'])->toBe(0.0)
        ->and($thin['pmi'])->toBe(140.63);
});

it('shows what an extra mortgage payment saves', function () {
    $result = (new Calculators)->mortgage(['price' => 375000, 'down_pct' => 20, 'rate' => 6, 'extra_monthly' => 300]);

    expect($result['accelerated']['months_saved'])->toBeGreaterThan(0)
        ->and($result['accelerated']['interest_saved'])->toBeGreaterThan(0);
});

it('compounds a balance, and deflates it when asked', function () {
    $calculators = new Calculators;

    expect($calculators->compound(['principal' => 10000, 'monthly' => 0, 'rate' => 7, 'years' => 1])['balance'])->toEqual(10700)
        ->and($calculators->compound(['principal' => 10000, 'monthly' => 0, 'rate' => 7, 'years' => 1, 'inflation' => 7])['balance'])->toEqual(10000);
});

it('says so when a payment will never clear a debt', function () {
    $result = (new Calculators)->payoff(['balance' => 10000, 'rate' => 24, 'payment' => 100, 'extra_monthly' => 0]);

    expect($result['standard']['paid_off'])->toBeFalse()
        ->and($result['months_saved'])->toBeNull();
});

it('finds the monthly saving that reaches a target', function () {
    $result = (new Calculators)->savings(['target' => 12000, 'present' => 0, 'rate' => 0, 'years' => 1]);

    expect($result['monthly'])->toBe(1000.0)
        ->and($result['years'][1]['balance'])->toEqual(12000);
});

/**
 * With a return that only matches inflation, money saved buys exactly what
 * it did: nothing was gained, and deposits counted at face value would show
 * a loss.
 */
it('counts deposits in the same dollars as the balance when it deflates', function () {
    $result = (new Calculators)->compound(['principal' => 0, 'monthly' => 500, 'rate' => 3, 'years' => 30, 'inflation' => 3]);

    expect($result['contributed'])->toBeLessThan(500 * 12 * 30)
        ->and($result['growth'])->toEqualWithDelta(0, 1);
});

it('reports the growth of savings that already outgrow the target', function () {
    $result = (new Calculators)->savings(['target' => 50000, 'present' => 45000, 'rate' => 10, 'years' => 5]);

    expect($result['monthly'])->toBe(0.0)
        ->and($result['growth'])->toEqual($result['years'][5]['balance'] - 45000);
});
