<?php

use Illuminate\Support\Facades\Hash;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\CardCredit;
use App\Models\Finance\CardOffer;
use App\Models\Finance\CardReward;
use App\Models\Finance\ConversionReportEntry;
use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\FollowedPlan;
use App\Models\Finance\Holding;
use App\Models\Finance\IncomeDeferral;
use App\Models\Finance\IncomeShift;
use App\Models\Finance\LoanRecord;
use App\Models\Finance\MonteCarloRun;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookFlow;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Position;
use App\Models\Finance\Profile;
use App\Models\Finance\RealEstatePlan;
use App\Models\Finance\SocialSecurityEarning;
use App\Models\Finance\RealEstateStrategy;
use App\Models\Finance\SavingsStrategy;
use App\Models\Finance\Scenario;
use App\Models\Finance\SocialSecurityStrategy;
use App\Models\Finance\TaxPayment;
use App\Models\Finance\Transfer;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use App\Models\WotAccount;
use App\Models\WotBookmark;
use App\Models\WotCrewGuide;
use App\Models\WotCrewMember;
use App\Models\WotRecruit;
use App\Models\WotRecruitGroup;
use App\Models\WotTankCrew;
use App\Models\WotTankPurchase;

beforeEach(function () {
    config(['guest.password' => 'guest-password', 'guest.finance.scale' => 1.5]);
});

/** The owner whose data the guest is copied from. */
function guestSource(): User
{
    $owner = User::factory()->create();
    config(['guest.source_user_id' => $owner->id]);

    return $owner;
}

function guestUser(): User
{
    return User::query()->where('email', 'guest')->firstOrFail();
}

/**
 * A small fleet carrying a figure, a name and a reference in each place the
 * copy has to change one.
 *
 * @return array<string, mixed>
 */
function ownerFleet(User $owner): array
{
    Profile::query()->create(['user_id' => $owner->id, 'ss_monthly_benefit' => 2000]);

    $roth = Holding::factory()->for($owner)->retirement('roth', 'ira')->create(['name' => 'My Roth', 'balance' => 0, 'contributed' => 800]);
    $inside = Holding::factory()->inside($roth)->create(['name' => 'Real Bank brokerage', 'institution' => 'Real Bank', 'notes' => 'Account 1234', 'balance' => 1000, 'monthly_contribution' => 100]);
    Position::query()->create(['holding_id' => $inside->id, 'name' => 'Fidelity 500', 'symbol' => 'FXAIX', 'asset_class' => 'index_fund', 'value' => 400]);

    $home = Holding::factory()->for($owner)->ofType('real_estate')->create(['name' => '12 Elm St', 'balance' => 300000]);
    $mortgage = Holding::factory()->for($owner)->liability()->create(['name' => 'Elm St mortgage', 'balance' => 200000, 'secured_by_id' => $home->id]);

    $salary = Flow::factory()->for($owner)->income('salary')->create(['name' => 'BRI Salary', 'amount' => 5000, 'account_id' => $inside->id]);
    $household = Flow::factory()->for($owner)->create(['category' => 'household', 'name' => 'Our household', 'amount' => 0]);
    $groceries = Flow::factory()->for($owner)->create(['category' => 'food', 'name' => 'Costco run', 'amount' => 22.99, 'parent_id' => $household->id]);

    $outlook = Outlook::factory()->for($owner)->create(['name' => 'BRI shuts down', 'description' => 'BRI closes over 5y']);
    OutlookFlow::factory()->create(['outlook_id' => $outlook->id, 'flow_id' => $salary->id, 'overrides' => ['2032' => 100000]]);

    $strategy = ConversionStrategy::factory()->for($owner)->create(['name' => 'Convert at 60', 'kind' => 'fixed', 'conversion_amount' => 10000, 'overrides' => ['2030' => ['conversion' => 20000, 'withheld' => null]]]);
    ConversionReportEntry::factory()->create(['conversion_strategy_id' => $strategy->id, 'outlook_id' => $outlook->id]);
    RealEstatePlan::factory()->create(['user_id' => $owner->id, 'outlook_id' => $outlook->id]);
    $claim = SocialSecurityStrategy::factory()->create(['user_id' => $owner->id, 'name' => 'Wait for BRI']);
    $withdrawal = WithdrawalStrategy::factory()->create(['user_id' => $owner->id, 'social_security_strategy_id' => $claim->id]);
    OperationPlan::factory()->create(['user_id' => $owner->id, 'name' => 'Leave BRI', 'real_estate_strategy_id' => RealEstateStrategy::factory()->create(['user_id' => $owner->id])->id, 'purchase_cushion' => 5000, 'health_premium' => 700, 'outlook_id' => $outlook->id, 'social_security_strategy_id' => $claim->id, 'withdrawal_strategy_id' => $withdrawal->id, 'conversion_strategy_id' => $strategy->id, 'savings_strategy_id' => SavingsStrategy::factory()->paying($inside, 300, 200)->create(['user_id' => $owner->id, 'name' => 'Lakehouse fund'])->id])
        ->scenarios()->attach(Scenario::factory()->home(400000)->create(['user_id' => $owner->id, 'name' => 'Move by the lake', 'upfront_cost' => 1000, 'monthly_cost' => 100, 'interim_monthly_income' => 100, 'windfall_amount' => 1000, 'holding_id' => $inside->id, 'cost_basis' => 1000, 'monthly_rent' => 100, 'replaces_flow_id' => Flow::query()->onlyOwnedBy($owner)->where('direction', 'expense')->firstOrFail()->id]));
    FollowedPlan::factory()->create(['user_id' => $owner->id, 'operation_plan_id' => OperationPlan::query()->onlyOwnedBy($owner)->sole()->id, 'name' => 'Leave BRI', 'opening_money' => 1000, 'money' => ['2026' => 2000], 'net_worth' => ['2026' => 3000]]);

    LoanRecord::factory()->of($mortgage)->create(['payoff_amount' => 180000, 'amount' => 200000, 'cash_out' => 20000, 'account_id' => $inside->id, 'notes' => 'Elm St cash-out']);

    Transfer::factory()->for($owner)->create(['name' => 'Pay down Elm St', 'kind' => 'fixed', 'from_holding_id' => $inside->id, 'to_holding_id' => $mortgage->id, 'amount' => 300]);

    return compact('inside', 'home', 'mortgage', 'salary', 'household', 'groceries');
}

