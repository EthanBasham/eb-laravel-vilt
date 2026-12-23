---
paths:
  - 'app/{Models/Finance/OperationPlan,Services/Finance/OperationPlanBoard,Http/Controllers/Finance/OperationPlanController}.php'
---

# Operation Plan Board Http Controllers Finance

## Operation Plans: what is agreed
A plan names live strategies (never copies), and its outlook, retirement age and claim override those on its withdrawal strategy. Roth conversions are optional: null is none, and the page shows the choice only when has_traditional. Checking/cash are $world['reserve'], topped up with prices and spent last. Property less debts counts in net worth and is never spent; take it from OperationPlanBoard::yearEnds(), not FleetLedger, which would count the engine's money twice. A new kind of strategy on a plan needs: its nullable nullOnDelete column, OperationPlan::namesBy() in that strategy's board, and GuestFleet::copyOperationPlans().
