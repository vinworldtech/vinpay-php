<?php

declare(strict_types=1);

namespace VinWorld\VinPay;

use Psr\SimpleCache\CacheInterface;
use VinWorld\VinPay\Http\HttpTransport;
use VinWorld\VinPay\Internal\ProviderFactory;
use VinWorld\VinPay\Resources\Banks;
use VinWorld\VinPay\Resources\Checkouts;
use VinWorld\VinPay\Resources\Transactions;
use VinWorld\VinPay\Resources\Webhooks;

/**
 * The public entry point. It validates every input, then delegates to one provider adapter,
 * so apps call the same methods whichever provider is behind it.
 */
final readonly class VinPay
{
    public Checkouts $checkout;
    public Transactions $transactions;
    public Webhooks $webhooks;
    public Banks $banks;

    private function __construct(private PaymentProvider $adapter)
    {
        $this->checkout = new Checkouts($adapter);
        $this->transactions = new Transactions($adapter);
        $this->webhooks = new Webhooks($adapter);
        $this->banks = new Banks($adapter);
    }

    /**
     * Builds a client from a provider name and key. Test or live is read from the key, and a
     * missing key throws `auth_failed` here, at start-up, rather than on the first payment.
     * Settings that are null count as not set.
     *
     * @param array<array-key, mixed> $config See the README for each provider's settings.
     * @param HttpTransport|null $transport Custom HTTP transport, for proxies or tests. Defaults to ext-curl.
     * @param CacheInterface|null $cache Shares Monnify's access token between requests.
     */
    public static function create(
        #[\SensitiveParameter] array $config,
        ?HttpTransport $transport = null,
        ?CacheInterface $cache = null,
    ): self {
        return new self(ProviderFactory::make($config, $transport, $cache));
    }

    /** Wraps any adapter, including `FakeProvider` from `VinWorld\VinPay\Testing`. */
    public static function fromProvider(PaymentProvider $adapter): self
    {
        return new self($adapter);
    }

    public function providerName(): ProviderName
    {
        return $this->adapter->name();
    }

    /** Read from the key: test talks to the provider's sandbox, live to production. */
    public function environment(): Environment
    {
        return $this->adapter->environment();
    }

    /** Escape hatch for a provider feature VinPay does not cover yet. */
    public function provider(): PaymentProvider
    {
        return $this->adapter;
    }
}
