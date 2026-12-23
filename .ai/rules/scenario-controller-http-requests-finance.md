---
paths:
  - 'app/{Models/Finance/Scenario,Services/Finance/ScenarioEvents,Services/Finance/OperationPlanBoard,Http/Controllers/Finance/ScenarioController,Http/Requests/Finance/SaveScenarioRequest}.php'
---

# Scenario Controller Http Requests Finance

## Scenarios are projection rows on a plan, never records
A Scenario (house, car, child, job loss, windfall, other cost) is saved once and switched on per Operation Plan (fin_operation_plan_scenario). ScenarioEvents::apply() adds and scales OutlookBoard::plan() rows in memory: never write flows or holdings for one. Amounts are in today's dollars, raised with the plan's inflation; a loan is level after that. A set spending rule pays scenario costs on top of its amount and saves a windfall; a plan's `spent` leaves scenario costs out. One whose month has passed is ignored. A new kind goes in config finance.scenario_kinds (its `fields` drive both form and request); a new money column must be scaled in GuestFleet::copyScenarios().
