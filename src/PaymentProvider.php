<?php

declare(strict_types=1);

namespace VinWorld\VinPay;

use VinWorld\VinPay\Data\Bank;
use VinWorld\VinPay\Data\Checkout;
use VinWorld\VinPay\Data\CheckoutInput;
use VinWorld\VinPay\Data\ResolvedAccount;
use VinWorld\VinPay\Data\Transaction;
use VinWorld\VinPay\Data\WebhookEvent;

/**
 * What every provider adapter implements. Adapters translate between this shape and one
 * provider's HTTP API; validation and expectation checks live in `VinPay`, not here.
 */
interface PaymentProvider
{
    public function name(): ProviderName;

    public function environment(): Environment;

    public function createCheckout(CheckoutInput $input): Checkout;

    public function verifyTransaction(string $reference): Transaction;

    /**
     * Must verify the signature before reading the body, and throw `invalid_signature` on a mismatch.
     *
     * @param iterable<mixed, mixed> $headers
     */
    public function parseWebhook(string $rawBody, iterable $headers): WebhookEvent;

    /** @return list<Bank> */
    public function listBanks(): array;

    public function resolveAccount(string $accountNumber, string $bankCode): ResolvedAccount;
}
