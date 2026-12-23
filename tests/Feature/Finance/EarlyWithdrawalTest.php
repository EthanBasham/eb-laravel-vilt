<?php

use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Services\Finance\Fleet;
use App\Services\Finance\OperationPlanBoard;
use App\Services\Finance\OutlookBoard;
use App\Services\Finance\RetirementEngine;

beforeEach(fn () => test()->travelTo('2026-10-01 09:00:00'));

/**
 * Someone this old, retired unless told otherwise, spending $40,000 a year
 * with nothing coming in. Nothing grows and prices hold still.
 */
function leaver(int $age, ?int $retiresAt = null, float $spending = 40000): User
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => (2026 - $age).'-01-15', 'retirement_age' => $retiresAt ?? $age, 'life_expectancy' => 75, 'inflation_rate' => 0]);

    if ($spending > 0) {
        Flow::factory()->create(['user_id' => $user->id, 'amount' => $spending, 'frequency' => 'annual', 'annual_growth_rate' => 0]);
    }

    return $user;
}

/** An account that does not grow. */
function stash(User $user, string $taxType, string $plan, float $balance, array $with = []): Holding
{
    return Holding::factory()->for($user)->retirement($taxType, $plan)->create(['balance' => $balance, 'annual_rate' => 0, ...$with]);
}

/**
 * @return array<int, array<string, mixed>> The years, by age.
 */
function earlyYears(User $user, string $order = 'conventional', ?ConversionStrategy $conversions = null): array
{
    $engine = app(RetirementEngine::class);
    $world = $engine->world($user);
    $years = app(OutlookBoard::class)->yearly(app(OutlookBoard::class)->plan(app(Fleet::class)->flows($user), app(Fleet::class)->holdings($user), null, $world['profile']), socialSecurityWhole: true);

    return array_column($engine->run($world, $years, $conversions, WithdrawalStrategy::factory()->make(['kind' => $order, 'user_id' => $user->id]))['rows'], null, 'age');
}

it('gives back what was paid into a Roth free, then taxes and penalises its growth until 59½', function () {
    $user = leaver(57);
    stash($user, 'roth', 'ira', 400000, ['contributed' => 60000]);

    $rows = earlyYears($user);

    // $40,000 of the $60,000, then the $20,000 left of it.
    expect($rows[57])->toMatchArray(['from_roth' => 40000, 'early_roth' => 0, 'tax' => 0])
        ->and($rows[58]['early_roth'])->toEqualWithDelta($rows[58]['from_roth'] - 20000, 1)
        ->and($rows[58]['penalty'])->toEqualWithDelta($rows[58]['early_roth'] * 0.1, 1)
        ->and($rows[59]['early_roth'])->toEqualWithDelta($rows[59]['from_roth'], 1)
        // Growth is income: taxed on top of the penalty, and drawn to cover both.
        ->and($rows[59]['tax'])->toBeGreaterThan($rows[59]['penalty'])
        ->and($rows[59]['from_roth'])->toEqualWithDelta(40000 + $rows[59]['tax'], 1)
        ->and($rows[60])->toMatchArray(['from_roth' => 40000, 'early_roth' => 0, 'penalty' => 0, 'tax' => 0]);
});

it('counts what is paid in from now on', function () {
    $user = leaver(56, retiresAt: 58, spending: 0);
    stash($user, 'roth', 'ira', 100000, ['contributed' => 0, 'monthly_contribution' => 1000]);
    Flow::factory()->income('pension')->create(['user_id' => $user->id, 'amount' => 12000, 'frequency' => 'annual', 'ends_on' => '2027-12-31', 'taxation' => null]);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 24000, 'frequency' => 'once', 'starts_on' => '2028-06-01']);

    expect(earlyYears($user)[58])->toMatchArray(['from_roth' => 24000, 'early_roth' => 0, 'penalty' => 0]);
});

it('opens some work plans without a penalty', function (string $plan, int $age, int $retiresAt, int $inYear, bool $isPenalised) {
    $user = leaver($age, $retiresAt);
    stash($user, 'traditional', $plan, 900000, ['monthly_contribution' => $retiresAt > $age ? 10 : 0]);

    $row = earlyYears($user)[$inYear];

    expect($row['withdrawal'])->toBeGreaterThan(40000)
        ->and($row['penalty'])->toEqualWithDelta($isPenalised ? $row['withdrawal'] * 0.1 : 0, 1);
})->with([
    'a 457(b), retired at any age' => ['457b', 50, 50, 50, false],
    'a 457(b) while still working' => ['457b', 50, 52, 51, true],
    'the job left at 55' => ['401k', 53, 55, 55, false],
    'that job, before leaving it' => ['401k', 53, 55, 54, true],
    'a job left at 54, even at 56' => ['403b', 53, 54, 56, true],
    'an IRA, whenever you retire' => ['ira', 56, 56, 56, true],
]);

it('does not open the plan of a job left behind', function () {
    $user = leaver(55, retiresAt: 57);
    stash($user, 'traditional', '401k', 900000);

    expect(earlyYears($user)[57]['penalty'])->toBeGreaterThan(0);
});

it('uses what owes no penalty first, whatever the order', function (string $order) {
    $user = leaver(58);
    stash($user, 'traditional', 'ira', 500000);
    stash($user, 'roth', 'ira', 300000, ['contributed' => 50000]);

    $rows = earlyYears($user, $order);

    expect($rows[58])->toMatchArray(['from_roth' => 40000, 'withdrawal' => 0, 'penalty' => 0])
        ->and($rows[59]['penalty'])->toBeGreaterThan(0);
})->with(['conventional', 'traditional_first', 'roth_first', 'proportional', 'bracket_fill']);

