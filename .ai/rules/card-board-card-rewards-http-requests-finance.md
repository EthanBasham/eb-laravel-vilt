---
paths:
  - 'app/{Models/Finance/Flow,Services/Finance/{CardBoard,CardRewards},Http/Requests/Finance/SaveFlowRequest}.php'
---

# Card Board Card Rewards Http Requests Finance

## A credit card's fee is an expense whose holding_id and card_id are both the card
Since 2026-12-24 there is no fee table or column: Flow::is_card_fee is an expense that belongs to a card (holding_id on a has_rewards type). Charged to that same card it always earns 0% (SaveFlowRequest::cardAttributes and Flow::chargeTo force it). CardRewards::forCard and suggestions leave fees out of the card's rows, spend, effective rate and suggestions; chargesOn, and so statements and projections, keeps them. CardBoard lists them as `fees` with net_annual_cashback. Interest is never a fee: CardStatements works it out. Card pages show no "What it costs" table or cash flow tile, and an income table only if the card has an income.
