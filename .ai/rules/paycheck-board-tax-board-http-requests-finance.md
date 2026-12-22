---
paths:
  - 'app/{Models/Finance/{Flow,PaycheckLine},Services/Finance/{PaycheckBoard,TaxBoard},Http/Requests/Finance/SavePaycheckLineRequest}.php'
---

# Paycheck Board Tax Board Http Requests Finance

## One-time W-2 pay has a paycheck of tax lines only
Since 2026-12-22 a one-time W-2 income (a bonus) has a paycheck too, but only `tax` lines on the per_paycheck basis: deductions and benefits set yearly figures and account contributions, which it has none of. Its annual and monthly figures stay 0, so run rates are unaffected; read PaycheckLine::per_paycheck and Flow::amount for it. TaxBoard counts its withholding once, in the year it lands, and reads flowLeaves() so a bonus inside a bucket counts. Record a bonus gross, never net: take_home_share nets it for cash on hand and deposit matching.