it('frees a conversion after five years', function (int $spentIn, bool $isPenalised) {
    $user = leaver(50, spending: 0);
    stash($user, 'traditional', 'ira', 200000);
    Flow::factory()->create(['user_id' => $user->id, 'amount' => 10000, 'frequency' => 'once', 'starts_on' => "{$spentIn}-06-01"]);
    // Under the standard deduction, so the conversions owe no tax.
    $ladder = ConversionStrategy::factory()->ofKind('fixed')->make(['conversion_amount' => 10000, 'convert_from_age' => 50, 'convert_until_age' => 50, 'tax_payment' => 'conversion']);

    $row = earlyYears($user, 'conventional', $ladder)[$spentIn - 1976];

    expect($row['penalty'] > 0)->toBe($isPenalised)
        ->and($row['from_roth'])->toEqual($isPenalised ? 0 : 10000);
})->with(['the fourth year on' => [2030, true], 'the fifth' => [2031, false]]);

it('keeps an HSA until last before 65, and takes it as medical after', function () {
    $user = leaver(62, spending: 20000);
    Holding::factory()->for($user)->ofType('hsa')->create(['balance' => 300000, 'annual_rate' => 0]);
    stash($user, 'traditional', 'ira', 10000);

    $rows = earlyYears($user, 'roth_first');

    expect($rows[62]['withdrawal'])->toEqual(10000)
        ->and($rows[62]['early_roth'])->toEqualWithDelta($rows[62]['from_roth'], 1)
        ->and($rows[62]['penalty'])->toEqualWithDelta($rows[62]['from_roth'] * 0.2, 1)
        ->and($rows[65])->toMatchArray(['from_roth' => 20000, 'early_roth' => 0, 'penalty' => 0]);
});

it('reaches a Roth 401(k)\'s contributions once retired', function () {
    $user = leaver(50, retiresAt: 51, spending: 30000);
    stash($user, 'roth', '401k', 100000, ['contributed' => 100000]);

    expect(earlyYears($user)[51])->toMatchArray(['from_roth' => 30000, 'early_roth' => 0, 'penalty' => 0]);
});

it('accounts for every dollar while penalties are owed', function (string $order) {
    $user = leaver(50, spending: 45000);
    stash($user, 'traditional', 'ira', 250000);
    stash($user, 'traditional', '457b', 60000);
    stash($user, 'roth', 'ira', 300000, ['contributed' => 90000]);
    Holding::factory()->for($user)->ofType('hsa')->create(['balance' => 50000, 'annual_rate' => 0]);
    Holding::factory()->for($user)->create(['balance' => 30000, 'annual_rate' => 0]);

    $held = 690000;

    foreach (earlyYears($user, $order) as $age => $row) {
        expect($held - $row['total_balance'])->toEqualWithDelta($row['spendable'] + $row['tax_and_irmaa'] - $row['income'], 4, "at {$age}");
        $held = $row['total_balance'];
    }
})->with(['conventional', 'traditional_first', 'roth_first', 'proportional', 'bracket_fill']);

it('treats an unrecorded Roth as growth, and names it', function () {
    $user = leaver(50);
    stash($user, 'roth', 'ira', 400000, ['name' => 'Old Roth']);
    stash($user, 'roth', '403b', 10000, ['contributed' => 0]);

    $board = app(OperationPlanBoard::class)->for($user);

    expect($board['unknown_roth'])->toBe(['Old Roth'])
        ->and(earlyYears($user)[50]['early_roth'])->toBeGreaterThan(40000);

    $this->actingAs($user)->get(route('finance.retirement'))->assertInertia(fn ($page) => $page->where('unknown_roth', ['Old Roth']));
    $this->actingAs($user)->get(route('finance.retirement', 'withdrawals'))->assertInertia(fn ($page) => $page->where('unknown_roth', ['Old Roth']));
});

it('reads a compound Roth\'s contributions once, from the account itself', function () {
    $user = leaver(50);
    $roth = stash($user, 'roth', 'ira', 0, ['contributed' => 40000]);
    Holding::factory()->count(2)->inside($roth)->ofType('brokerage')->create(['balance' => 100000, 'annual_rate' => 0]);

    $rows = earlyYears($user);

    expect($rows[50]['early_roth'])->toEqual(0)
        ->and($rows[51]['early_roth'])->toBeGreaterThan(40000);
});

it('keeps contributions on a Roth account alone, and as they were when left out', function () {
    $user = leaver(50);
    $input = ['type' => 'retirement', 'plan_type' => 'ira', 'tax_type' => 'roth', 'balance' => 5000, 'annual_rate' => 7, 'monthly_contribution' => 0];
    $this->actingAs($user);

    $this->post('/finance/fleet', [...$input, 'contributed' => 3000])->assertSessionHasNoErrors();
    $roth = Holding::query()->onlyOwnedBy($user)->sole();
    expect($roth->contributed)->toEqual(3000);

    $this->patch("/finance/fleet/{$roth->id}", $input)->assertSessionHasNoErrors();
    expect($roth->fresh()->contributed)->toEqual(3000);

    $this->patch("/finance/fleet/{$roth->id}", [...$input, 'contributed' => null])->assertSessionHasNoErrors();
    expect($roth->fresh()->contributed)->toBeNull();

    $this->patch("/finance/fleet/{$roth->id}", [...$input, 'contributed' => 3000, 'tax_type' => 'traditional'])->assertSessionHasNoErrors();
    expect($roth->fresh()->contributed)->toBeNull();
});
