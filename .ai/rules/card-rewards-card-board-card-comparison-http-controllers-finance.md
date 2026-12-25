---
paths:
  - 'app/{Services/Finance/{CardRewards,CardBoard,CardComparison},Http/Controllers/Finance/{CardChargeController,CardRewardController}}.php'
---

# Card Rewards Card Board Card Comparison Http Controllers Finance

## "Best card" compares rates after caps, and charging uses the same rate
Since 2026-12-25 CardRewards::suggestions() compares what one expense really adds to each card once caps are counted (rateIn(): the bonus on the room left, the base rate on the rest), not advertised rates. bestFor() does so only when given categorySpend(); CardChargeController passes it, so an expense lands in the category that was shown. CardComparison leaves it out on purpose: it moves a whole card's charges and shares the cap out itself. Card rewards (/finance/cashflow/card-rewards, CardBoard::overview) is the one page across every card; Income & expenses only links to it.
