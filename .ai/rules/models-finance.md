---
paths:
  - 'app/Models/Finance/*.php'
  - 'app/Models/Finance/Conversion*.php'
  - app/Models/Finance/Flow.php
  - app/Models/Finance/Holding.php
  - app/Models/Finance/Flotilla.php
  - 'app/Models/Finance/{Holding,Flow,Flotilla,Refinance}.php'
---

# Models Finance

## Read armada_key, not armada_id, and keep holding_id / account_id apart
Only top-level rows carry an armada. An account inside another, an item inside a household expense, and a flow hung off a holding all follow their owner — `armada_key` on Holding and Flow resolves that; the raw `armada_id` column on those rows is ignored (and the form requests null it). On a flow, `holding_id` is what it belongs to and `account_id` is the leaf asset it is paid into or out of in FleetLedger; they are different questions and often different holdings.

## A conversion strategy has no outlook; the Roth report is ConversionReportEntry rows
Since 2026-10-08 `fin_conversion_strategies` has no `outlook_id` (then `scenario_id`) and no `is_compared`. The report's columns are `fin_conversion_report_entries` (strategy + nullable outlook, null = flows as entered), so one strategy edits once and can be reported on several outlooks. Don't put an outlook back on the strategy, or in its form: a new strategy is in no report until added, and an edit never moves one. ConversionBoard::simulate() takes the scenario as an argument, and the page's `report` prop, Monte Carlo results and `years` are keyed by entry id, not strategy id. Writes go through ConversionStrategy::addToReport/duplicate/createStarters and ConversionReportEntry::replace, which hold the report to `finance.conversion_comparison.max`.

## New fin_* money or text columns must be handled in GuestFleet
`guest:refresh` (nightly) copies the owner's fleet to the shared guest account via App\Services\Finance\GuestFleet, column for column. Amounts are scaled by config('guest.finance.scale') and names/institutions/notes/descriptions replaced — but only for the columns its per-table methods list. A new amount, free-text or JSON-of-amounts column, or a new fin_* table with user_id or a FK to another fin_* row, must be added there, or the public guest login shows the owner's real figures or words (or the copy breaks on an unmapped id).

## Retirement tabs' inflation and growth are the tab's, on fin_profiles, not a strategy's
Since 2026-12-09 neither fin_conversion_strategies nor fin_withdrawal_strategies has inflation_rate/growth_rate. Each tab has one pair per user on fin_profiles — conversion_inflation_rate/conversion_growth_rate and withdrawal_inflation_rate/withdrawal_growth_rate, kept apart so one tab's change doesn't move the other — set below the tabs through the shared RetirementRates.vue (PUT finance.retirement.rates.update/{tab}, RetirementRatesController). Every strategy compared runs at the same assumptions. ConversionBoard::inflationRate($world)/growthRate($world) and WithdrawalBoard::simulate() resolve them: a blank inflation follows profile.inflation_rate, a blank growth each bucket's own holdings. Don't put them back on a strategy or its form.

