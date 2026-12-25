<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Finance\ActualController;
use App\Http\Controllers\Finance\ArmadaController;
use App\Http\Controllers\Finance\BalanceUpdateController;
use App\Http\Controllers\Finance\BankTransactionController;
use App\Http\Controllers\Finance\BillSkipController;
use App\Http\Controllers\Finance\CalculatorController;
use App\Http\Controllers\Finance\CardChargeController;
use App\Http\Controllers\Finance\CardCreditController;
use App\Http\Controllers\Finance\CardExclusionController;
use App\Http\Controllers\Finance\CardOfferController;
use App\Http\Controllers\Finance\CardRewardController;
use App\Http\Controllers\Finance\ConversionReportController;
use App\Http\Controllers\Finance\ConversionStrategyController;
use App\Http\Controllers\Finance\EscrowController;
use App\Http\Controllers\Finance\ExpenseController;
use App\Http\Controllers\Finance\ExpenseTermController;
use App\Http\Controllers\Finance\FleetController;
use App\Http\Controllers\Finance\FlotillaController;
use App\Http\Controllers\Finance\FlowController;
use App\Http\Controllers\Finance\FollowedPlanController;
use App\Http\Controllers\Finance\GlanceController;
use App\Http\Controllers\Finance\GlanceSettingsController;
use App\Http\Controllers\Finance\HouseholdController;
use App\Http\Controllers\Finance\IncomeAdjustmentController;
use App\Http\Controllers\Finance\IncomeBucketController;
use App\Http\Controllers\Finance\IncomeController;
use App\Http\Controllers\Finance\IncomeDeferralController;
use App\Http\Controllers\Finance\IncomeShiftController;
use App\Http\Controllers\Finance\LoanRecordController;
use App\Http\Controllers\Finance\MonteCarloController;
use App\Http\Controllers\Finance\OperationPlanController;
use App\Http\Controllers\Finance\OutlookController;
use App\Http\Controllers\Finance\OutlookFlowController;
use App\Http\Controllers\Finance\OutlookHoldingController;
use App\Http\Controllers\Finance\OverviewController;
use App\Http\Controllers\Finance\PaycheckController;
use App\Http\Controllers\Finance\PlaidConnectionController;
use App\Http\Controllers\Finance\PositionController;
use App\Http\Controllers\Finance\ProjectorController;
use App\Http\Controllers\Finance\RealEstateController;
use App\Http\Controllers\Finance\RealEstateStrategyController;
use App\Http\Controllers\Finance\ReconcileController;
use App\Http\Controllers\Finance\RetirementController;
use App\Http\Controllers\Finance\SavingsStrategyController;
use App\Http\Controllers\Finance\ScenarioController;
use App\Http\Controllers\Finance\SettingsController;
use App\Http\Controllers\Finance\SocialSecurityController;
use App\Http\Controllers\Finance\SocialSecurityProjectorController;
use App\Http\Controllers\Finance\TaxController;
use App\Http\Controllers\Finance\TaxPaymentController;
use App\Http\Controllers\Finance\TransferController;
use App\Http\Controllers\Finance\WithdrawalStrategyController;
use App\Http\Middleware\RefuseGuest;

/*
 * The Financial Fleet sub-project. Mounted at /finance by routes/web.php,
 * which also applies its Inertia middleware and the auth guard to the whole
 * group — every route here is personal to the signed-in user.
 *
 * Two kinds of route: the fleet itself (holdings, positions, flows, outlooks,
 * balance updates), which is ordinary CRUD, and the tools, which are all GETs that
 * render from the query string so a set of inputs is a URL you can keep.
 */

Route::get('/', [OverviewController::class, 'index'])->name('overview');

// The fleet: assets and liabilities, and what sits inside an account.
Route::get('/fleet', [FleetController::class, 'index'])->name('fleet');
Route::post('/fleet', [FleetController::class, 'store'])->name('fleet.store');
// Before the holding's own page, which would take "history" for one.
Route::get('/fleet/history', [BalanceUpdateController::class, 'index'])->name('balance-updates');
Route::get('/fleet/{holding}', [FleetController::class, 'show'])->name('fleet.show');
Route::patch('/fleet/{holding}', [FleetController::class, 'update'])->name('fleet.update');
Route::delete('/fleet/{holding}', [FleetController::class, 'destroy'])->name('fleet.destroy');

