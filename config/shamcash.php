<?php

declare(strict_types=1);

return [
    // The provider adapter is isolated from live customer checkout until cutover.
    'sandbox_enabled' => (bool) env('SHAM_CASH_SANDBOX_ENABLED', false),
    // Must stay disabled until the real domain adapters and cutover gates pass.
    'checkout_enabled' => (bool) env('SHAM_CASH_CHECKOUT_ENABLED', false),
    // Coordinated commerce cutover. Keep false until all domain slices pass.
    'commerce_required' => (bool) env('SHAM_CASH_COMMERCE_REQUIRED', false),
    // Cleaning always uses verified electronic collection. A paused or
    // unavailable provider cannot re-enable a legacy cash booking.
    'cleaning_required' => true,
    // Independent release gates; recovery can read while new refunds are paused.
    'refunds_enabled' => (bool) env('SHAM_CASH_REFUNDS_ENABLED', false),
    'reconciliation_enabled' => (bool) env('SHAM_CASH_RECONCILIATION_ENABLED', false),
    'sandbox' => [
        'base_url' => env('SHAM_CASH_SANDBOX_BASE_URL'),
        'api_host' => env('SHAM_CASH_SANDBOX_API_HOST'),
        'agent_key' => env('SHAM_CASH_SANDBOX_AGENT_KEY'),
        'encryption_key' => env('SHAM_CASH_SANDBOX_ENCRYPTION_KEY'),
        'payment_host' => env('SHAM_CASH_SANDBOX_PAYMENT_HOST'),
        'callback_url' => env('SHAM_CASH_SANDBOX_CALLBACK_URL'),
        'redirect_url' => env('SHAM_CASH_SANDBOX_REDIRECT_URL'),
    ],
    // Separate credentials; live calls are not implemented/enabled in WP-01.
    'live' => [
        'base_url' => env('SHAM_CASH_LIVE_BASE_URL'),
        'agent_key' => env('SHAM_CASH_LIVE_AGENT_KEY'),
        'encryption_key' => env('SHAM_CASH_LIVE_ENCRYPTION_KEY'),
    ],
];
