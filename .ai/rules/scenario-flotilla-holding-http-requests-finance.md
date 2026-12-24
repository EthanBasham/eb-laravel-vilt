---
paths:
  - 'app/{Services/Finance/{PropertyEvents,ScenarioEvents,OutlookBoard,OperationPlanBoard,RetirementEngine},Models/Finance/{Scenario,Flotilla,Holding},Http/Requests/Finance/SaveScenarioRequest}.php'
---

# Scenario Flotilla Holding Http Requests Finance

## Selling or renting out a property happens in PropertyEvents, taxed in yearly()
Scenario kinds `sell` and `rent_out` name a real_estate holding; its flows and loans are found by property_key, so an expense not hung on the property carries on. A sale adds a row with a `sale` key (recapture, gain): OutlookBoard::yearly() taxes it and frees carried passive losses (all of them on the last rental), and the engine caps recapture at 25%. Never tax a sale through the row's own `taxation`. `covered_by_rent` keeps a set spending rule from cutting its draw by costs the lost rent was paying. A sale at a loss takes nothing off tax, and there is no NIIT.
