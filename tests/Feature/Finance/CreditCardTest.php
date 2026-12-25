<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\CardCredit;
use App\Models\Finance\CardOffer;
use App\Models\Finance\CardReward;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\PlaidItem;
use App\Models\Finance\Profile;
use App\Models\Finance\TransactionMatch;
use App\Models\User;
use App\Services\Finance\Amortization;
use App\Services\Finance\CardBoard;
use App\Services\Finance\CardRewards;
use App\Services\Finance\CardStatements;
use App\Services\Finance\Fleet;
use App\Services\Finance\FleetLedger;
use App\Services\Finance\FleetProjector;
use App\Services\Finance\OutlookBoard;

beforeEach(fn () => test()->travelTo('2026-10-15 09:00:00'));

/**
 * $10,000 in checking and a card owing $1,000 that earns 2% on everything,
 * at 24% APR, its statement closing on the 24th and due on the 19th, on
 * autopay from checking unless told otherwise.
 *
 * @return array{user: User, card: Holding, checking: Holding}
 */
function rewardsCard(array $card = []): array
{
    $user = User::factory()->create();
    Profile::query()->create(['user_id' => $user->id, 'birth_date' => '1986-03-01', 'retirement_age' => 65, 'life_expectancy' => 90, 'inflation_rate' => 0]);
    $checking = Holding::factory()->ofType('checking')->create(['user_id' => $user->id, 'name' => 'Checking', 'balance' => 10000, 'annual_rate' => 0]);
    $card = Holding::factory()->liability('credit_card')->create([
        'user_id' => $user->id, 'name' => 'Cashback card', 'balance' => 1000, 'credit_limit' => 10000, 'annual_rate' => 24, 'monthly_contribution' => 0,
        'cashback_rate' => 2, 'statement_day' => 24, 'payment_day' => 19, 'pays_in_full' => true, 'payment_account_id' => $checking->id, ...$card,
    ]);

    return compact('user', 'card', 'checking');
}

/** An expense of the card's owner, charged to it. */
function chargeTo(Holding $card, array $flow = []): Flow
{
    return Flow::factory()->create(['user_id' => $card->user_id, 'amount' => 300, 'frequency' => 'monthly', 'schedule' => ['day' => 20], 'card_id' => $card->id, ...$flow]);
}

/** @return array<string, mixed> */
function cardRewardsFor(Holding $card): array
{
    $fleet = app(Fleet::class);

    return app(CardRewards::class)->forCard($card->load('cardRewards'), $fleet->flowLeaves($fleet->flows($card->user)));
}

/** @return array<string, mixed> */
function expensePayload(array $overrides = []): array
{
    return ['direction' => 'expense', 'category' => 'food', 'name' => 'Groceries', 'amount' => 500, 'frequency' => 'monthly', 'annual_growth_rate' => 0, 'taxed_portion' => 100, 'is_essential' => true, ...$overrides];
}

/** @return array<string, mixed> */
function cardPayload(Holding $card, array $overrides = []): array
{
    return [...$card->only(['type', 'name', 'balance', 'annual_rate', 'monthly_contribution', 'credit_limit', 'payment_day', 'payment_account_id']), ...$overrides];
}

/** The card's account at a connected bank. */
function bankAccountFor(Holding $card): PlaidAccount
{
    return PlaidAccount::factory()->create(['plaid_item_id' => PlaidItem::factory()->create(['user_id' => $card->user_id])->id, 'holding_id' => $card->id]);
}

/** A card's `card` prop on its page. */
function cardPageOf(Holding $card): array
{
    return test()->actingAs($card->user)->get(route('finance.fleet.show', $card))->assertOk()->inertiaProps('card');
}

// The card's own settings

it('saves a card\'s cashback, statement day and autopay, which pays nothing a month of its own', function () {
    ['user' => $user, 'card' => $card, 'checking' => $checking] = rewardsCard(['pays_in_full' => false, 'cashback_rate' => null, 'statement_day' => null, 'monthly_contribution' => 200]);

    $this->actingAs($user)->patch(route('finance.fleet.update', $card), cardPayload($card, ['cashback_rate' => 1.5, 'statement_day' => 3, 'pays_in_full' => true, 'rewards_account_id' => $checking->id]))->assertSessionHasNoErrors();

    expect($card->fresh())
        ->cashback_rate->toBe(1.5)
        ->statement_day->toBe(3)
        ->pays_in_full->toBeTrue()
        ->is_autopaid->toBeTrue()
        ->rewards_account_id->toBe($checking->id)
        ->monthly_contribution->toBe(0.0);
});

it('keeps a card\'s rewards settings through an edit that does not send them, and clears them on a type without rewards', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();

    $this->actingAs($user)->patch(route('finance.fleet.update', $card), cardPayload($card))->assertSessionHasNoErrors();
    expect($card->fresh())->cashback_rate->toBe(2.0)->pays_in_full->toBeTrue()->statement_day->toBe(24);

    $this->actingAs($user)->patch(route('finance.fleet.update', $card), cardPayload($card, ['type' => 'heloc']))->assertSessionHasNoErrors();
    expect($card->fresh())->cashback_rate->toBeNull()->pays_in_full->toBeFalse()->statement_day->toBeNull();
});

it('refuses autopay with no account to pay from', function () {
    ['user' => $user, 'card' => $card] = rewardsCard(['pays_in_full' => false, 'payment_account_id' => null]);

    $this->actingAs($user)->patch(route('finance.fleet.update', $card), cardPayload($card, ['pays_in_full' => true]))
        ->assertSessionHasErrors(['payment_account_id' => 'Autopay needs an account to pay the statement from.']);
});

// Bonus categories

it('adds, edits and removes a bonus category, leaving its expenses on the base rate', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();

    $this->actingAs($user)->post(route('finance.card-rewards.store', $card), ['name' => 'Groceries', 'flow_category' => 'food', 'rate' => 4, 'cap_amount' => 1500, 'cap_period' => 'quarter'])->assertSessionHasNoErrors();
    $reward = CardReward::query()->sole();
    expect($reward)->holding_id->toBe($card->id)->user_id->toBe($user->id)->annual_cap->toBe(6000.0);

    $this->actingAs($user)->patch(route('finance.card-rewards.update', $reward), ['name' => 'Groceries', 'rate' => 5])->assertSessionHasNoErrors();
    expect($reward->fresh())->rate->toBe(5.0)->cap_amount->toBeNull()->flow_category->toBeNull();

    $flow = chargeTo($card, ['card_reward_id' => $reward->id]);
    $this->actingAs($user)->delete(route('finance.card-rewards.destroy', $reward))->assertRedirect();

    expect(CardReward::query()->count())->toBe(0)
        ->and($flow->fresh()->load('card'))->card_reward_id->toBeNull()->cashback_percent->toBe(2.0);
});

it('needs a cap and its period together', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();

    $this->actingAs($user)->post(route('finance.card-rewards.store', $card), ['name' => 'Gas', 'rate' => 3, 'cap_amount' => 500])
        ->assertSessionHasErrors(['cap_period' => 'Say how often the cap resets.']);
});