## An outlook's flows and tax tables don't use its inflation_rate
Since 2026-12-09 fin_outlooks (then fin_scenarios) has no bracket_inflation_rate. An outlook's tax tables rise at the inflation of whatever runs it: OutlookBoard::totals() uses profile.inflation_rate, and the retirement tabs use their own rate (the profile's when blank). Since 2026-12-14 fin_outlooks does carry inflation_rate (default 2.5) and market_return_rate (default 8), but only the account projectors (AccountProjectorBoard: IRAs, 401(k)s, 457(b)s, HSAs) read them (today's dollars; growth for an account the outlook gives no rate). Wiring them into OutlookBoard or the retirement tabs is a deliberate decision still to make — don't do it in passing, and don't add a separate bracket rate.

## An inflation-adjusted flow follows the caller's inflation, passed in
fin_flows.is_inflation_adjusted makes a flow grow at the inflation of whatever is projecting it, not its annual_growth_rate (kept for when the flag is turned off). The flow cannot know which inflation applies, so every caller passes it: amountInYear(inflationRate:), plannedFor($month, $rate), OutlookBoard::rows(..., $inflationRate). Pass the profile's rate, or a retirement tab's own (conversion_/withdrawal_inflation_rate ?? inflation_rate). A new caller that passes nothing silently grows these flows at their saved rate. A projection's per-flow or group rate still overrides the flag.

## Outlook means assumptions; Scenario is reserved for curveballs
Since 2026-12-14 the named sets of assumptions (per-flow/holding rates and pinned years) are Outlooks: Outlook/OutlookFlow/OutlookHolding, fin_outlooks*, /finance/outlooks — renamed from Scenario. Vocabulary: Fleet = facts today; Outlook = what you assume about the world; Strategy = a decision you control; Projection = a computed timeline (fleet × outlook × strategies); Strategizer = compares strategies across outlooks. "Scenario" is kept free for future curveball events (buy a house, have a kid) thrown at a plan — don't reuse it for assumptions, and don't call an outlook a "projection" in UI text. The null outlook choice is labelled "As entered".

## Follows market: a holding's rate comes from the profile's market return
fin_holdings.follows_market (only on types with config holding_types.*.follows_market: brokerage, retirement, hsa) makes expected_rate return fin_profiles.market_return_rate (default 8), ignoring annual_rate and positions; annual_rate is kept for when it is turned off. It reads the `profile` relation (user_id → fin_profiles.user_id), which Fleet::holdings() sets on every holding and child from one query; a holding loaded elsewhere lazy-loads it. An outlook's market_return_rate overrides it only in AccountProjectorBoard so far; OutlookBoard/FleetLedger still use the profile's.

## A flow's yearly change is Static, Fixed or Follows inflation, derived from two columns
Flow::growth_mode is derived, not stored: is_inflation_adjusted → `inflation`; otherwise annual_growth_rate 0 → `static`, any other rate → `fixed` (a known rate such as a lease escalator — estimates belong in an outlook). FlowForm maps its select back onto the two columns on save (Static writes rate 0; inflation keeps the rate underneath). Don't add a growth_mode column unless Fixed-at-0% must be told apart from Static.

## An expense can be a percentage of an income (percent_of_id + percent)
fin_flows.percent_of_id (an income of the same user) + percent make an expense a share of that income (a manager's fee on rent). While set, Flow::is_share is true and every amount (annual/monthly/current, amountInYear, plannedFor) is the income's × percent: it follows the income's frequency, dates and growth, ignoring its own amount, frequency, rate, dates and any outlook rate passed in. Fleet::flows() hands each share its income from the same list; OutlookBoard::rows() rebuilds a share's series from the income's row so outlook rates/pins on the income carry through, and only a year pinned on the share itself differs. Outlook::setRateForDirection skips shares. Deleting an income must call freezeShares() first (FlowController::destroy does), which turns its shares into ordinary monthly expenses; the FK's null-on-delete is only a backstop. GuestFleet maps percent_of_id in its second pass.

## Flotillas group an asset, its loans and their flows; holdings stay ordinary rows
A Flotilla (fin_flotillas) is one name over one asset + the loans secured by it; holdings point at it via fin_holdings.flotilla_id, and flows belong through holding_id as before. Every tool keeps reading the holdings/flows directly — nothing else needs to know flotillas exist. To keep that true, the flotilla's armada is written onto its holdings (Flotilla::revise, Flotilla::launch, SaveHoldingRequest) and a loan in one is always secured by its asset; don't make armada_key read through the flotilla instead. Kinds and allowed holding types live in config finance.flotilla_kinds (real estate only so far; one asset per flotilla). The Fleet page lists members only under their flotilla (FleetController filters flotilla_id), but totals/net worth and the quick balance update still include them. Removing asks: ungroup() keeps members, scuttle() deletes them after freezing outside shares of their income. GuestFleet copies fin_flotillas before holdings and maps flotilla_id.

## Paycheck lines write through to an account's monthly_contribution
A PaycheckLine with account_id sets that holding's monthly_contribution (Holding::syncPayrollContribution), because many services read the column directly. Change lines only via PaycheckLine::saveFor/revise/remove; Flow::revise re-syncs, and FlowController::destroy calls forgetPaycheck() before delete (the FK cascade would skip the sync). SaveHoldingRequest keeps the stored contribution while lines exist. Benefits (section 'benefit') are never income.

## Escrow is dated expense rows on the loan, written only by Holding::saveEscrow()
Since 2026-12-17 a mortgage's escrow is fin_flows rows with is_escrow on the loan itself (holding_id), one per amount, dated by starts_on/ends_on; a gap is a month with none. Write them only through saveEscrow/setEscrow/syncEscrow (Refinance::record does too); FlowController and ActualController 404 on them. monthly_contribution / contribution / paymentIn() stay principal and interest, which is all that pays a debt down; Holding::payment and Flotilla::loan_payments / loanPaymentsIn() / loanLandingsIn() include escrow. So anything that adds a flotilla's loan payments to the flows must drop Flow::is_paid_with_loan (or add principal_and_interest only), or escrow is counted twice. Tax and projections read the rows as ordinary expenses on purpose. Types take escrow by config holding_types.*.has_escrow.
