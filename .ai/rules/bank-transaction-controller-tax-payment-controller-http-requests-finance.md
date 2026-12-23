---
paths:
  - 'app/{Models/Finance/{BankTransaction,TransactionMatch,TransactionMatchLine},Services/Finance/{SplitSuggester,TransferPairs,Transaction*,MonthGlanceBoard},Http/Controllers/Finance/{BankTransactionController,TaxPaymentController},Http/Requests/Finance/{SplitTransactionsRequest,SaveTransactionExpenseRequest,SaveActualRequest}}.php'
---

# Bank Transaction Controller Tax Payment Controller Http Requests Finance

## A charge split between expenses is a TransactionMatch whose lines write actuals
Since 2026-12-22 charges split between expenses (rent + water) use fin_transaction_matches too: flow_id null, one line per expense, lines adding up to the charges to the cent, charges all of one month. Unlike income lines these count in actuals, so anything that totals or counts a flow-month's approved transactions must also read TransactionMatchLine::onlyApprovedIn($month). Split and undo only through TransactionReview; TransactionSync breaks a split up when the bank changes its amount or month, or withdraws it. A charge that is a recorded TaxPayment has status/guess `tax_payment` + tax_payment_id and is no expense. Guess order: past decision (not for checks/cash, one-time flows, or bills of a very different amount) → tax payment → name → transfer category → amount (for a charge, only when Plaid's category suits the expense: never by amount alone) → category.