it('gives no bonus categories to another user\'s card, or to a debt that is not a card', function () {
    ['user' => $user] = rewardsCard();
    ['card' => $theirs] = rewardsCard();
    $loan = Holding::factory()->liability('auto_loan')->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('finance.card-rewards.store', $theirs), ['name' => 'Gas', 'rate' => 3])->assertNotFound();
    $this->actingAs($user)->post(route('finance.card-rewards.store', $loan), ['name' => 'Gas', 'rate' => 3])->assertNotFound();

    expect(CardReward::query()->count())->toBe(0);
});

// Charging an expense

it('charges an expense to a card at its base rate, a bonus category, or a custom rate', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $groceries = CardReward::factory()->on($card)->create(['rate' => 4]);

    $this->actingAs($user)->post(route('finance.flows.store'), expensePayload(['card_id' => $card->id]))->assertSessionHasNoErrors();
    $flow = Flow::query()->sole();
    expect($flow->load('card'))->cashback_source->toBe('base')->cashback_percent->toBe(2.0)->routed_account_id->toBeNull();

    $this->actingAs($user)->patch(route('finance.flows.update', $flow), expensePayload(['card_id' => $card->id, 'card_reward_id' => $groceries->id]))->assertSessionHasNoErrors();
    expect($flow->fresh()->load(['card', 'cardReward']))->cashback_source->toBe('category')->cashback_percent->toBe(4.0);

    // A rate of its own wins over the category, which is then not kept.
    $this->actingAs($user)->patch(route('finance.flows.update', $flow), expensePayload(['card_id' => $card->id, 'card_reward_id' => $groceries->id, 'cashback_rate' => 5.5]))->assertSessionHasNoErrors();
    expect($flow->fresh()->load('card'))->cashback_source->toBe('custom')->cashback_percent->toBe(5.5)->card_reward_id->toBeNull();

    // Off the card, it keeps no cashback of any kind.
    $this->actingAs($user)->patch(route('finance.flows.update', $flow), expensePayload(['cashback_rate' => 5.5]))->assertSessionHasNoErrors();
    expect($flow->fresh())->card_id->toBeNull()->cashback_rate->toBeNull()->cashback_percent->toBe(0.0);
});

it('refuses a card that is not one, is someone else\'s, comes with an account, or pays an income', function (Closure $payload, string $field) {
    ['user' => $user, 'card' => $card, 'checking' => $checking] = rewardsCard();
    ['card' => $theirs] = rewardsCard();
    $loan = Holding::factory()->liability('auto_loan')->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('finance.flows.store'), $payload($card, $checking, $theirs, $loan))->assertSessionHasErrors($field);

    expect(Flow::query()->count())->toBe(0);
})->with([
    'a loan' => [fn ($card, $checking, $theirs, $loan) => expensePayload(['card_id' => $loan->id]), 'card_id'],
    'another user\'s card' => [fn ($card, $checking, $theirs) => expensePayload(['card_id' => $theirs->id]), 'card_id'],
    'an account as well' => [fn ($card, $checking) => expensePayload(['card_id' => $card->id, 'account_id' => $checking->id]), 'card_id'],
    'an income' => [fn ($card) => expensePayload(['direction' => 'income', 'category' => 'salary', 'taxation' => 'w2', 'card_id' => $card->id]), 'card_id'],
]);

it('refuses another card\'s bonus category', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $other = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id]);
    $elsewhere = CardReward::factory()->on($other)->create();

    $this->actingAs($user)->post(route('finance.flows.store'), expensePayload(['card_id' => $card->id, 'card_reward_id' => $elsewhere->id]))
        ->assertSessionHasErrors(['card_reward_id' => 'Pick one of this card\'s categories.']);
});

it('charges a household item wherever the household expenses are charged unless it names a card of its own', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $household = Flow::factory()->create(['user_id' => $user->id, 'category' => 'household', 'amount' => 0, 'card_id' => $card->id]);
    $item = Flow::factory()->create(['user_id' => $user->id, 'category' => 'food', 'amount' => 400, 'parent_id' => $household->id]);

    $rewards = cardRewardsFor($card);

    expect($rewards['rows'])->toHaveCount(1)
        ->and($rewards['rows'][0])->id->toBe($item->id)->cashback_source->toBe('base')
        ->and($rewards['monthly_cashback'])->toBe(8.0);
});

it('pays a household item from an account of its own, off the card the household expenses are charged to', function () {
    ['user' => $user, 'card' => $card, 'checking' => $checking] = rewardsCard();
    $household = Flow::factory()->create(['user_id' => $user->id, 'category' => 'household', 'amount' => 0, 'card_id' => $card->id]);

    $this->actingAs($user)->post(route('finance.flows.store'), expensePayload(['parent_id' => $household->id, 'account_id' => $checking->id, 'cashback_rate' => 5]))
        ->assertSessionHasNoErrors();

    expect(Flow::query()->where('parent_id', $household->id)->sole())
        ->charged_card_id->toBeNull()->routed_account_id->toBe($checking->id)->cashback_rate->toBeNull()
        ->and(cardRewardsFor($card)['rows'])->toBeEmpty();
});

// What comes back

it('earns a capped category\'s rate up to its cap and the base rate past it', function () {
    ['card' => $card] = rewardsCard();
    // $1,500 a quarter is $6,000 a year, against $9,600 spent.
    $groceries = CardReward::factory()->on($card)->create(['rate' => 5, 'cap_amount' => 1500, 'cap_period' => 'quarter']);
    chargeTo($card, ['amount' => 800, 'card_reward_id' => $groceries->id]);
    chargeTo($card, ['amount' => 200]);

    $rewards = cardRewardsFor($card);

    // 6,000 × 5% + 3,600 × 2% = 372 on groceries; 2,400 × 2% = 48 on the rest.
    expect($rewards['annual_cashback'])->toEqualWithDelta(420, 0.01)
        ->and($rewards['monthly_spend'])->toBe(1000.0)
        ->and($rewards['effective_rate'])->toBe(3.5)
        ->and($rewards['caps'][0])->is_over->toBeTrue()->annual_spend->toBe(9600.0)
        ->and(collect($rewards['rows'])->firstWhere('card_reward_id', $groceries->id))->is_capped->toBeTrue()->effective_percent->toBe(3.875);
});

it('suggests the card and category that would earn an expense more, and nothing for one already earning the most', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $dining = CardReward::factory()->on($card)->create(['name' => 'Dining', 'flow_category' => 'dining', 'rate' => 4]);
    Flow::factory()->create(['user_id' => $user->id, 'category' => 'dining', 'name' => 'Eating out', 'amount' => 250, 'is_essential' => false]);
    chargeTo($card, ['category' => 'dining', 'name' => 'Takeout', 'card_reward_id' => $dining->id]);

    $suggestions = app(CardRewards::class)->suggestions(app(Fleet::class)->flowLeaves(app(Fleet::class)->flows($user)), collect([$card->load('cardRewards')]));

    expect($suggestions)->toHaveCount(1)
        ->and($suggestions[0])->name->toBe('Eating out')->is_essential->toBeFalse()->card_name->toBeNull()->best_reward_name->toBe('Dining')->annual_gain->toBe(120.0);
});

