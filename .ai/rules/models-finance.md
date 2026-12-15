---
paths:
  - 'app/Models/Finance/*.php'
  - 'app/Models/Finance/Conversion*.php'
  - app/Models/Finance/Flow.php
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
