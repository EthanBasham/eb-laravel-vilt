<?php

use App\Models\Finance\Actual;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\Finance\TaxPayment;
use App\Models\Finance\TransactionMatch;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-12-22 09:00');

    $this->user = User::factory()->create();
    $this->item = PlaidItem::factory()->create(['user_id' => $this->user->id, 'created_at' => '2026-12-01']);
    $this->checking = Holding::factory()->for($this->user)->create(['type' => 'checking']);
    $this->savings = Holding::factory()->for($this->user)->create(['type' => 'savings']);
    $this->account = PlaidAccount::factory()->create(['plaid_item_id' => $this->item->id, 'holding_id' => $this->checking->id]);
    $this->groceries = Flow::factory()->for($this->user)->create(['name' => 'Groceries', 'category' => 'food']);
    $this->water = Flow::factory()->for($this->user)->create(['name' => 'Water', 'category' => 'utilities']);
    $this->salary = Flow::factory()->for($this->user)->income()->create(['name' => 'Salary']);

    $this->make = fn (float $amount, array $attributes = []): BankTransaction => BankTransaction::factory()->create(['plaid_account_id' => $this->account->id, 'amount' => $amount, 'on' => '2026-12-10', ...$attributes]);
    $this->decide = fn (array ...$decisions) => $this->actingAs($this->user)->from(route('finance.transactions'))->post(route('finance.transactions.decide'), ['decisions' => $decisions]);
    $this->actual = fn (Flow $flow): ?float => Actual::query()->where('flow_id', $flow->id)->whereDate('month', '2026-12-01')->value('amount');
});

it('approves a mix of decisions in one go, taking a refund off its expense', function () {
    $shop = ($this->make)(100, ['guessed_as' => 'expense', 'flow_id' => $this->water->id]);
    $refund = ($this->make)(-30);
    $both = ($this->make)(50);
    $pay = ($this->make)(-2000);
    $moved = ($this->make)(500);
    $untracked = ($this->make)(20);
    $noise = ($this->make)(1);

    ($this->decide)(
        ['id' => $shop->id, 'as' => 'flow', 'flow_id' => $this->groceries->id],
        ['id' => $refund->id, 'as' => 'refund', 'flow_id' => $this->groceries->id],
        ['id' => $both->id, 'as' => 'split', 'lines' => [['flow_id' => $this->groceries->id, 'amount' => 15.5], ['flow_id' => $this->water->id, 'amount' => 34.5]]],
        ['id' => $pay->id, 'as' => 'flow', 'flow_id' => $this->salary->id],
        ['id' => $moved->id, 'as' => 'transfer', 'holding_id' => $this->savings->id],
        ['id' => $untracked->id, 'as' => 'transfer', 'holding_id' => null],
        ['id' => $noise->id, 'as' => 'ignore'],
    )->assertSessionHasNoErrors()->assertSessionHas('success', '7 transactions approved.');

    expect(($this->actual)($this->groceries))->toBe(85.5)
        ->and(($this->actual)($this->water))->toBe(34.5)
        ->and(($this->actual)($this->salary))->toBeNull()
        ->and($refund->refresh())->status->toBe('approved')->guessed_as->toBe('expense')
        ->and($pay->refresh())->status->toBe('approved')->guessed_as->toBe('income')
        ->and($moved->refresh())->status->toBe('transfer')->counter_holding_id->toBe($this->savings->id)
        ->and($untracked->refresh())->status->toBe('transfer')->counter_holding_id->toBeNull()
        ->and($noise->refresh()->status)->toBe('ignored');
});

it('keeps each decision about one merchant, though approving one re-guesses the others', function () {
    $shop = ['name' => 'Corner Shop', 'merchant_name' => 'Corner Shop', 'merchant_key' => 'corner shop'];
    $first = ($this->make)(10, $shop);
    $second = ($this->make)(20, [...$shop, 'guessed_as' => 'expense', 'flow_id' => $this->water->id]);

    ($this->decide)(
        ['id' => $first->id, 'as' => 'flow', 'flow_id' => $this->groceries->id],
        ['id' => $second->id, 'as' => 'flow', 'flow_id' => $this->water->id],
    )->assertSessionHasNoErrors();

    expect($first->refresh()->flow_id)->toBe($this->groceries->id)
        ->and($second->refresh()->flow_id)->toBe($this->water->id)
        ->and(($this->actual)($this->water))->toBe(20.0);
});

it('finds each other\'s account for the two sides of a transfer', function () {
    $other = PlaidAccount::factory()->create(['plaid_item_id' => $this->item->id, 'holding_id' => $this->savings->id]);
    $sent = ($this->make)(500, ['guessed_as' => 'transfer']);
    $arrived = ($this->make)(-500, ['guessed_as' => 'transfer', 'plaid_account_id' => $other->id]);

    ($this->decide)(['id' => $sent->id, 'as' => 'transfer'], ['id' => $arrived->id, 'as' => 'transfer'])->assertSessionHasNoErrors();

    expect($sent->refresh()->counter_holding_id)->toBe($this->savings->id)
        ->and($arrived->refresh()->counter_holding_id)->toBe($this->checking->id);
});