it('counts caps on both sides of a suggestion, and charges the card at the rate it showed', function () {
    ['user' => $user, 'card' => $card] = rewardsCard(['cashback_rate' => 1]);
    $other = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'name' => 'Flat', 'cashback_rate' => 3]);
    $groceries = CardReward::factory()->on($card)->create(['name' => 'Groceries', 'flow_category' => 'food', 'rate' => 5, 'cap_amount' => 3000, 'cap_period' => 'year']);
    $food = chargeTo($card, ['name' => 'Food', 'category' => 'food', 'amount' => 1000, 'card_reward_id' => $groceries->id]);
    $suggest = fn (): Collection => collect(app(CardRewards::class)->suggestions(app(Fleet::class)->flowLeaves(app(Fleet::class)->flows($user)), app(CardBoard::class)->cards($user)))->keyBy('name');

    // $3,000 at 5% and $9,000 at 1% is 2% of $12,000, so the flat 3% is better.
    expect($suggest()['Food'])->percent->toBe(2.0)->is_capped->toBeTrue()->reward_name->toBe('Groceries')->best_card_name->toBe('Flat')->annual_gain->toBe(120.0);

    // A second one finds the cap used up: the bonus pays it only 1%.
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Market', 'category' => 'food', 'amount' => 100]);
    expect($suggest()['Market'])->best_card_name->toBe('Flat')->best_percent->toBe(3.0)->best_is_capped->toBeFalse();

    // With the first gone, there is room for all of it.
    $food->chargeTo($other, null);
    expect($suggest()['Market'])->best_card_name->toBe('Cashback card')->best_reward_name->toBe('Groceries')->best_percent->toBe(5.0);
});

it('lists every card and the best one for each expense on Card rewards', function () {
    ['user' => $user, 'card' => $card, 'checking' => $checking] = rewardsCard();
    $diner = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'name' => 'Diner', 'cashback_rate' => 1]);
    CardReward::factory()->on($diner)->create(['name' => 'Dining', 'flow_category' => 'dining', 'rate' => 5]);
    chargeTo($card, ['name' => 'Eating out', 'category' => 'dining', 'amount' => 200]);
    chargeTo($card, ['name' => 'Streaming', 'category' => 'subscriptions', 'amount' => 50]);
    $power = Flow::factory()->create(['user_id' => $user->id, 'name' => 'Power', 'category' => 'utilities', 'amount' => 100, 'account_id' => $checking->id]);
    Flow::factory()->create(['user_id' => $user->id, 'name' => 'Rent', 'category' => 'housing', 'amount' => 900, 'is_not_for_cards' => true]);
    Flow::factory()->create(['name' => 'Someone else\'s']);

    $props = $this->actingAs($user)->get(route('finance.card-rewards'))->assertOk()->inertiaProps();

    // 250 a month at 2%; Eating out gains 3% and Power 2%.
    expect($props['summary'])->toEqual(['annual_cashback' => 60, 'effective_rate' => 2, 'annual_gain' => 96, 'uncharged' => 100, 'chargeable' => 350])
        ->and(array_column($props['cards'], 'name'))->toEqualCanonicalizing(['Cashback card', 'Diner'])
        ->and($props['moves'])->toHaveCount(1)
        ->and($props['moves'][0])->name->toBe('Eating out')->card_name->toBe('Cashback card')->best_card_name->toBe('Diner')->best_reward_name->toBe('Dining')->is_on_card->toBeFalse()
        ->and($props['additions'])->toHaveCount(1)
        ->and($props['additions'][0])->name->toBe('Power')->account_name->toBe('Checking')->best_card_name->toBe('Cashback card')
        ->and(array_column($props['settled'], 'name'))->toBe(['Streaming'])
        ->and(array_column($props['excluded'], 'name'))->toBe(['Rent']);

    $this->actingAs($user)->from(route('finance.card-rewards'))->post(route('finance.card-charges.store', $card), ['flow_id' => $power->id])->assertRedirect(route('finance.card-rewards'));
    expect($this->actingAs($user)->get(route('finance.card-rewards'))->inertiaProps('additions'))->toBe([]);
});

it('opens Card rewards with no card', function () {
    $this->actingAs(User::factory()->create())->get(route('finance.card-rewards'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('CardRewards')->where('cards', [])->where('moves', []));
});

it('charges a suggested expense to the card at its best category, off the account that paid it', function () {
    ['user' => $user, 'card' => $card, 'checking' => $checking] = rewardsCard();
    $dining = CardReward::factory()->on($card)->create(['name' => 'Dining', 'flow_category' => 'dining', 'rate' => 4]);
    $eatingOut = Flow::factory()->create(['user_id' => $user->id, 'category' => 'dining', 'amount' => 250, 'account_id' => $checking->id]);
    $power = Flow::factory()->create(['user_id' => $user->id, 'category' => 'utilities', 'amount' => 100, 'account_id' => $checking->id]);

    $this->actingAs($user)->get(route('finance.fleet.show', $card))
        ->assertInertia(fn ($page) => $page->has('card.suggestions', 2)->where('card.suggestions.0.is_on_card', false));

    foreach ([$eatingOut, $power] as $flow) {
        $this->actingAs($user)->post(route('finance.card-charges.store', $card), ['flow_id' => $flow->id])->assertSessionHasNoErrors();
    }

    expect($eatingOut->fresh())->card_id->toBe($card->id)->account_id->toBeNull()->card_reward_id->toBe($dining->id)->cashback_percent->toBe(4.0)
        ->and($power->fresh())->card_id->toBe($card->id)->account_id->toBeNull()->card_reward_id->toBeNull()->cashback_percent->toBe(2.0);

    $this->actingAs($user)->get(route('finance.fleet.show', $card))->assertInertia(fn ($page) => $page->has('card.suggestions', 0)->has('card.rows', 2));
});

it('moves an expense from another card, dropping that card\'s category and any custom rate', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $other = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'cashback_rate' => 1]);
    $onCategory = chargeTo($other, ['card_reward_id' => CardReward::factory()->on($other)->create(['rate' => 1.5])->id]);
    $onCustom = chargeTo($other, ['cashback_rate' => 0.5]);

    foreach ([$onCategory, $onCustom] as $flow) {
        $this->actingAs($user)->post(route('finance.card-charges.store', $card), ['flow_id' => $flow->id])->assertSessionHasNoErrors();

        expect($flow->fresh())->card_id->toBe($card->id)->card_reward_id->toBeNull()->cashback_rate->toBeNull();
    }
});

