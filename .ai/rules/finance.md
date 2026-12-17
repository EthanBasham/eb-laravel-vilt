---
paths:
  - 'app/Services/Finance/**'
  - 'app/Services/Finance/{ConversionBoard,WithdrawalBoard}.php'
  - 'app/Services/Finance/{TaxCalculator,OutlookBoard,ConversionBoard,WithdrawalBoard}.php'
  - 'app/Services/Finance/{AccountProjectorBoard,ContributionLimits,AccountProjectionCsv}.php'
  - app/Services/Finance/CashflowBoard.php
  - app/Services/Finance/HouseholdBoard.php
  - 'app/Services/Finance/{YearGlanceBoard,BalanceRecorder,FleetLedger,OutlookBoard}.php'
  - app/Services/Finance/MonthGlanceBoard.php
---

# Finance

## Fleet::flows() is the top-level listing; use flowLeaves() for anything itemised
A flow can be compound (a "Household expenses" flow with items via fin_flows.parent_id), exactly as a holding can. Fleet::flows() returns top-level flows with children attached; summing those counts every dollar once because a compound flow's amounts are its items' sum. Anything that needs one row per amount (budget lines, outlook rows, actuals) must go through Fleet::flowLeaves() — OutlookBoard::rows() already does. Never query Flow directly and total it: parents and items would both be counted.

## Balances and contributions must be in the same dollars; Monte Carlo is always today's
When a tool deflates a balance to today's dollars, deflate the deposits it is compared with too (Amortization::depositsInTodaysDollars) — a real balance less nominal deposits understates growth. ConversionBoard::simulate() reports each year's own dollars by default and today's with `inTodaysDollars: true`; the page gets both. ConversionMonteCarlo always asks for today's dollars, because each market has its own inflation. Social Security spousal top-ups are written as their own flow (SocialSecurityFlows::TOP_UP_NAMES) starting when both have claimed.

## Retirement year loops move money at mid-year
In ConversionBoard::simulate() and WithdrawalBoard::simulate(), a year's opening balance grows the whole year, and money that moves during it (surplus saved, contributions, draws, conversion tax however paid) grows half a year: balance × g + moved × √g. The RMD and the conversion itself happen at the start of the year. Keep both tabs on the same convention, and keep inflows and outflows on the same one. Adding a flow before growth gives it a full year, which inflates the opportunity cost of paying conversion tax.

## Taxable savings are taxed yearly: yield and realised gains
Both retirement tabs pay the taxable bucket's yield (ConversionBoard::taxableYields(), from config yields via Holding::income_yield) out of the opening balance, which grows by price alone. The yield is added to the year's cash income and $taxed: interest goes to income_only, dividends to capital_gains. Whatever is sold from taxable realises its gain share (1 − basis / mid-year balance) as a capital gain, and the settle loop iterates on that draw too. gainsTax() at the end covers only gain still unsold. Don't add taxable growth back as untaxed, and don't charge dividends again in the end-of-plan tax.

## State exclusions apply only for the profile's chosen state, through $kinds
State-specific income exclusions (e.g. NY: all Social Security, $20k of pension/IRA income from 60, never indexed) live in config finance.tax.states.{code}.exclusions. flowTaxFor() reads them only for $profile->state. Callers must pass the 4th $kinds argument ['social_security' => taxed SS, 'retirement' => pensions + anything drawn from traditional] or nothing is excluded: OutlookBoard::yearly() gives 'kinds' per year, and the retirement tabs add RMDs, conversions and withdrawals to 'retirement'. A new tax caller that skips $kinds silently over-taxes NY households.

