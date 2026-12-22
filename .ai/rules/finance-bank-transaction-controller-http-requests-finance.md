---
paths:
  - 'app/{Models/Finance/{BankTransaction,TransactionMatch,TransactionMatchLine},Services/Finance/{DepositMatcher,Transaction*},Http/Controllers/Finance/BankTransactionController,Http/Requests/Finance/MatchDepositsRequest}.php'
---

# Finance Bank Transaction Controller Http Requests Finance

## Deposits that only add up together are a TransactionMatch
Since 2026-12-22 deposits can be confirmed as a group against several incomes (fin_transaction_matches + _lines; fin_bank_transactions.transaction_match_id, with flow_id null). Never ask which deposit paid which income: only totals are compared. Lines store what each income was due when matched (DepositMatcher::due, deferrals and take-home applied). Matching records no actuals, like any deposit. Make and undo matches only through TransactionReview: deciding again about one deposit frees the whole match. One-time incomes are never a precedent for a merchant's next deposit. Each sync re-guesses everything still unreviewed. Lines have a positive amount so that one charge could later be split across expenses; that is not built, and would have to write actuals.