it('switches an item already on the card to the better category, still following the household expenses', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $dining = CardReward::factory()->on($card)->create(['name' => 'Dining', 'flow_category' => 'dining', 'rate' => 4]);
    $household = chargeTo($card, ['category' => 'household']);
    $item = Flow::factory()->create(['user_id' => $user->id, 'parent_id' => $household->id, 'category' => 'dining', 'amount' => 250]);

    $this->actingAs($user)->get(route('finance.fleet.show', $card))->assertInertia(fn ($page) => $page->where('card.suggestions.0.is_on_card', true));
    $this->actingAs($user)->post(route('finance.card-charges.store', $card), ['flow_id' => $item->id])->assertSessionHasNoErrors();

    expect($item->fresh())->card_id->toBeNull()->charged_card_id->toBe($card->id)->card_reward_id->toBe($dining->id);

    // The household expense itself is only its items.
    $this->actingAs($user)->post(route('finance.card-charges.store', $card), ['flow_id' => $household->id])->assertSessionHasErrors('flow_id');
});

it('charges nothing that is not the user\'s own expense, nor to a holding that is not their card', function () {
    ['user' => $user, 'card' => $card, 'checking' => $checking] = rewardsCard();
    $expense = Flow::factory()->create(['user_id' => $user->id]);
    $refused = [
        Flow::factory()->create(),
        Flow::factory()->create(['user_id' => $user->id, 'direction' => 'income', 'category' => 'salary']),
        Flow::factory()->create(['user_id' => $user->id, 'is_escrow' => true]),
    ];

    foreach ($refused as $flow) {
        $this->actingAs($user)->post(route('finance.card-charges.store', $card), ['flow_id' => $flow->id])->assertSessionHasErrors('flow_id');
    }

    $this->actingAs($user)->post(route('finance.card-charges.store', $checking), ['flow_id' => $expense->id])->assertNotFound();
    $this->actingAs($user)->post(route('finance.card-charges.store', rewardsCard()['card']), ['flow_id' => $expense->id])->assertNotFound();

    expect($expense->fresh()->card_id)->toBeNull();
});

it('says where approved charges show a suggested expense is paid from, those already on the card first', function () {
    ['user' => $user, 'card' => $card, 'checking' => $checking] = rewardsCard();
    $item = PlaidItem::factory()->create(['user_id' => $user->id]);
    [$atCard, $atBank] = collect([$card, $checking])->map(fn (Holding $holding): PlaidAccount => PlaidAccount::factory()->create(['plaid_item_id' => $item->id, 'holding_id' => $holding->id]))->all();
    $expense = fn (string $name, float $amount): Flow => Flow::factory()->create(['user_id' => $user->id, 'name' => $name, 'amount' => $amount]);
    [$none, $bank, $mixed, $here, $split] = [$expense('None', 500), $expense('Bank', 400), $expense('Mixed', 300), $expense('Here', 200), $expense('Split', 100)];
    $charge = fn (PlaidAccount $account, ?Flow $flow, array $with = []): BankTransaction => BankTransaction::factory()->create(['plaid_account_id' => $account->id, 'flow_id' => $flow?->id, 'status' => 'approved', ...$with]);

    $charge($atBank, $bank);
    $charge($atBank, $mixed);
    $charge($atCard, $mixed);
    $charge($atCard, $here, ['on' => '2026-09-10']);
    $charge($atCard, $here, ['on' => '2026-10-10']);
    $match = TransactionMatch::query()->create(['user_id' => $user->id]);
    $match->lines()->create(['flow_id' => $split->id, 'amount' => 12.5]);
    $charge($atCard, null, ['transaction_match_id' => $match->id]);

    // None of these says anything: a guess, a refund, one withdrawn, one long ago.
    $charge($atCard, $none, ['status' => 'unreviewed']);
    $charge($atCard, $none, ['amount' => -20]);
    $charge($atCard, $none, ['removed_at' => now()]);
    $charge($atCard, $none, ['on' => '2025-10-01']);

    $suggestions = collect($this->actingAs($user)->get(route('finance.fleet.show', $card))->inertiaProps('card.suggestions'));

    expect($suggestions->pluck('name')->all())->toBe(['Here', 'Split', 'None', 'Bank', 'Mixed'])
        ->and($suggestions->pluck('evidence', 'name')->all())->toBe([
            'Here' => ['count' => 2, 'here' => 2, 'is_all_here' => true, 'last_on' => '2026-10-10', 'paid_from' => 'Cashback card'],
            'Split' => ['count' => 1, 'here' => 1, 'is_all_here' => true, 'last_on' => '2026-10-15', 'paid_from' => 'Cashback card'],
            'None' => null,
            'Bank' => ['count' => 1, 'here' => 0, 'is_all_here' => false, 'last_on' => null, 'paid_from' => 'Checking'],
            'Mixed' => ['count' => 2, 'here' => 1, 'is_all_here' => false, 'last_on' => '2026-10-15', 'paid_from' => null],
        ]);
});

it('lists only the recurring expenses still running on a card, and totals just those', function () {
    ['card' => $card] = rewardsCard();
    chargeTo($card, ['name' => 'Streaming']);
    chargeTo($card, ['name' => 'Ends today', 'ends_on' => '2026-10-15']);
    chargeTo($card, ['name' => 'Cancelled', 'ends_on' => '2026-10-14']);
    chargeTo($card, ['name' => 'Paid once', 'frequency' => 'once', 'schedule' => null, 'starts_on' => '2026-09-01']);
    chargeTo($card, ['name' => 'To pay once', 'frequency' => 'once', 'schedule' => null, 'starts_on' => '2026-12-01']);

    $rewards = cardRewardsFor($card);

    expect(collect($rewards['rows'])->pluck('name')->sort()->values()->all())->toBe(['Ends today', 'Streaming'])
        ->and($rewards)->monthly_spend->toBe(600.0)->monthly_cashback->toBe(12.0);
});

it('leaves out an expense that can\'t go on a card, on every card, until it is brought back', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $before = Flow::factory()->create(['user_id' => $user->id, 'name' => 'Property tax', 'amount' => 90, 'ends_on' => '2026-09-14']);
    $tax = Flow::factory()->create(['user_id' => $user->id, 'name' => 'Property tax', 'amount' => 100, 'starts_on' => '2026-09-15', 'series_id' => $before->id]);
    $names = fn (string $list): array => array_column(cardPageOf($card)[$list], 'name');
    expect($names('suggestions'))->toBe(['Property tax']);

    $this->actingAs($user)->post(route('finance.card-exclusions.store', $tax))->assertRedirect();
    expect($names('suggestions'))->toBe([])->and($names('excluded_suggestions'))->toBe(['Property tax'])
        ->and($before->fresh()->is_not_for_cards)->toBeTrue()
        ->and($tax->fresh()->continueWith([...expensePayload(['name' => 'Property tax', 'amount' => 120]), 'starts_on' => '2026-12-01'], null, null)->is_not_for_cards)->toBeTrue();

    $this->actingAs($user)->delete(route('finance.card-exclusions.destroy', $tax))->assertRedirect();
    expect($names('suggestions'))->toBe(['Property tax'])->and($names('excluded_suggestions'))->toBe([]);
});

