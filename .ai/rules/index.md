# Project Rules Index

Before planning or editing, find the row whose globs match the file's path and read that rule file.

| Applies to | Rule file |
| --- | --- |
| app/{Models/Finance/{BankTransaction,BillSkip},Services/Finance/{LoanPayments,TransferPairs,TransactionGuesser,MonthGlanceBoard,YearGlanceBoard}}.php | .ai/rules/bank-transaction-bill-skip-services-finance.md |
| app/{Models/Finance/BankTransaction,Services/Finance/Transaction*,Services/Finance/TransactionsBoard,Http/Controllers/Finance/BankTransactionController,Http/Requests/Finance/ReviewTransactionsRequest}.php | .ai/rules/bank-transaction-controller-http-requests-finance.md |
| app/{Models/Finance/{BankTransaction,TransactionMatch,TransactionMatchLine},Services/Finance/{SplitSuggester,TransferPairs,Transaction*,MonthGlanceBoard},Http/Controllers/Finance/{BankTransactionController,TaxPaymentController},Http/Requests/Finance/{SplitTransactionsRequest,SaveTransactionExpenseRequest,SaveActualRequest}}.php | .ai/rules/bank-transaction-controller-tax-payment-controller-http-requests-finance.md |
| app/Services/Wargaming/Blueprint*.php, resources/js/wot/Components/Blueprint*.vue, resources/js/wot/Components/Grinding/Blueprint*.vue, resources/js/wot/Pages/Grinding.vue | .ai/rules/blueprints.md |
| app/{Models/Finance/Plaid*,Services/Finance/Plaid*,Http/Controllers/Finance/PlaidConnectionController,Http/Requests/Finance/{ConnectBankRequest,MatchPlaidAccountsRequest},Console/Commands/Finance/RefreshPlaidBalances}.php | .ai/rules/commands-finance.md |
| app/Models/WotBookmark.php, app/Http/Controllers/Wot/BookmarkController.php, app/Http/Requests/Wot/SaveBookmarksRequest.php, config/wotbookmarks.php, resources/js/wot/Components/Bookmark*.vue | .ai/rules/components.md |
| app/Http/Controllers/Finance/**, app/Http/Controllers/Finance/GlanceController.php, app/Http/Controllers/Finance/ProjectorController.php | .ai/rules/controllers-finance.md |
| app/Models/Wot{Article,Event}.php,app/Http/Controllers/Wot/NewsController.php,app/Http/Controllers/Wot/CalendarController.php,app/Services/WotNews/CalendarBoard.php | .ai/rules/controllers-wot.md |
| app/Http/Controllers/** | .ai/rules/controllers.md |
| app/Models/Wot*Crew*.php, app/Services/Wargaming/Crew*.php, app/Http/Controllers/Wot/CrewController.php, resources/js/wot/Pages/Crews.vue, resources/js/wot/Components/Crew*.vue, resources/js/wot/Components/Crews/**, app/Models/Wot*.php | .ai/rules/crews.md |
| app/{Models/Finance/{BankTransaction,TransactionMatch,TransactionMatchLine},Services/Finance/{DepositMatcher,Transaction*},Http/Controllers/Finance/BankTransactionController,Http/Requests/Finance/MatchDepositsRequest}.php | .ai/rules/finance-bank-transaction-controller-http-requests-finance.md |
| app/{Models/Finance/{BankTransaction,BillSkip,Flow},Services/Finance/{BillChecker,Transaction*,MonthGlanceBoard,YearGlanceBoard,SplitSuggester},Http/Controllers/Finance/{BankTransactionController,BillSkipController,ExpenseTermController}}.php | .ai/rules/finance-controllers-finance.md |
| app/Services/Finance/**, app/Services/Finance/{RetirementEngine,ConversionBoard,WithdrawalBoard}.php, app/Services/Finance/{TaxCalculator,OutlookBoard,ConversionBoard,WithdrawalBoard}.php, app/Services/Finance/{AccountProjectorBoard,ContributionLimits,AccountProjectionCsv}.php, app/Services/Finance/CashflowBoard.php, app/Services/Finance/HouseholdBoard.php, app/Services/Finance/{YearGlanceBoard,BalanceRecorder,FleetLedger,OutlookBoard}.php, app/Services/Finance/MonthGlanceBoard.php, app/Services/Finance/{Fleet,FleetBoard}.php, app/Services/Finance/SocialSecurity*.php, app/Services/Finance/{FleetLedger,OutlookBoard,YearGlanceBoard}.php, app/Services/Finance/ContributionLimits.php, app/Services/Finance/{MonthGlanceBoard,YearGlanceBoard}.php, app/Services/Finance/{BalanceRecorder,MonthGlanceBoard}.php, app/Services/Finance/CardStatements.php, app/Services/Finance/RealEstatePortfolio.php, app/Services/Finance/{ConversionBoard,WithdrawalBoard,OutlookBoard}.php, app/Services/Finance/RetirementEngine.php | .ai/rules/finance.md |
| app/Http/Controllers/Wot/GrindController.php, app/Services/Wargaming/FreeXpBoard.php, app/Models/WotTank*.php, resources/js/wot/Components/Module*.vue | .ai/rules/grinding.md |
| resources/js/wot/** | .ai/rules/js-wot.md |
| app/Models/Finance/*.php, app/Models/Finance/Conversion*.php, app/Models/Finance/Flow.php, app/Models/Finance/Holding.php, app/Models/Finance/Flotilla.php, app/Models/Finance/{Holding,Flow,Flotilla,LoanRecord}.php, app/Models/Finance/Profile.php, app/Models/Finance/{Flow,IncomeAdjustment}.php | .ai/rules/models-finance.md |
| app/{Models/Finance/OperationPlan,Services/Finance/OperationPlanBoard,Http/Controllers/Finance/OperationPlanController}.php | .ai/rules/operation-plan-board-http-controllers-finance.md |
| app/{Models/Finance/{Flow,PaycheckLine},Services/Finance/{PaycheckBoard,TaxBoard},Http/Requests/Finance/SavePaycheckLineRequest}.php | .ai/rules/paycheck-board-tax-board-http-requests-finance.md |
| app/{Services/Finance/PlaidItemTransfer,Services/Finance/PlaidConnections,Http/Controllers/Finance/PlaidConnectionController,Console/Commands/Finance/{ExportPlaidItems,ImportPlaidItems}}.php | .ai/rules/plaid-connection-controller-console-commands-finance.md |
| app/{Services/Finance/ReconcileBoard,Http/Controllers/Finance/ReconcileController}.php | .ai/rules/reconcile-board-http-controllers-finance.md |
| app/Http/Requests/Finance/** | .ai/rules/requests-finance.md |
| app/{Models/Finance/{SavingsStrategy,SavingsStep},Services/Finance/{SavingsSchedule,OperationPlanBoard,RetirementEngine}}.php | .ai/rules/savings-strategy-savings-step-services-finance.md |
| app/{Models/Finance/Scenario,Services/Finance/ScenarioEvents,Services/Finance/OperationPlanBoard,Http/Controllers/Finance/ScenarioController,Http/Requests/Finance/SaveScenarioRequest}.php | .ai/rules/scenario-controller-http-requests-finance.md |
| tests/Feature/Wot/** | .ai/rules/wot.md |
