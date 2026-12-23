---
paths:
  - 'app/{Services/Finance/ReconcileBoard,Http/Controllers/Finance/ReconcileController}.php'
---

# Reconcile Board Http Controllers Finance

## Reconcile reads only, by posted date, from the last balance before the month
ReconcileBoard compares a balance update (end of its day) plus transactions posted after it with Plaid's balance (this month) or a later recorded balance (past months). It never sets a balance. Use posted_on here, not month/counts_in: this is about the bank's balance, not budgeting. Ignored and unreviewed transactions count too. Investment accounts have no transactions (Plaid product is transactions only), so their difference is change in value, not an error.
