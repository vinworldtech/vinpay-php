<?php

declare(strict_types=1);

return [

    // The provider behind `VinWorld\VinPay\VinPay` in the container: paystack, flutterwave or monnify.
    'default' => env('VINPAY_PROVIDER', 'paystack'),

    // Optional guard: set to "live" in production, and a test key deployed by mistake is refused.
    // Test or live itself always comes from the key.
    'expect_environment' => env('VINPAY_EXPECT_ENVIRONMENT') ?: null,

    'timeout_ms' => (int) env('VINPAY_TIMEOUT_MS', 12000),

    // The cache store that shares Monnify's access token between requests. Null is your default store.
    'cache_store' => env('VINPAY_CACHE_STORE') ?: null,

    // Only the providers you use need keys. An empty value counts as not set.
    'providers' => [

        'paystack' => [
            'api_key' => env('PAYSTACK_API_KEY') ?: null, // rk_test_... or rk_live_... (older: sk_...)
            // whsec_... During a rotation, put both secrets here with a comma between them.
            'webhook_secret' => array_filter(explode(',', (string) env('PAYSTACK_WEBHOOK_SECRET'))) ?: null,
        ],

        'flutterwave' => [
            'secret_key' => env('FLUTTERWAVE_SECRET_KEY') ?: null, // FLWSECK_TEST-... or FLWSECK-...
            'webhook_secret_hash' => env('FLUTTERWAVE_WEBHOOK_HASH') ?: null,
        ],

        'monnify' => [
            'api_key' => env('MONNIFY_API_KEY') ?: null, // MK_TEST_... or MK_PROD_...
            'secret_key' => env('MONNIFY_SECRET_KEY') ?: null,
            'contract_code' => env('MONNIFY_CONTRACT_CODE') ?: null,
            // Monnify does not sign sandbox webhooks. Works with a test key only.
            'allow_unsigned_test_webhooks' => (bool) env('MONNIFY_ALLOW_UNSIGNED_TEST_WEBHOOKS', false),
        ],

    ],

];
