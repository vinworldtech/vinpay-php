<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Data;

final readonly class ResolvedAccount
{
    public function __construct(
        public string $accountNumber,
        public string $accountName,
        public string $bankCode,
    ) {
    }
}
