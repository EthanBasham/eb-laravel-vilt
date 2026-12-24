---
paths:
  - 'app/{Models/Finance/{CardCredit,CardOffer},Services/Finance/{CardActivity,CardComparison,CardOffers,CardBoard,CardStatements}}.php'
---

# Card Credit Card Offer Services Finance

## Card credits and offers live on the card's page; activity is by day charged, not month
Since 2026-12-24: CardCredit (fin_card_credits, amount per period really used) only offsets fees in net_annual_cashback and CardComparison; no statement, projection or income reads it. CardOffer (fin_card_offers) is welcome_bonus or intro_apr; Holding::aprOn($day) gives the intro rate, read by CardStatements, the card's page and Holding::payoff (payments made while it lasts), while projections keep annual_rate. CardActivity is the one place that reads bank charges by `on` rather than `month`: a statement has days. It counts approved and guessed charges, never pending, ignored, or guessed transfers/incomes, and treats an expense's terms (series_key) as one. CardComparison leaves the other card's fees and credits out on purpose: they are owed either way.
