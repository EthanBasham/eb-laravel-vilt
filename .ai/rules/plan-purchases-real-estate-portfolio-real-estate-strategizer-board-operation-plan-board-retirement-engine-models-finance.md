---
paths:
  - 'app/{Services/Finance/{PlanPurchases,RealEstatePortfolio,RealEstateStrategizerBoard,OperationPlanBoard,RetirementEngine},Models/Finance/{OperationPlan,RealEstateStrategy,RealEstatePlan}}.php'
---

# Plan Purchases Real Estate Portfolio Real Estate Strategizer Board Operation Plan Board Retirement Engine Models Finance

## A plan buys rentals through PlanPurchases, not the strategizer's cash pot
Since 2026-12-23 a plan with a real_estate_strategy_id buys each January before retirement, only from the engine's taxable balance (year key `purchase`), never retirement accounts or the cash reserve. Each rental is added as projection rows so OutlookBoard::yearly() does its tax with the owned ones: never tax it a second time. Property, loan and reserve terms come from RealEstatePortfolio::terms()/quote(), shared with the strategizer; its starting cash and monthly contribution are ignored and inflation is the plan's. Equity borrowing and 1031s are not run in a plan (`is_partial` says so). Purchases are found by rerunning the engine once per buying year, so keep a run cheap.
