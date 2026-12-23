<?php

use Inertia\Testing\AssertableInertia as Assert;
use App\Models\Finance\Actual;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\IncomeDeferral;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\Finance\TransactionMatch;
use App\Models\User;
use App\Services\Finance\TransactionGuesser;

beforeEach(function () {
    $this->travelTo('2026-12-22 09:00');

    $this->user = User::factory()->create();
    $this->account = PlaidAccount::factory()->create(['plaid_item_id' => PlaidItem::factory()->create(['user_id' => $this->user->id, 'created_at' => '2026-12-01'])->id]);

    // Three contracts, a year's pay on each held for one payment in December.
    $this->development = contract(['name' => 'Development', 'amount' => 3675]);
    $this->maintenance = contract(['name' => 'Maintenance', 'amount' => 365]);
    $this->website = contract(['name' => 'Website', 'amount' => 630, 'frequency' => 'annual', 'schedule' => ['month' => 3]]);

    foreach ([$this->development, $this->maintenance, $this->website] as $income) {
        IncomeDeferral::factory()->of($income)->create(['from_month' => '2026-01-01', 'through_month' => '2026-11-01', 'paid_on' => '2026-12-17']);
    }
});

/**
 * @param  array<string, mixed>  $attributes
 */
function contract(array $attributes): Flow
{
    return Flow::factory()->for(test()->user)->income('contract')->create(['frequency' => 'quarterly', 'schedule' => ['months' => [3, 6, 9, 12]], 'annual_growth_rate' => 0, 'starts_on' => null, 'ends_on' => null, ...$attributes]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function oneTimeIncome(string $name, float $amount, string $on, array $attributes = []): Flow
{
    return Flow::factory()->for(test()->user)->income()->create(['name' => $name, 'amount' => $amount, 'frequency' => 'once', 'schedule' => null, 'starts_on' => $on, 'ends_on' => null, ...$attributes]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function zelle(float $amount, string $on, string $reference, array $attributes = []): BankTransaction
{
    return BankTransaction::factory()->create(['plaid_account_id' => test()->account->id, 'amount' => -$amount, 'on' => $on, 'name' => "Transfer from Zelle ACME, LLC, Ref: {$reference}", 'merchant_name' => null, 'category' => 'INCOME', 'category_detailed' => 'INCOME_CONTRACTOR', ...$attributes]);
}

/** A check Plaid takes for a transfer. */
function checkDeposit(float $amount, string $on): BankTransaction
{
    return zelle($amount, $on, '', ['name' => 'Deposit by Check', 'category' => 'TRANSFER_IN', 'category_detailed' => 'TRANSFER_IN_DEPOSIT']);
}

/** @return list<int> */
function threePayments(): array
{
    return [zelle(7000, '2026-12-16', '3BH1APLLC')->id, zelle(7000, '2026-12-16', '5BS15P8LC')->id, zelle(2790, '2026-12-17', 'AB31PPNXC')->id];
}

function depositsPage()
{
    return test()->actingAs(test()->user)->get(route('finance.transactions', ['tab' => 'deposits']));
}

it('suggests matching deposits from one payer to the incomes their total was due for', function () {
    $ids = threePayments();
    oneTimeIncome('Talk', 600, '2026-12-13');

    depositsPage()->assertInertia(fn (Assert $page) => $page
        ->has('suggestions', 1)
        ->where('suggestions.0.ids', $ids)
        ->where('suggestions.0.flow_ids', [$this->development->id, $this->maintenance->id, $this->website->id])
        ->where('suggestions.0.total', 16790)
        ->where('dues.2026-12-17.0', ['id' => $this->development->id, 'amount' => 14700]));
});

it('suggests nothing when the total is off, could be made up two ways, or was already confirmed that month', function (Closure $arrange) {
    $arrange->call($this);

    depositsPage()->assertInertia(fn (Assert $page) => $page->has('suggestions', 0));
})->with([
    'a dollar short' => fn () => [zelle(7000, '2026-12-16', 'A1'), zelle(9789, '2026-12-17', 'B2')],
    'two sets fit' => function () {
        threePayments();
        contract(['name' => 'Twin', 'amount' => 630, 'frequency' => 'annual', 'schedule' => ['month' => 12]]);
    },
    'weeks apart' => fn () => [zelle(7000, '2026-12-01', 'A1'), zelle(9790, '2026-12-17', 'B2')],
    'one income already confirmed' => function () {
        threePayments();
        zelle(630, '2026-12-02', 'C3', ['status' => 'approved', 'guessed_as' => 'income', 'flow_id' => $this->website->id]);
    },
]);

it('settles which incomes a payer means by what it paid before', function () {
    $twin = contract(['name' => 'Twin', 'amount' => 365]);
    $match = TransactionMatch::query()->create(['user_id' => $this->user->id]);
    $match->lines()->createMany([['flow_id' => $this->development->id, 'amount' => 3675], ['flow_id' => $this->maintenance->id, 'amount' => 365]]);
    zelle(4040, '2026-12-30', 'OLD', ['status' => 'approved', 'guessed_as' => 'income', 'transaction_match_id' => $match->id]);
    $this->travelTo('2027-03-31 09:00');
    zelle(4040, '2027-03-31', 'NEW');

    depositsPage()->assertInertia(fn (Assert $page) => $page
        ->has('suggestions', 1)
        ->where('suggestions.0.flow_ids', [$this->development->id, $this->maintenance->id]));

    expect($twin->exists)->toBeTrue();
});

it('confirms deposits together, records nothing to the incomes, and shows them as one', function () {
    Actual::record($this->development, now()->startOfMonth(), 14700);
    $ids = threePayments();

    $this->actingAs($this->user)->from(route('finance.transactions'))
        ->post(route('finance.transactions.match'), ['ids' => $ids, 'flow_ids' => [$this->development->id, $this->maintenance->id, $this->website->id]])
        ->assertRedirect(route('finance.transactions'))->assertSessionHas('success', '3 deposits confirmed.');

    expect(BankTransaction::query()->where('status', 'approved')->pluck('id')->sort()->values()->all())->toBe($ids)
        ->and(Actual::query()->pluck('amount')->all())->toBe([14700.0]);

    depositsPage()->assertInertia(fn (Assert $page) => $page
        ->has('suggestions', 0)
        ->where('transactions.0.match.received', 16790)
        ->where('transactions.0.match.expected', 16790)
        ->where('transactions.0.match.differs', false)
        ->has('transactions.0.match.transactions', 3)
        ->where('transactions.0.match.lines', [['name' => 'Development', 'amount' => 14700], ['name' => 'Maintenance', 'amount' => 1460], ['name' => 'Website', 'amount' => 630]]));
});

it('frees every deposit in a match when any one of them is decided about again', function (string $action, string $status) {
    $ids = threePayments();
    $this->actingAs($this->user)->post(route('finance.transactions.match'), ['ids' => $ids, 'flow_ids' => [$this->development->id, $this->maintenance->id]])->assertSessionHasNoErrors();

    $this->actingAs($this->user)->post(route('finance.transactions.review'), ['action' => $action, 'ids' => [$ids[0]]])->assertSessionHas('success');

    expect(TransactionMatch::query()->exists())->toBeFalse()
        ->and(BankTransaction::query()->find($ids[0]))->status->toBe($status)->transaction_match_id->toBeNull()
        ->and(BankTransaction::query()->find($ids[2]))->status->toBe('unreviewed')->transaction_match_id->toBeNull()->is_user_choice->toBeFalse();
})->with([['undo', 'unreviewed'], ['transfer', 'transfer']]);

it('confirms one deposit against one income as an ordinary approval', function () {
    $deposit = zelle(630, '2026-12-17', 'A1');

    $this->actingAs($this->user)->post(route('finance.transactions.match'), ['ids' => [$deposit->id], 'flow_ids' => [$this->website->id]])->assertSessionHasNoErrors();

    expect($deposit->refresh())->status->toBe('approved')->flow_id->toBe($this->website->id)->transaction_match_id->toBeNull();
});

it('refuses to match anything but the user own posted, unreviewed deposits and incomes', function (Closure $input, string $error) {
    $this->actingAs($this->user)->post(route('finance.transactions.match'), $input->call($this))->assertSessionHasErrors($error);

    expect(TransactionMatch::query()->exists())->toBeFalse();
})->with([
    'a charge' => [fn () => ['ids' => [zelle(-50, '2026-12-16', 'A')->id], 'flow_ids' => [$this->website->id]], 'ids'],
    'a pending deposit' => [fn () => ['ids' => [zelle(50, '2026-12-16', 'A', ['is_pending' => true])->id], 'flow_ids' => [$this->website->id]], 'ids'],
    'a confirmed deposit' => [fn () => ['ids' => [zelle(50, '2026-12-16', 'A', ['status' => 'approved'])->id], 'flow_ids' => [$this->website->id]], 'ids'],
    "another user's deposit" => [fn () => ['ids' => [BankTransaction::factory()->create(['amount' => -5])->id], 'flow_ids' => [$this->website->id]], 'ids.0'],
    "another user's income" => [fn () => ['ids' => [zelle(50, '2026-12-16', 'A')->id], 'flow_ids' => [Flow::factory()->income()->create()->id]], 'flow_ids.0'],
    'an expense' => [fn () => ['ids' => [zelle(50, '2026-12-16', 'A')->id], 'flow_ids' => [Flow::factory()->for($this->user)->create()->id]], 'flow_ids.0'],
]);

it('knows a payer whatever the reference on its transfers', function () {
    expect(BankTransaction::keyFor(null, 'Zelle ACME, LLC, Ref: AB31PPNXC'))->toBe('zelle acme llc')
        ->and(BankTransaction::keyFor(null, 'From Share 0007 REF # 24893826'))->toBe('from share')
        ->and(BankTransaction::keyFor(null, 'Refund: Shoes'))->toBe('refund shoes');
});

it('guesses a check to be a one-time income of the two weeks before, not a transfer', function () {
    $november = oneTimeIncome('Talk in November', 600, '2026-11-29');
    $december = oneTimeIncome('Talk in December', 600, '2026-12-13');
    $first = checkDeposit(600, '2026-12-01');
    $second = checkDeposit(600, '2026-12-18');
    $other = checkDeposit(75, '2026-12-18');

    app(TransactionGuesser::class)->guess($this->user, collect([$first, $second, $other]));

    expect($first->refresh())->flow_id->toBe($november->id)->guess_reason->toBe('Matches Talk in November, $600.00 on Nov 29')
        ->and($second->refresh()->flow_id)->toBe($december->id)
        ->and($other->refresh())->guessed_as->toBeNull()->flow_id->toBeNull();
});

it('does not take a one-time income as a precedent for the next check, nor offer it once paid', function () {
    $talk = oneTimeIncome('Talk', 600, '2026-12-13');
    zelle(600, '2026-12-14', '', ['name' => 'Deposit by Check', 'status' => 'approved', 'guessed_as' => 'income', 'flow_id' => $talk->id, 'reviewed_at' => now()]);
    $next = checkDeposit(80, '2026-12-18');

    app(TransactionGuesser::class)->guess($this->user, collect([$next]));

    expect($next->refresh()->guessed_as)->toBeNull();

    $this->actingAs($this->user)->get(route('finance.transactions', ['tab' => 'deposits']))
        ->assertInertia(fn (Assert $page) => $page->where('dues.2026-12-18', fn ($dues) => collect($dues)->pluck('id')->doesntContain($talk->id)));
});

it('puts an income paid twice a month down for only the paydays its deposits are nearest', function (array $days, float $salaryDue) {
    $salary = contract(['name' => 'Salary', 'amount' => 2000, 'frequency' => 'semimonthly', 'schedule' => ['days' => [15, 31]]]);
    $bonus = oneTimeIncome('Bonus', 700, '2026-12-15');
    $ids = array_map(fn (string $on): int => zelle(2700, $on, 'A')->id, $days);

    $this->actingAs($this->user)->post(route('finance.transactions.match'), ['ids' => $ids, 'flow_ids' => [$salary->id, $bonus->id]])->assertSessionHasNoErrors();

    expect(TransactionMatch::query()->sole()->lines->pluck('amount', 'flow_id')->all())->toEqual([$salary->id => $salaryDue, $bonus->id => 700.0]);
})->with([
    'one payday' => [['2026-12-15'], 2000.0],
    'both paydays' => [['2026-12-15', '2026-12-31'], 4000.0],
    'two deposits for one payday' => [['2026-12-15', '2026-12-16'], 2000.0],
    'the payday before the month began' => [['2026-12-01'], 2000.0],
]);

it('says which payday an income paid twice a month was due on', function () {
    $salary = contract(['name' => 'Salary', 'amount' => 2000, 'frequency' => 'semimonthly', 'schedule' => ['days' => [15, 31]]]);
    zelle(2000, '2026-12-16', 'A');

    depositsPage()->assertInertia(fn (Assert $page) => $page
        ->where('dues.2026-12-16', fn ($dues) => collect($dues)->firstWhere('id', $salary->id) == ['id' => $salary->id, 'amount' => 2000, 'payday' => '2026-12-15']));
});

it('matches a paycheck and a bonus paid together to the cent, after what is withheld from each', function () {
    $salary = contract(['name' => 'Salary', 'amount' => 2000, 'taxation' => 'w2', 'frequency' => 'semimonthly', 'schedule' => ['days' => [15, 31]]]);
    $bonus = oneTimeIncome('Bonus', 1000, '2026-12-15', ['taxation' => 'w2']);
    PaycheckLine::factory()->on($salary)->create(['amount' => 400]);
    PaycheckLine::factory()->on($bonus)->create(['amount' => 296.5]);
    $deposit = zelle(2303.5, '2026-12-15', 'A', ['name' => 'PAYROLL']);

    depositsPage()->assertInertia(fn (Assert $page) => $page
        ->where('suggestions', [['ids' => [$deposit->id], 'flow_ids' => [$salary->id, $bonus->id], 'total' => 2303.5]]));
});
