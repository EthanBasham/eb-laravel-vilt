<?php

/*
 * Everything the Financial Fleet sub-project (/finance) treats as a fixed list
 * or a published figure. Kept in config rather than in enums or tables so the
 * Vue side can be handed the same lists the validation rules read — see
 * HandleFinanceInertiaRequests, which shares `holding_types`, `position_classes`,
 * `flow_categories` and `frequencies` with every page.
 *
 * Rates throughout the sub-project are whole percentages: 4.25 means 4.25%.
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Holding types
    |--------------------------------------------------------------------------
    |
    | One row of the fleet is a "holding": an asset or a liability. `side`
    | decides which column of the balance sheet it lands in. `rate` is the
    | default annual rate offered when one is added — growth for an asset, APR
    | for a liability.
    |
    | `tax` is how money inside the holding is taxed, which the Retirement
    | Strategizer reads: `deferred` is taxed on the way out (traditional),
    | `free` never again (Roth, HSA), `taxable` as it goes (everything else).
    |
    | `investable` marks what the Portfolio Projector picks up by default.
    |
    | A retirement account's `tax` here is only the fallback: its real treatment
    | comes from the row's own `tax_type` (see `retirement_tax_types` below).
    |
    | `holds` makes a type compound: it lists the types of holding that may be
    | nested inside one. A compound holding with accounts inside is worth their
    | sum, and each of them is taxed as the parent is. Only retirement accounts
    | are compound today; giving another type a `holds` list is all it takes.
    |
    | `yield` is how much of an investable holding's return is paid out each
    | year rather than left to grow in its price, for one with no positions
    | to tell — read as for a position class, below.
    |
    | `has_credit_limit` marks a revolving debt whose limit may be recorded,
    | so the fleet can show the credit still available on it. Credit cards
    | and HELOCs; giving another liability the flag is all it takes.
    |
    | `builds_name` makes the name optional: left blank, the holding is called
    | by its institution and type label — "Fidelity Roth IRA", "HSA".
    |
    | `follows_market` offers an asset a "Follows market" checkbox: ticked, it
    | grows at the profile's market return rather than its own rate (or its
    | positions'), so the stock accounts can all be moved together. Only
    | brokerage, retirement and HSA accounts today.
    |
    | `has_liquidity_choice` gives an asset a "Liquid" checkbox, which decides
    | whether the fleet's net worth breakdown counts it as liquid or invested
    | money. Always non-retirement either way. Only "Other asset" today.
    |
    | `has_rewards` makes a debt a card expenses can be charged to: it takes a
    | base cashback rate, bonus categories (CardReward), a statement closing
    | day and an autopay that clears each statement. Only credit cards.
    |
    */

    'holding_types' => [
        'checking' => ['label' => 'Checking', 'side' => 'asset', 'group' => 'Cash', 'rate' => 0.0, 'tax' => 'taxable', 'investable' => false],
        'cash' => ['label' => 'Cash', 'side' => 'asset', 'group' => 'Cash', 'rate' => 0.0, 'tax' => 'taxable', 'investable' => false],
        'savings' => ['label' => 'Savings / HYSA', 'side' => 'asset', 'group' => 'Cash', 'rate' => 4.0, 'tax' => 'taxable', 'investable' => true, 'yield' => 'all'],
        'brokerage' => ['label' => 'Brokerage account', 'side' => 'asset', 'group' => 'Investments', 'rate' => 7.0, 'tax' => 'taxable', 'investable' => true, 'yield' => 1.5, 'follows_market' => true],
        'retirement' => [
            'label' => 'Retirement account', 'side' => 'asset', 'group' => 'Retirement', 'rate' => 7.0, 'tax' => 'deferred', 'investable' => true, 'yield' => 1.5, 'builds_name' => true, 'follows_market' => true,
            'holds' => ['brokerage', 'savings', 'cash', 'crypto'],
        ],
        'hsa' => ['label' => 'HSA', 'side' => 'asset', 'group' => 'Retirement', 'rate' => 6.0, 'tax' => 'free', 'investable' => true, 'yield' => 1.5, 'builds_name' => true, 'follows_market' => true],
        'crypto' => ['label' => 'Crypto', 'side' => 'asset', 'group' => 'Investments', 'rate' => 8.0, 'tax' => 'taxable', 'investable' => true, 'yield' => 0.0],
        'real_estate' => ['label' => 'Real estate', 'side' => 'asset', 'group' => 'Property', 'rate' => 3.5, 'tax' => 'taxable', 'investable' => false],
        'business' => ['label' => 'Business', 'side' => 'asset', 'group' => 'Business', 'rate' => 5.0, 'tax' => 'taxable', 'investable' => false],
        'vehicle' => ['label' => 'Vehicle', 'side' => 'asset', 'group' => 'Property', 'rate' => -12.0, 'tax' => 'taxable', 'investable' => false],
        'other_asset' => ['label' => 'Other asset', 'side' => 'asset', 'group' => 'Other', 'rate' => 0.0, 'tax' => 'taxable', 'investable' => false, 'has_liquidity_choice' => true],

        'mortgage' => ['label' => 'Mortgage', 'side' => 'liability', 'group' => 'Secured debt', 'rate' => 6.5, 'tax' => 'taxable', 'investable' => false, 'has_escrow' => true, 'has_loan_records' => true],
        'heloc' => ['label' => 'HELOC', 'side' => 'liability', 'group' => 'Secured debt', 'rate' => 8.5, 'tax' => 'taxable', 'investable' => false, 'has_credit_limit' => true],
        'auto_loan' => ['label' => 'Auto loan', 'side' => 'liability', 'group' => 'Secured debt', 'rate' => 7.0, 'tax' => 'taxable', 'investable' => false, 'has_loan_records' => true],
        'student_loan' => ['label' => 'Student loan', 'side' => 'liability', 'group' => 'Unsecured debt', 'rate' => 5.5, 'tax' => 'taxable', 'investable' => false, 'has_loan_records' => true],
        'credit_card' => ['label' => 'Credit card', 'side' => 'liability', 'group' => 'Unsecured debt', 'rate' => 22.0, 'tax' => 'taxable', 'investable' => false, 'has_credit_limit' => true, 'has_rewards' => true],
        'personal_loan' => ['label' => 'Personal loan', 'side' => 'liability', 'group' => 'Unsecured debt', 'rate' => 11.0, 'tax' => 'taxable', 'investable' => false, 'has_loan_records' => true],
        'other_liability' => ['label' => 'Other liability', 'side' => 'liability', 'group' => 'Other', 'rate' => 0.0, 'tax' => 'taxable', 'investable' => false, 'has_loan_records' => true],
    ],

    /*
    |--------------------------------------------------------------------------
    | Card rewards
    |--------------------------------------------------------------------------
    |
    | The periods a bonus category's spending cap can reset over, with how
    | many of each fall in a year. Spend past the cap earns the card's base
    | rate (CardRewards).
    |
    | `utilization` is what the card page grades the share of a limit a
    | statement reports at: under `excellent`, under `good`, else high. The
    | bureaus see the statement balance, not what is paid after it.
    |
    | `default_grace_days` is the gap assumed between a statement closing and
    | its payment being due when a card gives no payment day.
    |
    */

    'card_reward_periods' => [
        'month' => ['label' => 'a month', 'per_year' => 12],
        'quarter' => ['label' => 'a quarter', 'per_year' => 4],
        'year' => ['label' => 'a year', 'per_year' => 1],
    ],

    'card_utilization' => [
        'excellent' => 10,
        'good' => 30,
    ],

    'card_default_grace_days' => 25,

    /*
    |--------------------------------------------------------------------------
    | Flotilla kinds
    |--------------------------------------------------------------------------
    |
    | A flotilla ties one asset to the loans secured by it, under one name,
    | with the income and expenses hung off either: a rental house with its
    | mortgage, rent and costs. Each kind says which holding types it takes:
    | `asset_types` for its one asset, `loan_types` for the debts against it.
    | Its holdings leave the fleet's asset and liability lists and are shown
    | together under the kind's label. Only real estate today; a vehicle and
    | its auto loan would be one more entry.
    |
    */

    'flotilla_kinds' => [
        'real_estate' => ['label' => 'Real Estate', 'asset_types' => ['real_estate'], 'loan_types' => ['mortgage', 'heloc', 'other_liability']],
    ],

    /*
    |--------------------------------------------------------------------------
    | Rental real estate
    |--------------------------------------------------------------------------
    |
    | What the Real Estate Projector assumes about a rental (a real estate
    | flotilla with income).
    |
    | `land_percent` is the share of the price taken to be land, which is
    | never depreciated, when a flotilla records none. `depreciation_years`
    | is the recovery period for residential rental property (27.5 years,
    | straight line, mid-month convention).
    |
    | `passive_loss` is the special allowance for actively managed rentals
    | (IRC §469(i)): up to `allowance` of a rental loss a year comes off other
    | income, less `phase_out_rate` of modified AGI over `phase_out_from`
    | (gone by $150,000). A loss not allowed is suspended and carried forward against later
    | rental income. Not indexed to inflation, by law.
    |
    | `loss_treatments` are the ways a rental loss can be treated, one per
    | profile (fin_profiles.rental_losses): the special allowance, every
    | loss for a real estate professional, or none for a passive investor.
    |
    | `maintenance_percent` is what upkeep is offered at, a year, as a share
    | of the property's value — the usual 1% rule.
    |
    */

    'real_estate' => [
        'land_percent' => 20,
        'depreciation_years' => 27.5,
        // The gain on a home lived in for two of the five years before it is sold that is not taxed. Not indexed, by law.
        'home_sale_exclusion' => ['single' => 250000, 'married_joint' => 500000],
        'passive_loss' => [
            'allowance' => 25000,
            'phase_out_from' => 100000,
            'phase_out_rate' => 50,
        ],
        'maintenance_percent' => 1,
        'loss_treatments' => [
            'active' => ['label' => 'Actively managed', 'hint' => 'Up to $25,000 of a rental loss comes off other income, phased out between $100,000 and $150,000 of income. The rest is carried forward.'],
            'professional' => ['label' => 'Real estate professional', 'hint' => 'Every rental loss comes off other income.'],
            'passive' => ['label' => 'Passive investor', 'hint' => 'No rental loss comes off other income: each is carried forward against later rental income.'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Real Estate Strategizer
    |--------------------------------------------------------------------------
    |
    | `plan` is what a user's shared plan (fin_real_estate_plans) starts as:
    | the property every strategy buys more of, the market, the loans on
    | offer, and the cash put towards it. Every strategy is run on the same
    | plan, so a comparison is of what each decides.
    |
    | `metrics` are what the strategies can be judged on, one at a time:
    | net worth held, net worth if everything were sold at the end (after
    | selling costs and the tax on the sale), and the yearly cash flow after
    | tax by the end.
    |
    | `financing` is how a strategy pays for what it buys. `starters` are
    | the strategies offered before any are built.
    |
    | `equity_sources` are how a strategy borrows against what it owns to
    | buy, `exchange_triggers` when it sells a rental by a 1031 exchange, and
    | `exchange_targets` what it exchanges into. `seasoning_months` is how
    | long after a purchase or a loan a property can be borrowed against.
    |
    | The plan's `stress_*` are how hard the stress tests push: points a year
    | off appreciation, points on new loans' rates, percent of the rent lost.
    |
    */

    'real_estate_strategizer' => [
        'plan' => [
            'years' => 30,
            'starting_cash' => 0,
            'monthly_contribution' => 0,
            'cash_yield' => 4,
            'reserve_months' => 6,
            'price' => 300000,
            'monthly_rent' => 2400,
            'property_tax' => 3600,
            'insurance' => 1800,
            'monthly_hoa' => 0,
            'maintenance_percent' => 1,
            'management_percent' => 8,
            'vacancy_rate' => 5,
            'closing_percent' => 3,
            'mortgage_rate' => 7,
            'term_years' => 30,
            'refinance_percent' => 2,
            'second_rate' => 8.5,
            'second_term_years' => 20,
            'minimum_dscr' => null,
            'selling_percent' => 6,
            'stress_appreciation' => 2,
            'stress_rates' => 2,
            'stress_rent' => 10,
            'metric' => 'net_worth',
        ],
        'metrics' => [
            'net_worth' => ['label' => 'Net worth held', 'hint' => 'Equity in every property plus the cash set aside, less anything you had to add to cover shortfalls (with the interest it would have earned).'],
            'net_worth_sold' => ['label' => 'Net worth if sold', 'hint' => 'What would be left if everything were sold at the end: less selling costs and the tax on the sale.'],
            'after_tax_cash_flow' => ['label' => 'Cash flow', 'hint' => 'What the properties bring in a year after every cost, loan payment and tax effect.'],
        ],
        'financing' => [
            'cash' => ['label' => 'Cash', 'description' => 'Save until the whole price, the closing costs and the reserve are in hand.'],
            'mortgage' => ['label' => 'Mortgage', 'description' => 'Buy as soon as the down payment, the closing costs and the reserve are in hand.'],
        ],
        'equity_sources' => [
            'none' => ['label' => 'No, only from cash', 'description' => 'Equity stays where it is.'],
            'refinance' => ['label' => 'Cash-out refinance', 'description' => "One new loan replaces what is owed, at the plan's mortgage rate."],
            'second' => ['label' => 'Second loan or HELOC', 'description' => "Keeps the current loan and adds one behind it, at the plan's second loan rate."],
        ],
        'exchange_triggers' => [
            'none' => ['label' => 'Never', 'description' => 'Every rental is kept to the end.'],
            'return' => ['label' => 'When its return is low', 'description' => 'Checked each December: cash flow, principal paid and appreciation over the equity it started the year with, before tax.'],
            'year' => ['label' => 'In a year I choose', 'description' => 'Every rental held at least a year is exchanged that December.'],
        ],
        'exchange_targets' => [
            'larger' => ['label' => 'One larger property', 'description' => "As much as the proceeds buy, with the same rent and costs per dollar as the plan's property."],
            'several' => ['label' => "Several of the plan's property", 'description' => 'As many as the proceeds cover the down payments on.'],
        ],
        'seasoning_months' => 12,
        'starters' => [
            ['name' => 'Cash only', 'financing' => 'cash', 'down_percent' => null],
            ['name' => '25% down', 'financing' => 'mortgage', 'down_percent' => 25],
        ],
        'max_strategies' => 6,
    ],

    /*
    |--------------------------------------------------------------------------
    | Paycheck lines
    |--------------------------------------------------------------------------
    |
    | What a job's paycheck is made of beyond its gross, in three sections:
    | `deduction` (taken from it), `tax` (withheld from it) and `benefit` (paid by the
    | employer on top: worth something, never income).
    |
    | For a deduction, `skips_income_tax` and `skips_payroll_tax` say what it
    | is taken out ahead of, on a W-2 wage: a traditional 401(k) skips income
    | tax only, an HSA or a premium through a cafeteria plan skips both, and
    | a Roth 401(k) skips neither. The tax estimates everywhere take them off
    | (TaxCalculator::splitWages()).
    |
    | Only a W-2 wage has a paycheck (Flow::has_paycheck), and a one-time
    | one, a bonus, takes `tax` lines alone.
    |
    | `tax` groups a tax line with the estimate it is set against on the
    | Taxes page: `federal` (income tax, and self-employment tax paid with
    | it), `payroll` (Social Security and Medicare withheld) and
    | `state_local`.
    |
    | `account` lists the holding types a line can be paid into, with
    | `account_tax` narrowing a retirement account to one tax treatment. A
    | line paid into an account sets that account's monthly contribution.
    |
    | `percent` allows the amount to be a percent of gross.
    |
    */

    'paycheck_sections' => [
        'deduction' => ['label' => 'Deductions'],
        'tax' => ['label' => 'Taxes'],
        'benefit' => ['label' => 'Company benefits'],
    ],

    'paycheck_line_types' => [
        'traditional_401k' => ['section' => 'deduction', 'label' => 'Traditional 401(k) / 403(b)', 'skips_income_tax' => true, 'account' => ['retirement'], 'account_tax' => 'traditional', 'percent' => true],
        'roth_401k' => ['section' => 'deduction', 'label' => 'Roth 401(k) / 403(b)', 'account' => ['retirement'], 'account_tax' => 'roth', 'percent' => true],
        'hsa' => ['section' => 'deduction', 'label' => 'HSA', 'skips_income_tax' => true, 'skips_payroll_tax' => true, 'account' => ['hsa']],
        'fsa' => ['section' => 'deduction', 'label' => 'FSA', 'skips_income_tax' => true, 'skips_payroll_tax' => true],
        'medical' => ['section' => 'deduction', 'label' => 'Medical premium', 'skips_income_tax' => true, 'skips_payroll_tax' => true],
        'dental' => ['section' => 'deduction', 'label' => 'Dental premium', 'skips_income_tax' => true, 'skips_payroll_tax' => true],
        'vision' => ['section' => 'deduction', 'label' => 'Vision premium', 'skips_income_tax' => true, 'skips_payroll_tax' => true],
        'life_insurance' => ['section' => 'deduction', 'label' => 'Life insurance'],
        'other_pre_tax' => ['section' => 'deduction', 'label' => 'Other before-tax', 'skips_income_tax' => true, 'skips_payroll_tax' => true, 'percent' => true],
        'other_after_tax' => ['section' => 'deduction', 'label' => 'Other after-tax', 'percent' => true],

        'federal_withholding' => ['section' => 'tax', 'label' => 'Federal income tax', 'tax' => 'federal'],
        'social_security' => ['section' => 'tax', 'label' => 'Social Security', 'tax' => 'payroll'],
        'medicare' => ['section' => 'tax', 'label' => 'Medicare', 'tax' => 'payroll'],
        'state_withholding' => ['section' => 'tax', 'label' => 'State income tax', 'tax' => 'state_local'],
        'local_withholding' => ['section' => 'tax', 'label' => 'Local income tax', 'tax' => 'state_local'],

        'employer_match' => ['section' => 'benefit', 'label' => 'Employer 401(k) match', 'account' => ['retirement'], 'percent' => true],
        'employer_hsa' => ['section' => 'benefit', 'label' => 'Employer HSA contribution', 'account' => ['hsa']],
        'employer_premiums' => ['section' => 'benefit', 'label' => 'Employer share of premiums'],
        'insurance' => ['section' => 'benefit', 'label' => 'Life & disability insurance'],
        'other_benefit' => ['section' => 'benefit', 'label' => 'Other benefit', 'percent' => true],
    ],

    /*
    |--------------------------------------------------------------------------
    | Estimated tax payments
    |--------------------------------------------------------------------------
    |
    | Paid by hand on income nothing withholds from. `tax` is the estimate a
    | payment is set against on the Taxes page, as a paycheck tax line's is.
    | `estimated_tax_due` gives each quarter's due date as month and day, and
    | how many years after the tax year it falls: the fourth is January's.
    | A due date on a weekend or holiday moves to the next business day; this
    | does not.
    |
    */

    'tax_payment_jurisdictions' => [
        'federal' => ['label' => 'Federal', 'tax' => 'federal'],
        'state' => ['label' => 'State', 'tax' => 'state_local'],
        'local' => ['label' => 'Local', 'tax' => 'state_local'],
    ],

    'estimated_tax_due' => [
        1 => ['month' => 4, 'day' => 15, 'year_offset' => 0],
        2 => ['month' => 6, 'day' => 15, 'year_offset' => 0],
        3 => ['month' => 9, 'day' => 15, 'year_offset' => 0],
        4 => ['month' => 1, 'day' => 15, 'year_offset' => 1],
    ],

    'paycheck_bases' => [
        'per_paycheck' => ['label' => 'Per paycheck'],
        'percent' => ['label' => '% of gross'],
        'annual' => ['label' => 'A year'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Retirement plans
    |--------------------------------------------------------------------------
    |
    | The two facts recorded about a retirement account. The plan is carried
    | for the rules that differ by plan — nothing reads it yet beyond the
    | label. The tax type is what the Retirement Strategizer sorts money by:
    | `tax` uses the same three words as the holding types above.
    |
    */

    'retirement_plans' => [
        'ira' => ['label' => 'IRA'],
        '401k' => ['label' => '401(k)'],
        '403b' => ['label' => '403(b)'],
        '457b' => ['label' => '457(b)'],
        'sep_simple_ira' => ['label' => 'SEP / SIMPLE IRA'],
    ],

    'retirement_tax_types' => [
        'traditional' => ['label' => 'Traditional', 'tax' => 'deferred'],
        'roth' => ['label' => 'Roth', 'tax' => 'free'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Position classes
    |--------------------------------------------------------------------------
    |
    | What sits inside an account. `return` is the default long-run annual
    | return offered when a position is added without one of its own.
    |
    | `yield` is the part of that return paid out each year, which a taxable
    | account is taxed on as it arrives: a number is a percentage paid as
    | qualified dividends (taxed as capital gains), the rest being price
    | growth; 'all' is a return paid wholly as interest (taxed as ordinary
    | income). Never more than the return itself. Used only by the retirement
    | tabs, to charge the yearly tax on taxable savings.
    |
    */

    'position_classes' => [
        'stock' => ['label' => 'Individual stock', 'return' => 8.0, 'yield' => 1.5],
        'index_fund' => ['label' => 'Index fund', 'return' => 7.0, 'yield' => 1.5],
        'etf' => ['label' => 'ETF', 'return' => 7.0, 'yield' => 1.5],
        'mutual_fund' => ['label' => 'Mutual fund', 'return' => 6.5, 'yield' => 2.0],
        'bond' => ['label' => 'Bonds', 'return' => 4.0, 'yield' => 'all'],
        'crypto' => ['label' => 'Crypto', 'return' => 8.0, 'yield' => 0.0],
        'cash' => ['label' => 'Cash / money market', 'return' => 3.5, 'yield' => 'all'],
        'other' => ['label' => 'Other', 'return' => 5.0, 'yield' => 0.0],
    ],

    /*
    |--------------------------------------------------------------------------
    | Flow categories
    |--------------------------------------------------------------------------
    |
    | A "flow" is money moving on a schedule: an income stream or an expense,
    | either standing alone or hung off a holding.
    |
    | `earned` income stops at the profile's retirement age unless the flow has
    | an end date of its own.
    |
    | `taxation` is the tax treatment a new income of that category starts on
    | (see `flow_taxations` below); the form lets it be changed. How much of an
    | income is taxed is the flow's own `taxed_portion`, 100% unless it is set
    | lower — there is no per-category share here any more.
    |
    | `essential` is the default for the budget's needs / wants split.
    |
    | `itemized` marks an expense category whose flows may hold items of their
    | own: "Household expenses" is one line on the income & expenses page, set
    | up item by item on the monthly budget. A flow with items inside comes to
    | their sum; with none, its own amount stands as the estimate. An item
    | takes any of the other expense categories, never an itemized one.
    |
    | An itemized income category is an income bucket: a name over one-time
    | incomes ("Preaching"), one line on Income & expenses and set up on its
    | own page. It has no amount of its own, only its items, and every item
    | is one-time, keeping its own category and tax treatment.
    |
    */

    'flow_categories' => [
        'income' => [
            'salary' => ['label' => 'W-2 salary', 'earned' => true, 'taxation' => 'w2'],
            'contract' => ['label' => 'Contract work', 'earned' => true, 'taxation' => 'self_employed', 'qualified_business' => true],
            'business' => ['label' => 'Business income', 'earned' => true, 'taxation' => 'income_only', 'qualified_business' => true],
            'rental' => ['label' => 'Rental income', 'earned' => false, 'taxation' => 'income_only'],
            'investment' => ['label' => 'Dividends / interest', 'earned' => false, 'taxation' => 'income_only'],
            'pension' => ['label' => 'Pension', 'earned' => false, 'taxation' => 'income_only'],
            'social_security' => ['label' => 'Social Security', 'earned' => false, 'taxation' => 'income_only'],
            'other_income' => ['label' => 'Other income', 'earned' => false, 'taxation' => 'income_only'],
            'bucket' => ['label' => 'Income bucket', 'earned' => false, 'taxation' => null, 'itemized' => true],
        ],
        'expense' => [
            'household' => ['label' => 'Household expenses', 'essential' => true, 'itemized' => true],
            'housing' => ['label' => 'Housing', 'essential' => true],
            'utilities' => ['label' => 'Utilities', 'essential' => true],
            'food' => ['label' => 'Food', 'essential' => true],
            'dining' => ['label' => 'Dining', 'essential' => false],
            'transport' => ['label' => 'Transport', 'essential' => true],
            'insurance' => ['label' => 'Insurance', 'essential' => true],
            'healthcare' => ['label' => 'Healthcare', 'essential' => true],
            'debt' => ['label' => 'Debt payments', 'essential' => true],
            'taxes' => ['label' => 'Taxes', 'essential' => true],
            'maintenance' => ['label' => 'Maintenance', 'essential' => true],
            'management' => ['label' => 'Management fees', 'essential' => true],
            'hoa' => ['label' => 'HOA fees', 'essential' => true],
            'contractors' => ['label' => 'Contractors', 'essential' => true],
            'subscriptions' => ['label' => 'Subscriptions', 'essential' => false],
            'entertainment' => ['label' => 'Entertainment', 'essential' => false],
            'travel' => ['label' => 'Travel', 'essential' => false],
            'charity' => ['label' => 'Charitable donations', 'essential' => false],
            'other_expense' => ['label' => 'Other', 'essential' => false],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | How an income is taxed
    |--------------------------------------------------------------------------
    |
    | Deliberately four blunt treatments rather than the tax code. `schedule`
    | is which table the income is taxed on: `ordinary` is the income-tax
    | brackets, `capital_gains` the long-term capital gains ones, stacked on
    | top of ordinary income. `payroll` is the share of the profile's
    | self-employment tax rate also charged on it: all of it for the
    | self-employed, half for a W-2 wage (the employee's FICA), none otherwise.
    |
    | An income with no treatment at all is not taxed.
    |
    */

    'flow_taxations' => [
        'w2' => ['label' => 'W-2 wages', 'hint' => 'Income tax plus FICA', 'schedule' => 'ordinary', 'payroll' => 0.5],
        'self_employed' => ['label' => 'Self-employed', 'hint' => 'Income tax plus self-employment tax', 'schedule' => 'ordinary', 'payroll' => 1.0],
        'income_only' => ['label' => 'Income tax only', 'hint' => 'S-corp profit, a pension, rent', 'schedule' => 'ordinary', 'payroll' => 0.0],
        'capital_gains' => ['label' => 'Long-term capital gains', 'hint' => 'The capital gains brackets', 'schedule' => 'capital_gains', 'payroll' => 0.0],
    ],

    /*
    |--------------------------------------------------------------------------
    | Automated transfers
    |--------------------------------------------------------------------------
    |
    | What a transfer moves from one holding to another each month, once the
    | month's income, expenses and growth have landed. `amount` says what the
    | transfer's amount field means for the kind (null: it is an optional cap);
    | `keeps` which end its `keep_balance` is held in. A transfer never takes
    | an asset below zero, and never pays a debt past nothing owed.
    |
    */

    'transfer_kinds' => [
        'sweep' => ['label' => 'Sweep what is left over', 'description' => 'Move everything above a balance you choose to keep in the source.', 'amount' => null, 'keeps' => 'from'],
        'fixed' => ['label' => 'A fixed amount each month', 'description' => 'Move the same amount every month, as far as the source has it.', 'amount' => 'required', 'keeps' => null],
        'top_up' => ['label' => 'Top up the destination', 'description' => 'Whenever the destination falls below a balance, refill it from the source.', 'amount' => null, 'keeps' => 'to'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Frequencies
    |--------------------------------------------------------------------------
    |
    | `per_year` is how many times the amount lands in a year. `hourly` has none
    | of its own: it is the rate times the flow's hours a week, times 52. `once`
    | lands in the year of its start date and no other.
    |
    */

    'frequencies' => [
        'once' => ['label' => 'One-Time', 'per_year' => 0],
        'hourly' => ['label' => 'Hourly', 'per_year' => 52],
        'weekly' => ['label' => 'Weekly', 'per_year' => 52],
        'biweekly' => ['label' => 'Biweekly', 'per_year' => 26],
        'semimonthly' => ['label' => 'Semi-Monthly', 'per_year' => 24],
        'monthly' => ['label' => 'Monthly', 'per_year' => 12],
        'quarterly' => ['label' => 'Quarterly', 'per_year' => 4],
        'annual' => ['label' => 'Annually', 'per_year' => 1],
    ],

    /*
    |--------------------------------------------------------------------------
    | Federal income tax
    |--------------------------------------------------------------------------
    |
    | Tax year 2026, from IRS Rev. Proc. 2025-32. Each bracket is [rate %, the
    | taxable income it runs up to]; null is the open top bracket. Update the
    | year and the figures together.
    |
    | Single and married-filing-jointly were checked against the IRS release
    | when this was written. Head-of-household's inner thresholds were not, and
    | should be before anyone relies on them.
    |
    */

    'tax' => [
        'year' => 2026,

        'filing_statuses' => [
            'single' => 'Single',
            'married_joint' => 'Married filing jointly',
            'head_of_household' => 'Head of household',
        ],

        'standard_deduction' => [
            'single' => 16100,
            'married_joint' => 32200,
            'head_of_household' => 24150,
        ],

        /*
         * The additional standard deduction for the aged, from 65. $1,650 a
         * spouse on a joint return (both counted, as though the same age),
         * $2,050 for anyone unmarried. Not the temporary $6,000 senior
         * deduction of 2025-2028, which phases out above $75,000 of income
         * ($150,000 joint) and is not modelled.
         */
        'additional_deduction' => [
            'age' => 65,
            'single' => 2050,
            'married_joint' => 3300,
            'head_of_household' => 2050,
        ],

        'brackets' => [
            'single' => [[10, 12400], [12, 50400], [22, 105700], [24, 201775], [32, 256225], [35, 640600], [37, null]],
            'married_joint' => [[10, 24800], [12, 100800], [22, 211400], [24, 403550], [32, 512450], [35, 768700], [37, null]],
            'head_of_household' => [[10, 17700], [12, 67450], [22, 105700], [24, 201750], [32, 256200], [35, 640600], [37, null]],
        ],

        /*
         * Long-term capital gains, tax year 2026, same shape as the brackets
         * above. The thresholds are of total taxable income: gains sit on top
         * of ordinary income and are taxed at whichever rates they reach.
         * Typed from memory of Rev. Proc. 2025-32 and not checked against it;
         * a profile can carry its own in place of these.
         */
        'capital_gains_brackets' => [
            'single' => [[0, 49450], [15, 545500], [20, null]],
            'married_joint' => [[0, 98900], [15, 613700], [20, null]],
            'head_of_household' => [[0, 66200], [15, 579600], [20, null]],
        ],

        /*
         * Self-employment tax: 12.4% Social Security plus 2.9% Medicare. A
         * W-2 wage pays half, the employee's FICA. The default for a
         * profile's own `se_tax_rate`, of which `social_security_rate` is
         * the Social Security part and the rest Medicare.
         *
         * Self-employment tax is on 92.35% of the income (`se_earnings_share`,
         * net of the employer-equivalent half), and none is owed on net
         * earnings under `se_minimum`. Social Security stops at the wage
         * base, wages and self-employment together, wages first; Medicare
         * does not. The wage base is 2026's and rises with the tables. No
         * additional 0.9% Medicare tax.
         */
        'self_employment_rate' => 15.3,
        'social_security_rate' => 12.4,
        'social_security_wage_base' => 184500,
        'se_earnings_share' => 0.9235,
        'se_minimum' => 400,

        /*
         * The qualified business income deduction (section 199A): `rate`% of
         * the income of categories marked `qualified_business` (contract
         * work, business income), less the deductible half of
         * self-employment tax, at most `rate`% of taxable income less
         * capital gains. Above `threshold`, it shrinks to nothing across
         * `phase_in`, as a specified service business's does — the W-2 wage
         * and property limits that could keep part of it are not modelled.
         * Tax year 2026, from memory of Rev. Proc. 2025-32 and the 2025
         * budget act's wider phase-in, not checked against either; both rise
         * with the tables. Rent is left out: it qualifies only as a trade
         * or business.
         */
        'qbi' => [
            'rate' => 20,
            'threshold' => ['single' => 201750, 'married_joint' => 403500, 'head_of_household' => 201750],
            'phase_in' => ['single' => 75000, 'married_joint' => 150000, 'head_of_household' => 75000],
        ],

        /*
        |----------------------------------------------------------------------
        | State and local presets
        |----------------------------------------------------------------------
        |
        | Starting figures for the settings form, nothing more. Picking a state
        | there copies its deduction and brackets for the profile's filing
        | status into editable fields; what gets saved, and what the tools tax
        | with, is the profile's own copy (fin_profiles.state_brackets and
        | friends). Changing a figure here therefore reaches nobody who has
        | already saved — it only changes what the form offers next time.
        |
        | Same shapes as the federal tables above: a deduction per filing
        | status, and [rate %, taxable income it runs up to] brackets with
        | null on the open top one. An empty bracket list is a state that
        | does not tax this kind of income.
        |
        | `localities` are the local income taxes within a state that the form
        | can fill in the same way.
        |
        | Tennessee: no tax on wages or retirement income. The Hall tax on
        | interest and dividends was the last of it and ended with 2020.
        |
        | New York: tax year 2026, the first step of the rate cut in the FY2026
        | budget (the five lowest rates each down 0.1 point). Single and joint
        | thresholds were checked against published tables; head-of-household
        | thresholds were not. The high-income "recapture" that claws back the
        | benefit of the lower brackets is not modelled.
        |
        | `exclusions` are income a state leaves out before its brackets, read
        | only for the state a profile has chosen (TaxCalculator::flowTaxFor()):
        |  - `social_security`: the state taxes none of it.
        |  - `retirement`: up to `amount` a year of pension and IRA income —
        |    distributions, RMDs and Roth conversions alike — is left out from
        |    `from_age`. New York's is $20,000 from 59½, counted here from the
        |    year turned 60, and has been the same nominal figure since 1981,
        |    so it is not raised with inflation. It is each person's own, on
        |    their own pensions and IRAs; the fleet does not record whose an
        |    account is, so one is counted, the profile owner's.
        |
        */

        'states' => [
            'TN' => [
                'label' => 'Tennessee',
                'note' => 'Tennessee has no tax on wages or retirement income.',
                'deduction' => ['single' => 0, 'married_joint' => 0, 'head_of_household' => 0],
                'brackets' => ['single' => [], 'married_joint' => [], 'head_of_household' => []],
                'localities' => [],
            ],

            'NY' => [
                'label' => 'New York',
                'note' => 'New York, tax year 2026: Social Security is left out, and up to $20,000 a year of pension and IRA income (conversions too) from 59½. Check the figures against your own return.',
                'exclusions' => [
                    'social_security' => true,
                    'retirement' => ['amount' => 20000, 'from_age' => 60],
                ],
                'deduction' => ['single' => 8000, 'married_joint' => 16050, 'head_of_household' => 11200],
                'brackets' => [
                    'single' => [[3.9, 8500], [4.4, 11700], [5.15, 13900], [5.4, 80650], [5.9, 215400], [6.85, 1077550], [9.65, 5000000], [10.3, 25000000], [10.9, null]],
                    'married_joint' => [[3.9, 17150], [4.4, 23600], [5.15, 27900], [5.4, 161550], [5.9, 323200], [6.85, 2155350], [9.65, 5000000], [10.3, 25000000], [10.9, null]],
                    'head_of_household' => [[3.9, 12800], [4.4, 17650], [5.15, 20900], [5.4, 107650], [5.9, 269300], [6.85, 1616450], [9.65, 5000000], [10.3, 25000000], [10.9, null]],
                ],
                'localities' => [
                    'nyc' => [
                        'label' => 'New York City',
                        'deduction' => ['single' => 8000, 'married_joint' => 16050, 'head_of_household' => 11200],
                        'brackets' => [
                            'single' => [[3.078, 12000], [3.762, 25000], [3.819, 50000], [3.876, null]],
                            'married_joint' => [[3.078, 21600], [3.762, 45000], [3.819, 90000], [3.876, null]],
                            'head_of_household' => [[3.078, 14400], [3.762, 30000], [3.819, 60000], [3.876, null]],
                        ],
                    ],
                ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Medicare IRMAA
    |--------------------------------------------------------------------------
    |
    | The income-related monthly adjustment to Medicare premiums, for 2026.
    | A year's premiums are set by the modified AGI on the return from two
    | years before, hence `income_year`. Update the three together.
    |
    | Each tier is [the modified AGI it runs up to, the Part B premium a month,
    | the Part D surcharge a month]; null is the open top tier. The first tier
    | is the standard premium, with no surcharge. Unlike an income-tax bracket
    | a tier is a cliff: the whole premium steps up once income crosses it.
    | Head of household files on the single thresholds.
    |
    | Shown on the settings page, and charged by the Roth conversion and
    | withdrawal tools.
    |
    | The standard premium, the first and last thresholds and the range of
    | both columns were checked against published 2026 tables when this was
    | written. The three inner tiers were not, and should be before anyone
    | relies on them.
    |
    */

    'irmaa' => [
        'year' => 2026,
        'income_year' => 2024,

        'tiers' => [
            'single' => [[109000, 202.90, 0], [137000, 284.10, 14.50], [171000, 405.80, 37.50], [205000, 527.50, 60.40], [500000, 649.20, 83.30], [null, 689.90, 91.00]],
            'married_joint' => [[218000, 202.90, 0], [274000, 284.10, 14.50], [342000, 405.80, 37.50], [410000, 527.50, 60.40], [750000, 649.20, 83.30], [null, 689.90, 91.00]],
            'head_of_household' => [[109000, 202.90, 0], [137000, 284.10, 14.50], [171000, 405.80, 37.50], [205000, 527.50, 60.40], [500000, 649.20, 83.30], [null, 689.90, 91.00]],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Required minimum distributions
    |--------------------------------------------------------------------------
    |
    | The IRS Uniform Lifetime Table (in force since 2022): the divisor applied
    | to the prior year-end traditional balance at each age. SECURE 2.0 starts
    | RMDs at 73 for anyone born 1951-1959 and at 75 for anyone born 1960 on.
    |
    */

    /*
     * Qualified charitable distributions: money given straight from a
     * traditional IRA to a charity, which is not income. `limit` is the most
     * one person may give that way in the tax year above, and rises with
     * inflation; a profile may set its own. `age` is the year a person
     * reaches 70½ in when born in the first half of a year; born in the
     * second, it is the year after.
     */
    'qcd' => ['limit' => 111000, 'age' => 70],

    'rmd' => [
        'start_age' => ['before_1960' => 73, 'from_1960' => 75],

        'divisors' => [
            72 => 27.4, 73 => 26.5, 74 => 25.5, 75 => 24.6, 76 => 23.7, 77 => 22.9, 78 => 22.0, 79 => 21.1,
            80 => 20.2, 81 => 19.4, 82 => 18.5, 83 => 17.7, 84 => 16.8, 85 => 16.0, 86 => 15.2, 87 => 14.4,
            88 => 13.7, 89 => 12.9, 90 => 12.2, 91 => 11.5, 92 => 10.8, 93 => 10.1, 94 => 9.5, 95 => 8.9,
            96 => 8.4, 97 => 7.8, 98 => 7.3, 99 => 6.8, 100 => 6.4, 101 => 6.0, 102 => 5.6, 103 => 5.2,
            104 => 4.9, 105 => 4.6, 106 => 4.3, 107 => 4.1, 108 => 3.9, 109 => 3.7, 110 => 3.5, 111 => 3.4,
            112 => 3.3, 113 => 3.1, 114 => 3.0, 115 => 2.9, 116 => 2.8, 117 => 2.7, 118 => 2.5, 119 => 2.3,
            120 => 2.0,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Contribution limits
    |--------------------------------------------------------------------------
    |
    | What one person (or, for a family HSA, one household) may put into a
    | kind of account in a year, as the IRS has set it (`known`, by tax year).
    | Add each year's figures when they are announced, usually in November:
    | the account projectors start from the latest year listed and project
    | from it.
    |
    | Beyond the latest year the base limit rises `step` every `every` years.
    | With `until`, it does so only until it reaches that figure, and then
    | rises `then_step` every `then_every` years from the year it got there.
    |
    | The catch-up, for those `catch_up_age` or older by the end of the year,
    | is held where the latest year has it. `super_catch_up_ages` is the
    | range of ages (SECURE 2.0's 60 to 63) whose catch-up is the larger
    | `super_catch_up` instead.
    |
    | `ira` is traditional and Roth together. `elective` is the employee's
    | own deferrals to a 401(k) or 403(b), which share one limit, and
    | separately to a 457(b), which has its own of the same size.
    |
    */

    'contribution_limits' => [
        'ira' => [
            'catch_up_age' => 50,
            'known' => [
                2025 => ['base' => 7000, 'catch_up' => 1000],
                2026 => ['base' => 7500, 'catch_up' => 1100],
                2027 => ['base' => 7500, 'catch_up' => 1100],
            ],
            'projection' => ['step' => 500, 'every' => 3, 'until' => 10000, 'then_step' => 1000, 'then_every' => 4],
        ],

        'elective' => [
            'catch_up_age' => 50,
            'super_catch_up_ages' => [60, 63],
            'known' => [
                2025 => ['base' => 23500, 'catch_up' => 7500, 'super_catch_up' => 11250],
                2026 => ['base' => 24500, 'catch_up' => 8000, 'super_catch_up' => 11250],
                2027 => ['base' => 25500, 'catch_up' => 8500, 'super_catch_up' => 11750],
            ],
            'projection' => ['step' => 1000, 'every' => 2],
        ],

        'hsa_self' => [
            'catch_up_age' => 55,
            'known' => [
                2025 => ['base' => 4300, 'catch_up' => 1000],
                2026 => ['base' => 4400, 'catch_up' => 1000],
                2027 => ['base' => 4500, 'catch_up' => 1000],
            ],
            'projection' => ['step' => 100, 'every' => 1],
        ],

        'hsa_family' => [
            'catch_up_age' => 55,
            'known' => [
                2025 => ['base' => 8550, 'catch_up' => 1000],
                2026 => ['base' => 8750, 'catch_up' => 1000],
                2027 => ['base' => 9000, 'catch_up' => 1000],
            ],
            'projection' => ['step' => 200, 'every' => 1],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Account projectors
    |--------------------------------------------------------------------------
    |
    | The Projectors' tabs beyond the Portfolio one, each shown only when the
    | fleet holds a top-level account it projects: of holding `type`, and for
    | a retirement account one of `plans`. `account` / `accounts` are what
    | the page calls them. `limits` names the contribution limits above that
    | the accounts share; for an HSA it is chosen by coverage, and a family
    | limit is the household's, shared by every HSA listed. `counts_employer`
    | says an employer's money uses the limit up too, as an HSA's does.
    |
    | SEP and SIMPLE IRAs have no projector: they are one plan type here but
    | have different limits, and a SEP's are the employer's to make.
    |
    */

    'account_projectors' => [
        'ira' => ['account' => 'IRA', 'accounts' => 'IRAs', 'type' => 'retirement', 'plans' => ['ira'], 'limits' => 'ira', 'counts_employer' => false],
        '401k' => ['account' => 'plan', 'accounts' => 'plans', 'type' => 'retirement', 'plans' => ['401k', '403b'], 'limits' => 'elective', 'counts_employer' => false],
        '457b' => ['account' => '457(b)', 'accounts' => '457(b)s', 'type' => 'retirement', 'plans' => ['457b'], 'limits' => 'elective', 'counts_employer' => false],
        'hsa' => ['account' => 'HSA', 'accounts' => 'HSAs', 'type' => 'hsa', 'plans' => null, 'limits' => ['self' => 'hsa_self', 'family' => 'hsa_family'], 'counts_employer' => true],
    ],

    /*
    |--------------------------------------------------------------------------
    | Roth conversion strategies
    |--------------------------------------------------------------------------
    |
    | The kinds of strategy the Retirement Strategizer can run, in the order
    | the form lists them. `ages` says which of the two age fields a kind
    | reads: `at` is a single year, `window` a first and last age. `fills`
    | marks the kinds that fill a tax bracket and so take a bracket to fill;
    | `amount` the kind that converts a set amount a year, and so takes one.
    |
    | `conversion_fill_rates` are the federal brackets a bracket-filling
    | strategy may fill to the top of. The top bracket is not among them: it
    | has no top.
    |
    */

    'conversion_strategies' => [
        'none' => ['label' => 'No conversion', 'description' => 'Leave traditional accounts alone and take the RMDs in full.', 'ages' => null],
        'lump' => ['label' => 'One large conversion', 'description' => 'Convert the whole traditional balance in a single year.', 'ages' => 'at'],
        'even' => ['label' => 'Even conversions before RMDs', 'description' => 'Empty the traditional balance in equal parts across the age range.', 'ages' => 'window'],
        'fixed' => ['label' => 'Fixed amount each year', 'description' => 'Convert the same amount every year across the age range.', 'ages' => 'window', 'amount' => true],
        'fill_bracket' => ['label' => 'Fill a tax bracket each year', 'description' => 'Each year, convert just enough to bring income to the top of a tax bracket.', 'ages' => 'window', 'fills' => true],
        'fill_bracket_irmaa' => ['label' => 'Fill the tax or IRMAA bracket', 'description' => 'Each year, convert up to the top of the tax bracket or to the top of the IRMAA tier you are already in.', 'ages' => 'window', 'fills' => true],
    ],

    'conversion_fill_rates' => [10, 12, 22, 24, 32, 35],

    /*
     * How many columns the Roth report holds, each a strategy run on one
     * projection. Only the report is simulated when the page loads; a
     * strategy in no column costs it nothing. `default` is where the report
     * stops filling by itself when starter strategies are added in bulk;
     * `max` is the most it will take when columns are added by hand.
     */
    'conversion_comparison' => ['default' => 6, 'max' => 12],

    // How many Operation Plans a user keeps: every one kept is run and compared.
    // `markets` is how many random markets each is put through as the page
    // loads: 200 settles how often a plan lasts to within 3 or 4 points.
    'operation_plans' => ['max' => 6, 'markets' => 200],

    'scenarios' => ['max' => 12],

    // `steps` is the most one may have.
    'savings_strategies' => ['max' => 12, 'steps' => 20],

    /*
    |--------------------------------------------------------------------------
    | Scenario kinds
    |--------------------------------------------------------------------------
    |
    | Something that might happen to an Operation Plan. `fields` are the
    | fin_scenarios columns the kind asks for, all the form shows and all that
    | is saved; `defaults` are what a new one starts from.
    |
    */

    'scenario_kinds' => [
        'home' => [
            'label' => 'Buy a home',
            'fields' => ['price', 'down_percent', 'loan_rate', 'loan_months', 'value_growth_rate', 'upfront_cost', 'monthly_cost', 'replaces_flow_id'],
            'defaults' => ['down_percent' => 20, 'loan_rate' => 6.5, 'loan_months' => 360, 'value_growth_rate' => 3.5],
        ],
        'vehicle' => [
            'label' => 'Buy a car',
            'fields' => ['price', 'down_percent', 'loan_rate', 'loan_months', 'value_growth_rate', 'upfront_cost', 'monthly_cost', 'replaces_flow_id'],
            'defaults' => ['down_percent' => 20, 'loan_rate' => 7, 'loan_months' => 60, 'value_growth_rate' => -12],
        ],
        'sell' => [
            'label' => 'Sell a property',
            'fields' => ['holding_id', 'selling_percent', 'cost_basis', 'is_own_home', 'upfront_cost', 'monthly_cost', 'replaces_flow_id'],
            'defaults' => ['selling_percent' => 6],
        ],
        'rent_out' => [
            'label' => 'Rent out a home you own',
            'fields' => ['holding_id', 'monthly_rent', 'vacancy_percent', 'cost_basis', 'upfront_cost', 'monthly_cost'],
            'defaults' => ['vacancy_percent' => 5],
        ],
        'child' => ['label' => 'Have a child', 'fields' => ['upfront_cost', 'monthly_cost', 'months'], 'defaults' => ['months' => 216]],
        'job' => [
            'label' => 'Lose a job or take a break',
            'fields' => ['lost_flow_id', 'months', 'interim_monthly_income', 'pay_after_percent'],
            'defaults' => ['months' => 6, 'pay_after_percent' => 100],
        ],
        'windfall' => ['label' => 'Receive a windfall', 'fields' => ['windfall_amount', 'windfall_taxation'], 'defaults' => []],
        'other' => ['label' => 'Another cost', 'fields' => ['upfront_cost', 'monthly_cost', 'months', 'replaces_flow_id'], 'defaults' => []],
    ],

    /*
     * Where the tax on a conversion is paid from. `outside` is the year's own
     * surplus — income less expenses, other tax and IRMAA — and caps the
     * conversion at what that surplus can pay the tax on; the whole of what
     * is converted reaches the Roth. `savings` is the same surplus first and
     * then taxable savings for the rest, capping the conversion at what the
     * two can pay together: the way to model tax paid from nonqualified
     * money already saved. `conversion` takes the tax out of the converted money, so less
     * reaches the Roth. The two split modes say how much comes from outside
     * (`amount` is what that figure is) and take the rest from the conversion.
     */
    'conversion_tax_payments' => [
        'outside' => ['label' => 'From the year\'s spare income (caps the conversion)', 'amount' => null],
        'savings' => ['label' => 'From spare income, then taxable savings', 'amount' => null],
        'conversion' => ['label' => 'From the converted money itself', 'amount' => null],
        'percent' => ['label' => 'A percentage from outside, the rest from the conversion', 'amount' => 'percent'],
        'flat' => ['label' => 'A flat amount a year from outside, the rest from the conversion', 'amount' => 'dollars'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Social Security
    |--------------------------------------------------------------------------
    |
    | What the claiming tool needs from the Social Security Act, none of which
    | is indexed to inflation.
    |
    | `full_retirement_age` is [the last birth year it applies to, years,
    | months]; null is everyone born later. Someone born on 1 January counts
    | with the year before, which is not modelled.
    |
    | A benefit claimed early loses 5/9 of 1% for each of the first 36 months
    | and 5/12 of 1% for each month beyond; one delayed past full retirement
    | age gains 2/3 of 1% a month, up to 70. A spouse's benefit on the other's
    | record is half that person's full benefit, loses 25/36 of 1% for each of
    | the first 36 months early and 5/12 of 1% beyond, and earns nothing for
    | waiting.
    |
    | `taxation` is the provisional-income test: other income plus half the
    | benefit, against two thresholds that have never been raised. Up to half
    | the benefit is taxable above the first, up to 85% above the second.
    |
    */

    'social_security' => [
        'earliest_age' => 62,
        'latest_age' => 70,

        'full_retirement_age' => [
            [1937, 65, 0], [1938, 65, 2], [1939, 65, 4], [1940, 65, 6], [1941, 65, 8], [1942, 65, 10],
            [1954, 66, 0], [1955, 66, 2], [1956, 66, 4], [1957, 66, 6], [1958, 66, 8], [1959, 66, 10],
            [null, 67, 0],
        ],

        'early_reduction' => ['first_months' => 36, 'first_rate' => 5 / 9, 'later_rate' => 5 / 12],
        'spousal_reduction' => ['first_months' => 36, 'first_rate' => 25 / 36, 'later_rate' => 5 / 12],
        'delayed_credit' => 2 / 3,
        'spousal_share' => 0.5,

        'taxation' => [
            'single' => [25000, 34000],
            'married_joint' => [32000, 44000],
            'head_of_household' => [25000, 34000],
        ],

        /*
         * What the Social Security projector needs to work a full benefit
         * (the primary insurance amount) out of an earnings record.
         *
         * `average_wages` is the national average wage index, published each
         * October for the year before; a year past the last is projected at
         * the projector's wage growth. `wage_bases` is the most a year's
         * earnings count for, announced each October for the year after.
         * Both need a row added every year — SSA's figures
         * (ssa.gov/oact/cola/AWI.html and cbb.html) — or the latest years
         * are projected rather than known.
         *
         * Past the last known wage base, a year's base is the 1994 one
         * moved by the index two years earlier, to the nearest $300 and
         * never lower than the year before (`wage_base_formula`). A quarter
         * of coverage, and the bend points, follow the index the same way
         * (`quarter_of_coverage`, `bend_points`: 1979's figures, against
         * 1977's index; a bend point to the nearest dollar).
         *
         * Each year before the year someone turns `indexing_age` is raised
         * by the growth of the index from then to that year; later years
         * count as earned. The best `years_counted`, over 12 months each,
         * is the average indexed monthly earnings, which `formula` turns
         * into the benefit — 90% up to the first bend point, 32% to the
         * second, 15% beyond, using the bend points of the year someone
         * turns `eligibility_age` — rounded down to the dime. Earning it at
         * all takes `credits_needed` quarters of coverage, at most four a
         * year.
         */
        'earnings' => [
            'indexing_age' => 60,
            'eligibility_age' => 62,
            'years_counted' => 35,
            'credits_needed' => 40,
            'formula' => [90, 32, 15],
            'bend_points' => ['base_year' => 1977, 'amounts' => [180, 1085]],
            'quarter_of_coverage' => ['base_year' => 1976, 'amount' => 250, 'from' => 1978, 'round_to' => 10],
            'wage_base_formula' => ['base_year' => 1992, 'amount' => 60600, 'round_to' => 300],
            // A quarter of coverage before 1978: $50 of wages a calendar
            // quarter, taken here as a year's earnings over four.
            'early_quarter_amount' => 50,

            'average_wages' => [
                1951 => 2799.16, 1952 => 2973.32, 1953 => 3139.44, 1954 => 3155.64, 1955 => 3301.44,
                1956 => 3532.36, 1957 => 3641.72, 1958 => 3673.80, 1959 => 3855.80, 1960 => 4007.12,
                1961 => 4086.76, 1962 => 4291.40, 1963 => 4396.64, 1964 => 4576.32, 1965 => 4658.72,
                1966 => 4938.36, 1967 => 5213.44, 1968 => 5571.76, 1969 => 5893.76, 1970 => 6186.24,
                1971 => 6497.08, 1972 => 7133.80, 1973 => 7580.16, 1974 => 8030.76, 1975 => 8630.92,
                1976 => 9226.48, 1977 => 9779.44, 1978 => 10556.03, 1979 => 11479.46, 1980 => 12513.46,
                1981 => 13773.10, 1982 => 14531.34, 1983 => 15239.24, 1984 => 16135.07, 1985 => 16822.51,
                1986 => 17321.82, 1987 => 18426.51, 1988 => 19334.04, 1989 => 20099.55, 1990 => 21027.98,
                1991 => 21811.60, 1992 => 22935.42, 1993 => 23132.67, 1994 => 23753.53, 1995 => 24705.66,
                1996 => 25913.90, 1997 => 27426.00, 1998 => 28861.44, 1999 => 30469.84, 2000 => 32154.82,
                2001 => 32921.92, 2002 => 33252.09, 2003 => 34064.95, 2004 => 35648.55, 2005 => 36952.94,
                2006 => 38651.41, 2007 => 40405.48, 2008 => 41334.97, 2009 => 40711.61, 2010 => 41673.83,
                2011 => 42979.61, 2012 => 44321.67, 2013 => 44888.16, 2014 => 46481.52, 2015 => 48098.63,
                2016 => 48642.15, 2017 => 50321.89, 2018 => 52145.80, 2019 => 54099.99, 2020 => 55628.60,
                2021 => 60575.07, 2022 => 63795.13, 2023 => 66621.80, 2024 => 69846.57, 2025 => 72800.33,
            ],

            'wage_bases' => [
                1951 => 3600, 1952 => 3600, 1953 => 3600, 1954 => 3600, 1955 => 4200,
                1956 => 4200, 1957 => 4200, 1958 => 4200, 1959 => 4800, 1960 => 4800,
                1961 => 4800, 1962 => 4800, 1963 => 4800, 1964 => 4800, 1965 => 4800,
                1966 => 6600, 1967 => 6600, 1968 => 7800, 1969 => 7800, 1970 => 7800,
                1971 => 7800, 1972 => 9000, 1973 => 10800, 1974 => 13200, 1975 => 14100,
                1976 => 15300, 1977 => 16500, 1978 => 17700, 1979 => 22900, 1980 => 25900,
                1981 => 29700, 1982 => 32400, 1983 => 35700, 1984 => 37800, 1985 => 39600,
                1986 => 42000, 1987 => 43800, 1988 => 45000, 1989 => 48000, 1990 => 51300,
                1991 => 53400, 1992 => 55500, 1993 => 57600, 1994 => 60600, 1995 => 61200,
                1996 => 62700, 1997 => 65400, 1998 => 68400, 1999 => 72600, 2000 => 76200,
                2001 => 80400, 2002 => 84900, 2003 => 87000, 2004 => 87900, 2005 => 90000,
                2006 => 94200, 2007 => 97500, 2008 => 102000, 2009 => 106800, 2010 => 106800,
                2011 => 106800, 2012 => 110100, 2013 => 113700, 2014 => 117000, 2015 => 118500,
                2016 => 118500, 2017 => 127200, 2018 => 128400, 2019 => 132900, 2020 => 137700,
                2021 => 142800, 2022 => 147000, 2023 => 160200, 2024 => 168600, 2025 => 176100,
                2026 => 184500, 2027 => 192300,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Retirement withdrawals
    |--------------------------------------------------------------------------
    |
    | The orders the withdrawal tool can draw the three buckets down in.
    | `order` is which bucket is emptied first: `taxable` savings, `deferred`
    | (traditional) and `free` (Roth, HSA). `proportional` takes from each in
    | proportion to what it holds; `fills` draws traditional money up to the
    | top of a tax bracket first and only then follows the order.
    |
    | `spending_rules` say how much a retired year takes from the accounts.
    | `projection` takes whatever the year's expenses and tax leave uncovered,
    | and saves a surplus; the other two take a set amount whatever the year
    | needs, and what that leaves to spend is the answer. `reads` is which of
    | the strategy's two figures the rule takes. A working year always runs
    | on the projection.
    |
    */

    'withdrawal_strategies' => [
        'conventional' => ['label' => 'Taxable, then traditional, then Roth', 'description' => 'The conventional order: spend ordinary savings first, leave the Roth to grow longest.', 'order' => ['taxable', 'deferred', 'free']],
        'traditional_first' => ['label' => 'Traditional first', 'description' => 'Draw traditional money down before anything else, to shrink the RMDs to come.', 'order' => ['deferred', 'taxable', 'free']],
        'roth_first' => ['label' => 'Roth first', 'description' => 'Spend tax-free money first. Usually the dearest order; here for the comparison.', 'order' => ['free', 'taxable', 'deferred']],
        'proportional' => ['label' => 'From each in proportion', 'description' => 'Take from every bucket in proportion to what it holds, so the mix stays the same.', 'order' => ['taxable', 'deferred', 'free'], 'proportional' => true],
        'bracket_fill' => ['label' => 'Fill a tax bracket from traditional', 'description' => 'Each year take traditional money up to the top of a tax bracket, then savings, then Roth, so cheap room in the brackets is never wasted.', 'order' => ['taxable', 'free', 'deferred'], 'fills' => true],
    ],

    'spending_rules' => [
        'projection' => ['label' => 'Whatever the projection needs', 'description' => 'Each year, take what its expenses and tax leave uncovered. Anything spare is saved.', 'reads' => null],
        'fixed' => ['label' => 'A fixed amount, rising with inflation', 'description' => 'Take the same amount every retired year, in today\'s dollars. 4% of the starting balance is the classic rule.', 'reads' => 'amount'],
        'percent' => ['label' => 'A percentage of what is left', 'description' => 'Take a share of the balance each year: the amount moves with the market, and the money never quite runs out.', 'reads' => 'percent'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Monte Carlo
    |--------------------------------------------------------------------------
    |
    | `page_limit` is how many simulations — runs times strategies — are
    | worked out while the page loads; more than that goes to a queued job.
    | One simulation of a forty-year plan measured 1–6 ms on 2026-10-06,
    | depending on the kind of strategy, so the limit is a few seconds of work
    | at the slow end.
    |
    */

    'monte_carlo' => [
        'page_limit' => 1500,
        'max_runs' => 10000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Planning defaults
    |--------------------------------------------------------------------------
    |
    | What a tool assumes until its form says otherwise. `scenario_spread` is
    | how far, in points of annual return, the Portfolio Projector's cautious
    | and optimistic lines sit either side of the expected one.
    |
    */

    'defaults' => [
        'inflation_rate' => 2.5,
        'retirement_age' => 65,
        'life_expectancy' => 92,
        'savings_rate' => 4.0,
        'market_return' => 7.0,
        'scenario_spread' => 2.0,
        // What an heir is taken to earn, before the inheritance, until a
        // conversion strategy says otherwise.
        'heir_income' => 100000,
        // What a fixed-amount strategy converts a year until it is told
        // otherwise, in today's dollars.
        'conversion_amount' => 100000,
        // The classic "4% rule", for a percentage-of-balance spending rule.
        'withdrawal_percent' => 4.0,
    ],

    /*
    |--------------------------------------------------------------------------
    | Bank accounts: what the words in their names say they are
    |--------------------------------------------------------------------------
    |
    | Words in a bank account's name and the holding type each points to, for
    | recommending what it stands for (PlaidHoldingMatcher). Lower case, with
    | no punctuation. The first to match uses its words up, so a longer phrase
    | goes above any shorter one inside it.
    |
    */

    'plaid_account_keywords' => [
        'health savings' => 'hsa',
        'hsa' => 'hsa',
        'home equity' => 'heloc',
        'heloc' => 'heloc',
        'home loan' => 'mortgage',
        'mortgage' => 'mortgage',
        'car loan' => 'auto_loan',
        'auto' => 'auto_loan',
        'vehicle' => 'auto_loan',
        'student' => 'student_loan',
        'education loan' => 'student_loan',
        'personal loan' => 'personal_loan',
        'credit card' => 'credit_card',
        'visa' => 'credit_card',
        'mastercard' => 'credit_card',
        'amex' => 'credit_card',
        'ira' => 'retirement',
        'roth' => 'retirement',
        '401k' => 'retirement',
        '403b' => 'retirement',
        '457b' => 'retirement',
        '457' => 'retirement',
        'pension' => 'retirement',
        'retirement' => 'retirement',
        'brokerage' => 'brokerage',
        'mutual fund' => 'brokerage',
        'crypto' => 'crypto',
        'bitcoin' => 'crypto',
        'money market' => 'savings',
        'certificate' => 'savings',
        'cd' => 'savings',
        'hysa' => 'savings',
        'savings' => 'savings',
        'share draft' => 'checking',
        'checking' => 'checking',
    ],

    /*
    |--------------------------------------------------------------------------
    | Bank transactions: what Plaid's categories are taken to be
    |--------------------------------------------------------------------------
    |
    | TransactionGuesser's last resort for a charge nobody has placed yet:
    | Plaid's personal finance category, detailed first and then primary,
    | names the expense categories it could be, and optionally words the
    | expense's name has to hold (Groceries against Eat out, both `food`).
    | A charge is guessed only when exactly one running expense fits.
    |
    | `transfers` are primaries that move money between accounts rather than
    | spend it — a card payment, a loan payment, a move to savings — guessed
    | as transfers, never counted as spending.
    |
    */

    'plaid_categories' => [
        'transfers' => ['TRANSFER_IN', 'TRANSFER_OUT', 'LOAN_PAYMENTS', 'LOAN_DISBURSEMENTS', 'BANK_FEES_OVERDRAFT_FEES'],
        // Transfers in that can be pay: checked against the incomes first.
        'possible_income' => ['TRANSFER_IN_DEPOSIT', 'TRANSFER_IN_TRANSFER_IN_FROM_APPS', 'TRANSFER_IN_OTHER_TRANSFER_IN'],
        // From or to anyone, so what one was says nothing about the next.
        'anonymous' => ['TRANSFER_IN_DEPOSIT', 'TRANSFER_OUT_WITHDRAWAL'],
        'map' => [
            'FOOD_AND_DRINK_GROCERIES' => ['categories' => ['food', 'household'], 'words' => ['grocer', 'food']],
            'FOOD_AND_DRINK' => ['categories' => ['dining', 'food'], 'words' => ['eat', 'dining', 'restaurant', 'take', 'coffee']],
            'RENT_AND_UTILITIES_RENT' => ['categories' => ['housing']],
            'RENT_AND_UTILITIES_GAS_AND_ELECTRICITY' => ['categories' => ['utilities'], 'words' => ['electric', 'power', 'gas']],
            'RENT_AND_UTILITIES_WATER' => ['categories' => ['utilities'], 'words' => ['water']],
            'RENT_AND_UTILITIES_INTERNET_AND_CABLE' => ['categories' => ['utilities'], 'words' => ['internet', 'cable']],
            'RENT_AND_UTILITIES_TELEPHONE' => ['categories' => ['utilities'], 'words' => ['phone', 'mobile', 'wireless']],
            'RENT_AND_UTILITIES' => ['categories' => ['utilities']],
            'TRANSPORTATION_GAS' => ['categories' => ['travel', 'transport'], 'words' => ['gas', 'fuel']],
            'TRANSPORTATION' => ['categories' => ['transport', 'travel'], 'words' => ['transit', 'ride', 'taxi', 'uber', 'lyft', 'parking', 'toll']],
            'TRAVEL' => ['categories' => ['travel']],
            'MEDICAL' => ['categories' => ['healthcare']],
            'ENTERTAINMENT_TV_AND_MOVIES' => ['categories' => ['subscriptions', 'entertainment']],
            'ENTERTAINMENT_MUSIC_AND_AUDIO' => ['categories' => ['subscriptions', 'entertainment']],
            // Anything from a game to an app store: never guessed by category.
            'ENTERTAINMENT_VIDEO_GAMES' => ['categories' => []],
            'ENTERTAINMENT_OTHER_ENTERTAINMENT' => ['categories' => []],
            'ENTERTAINMENT' => ['categories' => ['entertainment']],
            'PERSONAL_CARE_GYMS_AND_FITNESS_CENTERS' => ['categories' => ['other_expense', 'entertainment'], 'words' => ['climb', 'gym', 'fitness']],
            'GENERAL_SERVICES_INSURANCE' => ['categories' => ['insurance']],
            'GENERAL_SERVICES_AUTOMOTIVE' => ['categories' => ['maintenance', 'transport']],
            'GOVERNMENT_AND_NON_PROFIT_DONATIONS' => ['categories' => ['charity']],
            'HOME_IMPROVEMENT' => ['categories' => ['maintenance']],
        ],
    ],

];
