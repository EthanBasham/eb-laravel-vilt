---
paths:
  - 'app/{Models/Finance/{SavingsStrategy,SavingsStep},Services/Finance/{SavingsSchedule,OperationPlanBoard,RetirementEngine}}.php'
---

# Savings Strategy Savings Step Services Finance

## Savings strategies change what a plan pays in, never an account
A SavingsStrategy (steps of account, months, own amount, employer amount) is picked per Operation Plan. SavingsSchedule turns it into the year keys RetirementEngine::run() reads (contributions, employer_contributions, access_yearly) and pretax_by_year on the wage rows OutlookBoard::yearly() reads; run it AFTER ScenarioEvents, whose pay cuts the engine applies on top. Never write monthly_contribution for one: paycheck lines own it. Amounts are level dollars, as account contributions are. A blank employer amount cuts only employer_match lines, in proportion, and never raises them: the match formula is not recorded. Money freed is saved in taxable by the engine by itself; do not add it again.