// Flotillas: an asset with the loans against it and what it earns and costs.
Route::post('/flotillas', [FlotillaController::class, 'store'])->name('flotillas.store');
Route::get('/flotillas/{flotilla}', [FlotillaController::class, 'show'])->name('flotillas.show');
Route::patch('/flotillas/{flotilla}', [FlotillaController::class, 'update'])->name('flotillas.update');
Route::delete('/flotillas/{flotilla}', [FlotillaController::class, 'destroy'])->name('flotillas.destroy');

// The escrow paid with a mortgage, amount by amount.
Route::put('/fleet/{holding}/escrow', [EscrowController::class, 'update'])->name('escrow.update');

// A debt's loan records: the original and each refinance, which is what is added.
Route::post('/fleet/{holding}/loan-records', [LoanRecordController::class, 'store'])->name('loan-records.store');
Route::patch('/loan-records/{loanRecord}', [LoanRecordController::class, 'update'])->name('loan-records.update');
Route::delete('/loan-records/{loanRecord}', [LoanRecordController::class, 'destroy'])->name('loan-records.destroy');

// A credit card's bonus categories.
Route::post('/fleet/{holding}/card-rewards', [CardRewardController::class, 'store'])->name('card-rewards.store');
Route::patch('/card-rewards/{cardReward}', [CardRewardController::class, 'update'])->name('card-rewards.update');
Route::delete('/card-rewards/{cardReward}', [CardRewardController::class, 'destroy'])->name('card-rewards.destroy');
// A card's statement credits, and its welcome bonus or intro APR.
Route::post('/fleet/{holding}/card-credits', [CardCreditController::class, 'store'])->name('card-credits.store');
Route::patch('/card-credits/{cardCredit}', [CardCreditController::class, 'update'])->name('card-credits.update');
Route::delete('/card-credits/{cardCredit}', [CardCreditController::class, 'destroy'])->name('card-credits.destroy');
Route::post('/fleet/{holding}/card-offers', [CardOfferController::class, 'store'])->name('card-offers.store');
Route::patch('/card-offers/{cardOffer}', [CardOfferController::class, 'update'])->name('card-offers.update');
Route::delete('/card-offers/{cardOffer}', [CardOfferController::class, 'destroy'])->name('card-offers.destroy');
// An expense that can't go on a card, so no card suggests it.
Route::post('/flows/{flow}/card-exclusion', [CardExclusionController::class, 'store'])->name('card-exclusions.store');
Route::delete('/flows/{flow}/card-exclusion', [CardExclusionController::class, 'destroy'])->name('card-exclusions.destroy');
// An expense moved onto a card from the card's page.
Route::post('/fleet/{holding}/charges', [CardChargeController::class, 'store'])->name('card-charges.store');

Route::post('/fleet/{holding}/positions', [PositionController::class, 'store'])->name('positions.store');
Route::patch('/positions/{position}', [PositionController::class, 'update'])->name('positions.update');
Route::delete('/positions/{position}', [PositionController::class, 'destroy'])->name('positions.destroy');

// Armadas: the fleet in named parts. `assign` comes before the wildcard so it
// is not read as an armada's id.
Route::get('/armadas', [ArmadaController::class, 'index'])->name('armadas');
Route::post('/armadas', [ArmadaController::class, 'store'])->name('armadas.store');
Route::put('/armadas/assign', [ArmadaController::class, 'assign'])->name('armadas.assign');
Route::get('/armadas/{armada}', [ArmadaController::class, 'show'])->name('armadas.show');
Route::patch('/armadas/{armada}', [ArmadaController::class, 'update'])->name('armadas.update');
Route::delete('/armadas/{armada}', [ArmadaController::class, 'destroy'])->name('armadas.destroy');