it('creates a verified guest who signs in with the username and the configured password', function () {
    guestSource();

    $this->artisan('guest:refresh')->assertSuccessful();

    $this->post('/login', ['email' => 'guest', 'password' => 'guest-password']);
    $this->assertAuthenticatedAs(guestUser());
    expect(guestUser()->hasVerifiedEmail())->toBeTrue();
});

it('refuses to run without a guest password', function () {
    guestSource();
    config(['guest.password' => null]);

    $this->artisan('guest:refresh')->assertFailed();

    $this->assertDatabaseMissing('users', ['email' => 'guest']);
});

it('resets the guest password and replaces the copy rather than adding to it on a second run', function () {
    $owner = guestSource();
    Holding::factory()->for($owner)->create();
    $this->artisan('guest:refresh');
    guestUser()->update(['password' => 'changed-by-a-visitor']);

    $this->artisan('guest:refresh')->assertSuccessful();

    expect(Hash::check('guest-password', guestUser()->password))->toBeTrue()
        ->and(Holding::query()->onlyOwnedBy(guestUser())->count())->toBe(1);
});

it('scales every amount in the copied fleet', function () {
    $owner = guestSource();
    ownerFleet($owner);
    Holding::factory()->for($owner)->liability('credit_card')->create(['credit_limit' => 4000]);
    SocialSecurityEarning::factory()->for($owner)->create(['year' => 2020, 'amount' => 40000]);

    $this->artisan('guest:refresh');

    $guest = guestUser();
    expect(Profile::query()->onlyOwnedBy($guest)->value('ss_monthly_benefit'))->toEqual(3000)
        ->and(Holding::query()->onlyOwnedBy($guest)->where('type', 'brokerage')->first())
        ->balance->toEqual(1500)
        ->monthly_contribution->toEqual(150)
        ->and(Holding::query()->onlyOwnedBy($guest)->where('type', 'credit_card')->value('credit_limit'))->toEqual(6000)
        ->and(Position::query()->whereRelation('holding', 'user_id', $guest->id)->value('value'))->toEqual(600)
        ->and(Flow::query()->onlyOwnedBy($guest)->where('category', 'salary')->value('amount'))->toEqual(7500)
        ->and(Flow::query()->onlyOwnedBy($guest)->where('category', 'food')->value('amount'))->toEqual(34.49)
        ->and(OutlookFlow::query()->whereRelation('outlook', 'user_id', $guest->id)->first()->overrides)->toEqual(['2032' => 150000])
        ->and(ConversionStrategy::query()->onlyOwnedBy($guest)->first())
        ->conversion_amount->toEqual(15000)
        ->overrides->toEqual(['2030' => ['conversion' => 30000, 'withheld' => null]])
        ->and(Transfer::query()->onlyOwnedBy($guest)->value('amount'))->toEqual(450)
        ->and(SocialSecurityEarning::recordFor($guest, 'self'))->toEqual([2020 => 60000])
        ->and(LoanRecord::query()->onlyOwnedBy($guest)->whereNotNull('payoff_amount')->sole())
        ->payoff_amount->toEqual(270000)
        ->cash_out->toEqual(30000)
        ->notes->toBeNull()
        ->holding->user_id->toBe($guest->id)
        ->account->user_id->toBe($guest->id);
});

