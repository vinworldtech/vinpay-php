<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Data;

use VinWorld\VinPay\Money;

final readonly class CheckoutInput
{
    /**
     * @param string $reference Your own unique id for this payment. It doubles as the idempotency key.
     * @param string $callbackUrl Where the provider sends the payer after checkout.
     * @param array<array-key, string|int|float|bool> $metadata
     */
    public function __construct(
        public string $reference,
        public Money $amount,
        public Customer $customer,
        public string $callbackUrl,
        public ?string $description = null,
        public array $metadata = [],
    ) {
    }
}