// Income and expenses.
Route::get('/cashflow', [FlowController::class, 'index'])->name('cashflow');
// Which card each expense earns the most on.
Route::get('/cashflow/card-rewards', [CardRewardController::class, 'index'])->name('card-rewards');
Route::get('/cashflow/household', [HouseholdController::class, 'index'])->name('household');
// Income buckets: one-time incomes under one name.
Route::get('/cashflow/buckets/{flow}', [IncomeBucketController::class, 'show'])->name('buckets.show');
Route::post('/cashflow/buckets/{flow}/items', [IncomeBucketController::class, 'gather'])->name('buckets.gather');
// A recurring income's own page, where its payments can be deferred and
// its changes in pay (raises, rent increases, hours cut) recorded.
Route::get('/cashflow/incomes/{flow}', [IncomeController::class, 'show'])->name('incomes.show');
// An expense's own page: its history of terms — each price, frequency or
// stretch it ran for — and what was recorded for it month by month.
Route::get('/cashflow/expenses/{flow}', [ExpenseController::class, 'show'])->name('expenses.show');
Route::post('/cashflow/expenses/{expense}/terms', [ExpenseTermController::class, 'store'])->name('expense-terms.store');
Route::put('/cashflow/expenses/{expense}/stop', [ExpenseTermController::class, 'stop'])->name('expense-terms.stop');
Route::post('/cashflow/expenses/{expense}/joined', [ExpenseTermController::class, 'join'])->name('expense-terms.join');
Route::delete('/expense-terms/{flow}', [ExpenseTermController::class, 'destroy'])->name('expense-terms.destroy');
Route::post('/flows', [FlowController::class, 'store'])->name('flows.store');
Route::patch('/flows/{flow}', [FlowController::class, 'update'])->name('flows.update');
Route::delete('/flows/{flow}', [FlowController::class, 'destroy'])->name('flows.destroy');
Route::post('/income-deferrals', [IncomeDeferralController::class, 'store'])->name('income-deferrals.store');
Route::patch('/income-deferrals/{deferral}', [IncomeDeferralController::class, 'update'])->name('income-deferrals.update');
Route::delete('/income-deferrals/{deferral}', [IncomeDeferralController::class, 'destroy'])->name('income-deferrals.destroy');
Route::post('/income-adjustments', [IncomeAdjustmentController::class, 'store'])->name('income-adjustments.store');
Route::patch('/income-adjustments/{adjustment}', [IncomeAdjustmentController::class, 'update'])->name('income-adjustments.update');
Route::delete('/income-adjustments/{adjustment}', [IncomeAdjustmentController::class, 'destroy'])->name('income-adjustments.destroy');

// A job's paycheck: deductions, taxes withheld, and benefits on top.
Route::get('/paychecks/{flow}', [PaycheckController::class, 'show'])->name('paychecks.show');
Route::post('/paychecks/{flow}/lines', [PaycheckController::class, 'store'])->name('paychecks.lines.store');
Route::patch('/paycheck-lines/{line}', [PaycheckController::class, 'update'])->name('paychecks.lines.update');
Route::delete('/paycheck-lines/{line}', [PaycheckController::class, 'destroy'])->name('paychecks.lines.destroy');

// Automated transfers, listed on the income & expenses page.
Route::post('/transfers', [TransferController::class, 'store'])->name('transfers.store');
Route::patch('/transfers/{transfer}', [TransferController::class, 'update'])->name('transfers.update');
Route::delete('/transfers/{transfer}', [TransferController::class, 'destroy'])->name('transfers.destroy');

// Outlooks & outlooks: what each flow is assumed to do from here on.
Route::get('/outlooks', [OutlookController::class, 'index'])->name('outlooks');
Route::post('/outlooks', [OutlookController::class, 'store'])->name('outlooks.store');
Route::get('/outlooks/{outlook}', [OutlookController::class, 'show'])->name('outlooks.show');
Route::patch('/outlooks/{outlook}', [OutlookController::class, 'update'])->name('outlooks.update');
Route::delete('/outlooks/{outlook}', [OutlookController::class, 'destroy'])->name('outlooks.destroy');
Route::post('/outlooks/{outlook}/duplicate', [OutlookController::class, 'duplicate'])->name('outlooks.duplicate');
// PUT: an outlook's settings for one flow are written whole, like an actual.
Route::put('/outlooks/{outlook}/flows/{flow}', [OutlookFlowController::class, 'update'])->name('outlooks.flows.update');
Route::put('/outlooks/{outlook}/holdings/{holding}', [OutlookHoldingController::class, 'update'])->name('outlooks.holdings.update');
Route::put('/outlooks/{outlook}/rates', [OutlookFlowController::class, 'updateRates'])->name('outlooks.rates.update');

