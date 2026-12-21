<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Data;

final readonly class Bank
{
    /** @param string $code CBN bank code. */
    public function __construct(public string $code, public string $name)
    {
    }
}