it('records an estimated tax payment from a charge, once however often it is undone', function () {
    $charge = ($this->make)(8000);
    $tax = ['id' => $charge->id, 'as' => 'tax_payment', 'jurisdiction' => 'state', 'tax_year' => 2026, 'quarter' => 4];

    ($this->decide)($tax)->assertSessionHasNoErrors();

    $payment = TaxPayment::query()->sole();
    expect($payment)->user_id->toBe($this->user->id)->jurisdiction->toBe('state')->tax_year->toBe(2026)->quarter->toBe(4)->amount->toBe(8000.0)
        ->and($payment->paid_on->toDateString())->toBe('2026-12-10')
        ->and($charge->refresh())->status->toBe('tax_payment')->tax_payment_id->toBe($payment->id)
        ->and(Actual::query()->count())->toBe(0);

    $this->post(route('finance.transactions.review'), ['action' => 'undo', 'ids' => [$charge->id]])
        ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'still recorded on the Taxes page'));
    ($this->decide)($tax)->assertSessionHasNoErrors();

    expect(TaxPayment::query()->sole()->id)->toBe($payment->id)
        ->and($charge->refresh()->tax_payment_id)->toBe($payment->id);
});

it('links a charge to the tax payment already recorded for it, and offers those with no charge', function () {
    $recorded = TaxPayment::factory()->for($this->user)->create(['jurisdiction' => 'federal', 'tax_year' => 2026, 'quarter' => 4, 'paid_on' => '2026-12-08', 'amount' => 8000]);
    $theirs = TaxPayment::factory()->create(['jurisdiction' => 'federal', 'tax_year' => 2026, 'quarter' => 4, 'paid_on' => '2026-12-08', 'amount' => 8000]);
    $charge = ($this->make)(8000);
    $offered = fn (): array => array_column($this->actingAs($this->user)->get(route('finance.transactions'))->viewData('page')['props']['tax_payments'], 'id');

    expect($offered())->toBe([$recorded->id]);

    ($this->decide)(['id' => $charge->id, 'as' => 'tax_payment', 'jurisdiction' => 'federal', 'tax_year' => 2026, 'quarter' => 4])->assertSessionHasNoErrors();

    expect($charge->refresh()->tax_payment_id)->toBe($recorded->id)
        ->and(TaxPayment::query()->pluck('id')->all())->toBe([$recorded->id, $theirs->id])
        ->and($offered())->toBe([]);
});

it('only keeps the choice for a pending charge', function () {
    $pending = ($this->make)(12, ['is_pending' => true]);

    ($this->decide)(['id' => $pending->id, 'as' => 'flow', 'flow_id' => $this->groceries->id])->assertSessionHasNoErrors();

    expect($pending->refresh())->status->toBe('unreviewed')->flow_id->toBe($this->groceries->id)->is_user_choice->toBeTrue()
        ->and(($this->actual)($this->groceries))->toBeNull();
});

it('refuses a decision that does not fit, and then approves none of them', function (Closure $decision) {
    $fine = ($this->make)(5);

    ($this->decide)(['id' => $fine->id, 'as' => 'ignore'], $decision->call($this))->assertSessionHasErrors();

    expect($fine->refresh()->status)->toBe('unreviewed')
        ->and(Actual::query()->count())->toBe(0)
        ->and(TransactionMatch::query()->count())->toBe(0);
})->with([
    'nothing picked' => [fn () => ['id' => ($this->make)(5)->id, 'as' => 'flow']],
    'an income for money out' => [fn () => ['id' => ($this->make)(5)->id, 'as' => 'flow', 'flow_id' => $this->salary->id]],
    'an expense for money in, not called a refund' => [fn () => ['id' => ($this->make)(-5)->id, 'as' => 'flow', 'flow_id' => $this->water->id]],
    'a refund of money out' => [fn () => ['id' => ($this->make)(5)->id, 'as' => 'refund', 'flow_id' => $this->water->id]],
    'a refund off an income' => [fn () => ['id' => ($this->make)(-5)->id, 'as' => 'refund', 'flow_id' => $this->salary->id]],
    'a split that does not add up' => [fn () => ['id' => ($this->make)(5)->id, 'as' => 'split', 'lines' => [['flow_id' => $this->water->id, 'amount' => 1], ['flow_id' => $this->groceries->id, 'amount' => 1]]]],
    'a split with one expense twice' => [fn () => ['id' => ($this->make)(5)->id, 'as' => 'split', 'lines' => [['flow_id' => $this->water->id, 'amount' => 1], ['flow_id' => $this->water->id, 'amount' => 4]]]],
    'a pending split' => [fn () => ['id' => ($this->make)(5, ['is_pending' => true])->id, 'as' => 'split', 'lines' => [['flow_id' => $this->water->id, 'amount' => 1], ['flow_id' => $this->groceries->id, 'amount' => 4]]]],
    'a transfer to its own account' => [fn () => ['id' => ($this->make)(5)->id, 'as' => 'transfer', 'holding_id' => $this->checking->id]],
    'one already decided' => [fn () => ['id' => ($this->make)(5, ['status' => 'ignored'])->id, 'as' => 'ignore']],
    'a tax payment to nobody' => [fn () => ['id' => ($this->make)(5)->id, 'as' => 'tax_payment', 'tax_year' => 2026]],
    'a tax payment for no year' => [fn () => ['id' => ($this->make)(5)->id, 'as' => 'tax_payment', 'jurisdiction' => 'federal']],
    'a pending tax payment' => [fn () => ['id' => ($this->make)(5, ['is_pending' => true])->id, 'as' => 'tax_payment', 'jurisdiction' => 'federal', 'tax_year' => 2026]],
    'a tax payment coming in' => [fn () => ['id' => ($this->make)(-5)->id, 'as' => 'tax_payment', 'jurisdiction' => 'federal', 'tax_year' => 2026]],
    "another user's transaction" => [fn () => ['id' => BankTransaction::factory()->create()->id, 'as' => 'ignore']],
    "another user's expense" => [fn () => ['id' => ($this->make)(5)->id, 'as' => 'flow', 'flow_id' => Flow::factory()->create()->id]],
    "another user's account" => [fn () => ['id' => ($this->make)(5)->id, 'as' => 'transfer', 'holding_id' => Holding::factory()->create()->id]],
]);
