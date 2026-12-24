---
paths:
  - 'app/{Services/Finance/{PlanTracker,OperationPlanBoard},Models/Finance/FollowedPlan,Http/Controllers/Finance/{FollowedPlanController,ScenarioController}}.php'
---

# Followed Plan Http Controllers Finance

## Following a plan compares with a frozen copy, in the dollars of the day
fin_followed_plans (one a user) holds what a plan expected the day it was followed; never recompute it from the live plan, which restarts from today's balances and is always on course. Its amounts are nominal, unlike the rest of the page. The engine counts its first year whole, so PlanTracker::follow() takes the part of the year already gone off every year, with growth. Actuals come from balance updates (last of each month) and today's holdings; OperationPlanBoard::isMoney() decides what counts as money. Anything new that edits a plan without saving its row must touch() it, or is_edited misses it.