it('keeps only the user\'s own expenses off cards', function () {
    ['user' => $user] = rewardsCard();
    $theirs = Flow::factory()->create();
    $income = Flow::factory()->income()->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('finance.card-exclusions.store', $theirs))->assertNotFound();
    $this->actingAs($user)->delete(route('finance.card-exclusions.destroy', $theirs))->assertNotFound();
    $this->actingAs($user)->post(route('finance.card-exclusions.store', $income))->assertNotFound();
});

// The card's own fees

it('saves a card\'s own fee as an expense charged to it that earns nothing, whatever rate is sent', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $dining = CardReward::factory()->on($card)->create();
    $payload = expensePayload(['category' => 'other_expense', 'name' => 'Annual fee', 'amount' => 96, 'frequency' => 'annual', 'schedule' => ['month' => 11, 'day' => 5], 'holding_id' => $card->id, 'card_id' => $card->id]);

    $this->actingAs($user)->post(route('finance.flows.store'), $payload)->assertSessionHasNoErrors();
    $fee = Flow::query()->sole();
    expect($fee)->is_card_fee->toBeTrue()->cashback_percent->toBe(0.0);

    $this->actingAs($user)->patch(route('finance.flows.update', $fee), [...$payload, 'card_reward_id' => $dining->id, 'cashback_rate' => 5])->assertSessionHasNoErrors();
    expect($fee->fresh())->cashback_percent->toBe(0.0)->card_reward_id->toBeNull();

    $this->actingAs($user)->post(route('finance.card-charges.store', $card), ['flow_id' => $fee->id])->assertSessionHasNoErrors();
    expect($fee->fresh())->cashback_percent->toBe(0.0)->card_reward_id->toBeNull();
});

it('lists a card\'s fees apart from what is charged to it, and takes them off its cashback', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    chargeTo($card, ['name' => 'Streaming']);
    chargeTo($card, ['name' => 'Annual fee', 'amount' => 96, 'frequency' => 'annual', 'schedule' => ['month' => 3, 'day' => 5], 'holding_id' => $card->id, 'cashback_rate' => 0]);
    chargeTo($card, ['name' => 'Old fee', 'holding_id' => $card->id, 'cashback_rate' => 0, 'ends_on' => '2026-10-14']);

    $this->actingAs($user)->get(route('finance.fleet.show', $card))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('card.rows', 1)
            ->where('card.monthly_spend', 300)
            ->where('card.effective_rate', 2)
            ->where('card.annual_cashback', 72)
            ->has('card.fees', 1)
            ->where('card.fees.0.name', 'Annual fee')
            ->where('card.fees.0.next_on', '2027-03-05')
            ->where('card.annual_fees', 96)
            ->where('card.net_annual_cashback', -24)
            ->has('card.suggestions', 0));
});

it('says a fee whose first year is free is next charged when it starts', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    chargeTo($card, ['amount' => 96, 'frequency' => 'annual', 'schedule' => ['month' => 12, 'day' => 5], 'starts_on' => '2027-12-05', 'holding_id' => $card->id, 'cashback_rate' => 0]);

    $this->actingAs($user)->get(route('finance.fleet.show', $card))
        ->assertInertia(fn ($page) => $page->where('card.fees.0.next_on', '2027-12-05')->where('card.annual_fees', 0));
});

it('never suggests a card\'s fee for another card', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $other = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'cashback_rate' => 5]);
    chargeTo($card, ['holding_id' => $card->id, 'cashback_rate' => 0]);

    $this->actingAs($user)->get(route('finance.fleet.show', $other))->assertInertia(fn ($page) => $page->has('card.suggestions', 0));
});

it('counts a fee once on its statement, once out of checking, and once in the expenses', function () {
    ['user' => $user, 'card' => $card, 'checking' => $checking] = rewardsCard();
    $fee = chargeTo($card, ['amount' => 96, 'frequency' => 'annual', 'schedule' => ['month' => 11, 'day' => 5], 'holding_id' => $card->id, 'cashback_rate' => 0]);
    $fleet = app(Fleet::class);
    $flows = $fleet->flows($user);

    $statements = app(CardStatements::class)->upcoming($card, $fleet->flowLeaves($flows), Profile::for($user));
    expect(collect($statements)->sum('charges'))->toEqualWithDelta(96, 0.001)
        ->and($statements[1])->closes_on->toBe('2026-11-24')->charges->toBe(96.0)->cashback->toBe(0.0);

    $rows = app(OutlookBoard::class)->rows($flows, collect(), Profile::for($user))->where('direction', 'expense');
    expect($rows)->toHaveCount(1)->and($rows->first())->id->toBe($fee->id)->card_id->toBe($card->id)->account_id->toBeNull();

    // The Nov 24 statement is due Dec 19.
    $cash = $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 12]))->inertiaProps()['month_glance']['cash']['accounts'][0];
    $balances = collect($cash['series'])->pluck('balance', 'date');
    expect($balances['2026-12-18'] - $balances['2026-12-19'])->toEqualWithDelta(96, 0.001);
});

// Credits, and whether it is worth keeping

it('adds, edits and removes a statement credit, which counts toward the card\'s net cashback', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    chargeTo($card);

    $this->actingAs($user)->post(route('finance.card-credits.store', $card), ['name' => 'Streaming', 'amount' => 5, 'period' => 'month'])->assertSessionHasNoErrors();
    $credit = CardCredit::query()->sole();
    expect(cardPageOf($card))->annual_credits->toEqual(60)->net_annual_cashback->toEqual(132)->annual_cashback->toEqual(72);

    $this->actingAs($user)->patch(route('finance.card-credits.update', $credit), ['name' => 'Travel', 'amount' => 25, 'period' => 'quarter'])->assertSessionHasNoErrors();
    expect(cardPageOf($card))->annual_credits->toEqual(100);

    $this->actingAs($user)->delete(route('finance.card-credits.destroy', $credit))->assertRedirect();
    expect(CardCredit::query()->count())->toBe(0);
});

it('keeps credits and offers to the owner\'s own cards', function (string $kind, array $payload) {
    ['user' => $user] = rewardsCard();
    ['card' => $theirs] = rewardsCard();
    $loan = Holding::factory()->liability('auto_loan')->create(['user_id' => $user->id]);
    $record = $kind === 'credits' ? CardCredit::factory()->on($theirs)->create() : CardOffer::factory()->on($theirs)->create();

    $this->actingAs($user)->post(route("finance.card-{$kind}.store", $theirs), $payload)->assertNotFound();
    $this->actingAs($user)->post(route("finance.card-{$kind}.store", $loan), $payload)->assertNotFound();
    $this->actingAs($user)->patch(route("finance.card-{$kind}.update", $record), $payload)->assertNotFound();
    $this->actingAs($user)->delete(route("finance.card-{$kind}.destroy", $record))->assertNotFound();

    expect($record->newQuery()->count())->toBe(1);
})->with([
    'credits' => ['credits', ['name' => 'Streaming', 'amount' => 5, 'period' => 'month']],
    'offers' => ['offers', ['kind' => 'intro_apr', 'rate' => 0, 'starts_on' => '2026-10-01', 'ends_on' => '2027-10-01']],
]);

