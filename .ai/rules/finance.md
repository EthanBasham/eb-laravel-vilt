---
paths:
  - 'app/Services/Finance/**'
  - 'app/Services/Finance/{ConversionBoard,WithdrawalBoard}.php'
  - 'app/Services/Finance/{TaxCalculator,OutlookBoard,ConversionBoard,WithdrawalBoard}.php'
  - 'app/Services/Finance/{AccountProjectorBoard,ContributionLimits,AccountProjectionCsv}.php'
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
