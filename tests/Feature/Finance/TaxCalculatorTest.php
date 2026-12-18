<?php

use App\Models\Finance\Profile;
use App\Services\Finance\TaxCalculator;

/*
 * Pinned to the 2026 tables in config/finance.php. When those are updated for
 * a new tax year these figures move with them, deliberately: this is the test
 * that says the table was typed in right.
 */

it('taxes nothing inside the standard deduction', function () {
    expect((new TaxCalculator)->tax(16100, 'single'))->toBe(0.0);
});

it('taxes each slice of income at its own bracket rate', function () {
    // $66,500 gross, single: $50,400 taxable, exactly the top of the 12%
    // bracket. 10% of 12,400 plus 12% of the next 38,000.
    expect((new TaxCalculator)->tax(66500, 'single'))->toEqualWithDelta(1240 + 4560, 0.01);
});

it('uses the wider brackets for a joint return', function () {
    $tax = new TaxCalculator;

    // $133,000 gross, joint: $100,800 taxable — the top of the joint 12% bracket.
    expect($tax->tax(133000, 'married_joint'))->toEqualWithDelta(2480 + 9120, 0.01)
        ->and($tax->tax(133000, 'married_joint'))->toBeLessThan($tax->tax(133000, 'single'));
});

it('reaches the open top bracket', function () {
    $tax = new TaxCalculator;

    expect($tax->tax(1_016_100, 'single') - $tax->tax(916_100, 'single'))->toEqualWithDelta(37000, 0.01);
});

it('reports the rate on the next dollar', function (float $gross, float $rate) {
    expect((new TaxCalculator)->marginalRate($gross, 'single'))->toBe($rate);
})->with([
    'inside the deduction' => [10000, 0.0],
    'first bracket' => [20000, 10.0],
    'top of the 12% bracket is already 22%' => [66500, 22.0],
    'top bracket' => [900000, 37.0],
]);

it('treats the standard deduction as the top of a 0% bracket', function () {
    expect((new TaxCalculator)->grossCeiling(0.0, 'single'))->toBe(16100.0);
});

it('gives the gross income at which a bracket tops out', function () {
    expect((new TaxCalculator)->grossCeiling(12.0, 'single'))->toBe(66500.0)
        ->and((new TaxCalculator)->grossCeiling(37.0, 'single'))->toBeNull();
});

/**
 * A projection that held the tables still would push every future year into
 * higher brackets on inflation alone. Indexing has to leave real tax unchanged.
 */
it('scales the whole table with the index, so real tax is unchanged', function () {
    $tax = new TaxCalculator;

    expect($tax->tax(66500 * 1.5, 'single', 1.5))->toEqualWithDelta($tax->tax(66500, 'single') * 1.5, 0.01);
});

// A household's incomes, by how each is taxed

/**
 * $100,000, single: $83,900 over the deduction is $13,170 of income tax for
 * a wage or income taxed for income alone. The self-employed pay the whole
 * 15.3% on 92.35% of it, $14,129.55, and take half of that off their income
 * first: $76,835.23 taxable, $11,615.75 of income tax.
 */
it('adds payroll tax by how the income was earned', function (string $taxation, float $income, float $payroll) {
    $tax = (new TaxCalculator)->flowTaxFor(new Profile)([$taxation => 100000]);

    expect($tax['income'])->toEqualWithDelta($income, 0.01)
        ->and($tax['payroll'])->toEqualWithDelta($payroll, 0.01)
        ->and($tax['total'])->toEqualWithDelta($income + $payroll, 0.01);
})->with([
    'a W-2 wage pays half the self-employment rate' => ['w2', 13170, 7650],
    'the self-employed pay all of it, on 92.35%' => ['self_employed', 11615.75, 14129.55],
    'income tax only pays none' => ['income_only', 13170, 0],
]);

/**
 * $200,000 of wages is past the $184,500 wage base: the wage pays Social
 * Security on the base and Medicare on all of it, (12.4% × 184,500 + 2.9% ×
 * 200,000) / 2 = $14,339, and $50,000 of contract work on top has no room
 * left under the base, so it pays Medicare alone: 2.9% × $46,175.
 */
it('stops Social Security at the wage base, wages first', function () {
    $tax = (new TaxCalculator)->flowTaxFor(new Profile)(['w2' => 200000, 'self_employed' => 50000]);

    expect($tax['wage_payroll'])->toEqualWithDelta(14339, 0.01)
        ->and($tax['self_employment'])->toEqualWithDelta(1339.08, 0.01);
});

/**
 * The wage base is each earner's own: $150,000 and $100,000 of wages are both
 * under it, so all $250,000 pays Social Security, (12.4% + 2.9%) / 2 of it.
 * A spouse's $40,000 of contract work has the spouse's own room left.
 */
it('gives each earner a wage base of their own', function () {
    $tax = (new TaxCalculator)->flowTaxFor(new Profile(['filing_status' => 'married_joint']))(
        ['w2' => 250000, 'self_employed' => 40000],
        kinds: ['spouse_wages' => 100000, 'spouse_self_employed' => 40000],
    );

    expect($tax['wage_payroll'])->toEqualWithDelta(250000 * 0.0765, 0.01)
        ->and($tax['self_employment'])->toEqualWithDelta(40000 * 0.9235 * 0.153, 0.01);
});

