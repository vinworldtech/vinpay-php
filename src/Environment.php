<?php

declare(strict_types=1);

namespace VinWorld\VinPay;

enum Environment: string
{
    case Test = 'test';
    case Live = 'live';

    // The key decides the environment, so no separate "mode" setting can disagree with it.
    // Paystack issues restricted keys (rk_) to new accounts; older accounts may still hold an
    // all-access secret key (sk_). Monnify marks the environment on its API key.
    private const KEYS = [
        'paystack' => ['Paystack API key', ['rk_test_', 'sk_test_'], ['rk_live_', 'sk_live_']],
        'flutterwave' => ['Flutterwave secret key', ['FLWSECK_TEST-'], ['FLWSECK-']],
        'monnify' => ['Monnify API key', ['MK_TEST_'], ['MK_PROD_']],
    ];

    public static function fromKey(ProviderName $provider, #[\SensitiveParameter] ?string $key): self
    {
        [$keyName, $test, $live] = self::KEYS[$provider->value]
            ?? throw VinPayException::invalidInput("{$provider->value} does not use keys");
        $key = trim($key ?? '');
        if ($key === '') {
            throw new VinPayException(ErrorCode::AuthFailed, "The {$keyName} is missing or empty", $provider);
        }
        foreach ([[self::Test, $test], [self::Live, $live]] as [$environment, $prefixes]) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($key, $prefix)) {
                    return $environment;
                }
            }
        }
        throw VinPayException::invalidInput(sprintf(
            'This does not look like a %s: it should start with "%s" (test) or "%s" (live)',
            $keyName,
            implode('" or "', $test),
            implode('" or "', $live),
        ));
    }

    /**
     * Optional guard for deployments: with `$expected` live, a test key that reached production
     * stops the app at start-up instead of quietly taking sandbox payments.
     */
    public function assertExpected(ProviderName $provider, ?self $expected): void
    {
        if ($expected !== null && $expected !== $this) {
            throw VinPayException::invalidInput(sprintf(
                '%s is a %s key, but the expected environment is "%s"',
                self::KEYS[$provider->value][0] ?? $provider->value,
                $this->value,
                $expected->value,
            ));
        }
    }
}
