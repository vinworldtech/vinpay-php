<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Laravel;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use VinWorld\VinPay\VinPay;
use VinWorld\VinPay\VinPayException;

/** Builds a client per provider from config/vinpay.php, for apps that use more than one. */
final class VinPayManager
{
    /** @var array<string, VinPay> */
    private array $clients = [];

    public function __construct(private readonly Config $config, private readonly Container $container)
    {
    }

    /** The client for `$provider` ("paystack", "flutterwave" or "monnify"), or the default one. */
    public function using(?string $provider = null): VinPay
    {
        $provider ??= $this->config->get('vinpay.default');
        if (!is_string($provider)) {
            throw VinPayException::invalidInput('Set vinpay.default to paystack, flutterwave or monnify');
        }

        return $this->clients[$provider] ??= $this->build($provider);
    }

    /** Puts a ready client in place of `$provider`, such as one around `FakeProvider` in tests. */
    public function set(string $provider, VinPay $client): void
    {
        $this->clients[$provider] = $client;
    }

    private function build(string $provider): VinPay
    {
        $settings = $this->config->get("vinpay.providers.{$provider}");
        $store = $this->config->get('vinpay.cache_store');

        return VinPay::create(
            [
                'expect_environment' => $this->config->get('vinpay.expect_environment'),
                'timeout_ms' => $this->config->get('vinpay.timeout_ms'),
                ...(is_array($settings) ? $settings : []),
                'provider' => $provider,
            ],
            // Only Monnify has a token to share.
            cache: $provider === 'monnify'
                ? $this->container->make(CacheFactory::class)->store(is_string($store) ? $store : null)
                : null,
        );
    }
}