it('replaces every name in the copied fleet and drops institutions, notes and descriptions', function () {
    ownerFleet(guestSource());

    $this->artisan('guest:refresh');

    $guest = guestUser();
    $brokerage = Holding::query()->onlyOwnedBy($guest)->where('type', 'brokerage')->first();
    expect(Holding::query()->onlyOwnedBy($guest)->orderBy('id')->pluck('name')->all())->toBe(['Roth IRA', 'Brokerage account', 'Real estate', 'Mortgage'])
        ->and($brokerage->institution)->toBeNull()
        ->and($brokerage->notes)->toBeNull()
        ->and(Position::query()->where('holding_id', $brokerage->id)->first())
        ->name->toBe('Index fund')
        ->symbol->toBeNull()
        ->and(Flow::query()->onlyOwnedBy($guest)->orderBy('id')->pluck('name')->all())->toBe(['W-2 salary', 'Household expenses', 'Food'])
        ->and(Outlook::query()->onlyOwnedBy($guest)->first())
        ->name->toBe('Outlook 1')
        ->description->toBeNull()
        ->and(ConversionStrategy::query()->onlyOwnedBy($guest)->value('name'))->toBe('Fixed amount each year')
        ->and(Transfer::query()->onlyOwnedBy($guest)->value('name'))->toBe('A fixed amount each month');
});