// At a glance: a year (and a month) as planned, beside what happened.
Route::get('/glance', [GlanceController::class, 'index'])->name('glance');
Route::get('/glance/{year}', [GlanceController::class, 'year'])->whereNumber('year')->name('glance.year');
Route::get('/glance/{year}/{month}', [GlanceController::class, 'month'])->whereNumber(['year', 'month'])->name('glance.month');
// PUT, keyed by the flow: one figure per flow per month, written whole. The
// month travels in the body because it is part of what is being recorded.
Route::put('/glance/actuals/{flow}', [ActualController::class, 'update'])->name('glance.actual');
// Every quick balance update is kept, so saving one creates one.
Route::post('/glance/balance-updates', [BalanceUpdateController::class, 'store'])->name('balance-updates.store');
Route::put('/glance/balance-updates/{balanceUpdate}', [BalanceUpdateController::class, 'update'])->name('balance-updates.update');
Route::delete('/glance/balance-updates/{balanceUpdate}', [BalanceUpdateController::class, 'destroy'])->name('balance-updates.destroy');
Route::put('/glance/settings', [GlanceSettingsController::class, 'update'])->name('glance.settings.update');

// The tools. Read-only, and driven entirely by the query string.
// The Projectors are tabs, one tool to a tab; each account projector (IRAs,
// 401(k)s, 457(b)s, HSAs) only for a fleet holding such an account. The old
// single projector's address still lands here.
// Which dollars every projector shows: one choice, kept on the profile.
Route::put('/projectors/dollars', [ProjectorController::class, 'updateDollars'])->name('projectors.dollars');
Route::get('/projectors/{tool}/export.csv', [ProjectorController::class, 'export'])->whereIn('tool', array_keys(config('finance.account_projectors')))->name('projectors.export');
Route::get('/projectors/{tool?}', [ProjectorController::class, 'index'])->whereIn('tool', ['portfolio', 'real-estate', 'social-security', ...array_keys(config('finance.account_projectors'))])->name('projectors');
// The Social Security projector's saved past earnings, a person's whole
// record at a time, and its projected benefits sent to the Strategizer.
Route::put('/projectors/social-security/earnings', [SocialSecurityProjectorController::class, 'updateEarnings'])->name('projectors.social-security.earnings');
Route::put('/projectors/social-security/benefits', [SocialSecurityProjectorController::class, 'applyBenefits'])->name('projectors.social-security.benefits');
Route::redirect('/projector', '/finance/projectors');
// The Real Estate Strategizer: ways of building a rental portfolio, run on
// one shared plan and set side by side.
Route::get('/real-estate', [RealEstateController::class, 'index'])->name('real-estate');
Route::put('/real-estate/plan', [RealEstateController::class, 'updatePlan'])->name('real-estate.plan');
Route::put('/real-estate/metric', [RealEstateController::class, 'updateMetric'])->name('real-estate.metric');
Route::post('/real-estate/strategies', [RealEstateStrategyController::class, 'store'])->name('real-estate.strategies.store');
Route::post('/real-estate/strategies/starters', [RealEstateStrategyController::class, 'storeStarters'])->name('real-estate.strategies.starters');
Route::patch('/real-estate/strategies/{strategy}', [RealEstateStrategyController::class, 'update'])->name('real-estate.strategies.update');
Route::post('/real-estate/strategies/{strategy}/duplicate', [RealEstateStrategyController::class, 'duplicate'])->name('real-estate.strategies.duplicate');
Route::delete('/real-estate/strategies/{strategy}', [RealEstateStrategyController::class, 'destroy'])->name('real-estate.strategies.destroy');
// Operation Plans: whole plans, each an outlook and a strategy of each kind.
Route::get('/plans', [OperationPlanController::class, 'index'])->name('plans');
Route::post('/plans', [OperationPlanController::class, 'store'])->name('plans.store');
Route::patch('/plans/{plan}', [OperationPlanController::class, 'update'])->name('plans.update');
Route::post('/plans/{plan}/duplicate', [OperationPlanController::class, 'duplicate'])->name('plans.duplicate');
Route::post('/plans/{plan}/target', [OperationPlanController::class, 'target'])->name('plans.target');
Route::post('/plans/{plan}/safe-age', [OperationPlanController::class, 'safeAge'])->name('plans.safe-age');
// The plan being followed, one at a time.
Route::put('/plans/{plan}/follow', [FollowedPlanController::class, 'store'])->name('plans.follow');
Route::delete('/followed-plan', [FollowedPlanController::class, 'destroy'])->name('plans.unfollow');
Route::delete('/plans/{plan}', [OperationPlanController::class, 'destroy'])->name('plans.destroy');
// Scenarios, listed on the plans' page and switched on for a plan each.
Route::put('/plans/{plan}/scenarios/{scenario}', [ScenarioController::class, 'attach'])->name('plans.scenarios.attach');
Route::delete('/plans/{plan}/scenarios/{scenario}', [ScenarioController::class, 'detach'])->name('plans.scenarios.detach');
Route::post('/scenarios', [ScenarioController::class, 'store'])->name('scenarios.store');
Route::patch('/scenarios/{scenario}', [ScenarioController::class, 'update'])->name('scenarios.update');
Route::delete('/scenarios/{scenario}', [ScenarioController::class, 'destroy'])->name('scenarios.destroy');
// Savings strategies, listed on the plans' page and picked on a plan.
Route::post('/savings-strategies', [SavingsStrategyController::class, 'store'])->name('savings-strategies.store');
Route::patch('/savings-strategies/{strategy}', [SavingsStrategyController::class, 'update'])->name('savings-strategies.update');
Route::post('/savings-strategies/{strategy}/duplicate', [SavingsStrategyController::class, 'duplicate'])->name('savings-strategies.duplicate');
Route::delete('/savings-strategies/{strategy}', [SavingsStrategyController::class, 'destroy'])->name('savings-strategies.destroy');