it('reads the spouse\'s payroll income from an earner\'s flows', function () {
    expect(TaxCalculator::spousePayroll('spouse', ['w2' => 80000, TaxCalculator::PAYROLL_ONLY => 10000, 'income_only' => 5000]))
        ->toBe(['spouse_wages' => 90000.0])
        ->and(TaxCalculator::spousePayroll('spouse', ['self_employed' => 20000]))->toBe(['spouse_self_employed' => 20000.0])
        ->and(TaxCalculator::spousePayroll('self', ['w2' => 80000]))->toBe([]);
});

it('charges no self-employment tax on net earnings under $400', function () {
    expect((new TaxCalculator)->flowTaxFor(new Profile)(['self_employed' => 400])['self_employment'])->toBe(0.0);
});

/**
 * $50,000 of contract work: $7,064.78 of self-employment tax, half of it off
 * income, leaves $30,367.61 taxable. The QBI deduction is 20% of the lesser
 * of the business income less that half ($46,467.61) and taxable income:
 * $6,073.52.
 */
it('deducts 20% of qualified business income, at most 20% of taxable income', function () {
    $taxOn = (new TaxCalculator)->flowTaxFor(new Profile);

    $tax = $taxOn(['self_employed' => 50000], 1.0, 40, ['qualified_business' => 50000]);

    expect($tax['se_deduction'])->toEqualWithDelta(3532.39, 0.01)
        ->and($tax['qbi_deduction'])->toEqualWithDelta(6073.52, 0.01)
        ->and($tax['taxable_ordinary'])->toEqualWithDelta(24294.09, 0.01)
        // Without the kind, no deduction.
        ->and($taxOn(['self_employed' => 50000])['qbi_deduction'])->toBe(0.0);
});

/**
 * Single, the deduction shrinks to nothing over $75,000 past $201,750 of
 * taxable income. $233,900 is $32,150 past it, so 57.13% of the business
 * income counts: 20% of $142,833 is $28,567, under the cap of 20% of taxable
 * income ($46,780), which applies after the phase-out, not before.
 */
it('phases the QBI deduction out above the threshold', function (float $business, float $deduction) {
    $tax = (new TaxCalculator)->flowTaxFor(new Profile)(['income_only' => $business], 1.0, 40, ['qualified_business' => $business]);

    expect($tax['qbi_deduction'])->toEqualWithDelta($deduction, 0.01);
})->with([
    'partway through' => [250000, 28566.67],
    'past the phase-in' => [300000, 0],
]);

it('stacks capital gains on top of ordinary income', function () {
    $taxOn = (new TaxCalculator)->flowTaxFor(new Profile);

    // $66,500 of ordinary income is $50,400 taxable, already past the
    // $49,450 the 0% rate runs to, so every dollar of gain is at 15%.
    expect($taxOn(['income_only' => 66500, 'capital_gains' => 10000])['capital_gains'])->toEqualWithDelta(1500, 0.01)
        // Gains alone: the deduction comes off first, and the $23,900 left
        // sits inside the 0% rate.
        ->and($taxOn(['capital_gains' => 40000])['total'])->toBe(0.0)
        // $70,000 of gains: $53,900 taxable, $4,450 of it over the line.
        ->and($taxOn(['capital_gains' => 70000])['capital_gains'])->toEqualWithDelta(667.5, 0.01);
});

it('leaves out income with no treatment it knows', function () {
    expect((new TaxCalculator)->flowTaxFor(new Profile)(['gift' => 500000])['total'])->toBe(0.0);
});

it('uses the figures a profile has set in place of the built-in ones', function () {
    $profile = new Profile([
        'standard_deduction' => 30000,
        'se_tax_rate' => 10,
        'ltcg_brackets' => [['rate' => 5, 'up_to' => null]],
    ]);
    $tax = (new TaxCalculator)->flowTaxFor($profile)(['self_employed' => 42400, 'capital_gains' => 1000]);

    // 10% on 92.35% of the income is $3,915.64. Less half of that, $10,442.18
    // is over the $30,000 deduction, all of it in the 10% bracket.
    expect($tax['income'])->toEqualWithDelta(1044.22, 0.01)
        ->and($tax['payroll'])->toEqualWithDelta(3915.64, 0.01)
        ->and($tax['capital_gains'])->toEqualWithDelta(50, 0.01);
});

it('carries a profile\'s own deduction into the bracket questions asked by filing status', function () {
    $tax = (new TaxCalculator)->forProfile(new Profile(['standard_deduction' => 30000]));

    expect($tax->deduction('single'))->toBe(30000.0)
        ->and($tax->tax(42400, 'single'))->toEqualWithDelta(1240, 0.01)
        ->and($tax->grossCeiling(12.0, 'single'))->toBe(80400.0)
        ->and((new TaxCalculator)->forProfile(new Profile)->deduction('single'))->toBe(16100.0);
});