it('points every copied reference at the guest\'s copy and leaves the owner\'s fleet as it was', function () {
    $owner = guestSource();
    $fleet = ownerFleet($owner);
    Flow::factory()->for($owner)->create(['category' => 'housing', 'amount' => 0, 'percent' => 8, 'percent_of_id' => $fleet['salary']->id]);
    $flotilla = Flotilla::factory()->for($owner)->create(['name' => '12 Elm St']);
    $fleet['home']->update(['flotilla_id' => $flotilla->id]);
    PaycheckLine::factory()->on($fleet['salary'], 'employer_match')->create(['name' => 'Real Bank match', 'basis' => 'percent', 'amount' => 5, 'account_id' => $fleet['inside']->id]);
    PaycheckLine::factory()->on($fleet['salary'], 'federal_withholding')->create(['amount' => 200]);
    TaxPayment::factory()->for($owner)->create(['amount' => 1000, 'notes' => 'Confirmation 555']);
    IncomeShift::factory()->of($fleet['salary'])->create(['amount' => 1000, 'notes' => 'Real deferral']);
    IncomeDeferral::factory()->of($fleet['salary'])->create(['notes' => 'Paid late by agreement']);

    $this->artisan('guest:refresh');

    $guest = guestUser();
    $holdings = Holding::query()->onlyOwnedBy($guest)->get()->keyBy('type');
    $flows = Flow::query()->onlyOwnedBy($guest)->get()->keyBy('category');
    $outlook = Outlook::query()->onlyOwnedBy($guest)->first();
    $strategy = ConversionStrategy::query()->onlyOwnedBy($guest)->first();
    expect($holdings['brokerage']->parent_id)->toBe($holdings['retirement']->id)
        ->and($holdings['mortgage']->secured_by_id)->toBe($holdings['real_estate']->id)
        ->and($flows['salary']->account_id)->toBe($holdings['brokerage']->id)
        ->and($flows['food']->parent_id)->toBe($flows['household']->id)
        ->and($flows['housing']->percent_of_id)->toBe($flows['salary']->id)
        ->and($holdings['real_estate']->flotilla_id)->toBe(Flotilla::query()->onlyOwnedBy($guest)->sole()->id)
        ->and(IncomeShift::query()->onlyOwnedBy($guest)->sole())->flow_id->toBe($flows['salary']->id)->amount->toEqual(1500)->notes->toBeNull()
        ->and(IncomeDeferral::query()->onlyOwnedBy($guest)->sole())->flow_id->toBe($flows['salary']->id)->notes->toBeNull()
        ->and(TaxPayment::query()->onlyOwnedBy($guest)->sole())->amount->toEqual(1500)->notes->toBeNull()
        ->and(PaycheckLine::query()->onlyOwnedBy($guest)->orderBy('id')->get()->map->only(['flow_id', 'account_id', 'name', 'amount'])->all())->toEqual([
            // A percent stays a percent; a sum is scaled, and a name dropped.
            ['flow_id' => $flows['salary']->id, 'account_id' => $holdings['brokerage']->id, 'name' => null, 'amount' => 5.0],
            ['flow_id' => $flows['salary']->id, 'account_id' => null, 'name' => null, 'amount' => 300.0],
        ])
        ->and(Flotilla::query()->onlyOwnedBy($guest)->sole()->name)->toBe('Real Estate 1')
        ->and(OutlookFlow::query()->where('outlook_id', $outlook->id)->value('flow_id'))->toBe($flows['salary']->id)
        ->and(RealEstatePlan::query()->onlyOwnedBy($guest)->sole()->outlook_id)->toBe($outlook->id)
        ->and(Holding::query()->onlyOwnedBy($guest)->where('type', 'retirement')->sole()->contributed)->toEqual(round(800 * config('guest.finance.scale'), 2))
        ->and($scenario = OperationPlan::query()->onlyOwnedBy($guest)->sole()->scenarios->sole())->name->toBe('Scenario 1')
        ->and($scenario->user_id)->toBe($guest->id)
        ->and($followed = FollowedPlan::query()->onlyOwnedBy($guest)->sole())->name->toBe('Plan 1')
        ->and($followed->operation_plan_id)->toBe(OperationPlan::query()->onlyOwnedBy($guest)->sole()->id)
        ->and([$followed->opening_money, $followed->money, $followed->net_worth])->toEqual([1000 * config('guest.finance.scale'), [2026 => 2000 * config('guest.finance.scale')], [2026 => 3000 * config('guest.finance.scale')]])
        ->and(OperationPlan::query()->onlyOwnedBy($guest)->sole()->health_premium)->toEqual(round(700 * config('guest.finance.scale'), 2))
        ->and(OperationPlan::query()->onlyOwnedBy($guest)->sole()->realEstateStrategy->user_id)->toBe($guest->id)
        ->and(OperationPlan::query()->onlyOwnedBy($guest)->sole()->purchase_cushion)->toEqual(round(5000 * config('guest.finance.scale'), 2))
        ->and($savings = OperationPlan::query()->onlyOwnedBy($guest)->sole()->savingsStrategy)->name->toBe('Savings strategy 1')
        ->and([$savings->user_id, $savings->steps->sole()->holding->user_id])->toBe([$guest->id, $guest->id])
        ->and($savings->steps->sole()->only(['monthly_amount', 'employer_amount']))->toEqual(['monthly_amount' => round(300 * config('guest.finance.scale'), 2), 'employer_amount' => round(200 * config('guest.finance.scale'), 2)])
        ->and($scenario->replacesFlow->user_id)->toBe($guest->id)
        ->and($scenario->holding->user_id)->toBe($guest->id)
        ->and($scenario->only(['price', 'upfront_cost', 'monthly_cost', 'interim_monthly_income', 'windfall_amount', 'cost_basis', 'monthly_rent']))->toEqual(array_map(fn (int $amount): float => round($amount * config('guest.finance.scale'), 2), ['price' => 400000, 'upfront_cost' => 1000, 'monthly_cost' => 100, 'interim_monthly_income' => 100, 'windfall_amount' => 1000, 'cost_basis' => 1000, 'monthly_rent' => 100]))
        ->and(OperationPlan::query()->onlyOwnedBy($guest)->sole()->only(['name', 'outlook_id', 'social_security_strategy_id', 'withdrawal_strategy_id', 'conversion_strategy_id']))->toBe([
            'name' => 'Plan 1',
            'outlook_id' => $outlook->id,
            'social_security_strategy_id' => SocialSecurityStrategy::query()->onlyOwnedBy($guest)->sole()->id,
            'withdrawal_strategy_id' => WithdrawalStrategy::query()->onlyOwnedBy($guest)->sole()->id,
            'conversion_strategy_id' => $strategy->id,
        ])
        ->and(WithdrawalStrategy::query()->onlyOwnedBy($guest)->sole()->social_security_strategy_id)->toBe(SocialSecurityStrategy::query()->onlyOwnedBy($guest)->sole()->id)
        ->and(ConversionReportEntry::query()->onlyOwnedBy($guest)->first())
        ->conversion_strategy_id->toBe($strategy->id)
        ->outlook_id->toBe($outlook->id)
        ->and(Transfer::query()->onlyOwnedBy($guest)->first())
        ->from_holding_id->toBe($holdings['brokerage']->id)
        ->to_holding_id->toBe($holdings['mortgage']->id)
        ->and($fleet['inside']->fresh())
        ->name->toBe('Real Bank brokerage')
        ->balance->toEqual(1000)
        ->and(Holding::query()->onlyOwnedBy($owner)->count())->toBe(4);
});