// The Retirement Strategizer is tabs, one tool to a tab; each tool's strategies
// are saved rows.
Route::get('/retirement/{tab?}', [RetirementController::class, 'index'])->whereIn('tab', ['conversions', 'social-security', 'withdrawals'])->name('retirement');
Route::put('/retirement/social-security/benefits', [SocialSecurityController::class, 'updateBenefits'])->name('retirement.social-security.benefits');
Route::post('/retirement/social-security/strategies', [SocialSecurityController::class, 'store'])->name('retirement.social-security.store');
Route::post('/retirement/social-security/strategies/starters', [SocialSecurityController::class, 'storeStarters'])->name('retirement.social-security.starters');
Route::patch('/retirement/social-security/strategies/{strategy}', [SocialSecurityController::class, 'update'])->name('retirement.social-security.update');
Route::post('/retirement/social-security/strategies/{strategy}/apply', [SocialSecurityController::class, 'apply'])->name('retirement.social-security.apply');
Route::delete('/retirement/social-security/strategies/{strategy}', [SocialSecurityController::class, 'destroy'])->name('retirement.social-security.destroy');
Route::post('/retirement/withdrawals/strategies', [WithdrawalStrategyController::class, 'store'])->name('retirement.withdrawals.store');
Route::post('/retirement/withdrawals/strategies/starters', [WithdrawalStrategyController::class, 'storeStarters'])->name('retirement.withdrawals.starters');
Route::patch('/retirement/withdrawals/strategies/{strategy}', [WithdrawalStrategyController::class, 'update'])->name('retirement.withdrawals.update');
Route::post('/retirement/withdrawals/strategies/{strategy}/duplicate', [WithdrawalStrategyController::class, 'duplicate'])->name('retirement.withdrawals.duplicate');
Route::delete('/retirement/withdrawals/strategies/{strategy}', [WithdrawalStrategyController::class, 'destroy'])->name('retirement.withdrawals.destroy');
// The inflation and growth every strategy on a tab is run under.
Route::post('/retirement/strategies', [ConversionStrategyController::class, 'store'])->name('retirement.strategies.store');
Route::post('/retirement/strategies/preview', [ConversionStrategyController::class, 'preview'])->name('retirement.strategies.preview');
Route::post('/retirement/strategies/starters', [ConversionStrategyController::class, 'storeStarters'])->name('retirement.strategies.starters');
// The report's columns, each a strategy on one outlook. On the report as
// a whole, PUT replaces it and DELETE empties it; POST adds a strategy's
// columns and DELETE with an entry takes one out.
Route::get('/retirement/report.csv', [ConversionReportController::class, 'export'])->name('retirement.report.export');
Route::post('/retirement/report', [ConversionReportController::class, 'store'])->name('retirement.report.store');
Route::put('/retirement/report', [ConversionReportController::class, 'replace'])->name('retirement.report.replace');
Route::delete('/retirement/report', [ConversionReportController::class, 'clear'])->name('retirement.report.clear');
Route::delete('/retirement/report/{entry}', [ConversionReportController::class, 'destroy'])->name('retirement.report.destroy');
Route::patch('/retirement/strategies/{strategy}', [ConversionStrategyController::class, 'update'])->name('retirement.strategies.update');
Route::post('/retirement/strategies/{strategy}/duplicate', [ConversionStrategyController::class, 'duplicate'])->name('retirement.strategies.duplicate');
Route::delete('/retirement/strategies/{strategy}', [ConversionStrategyController::class, 'destroy'])->name('retirement.strategies.destroy');
Route::put('/retirement/monte-carlo', [MonteCarloController::class, 'update'])->name('retirement.monte-carlo.update');
Route::post('/retirement/monte-carlo/run', [MonteCarloController::class, 'run'])->name('retirement.monte-carlo.run');
Route::post('/retirement/monte-carlo/reshuffle', [MonteCarloController::class, 'reshuffle'])->name('retirement.monte-carlo.reshuffle');
Route::get('/taxes', [TaxController::class, 'index'])->name('taxes');
Route::post('/income-shifts', [IncomeShiftController::class, 'store'])->name('income-shifts.store');
Route::patch('/income-shifts/{shift}', [IncomeShiftController::class, 'update'])->name('income-shifts.update');
Route::delete('/income-shifts/{shift}', [IncomeShiftController::class, 'destroy'])->name('income-shifts.destroy');
Route::post('/tax-payments', [TaxPaymentController::class, 'store'])->name('tax-payments.store');
Route::patch('/tax-payments/{payment}', [TaxPaymentController::class, 'update'])->name('tax-payments.update');
Route::delete('/tax-payments/{payment}', [TaxPaymentController::class, 'destroy'])->name('tax-payments.destroy');
Route::get('/calculators/{tool?}', [CalculatorController::class, 'index'])->name('calculators');

