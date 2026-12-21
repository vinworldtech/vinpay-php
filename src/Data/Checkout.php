<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Data;

final readonly class Checkout
{
    public function __construct(
        public string $paymentUrl,
        public string $reference,
        public ?string $providerReference,
    ) {
    }
}