it('copies balance updates with each account\'s balance under the guest\'s own names', function () {
    $owner = guestSource();
    $fleet = ownerFleet($owner);
    $update = BalanceUpdate::factory()->for($owner)->create(['net_worth' => 1000, 'assets' => 1000, 'liabilities' => 0, 'projection' => ['2026-11' => 1000], 'note' => 'After payday']);
    $update->lines()->create(['holding_id' => $fleet['inside']->id, 'name' => 'Real Bank brokerage', 'side' => 'asset', 'balance' => 1000]);
    $update->lines()->create(['holding_id' => null, 'name' => 'Closed Real Bank card', 'side' => 'liability', 'balance' => 10]);

    $this->artisan('guest:refresh');

    $copy = BalanceUpdate::query()->onlyOwnedBy(guestUser())->sole();
    $brokerage = Holding::query()->onlyOwnedBy(guestUser())->where('type', 'brokerage')->sole();

    expect($copy)->net_worth->toEqual(1500)->note->toBeNull()->projection->toEqual(['2026-11' => 1500])
        ->and($copy->lines()->orderBy('id')->get()->map->only(['holding_id', 'name', 'balance'])->all())->toEqual([
            ['holding_id' => $brokerage->id, 'name' => $brokerage->name, 'balance' => 1500.0],
            ['holding_id' => null, 'name' => 'Account', 'balance' => 15.0],
        ]);
});

it('points the profile\'s glance accounts at the guest\'s copies', function () {
    $owner = guestSource();
    $fleet = ownerFleet($owner);
    Profile::query()->onlyOwnedBy($owner)->update(['glance_account_ids' => json_encode([$fleet['inside']->id]), 'tax_payment_account_id' => $fleet['inside']->id]);

    $this->artisan('guest:refresh');

    $brokerage = Holding::query()->onlyOwnedBy(guestUser())->where('type', 'brokerage')->sole();

    expect(Profile::query()->onlyOwnedBy(guestUser())->sole())
        ->glance_account_ids->toBe([$brokerage->id])
        ->tax_payment_account_id->toBe($brokerage->id);
});

it('copies the Monte Carlo settings without the owner\'s stored results', function () {
    $owner = guestSource();
    MonteCarloRun::factory()->for($owner)->create(['runs' => 500, 'status' => 'done', 'inputs_hash' => 'abc', 'results' => ['median' => 1], 'ran_at' => now()]);

    $this->artisan('guest:refresh');

    expect(MonteCarloRun::query()->onlyOwnedBy(guestUser())->first())
        ->runs->toBe(500)
        ->status->toBe('idle')
        ->inputs_hash->toBeNull()
        ->results->toBeNull()
        ->ran_at->toBeNull();
});

