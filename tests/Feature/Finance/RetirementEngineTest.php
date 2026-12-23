<?php

use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\OutlookBoard;
use App\Services\Finance\RetirementEngine;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * A single person of 66, retired, planning to 80, with $200,000 in taxable
 * savings, $400,000 traditional and $100,000 Roth, spending $2,000 a month.
 * Nothing grows and prices hold still, so every change in a balance is money
 * that moved. RMDs start at 75; the deduction at 66 is $18,150.
 */
function engineRetiree(float $monthlyExpenses = 2000): User
{
    $user = User::factory()->create();

    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1960-01-01', 'retirement_age' => 65, 'life_expectancy' => 80, 'inflation_rate' => 0, 'filing_status' => 'single']);
    Holding::factory()->create(['user_id' => $user->id, 'balance' => 200000, 'annual_rate' => 0]);
    Holding::factory()->retirement('traditional')->create(['user_id' => $user->id, 'balance' => 400000, 'annual_rate' => 0]);
    Holding::factory()->retirement('roth', 'ira')->create(['user_id' => $user->id, 'balance' => 100000, 'annual_rate' => 0]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => $monthlyExpenses]);

    return $user;
}

/**
 * @return array{assumptions: array<string, mixed>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
 */
function engineRun(User $user, ?ConversionStrategy $conversions = null, ?WithdrawalStrategy $withdrawals = null, float $reserve = 0): array
{
    $engine = app(RetirementEngine::class);
    $outlooks = app(OutlookBoard::class);
    $fleet = app(Fleet::class);
    $world = [...$engine->world($user), 'reserve' => $reserve];
    $years = $outlooks->yearly($outlooks->plan($fleet->flows($user), $fleet->holdings($user), null, $world['profile']), socialSecurityWhole: true);

    return $engine->run($world, $years, $conversions, $withdrawals);
}

it('converts nothing unless given a strategy for it', function () {
    $run = engineRun(engineRetiree());

    expect($run['summary']['converted'])->toEqual(0)
        ->and($run['summary']['conversion_tax'])->toEqual(0)
        ->and($run['rows'][0])->toMatchArray(['from_taxable' => 24000.0, 'withdrawal' => 0.0, 'from_roth' => 0.0]);
});

/**
 * What left the accounts in a year is what was spent and what was paid in
 * tax and IRMAA, less the year's income, whichever strategies run together.
 */
it('accounts for every dollar when converting and drawing by any pair of strategies', function (string $order, string $rule, string $payment) {
    $user = engineRetiree(3500);
    Flow::factory()->income('pension')->create(['user_id' => $user->id, 'amount' => 12000, 'frequency' => 'annual']);

    $rows = engineRun(
        $user,
        ConversionStrategy::factory()->ofKind('fixed')->make(['convert_from_age' => 67, 'convert_until_age' => 72, 'conversion_amount' => 30000, 'tax_payment' => $payment, 'tax_outside_amount' => 40]),
        WithdrawalStrategy::factory()->ofKind($order, ['spending_rule' => $rule, 'spending_amount' => 35000, 'spending_percent' => 5])->make(),
    )['rows'];

    $held = 700000;

    foreach ($rows as $row) {
        expect($held - $row['total_balance'])->toEqualWithDelta($row['spendable'] + $row['tax_and_irmaa'] - $row['income'], 4, "at {$row['age']}");

        $held = $row['total_balance'];
    }
})->with(['conventional', 'traditional_first', 'roth_first', 'proportional', 'bracket_fill'])
    ->with(['projection', 'fixed', 'percent'])
    ->with(['outside', 'savings', 'conversion', 'percent']);

it('converts only into the room a bracket-filling withdrawal leaves', function () {
    $rows = engineRun(
        engineRetiree(1000),
        ConversionStrategy::factory()->ofKind('fill_bracket')->make(['fill_rate' => 10, 'tax_payment' => 'conversion']),
        WithdrawalStrategy::factory()->ofKind('bracket_fill', ['fill_rate' => 10])->make(),
    )['rows'];

    // The 10% bracket tops out at 12,400 of taxable income: 30,550 in all.
    expect($rows[0]['withdrawal'])->toBeGreaterThanOrEqual(12000)
        ->and($rows[0]['conversion'])->toBeGreaterThan(0)
        ->and($rows[0]['withdrawal'] + $rows[0]['conversion'])->toEqualWithDelta(30550, 1);
});

it('finds a conversion\'s tax on top of a set withdrawal, leaving as much to spend', function () {
    $user = engineRetiree();
    $fixed = WithdrawalStrategy::factory()->ofKind('conventional', ['spending_rule' => 'fixed', 'spending_amount' => 24000])->make();
    $converting = ConversionStrategy::factory()->ofKind('fixed')->make(['convert_from_age' => 66, 'convert_until_age' => 66, 'conversion_amount' => 30550, 'tax_payment' => 'savings']);

    // 30,550 fills the 10% bracket: $1,240 of tax.
    expect(engineRun($user, $converting, $fixed)['rows'][0])->toMatchArray(['conversion' => 30550.0, 'tax' => 1240.0, 'spendable' => 24000.0, 'from_taxable' => 25240.0]);
});

/**
 * $700,000 in accounts, $20,000 kept back, $80,000 a year going out and
 * prices rising 5%: the accounts are empty in the plan, and only then is the
 * reserve touched.
 */
it('keeps the reserve level with prices, and spends it only once every account is empty', function (string $rule) {
    $user = engineRetiree(6000);
    Profile::query()->onlyOwnedBy($user)->update(['inflation_rate' => 5]);

    $rows = engineRun($user, withdrawals: WithdrawalStrategy::factory()->make(['spending_rule' => $rule, 'spending_amount' => 80000]), reserve: 20000)['rows'];

    expect($rows[0]['reserve'])->toEqual(21000);

    $held = 720000;
    $spentFromIt = 0;

    foreach ($rows as $row) {
        $left = $row['total_balance'] + $row['reserve'];

        expect($held - $left)->toEqualWithDelta($row['spendable'] + $row['tax_and_irmaa'] - $row['income'], 4, "at {$row['age']}");

        if ($row['from_reserve'] > 1) {
            $spentFromIt += $row['from_reserve'];
            expect($row['total_balance'])->toEqualWithDelta(0, 1);
        }

        $held = $left;
    }

    expect($spentFromIt)->toBeGreaterThan(20000)->and($held)->toEqual(0);
})->with(['projection', 'fixed']);