it('sets a card against the next best one, within what is left of that card\'s caps', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    chargeTo($card, ['name' => 'Food', 'category' => 'food', 'amount' => 500]);
    chargeTo($card, ['name' => 'Fun', 'category' => 'entertainment', 'amount' => 100]);
    chargeTo($card, ['name' => 'Annual fee', 'amount' => 96, 'frequency' => 'annual', 'schedule' => ['month' => 3, 'day' => 5], 'holding_id' => $card->id, 'cashback_rate' => 0]);

    Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'name' => 'Worse', 'cashback_rate' => 0.5]);
    $other = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'name' => 'Better', 'cashback_rate' => 1]);
    $groceries = CardReward::factory()->on($other)->create(['flow_category' => 'food', 'rate' => 5, 'cap_amount' => 6000, 'cap_period' => 'year']);
    // Half its cap is used already.
    chargeTo($other, ['category' => 'food', 'amount' => 250, 'card_reward_id' => $groceries->id]);

    $comparison = cardPageOf($card)['comparison'];

    // Food: $3,000 at 5% and $3,000 at 1%. Fun: $1,200 at 1%. Here: $7,200 at 2% less the fee.
    expect($comparison)->other_name->toBe('Better')->net->toEqual(48)->elsewhere->toEqual(192)->ahead->toEqual(-144)
        ->and(collect($comparison['rows'])->pluck('elsewhere', 'name')->all())->toEqual(['Food' => 180, 'Fun' => 12]);
});

it('judges an only card by its own fees, and an unused one not at all', function () {
    ['card' => $card] = rewardsCard();
    expect(cardPageOf($card)['comparison'])->toBeNull();

    chargeTo($card);
    expect(cardPageOf($card)['comparison'])->other_name->toBeNull()->elsewhere->toEqual(0)->ahead->toEqual(72);
});

it('names a card with no cashback set instead of comparing with it as if it paid none', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    chargeTo($card);
    $unset = Holding::factory()->liability('credit_card')->create(['user_id' => $user->id, 'name' => 'Unset', 'cashback_rate' => null]);

    expect(cardPageOf($card)['comparison'])->other_name->toBeNull()->unrated->toEqual([['id' => $unset->id, 'name' => 'Unset']]);

    $unset->update(['cashback_rate' => 0]);
    expect(cardPageOf($card)['comparison'])->other_name->toBe('Unset')->unrated->toBe([]);
});

// This statement so far

it('sets this statement\'s charges against what was planned on the card', function () {
    ['user' => $user, 'card' => $card, 'checking' => $checking] = rewardsCard();
    $account = bankAccountFor($card);
    $streaming = chargeTo($card, ['name' => 'Streaming']);
    $fee = chargeTo($card, ['name' => 'Annual fee', 'amount' => 96, 'frequency' => 'annual', 'schedule' => ['month' => 10, 'day' => 5], 'holding_id' => $card->id, 'cashback_rate' => 0]);
    $gym = Flow::factory()->create(['user_id' => $user->id, 'name' => 'Gym', 'amount' => 40, 'account_id' => $checking->id]);
    $charge = fn (float $amount, array $with = []): BankTransaction => BankTransaction::factory()->create(['plaid_account_id' => $account->id, 'amount' => $amount, 'on' => '2026-10-10', ...$with]);

    // The statement runs Sep 25 to Oct 24.
    $charge(310, ['flow_id' => $streaming->id, 'status' => 'approved', 'on' => '2026-09-25']);
    $charge(20, ['flow_id' => $streaming->id, 'guessed_as' => 'expense']);
    $charge(-5, ['flow_id' => $streaming->id, 'status' => 'approved']);
    $charge(96, ['flow_id' => $fee->id, 'status' => 'approved']);
    $charge(40, ['flow_id' => $gym->id, 'status' => 'approved', 'merchant_name' => 'The Gym']);
    $unknown = $charge(86.4, ['merchant_name' => 'Hardware store']);

    // None of these is spending in this statement.
    $charge(999, ['on' => '2026-09-24']);
    $charge(999, ['is_pending' => true]);
    $charge(999, ['status' => 'ignored']);
    $charge(999, ['removed_at' => now()]);
    $charge(-999, ['guessed_as' => 'transfer']);

    $activity = cardPageOf($card)['activity'];

    expect($activity)->opens_on->toBe('2026-09-25')->closes_on->toBe('2026-10-24')->days_left->toBe(9)
        ->monthly->toEqual(308)->planned->toEqual(396)->spent->toEqual(547.4)->unplanned_total->toEqual(126.4)
        ->and($activity['expenses'][$streaming->id])->toEqual(['monthly' => 300, 'planned' => 300, 'spent' => 325, 'last_on' => '2026-10-10'])
        ->and($activity['others'])->toHaveCount(1)
        ->and($activity['others'][0])->name->toBe('Annual fee')->kind->toBe('Fee')->monthly->toEqual(8)->planned->toEqual(96)->spent->toEqual(96)
        ->and(collect($activity['unplanned'])->keyBy('merchant')->map(fn (array $row): array => [$row['flow_name'], $row['can_add']])->all())
        ->toBe(['Hardware store' => [null, true], 'The Gym' => ['Gym', false]]);

    // Added to the plan, it is a planned one-time expense on the card.
    $this->actingAs($user)->post(route('finance.transactions.expense', $unknown), ['name' => 'Shelves', 'category' => 'other_expense', 'is_essential' => false])->assertSessionHasNoErrors();
    $activity = cardPageOf($card)['activity'];
    expect(collect($activity['unplanned'])->pluck('merchant')->all())->toBe(['The Gym'])
        ->and(collect($activity['others'])->firstWhere('name', 'Shelves'))->kind->toBe('One-time')->monthly->toBeNull()->planned->toEqual(86.4)->spent->toEqual(86.4);
});

it('counts each part of a split charge for its own expense, and an expense\'s terms as one', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $account = bankAccountFor($card);
    $before = chargeTo($card, ['name' => 'Phone', 'amount' => 50, 'schedule' => ['day' => 1], 'ends_on' => '2026-10-02']);
    $now = chargeTo($card, ['name' => 'Phone', 'amount' => 60, 'schedule' => ['day' => 10], 'starts_on' => '2026-10-03', 'series_id' => $before->id]);
    $match = TransactionMatch::query()->create(['user_id' => $user->id]);
    $match->lines()->create(['flow_id' => $before->id, 'amount' => 50]);
    $match->lines()->create(['flow_id' => $now->id, 'amount' => 25]);
    BankTransaction::factory()->create(['plaid_account_id' => $account->id, 'amount' => 75, 'on' => '2026-10-01', 'status' => 'approved', 'transaction_match_id' => $match->id]);

    $activity = cardPageOf($card)['activity'];

    expect($activity['expenses'])->toHaveCount(1)
        ->and($activity['expenses'][$now->id])->monthly->toEqual(60)->planned->toEqual(110)->spent->toEqual(75)
        ->and($activity['others'])->toBeEmpty()->and($activity['unplanned'])->toBeEmpty();
});

