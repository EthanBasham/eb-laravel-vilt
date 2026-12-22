<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
     * Plaid, for the finance sub-project's bank balances and transactions.
     * The secret belongs to the environment: a sandbox secret fails in
     * production and the other way round.
     */
    'plaid' => [
        'env' => env('PLAID_ENV', 'sandbox'),
        'client_id' => env('PLAID_CLIENT_ID'),
        'secret' => env('PLAID_SECRET'),
        /*
         * Whether this install connects banks and ends connections at Plaid.
         * One that doesn't shares another's (finance:plaid-import): it only
         * reads them, and disconnecting a bank just forgets it here. Unset,
         * only production manages real banks, since each one connected uses up
         * an Item for good; any install manages the sandbox's test ones.
         */
        'manages_connections' => (bool) (env('PLAID_MANAGES_CONNECTIONS') ?? (env('PLAID_ENV', 'sandbox') === 'sandbox' || env('APP_ENV', 'production') === 'production')),
        'hosts' => [
            'sandbox' => 'https://sandbox.plaid.com',
            'production' => 'https://production.plaid.com',
        ],
        // The name Plaid's Link shows the user; at most 30 characters.
        'client_name' => 'Financial Fleet',
        /*
         * Transactions, asked for at connection so they can be read later
         * without connecting again. Only banks that offer it can be chosen,
         * but every account there comes back, a 401(k) or a mortgage
         * included, each with its balance. Balance needs no asking.
         */
        'products' => ['transactions'],
        'country_codes' => ['US'],
        'timeout' => env('PLAID_TIMEOUT', 20),
        'retries' => env('PLAID_RETRIES', 1),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