it('links the guest to the owner\'s Wargaming account without its token and copies what was entered by hand', function () {
    $owner = guestSource();
    $account = WotAccount::factory()->for($owner)->create(['account_id' => 1005000001, 'nickname' => 'Owner']);
    WotTankPurchase::query()->create(['wot_account_id' => $account->id, 'tank_id' => 1, 'research_xp' => 4200]);
    $crew = WotTankCrew::query()->create(['wot_account_id' => $account->id, 'tank_id' => 1]);
    WotCrewMember::query()->create(['wot_tank_crew_id' => $crew->id, 'slot' => 0, 'skill_level' => 3]);
    $guide = WotCrewGuide::factory()->create(['wot_account_id' => $account->id, 'name' => 'Heavy']);
    $guide->roles()->create(['role' => 'commander', 'included' => ['sixth_sense'], 'notes' => 'First']);
    WotBookmark::query()->create(['user_id' => $owner->id, 'label' => 'Tomato', 'url' => 'https://tomato.gg', 'position' => 0]);
    $group = WotRecruitGroup::query()->create(['wot_account_id' => $account->id, 'name' => 'Heavies']);
    WotRecruit::query()->create(['wot_account_id' => $account->id, 'wot_recruit_group_id' => $group->id, 'skills' => 4]);
    WotRecruit::query()->create(['wot_account_id' => $account->id, 'skills' => 2]);

    $this->artisan('guest:refresh');

    $guestAccount = guestUser()->wotAccount;
    $guestGroup = WotRecruitGroup::query()->where('wot_account_id', $guestAccount->id)->sole();
    expect($guestAccount)
        ->account_id->toBe(1005000001)
        ->nickname->toBe('Owner')
        ->access_token->toBeNull()
        ->and(WotTankPurchase::query()->where('wot_account_id', $guestAccount->id)->value('research_xp'))->toBe(4200)
        ->and(WotCrewMember::query()->whereRelation('crew', 'wot_account_id', $guestAccount->id)->value('skill_level'))->toBe(3)
        ->and(WotCrewGuide::query()->where('wot_account_id', $guestAccount->id)->first()->roles->first())
        ->role->toBe('commander')
        ->included->toBe(['sixth_sense'])
        ->and(WotBookmark::query()->where('user_id', guestUser()->id)->value('label'))->toBe('Tomato')
        // Recruits follow their group to the guest's copy of it, not the owner's.
        ->and($guestGroup->name)->toBe('Heavies')
        ->and(WotRecruit::query()->where('wot_account_id', $guestAccount->id)->orderBy('skills')->pluck('wot_recruit_group_id')->all())
        ->toBe([null, $guestGroup->id])
        ->and($account->fresh()->access_token)->not->toBeNull();
});

it('copies a card\'s bonus categories, generically named with their caps scaled, and the expenses charged to it', function () {
    $owner = guestSource();
    $checking = Holding::factory()->for($owner)->ofType('checking')->create();
    $card = Holding::factory()->for($owner)->liability('credit_card')->create(['cashback_rate' => 2, 'rewards_account_id' => $checking->id]);
    $reward = CardReward::factory()->on($card)->create(['name' => 'Costco only', 'flow_category' => 'food', 'rate' => 4, 'cap_amount' => 1000, 'cap_period' => 'quarter']);
    Flow::factory()->for($owner)->create(['category' => 'food', 'card_id' => $card->id, 'card_reward_id' => $reward->id]);
    CardCredit::factory()->on($card)->create(['name' => 'Hulu credit', 'amount' => 10]);
    CardOffer::factory()->on($card)->create(['bonus' => 200, 'spend' => 1000]);

    $this->artisan('guest:refresh')->assertSuccessful();

    $guestCard = Holding::query()->onlyOwnedBy(guestUser())->where('type', 'credit_card')->sole();
    $guestReward = CardReward::query()->onlyOwnedBy(guestUser())->sole();

    expect($guestCard)->cashback_rate->toBe(2.0)
        ->rewards_account_id->toBe(Holding::query()->onlyOwnedBy(guestUser())->where('type', 'checking')->value('id'))
        ->and($guestReward)->holding_id->toBe($guestCard->id)->name->toBe('Food')->rate->toBe(4.0)->cap_amount->toEqual(1500)
        ->and(Flow::query()->onlyOwnedBy(guestUser())->sole())->card_id->toBe($guestCard->id)->card_reward_id->toBe($guestReward->id)
        ->and(CardCredit::query()->onlyOwnedBy(guestUser())->sole())->holding_id->toBe($guestCard->id)->name->toBe('Statement credit')->amount->toEqual(15)
        ->and(CardOffer::query()->onlyOwnedBy(guestUser())->sole())->holding_id->toBe($guestCard->id)->bonus->toEqual(300)->spend->toEqual(1500);
});

it('leaves the guest unlinked when the owner has no Wargaming account', function () {
    guestSource();

    $this->artisan('guest:refresh')->assertSuccessful();

    expect(guestUser()->wotAccount)->toBeNull();
});
