---
paths:
  - 'app/{Services/Finance/PlaidItemTransfer,Services/Finance/PlaidConnections,Http/Controllers/Finance/PlaidConnectionController,Console/Commands/Finance/{ExportPlaidItems,ImportPlaidItems}}.php'
---

# Plaid Connection Controller Console Commands Finance

## Only the managing install connects banks or ends them at Plaid
Since 2026-12-22 local can share production's banks (finance:plaid-export piped into finance:plaid-import), because Plaid's Trial allows 10 Items ever and removing one frees no slot. Where services.plaid.manages_connections is false, never call /item/remove or open Link: disconnecting only forgets the bank here, as ending it would end it on production too. Its default is true only for the sandbox or APP_ENV=production; keep it that way. Exported tokens are decrypted: never write them to a file, a log or a terminal.