it('gives an expense with no set day its whole month beside its share of the statement\'s days', function () {
    ['card' => $card] = rewardsCard();
    bankAccountFor($card);
    $gas = chargeTo($card, ['name' => 'Gas', 'amount' => 200, 'schedule' => null]);

    // Six of September's 30 days and 24 of October's 31.
    expect(cardPageOf($card)['activity']['expenses'][$gas->id])->monthly->toEqual(200)->planned->toEqual(194.84);
});

it('has no statement so far on a card with no bank account', function () {
    ['card' => $card] = rewardsCard();
    chargeTo($card);

    expect(cardPageOf($card)['activity'])->toBeNull();
});

// Offers

it('adds, edits and removes an offer, keeping only its kind\'s figures', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $payload = ['kind' => 'welcome_bonus', 'bonus' => 600, 'spend' => 4000, 'rate' => 0, 'starts_on' => '2026-10-01', 'ends_on' => '2027-01-01'];

    $this->actingAs($user)->post(route('finance.card-offers.store', $card), $payload)->assertSessionHasNoErrors();
    $offer = CardOffer::query()->sole();
    expect($offer)->bonus->toBe(600.0)->rate->toBeNull();

    $this->actingAs($user)->patch(route('finance.card-offers.update', $offer), [...$payload, 'kind' => 'intro_apr'])->assertSessionHasNoErrors();
    expect($offer->fresh())->bonus->toBeNull()->spend->toBeNull()->rate->toBe(0.0);

    $this->actingAs($user)->delete(route('finance.card-offers.destroy', $offer))->assertRedirect();
    expect(CardOffer::query()->count())->toBe(0);
});

it('refuses an offer without its kind\'s figures, or one ending before it starts', function (array $payload, string $field) {
    ['user' => $user, 'card' => $card] = rewardsCard();

    $this->actingAs($user)->post(route('finance.card-offers.store', $card), ['starts_on' => '2026-10-01', 'ends_on' => '2027-01-01', ...$payload])->assertSessionHasErrors($field);
})->with([
    'a bonus of nothing' => [['kind' => 'welcome_bonus', 'spend' => 4000], 'bonus'],
    'a bonus for nothing' => [['kind' => 'welcome_bonus', 'bonus' => 600], 'spend'],
    'an intro APR with no rate' => [['kind' => 'intro_apr'], 'rate'],
    'dates the wrong way round' => [['kind' => 'intro_apr', 'rate' => 0, 'ends_on' => '2026-09-01'], 'ends_on'],
]);

it('measures a welcome bonus by the bank\'s charges since it started, fees left out', function () {
    ['card' => $card] = rewardsCard();
    $account = bankAccountFor($card);
    chargeTo($card, ['amount' => 730]);
    $fee = chargeTo($card, ['holding_id' => $card->id, 'cashback_rate' => 0, 'frequency' => 'annual', 'schedule' => ['month' => 3, 'day' => 5]]);
    CardOffer::factory()->on($card)->create(['spend' => 1000, 'starts_on' => '2026-09-01', 'ends_on' => '2026-11-01']);
    BankTransaction::factory()->create(['plaid_account_id' => $account->id, 'amount' => 760, 'on' => '2026-09-01']);
    BankTransaction::factory()->create(['plaid_account_id' => $account->id, 'amount' => 500, 'on' => '2026-08-31']);
    BankTransaction::factory()->approved($fee->id)->create(['plaid_account_id' => $account->id, 'amount' => 95, 'on' => '2026-09-10']);

    // $240 to go, at $24 a day.
    expect(cardPageOf($card)['offers'][0])->spent->toEqual(760)->remaining->toEqual(240)->used->toEqual(76)
        ->is_estimate->toBeFalse()->met_on->toBe('2026-10-25')->is_on_track->toBeTrue();
});

it('estimates a welcome bonus from the plan with no bank, says when it will be missed, and drops it once over', function () {
    ['card' => $card] = rewardsCard();
    chargeTo($card);
    CardOffer::factory()->on($card)->create(['spend' => 4000, 'starts_on' => '2026-09-01', 'ends_on' => '2026-11-01']);
    CardOffer::factory()->on($card)->create(['starts_on' => '2026-01-01', 'ends_on' => '2026-10-14']);

    $offers = cardPageOf($card)['offers'];

    expect($offers)->toHaveCount(1)
        ->and($offers[0])->spent->toEqual(300)->is_estimate->toBeTrue()->is_on_track->toBeFalse();
});

it('charges no interest on statements closing within an intro APR, and says what it leaves owing', function () {
    ['card' => $card] = rewardsCard(['pays_in_full' => false, 'monthly_contribution' => 100]);
    CardOffer::factory()->on($card)->introApr()->create(['starts_on' => '2026-09-01', 'ends_on' => '2026-12-24']);

    $page = cardPageOf($card);

    // $1,000 less $100 on each of the Oct, Nov and Dec statements; January's takes 2% of what is left.
    expect($page['apr'])->toEqual(0)
        ->and($page['offers'][0])->left_owing->toEqual(700)->days_left->toBe(70)
        ->and(collect($page['statements'])->pluck('interest', 'closes_on')->take(4)->all())->toEqual(['2026-10-24' => 0, '2026-11-24' => 0, '2026-12-24' => 0, '2027-01-24' => 14]);
});

it('works the payoff date out at the intro APR while it lasts, and the card\'s own after', function () {
    // $1,000 at 24%, $100 a month on the 19th.
    ['card' => $card] = rewardsCard(['pays_in_full' => false, 'monthly_contribution' => 100, 'payment_day' => 19]);
    $without = $card->fresh()->payoff;

    // Three payments with no interest, then $700 at 2% a month.
    $offer = CardOffer::factory()->on($card)->introApr()->create(['starts_on' => '2026-09-01', 'ends_on' => '2026-12-19']);
    $after = Amortization::schedule(700, 24, 100);
    expect($card->fresh()->payoff)->interest->toEqual($after['total_interest'])->on->toBe('2027-08-01')
        ->and($after['total_interest'])->toBeLessThan($without['interest']);

    $offer->update(['ends_on' => '2028-01-01']);
    expect($card->fresh()->payoff)->interest->toEqual(0)->on->toBe('2027-07-01');

    $offer->update(['ends_on' => '2026-10-14']);
    expect($card->fresh()->payoff)->toEqual($without);
});

// Statements