## Retirement tabs tax Social Security by the provisional-income test, not the flow's share
ConversionBoard and WithdrawalBoard call OutlookBoard::yearly(..., socialSecurityWhole: true): a taxed Social Security benefit is then left out of `taxed`/`kinds` and given whole as `social_security` (+ `indexed_social_security` for Monte Carlo drift). Every tax figure in those loops must add ConversionBoard::taxedSocialSecurity() on the year's other taxed income (RMD, conversion, withdrawal, realised gains included) — to `income_only` and to `$kinds['social_security']` for state exclusions. A new caller that forgets it silently taxes none of the benefit. Bracket/IRMAA filling must use ConversionBoard::fitUnder(), since a dollar can add $1.85 of income. Other tools still use the flow's fixed taxed_portion.

## Call recordExactActuals() before reading fin_actuals; edit flows through Flow::revise()
An exact expense (fin_flows.is_exact, exact_from) has its months written into fin_actuals lazily: Flow::recordExactActuals($inflationRate) fills each month from exact_from up to the current one (never future) at that month's planned amount, skipping months that plan 0 or already have a figure. BudgetBoard and RealityBoard call it on the leaves before reading actuals; a new reader of actuals must too, or recent months look unrecorded. FlowController::update goes through Flow::revise(), which records the months so far at the old amount before saving, so a change of amount never rewrites past months; the current month follows the new amount only if its figure is still the auto-filled one.

## Account projectors are one board driven by config; limits are per limit group
IRA, 401(k)/403(b), 457(b) and HSA projectors all run through AccountProjectorBoard, configured by finance.account_projectors (which accounts, which finance.contribution_limits kind). Add a new account kind there rather than copying the board. 401(k) and 403(b) share one elective limit (one tool); 457(b) has its own. A limit belongs to a limit group: one owner's accounts, or for family HSA coverage the household's with a catch-up per owner old enough — over-limit flags and rebalancing work per group, never across. Each kind's `known` IRS figures must be updated yearly. SEP/SIMPLE deliberately have no projector.

## Income & expenses shows a flotilla as one line per side, loan payments in its expenses
CashflowBoard replaces a flotilla's flows with one row per direction (flotillaLine(): is_flotilla, flotilla_id, items_count, loan_payments), which FlowTable links to the flotilla page instead of editing. The expense row adds the flotilla loans' monthly payments. Since 2026-12-17 a loan in no flotilla is a row of its own (Fleet::loanLine(), is_loan, linked to the loan), and Fleet::cashflow() takes the holdings and adds every loan's principal_and_interest, so the Overview, armadas, Household and the Glance pages all count every loan payment. Don't also record a loan's payment as an expense flow: it would count twice. Anything projecting spending uses OutlookBoard::plan(), which adds a row per loan (is_loan, from Holding::paymentsByYear(), until paid off, on the outlook's own rate, payment and pins) to rows(); rows() alone is for tax-only callers. yearly() gives the loans' share as fixed_expenses, which Monte Carlo inflation must not move.

## PAYROLL_ONLY in taxed amounts is not income
TaxCalculator::splitWages() moves a W-2 wage's traditional-401(k) share into the key TaxCalculator::PAYROLL_ONLY (taxed for payroll alone); HSA/premium shares leave entirely. OutlookBoard::yearly() and runRateAmounts() carry it in `taxed`. Any loop that sums `taxed` by schedule (ConversionBoard, WithdrawalBoard: provisional income, ordinary totals) must skip PAYROLL_ONLY, or the deduction is counted back in as ordinary income. Unknown keys default to ordinary there.

