<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Internal;

use Psr\SimpleCache\CacheInterface;
use VinWorld\VinPay\Http\HttpTransport;
use VinWorld\VinPay\PaymentProvider;
use VinWorld\VinPay\Providers\Flutterwave\FlutterwaveProvider;
use VinWorld\VinPay\Providers\Monnify\MonnifyProvider;
use VinWorld\VinPay\Providers\Paystack\PaystackProvider;
use VinWorld\VinPay\VinPayException;

/** @internal */
final class ProviderFactory
{
    /** @param array<array-key, mixed> $config */
    public static function make(
        #[\SensitiveParameter] array $config,
        ?HttpTransport $transport,
        ?CacheInterface $cache,
    ): PaymentProvider {
        $settings = new Settings($config);

        return match ($settings->string('provider')) {
            'paystack' => new PaystackProvider(
                apiKey: $settings->string('api_key') ?? '',
                webhookSecret: $settings->strings('webhook_secret'),
                expectEnvironment: $settings->environment(),
                baseUrl: $settings->string('base_url'),
                timeoutMs: $settings->int('timeout_ms'),
                transport: $transport,
            ),
            'flutterwave' => new FlutterwaveProvider(
                secretKey: $settings->string('secret_key') ?? '',
                webhookSecretHash: $settings->string('webhook_secret_hash'),
                expectEnvironment: $settings->environment(),
                baseUrl: $settings->string('base_url'),
                timeoutMs: $settings->int('timeout_ms'),
                transport: $transport,
            ),
            'monnify' => new MonnifyProvider(
                apiKey: $settings->string('api_key') ?? '',
                secretKey: $settings->string('secret_key') ?? '',
                contractCode: $settings->string('contract_code') ?? '',
                allowUnsignedTestWebhooks: $settings->bool('allow_unsigned_test_webhooks'),
                expectEnvironment: $settings->environment(),
                baseUrl: $settings->string('base_url'),
                timeoutMs: $settings->int('timeout_ms'),
                transport: $transport,
                cache: $cache,
            ),
            default => throw VinPayException::invalidInput(sprintf(
                'Unknown provider "%s". This version supports: paystack, flutterwave, monnify.',
                $settings->string('provider') ?? '',
            )),
        };
    }
}