it('closes statements on the card\'s day and dues them on the next payment day, autopay paying the one in today\'s balance on its own due date', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    chargeTo($card);

    $statements = app(CardStatements::class)->between($card, app(Fleet::class)->flowLeaves(app(Fleet::class)->flows($user)), Profile::for($user), Carbon::parse('2026-09-01'), Carbon::parse('2026-11-30'));

    // Today's $1,000 is the statement that closed Sep 24, due Oct 19; the
    // next is the $300 landing on the 20th less its 2% back.
    expect($statements[0])->closes_on->toBe('2026-09-24')->due_on->toBe('2026-10-19')->balance->toBe(1000.0)->payment->toBe(1000.0)
        ->and($statements[1])
        ->closes_on->toBe('2026-10-24')->due_on->toBe('2026-11-19')->grace_days->toBe(26)
        ->balance->toBe(294.0)->payment->toBe(294.0)->carried->toBe(0.0)
        ->and($statements[2])->closes_on->toBe('2026-11-24')->balance->toBe(294.0)->interest->toBe(0.0);
});

it('works an autopaid card\'s statements out from the day its balance was known', function () {
    ['user' => $user, 'card' => $card] = rewardsCard(['balance_on' => '2026-09-30']);
    chargeTo($card, ['schedule' => ['day' => 27]]);

    $statements = app(CardStatements::class)->between($card, app(Fleet::class)->flowLeaves(app(Fleet::class)->flows($user)), Profile::for($user), Carbon::parse('2026-09-01'), Carbon::parse('2026-10-31'));

    // The $1,000 known on Sep 30 holds the Sep 24 statement and the $294 net
    // charged on the 27th, which the Oct 24 statement then starts from.
    expect($statements[0])->closes_on->toBe('2026-09-24')->balance->toBe(706.0)->payment->toBe(706.0)
        ->and($statements[1])->closes_on->toBe('2026-10-24')->balance->toBe(294.0)->payment->toBe(294.0);
});

it('carries what a card off autopay leaves unpaid, with interest, and pays rewards into an account instead of the statement', function () {
    ['user' => $user, 'card' => $card, 'checking' => $checking] = rewardsCard(['pays_in_full' => false, 'monthly_contribution' => 100, 'rewards_account_id' => null]);
    $card->update(['rewards_account_id' => $checking->id]);
    chargeTo($card);

    $statements = app(CardStatements::class)->upcoming($card->fresh(), app(Fleet::class)->flowLeaves(app(Fleet::class)->flows($user)), Profile::for($user), 2);

    expect($statements[0])->balance->toBe(1300.0)->cashback->toBe(6.0)->credit->toBe(0.0)->payment->toBe(100.0)->carried->toBe(1200.0)
        ->and($statements[1])->interest->toBe(24.0)->balance->toBe(1524.0);
});

it('finds the best day to buy: the day after a statement closes', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $statements = app(CardStatements::class)->upcoming($card, collect(), Profile::for($user));

    $insights = app(CardStatements::class)->insights($card, $statements, 300);

    // Bought Oct 25, closed Nov 24, due Dec 19.
    expect($insights)->best_purchase_on->toBe('2026-10-25')->best_float_days->toBe(55)->worst_float_days->toBe(26)
        ->monthly_interest_if_carried->toBe(6.0);
});

// Projections and cash

it('adds charges to the card in the projections, credits its cashback, and has autopay clear it from checking with no interest', function () {
    ['user' => $user, 'card' => $card, 'checking' => $checking] = rewardsCard();
    $fleet = app(Fleet::class);
    $routed = [['account_id' => null, 'card_id' => $card->id, 'cashback' => 0.02, 'direction' => 'expense', 'taxable_share' => 0.0, 'amounts' => [2026 => 7200]]];

    $ledger = app(FleetLedger::class)->run($fleet->leaves($fleet->holdings($user)), [2026], $routed);
    [$cardYear] = $ledger['holdings'][$card->id];
    [$checkingYear] = $ledger['holdings'][$checking->id];

    // January pays today's $1,000; each later month the $588 left by the one before.
    expect($cardYear)->growth->toBe(0.0)->charges->toBe(7200.0)->rewards->toEqualWithDelta(144, 0.001)->end->toEqualWithDelta(588, 0.001)
        ->and($checkingYear)->withdrawals->toEqualWithDelta(1000 + 11 * 588, 0.001);
});

it('routes an expense charged to a card to the card in the outlook, with its cashback after caps', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $flow = chargeTo($card);

    $row = app(OutlookBoard::class)->rows(app(Fleet::class)->flows($user), collect(), Profile::for($user))->firstWhere('id', $flow->id);

    expect($row)->card_id->toBe($card->id)->account_id->toBeNull()->cashback->toBe(0.02);
});

it('takes each autopaid statement out of checking on its due date in Month at a Glance', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    chargeTo($card);

    $cash = $this->actingAs($user)->get(route('finance.glance.month', ['year' => 2026, 'month' => 11]))->assertOk()->inertiaProps()['month_glance']['cash']['accounts'][0];
    $balances = collect($cash['series'])->pluck('balance', 'date');

    // Today's $1,000 was paid Oct 19; the Oct 24 statement is due Nov 19.
    expect($balances['2026-11-18'])->toEqual(9000)
        ->and($balances['2026-11-19'])->toEqual(8706);
});

// Pages

it('shows a card\'s rewards, charges and statements on its page, and every card\'s cashback on Income & expenses', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    chargeTo($card, ['name' => 'Streaming']);

    $this->actingAs($user)->get(route('finance.fleet.show', $card))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('card.monthly_cashback', 6)
            ->where('card.rows.0.name', 'Streaming')
            ->has('card.statements', 6)
            ->where('card.insights.best_purchase_on', '2026-10-25'));

    $this->actingAs($user)->get(route('finance.cashflow'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('card_rewards', ['monthly_cashback' => 6, 'annual_cashback' => 72]));
});

it('gives a page that is not a card no card section', function () {
    ['user' => $user, 'checking' => $checking] = rewardsCard();

    $this->actingAs($user)->get(route('finance.fleet.show', $checking))->assertOk()
        ->assertInertia(fn ($page) => $page->where('card', null));
});

it('takes Dining as an expense category, and as the one a bonus category matches', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();

    $this->actingAs($user)->post(route('finance.flows.store'), expensePayload(['category' => 'dining', 'name' => 'Eating out', 'is_essential' => false]))->assertSessionHasNoErrors();
    $this->actingAs($user)->post(route('finance.card-rewards.store', $card), ['name' => 'Restaurants', 'flow_category' => 'dining', 'rate' => 3])->assertSessionHasNoErrors();

    expect(Flow::query()->sole())->category_label->toBe('Dining')
        ->and(CardReward::query()->sole()->props['flow_category_label'])->toBe('Dining');
});

it('holds a card on autopay flat in the fleet projection, with no interest', function () {
    ['user' => $user, 'card' => $card] = rewardsCard();
    $fleet = app(Fleet::class);

    $series = app(FleetProjector::class)->project($fleet->leaves($fleet->holdings($user)), 120)['holdings'][$card->id];

    expect($series[120])->toEqual(1000.0);
});

it('leaves a card on autopay out of the high-rate interest', function () {
    ['user' => $user] = rewardsCard();

    $this->actingAs($user)->get(route('finance.overview'))
        ->assertInertia(fn ($page) => $page->where('insights', fn ($insights) => collect($insights)->doesntContain(fn ($insight) => str_contains($insight['title'], 'high-rate interest'))));
});