## Rental expenses offset rent for tax, per property, floored at zero
Flow::property_key groups flows by flotilla, else by asset (a loan by its secured_by asset). A rental-category income's taxed rent is reduced by its property's expense flows (except category 'debt': principal isn't deductible) plus the deductible interest and loan costs of the property's loans (Holding::rentalLoanDeductionsByYear()); never below zero and never off other income (TaxCalculator::rentalDeductions). Applied in both TaxCalculator::runRateAmounts() and OutlookBoard::yearly(); keep the two in step. No depreciation yet.

## Income shifts move tax, never cash
IncomeShift moves part of an income's gross pay from one tax year to another. It changes only `taxed` (OutlookBoard::yearly via row['shifts'], TaxCalculator::runRateAmounts when given a $year), through TaxCalculator::shifted(), floored at zero and kept out of indexed_taxed. Income, expenses and the ledger stay on the projected cash. monthlyRunRateTax passes no year, so the Overview/cashflow run rate ignores shifts by design.

## Household 50/30/20 is a share of what the household has to spend
HouseholdBoard's split base = income − monthlyRunRateTax − rental property costs (expenses on a property_key that has a rental income, plus the payments of loans on that property, by Holding::property_key). Every other loan's payments are needs. Other standalone expenses stay in needs/wants by their mark (user's choice, for now). Paycheck deductions into an account (config account key) are savings, left in "left to save"; other deductions are needs. Shares are null when the base is ≤ 0. "Planned spending" charts needs + wants only. Figures are current_monthly_amount, matching Income & expenses.

## Glance pages: dated landings, balance updates as the net-worth record
Glance views count a flow when it lands (Flow::occurrencesIn: dated by schedule, on=null = spread over the month), not plannedFor's monthly run rate. Net worth history is fin_balance_updates (BalanceRecorder::record is the only writer that also sets holding balances); the latest update in a month is that month's actual, and each keeps 24 months of projection ("Y-m") that later months are measured against. fin_snapshots/Reality are gone — don't reintroduce them. FleetLedger fromMonth defaults to 1 so yearly tools are unchanged; only OutlookBoard::monthlyNetWorth starts at the current month. Income & expenses hides Flow::is_past flows; they are edited from a month they landed in on Month at a Glance (Year at a Glance's dates list was removed 2026-12-16), so don't filter past flows out of Month at a Glance's rows.

## Month at a Glance replaced the Monthly Budget; exact expenses record landings
BudgetBoard/BudgetController/Budget.vue are gone (2026-12-16); actuals are recorded via ActualController (PUT /glance/actuals/{flow}) and read by MonthGlanceBoard/YearGlanceBoard, which call recordExactActuals() first. A month's "planned" is Flow::landedIn() (occurrences summed) and recordExactActuals()/revise() use it too, so an exact annual bill is recorded whole in its month. plannedFor() is only the run rate behind current_monthly_amount. The quick balance update lives on Month at a Glance (BalanceUpdateController), not the Fleet page. Cash on hand ignores growth/contributions and runs transfers on the month's last day.

## A loan's terms have a history: fin_loan_records; read payments by month and rental interest through Holding
A loan's original and each refinance are LoanRecords (see the models-finance rules). A month's loan payment is Holding::paymentIn($month) / Flotilla::loanPaymentsIn($month) (each record's payment through the month the next one closes, none until that one's first_payment_on); Month/Year at a Glance use these, never loan_payments, which is today's run rate. Rental tax uses Holding::rentalLoanDeductionsByYear() (interest × the property's share of the loan, plus loan costs amortized over the term, remainder written off when refinanced again) in both TaxCalculator::runRateAmounts and OutlookBoard::rows — not interestByYear(). Cash-out is borrowed, not income: it appears only in cash on hand (on closed_on) and as a dated event.

## SE tax and QBI live in flowTaxFor(); keep qualified_business in $kinds
Since 2026-12-17 TaxCalculator::flowTaxFor() applies self-employment tax on 92.35% (none under $400), stops Social Security at config finance.tax.social_security_wage_base (wages first), takes half the SE tax off ordinary and state income, and applies the QBI deduction (config finance.tax.qbi, phased out above the threshold). QBI is figured on $kinds['qualified_business'] (categories flagged qualified_business: contract, business, via kindsOf()). A caller that rebuilds $kinds must spread the original (`[...$kinds, 'social_security' => ...]`, as ConversionBoard/WithdrawalBoard do) or the QBI deduction silently drops to zero. The Taxes page estimate uses TaxCalculator::yearAmounts() (Flow::landedInYear: one-offs included, payments as they land), not runRateAmounts(); the projection's current-year row is replaced by that estimate.
