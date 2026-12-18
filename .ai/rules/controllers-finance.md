---
paths:
  - 'app/Http/Controllers/Finance/**'
  - app/Http/Controllers/Finance/GlanceController.php
  - app/Http/Controllers/Finance/ProjectorController.php
---

# Controllers Finance

## Finance controllers stay thin; ownership is checked twice on purpose
Page props come from a `*Board::for()` (HoldingBoard, CashflowBoard, SettingsBoard, ...). Multi-step writes live on the model (Outlook::adjustFlow/adjustHolding/duplicate/setRateForDirection, ConversionStrategy::createStarters/duplicate/replaceComparison, Actual::record, Profile::saveFor). OwnedModel::resolveRouteBinding() already 404s another user's row before validation runs; the `abort_unless($model->isOwnedBy(...), 404)` line in each action is kept as a second check — do not remove either without the owner's say-so.

## At a Glance is one page: year_glance and month_glance as lazy props
Since 2026-12-16 Year and Month at a Glance are one Inertia page, Glance.vue (YearGlanceCard + MonthGlancePanel). Its address is always /finance/glance/{year}/{month}; /glance and /glance/{year} redirect there (this month in this year, January otherwise, keeping ?outlook). The two boards' outputs are separate closure props, `year_glance` and `month_glance`, so a month tab's Link with only: ['month_glance'] doesn't recompute YearGlanceBoard. Keep both as closures and nested; don't flatten them into top-level props (their keys collide: year, is_current, ...). Tests read inertiaProps()['month_glance'] / where('year_glance....').

## Projector dollars come from the profile, not the query
Since 2026-12-18 every projector's Today's / Each year's dollars is one saved choice, fin_profiles.projector_dollars (default each_year), set from ProjectorTabs (PUT finance.projectors.dollars). ProjectorController::index/export put it into the boards' input as `dollars`, overriding any query value, and pass it as the `dollars` page prop. Don't put dollars/real back into a tool's `options`: useToolQuery sends every option in the address, which would pin a stale choice. A new projector reads $input['dollars'] and renders ProjectorTabs.

## A recurring income has its own page; deferrals are managed there
Since 2026-12-18 every recurring, non-bucket income links from FlowTable to /finance/cashflow/incomes/{flow} (IncomeController::show + IncomeBoard, Income.vue): its year month by month (?year=), what deferrals hold and when paid, and the deferrals' CRUD (IncomeDeferralController). The user wanted deferrals here, like income buckets, not as a card on Income & expenses — don't move them back. FlowController::destroy redirects to finance.cashflow when the request came from the flow's own page (income or bucket), since back() would land on a 404.
