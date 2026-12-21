<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Data;

final readonly class Customer
{
    public function __construct(
        public string $email,
        public ?string $name = null,
        public ?string $phone = null,
    ) {
    }
}