// Banks connected through Plaid. They reach outside the app on the user's
// behalf, so never for the shared guest sign-in.
Route::middleware(RefuseGuest::class)->group(function (): void {
    Route::get('/connections', [PlaidConnectionController::class, 'index'])->name('connections');
    Route::post('/connections', [PlaidConnectionController::class, 'store'])->name('connections.store');
    Route::post('/connections/link-token', [PlaidConnectionController::class, 'linkToken'])->name('connections.link-token');
    Route::put('/connections/matches', [PlaidConnectionController::class, 'match'])->name('connections.match');
    Route::post('/connections/{item}/link-token', [PlaidConnectionController::class, 'linkToken'])->name('connections.relink-token');
    Route::post('/connections/{item}/refresh', [PlaidConnectionController::class, 'refresh'])->name('connections.refresh');
    Route::delete('/connections/{item}', [PlaidConnectionController::class, 'destroy'])->name('connections.destroy');

    // Their transactions, reviewed into the expenses' actuals.
    Route::get('/transactions', [BankTransactionController::class, 'index'])->name('transactions');
    Route::post('/transactions/review', [BankTransactionController::class, 'review'])->name('transactions.review');
    Route::post('/transactions/decide', [BankTransactionController::class, 'decide'])->name('transactions.decide');
    Route::post('/transactions/match', [BankTransactionController::class, 'match'])->name('transactions.match');
    Route::post('/transactions/split', [BankTransactionController::class, 'split'])->name('transactions.split');
    Route::post('/transactions/{transaction}/expense', [BankTransactionController::class, 'expense'])->name('transactions.expense');
    Route::post('/transactions/{transaction}/price', [BankTransactionController::class, 'price'])->name('transactions.price');
    Route::put('/transactions/{transaction}/month', [BankTransactionController::class, 'month'])->name('transactions.month');
    // Each account's balance against its transactions.
    Route::get('/reconcile', [ReconcileController::class, 'index'])->name('reconcile');
    // Bills no charge has come in for: not to be reported, for a month or ever.
    Route::post('/bill-skips', [BillSkipController::class, 'store'])->name('bill-skips.store');
    Route::delete('/bill-skips', [BillSkipController::class, 'destroy'])->name('bill-skips.destroy');
});

Route::get('/settings', [SettingsController::class, 'edit'])->name('settings');
Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
Route::post('/sample', [SettingsController::class, 'loadSample'])->name('sample.load');
Route::delete('/sample', [SettingsController::class, 'clear'])->name('sample.clear');
