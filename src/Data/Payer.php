<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Data;

/** The customer as the provider reports them. */
final readonly class Payer
{
    public function __construct(public ?string $email = null, public ?string $name = null)
    {
    }
}
