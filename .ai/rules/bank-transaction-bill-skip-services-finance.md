---
paths:
  - 'app/{Models/Finance/{BankTransaction,BillSkip},Services/Finance/{LoanPayments,TransferPairs,TransactionGuesser,MonthGlanceBoard,YearGlanceBoard}}.php'
---

# Bank Transaction Bill Skip Services Finance

## Transfers name their other end; checked loans are paid only once the bank shows it
Since 2026-12-22 a transfer's other account is fin_bank_transactions.counter_holding_id (null = unknown or not tracked), guessed by TransactionGuesser::destinations(). Money into a depository account with no matching money out is never guessed a transfer: it is a deposit to place. LoanPayments is the one reader of what was paid on loans: from the first month transactions come in, a loan paid from a connected account counts only what the bank shows (still no fin_actuals rows), in the month it was due. Every other loan, and earlier months, stays paid as planned once expenses are recorded. Both glance boards must use it. BillSkip names a flow_id or a holding_id (loan).
