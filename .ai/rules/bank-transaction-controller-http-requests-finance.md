---
paths:
  - 'app/{Models/Finance/BankTransaction,Services/Finance/Transaction*,Services/Finance/TransactionsBoard,Http/Controllers/Finance/BankTransactionController,Http/Requests/Finance/ReviewTransactionsRequest}.php'
---

# Bank Transaction Controller Http Requests Finance

## Bank transactions: guessed counts live, only approval writes actuals
Since 2026-12-21 (feature/plaid) fin_bank_transactions arrive `unreviewed` with a guess (TransactionGuesser: past decision for the merchant_key → transfer category → amount/day → Plaid category with required name words). Unreviewed guesses count on Month/Year at a Glance but are kept apart (`unreviewed`); only TransactionReview writes fin_actuals, as the total of a flow-month's approved, non-removed transactions (Actual::record), replacing any typed figure — SaveActualRequest refuses typing over such a month. Never write actuals elsewhere from transactions, and never guess over a reviewed or `is_user_choice` one. Deposits are only checked against Flow::take_home_share, never recorded to incomes. amount is Plaid's sign: positive = money out. TransactionSync and PlaidConnections are the only callers of PlaidClient; GuestFleet copies no Plaid tables.
