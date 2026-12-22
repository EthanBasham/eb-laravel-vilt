---
paths:
  - 'app/{Models/Finance/{BankTransaction,BillSkip,AskedMerchant,Flow},Services/Finance/{BillChecker,Transaction*,MonthGlanceBoard,YearGlanceBoard,SplitSuggester},Http/Controllers/Finance/{BankTransactionController,BillSkipController,ExpenseTermController}}.php'
---

# Finance Controllers Finance

## Read a bank transaction's month, never its day, for where it counts
Since 2026-12-22 fin_bank_transactions.counts_in (first of a month, null = the month charged) can move a charge a month either way: January's rent paid on December 31. Use BankTransaction::month, onlyIn() and onlyCountedBetween(), not `on`, for anything monthly, and TransactionGuesser::termFor() (not termOn) to pick an expense's term. After Flow::continueWith() on an expense, call TransactionReview::followTerm() so approved charges and their actuals move to the new term. A price change seen in a charge is TransactionReview::recordPrice(). BillChecker compares charges with what bills were due; a missing bill is judged by when its bank was last refreshed, and an is_exact expense's auto-filled actual does not mean it was paid. AskedMerchant merchants are never guessed; BillSkip.flow_id is the series_key.
