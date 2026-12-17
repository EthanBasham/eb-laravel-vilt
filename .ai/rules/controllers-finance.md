---
paths:
  - 'app/Http/Controllers/Finance/**'
  - app/Http/Controllers/Finance/GlanceController.php
---

# Controllers Finance

## Finance controllers stay thin; ownership is checked twice on purpose
Page props come from a `*Board::for()` (HoldingBoard, CashflowBoard, SettingsBoard, ...). Multi-step writes live on the model (Outlook::adjustFlow/adjustHolding/duplicate/setRateForDirection, ConversionStrategy::createStarters/duplicate/replaceComparison, Actual::record, Profile::saveFor). OwnedModel::resolveRouteBinding() already 404s another user's row before validation runs; the `abort_unless($model->isOwnedBy(...), 404)` line in each action is kept as a second check — do not remove either without the owner's say-so.

## At a Glance is one page: year_glance and month_glance as lazy props
Since 2026-12-16 Year and Month at a Glance are one Inertia page, Glance.vue (YearGlanceCard + MonthGlancePanel). Its address is always /finance/glance/{year}/{month}; /glance and /glance/{year} redirect there (this month in this year, January otherwise, keeping ?outlook). The two boards' outputs are separate closure props, `year_glance` and `month_glance`, so a month tab's Link with only: ['month_glance'] doesn't recompute YearGlanceBoard. Keep both as closures and nested; don't flatten them into top-level props (their keys collide: year, is_current, ...). Tests read inertiaProps()['month_glance'] / where('year_glance....').
