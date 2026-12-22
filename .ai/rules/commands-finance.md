---
paths:
  - 'app/{Models/Finance/Plaid*,Services/Finance/Plaid*,Http/Controllers/Finance/PlaidConnectionController,Http/Requests/Finance/{ConnectBankRequest,MatchPlaidAccountsRequest},Console/Commands/Finance/RefreshPlaidBalances}.php'
---

# Commands Finance

## Plaid fills in the quick balance update; it never sets a balance
Since 2026-12-21 (branch feature/plaid) banks connect through Plaid: fin_plaid_items (one bank login; access_token encrypted and #[Hidden], never in props) and fin_plaid_accounts (balance as Plaid last fetched it, holding_id matched by the user, one account per holding). PlaidConnections is the only caller of PlaidClient. Balances come from /accounts/get (cached, free), not the billed /accounts/balance/get. A Plaid balance only fills in this month's quick balance update (MonthGlanceBoard plaid_fills, when PlaidAccount::isNewerThan the holding and differs); the user saves it through BalanceRecorder::record like any other — never write holding balances from Plaid. Link asks for products ['transactions'] (config services.plaid.products) so transactions need no reconnect; every account at the bank still comes back. All routes sit behind RefuseGuest: the guest sign-in is public, so it must never reach Plaid, and GuestFleet must not copy the Plaid tables. Tests fake Plaid with Http::preventStrayRequests().
