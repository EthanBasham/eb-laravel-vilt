---
paths:
  - 'app/{Services/Finance/OperationPlanBoard,Http/Controllers/Finance/OperationPlanController}.php'
---

# Finance Operation Plan Board Http Controllers Finance

## Earliest retirement is a deferred search over spliced projections
OutlookBoard::plan() takes ~300 ms and an engine run ~5 ms, so earliestRetirements() projects twice per outlook and claim (never retiring, retired already) and splices them at each age tried (retiringIn()). Anything new in a projection that depends on the retirement year other than by "before it / from it on" breaks the splice; PlanAnswersTest checks it against whole runs. Keep it behind Inertia::defer. project() takes a flotilla's recorded vacancy off owned rents from next year, in plans only: every other tab shows the rent as entered. Passive income is net rent plus what taxable savings pay out, before tax; growth and Social Security are not in it.

## Trying a change on a plan: runner() and reaching()
To try a change on a plan, call the closure runner() returns with one that edits its years; projection and rental purchases are settled once, before it. Keep purchases out of the change: extra savings used to buy more losing rentals, which made "save more" look useless and broke the halving search (least() needs more to be better). Cuts come off livingCosts() only (no loans, rentals, health insurance or scenarios) or, with a fixed withdrawal rule, off the set amount through extra_costs. bridge() covers retired years before 60 and leaves the cash reserve out, since it is spent last.
